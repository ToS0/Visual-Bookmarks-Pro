<?php
// Session cookie: not readable by scripts and not sent along with cross-site
// POST requests, so foreign pages cannot drive the API with your session.
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => isHttps()]);
session_start();

function isHttps() {
    return ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

// --- SECURITY CONFIGURATION ---
$MASTER_PASSWORD = 'admin'; // <-- CHANGE THIS TO YOUR SECURE PASSWORD
$VIEW_PASSWORD = '';        // optional: password for read-only guests, empty = no guest access
// ------------------------------

// Role a password logs in as: 'admin' with the master password, 'viewer' with
// the view password, null if it matches neither.
function loginRole(string $password) {
    global $MASTER_PASSWORD;
    $view = (string)($GLOBALS['VIEW_PASSWORD'] ?? '');
    if (hash_equals($MASTER_PASSWORD, $password)) return 'admin';
    if ($view !== '' && hash_equals($view, $password)) return 'viewer';
    return null;
}

// Role of the current session, null if not logged in. Sessions from before the
// view password existed carry no role; only the master password could open them.
function sessionRole() {
    if (($_SESSION['logged_in'] ?? false) !== true) return null;
    return ($_SESSION['role'] ?? 'admin') === 'viewer' ? 'viewer' : 'admin';
}

$screenshotDir = __DIR__ . '/screenshots/';
$dbFile = __DIR__ . '/database.sqlite';

if (!is_dir($screenshotDir)) {
    mkdir($screenshotDir, 0777, true);
}

// Favicons fetched by the server, see cachedFavicon()
$iconDir = __DIR__ . '/icons/';
if (!is_dir($iconDir)) {
    mkdir($iconDir, 0755, true);
}

// The browser may only load from this server: no CDN, no favicon or image
// services that would learn your IP address and your bookmarks.
function sendPrivacyHeaders() {
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
}

// From PHP 8.4 on the SQLite connection is a Pdo\Sqlite, whose createCollation()
// replaces PDO::sqliteCreateCollation(); 8.5 deprecates the old name, and the
// notice would end up inside the JSON responses.
$pdo = class_exists('Pdo\Sqlite') ? new Pdo\Sqlite('sqlite:' . $dbFile) : new PDO('sqlite:' . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($pdo instanceof Pdo\Sqlite) $pdo->createCollation('NAMES', 'nameCompare');
else $pdo->sqliteCreateCollation('NAMES', 'nameCompare');

// Base bookmarks table
$pdo->exec("CREATE TABLE IF NOT EXISTS bookmarks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT,
    url TEXT,
    image TEXT,
    category TEXT,
    views INTEGER DEFAULT 0,
    added_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

// Apply dynamic upgrades safely
try { $pdo->exec("ALTER TABLE bookmarks ADD COLUMN views INTEGER DEFAULT 0"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE bookmarks ADD COLUMN folder TEXT DEFAULT 'Uncategorized'"); } catch (Exception $e) {}

// Create dedicated Folders table for desktop-like functionality
$pdo->exec("CREATE TABLE IF NOT EXISTS folders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT UNIQUE
)");

// Migrate any existing folders into the new table
$pdo->exec("INSERT OR IGNORE INTO folders (name) SELECT DISTINCT folder FROM bookmarks WHERE folder != '' AND folder != 'Uncategorized'");

// Order inside a folder, see folderOrder(): folders.sort is the sort mode of a
// folder (NULL: the same as its parent), position the place of a link or
// folder in the custom order of the folder it is in (NULL: never placed).
try { $pdo->exec("ALTER TABLE folders ADD COLUMN sort TEXT"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE folders ADD COLUMN position INTEGER"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE bookmarks ADD COLUMN position INTEGER"); } catch (Exception $e) {}

$pdo->exec("CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT)");

// Site icons, one row per host, see cachedFavicon(): file is the name of the
// stored image in the icon folder, '' when the host has none; checked_at is the
// time of the last fetch.
$pdo->exec("CREATE TABLE IF NOT EXISTS favicons (host TEXT PRIMARY KEY, file TEXT NOT NULL DEFAULT '', checked_at INTEGER NOT NULL DEFAULT 0)");

// Random secret per installation, created on first use and kept in settings.
function appSecret(PDO $pdo, $key) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ?");
    $stmt->execute([$key]);
    $secret = $stmt->fetchColumn();
    if (!$secret) {
        $secret = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES (?, ?)")->execute([$key, $secret]);
    }
    return $secret;
}

// Secret part of the bookmarklet URL, so that save.php only stores links sent
// by your own bookmarklet and not by any page that opens save.php.
function bookmarkletToken(PDO $pdo) {
    return appSecret($pdo, 'bookmarklet_token');
}

// Only http and https: FILTER_VALIDATE_URL alone also accepts javascript: URLs.
function isValidBookmarkUrl($url) {
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
}

// Deletes a stored preview image, but only files inside the screenshot folder.
function deleteScreenshot($image) {
    global $screenshotDir;
    $file = realpath(__DIR__ . '/' . $image);
    $dir = realpath($screenshotDir);
    if ($file && $dir && str_starts_with($file, $dir . DIRECTORY_SEPARATOR) && is_file($file)) {
        @unlink($file);
    }
}

// --- Nested folders ---
// A folder is addressed by its full path, e.g. "Music/Live". Each segment is
// stored HTML-escaped like every other text of the app. The root is 'Uncategorized'.
const ROOT_FOLDER = 'Uncategorized';

// Turns user input (raw text, segments separated by "/") into a stored path.
function folderPathFromInput($raw) {
    $parts = [];
    foreach (explode('/', (string)$raw) as $segment) {
        $segment = trim($segment);
        if ($segment !== '') $parts[] = htmlspecialchars($segment);
    }
    $path = implode('/', $parts);
    return ($path === '' || $path === ROOT_FOLDER) ? ROOT_FOLDER : $path;
}

function parentFolderPath($path) {
    $pos = strrpos($path, '/');
    return $pos === false ? ROOT_FOLDER : substr($path, 0, $pos);
}

function folderBaseName($path) {
    $pos = strrpos($path, '/');
    return $pos === false ? $path : substr($path, $pos + 1);
}

// Creates the folder and every folder above it.
function ensureFolderPath(PDO $pdo, $path) {
    if ($path === ROOT_FOLDER) return;
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO folders (name) VALUES (?)");
    $prefix = '';
    foreach (explode('/', $path) as $segment) {
        $prefix = $prefix === '' ? $segment : "$prefix/$segment";
        $stmt->execute([$prefix]);
        if ($stmt->rowCount()) placeInFolder($pdo, 'folders', parentFolderPath($prefix), [$prefix]);
    }
}

// Upper levels can be missing when bookmarks reference a path the folder table lacks.
function repairFolderAncestors(PDO $pdo) {
    $known = [];
    foreach ($pdo->query("SELECT name FROM folders")->fetchAll(PDO::FETCH_COLUMN) as $name) $known[(string)$name] = true;
    foreach (array_keys($known) as $name) {
        $parent = parentFolderPath((string)$name);
        if ($parent !== ROOT_FOLDER && !isset($known[$parent])) {
            ensureFolderPath($pdo, $parent);
            $known[$parent] = true;
        }
    }
}

// SQL condition "column is the folder or lies below it". substr instead of LIKE
// keeps % and _ in folder names literal. Bind with subtreeParams().
function subtreeSql($column) {
    return "($column = ? OR substr($column, 1, length(?) + 1) = ? || '/')";
}

function subtreeParams($path) {
    return [$path, $path, $path];
}

function folderExists(PDO $pdo, $path) {
    $stmt = $pdo->prepare("SELECT 1 FROM folders WHERE name = ?");
    $stmt->execute([$path]);
    return (bool)$stmt->fetchColumn();
}

// Renames or moves a folder together with its subfolders and bookmarks.
// Returns an error message or null on success.
function moveFolder(PDO $pdo, $old, $new) {
    if ($old === ROOT_FOLDER || $new === ROOT_FOLDER) return 'Invalid folder.';
    if (!folderExists($pdo, $old)) return 'Folder not found.';
    if ($new === $old) return null;
    if (str_starts_with($new, $old . '/')) return 'A folder cannot be moved into itself.';

    $taken = $pdo->prepare("SELECT 1 FROM folders WHERE " . subtreeSql('name') . " LIMIT 1");
    $taken->execute(subtreeParams($new));
    if ($taken->fetchColumn()) return 'A folder with this name already exists there.';
    // A folder moved elsewhere keeps its sort mode, also one it had from its old parent
    $newParent = parentFolderPath($new);
    $keepSort = parentFolderPath($old) !== $newParent ? effectiveSort($pdo, $old) : null;

    $pdo->beginTransaction();
    try {
        ensureFolderPath($pdo, $newParent);
        $params = array_merge([$new, $old], subtreeParams($old));
        $pdo->prepare("UPDATE folders SET name = ? || substr(name, length(?) + 1) WHERE " . subtreeSql('name'))->execute($params);
        $pdo->prepare("UPDATE bookmarks SET folder = ? || substr(folder, length(?) + 1) WHERE " . subtreeSql('folder'))->execute($params);
        if ($keepSort !== null) {
            $pdo->prepare("UPDATE folders SET sort = ? WHERE name = ? AND sort IS NULL")->execute([$keepSort, $new]);
            placeInFolder($pdo, 'folders', $newParent, [$new]);
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return 'Database error.';
    }
    return null;
}

// Deletes a folder with all subfolders and bookmarks in them.
function deleteFolder(PDO $pdo, $path) {
    if ($path === ROOT_FOLDER || !folderExists($pdo, $path)) return ['error' => 'Folder not found.'];

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT image FROM bookmarks WHERE " . subtreeSql('folder'));
        $stmt->execute(subtreeParams($path));
        $images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $delBookmarks = $pdo->prepare("DELETE FROM bookmarks WHERE " . subtreeSql('folder'));
        $delBookmarks->execute(subtreeParams($path));
        $delFolders = $pdo->prepare("DELETE FROM folders WHERE " . subtreeSql('name'));
        $delFolders->execute(subtreeParams($path));
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return ['error' => 'Database error.'];
    }
    foreach ($images as $image) deleteScreenshot($image);
    return ['bookmarks' => $delBookmarks->rowCount(), 'folders' => $delFolders->rowCount()];
}

// --- Sort order per folder ---
// Every folder has a sort mode for its subfolders and links: custom (the
// positions set by drag and drop), name, views or date (newest first). A
// folder without a mode of its own (folders.sort NULL) follows its parent;
// Home keeps its mode in settings (root_sort). Subfolders always come before
// the links.
const SORT_MODES = ['custom', 'name', 'views', 'date'];
const DEFAULT_SORT = 'date';

// Comparison for sorting by name, also the SQLite collation NAMES: entities
// decoded, case and accents ignored (ä = a, ß = ss), numbers in natural order.
const NAME_FOLD = [
    'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'a', 'Ö' => 'o', 'Ü' => 'u', 'ß' => 'ss',
    'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Å' => 'a',
    'æ' => 'ae', 'Æ' => 'ae', 'ç' => 'c', 'Ç' => 'c', 'ñ' => 'n', 'Ñ' => 'n', 'œ' => 'oe', 'Œ' => 'oe',
    'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
    'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
    'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ø' => 'o',
    'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'Ý' => 'y',
];
function nameCompare($a, $b): int {
    $key = fn($s) => strtolower(strtr(html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), NAME_FOLD));
    return strnatcmp($key($a), $key($b));
}

function validSort($mode) { return in_array($mode, SORT_MODES, true) ? $mode : null; }

function rootSort(PDO $pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'root_sort'");
    $stmt->execute();
    return validSort($stmt->fetchColumn()) ?? DEFAULT_SORT;
}

function storeSort(PDO $pdo, $path, $mode) {
    if ($path === ROOT_FOLDER) $pdo->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES ('root_sort', ?)")->execute([$mode]);
    else $pdo->prepare("UPDATE folders SET sort = ? WHERE name = ?")->execute([$mode, $path]);
}

// Mode a folder sorts by: its own, else the nearest one above it.
function effectiveSort(PDO $pdo, $path) {
    $stmt = $pdo->prepare("SELECT sort FROM folders WHERE name = ?");
    for ($p = (string)$path; $p !== ROOT_FOLDER; $p = parentFolderPath($p)) {
        $stmt->execute([$p]);
        if ($mode = validSort($stmt->fetchColumn())) return $mode;
    }
    return rootSort($pdo);
}

// SQL conditions with their parameters: the links directly in a folder, the
// folders directly inside it, and every folder below it.
function directLinksSql($folder) {
    return $folder === ROOT_FOLDER ? ["(folder = ? OR folder = '' OR folder IS NULL)", [ROOT_FOLDER]] : ['folder = ?', [$folder]];
}
function childFoldersSql($parent) {
    return $parent === ROOT_FOLDER ? ["instr(name, '/') = 0", []]
        : ["substr(name, 1, length(?) + 1) = ? || '/' AND instr(substr(name, length(?) + 2), '/') = 0", [$parent, $parent, $parent]];
}
function belowFolderSql($parent) {
    return $parent === ROOT_FOLDER ? ['1 = 1', []] : ["substr(name, 1, length(?) + 1) = ? || '/'", [$parent, $parent]];
}

// Stored folder of a link; old rows may have '' or NULL for Home.
function linkFolder($folder) { $folder = (string)$folder; return $folder === '' ? ROOT_FOLDER : $folder; }

// ORDER BY clause for the links of a folder. In the custom order links that
// were never placed come first, so new links show up at the start.
function bookmarkOrderSql($mode) {
    return match ($mode) {
        'custom' => 'position IS NOT NULL, position, added_at DESC, id DESC',
        'name' => 'title COLLATE NAMES, id',
        'views' => 'views DESC, added_at DESC, id DESC',
        default => 'added_at DESC, id DESC',
    };
}

// The same order in PHP, for link rows with id, title, views, added_at and position.
function linkComparator($mode) {
    $date = fn($a, $b) => [$b['added_at'], (int)$b['id']] <=> [$a['added_at'], (int)$a['id']];
    return match ($mode) {
        'custom' => fn($a, $b) => [$a['position'] !== null, $a['position']] <=> [$b['position'] !== null, $b['position']] ?: $date($a, $b),
        'name' => fn($a, $b) => nameCompare($a['title'], $b['title']) ?: (int)$a['id'] <=> (int)$b['id'],
        'views' => fn($a, $b) => (int)$b['views'] <=> (int)$a['views'] ?: $date($a, $b),
        default => $date,
    };
}

// Subfolders in the order of a mode: views and date go by the whole subtree
// (its clicks together, its newest link), name breaks ties.
function sortFolderNames(array $names, $mode, array $info) {
    $byName = fn($a, $b) => nameCompare(folderBaseName($a), folderBaseName($b));
    usort($names, match ($mode) {
        'custom' => fn($a, $b) => [$info[$a]['position'] !== null, $info[$a]['position']] <=> [$info[$b]['position'] !== null, $info[$b]['position']] ?: $byName($a, $b),
        'views' => fn($a, $b) => $info[$b]['views'] <=> $info[$a]['views'] ?: $byName($a, $b),
        'date' => fn($a, $b) => strcmp($info[$b]['newest'], $info[$a]['newest']) ?: $byName($a, $b),
        default => $byName,
    });
    return $names;
}

// Every folder with its mode and its subfolders in display order:
// modes: stored path (and ROOT_FOLDER) => mode it is shown in,
// children: path => direct subfolders in order,
// info: path => position, count (links directly inside), views and newest
// (both for the whole subtree).
// $override shows single folders in another mode for this request only
// (guests, searches); their subfolders still follow the stored mode.
function folderOrder(PDO $pdo, array $override = []) {
    $info = [ROOT_FOLDER => ['sort' => rootSort($pdo), 'position' => null, 'count' => 0, 'views' => 0, 'newest' => '']];
    $children = [];
    $rows = $pdo->query("SELECT f.name, f.sort, f.position, COUNT(b.id) AS count, COALESCE(SUM(b.views), 0) AS views, COALESCE(MAX(b.added_at), '') AS newest
        FROM folders f LEFT JOIN bookmarks b ON b.folder = f.name GROUP BY f.name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $name = (string)$r['name'];
        if ($name === '' || $name === ROOT_FOLDER) continue;
        $info[$name] = ['sort' => validSort($r['sort']), 'position' => $r['position'] === null ? null : (int)$r['position'],
            'count' => (int)$r['count'], 'views' => (int)$r['views'], 'newest' => (string)$r['newest']];
        $children[parentFolderPath($name)][] = $name;
    }
    $modes = [];
    // Depth first: the mode comes down from the parent, the totals go up
    $walk = function ($path, $inherited) use (&$walk, &$info, &$children, &$modes, $override) {
        $own = $info[$path]['sort'] ?? $inherited;
        $modes[$path] = $override[$path] ?? $own;
        foreach ($children[$path] ?? [] as $c) {
            $walk($c, $own);
            $info[$path]['views'] += $info[$c]['views'];
            $info[$path]['newest'] = max($info[$path]['newest'], $info[$c]['newest']);
        }
        if (isset($children[$path])) $children[$path] = sortFolderNames($children[$path], $modes[$path], $info);
    };
    $walk(ROOT_FOLDER, DEFAULT_SORT);
    return ['modes' => $modes, 'children' => $children, 'info' => $info];
}

// All folders in tree order (each followed by its subfolders) with the number
// of links directly inside, as load returns them.
function folderList(array $order) {
    $out = [];
    $walk = function ($path) use (&$walk, &$out, $order) {
        foreach ($order['children'][$path] ?? [] as $c) {
            $out[] = ['name' => $c, 'count' => $order['info'][$c]['count']];
            $walk($c);
        }
    };
    $walk(ROOT_FOLDER);
    return $out;
}

// Ids of the links directly in a folder, in the order of a mode.
function folderLinkIds(PDO $pdo, $folder, $mode) {
    [$cond, $params] = directLinksSql($folder);
    $stmt = $pdo->prepare("SELECT id FROM bookmarks WHERE $cond ORDER BY " . bookmarkOrderSql($mode));
    $stmt->execute($params);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Numbers links (ids) or folders (stored paths) 0, 1, 2 … in the given order.
function storePositions(PDO $pdo, $table, array $keys) {
    $stmt = $pdo->prepare($table === 'folders' ? "UPDATE folders SET position = ? WHERE name = ?" : "UPDATE bookmarks SET position = ? WHERE id = ?");
    foreach (array_values($keys) as $i => $key) $stmt->execute([$i, $key]);
}

// Links (ids) or folders (stored paths) that just arrived in a folder: at its
// start in the given order if it keeps a custom order, else without a place.
function placeInFolder(PDO $pdo, $table, $folder, array $keys) {
    $set = $pdo->prepare($table === 'folders' ? "UPDATE folders SET position = ? WHERE name = ?" : "UPDATE bookmarks SET position = ? WHERE id = ?");
    foreach ($keys as $key) $set->execute([null, $key]);
    if (!$keys || effectiveSort($pdo, $folder) !== 'custom') return;
    [$cond, $params] = $table === 'folders' ? childFoldersSql($folder) : directLinksSql($folder);
    $min = $pdo->prepare("SELECT COALESCE(MIN(position), 0) FROM $table WHERE $cond");
    $min->execute($params);
    $start = (int)$min->fetchColumn() - count($keys);
    foreach (array_values($keys) as $i => $key) $set->execute([$start + $i, $key]);
}

// First custom order of a folder: what never had a place comes first, in the
// order shown so far, then what kept its place from an earlier custom order.
function fillPositions(PDO $pdo, $folder, $oldMode, array $order) {
    [$cond, $params] = directLinksSql($folder);
    $stmt = $pdo->prepare("SELECT id FROM bookmarks WHERE $cond ORDER BY position IS NOT NULL, position, " . bookmarkOrderSql($oldMode));
    $stmt->execute($params);
    storePositions($pdo, 'bookmarks', array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    $names = $order['children'][$folder] ?? []; // already in the old order
    $pos = fn($n) => [$order['info'][$n]['position'] !== null, $order['info'][$n]['position'] ?? 0];
    usort($names, fn($a, $b) => $pos($a) <=> $pos($b)); // stable since PHP 8.0
    storePositions($pdo, 'folders', $names);
}

// Sets the mode of a folder; with $subtree every folder below follows it from
// now on, else its subfolders keep the order they are shown in.
function setFolderSort(PDO $pdo, $path, $mode, $subtree) {
    $order = folderOrder($pdo);
    $old = $order['modes'][$path] ?? null;
    if ($old === null) return 'Folder not found.';
    $pdo->beginTransaction();
    try {
        $changed = [$path];
        if ($subtree) {
            [$cond, $params] = belowFolderSql($path);
            $stmt = $pdo->prepare("SELECT name FROM folders WHERE $cond");
            $stmt->execute($params);
            $changed = array_merge($changed, $stmt->fetchAll(PDO::FETCH_COLUMN));
            $pdo->prepare("UPDATE folders SET sort = NULL WHERE $cond")->execute($params);
        } elseif ($old !== $mode) {
            [$cond, $params] = childFoldersSql($path);
            $pdo->prepare("UPDATE folders SET sort = ? WHERE sort IS NULL AND $cond")->execute(array_merge([$old], $params));
        }
        storeSort($pdo, $path, $mode);
        if ($mode === 'custom') {
            foreach ($changed as $f) {
                $was = $order['modes'][(string)$f] ?? 'custom';
                if ($was !== 'custom') fillPositions($pdo, (string)$f, $was, $order);
            }
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return 'Database error.';
    }
    return null;
}

// $list with the items $keys taken out and put back as one block: before or
// after an item, or one step (first, up, down, last). null if the target is unknown.
function moveBlock(array $list, array $keys, array $where) {
    $rest = array_values(array_filter($list, fn($k) => !in_array($k, $keys, true)));
    if (isset($where['before']) || isset($where['after'])) {
        $anchor = $where['before'] ?? $where['after'];
        $i = array_search($anchor, $rest, true);
        if ($i === false) return in_array($anchor, $keys, true) ? $list : null; // dropped onto itself
        if (isset($where['after'])) $i++;
    } else {
        $first = array_search($keys[0], $list, true);
        $ahead = count(array_filter(array_slice($list, 0, $first), fn($k) => !in_array($k, $keys, true)));
        $i = match ($where['step'] ?? '') {
            'first' => 0, 'up' => max(0, $ahead - 1), 'down' => min(count($rest), $ahead + 1), 'last' => count($rest), default => null,
        };
        if ($i === null) return null;
    }
    array_splice($rest, $i, 0, $keys);
    return $rest;
}

// Moves links (ids) or subfolders (stored paths) of a folder to another place
// in it. A folder in another mode switches to custom, starting from the order
// it was shown in, and its subfolders keep their mode.
function reorderItems(PDO $pdo, $folder, $type, array $keys, array $where) {
    $order = folderOrder($pdo);
    $mode = $order['modes'][$folder] ?? null;
    if ($mode === null) return ['error' => 'Folder not found.'];
    $links = folderLinkIds($pdo, $folder, $mode);
    $folders = $order['children'][$folder] ?? [];
    $list = $type === 'folder' ? $folders : $links;
    $keys = array_values(array_filter($list, fn($k) => in_array($k, $keys, true))); // as they are shown
    if (!$keys) return ['error' => 'Nothing to move.'];
    $list = moveBlock($list, $keys, $where);
    if ($list === null) return ['error' => 'Invalid position.'];
    if ($type === 'folder') $folders = $list; else $links = $list;
    $pdo->beginTransaction();
    try {
        storePositions($pdo, 'bookmarks', $links);
        storePositions($pdo, 'folders', $folders);
        if ($mode !== 'custom') {
            [$cond, $params] = childFoldersSql($folder);
            $pdo->prepare("UPDATE folders SET sort = ? WHERE sort IS NULL AND $cond")->execute(array_merge([$mode], $params));
            storeSort($pdo, $folder, 'custom');
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return ['error' => 'Database error.'];
    }
    return ['switched' => $mode !== 'custom'];
}

// --- Import of browser bookmark files (Netscape bookmark format) ---
const IMPORT_FOLDER = 'Imported';

// Value of an attribute in the raw attribute string of a tag, entities decoded.
function htmlAttribute($attrs, $attrName) {
    $re = '~(?<![\w-])' . preg_quote($attrName, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i';
    if (preg_match($re, $attrs, $m, PREG_UNMATCHED_AS_NULL)) {
        return html_entity_decode($m[1] ?? $m[2] ?? $m[3] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return null;
}

// Tag content as plain text: tags removed, entities decoded, whitespace collapsed.
function plainText($html) {
    $text = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('~\s+~u', ' ', $text) ?? $text);
}

// Preview images of a YouTube video, best first, [] for anything else.
// maxresdefault (1280x720) and mqdefault (320x180) are 16:9 without the black
// bars of hqdefault (480x360); maxresdefault is missing for some videos.
function youtubeThumbnails($url) {
    $id = youtubeId($url);
    if ($id === null) return [];
    return array_map(fn($v) => 'https://i.ytimg.com/vi/' . $id . '/' . $v . '.jpg', ['maxresdefault', 'mqdefault', 'hqdefault']);
}

function youtubeId($url) {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $path = (string)parse_url($url, PHP_URL_PATH);
    $id = null;
    if ($host === 'youtu.be') {
        $id = ltrim($path, '/');
    } elseif (preg_match('~(^|\.)youtube(-nocookie)?\.com$~', $host)) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $id = $query['v'] ?? null;
        if (!$id && preg_match('~^/(shorts|embed|live)/([^/]+)~', $path, $m)) $id = $m[2];
    }
    return (is_string($id) && preg_match('~^[A-Za-z0-9_-]{11}$~', $id)) ? $id : null;
}

// ADD_DATE is in seconds; some exporters write milli- or microseconds.
function importTimestamp($value) {
    if ($value === null || !ctype_digit($value)) return null;
    $ts = (int)$value;
    while ($ts > 100000000000) $ts = intdiv($ts, 1000);
    return $ts > 0 ? gmdate('Y-m-d H:i:s', $ts) : null;
}

// Imports a bookmark file exported by a browser. Its folders are recreated below
// $baseFolder; the browser's own root folders (toolbar, "Other Bookmarks") add no
// level. Links whose URL already exists are skipped.
function importBookmarkHtml(PDO $pdo, $html, $baseFolder = IMPORT_FOLDER) {
    // Tokens in document order: list start, list end, folder heading, link
    $re = '~<dl\b[^>]*>|</dl\s*>|<h3\b([^>]*)>(.*?)</h3\s*>|<a\b([^>]*)>(.*?)</a\s*>~si';
    preg_match_all($re, (string)$html, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

    $known = array_fill_keys($pdo->query("SELECT url FROM bookmarks")->fetchAll(PDO::FETCH_COLUMN), true);
    $foldersBefore = (int)$pdo->query("SELECT COUNT(*) FROM folders")->fetchColumn();
    $lastLink = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM bookmarks")->fetchColumn();
    $lastFolder = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM folders")->fetchColumn();
    $insert = $pdo->prepare("INSERT INTO bookmarks (title, url, image, category, folder, added_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))");
    $stats = ['imported' => 0, 'duplicates' => 0, 'invalid' => 0, 'folders' => 0];
    $stack = [];     // one entry per open list: escaped folder name, or '' for lists that add no level
    $pending = '';   // folder heading waiting for its list
    $pathOf = fn($stack) => implode('/', array_filter(array_merge([$baseFolder], $stack), 'strlen'));

    $pdo->beginTransaction();
    try {
        ensureFolderPath($pdo, $baseFolder);
        foreach ($tokens as $t) {
            if ($t[1] !== null) {
                // Folder heading
                $isBrowserRoot = preg_match('~\b(PERSONAL_TOOLBAR_FOLDER|UNFILED_BOOKMARKS_FOLDER)\s*=\s*"?true~i', $t[1]);
                $label = str_replace('/', '-', plainText($t[2]));
                $pending = $isBrowserRoot ? '' : htmlspecialchars($label === '' ? 'Unnamed' : $label);
            } elseif ($t[3] !== null) {
                // Link
                $url = trim((string)htmlAttribute($t[3], 'href'));
                if (!isValidBookmarkUrl($url)) { $stats['invalid']++; continue; }
                if (isset($known[$url])) { $stats['duplicates']++; continue; }
                $known[$url] = true;
                $title = plainText($t[4]);
                if ($title === '') $title = (string)parse_url($url, PHP_URL_HOST);
                $tags = implode(', ', array_filter(array_map('trim', explode(',', (string)htmlAttribute($t[3], 'tags'))), 'strlen'));
                $insert->execute([
                    htmlspecialchars($title), $url, '', // no network during import; the admin scanner loads previews
                    htmlspecialchars($tags), $pathOf($stack), importTimestamp(htmlAttribute($t[3], 'add_date')),
                ]);
                $stats['imported']++;
            } elseif ($t[0][1] === '/') {
                // End of a list
                array_pop($stack);
            } else {
                // Start of a list: belongs to the heading before it; empty folders are created too
                $stack[] = $pending;
                $pending = '';
                ensureFolderPath($pdo, $pathOf($stack));
            }
        }
        // New folders and links keep the order of the file, at the start of
        // each folder that keeps a custom order
        $groups = [];
        $stmt = $pdo->prepare("SELECT name FROM folders WHERE id > ? ORDER BY id");
        $stmt->execute([$lastFolder]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) $groups[parentFolderPath((string)$name)][] = (string)$name;
        foreach ($groups as $parent => $names) placeInFolder($pdo, 'folders', (string)$parent, $names);
        $groups = [];
        $stmt = $pdo->prepare("SELECT id, folder FROM bookmarks WHERE id > ? ORDER BY id");
        $stmt->execute([$lastLink]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $groups[linkFolder($row['folder'])][] = (int)$row['id'];
        foreach ($groups as $folder => $ids) placeInFolder($pdo, 'bookmarks', (string)$folder, $ids);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return ['error' => 'Import failed.'];
    }
    $stats['folders'] = (int)$pdo->query("SELECT COUNT(*) FROM folders")->fetchColumn() - $foldersBefore;
    return $stats;
}

// --- Fetching from other servers ---
// Only the server talks to other sites. It fetches titles, preview images and
// favicons once and stores them, so the browser never loads anything foreign.
const FETCH_USER_AGENT = 'Mozilla/5.0 (compatible; VisualBookmarks/1.0)';

// True for a public internet address. filter_var's range flags let some IPv6
// forms of internal addresses through (php-src PR #25426), so IPv6 addresses
// that embed an IPv4 address, site-local and multicast are refused outright;
// no public website needs them. inet_pton also normalises a dotted IPv4 suffix.
function isPublicIp($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) return false;
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    if (strlen($bin) === 4) return true;
    foreach ([
        str_repeat("\0", 12),                  // ::/96 IPv4-compatible
        str_repeat("\0", 10) . "\xff\xff",     // ::ffff:0:0/96 IPv4-mapped
        str_repeat("\0", 8) . "\xff\xff\0\0",  // ::ffff:0:0:0/96 IPv4-translated
        "\x00\x64\xff\x9b",                    // 64:ff9b::/32 NAT64 (RFC 6052, RFC 8215)
        "\x20\x02",                            // 2002::/16 6to4
    ] as $prefix) {
        if (str_starts_with($bin, $prefix)) return false;
    }
    if ($bin[0] === "\xff") return false;                               // ff00::/8 multicast
    if ($bin[0] === "\xfe" && (ord($bin[1]) & 0xc0) === 0xc0) return false; // fec0::/10 site-local
    return true;
}

// Addresses of a host, or [] if any of them is not a public internet address.
// Keeps requests out of the server's own networks (containers, VPN, localhost).
function publicAddressesOf($host) {
    $host = trim((string)$host, '[]');
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) $ips[] = $record['ipv6'];
        }
    }
    foreach ($ips as $ip) {
        if (!isPublicIp($ip)) return [];
    }
    return $ips;
}

// GET request with size and time limits. Redirects are followed by hand so that
// every hop is checked and the connection is pinned to the checked address.
// Returns ['body', 'type', 'url', 'status'] or null.
function fetchRemote($url, $maxBytes = 2000000, $timeout = 8) {
    for ($hop = 0; $hop < 5; $hop++) {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') return null;
        $ips = publicAddressesOf($host);
        if (!$ips) return null;
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $ip = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => FETCH_USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept-Language: en,de;q=0.8'],
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk); // 0 aborts the transfer
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        if ($ok === false) return null;
        if ($status >= 300 && $status < 400 && $location !== '') { $url = $location; continue; }
        return ['body' => $body, 'type' => $type, 'url' => $url, 'status' => $status];
    }
    return null;
}

function absoluteUrl($ref, $base) {
    $ref = trim((string)$ref);
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $ref)) return $ref;
    $b = parse_url($base);
    $scheme = $b['scheme'] ?? 'https';
    if (str_starts_with($ref, '//')) return $scheme . ':' . $ref;
    $origin = $scheme . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($ref, '/')) return $origin . $ref;
    return $origin . preg_replace('~[^/]*$~', '', $b['path'] ?? '/') . $ref;
}

// <meta> values of a page by property or name; the first occurrence wins.
function pageMetaTags($html) {
    $tags = [];
    if (preg_match_all('~<meta\b[^>]*>~i', $html, $m)) {
        foreach ($m[0] as $tag) {
            $key = strtolower(trim((string)(htmlAttribute($tag, 'property') ?? htmlAttribute($tag, 'name'))));
            $content = trim((string)htmlAttribute($tag, 'content'));
            if ($key !== '' && $content !== '' && !isset($tags[$key])) $tags[$key] = $content;
        }
    }
    return $tags;
}

// Title, preview image and icon candidates of a page. 'online' is false when the
// page could not be fetched or answered with an error status; 'status' is 0
// when there was no answer at all.
function fetchPageMeta($url) {
    $meta = ['online' => false, 'status' => 0, 'title' => null, 'image' => null, 'icons' => []];
    $r = fetchRemote($url, 2000000, 8);
    if (!$r) return $meta;
    $meta['status'] = $r['status'];
    if ($r['status'] >= 400) return $meta;
    $meta['online'] = true;
    if (stripos($r['type'], 'html') === false) return $meta;
    $html = $r['body'];
    if (preg_match('~<title[^>]*>(.*?)</title\s*>~si', $html, $m)) $meta['title'] = plainText($m[1]) ?: null;
    $tags = pageMetaTags($html);
    foreach (['og:image:secure_url', 'og:image:url', 'og:image', 'twitter:image', 'twitter:image:src'] as $key) {
        if (!empty($tags[$key])) { $meta['image'] = absoluteUrl($tags[$key], $r['url']); break; }
    }
    if (preg_match_all('~<link\b[^>]*>~i', $html, $links)) {
        foreach ($links[0] as $tag) {
            $rel = ' ' . preg_replace('~\s+~', ' ', strtolower((string)htmlAttribute($tag, 'rel'))) . ' ';
            $href = trim((string)htmlAttribute($tag, 'href'));
            $touch = str_contains($rel, ' apple-touch-icon ') || str_contains($rel, ' apple-touch-icon-precomposed ');
            if ($href === '' || (!$touch && !str_contains($rel, ' icon '))) continue;
            if (preg_match('~\.svg([?#]|$)~i', $href)) continue; // refused by imageExtension anyway
            // Declared size in pixels; touch icons without "sizes" are usually 180 px; 0 = unknown.
            $size = 0;
            if (preg_match_all('~(\d+)x\d+~i', (string)htmlAttribute($tag, 'sizes'), $s)) $size = max(array_map('intval', $s[1]));
            elseif ($touch) $size = 180;
            $meta['icons'][] = ['url' => absoluteUrl($href, $r['url']), 'size' => $size];
        }
    }
    return $meta;
}

// File extension for raster images, null for anything else. SVG is refused on
// purpose: opened directly from this site it could run scripts.
function imageExtension($bytes) {
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    return [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'image/avif' => 'avif', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico',
    ][$type] ?? null;
}

// Downloads an image into the screenshot folder; returns the relative path or null.
function storeRemoteImage($url, $prefix, $timeout = 10) {
    global $screenshotDir;
    $r = fetchRemote($url, 5000000, $timeout);
    if (!$r || $r['status'] < 200 || $r['status'] >= 300 || $r['body'] === '') return null;
    $ext = imageExtension($r['body']);
    if ($ext === null) return null;
    $name = $prefix . '-' . md5($url . random_bytes(8)) . '.' . $ext;
    if (file_put_contents($screenshotDir . $name, $r['body']) === false) return null;
    return basename(rtrim($screenshotDir, '/')) . '/' . $name;
}

// Preview image of a link: the YouTube thumbnail, else the page's own preview
// (og:image, twitter:image), else a thum.io screenshot. Returns [path, source];
// path '' means none, the interface then draws a tile.
function createPreview($url, $meta = null) {
    foreach (youtubeThumbnails($url) as $thumb) {
        if ($path = storeRemoteImage($thumb, 'yt')) return [$path, 'youtube'];
    }
    $meta = $meta ?? fetchPageMeta($url);
    if ($meta['image'] && ($path = storeRemoteImage($meta['image'], 'og'))) return [$path, 'page'];
    // thum.io photographs error pages like any other page and answers 200, so
    // only pages that answer get a screenshot. 403 and 429 are often bot filters
    // that a real browser passes.
    if ($meta['status'] === 0 || ($meta['status'] >= 400 && !in_array($meta['status'], [403, 429], true))) return ['', 'none'];
    $shot = storeRemoteImage('https://image.thum.io/get/noanimate/width/1024/crop/800/' . $url, 'shot', 25);
    return $shot ? [$shot, 'thum.io'] : ['', 'none'];
}

// Replaces the preview of a bookmark. A failed attempt keeps a local image that
// already exists, but never a remote URL (those would be loaded by the browser).
function refreshPreview(PDO $pdo, array $bookmark, $meta = null) {
    [$path, $source] = createPreview($bookmark['url'], $meta);
    $old = (string)$bookmark['image'];
    $oldIsLocal = isLocalImagePath($old);
    if ($path === '' && $oldIsLocal) return [$old, 'kept'];
    if ($path !== '' || !$oldIsLocal) deleteScreenshot($old);
    $pdo->prepare("UPDATE bookmarks SET image = ? WHERE id = ?")->execute([$path, $bookmark['id']]);
    return [$path, $source];
}

// True for an image stored on this server (a relative path), false for remote
// URLs from older versions and for no image.
function isLocalImagePath($image) {
    $image = (string)$image;
    return $image !== '' && !preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $image);
}

// Links that represent each direct subfolder of $parent on its card, at most
// $max per subfolder, keyed by stored folder path. They are taken in turn from
// each branch below the subfolder (its own links and each of its subfolders
// with everything inside), the branch with the newest link first. Within a
// branch, links with a local preview image come first, then the newest.
function folderPreviews(PDO $pdo, $parent, $max = 4) {
    if ($parent === ROOT_FOLDER) {
        $stmt = $pdo->query("SELECT url, image, folder FROM bookmarks WHERE folder IS NOT NULL AND folder NOT IN ('', 'Uncategorized') ORDER BY added_at DESC, id DESC");
        $prefix = '';
    } else {
        $stmt = $pdo->prepare("SELECT url, image, folder FROM bookmarks WHERE substr(folder, 1, length(?) + 1) = ? || '/' ORDER BY added_at DESC, id DESC");
        $stmt->execute([$parent, $parent]);
        $prefix = $parent . '/';
    }
    $children = []; // subfolder => branch => links, branches in order of their newest link
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rest = explode('/', substr($row['folder'], strlen($prefix)));
        $branch = $rest[1] ?? '';
        $children[$prefix . $rest[0]][$branch][] = ['url' => $row['url'], 'image' => isLocalImagePath($row['image']) ? $row['image'] : ''];
    }
    $previews = [];
    foreach ($children as $child => $branches) {
        foreach ($branches as &$links) {
            usort($links, fn($a, $b) => ($b['image'] !== '') <=> ($a['image'] !== '')); // stable, keeps newest first
        }
        unset($links);
        $picked = [];
        for ($i = 0; count($picked) < $max; $i++) {
            $found = false;
            foreach ($branches as $links) {
                if (!isset($links[$i])) continue;
                $found = true;
                $picked[] = $links[$i];
                if (count($picked) === $max) break;
            }
            if (!$found) break;
        }
        $previews[(string)$child] = $picked;
    }
    return $previews;
}

