# Visual Bookmarks Pro for agents
A self-hosted bookmark manager in plain PHP and SQLite with a single-page client in vanilla JavaScript and Bootstrap 5. There is no build step, no framework and no package manager: the files in the repository are what the web server runs. If a file `AGENTS.local.md` exists next to this one, read it as well; it describes the local test environment and the deployment of this checkout and is not part of the repository.


---

# Layout
- [index.php](index.php): login page, the markup of the whole app, all CSS in one `<style>` block, and the bookmarklet code
- [app.js](app.js): all client logic, divided by `// --- … ---` comments into helpers, tree model, rendering, loading, navigation, delegated clicks, drag & drop, folder, bookmark and bulk actions, admin scanner and misc UI
- [api.php](api.php): JSON API, one `action` parameter per request: `load`, `add`, `edit`, `delete`, `click`, `refresh`, `bulk`, `import`, `folder_create`, `folder_rename`, `folder_move`, `folder_delete`, `admin_list`, `admin_process`
- [functions.php](functions.php): configuration (`$MASTER_PASSWORD`, `$VIEW_PASSWORD`), database setup and upgrades, folder helpers, the bookmark-file import parser, server-side fetching, previews and the favicon cache
- [save.php](save.php): endpoint of the bookmarklet popup, protected by a per-installation token
- [icon.php](icon.php): fetches and serves the icon of a host the server has not stored yet; stored icons are loaded as static files
- [vendor/](vendor/): Bootstrap 5.3.0 and Bootstrap Icons 1.11.1 (MIT), served locally
- Runtime data, created on first use and ignored by git (see [.gitignore](.gitignore)): `database.sqlite`, `screenshots/` for preview images, `icons/` for site icons


---

# Data model
- `bookmarks`: `id`, `title`, `url`, `image`, `category` (the comma-separated tags), `views`, `added_at`, `folder`
- `folders`: `id`, `name` (unique)
- `settings`: `name`, `value`; holds random per-installation secrets created by `appSecret()`, currently `bookmarklet_token` and `icon_key`
- `favicons`: `host` (primary key, lowercase), `file` (name in the icon folder, `''` for a host without an icon), `checked_at` (Unix time of the last fetch)
- A folder is its full path with `/` as separator ("Music/Live/2024"), in `folders.name` and in `bookmarks.folder` alike, so a flat folder from an old database is a path with one segment. `/` is therefore not allowed inside a folder name. The root is stored as `Uncategorized` and shown as Home.
- `ensureFolderPath()` creates missing ancestors, `repairFolderAncestors()` fills gaps when loading, `subtreeSql()` and `subtreeParams()` select a folder with everything below it, `moveFolder()` and `deleteFolder()` work on whole subtrees.
- Renaming and moving rewrite the path prefix of every folder and link below in one transaction. Moving a folder into itself, or onto a name that already exists at the target, is refused. Deleting removes the subtree with its links in one transaction and then their preview images; the client asks first and names how many links and subfolders go with it.
- There are no migration files: schema changes are idempotent statements (`CREATE TABLE IF NOT EXISTS`, `ALTER TABLE` inside `try`) at the top of [functions.php](functions.php). Keep it that way so existing databases upgrade themselves.


---

