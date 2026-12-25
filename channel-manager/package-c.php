<?php
declare(strict_types=1);

require_once __DIR__ . '/package-c-service.php';
startSecureSession();
$user = requirePermission('settings');
header('Cache-Control: private, no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function pcEscape(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireValidCsrfToken($_POST['csrf_token'] ?? null);
    try {
        $action = (string)($_POST['action'] ?? '');
        $checked = array_filter((array)($_POST['checked'] ?? []), 'is_string');
        if ($action === 'reserve') {
            if (!in_array('request-only', $checked, true)) {
                throw new DomainException('Confirm the Airbnb booking settings first.');
            }
            $id = packageCReserve((string)($_POST['from'] ?? ''), (string)($_POST['to'] ?? ''), $user,
                in_array('pending-only', $checked, true));
            $message = "Hold #$id created. Refresh the affected calendars before accepting anything.";
        } elseif ($action === 'sync') {
            $results = withSyncLock(static fn() => runCalendarSync(), true);
            $failed = count(array_filter($results, static fn(array $r): bool => !$r['success']));
            $message = $failed ? "$failed calendar imports failed. Review Channels." : 'Calendar imports refreshed.';
        } else {
            $id = packageCReview((int)($_POST['id'] ?? 0), $action, $checked, $user);
            $message = $action === 'release' ? "Hold #$id released. Refresh all affected calendars."
                : "Hold #$id checked. No booking was accepted. Recheck Airbnb immediately before accepting.";
        }
        $_SESSION['pc_flash'] = [false,$message];
    } catch (DomainException | InvalidArgumentException $e) {
        $_SESSION['pc_flash'] = [true,$e->getMessage()];
    } catch (Throwable $e) {
        $_SESSION['pc_flash'] = [true,'Operation could not be completed. Check Channels and retry after any running sync finishes.'];
    }
    header('Location: package-c.php', true, 303);
    exit;
}

