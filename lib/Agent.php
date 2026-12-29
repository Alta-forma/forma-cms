<?php
/**
 * Forma – Agent API token auth, scopes, audit.
 */
class Agent {
    public const SCOPES = [
        'content:read',
        'content:write',
        'content:delete',
        'media:write',
        'media:delete',
        'site:write',
        'rollback:write',
        'settings:write',
        'backup:read',
        'podcast:write',
    ];

    public static function createToken(string $name, array $scopes): array {
        $name = trim($name) ?: 'Agent';
        $scopes = array_values(array_intersect($scopes, self::SCOPES));
        if (!$scopes) {
            $scopes = ['content:read'];
        }
        $raw = 'fx_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        Database::get()->execute(
            'INSERT INTO api_tokens (name, token_hash, scopes) VALUES (?, ?, ?)',
            [$name, $hash, json_encode($scopes)]
        );
        return [
            'id'     => Database::get()->lastInsertId(),
            'name'   => $name,
            'scopes' => $scopes,
            'token'  => $raw, // shown once
        ];
    }

    public static function listTokens(): array {
        return Database::get()->query(
            'SELECT id, name, scopes, created_at, last_used, revoked_at
             FROM api_tokens
             WHERE oauth_client_id IS NULL
             ORDER BY created_at DESC'
        );
    }

    public static function revokeToken(int $id): void {
        Database::get()->execute(
            'UPDATE api_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
            [time(), $id]
        );
    }

    public static function authenticate(?string $expectedAudience = null): array {
        $raw = self::extractBearerToken();
        if ($raw === '') {
            self::authFail('Missing Bearer token', $expectedAudience);
        }
        $hash = hash('sha256', $raw);
        $row = Database::get()->queryOne(
            'SELECT * FROM api_tokens WHERE token_hash = ?',
            [$hash]
        );
        if (!$row || !empty($row['revoked_at'])) {
            self::authFail('Invalid or revoked token', $expectedAudience);
        }
        if (!empty($row['expires_at']) && (int)$row['expires_at'] <= time()) {
            Database::get()->execute(
                'UPDATE api_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
                [time(), (int)$row['id']]
            );
            self::authFail('Expired token', $expectedAudience);
        }
        $audience = trim((string)($row['audience'] ?? ''));
        if ($audience !== '' && ($expectedAudience === null || !hash_equals($audience, $expectedAudience))) {
            self::authFail('Token is not valid for this resource', $expectedAudience);
        }

        $sec = Database::get()->getSetting('security');
        if (($sec['agent_https_only'] ?? true)
            && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
            && (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https')
            && !self::isLocalRequest()
        ) {
            self::fail(403, 'Agent API requires HTTPS');
        }

        // Simple rate limit: 120 requests / minute / token
        $window = time() - 60;
        $count = Database::get()->queryOne(
            'SELECT COUNT(*) AS c FROM api_audit WHERE token_id = ? AND created_at >= ?',
            [$row['id'], $window]
        );
        if (($count['c'] ?? 0) > 120) {
            self::fail(429, 'Rate limit exceeded');
        }

        Database::get()->execute('UPDATE api_tokens SET last_used = ? WHERE id = ?', [time(), $row['id']]);
        $row['scopes'] = json_decode($row['scopes'] ?: '[]', true) ?: [];
        return $row;
    }

    private static function authFail(string $message, ?string $resource = null): void {
        if ($resource !== null && class_exists('AgentOAuth')) {
            $metadata = AgentOAuth::issuer() . '/.well-known/oauth-protected-resource';
            $scopes = implode(' ', AgentOAuth::SITE_EDITOR_SCOPES);
            header(
                'WWW-Authenticate: Bearer resource_metadata="' . $metadata
                . '", scope="' . $scopes . '"'
            );
        }
        self::fail(401, $message);
    }

    public static function requireScope(array $token, string $scope): void {
        if (!in_array($scope, $token['scopes'] ?? [], true)) {
            self::fail(403, 'Missing scope: ' . $scope);
        }
    }

    public static function requireAnyScope(array $token, array $scopes): void {
        foreach ($scopes as $scope) {
            if (in_array($scope, $token['scopes'] ?? [], true)) {
                return;
            }
        }
        self::fail(403, 'Missing one of scopes: ' . implode(', ', $scopes));
    }

    public static function audit(array $token, string $action, string $path = '', string $summary = ''): void {
        Database::get()->execute(
            'INSERT INTO api_audit (token_id, action, path, ip, summary) VALUES (?, ?, ?, ?, ?)',
            [
                $token['id'] ?? null,
                $action,
                $path,
                $_SERVER['REMOTE_ADDR'] ?? '',
                $summary,
            ]
        );
    }

    public static function helpDocument(?array $token = null): array {
        $how = [
            'storage' => 'Single SQLite file (database/forma.db). Portable.',
            'pages' => 'HTML/Twig or Markdown in pages table. Full HTML docs are served as-is; META block holds slug + SEO fields. Put [[seo]] in <head> (its own line) to pin where Forma emits title/OG/JSON-LD. Deleting [[seo]] after pinning turns head tags off for that template (warning: seo_slot_removed). Pages that never had the token still auto-inject after <head>.',
            'posts' => 'Markdown blog posts. Public only when published_at <= now. SEO in seo_json. Head tags come from the blog-single template’s [[seo]] slot (one chip covers every post).',
            'snippets' => 'Reusable HTML/Twig fragments via [[shortcode]] in content. [[seo]] is reserved (not a snippet). Nested snippets expand up to 4 levels; cycles leave an HTML comment instead of hanging.',
            'uploads' => 'Files in /uploads; referenced as uploads/filename.',
            'seo' => 'Sitewide Settings→SEO. Per-URL <head> is generated at [[seo]] (or auto-injected). Public /robots.txt + /sitemap.xml + /llms.txt auto-generated (or manual bodies). JSON-LD includes breadcrumbs, and PodcastEpisode/PodcastSeries on podcast pages when licensed.',
            'seo_health' => 'GET /api/v1/pages and /api/v1/posts attach seo_ok (bool) + seo_issues[] per row — no need to fetch every doc to find what needs SEO work. GET /api/v1/seo → health.issues[] is the sitewide report (dupes, missing favicon, schema fields, etc).',
            'faq' => 'FAQPage JSON-LD is generated automatically from visible markup — no separate data to write. Wrap Q&A pairs in <div data-fx-faq>…</div> using <details class="fx-faq-item"><summary>Question</summary><div class="fx-faq-a"><p>Answer</p></div></details> and include the [[faq-ui]] snippet once on the page for the accordion styling (native <details>, no JS required). Google requires the JSON-LD to match visible content, so always author the real HTML — don\'t just paste JSON-LD.',
            'custom_schema' => 'For schema.org types Forma doesn\'t build a UI for (Event, Recipe, Course, etc.), add <script type="application/ld+json" data-fx-schema>{"@type":"Event",…}</script> anywhere in page/post content. It\'s validated on save (missing "@type" or invalid JSON comes back as a warning and is dropped, not published) and merged into the single generated <script> in <head> — the raw tag you wrote is stripped from the body. Accepts one object, an array of objects, or {"@graph":[…]}.',
            'redirects' => 'GET/PUT /api/v1/redirects, DELETE /api/v1/redirects/{id}. from_path is normalized to a leading-slash path (full URLs get their path extracted); status 301|302|307|308. Cannot redirect /admin or /api paths. Optionally set utm_source, utm_medium, utm_campaign — these are appended to the destination URL for campaign tracking (e.g., /mailer → /give?utm_source=mailer).',
            'analytics' => 'Privacy-friendly first-party tracking (no cookies/IPs). Settings → SEO enables it. GET /api/v1/analytics returns totals, top pages, top sources, UTM campaigns, and sources for a specific page over a date range. Query params: start, end (dates or timestamps), path (optional), limit. Returns {enabled:false} when off. content:read scope.',
            'admin' => 'htmx admin at /admin/. Agents should prefer this API over scraping admin HTML.',
            'uptime' => 'GET /up (no auth) JSON {ok,php,version,ts,fallback}. Static stamp: /fallback/php-ok.json. If stamp is 200 but /up is “No input file specified”, PHP/FastCGI is down.',
            'html_cache' => 'Settings→Cache "HTML cache" (cache.static_fallback) writes every page/post/episode to fallback/*.html on every save; Apache serves those files directly (see fallback.marker in /up). Paths without a built file fall through to a live PHP render. "Rebuild HTML cache" rebuilds everything + the search index in one pass.',
            'rollback' => 'Agent edits publish immediately. Before the first agent write, Forma automatically protects the current site as the single last-known-good rollback point. Further writes do not move it. GET /api/v1/checkpoint reports the state; POST /api/v1/checkpoint/restore puts the site back; POST /api/v1/checkpoint/accept moves the point to the current site. Never accept unless the human explicitly says the live site looks right.',
            'update' => 'Forma updates to new GitHub releases via Settings → Forma core or POST /api/v1/update/apply. Updates require settings:write scope, verify site identity (refusing on mismatch), backup both forma.db and app files before applying, run a post-update health check, and auto-rollback on failure. GET /api/v1/update/check returns {installed, latest, can_update, identity}. POST /api/v1/update/rollback restores the previous release.',
            'subscription_chatbots' => 'Claude, ChatGPT custom connectors, Grok, and Perplexity connect to /api/v1/mcp using Streamable HTTP. OAuth 2.1 discovery, dynamic registration, PKCE, and browser consent are automatic: paste the MCP URL, sign in to Forma, and approve Site editor access. ChatGPT Actions may import /api/v1/openapi.json and use a manual Bearer token.',
            'wire' => 'Host firewalls (mod_security and similar) reject request bodies that contain HTML or JavaScript before PHP runs — HTTP 418 with an HTML page, not a Forma error. Send page/snippet HTML as content_b64 and post markdown as body_b64 (standard base64, whitespace ignored). First-party clients wrap the whole JSON as {"fxb":"<base64>"} instead. Raw content/body still works on hosts that do not filter.',
            'publish' => 'Compatibility alias for html_cache.',
            'search' => 'GET /search?q=… — SQLite FTS5 (or LIKE fallback) over pages + published posts + licensed podcast episodes. htmx fragment when header HX-Request: true, full page otherwise. Always PHP, never published as a static file, always noindex. The [[search]] snippet renders the box.',
            'docs' => 'See AGENTS.md and README.md in the Forma project root.',
        ];
        $document = [
            'product' => defined('FORMA_PRODUCT') ? FORMA_PRODUCT : 'Forma',
            'version' => defined('FORMA_VERSION') ? FORMA_VERSION : '0',
            'auth' => [
                'header' => 'Authorization: Bearer fx_…',
                'oauth' => 'Remote MCP connectors discover OAuth automatically; manual tokens are an advanced fallback.',
                'alt_headers' => ['X-Forma-Token: fx_…', 'X-Api-Key: fx_…'],
                'scopes' => self::SCOPES,
            ],
            'how_forma_works' => $how,
            'how_formax_works' => $how, // alias — older agents look for this key

            'endpoints' => [
                ['GET', '/api/v1/help', 'This document', null],
                ['GET', '/api/v1/openapi.json or .yaml', 'Public ChatGPT Actions contract (contains no credentials)', null],
                ['POST', '/api/v1/mcp', 'Remote MCP Streamable HTTP endpoint', 'token scopes filter tools/list'],
                ['GET', '/api/v1/site', 'Site + SEO summary', 'content:read'],
                ['GET/PUT', '/api/v1/site-settings', 'Read/update safe public identity fields (never security or canonical site URL)', 'content:read / site:write'],
                ['GET', '/api/v1/pages', 'List pages', 'content:read'],
                ['GET', '/api/v1/pages/{filename}', 'Get page (+ meta/seo)', 'content:read'],
                ['PUT', '/api/v1/pages/{filename}', 'Create/update page {content,content_type,slug,seo{…}}', 'content:write'],
                ['DELETE', '/api/v1/pages/{filename}', 'Delete page', 'content:delete'],
                ['GET', '/api/v1/posts', 'List posts', 'content:read'],
                ['GET', '/api/v1/posts/{filename}', 'Get post', 'content:read'],
                ['PUT', '/api/v1/posts/{filename}', 'Create/update post (+ seo fields)', 'content:write'],
                ['DELETE', '/api/v1/posts/{filename}', 'Delete post', 'content:delete'],
                ['GET', '/api/v1/snippets', 'List snippets', 'content:read'],
                ['GET', '/api/v1/snippets/{filename}', 'Get snippet', 'content:read'],
                ['PUT', '/api/v1/snippets/{filename}', 'Save snippet {shortcode,content}', 'content:write'],
                ['DELETE', '/api/v1/snippets/{filename}', 'Delete snippet', 'content:delete'],
                ['GET', '/api/v1/media', 'List uploads', 'content:read'],
                ['POST', '/api/v1/media', 'Upload multipart file=… OR JSON {filename,content_base64}', 'media:write'],
                ['DELETE', '/api/v1/media/{filename}', 'Delete upload', 'media:delete'],
                ['GET', '/api/v1/settings', 'All settings', 'content:read'],
                ['GET', '/api/v1/settings/{section}', 'Get settings section (site,blog,seo,cache,…)', 'content:read'],
                ['PUT', '/api/v1/settings/{section}', 'Merge-update settings section', 'settings:write'],
                ['GET', '/api/v1/seo', 'SEO settings + health report + robots/sitemap/llms preview', 'content:read'],
                ['PUT', '/api/v1/seo', 'Update SEO settings', 'site:write / settings:write'],
                ['GET', '/api/v1/analytics', 'Visitor analytics: totals, top pages, sources, campaigns. Query: start, end (dates/timestamps), path (optional), limit', 'content:read'],
                ['GET', '/api/v1/redirects', 'List 301/302 redirects', 'content:read'],
                ['PUT', '/api/v1/redirects', 'Create/update a redirect {id?,from_path,to_url,status,enabled,note,utm_source,utm_medium,utm_campaign}', 'settings:write'],
                ['DELETE', '/api/v1/redirects/{id}', 'Delete a redirect', 'settings:write'],
                ['GET', '/api/v1/health', 'Filesystem sanity check (bad upload / nested folders)', 'content:read'],
                ['GET', '/api/v1/checkpoint', 'Last-known-good rollback status', 'content:read'],
                ['POST', '/api/v1/checkpoint/restore', 'Put the site back to the last-known-good point', 'rollback:write'],
                ['POST', '/api/v1/checkpoint/accept', 'Mark the current site good; only after explicit human approval', 'rollback:write'],
                ['POST', '/api/v1/cache/flush', 'Flush PHP cache', 'settings:write'],
                ['GET', '/api/v1/export', 'Versioned JSON export (no binaries)', 'backup:read'],
                ['GET', '/api/v1/export/site', 'Full site package zip (DB + uploads + manifest)', 'backup:read'],
                ['POST', '/api/v1/import/site', 'Restore site package (multipart package=.zip)', 'settings:write'],
                ['GET', '/api/v1/episodes', 'List podcast episodes', 'content:read'],
                ['PUT', '/api/v1/episodes/{id}', 'Save episode', 'podcast:write'],
                ['DELETE', '/api/v1/episodes/{id}', 'Delete episode', 'podcast:write'],
                ['GET', '/api/v1/update/status', 'Full update status (installed, latest, preflight, identity, can_update)', 'settings:write'],
                ['GET', '/api/v1/update/check', 'Check for updates (lighter than status)', 'settings:write'],
                ['POST', '/api/v1/update/apply', 'Apply latest release (backs up DB + app first, verifies health)', 'settings:write'],
                ['POST', '/api/v1/update/rollback', 'Rollback last update {backup?}', 'settings:write'],
                ['GET', '/search?q=…', 'Public site search (not under /api/v1, no auth)', null],
            ],
            'seo_fields' => Seo::PAGE_META_KEYS,
            'site_package' => [
                'format' => SitePackage::FORMAT,
                'format_version' => SitePackage::FORMAT_VERSION,
                'schema_version' => SitePackage::SCHEMA_VERSION,
            ],
            'public_urls' => ['/up', '/search', '/robots.txt', '/sitemap.xml', '/llms.txt', '/feed.xml', '/feed.json', '/fallback/php-ok.json'],
        ];
        if ($token !== null) {
            $granted = array_values($token['scopes'] ?? []);
            $document['auth']['granted_scopes'] = $granted;
            $document['endpoints'] = array_values(array_filter(
                $document['endpoints'],
                static function (array $endpoint) use ($granted): bool {
                    $required = (string)($endpoint[3] ?? '');
                    preg_match_all('/[a-z]+:(?:read|write|delete)/', $required, $matches);
                    return !$matches[0] || (bool)array_intersect($matches[0], $granted);
                }
            ));
        }
        return $document;
    }

    public static function json($data, int $code = 200): void {
        http_response_code($code);
        header('Content-Type: application/json; charset=UTF-8');
        $ver = defined('FORMA_VERSION') ? FORMA_VERSION : '0';
        header('X-Forma-Version: ' . $ver);
        header('X-FormaX-Version: ' . $ver); // alias for older clients
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function fail(int $code, string $message): void {
        self::json(['error' => $message], $code);
    }

    /**
     * Loopback only. Private ranges (10/8, 192.168/16) are not "local" — a
     * reverse proxy or NAT in front of the vhost would make every visitor look
     * local and silently disable the HTTPS requirement.
     */
    public static function isLocalRequest(): bool {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip === '::1' || str_starts_with($ip, '127.');
    }

    /** Read Bearer token across Apache CGI / DreamHost quirks. */
    private static function extractBearerToken(): string {
        $candidates = [
            $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['HTTP_X_FORMA_TOKEN'] ?? '',
            $_SERVER['HTTP_X_API_KEY'] ?? '',
        ];
        if (function_exists('getallheaders')) {
            foreach (getallheaders() ?: [] as $k => $v) {
                if (strcasecmp((string)$k, 'Authorization') === 0
                    || strcasecmp((string)$k, 'X-Forma-Token') === 0
                    || strcasecmp((string)$k, 'X-Api-Key') === 0
                ) {
                    $candidates[] = (string)$v;
                }
            }
        }
        foreach ($candidates as $hdr) {
            $hdr = trim((string)$hdr);
            if ($hdr === '') {
                continue;
            }
            if (preg_match('/^Bearer\s+(\S+)/i', $hdr, $m)) {
                return $m[1];
            }
            // Bare token in X-Forma-Token / X-Api-Key
            if (str_starts_with($hdr, 'fx_')) {
                return $hdr;
            }
        }
        return '';
    }
}