// Links for the folder rows of the list view: for each direct subfolder of
// $parent the first $max links of its whole subtree, in the subfolder's mode.
// In views, date or name order the links of all its folders are sorted
// together; in a custom order its own links come first, then those of each
// subfolder in turn, each in its own mode. The row shows them after its
// subfolders. Keyed by stored subfolder path; every link names its folder.
// $order comes from folderOrder().
function folderLinks(PDO $pdo, $parent, array $order, $max = 30) {
    $cols = 'id, title, url, folder, views, added_at, position';
    if ($parent === ROOT_FOLDER) {
        $stmt = $pdo->prepare("SELECT $cols FROM bookmarks WHERE folder IS NOT NULL AND folder NOT IN ('', ?)");
        $stmt->execute([ROOT_FOLDER]);
    } else {
        $stmt = $pdo->prepare("SELECT $cols FROM bookmarks WHERE substr(folder, 1, length(?) + 1) = ? || '/'");
        $stmt->execute([$parent, $parent]);
    }
    $byFolder = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row['position'] = $row['position'] === null ? null : (int)$row['position'];
        $byFolder[(string)$row['folder']][] = $row;
    }
    $children = $order['children'];
    $gather = function ($f) use (&$gather, $byFolder, $children) {
        $all = $byFolder[$f] ?? [];
        foreach ($children[$f] ?? [] as $c) $all = array_merge($all, $gather($c));
        return $all;
    };
    $collect = function ($f) use (&$collect, $gather, $byFolder, $children, $order, $max) {
        $mode = $order['modes'][$f] ?? DEFAULT_SORT;
        if ($mode !== 'custom') {
            $all = $gather($f);
            usort($all, linkComparator($mode));
            return $all;
        }
        $out = $byFolder[$f] ?? [];
        usort($out, linkComparator('custom'));
        foreach ($children[$f] ?? [] as $c) {
            if (count($out) >= $max) break;
            $out = array_merge($out, $collect($c));
        }
        return $out;
    };
    $links = [];
    foreach ($children[$parent] ?? [] as $child) {
        $items = array_slice($collect($child), 0, $max);
        if ($items) $links[$child] = array_map(fn($r) => ['id' => $r['id'], 'title' => $r['title'], 'url' => $r['url'], 'folder' => $r['folder']], $items);
    }
    return $links;
}