# Import
`importBookmarkHtml()` reads the Netscape bookmark format that Firefox, Chrome, Edge and Safari export, in one transaction:
- The folders of the file are recreated below `Imported` (`IMPORT_FOLDER`). The browser's own root folders, marked with `PERSONAL_TOOLBAR_FOLDER` or `UNFILED_BOOKMARKS_FOLDER` [3](https://hg.mozilla.org/mozilla-central/raw-file/tip/toolkit/components/places/BookmarkHTMLUtils.sys.mjs), add no level. Empty folders are created too, a `/` in a folder name becomes `-`, and a folder without a name is called `Unnamed`.
- Links whose URL is already saved or appeared earlier in the file are skipped, and so are links without http or https; the result counts both.
- `ADD_DATE` becomes `added_at`, also when an exporter writes milliseconds or microseconds, and the Firefox attribute `TAGS` becomes the tags [4](https://hg.mozilla.org/mozilla-central/raw-file/tip/toolkit/components/places/BookmarkHTMLUtils.sys.mjs). Titles and tags are escaped exactly once.
- The import does not touch the network: links arrive without a preview, and the admin scanner fetches previews later. After an import that added links the client opens the import folder.


---

# Text and escaping
- The server stores titles, tags and every folder segment HTML-escaped (`htmlspecialchars`), exactly once.
- The client decodes API text once with `decodeHtml()` (a `textarea` element) and paths with `folderFromApi()`, which also maps `Uncategorized` to the empty root path. Every value that goes into HTML passes through `esc()`.
- Clicks are delegated from containers; do not put data into inline event handlers.
- Only http and https URLs are accepted (`isValidBookmarkUrl()`).


---

# Access
- Two passwords in [functions.php](functions.php): `$MASTER_PASSWORD` for the admin and the optional `$VIEW_PASSWORD` for read-only guests, empty meaning no guest access. `loginRole()` maps a password to `admin` or `viewer`, the login stores it in `$_SESSION['role']`, and `sessionRole()` reads it. A session without a role counts as admin, because before the view password only the master password could open one.
- The server enforces read-only access, the client only follows it: [api.php](api.php) refuses every action except `load` for guests, [save.php](save.php) refuses them entirely, [index.php](index.php) leaves out the editing markup and the bookmarklet token, and [icon.php](icon.php) serves guests only icons of hosts that appear among the bookmarks (`isBookmarkedHost()`), so they cannot make the server contact arbitrary sites.
- In [app.js](app.js) `canEdit` is false when the body has the class `read-only`. It drops folder menus, checkboxes, edit buttons and drag & drop, and visits of guests are not counted. A new editing feature needs both: a check on the server and `canEdit` in the client.
- The session cookie is `HttpOnly`, `SameSite=Lax`, and `Secure` when the request came over HTTPS, directly or according to `X-Forwarded-Proto` from a reverse proxy (`isHttps()`). The login regenerates the session ID.
- Deleting the `bookmarklet_token` row in `settings` makes `appSecret()` create a new token; bookmarklets with the old one stop working.


---

# Privacy and server-side fetching
The browser must not contact any third party. There is no CDN and no favicon service, no remote preview URL ends up in the page, `<meta name="referrer" content="no-referrer">` is set, and links open with `noopener,noreferrer`. `sendPrivacyHeaders()` sends the Content-Security-Policy (`default-src 'self'`, `img-src 'self' data:`, inline scripts and styles allowed). New features have to keep this: remote images are stored locally (`storeRemoteImage()`), remote data is fetched by the server. The meta element also overrides a `Referrer-Policy` header that the web server may send, because inserting it sets the document's policy [5](https://html.spec.whatwg.org/multipage/semantics.html#meta-referrer).

## Fetching
Every server-side request goes through `fetchRemote()`:
- Only public addresses are allowed: `publicAddressesOf()` resolves the host and `isPublicIp()` checks every address. `FILTER_FLAG_GLOBAL_RANGE` alone lets IPv6 forms of internal addresses through [1](https://github.com/php/php-src/pull/25426), so `isPublicIp()` also refuses IPv6 addresses with an embedded IPv4 address, site-local and multicast.
- Redirects are followed by hand, at most five, and every hop is checked again.
- The connection is pinned to the checked address with `CURLOPT_RESOLVE`.
- Size limits: page 2 MB, image 5 MB, favicon 500 KB; timeouts apply.
- Do not call `curl_close()`: it is deprecated as of PHP 8.5 [6](https://php.watch/versions/8.5/curl_close-curl_share_close-deprecated), and the notice would end up inside the JSON responses.

`FILTER_FLAG_GLOBAL_RANGE` is the reason for the minimum of PHP 8.2 [2](https://github.com/php/doc-en/blob/master/reference/filter/constants.validation.xml).

## Previews and icons
- `createPreview()` tries, in this order: the YouTube thumbnail (`maxresdefault` with 1280×720, missing for some videos, then `mqdefault` with 320×180, then `hqdefault` with 480×360 and black bars), the page's og:image or twitter:image, and a thum.io screenshot. thum.io also photographs error pages, so it is only used when the page answers with a status below 400, or with 403 or 429; the URL uses `noanimate/`. Without a preview the client draws a tile with the site icon, or the first letter if there is no icon.
- Site icons are stored per host by `cachedFavicon()` when a link is added, also through the bookmarklet, when its URL changes and in the admin scanner, and kept for good, one row per host in `favicons`. Only the refresh button of a card fetches a stored icon again (`$force`); a failed attempt keeps the old one. A host without an icon is asked again after `ICON_RETRY_DAYS` (3) at the earliest. File names are HMAC-SHA256 of the host with the prefix `v2:` and the key `icon_key`, then a dash and the first 16 hex digits of the SHA-256 of the content, so a changed icon gets a new URL and browsers may keep every file as long as they like. Icon files of earlier versions without a row (`<hmac>.<ext>`, misses as `<hmac>.none`) are taken over on first use instead of asking the site again. Icons of at least 48 px declared by the home page come first, ranked by `iconRank()` (the smallest of at least 96 px, else the largest), then `/favicon.ico`, then the smaller declared icons; SVG is skipped, and at most five URLs are tried.
- `load` returns `icons` (`faviconPaths()`): for every host the page shows an icon for (cards, mosaic tiles without a preview image, links of the folder rows) the path of the stored file below the app folder, or `''` for a host without an icon. The client loads these as static files like the preview images, so the web server answers repeated requests itself, nginx with an ETag by default [8](https://nginx.org/en/docs/http/ngx_http_core_module.html#etag), and requests nothing for a host without an icon. Hosts missing from the list, because they were never fetched (imports, links from older versions), their file is gone or their miss is older than `ICON_RETRY_DAYS`, go through `icon.php?d=<host>&v=2`, which fetches and stores the icon. `iconUrl()` in the client picks the source, and the refresh button takes over the new path from the `icon` field of its answer.
- Only raster images are stored, recognised by their content (`imageExtension()`: JPEG, PNG, GIF, WebP, AVIF, ICO). SVG is refused as preview and as icon, because opened directly from this origin it could run scripts. When a new attempt fails, `refreshPreview()` keeps an existing local image but never a remote URL; remote URLs stored by older versions are never shown (`isLocalImage()` in the client) and are replaced by the admin scanner.
- The admin scanner (`admin_list`, then `admin_process` per link) fetches each page once, refreshes its preview and stores the icon of a host that has none stored yet. Online means an answer with a status below 400 (`fetchPageMeta()`), so sites that block server requests show up as offline.
- `folderPreviews()` picks up to four links for the mosaic of each folder card, in turn from each branch below the folder (its own links and each subfolder with everything inside), the branch with the newest link first; within a branch links with a local image come first, then the newest. `load` returns them as `folder_previews` for the first page of a folder without a search.
- `folderLinks()` picks the first 30 links of each subfolder's whole subtree for the folder rows of the list view, all its folders taken together, in the sort order of `bookmarkOrderSql()`: newest, most visited or by tag, as the sort select says. Every link names its `folder`. `load` returns them as `folder_links` under the same conditions.


---

# Client state
- The current folder lives in the URL fragment, so reload and the back button work. Opening a folder by click (`navToFolder()`) starts at the top of the page; back and forward leave scrolling to the browser.
- Kept in `localStorage`: `treeOpen` (open tree folders), `appLayout` (grid or list), `sidebarWidth` (200 to 560 px), `sortOrder` (restored only if it matches an option). Wrap new accesses in `try`/`catch`, storage can be unavailable.
- Breakpoint 992 px (Bootstrap `lg`): above it the tree is a sticky, resizable sidebar; below it an offcanvas panel.
- Folder mosaics are muted only inside `@media (hover: hover)`, so touch devices show them in full colour.
- Firefox for Android has no HTML5 drag and drop [7](https://github.com/Fyrd/caniuse/blob/main/features-json/dragndrop.json), so every move must also work without it: through the folder menu, the bulk bar or the edit dialog.
- The layout class `list-view-active` sits on both `#folderGrid` and `#bookmarkGrid`. In the list view a folder card becomes a row whose `.folder-peek` strip shows chips (`folderPeekHtml()`, at most 40): first its direct subfolders, then, after the space that `.peek-group-end` adds, the links `folderLinks()` picked from the whole subtree, so a link deep down comes first when it is the newest or the most visited. Subfolder chips open the folder; link chips are real `<a>` elements with `noopener noreferrer` whose tooltip also names their folder, and their click or middle click only counts the visit. The closing "+N more" counts the direct subfolders and the links of the subtree that are not shown. The name column is as wide as the widest name or count line among the rows (`--folder-name-width`, at most 16rem), so the strips line up right after it. From 576 px the strip wraps onto two lines, and `layoutPeeks()` hides the chips beyond them and counts them; it runs after rendering, on a layout switch and, one frame later, when the width of `#folderGrid` changes. Below 576 px the strip is one line to swipe through, with a fade at each edge where more follows. In the grid the strip is hidden, so its icons are not loaded; a missing icon becomes the link symbol.


---

# Testing
- Run it with PHP's built-in server from the repository root, for example `php -S 127.0.0.1:8080`. PHP 8.2 or newer with the SQLite (PDO) and cURL extensions is required. The default password in [functions.php](functions.php) is `admin`; for guest access set `$VIEW_PASSWORD` in the test copy.
- There is no automated test suite in the repository. At least run `php -l` on every changed PHP file and `node --check app.js`.
- Headless Chromium reports `hover: none`, so the hover rules above do not apply there; inject the CSS when a test needs them.
- Bootstrap's reboot sets `scroll-behavior: smooth`, so `window.scrollTo()` is animated and `scrollY` reads 0 right after it; pass `{behavior: 'instant'}` before measuring.
- Previews, icons and the address checks need outgoing internet access from the PHP process.


---

# Commits
Write commit messages in English with an imperative subject line and a body that explains why and lists the visible changes. Keep one feature or fix per commit, and keep [README.md](README.md) in step with prerequisites and features.


---

# Sources
1. [php-src PR #25426: ext/filter: Fix FILTER_VALIDATE_IP range flag bypasses through IPv6 notations](https://github.com/php/php-src/pull/25426)
2. [PHP manual source, filter validation constants: FILTER_FLAG_GLOBAL_RANGE, "Available as of PHP 8.2.0"](https://github.com/php/doc-en/blob/master/reference/filter/constants.validation.xml)
3. [Firefox source BookmarkHTMLUtils.sys.mjs: export with PERSONAL_TOOLBAR_FOLDER and UNFILED_BOOKMARKS_FOLDER](https://hg.mozilla.org/mozilla-central/raw-file/tip/toolkit/components/places/BookmarkHTMLUtils.sys.mjs)
4. [Firefox source BookmarkHTMLUtils.sys.mjs: attributes TAGS, ADD_DATE and LAST_MODIFIED in the export](https://hg.mozilla.org/mozilla-central/raw-file/tip/toolkit/components/places/BookmarkHTMLUtils.sys.mjs)
5. [HTML Living Standard: meta name=referrer sets the referrer policy of the document](https://html.spec.whatwg.org/multipage/semantics.html#meta-referrer)
6. [PHP.Watch: curl_close and curl_share_close deprecated in PHP 8.5](https://php.watch/versions/8.5/curl_close-curl_share_close-deprecated)
7. [caniuse data on drag and drop, Firefox for Android without support](https://github.com/Fyrd/caniuse/blob/main/features-json/dragndrop.json)
8. [nginx core module, directive etag: automatic ETag for static resources, default on](https://nginx.org/en/docs/http/ngx_http_core_module.html#etag)