[$error,$message] = $_SESSION['pc_flash'] ?? [false,''];
unset($_SESSION['pc_flash']);
$problems = packageCFeedProblems();
$holds = packageCActiveHolds();
$today = date('Y-m-d');
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Package C | Kanchi Farm Stay PMS</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f6f1;color:#183729;font:16px/1.5 system-ui,sans-serif}
main{max-width:900px;margin:auto;padding:26px 16px 54px}a{color:#20543e}h1{font:600 2.1rem Georgia,serif;margin:20px 0 0}
h2{font-size:1.2rem;margin:0 0 .6rem}section,.notice{background:white;border:1px solid #d5dfd6;padding:20px;border-radius:14px;margin-top:18px}
.notice{background:#e2f2e5}.warning{background:#fff5df;border-color:#e7cd9f;color:#674416}button,input{font:inherit;padding:.6rem .85rem;border-radius:8px}
button{background:#21563d;color:white;border:none;cursor:pointer;font-weight:600}button:disabled{opacity:.5;cursor:not-allowed}
input{border:1px solid #96aa9f;max-width:100%}input[type=checkbox]{accent-color:#21563d;width:1.1rem;height:1.1rem;vertical-align:middle}
label{display:block;margin:.7rem 0}.row{display:flex;gap:12px;align-items:center;flex-wrap:wrap;justify-content:space-between}
small{color:#41584c}details{margin-top:1rem}summary{cursor:pointer;font-weight:600}.release{background:#863c29}
.rooms{display:grid;gap:.2rem 1rem;grid-template-columns:repeat(auto-fit,minmax(255px,1fr))}.rooms label{margin:.35rem 0}
</style></head>
<body><main>
<div class="row"><a href="admin.php?section=channels">← Channels</a>
<a href="https://www.airbnb.co.in/multicalendar" target="_blank" rel="noopener noreferrer">Airbnb calendars ↗</a>
<form method="post"><?= csrfField() ?><button name="action" value="sync">Sync now</button></form></div>
<h1>Package C shared inventory</h1>
<p>White Villa first floor, Pondside Retreat, Tranquil Retreat and Nature’s Nest</p>
<?php if ($message !== ''): ?><div role="status" class="notice <?= $error ? 'warning' : '' ?>"><?= pcEscape($message) ?></div><?php endif; ?>
<div class="notice warning"><strong>Request to Book only</strong>
<br>Keep Instant Book off for C. Airbnb refreshes calendars on its own schedule. This page cannot see live Airbnb settings or accept requests.
Never send a pre-approval or special offer before securing the rooms.</div>
<?php if ($problems): ?><section><h2>Check the calendar imports</h2>
Sync the feeds before placing a hold. Imports must be less than five minutes old.
<details><summary><?= count($problems) ?> feed checks need attention</summary>
<ul><?php foreach ($problems as $problem): ?><li><?= pcEscape($problem) ?></li><?php endforeach; ?></ul></details></section><?php endif; ?>
<section><h2>Hold dates for one Airbnb request</h2>
<p>A hold closes these rooms, A, B, the entire farm and direct sales of C until checkout or manual release. The hold leaves Airbnb C itself open.</p>
<form method="post"><?= csrfField() ?>
<div class="row"><label>Check-in <input type="date" name="from" min="<?= $today ?>" required></label>
<label>Checkout <input type="date" name="to" min="<?= $today ?>" required></label></div>
<label><input type="checkbox" name="checked[]" value="request-only" required> I verified that C requires approval and these dates match the pending request.</label>
<label><input type="checkbox" name="checked[]" value="pending-only"> Only if Airbnb shows C as blocked for these exact nights, I confirmed this pending request is the sole reason. Leave unchecked if uncertain.</label>
<button name="action" value="reserve" <?= $problems ? 'disabled' : '' ?>>Place inventory hold</button>
</form></section>
<h2 style="margin-top:2rem">Active holds (<?= count($holds) ?>)</h2>
<?php foreach ($holds as $h):
    $id = (int)$h['id'];
    $from = $h['check_in'];
    $to = $h['check_out'];
    $served = packageCExportTimes($id);
    $blocks = packageCReviewBlocks($from, $to, $h['token'], $served, getDB());
    $conflict = $blocks === null;
    $missing = array_filter(array_diff(packageCTargets(), array_keys($served)), 'packageCNeedsExport');
    $needsSync = packageCFeedProblems(max(array_merge([$h['created_at']], array_values($served))));
?>
<section><h2>#<?= $id ?> · <?= pcEscape($from) ?> → <?= pcEscape($to) ?></h2>
<?php if ($h['verified_at']): ?><small>Last staff check <?= pcEscape(date('d M Y, H:i T', kfsDbTimestamp($h['verified_at']))) ?>. Keep this hold through checkout if accepted.</small><?php endif; ?>
<?php if ($conflict): ?><p class="notice warning">A booking or block now overlaps this hold. It may be the accepted reservation. Reconcile the dates before taking further action.</p>
<?php elseif ($from >= $today): ?>
<p>Refresh the PMS feed on each affected listing. Check every night and any pending reservations. Then run <strong>Sync now</strong> here and complete the checks below. Keep the hold after acceptance, including after Airbnb imports the reservation.</p>
<p><small>Feed request times are in India time. A request does not prove Airbnb applied the closure.</small></p>
<?php if ($missing): ?><p class="notice warning">Waiting for <?= count($missing) ?> calendar feeds. Refresh each missing calendar on Airbnb.</p>
<?php elseif ($needsSync): ?><p class="notice warning"><?= pcEscape($needsSync[0]) ?> Sync after the calendar refreshes.</p><?php endif; ?>
<form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
<?php if ($blocks): ?>
<div class="notice warning"><strong>Verify why Airbnb closed each calendar.</strong>
Check the block details and reservations on Airbnb. Stop if there is another reason or you cannot verify the source.
<?php foreach ($blocks as $room): ?>
<label><input type="checkbox" name="checked[]" value="attributed-<?= pcEscape($room) ?>" required>
<?= pcEscape(ROOM_IDS[$room]) ?> is closed solely by <?= $room === KFS_PACKAGE_C ? 'this pending request' : 'this PMS hold or its linked Airbnb calendar' ?>.</label>
<?php endforeach; ?></div>
<?php endif; ?>
<div class="rooms"><?php foreach (packageCTargets() as $room): ?>
<div><label><input type="checkbox" name="checked[]" value="<?= pcEscape($room) ?>" required> <?= pcEscape(ROOM_IDS[$room]) ?> unavailable</label>
<?php if (isset($served[$room])): ?><small>Feed requested <?= pcEscape(date('d M, H:i:s T', kfsDbTimestamp($served[$room]))) ?></small>
<?php elseif (packageCNeedsExport($room)): ?><small>Waiting for feed request</small>
<?php else: ?><label><input type="checkbox" name="checked[]" value="unlisted-<?= pcEscape($room) ?>" required> No feed request. I confirmed this listing is unlisted.</label>
<?php endif; ?></div>
<?php endforeach; ?></div>
<label><input type="checkbox" name="checked[]" value="other-channels" required> I checked all other sales channels and found no conflicting reservations.</label>
<button name="action" value="verify" <?= ($missing || $needsSync) ? 'disabled' : '' ?>>Recheck inventory and record review</button>
</form>
<?php endif; ?>
<details><summary>Release a declined, expired or cancelled request</summary>
<form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
<label><input type="checkbox" name="checked[]" value="closed" required> I verified on Airbnb that the request is closed and there is no active reservation or offer for these dates.</label>
<button class="release" name="action" value="release">Release hold #<?= $id ?></button></form></details>
</section>
<?php endforeach; ?>
</main></body></html>
