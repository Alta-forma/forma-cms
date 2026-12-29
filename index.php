<?php
/**
 * Forma – Front controller
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

define('ROOT_DIR', __DIR__);
require_once ROOT_DIR . '/lib/bootstrap.php';

try {
    $db = Database::get();
    $config = $db->getConfig();

    $basePath = forma_site_base_path();
    $reqPath  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $path     = ($reqPath !== null && $reqPath !== false)
        ? rtrim(str_replace('\\', '/', $reqPath), '/')
        : '';
    if ($basePath !== '' && str_starts_with($path, $basePath)) {
        $path = substr($path, strlen($basePath));
    }
    if ($path === '' || $path === false) {
        $path = '/';
    }
    if ($path === '/index.php') {
        $path = '/';
    }

    $fxIdentityMismatch = SiteIdentity::isMismatch();

    // Public heartbeat — always PHP, never cached. Monitors: /up dead + /fallback/php-ok.json 200 = FastCGI down.
    if ($path === '/up') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        if ($fxIdentityMismatch) {
            http_response_code(503);
            echo json_encode([
                'ok'       => false,
                'php'      => PHP_VERSION,
                'product'  => defined('FORMA_PRODUCT') ? FORMA_PRODUCT : 'Forma',
                'version'  => defined('FORMA_VERSION') ? FORMA_VERSION : '0',
                'ts'       => time(),
                'identity' => SiteIdentity::publicSummary(),
                'fallback' => StaticFallback::status(),
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }
        http_response_code(200);
        SiteIdentity::rememberHealthy();
        StaticFallback::writeStamp();
        StaticFallback::refreshHomeIfStale();
        // Scheduled posts/episodes whose publish time passed since the last run.
        StaticFallback::publishScheduledIfDue();
        // Self-heal (throttled): settings say HTML cache is on but the Apache-visible
        // marker/files never got written (e.g. DB default flipped true before anyone
        // rebuilt the HTML cache).
        StaticFallback::selfHeal();
        Database::get()->housekeeping();
        Htaccess::ensureRobotsPlaceholder();
        $st = StaticFallback::status();
        echo json_encode([
            'ok'      => true,
            'php'     => PHP_VERSION,
            'product' => defined('FORMA_PRODUCT') ? FORMA_PRODUCT : 'Forma',
            'version' => defined('FORMA_VERSION') ? FORMA_VERSION : '0',
            'ts'      => time(),
            'fallback'=> $st,
            'identity'=> SiteIdentity::publicSummary(),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // OAuth 2.1 discovery, registration, consent, and token exchange for
    // subscription chatbot MCP connectors.
    if (str_starts_with($path, '/.well-known/oauth-')
        || str_starts_with($path, '/oauth/')
    ) {
        require ROOT_DIR . '/api/oauth/index.php';
        exit;
    }

    if ($fxIdentityMismatch && !str_starts_with($path, '/admin') && !str_starts_with($path, '/api/')) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        header('Retry-After: 300');
        header('X-Robots-Tag: noindex');
        echo "Service misconfigured: this address is serving a different site's CMS install.\n";
        exit;
    }

    StaticFallback::writeStamp();

    // URL redirects (before pages / cache)
    if (!str_starts_with($path, '/admin') && !str_starts_with($path, '/api/')) {
        $redir = RedirectRepo::match($path === '' ? '/' : $path);
        if ($redir) {
            $dest = RedirectRepo::buildDestination($redir);
            if ($dest !== '' && !preg_match('#^https?://#i', $dest)) {
                $dest = Seo::absoluteUrl($dest);
            }
            $code = (int)($redir['status'] ?? 301);
            if (!in_array($code, [301, 302, 307, 308], true)) {
                $code = 301;
            }
            http_response_code($code);
            header('Location: ' . $dest);
            header('Cache-Control: no-cache');
            exit;
        }
    }

    // Agent API
    if (str_starts_with($path, '/api/v1')) {
        require ROOT_DIR . '/api/v1/index.php';
        exit;
    }

    // Admin
    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        // Missing static assets must 404 — not bounce through the admin login shell
        if (preg_match('#^/admin/(css|js)/#', $path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Missing admin asset: {$path}\nUpload it from local Forma to the matching path under /admin/.\n";
            exit;
        }
        // Canonical trailing slash so relative admin assets resolve under /admin/
        if ($path === '/admin' && !str_ends_with(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '', '/')) {
            $q = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
            header('Location: ' . rtrim(forma_site_base_path(), '/') . '/admin/' . ($q ? '?' . $q : ''));
            exit;
        }
        require ADMIN_DIR . '/index.php';
        exit;
    }

    // SEO: robots + sitemap (never cache as HTML page)
    if ($path === '/robots.txt') {
        header('Content-Type: text/plain; charset=UTF-8');
        echo Seo::robotsTxt();
        exit;
    }
    if ($path === '/sitemap.xml') {
        header('Content-Type: application/xml; charset=UTF-8');
        echo Seo::sitemapXml();
        exit;
    }
    if ($path === '/llms.txt') {
        $seo = Seo::settings();
        if (empty($seo['llms_enabled'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Not found\n";
            exit;
        }
        header('Content-Type: text/plain; charset=UTF-8');
        echo Seo::llmsTxt($seo);
        exit;
    }

    // Dynamic feeds
    if ($path === '/feed.xml' || $path === '/blog/feed' || $path === '/feeds/blog.xml') {
        header('Content-Type: application/rss+xml; charset=UTF-8');
        echo Feed::blogRssXml();
        exit;
    }
    if ($path === '/feed.json' || $path === '/feeds/blog.json') {
        header('Content-Type: application/feed+json; charset=UTF-8');
        echo json_encode(Feed::blogJsonFeed(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
    if ($path === '/feeds/podcast.xml') {
        header('Content-Type: application/rss+xml; charset=UTF-8');
        echo Feed::podcastRssXml();
        exit;
    }

    // PHP cache
    $cacheEnabled = ($config['cache']['enabled'] ?? false) === true;
    $cacheTtl     = (int)($config['cache']['ttl'] ?? 3600);
    if ($cacheEnabled && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        && !str_starts_with($path, '/admin') && !str_starts_with($path, '/api')
    ) {
        $row = $db->queryOne('SELECT content, expires_at FROM page_cache WHERE path = ?', [$path]);
        if ($row && (int)$row['expires_at'] >= time()) {
            echo $row['content'];
            exit;
        }
    }

    $putCache = function (string $p, string $html) use ($db, $cacheEnabled, $cacheTtl): void {
        if ($html === '' || http_response_code() !== 200) {
            return;
        }
        if (str_starts_with($p, '/admin') || str_starts_with($p, '/api')) {
            return;
        }
        StaticFallback::writeHtml($p, $html);
        if (!$cacheEnabled) {
            return;
        }
        $db->execute(
            'INSERT OR REPLACE INTO page_cache (path, content, expires_at) VALUES (?, ?, ?)',
            [$p, $html, time() + $cacheTtl]
        );
    };

    // Blog (path already rtrim'd — /blog/ becomes /blog)
    if ($path === '/blog' || str_starts_with($path, '/blog/')) {
        $slug = ($path === '/blog') ? '' : trim(substr($path, 6), '/');
        if ($slug === '') {
            StaticFallback::publishScheduledIfDue();
            $html = Render::renderBlogArchive();
            $putCache($path, $html);
            echo $html;
            exit;
        }
        $row = BlogRepo::getBySlug($slug);
        if (!$row || !BlogRepo::isPubliclyVisible($row)) {
            Render::sendError(404);
        }
        $html = Render::renderBlogPost($row);
        $putCache($path, $html);
        echo $html;
        exit;
    }

    // Podcast (public pages; watermark if unlicensed)
    if ($path === '/podcast' || str_starts_with($path, '/podcast/')) {
        $episodeId = ($path === '/podcast') ? '' : ltrim(substr($path, 9), '/');
        if ($episodeId === '') {
            $html = Render::renderPodcastArchive();
            $putCache($path, $html);
            echo $html;
            exit;
        }
        $row = PodcastRepo::get($episodeId);
        if (!$row || empty($row['published_at']) || (int)$row['published_at'] > time()) {
            Render::sendError(404);
        }
        $html = Render::renderPodcastEpisode($row);
        $putCache($path, $html);
        echo $html;
        exit;
    }

    // Search — always PHP, never published as a static file (results are per-query).
    if ($path === '/search') {
        $q = trim((string)($_GET['q'] ?? ''));
        $results = $q !== '' ? Search::query($q, 30) : [];
        header('X-Robots-Tag: noindex');
        $isHx = strtolower((string)($_SERVER['HTTP_HX_REQUEST'] ?? '')) === 'true';
        if ($isHx) {
            header('Content-Type: text/html; charset=UTF-8');
            echo Render::renderSearchResultsFragment($results, $q);
        } else {
            echo Render::renderSearchPage($results, $q);
        }
        exit;
    }

    // Standard pages
    $page = PageRepo::getBySlug($path);
    if (!$page) {
        $filename = ltrim($path, '/') ?: 'home';
        // Internal Twig/search templates live in `pages` without a public slug.
        // They are rendered by their owning route only — never by filename.
        if (!in_array($filename, Seo::TEMPLATE_FILENAMES, true)) {
            $page = PageRepo::get($filename);
        }
    }
    if (!$page) {
        Render::sendError(404);
    }
    // The seeded error pages (/404, /403, /500) must answer with their real status.
    $errorCodes = ['_404' => 404, '_403' => 403, '_500' => 500];
    if (isset($errorCodes[$page['filename'] ?? ''])) {
        Render::sendError($errorCodes[$page['filename']]);
    }
    // Older saves may have given a template row a slug (/blog-single). It is
    // still a template: only its owning route (/blog/…, /search) renders it.
    if (in_array($page['filename'] ?? '', Seo::TEMPLATE_FILENAMES, true)) {
        Render::sendError(404);
    }

    $html = Render::renderPageRow($page);
    $putCache($path, $html);
    echo $html;
} catch (Throwable $e) {
    error_log('Forma error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo Render::staticError(500);
}
