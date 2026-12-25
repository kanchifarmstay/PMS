<?php
// Photos and videos for each stay and the Activities page (kfs-b/pages.js → Photos & videos).
// Staff session, the settings permission and the page's CSRF token on every call; an audit row for every
// change. Files arrive in 1 MB pieces (shared hosts cap request sizes), are checked by their content,
// re-encoded when the server can, and stored under /media with random names. The website reads
// /media/manifest.json, which lists uploads, hidden built-in photos and the order staff chose.
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../security.php';
startSecureSession();
require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const KM_TARGETS = [
    'wooden-cottage' => 'Wooden Cottage', 'wooden-villa' => 'Wooden Villa', 'natures-nest' => "Nature's Nest",
    'tranquil-retreat' => 'Tranquil Retreat', 'pondside-retreat' => 'Pondside Retreat', 'white-villa' => 'White Villa Room 1',
    'white-villa-room-2' => 'White Villa Room 2', 'white-villa-full-floor' => 'White Villa, whole floor', 'tree-house' => 'Tree House',
    'tent' => 'Tent', 'farm' => 'Activities page',
];
const KM_CHUNK = 1048576;            // bytes per piece
const KM_IMAGE_MAX = 6291456;        // a resized photo is far smaller; this only stops abuse
const KM_THUMB_MAX = 1048576;
const KM_VIDEO_MAX = 157286400;      // 150 MB
const KM_PER_TARGET = 60;
const KM_LONG_EDGE = 1600;           // the same size as the built-in photos
const KM_THUMB_EDGE = 480;