function faviconBytes($url) {
    $r = fetchRemote($url, 500000, 5);
    $ok = $r && $r['status'] >= 200 && $r['status'] < 300 && $r['body'] !== '' && imageExtension($r['body']);
    return $ok ? $r['body'] : null;
}

// Sort key for declared icon sizes: the smallest icon of at least 96 px first
// (sharp on the tile, not needlessly big), then smaller ones from large to
// small, unknown sizes last.
function iconRank($size) {
    return $size >= 96 ? $size : ($size > 0 ? 100000 - $size : 200000);
}

// Whether a saved link points to this host. Read-only guests only get icons of
// such hosts, so they cannot make the server contact arbitrary sites.
function isBookmarkedHost(PDO $pdo, $host) {
    $host = strtolower(trim((string)$host));
    if ($host === '' || !preg_match('~^[a-z0-9.-]+$~', $host)) return false; // also keeps LIKE wildcards out
    $stmt = $pdo->prepare("SELECT url FROM bookmarks WHERE url LIKE ?");
    $stmt->execute(['%' . $host . '%']);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $url) {
        if (strtolower((string)parse_url($url, PHP_URL_HOST)) === $host) return true;
    }
    return false;
}

// A host without an icon is asked again after this many days at the earliest.
const ICON_RETRY_DAYS = 3;

