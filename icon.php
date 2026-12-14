<?php
// Favicon of a host for the logged-in browser. The server fetches it once from
// the host itself (see cachedFavicon), so no favicon service learns your bookmarks.
// The browser only comes here for hosts whose icon is not stored yet (imported
// links, links from older versions); stored icons arrive with "load" as paths
// and are loaded as static files.
require_once 'functions.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    http_response_code(403);
    exit;
}
$isAdmin = sessionRole() === 'admin';
session_write_close(); // icons load in parallel; do not hold the session lock

$domain = (string)($_GET['d'] ?? '');
header('X-Content-Type-Options: nosniff');
if (!$isAdmin && !isBookmarkedHost($pdo, $domain)) {
    http_response_code(404);
    exit;
}
$file = cachedFavicon($pdo, $domain);
if (!$file) {
    header('Cache-Control: private, max-age=86400'); // a miss may be temporary
    http_response_code(404);
    exit;
}
header('Cache-Control: private, max-age=604800');
$types = ['ico' => 'image/x-icon', 'png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'avif' => 'image/avif'];
header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
readfile($file);