function kmOut(array $body, int $code = 200): never { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function kmFail(string $message, int $code = 400): never { kmOut(['error' => $message], $code); }
function kmRoot(): string { return defined('KFS_MEDIA_DIR') ? (string)KFS_MEDIA_DIR : dirname(__DIR__, 2) . '/media'; }
/** Unfinished uploads live outside the web root, beside the database. */
function kmIncoming(): string { return (defined('DB_PATH') ? dirname((string)DB_PATH) : sys_get_temp_dir()) . '/media-incoming'; }
function kmTarget(mixed $t): string { $t = (string)$t; if (!isset(KM_TARGETS[$t])) kmFail('Choose a stay or the Activities page.'); return $t; }
function kmKey(mixed $k): string { $k = (string)$k; if (!preg_match('/^(u:[a-f0-9]{32}|b:[a-z0-9-]{1,80})$/', $k)) kmFail('Unknown photo.'); return $k; }
function kmId(mixed $id): string { $id = (string)$id; if (!preg_match('/^[a-f0-9]{32}$/', $id)) kmFail('Unknown upload.'); return $id; }

function kmPrepareRoot(): string {
    $root = kmRoot();
    if (!is_dir($root) && !mkdir($root, 0755, true) && !is_dir($root)) kmFail('The media folder could not be created.', 500);
    // Uploaded names are random hex with a fixed photo or video extension, so no script can land here; this
    // is a second wall. Only one widely allowed rule: Options or handler lines can make a strict host refuse
    // to serve the whole folder.
    $rules = "<FilesMatch \"\\.(?i:php[0-9]?|phtml|phar|pl|py|cgi|sh|shtml|htaccess)$\">\n  Require all denied\n</FilesMatch>\n";
    if (@file_get_contents($root . '/.htaccess') !== $rules) file_put_contents($root . '/.htaccess', $rules);
    return $root;
}

/** Read, change and write the manifest under one lock, so two staff saving at once cannot lose a change. */
function kmChange(callable $fn): array {
    $root = kmPrepareRoot();
    $lock = fopen($root . '/.manifest.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) kmFail('Another change is being saved. Try again.', 503);
    try {
        $book = kmRead();
        $book = $fn($book);
        $tmp = $root . '/.manifest.' . bin2hex(random_bytes(6)) . '.tmp';
        file_put_contents($tmp, json_encode($book ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $root . '/manifest.json');
        return $book;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function kmRead(): array {
    $raw = @file_get_contents(kmRoot() . '/manifest.json');
    $book = $raw === false ? [] : json_decode($raw, true);
    return is_array($book) ? $book : [];
}
function kmTargetOf(array $book, string $t): array {
    $x = $book[$t] ?? [];
    return ['uploads' => array_values($x['uploads'] ?? []), 'hidden' => array_values($x['hidden'] ?? []), 'order' => array_values($x['order'] ?? [])];
}
function kmCleanIncoming(): void {
    foreach (glob(kmIncoming() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) < time() - 86400) { array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir); }
    }
}

/**
 * Check a photo by its content and, when GD is available, re-encode it (which also drops anything hidden
 * in the file) and shrink it to the long edge. Returns [bytes, extension, width, height].
 */
function kmImage(string $bytes, int $edge): array {
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) throw new InvalidArgumentException('That file is not a photo this site can show.');
    [$w, $h] = $info;
    if ($w < 1 || $h < 1 || $w > 12000 || $h > 12000) throw new InvalidArgumentException('That photo has an unusual size.');
    if (function_exists('imagecreatefromstring') && (function_exists('imagewebp') || function_exists('imagejpeg'))) {
        $src = @imagecreatefromstring($bytes);
        if (!$src) throw new InvalidArgumentException('That photo could not be read.');
        $scale = min(1, $edge / max($w, $h));
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        $webp = function_exists('imagewebp');
        $webp ? imagewebp($out, null, 82) : imagejpeg($out, null, 85);
        $data = (string)ob_get_clean();

        return [$data, $webp ? 'webp' : 'jpg', $nw, $nh];
    }
    // No GD on this server: the browser already resized it; refuse anything that slipped past.
    if (max($w, $h) > $edge + 32 || $info[2] === IMAGETYPE_PNG) throw new InvalidArgumentException('That photo was not resized. Reload the page and try again.');
    return [$bytes, $info[2] === IMAGETYPE_WEBP ? 'webp' : 'jpg', $w, $h];
}
function kmVideoExt(string $path): string {
    $head = (string)file_get_contents($path, false, null, 0, 16);
    if (substr($head, 4, 4) === 'ftyp') return 'mp4';
    if (substr($head, 0, 4) === "\x1A\x45\xDF\xA3") return 'webm';
    throw new InvalidArgumentException('That file is not an MP4 or WebM video.');
}

if (empty($_SESSION['admin_logged_in']) || !currentUser()) kmFail('Your session has ended. Sign in again.', 401);
if (!validateCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) kmFail('This page is out of date. Reload it and try again.', 403);
if (!userCan('settings')) kmFail('Your role cannot change photos.', 403);
$method = $_SERVER['REQUEST_METHOD'];
$action = (string)($_GET['action'] ?? '');
if ($action !== 'list' && $method !== 'POST') kmFail('Use POST for changes.', 405);
$user = currentUser();
$in = ($method === 'POST' && $action !== 'chunk') ? json_decode((string)file_get_contents('php://input'), true) : $_GET;
if (!is_array($in)) kmFail('Unreadable request.');

switch ($action) {

case 'list':
    kmOut(['media' => (object)kmRead(), 'targets' => KM_TARGETS, 'limits' => ['chunk' => KM_CHUNK, 'videoMB' => KM_VIDEO_MAX / 1048576, 'perTarget' => KM_PER_TARGET]]);

case 'begin': {
    $t = kmTarget($in['target'] ?? '');
    $kind = ($in['kind'] ?? '') === 'video' ? 'video' : 'image';
    $main = (int)($in['size'] ?? 0); $thumb = (int)($in['thumbSize'] ?? 0);
    if ($main < 1 || $main > ($kind === 'video' ? KM_VIDEO_MAX : KM_IMAGE_MAX)) kmFail($kind === 'video' ? 'Videos can be up to 150 MB.' : 'That photo is too large.');
    if ($thumb < 1 || $thumb > KM_THUMB_MAX) kmFail('The preview image is missing.');
    if (count(kmTargetOf(kmRead(), $t)['uploads']) >= KM_PER_TARGET) kmFail('This page already has ' . KM_PER_TARGET . ' uploads. Remove some first.');
    $alt = trim(preg_replace('/\s+/u', ' ', (string)($in['alt'] ?? '')) ?? '');
    $alt = mb_substr($alt !== '' ? $alt : KM_TARGETS[$t] . ($kind === 'video' ? ' video' : ' photo'), 0, 200);
    kmCleanIncoming();
    $id = bin2hex(random_bytes(16));
    $dir = kmIncoming() . '/' . $id;
    if (!mkdir($dir, 0700, true)) kmFail('The upload could not start.', 500);
    file_put_contents($dir . '/meta.json', json_encode(['user' => $user['id'] ?? null, 'target' => $t, 'kind' => $kind, 'alt' => $alt, 'main' => $main, 'thumb' => $thumb]));
    kmOut(['upload' => $id, 'chunk' => KM_CHUNK]);
}

case 'chunk': {
    $id = kmId($in['upload'] ?? '');
    $part = ($in['part'] ?? '') === 'thumb' ? 'thumb' : 'main';
    $offset = (int)($in['offset'] ?? -1);
    $dir = kmIncoming() . '/' . $id;
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta) || ($meta['user'] ?? null) !== ($user['id'] ?? null)) kmFail('That upload has expired. Start again.', 404);
    $body = (string)file_get_contents('php://input');
    if ($body === '' || strlen($body) > KM_CHUNK) kmFail('Upload piece missing or too large.');
    $file = $dir . '/' . $part; clearstatcache();
    $have = is_file($file) ? filesize($file) : 0;
    if ($offset + strlen($body) <= $have) kmOut(['received' => $have]);          // a retried piece we already have
    if ($offset !== $have) kmOut(['error' => 'Upload out of step.', 'received' => $have], 409);
    if ($have + strlen($body) > (int)$meta[$part]) kmFail('The file is larger than announced.');
    file_put_contents($file, $body, FILE_APPEND | LOCK_EX);
    touch($dir);
    kmOut(['received' => $have + strlen($body)]);
}

case 'finish': {
    $id = kmId($in['upload'] ?? '');
    $dir = kmIncoming() . '/' . $id;
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta) || ($meta['user'] ?? null) !== ($user['id'] ?? null)) kmFail('That upload has expired. Start again.', 404);
    clearstatcache();
    foreach (['main', 'thumb'] as $p) if (!is_file("$dir/$p") || filesize("$dir/$p") !== (int)$meta[$p]) kmFail('The upload is incomplete. Try again.');
    $t = (string)$meta['target']; $kind = (string)$meta['kind'];
    // Check everything first; only a file that passes gets a place under /media.
    try {
        [$thumbBytes, $thumbExt, $tw, $th] = kmImage((string)file_get_contents("$dir/thumb"), KM_THUMB_EDGE);
        if ($kind === 'video') { $ext = kmVideoExt("$dir/main"); [$w, $h] = [$tw, $th]; $bytes = null; }
        else [$bytes, $ext, $w, $h] = kmImage((string)file_get_contents("$dir/main"), KM_LONG_EDGE);
    } catch (InvalidArgumentException $e) {
        array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir);
        kmFail($e->getMessage());
    }
    $folder = kmPrepareRoot() . '/' . $t;
    if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) kmFail('The media folder could not be created.', 500);
    if ($bytes === null ? !rename("$dir/main", "$folder/$id.$ext") : file_put_contents("$folder/$id.$ext", $bytes) === false) kmFail('Saving the file failed.', 500);
    file_put_contents("$folder/$id-thumb.$thumbExt", $thumbBytes);
    array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir);
    $item = ['id' => $id, 'kind' => $kind, 'src' => "/media/$t/$id.$ext", 'thumb' => "/media/$t/$id-thumb.$thumbExt",
        'alt' => (string)$meta['alt'], 'w' => $w, 'h' => $h, 'at' => gmdate('c')];
    $book = kmChange(function (array $book) use ($t, $item) { $x = kmTargetOf($book, $t); $x['uploads'][] = $item; $book[$t] = $x; return $book; });
    kfsAudit('media_added', 'media', $t, $kind . ' · ' . $item['alt']);
    kmOut(['message' => ($kind === 'video' ? 'Video' : 'Photo') . ' added to ' . KM_TARGETS[$t], 'item' => $item, 'media' => (object)$book]);
}