// Host of a URL as icons are keyed, lowercase; '' if there is none.
function urlHost($url) {
    return strtolower((string)parse_url((string)$url, PHP_URL_HOST));
}

function isIconHost($host) {
    return is_string($host) && $host !== '' && strlen($host) <= 253 && preg_match('~^[a-z0-9.-]+$~', $host) === 1;
}

function faviconRow(PDO $pdo, $host) {
    $stmt = $pdo->prepare("SELECT file, checked_at FROM favicons WHERE host = ?");
    $stmt->execute([$host]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function saveFaviconRow(PDO $pdo, $host, $file, $time) {
    $pdo->prepare("INSERT OR REPLACE INTO favicons (host, file, checked_at) VALUES (?, ?, ?)")->execute([$host, $file, $time]);
}

// Icon of a host. The server fetches it when a link is saved, or when it is
// first shown, and keeps it for good: the browser loads it as a static file
// (faviconPaths), and only the refresh button of a card fetches it again
// ($force); a failed new attempt keeps the stored icon. A host without an icon
// is asked again after ICON_RETRY_DAYS. Large icons declared by the home page
// come first, as the tile shows the icon at up to 72 px and favicon.ico is
// often 16 px only. File names start with a keyed hash of the host, so nobody
// can probe the folder for the domains you saved, and end with a hash of the
// content, so a changed icon gets a new name and browsers may keep every file
// as long as they like. Returns the file path or null.
function cachedFavicon(PDO $pdo, $host, $force = false) {
    global $iconDir;
    $host = strtolower(trim((string)$host));
    if (!isIconHost($host)) return null;
    $row = faviconRow($pdo, $host);
    $old = $row && $row['file'] !== '' && is_file($iconDir . $row['file']) ? $row['file'] : '';
    if ($row && !$force) {
        if ($old !== '') return $iconDir . $old;
        if ($row['file'] === '' && $row['checked_at'] > time() - ICON_RETRY_DAYS * 86400) return null;
    }
    $key = appSecret($pdo, 'icon_key');
    $base = hash_hmac('sha256', 'v2:' . $host, $key);
    // Cache files of earlier versions, which kept no row ("<hash>.png", misses
    // as "<hash>.none"): take them over instead of asking the site again. Those
    // from before large icons were preferred (hash without "v2:") are dropped.
    $legacyV2 = glob($iconDir . $base . '.*') ?: [];
    $legacy = array_merge($legacyV2, glob($iconDir . hash_hmac('sha256', $host, $key) . '.*') ?: []);
    if (!$row && !$force) {
        foreach ($legacyV2 as $file) {
            $time = (int)filemtime($file);
            if (!str_ends_with($file, '.none')) { saveFaviconRow($pdo, $host, basename($file), $time); return $file; }
            if ($time > time() - ICON_RETRY_DAYS * 86400) { saveFaviconRow($pdo, $host, '', $time); @unlink($file); return null; }
        }
    }
    $icons = fetchPageMeta('https://' . $host . '/')['icons'];
    usort($icons, fn($a, $b) => iconRank($a['size']) <=> iconRank($b['size']));
    $large = array_column(array_filter($icons, fn($i) => $i['size'] >= 48), 'url');
    $small = array_column(array_filter($icons, fn($i) => $i['size'] < 48), 'url');
    $candidates = array_merge(array_slice($large, 0, 3), ['https://' . $host . '/favicon.ico'], $small);
    $bytes = null;
    foreach (array_slice(array_values(array_unique($candidates)), 0, 5) as $iconUrl) {
        if (($bytes = faviconBytes($iconUrl)) !== null) break;
    }
    $name = $old;
    if ($bytes !== null) {
        $new = $base . '-' . substr(hash('sha256', $bytes), 0, 16) . '.' . imageExtension($bytes);
        if (is_file($iconDir . $new) || file_put_contents($iconDir . $new, $bytes) !== false) $name = $new;
    }
    saveFaviconRow($pdo, $host, $name, time());
    foreach (array_merge($legacy, $old !== '' ? [$iconDir . $old] : []) as $file) {
        if ($file !== $iconDir . $name) @unlink($file);
    }
    return $name !== '' ? $iconDir . $name : null;
}

// Stored icons of the given hosts for the client: host => path below the app
// folder, '' for a host without an icon. Left out are hosts the server has not
// fetched yet, whose file is gone or whose miss is older than ICON_RETRY_DAYS;
// the browser asks icon.php for them, which fetches and stores the icon.
function faviconPaths(PDO $pdo, array $hosts) {
    global $iconDir;
    $hosts = array_values(array_unique(array_filter($hosts, 'isIconHost')));
    $dir = basename(rtrim($iconDir, '/')) . '/';
    $paths = [];
    foreach (array_chunk($hosts, 500) as $chunk) { // older SQLite allows 999 parameters
        $stmt = $pdo->prepare("SELECT host, file, checked_at FROM favicons WHERE host IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['file'] !== '') {
                if (is_file($iconDir . $row['file'])) $paths[$row['host']] = $dir . $row['file'];
            } elseif ($row['checked_at'] > time() - ICON_RETRY_DAYS * 86400) {
                $paths[$row['host']] = '';
            }
        }
    }
    return $paths;
}

?>