<?php
require_once 'functions.php';
sendPrivacyHeaders();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    die("
    <div style='font-family: sans-serif; text-align: center; padding: 20px;'>
        <h3 style='color: #dc3545;'>❌ Unauthorized</h3>
        <p>Please log in to your main Visual Bookmarks app first.</p>
        <script>setTimeout(() => window.close(), 3000);</script>
    </div>
    ");
}

if (sessionRole() !== 'admin') {
    http_response_code(403);
    die("<div style='font-family: sans-serif; text-align: center; padding: 20px;'><h3 style='color: #dc3545;'>❌ Read-only access</h3><p>This login can view bookmarks but not save them.</p></div>");
}

// The session cookie also travels with links from foreign pages. Only the
// token from your own bookmarklet proves that you triggered the call.
if (!hash_equals(bookmarkletToken($pdo), (string)($_GET['token'] ?? ''))) {
    http_response_code(403);
    die("<div style='font-family: sans-serif; text-align: center; padding: 20px;'><h3 style='color: #dc3545;'>❌ Invalid token</h3><p>Please install the current bookmarklet from the admin dashboard.</p></div>");
}

$url = filter_var($_GET['url'] ?? '', FILTER_SANITIZE_URL);
$category = '';
$folder = ROOT_FOLDER;
$status = 'saving';
$message = '';

if (isValidBookmarkUrl($url)) {
    $stmt = $pdo->prepare("SELECT id FROM bookmarks WHERE url = ?");
    $stmt->execute([$url]);
    
    if ($stmt->fetch()) {
        $status = 'warning';
        $message = 'Already in your bookmarks!';
    } else {
        set_time_limit(90);
        $meta = fetchPageMeta($url);
        [$imagePath] = createPreview($url, $meta);
        cachedFavicon($pdo, urlHost($url));
        $title = htmlspecialchars($meta['title'] ?? (string)parse_url($url, PHP_URL_HOST));
        
        $stmt = $pdo->prepare("INSERT INTO bookmarks (title, url, image, category, folder) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$title, $url, $imagePath, $category, $folder]);
        placeInFolder($pdo, 'bookmarks', $folder, [(int)$pdo->lastInsertId()]);

        $status = 'success';
        $message = 'Saved successfully!';
    }
} else {
    $status = 'error';
    $message = 'Invalid URL.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="referrer" content="no-referrer">
    <title>Saving Bookmark...</title>
    <link href="vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
</head>
<body class="d-flex align-items-center justify-content-center vh-100 bg-light text-center">
    <div>
        <?php if ($status === 'success'): ?>
            <h3 class="text-success mb-3">✅ <?php echo $message; ?></h3>
            <p class="text-muted small">Closing window...</p>
            <script>setTimeout(() => window.close(), 1500);</script>
        <?php elseif ($status === 'warning'): ?>
            <h3 class="text-warning mb-3">⚠️ <?php echo $message; ?></h3>
            <p class="text-muted small">Closing window...</p>
            <script>setTimeout(() => window.close(), 1500);</script>
        <?php else: ?>
            <h3 class="text-danger mb-3">❌ <?php echo $message; ?></h3>
            <p class="text-muted small">You can close this window.</p>
        <?php endif; ?>
    </div>
</body>
</html>