case 'remove': {
    $t = kmTarget($in['target'] ?? ''); $key = kmKey($in['key'] ?? '');
    $gone = null;
    $book = kmChange(function (array $book) use ($t, $key, &$gone) {
        $x = kmTargetOf($book, $t);
        if (str_starts_with($key, 'u:')) {
            $id = substr($key, 2);
            foreach ($x['uploads'] as $i => $u) if (($u['id'] ?? '') === $id) { $gone = $u; array_splice($x['uploads'], $i, 1); break; }
            if (!$gone) kmFail('That upload was already removed.', 404);
        } elseif (!in_array($key, $x['hidden'], true)) $x['hidden'][] = $key;
        $x['order'] = array_values(array_filter($x['order'], fn($k) => $k !== $key || str_starts_with($key, 'b:')));
        $book[$t] = $x; return $book;
    });
    if ($gone) foreach ([$gone['src'], $gone['thumb']] as $url) {
        // Only ever delete files this endpoint created: /media/<target>/<32 hex>[-thumb].<ext>
        if (preg_match('#^/media/' . preg_quote($t, '#') . '/([a-f0-9]{32}(-thumb)?\.(webp|jpg|mp4|webm))$#', (string)$url, $m)) @unlink(kmRoot() . "/$t/" . $m[1]);
    }
    kfsAudit('media_removed', 'media', $t, $gone ? 'upload · ' . ($gone['alt'] ?? '') : 'hid ' . substr($key, 2));
    kmOut(['message' => $gone ? 'Removed from the website and deleted' : 'Hidden from the website. It is listed under “Hidden from the website” below.', 'media' => (object)$book]);
}

case 'restore': {
    $t = kmTarget($in['target'] ?? ''); $key = kmKey($in['key'] ?? '');
    $book = kmChange(function (array $book) use ($t, $key) { $x = kmTargetOf($book, $t); $x['hidden'] = array_values(array_diff($x['hidden'], [$key])); $book[$t] = $x; return $book; });
    kfsAudit('media_restored', 'media', $t, substr($key, 2));
    kmOut(['message' => 'Back on the website', 'media' => (object)$book]);
}

case 'order': {
    $t = kmTarget($in['target'] ?? '');
    $order = $in['order'] ?? null;
    if (!is_array($order) || count($order) > 400) kmFail('Unreadable order.');
    $order = array_values(array_unique(array_map('kmKey', $order)));
    $book = kmChange(function (array $book) use ($t, $order) { $x = kmTargetOf($book, $t); $x['order'] = $order; $book[$t] = $x; return $book; });
    kfsAudit('media_order', 'media', $t, count($order) . ' items');
    kmOut(['message' => 'Order saved', 'media' => (object)$book]);
}

default:
    kmFail('Unknown action.', 404);
}
