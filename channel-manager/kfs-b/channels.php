<?php
// Channels board (Option B): every room against every booking site, both directions.
// Import = the site's iCal feed we read (external_calendars: last_synced, last_status, last_error).
// Export = our ical-export.php link the site reads, as admin.php builds it in $icalUrls.
// Reads only; adding, changing and removing feeds stays in the legacy forms below it.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !isset($extCals, $icalUrls) || !userCan('settings')) return;
$kcSites = ['airbnb' => 'Airbnb', 'booking.com' => 'Booking.com', 'agoda' => 'Agoda', 'makemytrip' => 'MakeMyTrip'];
foreach (SUPPORTED_ICAL_PLATFORMS as $p) if (!isset($kcSites[$p])) $kcSites[$p] = ucfirst($p);
$kcFeeds = [];
foreach ($extCals as $c) if ((int)($c['is_active'] ?? 1) === 1) $kcFeeds[$c['room_id']][$c['platform']] = $c;
$kcNow = time();
$kcAgo = function (?int $t) use ($kcNow): string {
    if ($t === null) return 'never';
    $m = max(0, intdiv($kcNow - $t, 60));
    return $m < 1 ? 'just now' : ($m < 60 ? $m.' min ago' : ($m < 1440 ? intdiv($m, 60).' h ago' : date('j M', $t)));
};
$kcState = function (array $c): array {
    $t = kfsDbTimestamp($c['last_synced'] ?? null);
    if (($c['last_status'] ?? '') === 'error') return ['kcBad', 'Failing', $t];
    if ($t === null || ($c['last_status'] ?? 'never') === 'never') return ['kcWarn', 'Not synced yet', $t];
    if (time() - $t > 3600) return ['kcWarn', 'Stale', $t];
    return ['kcOk', 'Synced', $t];
};
$kcCount = ['kcOk' => 0, 'kcWarn' => 0, 'kcBad' => 0];
foreach ($kcFeeds as $bySite) foreach ($bySite as $c) $kcCount[$kcState($c)[0]]++;
$kcLinked = array_sum($kcCount);
$kcSlots = count($rooms) * count($kcSites);
// Imported blocks that overlap a booking made here on the same room: the site may have sold a night we also sold.
$kcClash = [];
$kcReal = array_values(array_filter($confirmed ?? [], fn($b) => empty($b['is_external_block']) && empty($b['is_derived_inventory']) && empty($b['is_group_threshold']) && ($b['source'] ?? '') !== 'blocked'));
foreach ($confirmed ?? [] as $x) {
    if (empty($x['is_external_block']) || !empty($x['is_derived_inventory']) || ($x['check_out'] ?? '') < date('Y-m-d')) continue;
    foreach ($kcReal as $b) if ($b['room_id'] === $x['room_id'] && $b['check_in'] < $x['check_out'] && $x['check_in'] < $b['check_out'])
        $kcClash[] = [$x, $b];
}
$kcLastAt = kfsDbTimestamp($lastAutoSync ?? null);
?>
<div class="kbDesk kcPageTop"><div class="kbTitle"><h1>Channels</h1><?php if (userCan('bookings.edit')): ?><div class="kbQuick"><a class="kbBtn kbPrimary" href="admin.php?section=bookings&amp;quick=new">＋ New booking</a><button type="button" class="kbBtn" data-kb-book="block">Block dates</button></div><?php endif ?></div></div>
<section class="kbChannels" aria-labelledby="kcTitle">
<div class="kcHead">
<div><h2 id="kcTitle">Calendar links</h2>
<p><?= $kcLinked ?> of <?= $kcSlots ?> room calendars imported · last sync <?= kbText($kcAgo($kcLastAt)) ?><?php if ($kcCount['kcBad']): ?> · <b class="kcBadText"><?= $kcCount['kcBad'] ?> failing</b><?php endif ?></p></div>
<button type="button" class="kbBtn" id="syncBtn3" onclick="runSync()"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16M3 12a9 9 0 0 1 15.5-6.2L21 8M21 3v5h-5M3 21v-5h5"/></svg>Check calendars now</button>
<a class="kbBtn" href="#kbManage" data-kc-manage>Add or change feeds</a>
</div>
<div class="kcStats">
<span><b><?= $kcLinked ?> of <?= $kcSlots ?></b>Calendars imported</span>
<span><b><?= $kcCount['kcOk'] ?></b>Synced</span>
<span><b><?= $kcCount['kcWarn'] + $kcCount['kcBad'] ?></b>Need attention</span>
<span><b><?= count(array_filter(array_merge(...array_values(array_map(fn($x) => array_values((array)$x), (array)$icalUrls))))) ?></b>Export links</span>
</div>
<?php foreach ($kcClash as [$x, $b]): ?>
<button type="button" class="kcIssue" onclick="showBookingModal(<?= bookingJson($b) ?>)">⚠ <?= kbText(sourceName($x['source'] ?? 'ota')) ?> · <?= kbText(roomShort($x['room_id'])) ?> · <?= kbText(date('j M', strtotime($x['check_in']))) ?>–<?= kbText(date('j M', strtotime($x['check_out']))) ?> overlaps <?= kbText($b['guest_name'] ?: 'a booking') ?>. Review stay →</button>
<?php endforeach ?>
<?php foreach ($kcFeeds as $rid => $bySite) foreach ($bySite as $site => $c) if (($c['last_status'] ?? '') === 'error'): ?>
<p class="kcIssue kcIssueBad">✗ <?= kbText($kcSites[$site] ?? $site) ?> · <?= kbText(ROOM_IDS[$rid] ?? $rid) ?> could not be read<?= ($c['last_error'] ?? '') !== '' ? ': '.kbText(mb_substr((string)$c['last_error'], 0, 160)) : '' ?>. Existing stays are unchanged.</p>
<?php endif ?>
<div class="kcGrid" role="table" aria-label="Calendar sync by room and site" style="--kc-sites:<?= count($kcSites) ?>">
<div class="kcRow kcLabels" role="row"><span role="columnheader">Room</span><?php foreach ($kcSites as $label): ?><span role="columnheader"><?= kbText($label) ?></span><?php endforeach ?></div>
<?php foreach ($rooms as $rid => $rname): ?>
<div class="kcRow" role="row"><span class="kcRoom" role="rowheader"><?= kbText($rname) ?></span>
<?php foreach ($kcSites as $site => $label): $c = $kcFeeds[$rid][$site] ?? null; $url = $icalUrls[$site][$rid] ?? null; ?>
<div class="kcCell" role="cell"><small class="kcSite"><?= kbText($label) ?></small>
<?php if ($c): [$tone, $word, $t] = $kcState($c); ?>
<span class="kcChip <?= $tone ?>"<?= ($c['last_error'] ?? '') !== '' ? ' title="'.kbText($c['last_error']).'"' : '' ?>><?= kbText($word) ?><small><?= kbText($tone === 'kcBad' ? 'last good read '.$kcAgo($t) : $kcAgo($t)) ?></small></span>
<?php else: ?><a class="kcNone" href="#kbManage" data-kc-manage>Not imported · <u>add</u></a><?php endif ?>
<?php if ($url): ?><button type="button" class="kcCopy" data-kc-copy="<?= kbText($url) ?>">Copy our link</button><?php endif ?>
</div>
<?php endforeach ?>
</div>
<?php endforeach ?>
</div>
<p class="kcNote">Imports come from each site’s iCal export and run on the server schedule; “Synced” means we read the site’s calendar in the last hour. “Copy our link” gives the address each site should import so it sees our bookings. A site may take a few hours to pick up changes, so confirm on the site before accepting a clash.</p>
</section>
<details id="kbManage" class="kbManage"><summary>Add, change or remove feeds · setup guides for each site</summary>
<?php $kbChannelsOpen = true; ?>
