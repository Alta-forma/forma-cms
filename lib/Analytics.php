<?php
/**
 * Forma Analytics — Privacy-friendly visitor tracking plus third-party providers.
 * No cookies, no IPs, no personal data. Everything in SQLite.
 */
class Analytics {
    private const BOT_PATTERNS = [
        'bot', 'crawl', 'spider', 'slurp', 'facebook', 'twitter', 'whatsapp',
        'telegram', 'discord', 'slack', 'preview', 'fetch', 'curl', 'wget',
        'python', 'java', 'go-http', 'ruby', 'perl', 'php', 'node', 'axios',
        'headless', 'phantom', 'selenium', 'puppeteer', 'playwright',
        'lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'uptime', 'monitor',
    ];

    public static function ensureTable(): void {
        Database::get()->pdo()->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS analytics_pageviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                path TEXT NOT NULL,
                referrer_domain TEXT,
                utm_source TEXT,
                utm_medium TEXT,
                utm_campaign TEXT,
                device_type TEXT NOT NULL DEFAULT 'desktop',
                is_form_page INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL DEFAULT (strftime('%s','now'))
            );
            CREATE INDEX IF NOT EXISTS idx_analytics_created ON analytics_pageviews(created_at);
            CREATE INDEX IF NOT EXISTS idx_analytics_path ON analytics_pageviews(path);

            CREATE TABLE IF NOT EXISTS analytics_daily (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                date TEXT NOT NULL,
                path TEXT NOT NULL,
                referrer_domain TEXT,
                utm_source TEXT,
                utm_medium TEXT,
                utm_campaign TEXT,
                device_type TEXT NOT NULL DEFAULT 'desktop',
                is_form_page INTEGER NOT NULL DEFAULT 0,
                pageviews INTEGER NOT NULL DEFAULT 1,
                UNIQUE(date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page)
            );
            CREATE INDEX IF NOT EXISTS idx_analytics_daily_date ON analytics_daily(date);
        SQL);
    }

    public static function isEnabled(): bool {
        return !empty(Database::get()->getSetting('seo')['analytics_enabled']);
    }

    public static function isBot(string $ua): bool {
        $ua = strtolower($ua);
        foreach (self::BOT_PATTERNS as $p) {
            if (str_contains($ua, $p)) return true;
        }
        return false;
    }

    public static function parseDeviceType(string $ua): string {
        $ua = strtolower($ua);
        if (preg_match('/mobile|android|iphone|ipod|blackberry|iemobile/i', $ua)) return 'mobile';
        if (preg_match('/ipad|tablet|kindle|silk|playbook/i', $ua)) return 'tablet';
        return 'desktop';
    }

    public static function parseReferrerDomain(string $ref): ?string {
        if ($ref === '' || $ref === '-') return null;
        $host = parse_url($ref, PHP_URL_HOST);
        if (!$host) return null;
        $host = strtolower(preg_replace('/^www\./', '', $host));
        $own = strtolower(preg_replace('/^www\./', '', parse_url(Seo::siteUrl(), PHP_URL_HOST) ?? ''));
        return $host === $own ? null : $host;
    }

    public static function isFormPage(string $path): bool {
        return (bool)preg_match('/give|donate|support|contribute|contact|apply|register|signup/i', $path);
    }

    public static function record(array $data): bool {
        if (!self::isEnabled()) return false;
        $ua = $data['user_agent'] ?? '';
        if (self::isBot($ua)) return false;

        $path = trim($data['path'] ?? '/');
        if ($path === '' || str_starts_with($path, '/admin') || str_starts_with($path, '/api')) return false;
        $path = '/' . ltrim($path, '/');

        self::ensureTable();
        Database::get()->execute(
            'INSERT INTO analytics_pageviews (path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $path,
                self::parseReferrerDomain($data['referrer'] ?? ''),
                self::sanitizeUtm($data['utm_source'] ?? ''),
                self::sanitizeUtm($data['utm_medium'] ?? ''),
                self::sanitizeUtm($data['utm_campaign'] ?? ''),
                self::parseDeviceType($ua),
                self::isFormPage($path) ? 1 : 0,
            ]
        );
        return true;
    }

    private static function sanitizeUtm(?string $v): ?string {
        if ($v === null || $v === '') return null;
        $v = preg_replace('/[^\w\-_.@]/u', '', trim($v));
        return $v === '' ? null : mb_substr($v, 0, 100);
    }

    /** Roll up old pageviews into daily aggregates. Called by housekeeping. */
    public static function rollup(int $keepDays = 7): int {
        self::ensureTable();
        $db = Database::get();
        $cutoff = time() - ($keepDays * 86400);

        $rows = $db->query(
            "SELECT date(created_at, 'unixepoch') as date, path, referrer_domain,
                    utm_source, utm_medium, utm_campaign, device_type, is_form_page, COUNT(*) as pageviews
             FROM analytics_pageviews WHERE created_at < ?
             GROUP BY date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page",
            [$cutoff]
        );
        $n = 0;
        foreach ($rows as $r) {
            $db->execute(
                'INSERT INTO analytics_daily (date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page, pageviews)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT DO UPDATE SET pageviews = pageviews + excluded.pageviews',
                [$r['date'], $r['path'], $r['referrer_domain'], $r['utm_source'], $r['utm_medium'], $r['utm_campaign'], $r['device_type'], $r['is_form_page'], $r['pageviews']]
            );
            $n++;
        }
        $db->execute('DELETE FROM analytics_pageviews WHERE created_at < ?', [$cutoff]);
        $db->execute('DELETE FROM analytics_daily WHERE date < ?', [date('Y-m-d', time() - 365 * 86400)]);
        return $n;
    }

    // =========================================================================
    // Query methods
    // =========================================================================

    public static function getSummary(int $start, int $end): array {
        self::ensureTable();
        $db = Database::get();
        $sd = date('Y-m-d', $start);
        $ed = date('Y-m-d', $end);
        $d = (int)($db->queryOne('SELECT COUNT(*) as c FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ?', [$start, $end])['c'] ?? 0);
        $a = (int)($db->queryOne('SELECT COALESCE(SUM(pageviews),0) as c FROM analytics_daily WHERE date >= ? AND date <= ?', [$sd, $ed])['c'] ?? 0);
        return ['total' => $d + $a];
    }

    public static function getTopPages(int $start, int $end, int $limit = 15): array {
        return self::combine(
            Database::get()->query('SELECT path, COUNT(*) as v, MAX(is_form_page) as f FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ? GROUP BY path', [$start, $end]),
            Database::get()->query('SELECT path, SUM(pageviews) as v, MAX(is_form_page) as f FROM analytics_daily WHERE date >= ? AND date <= ? GROUP BY path', [date('Y-m-d', $start), date('Y-m-d', $end)]),
            'path', $limit, true
        );
    }

    public static function getTopSources(int $start, int $end, int $limit = 15): array {
        return self::combine(
            Database::get()->query("SELECT COALESCE(referrer_domain,'direct') as src, COUNT(*) as v FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ? GROUP BY src", [$start, $end]),
            Database::get()->query("SELECT COALESCE(referrer_domain,'direct') as src, SUM(pageviews) as v FROM analytics_daily WHERE date >= ? AND date <= ? GROUP BY src", [date('Y-m-d', $start), date('Y-m-d', $end)]),
            'src', $limit
        );
    }

    public static function getUtmCampaigns(int $start, int $end, int $limit = 15): array {
        self::ensureTable();
        $db = Database::get();
        $sd = date('Y-m-d', $start);
        $ed = date('Y-m-d', $end);
        $combined = [];
        foreach (array_merge(
            $db->query('SELECT utm_source, utm_medium, utm_campaign, COUNT(*) as v FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ? AND utm_source IS NOT NULL GROUP BY utm_source, utm_medium, utm_campaign', [$start, $end]),
            $db->query('SELECT utm_source, utm_medium, utm_campaign, SUM(pageviews) as v FROM analytics_daily WHERE date >= ? AND date <= ? AND utm_source IS NOT NULL GROUP BY utm_source, utm_medium, utm_campaign', [$sd, $ed])
        ) as $r) {
            $k = ($r['utm_source'] ?? '') . '|' . ($r['utm_medium'] ?? '') . '|' . ($r['utm_campaign'] ?? '');
            if (!isset($combined[$k])) $combined[$k] = ['utm_source' => $r['utm_source'], 'utm_medium' => $r['utm_medium'], 'utm_campaign' => $r['utm_campaign'], 'views' => 0];
            $combined[$k]['views'] += (int)$r['v'];
        }
        usort($combined, fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    public static function getSourcesForPage(string $path, int $start, int $end, int $limit = 15): array {
        self::ensureTable();
        $db = Database::get();
        $sd = date('Y-m-d', $start);
        $ed = date('Y-m-d', $end);
        $combined = [];
        foreach (array_merge(
            $db->query("SELECT COALESCE(referrer_domain,'direct') as src, utm_source, utm_medium, utm_campaign, COUNT(*) as v FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ? AND path = ? GROUP BY src, utm_source, utm_medium, utm_campaign", [$start, $end, $path]),
            $db->query("SELECT COALESCE(referrer_domain,'direct') as src, utm_source, utm_medium, utm_campaign, SUM(pageviews) as v FROM analytics_daily WHERE date >= ? AND date <= ? AND path = ? GROUP BY src, utm_source, utm_medium, utm_campaign", [$sd, $ed, $path])
        ) as $r) {
            $k = ($r['src'] ?? '') . '|' . ($r['utm_source'] ?? '') . '|' . ($r['utm_medium'] ?? '') . '|' . ($r['utm_campaign'] ?? '');
            if (!isset($combined[$k])) $combined[$k] = ['source' => $r['src'], 'utm_source' => $r['utm_source'], 'utm_medium' => $r['utm_medium'], 'utm_campaign' => $r['utm_campaign'], 'views' => 0];
            $combined[$k]['views'] += (int)$r['v'];
        }
        usort($combined, fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    private static function combine(array $a, array $b, string $key, int $limit, bool $trackForm = false): array {
        $c = [];
        foreach (array_merge($a, $b) as $r) {
            $k = $r[$key];
            if (!isset($c[$k])) $c[$k] = [$key => $k, 'views' => 0, 'is_form' => 0];
            $c[$k]['views'] += (int)($r['v'] ?? 0);
            if ($trackForm) $c[$k]['is_form'] = max($c[$k]['is_form'], (int)($r['f'] ?? 0));
        }
        usort($c, fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($c, 0, $limit);
    }

    /**
     * Comprehensive report for the API/MCP analytics endpoint.
     * @param int $start Unix timestamp
     * @param int $end Unix timestamp
     * @param string|null $path Filter to this page
     * @param int $limit Max rows per list
     */
    public static function getReport(int $start, int $end, ?string $path = null, int $limit = 15): array {
        if (!self::isEnabled()) {
            return ['enabled' => false];
        }
        self::ensureTable();
        $limit = max(1, min(100, $limit));
        $report = [
            'enabled' => true,
            'range' => [
                'start' => date('Y-m-d', $start),
                'end' => date('Y-m-d', $end),
            ],
            'summary' => self::getSummary($start, $end),
            'top_pages' => self::getTopPages($start, $end, $limit),
            'top_sources' => self::getTopSources($start, $end, $limit),
            'campaigns' => self::getUtmCampaigns($start, $end, $limit),
        ];
        if ($path !== null) {
            $report['page_sources'] = self::getSourcesForPage($path, $start, $end, $limit);
        }
        return $report;
    }

    // =========================================================================
    // Built-in tracking script
    // =========================================================================

    public static function trackingScript(): string {
        if (!self::isEnabled()) return '';
        return <<<'JS'
<script data-fx-analytics="forma">(function(){if(navigator.webdriver)return;var d={path:location.pathname,referrer:document.referrer,utm_source:new URLSearchParams(location.search).get('utm_source')||'',utm_medium:new URLSearchParams(location.search).get('utm_medium')||'',utm_campaign:new URLSearchParams(location.search).get('utm_campaign')||''};navigator.sendBeacon?navigator.sendBeacon('/api/v1/analytics/beacon',JSON.stringify(d)):fetch('/api/v1/analytics/beacon',{method:'POST',body:JSON.stringify(d)})})();</script>
JS;
    }

    // =========================================================================
    // Third-party providers
    // =========================================================================

    public static function validateGA4Id(string $id): ?string {
        $id = strtoupper(trim($id));
        if (preg_match('/^G-[A-Z0-9]{6,12}$/', $id)) return $id;
        if (preg_match('/\b(G-[A-Z0-9]{6,12})\b/i', $id, $m)) return strtoupper($m[1]);
        return null;
    }

    public static function ga4Script(array $seo): string {
        if (empty($seo['ga4_enabled'])) return '';
        $id = self::validateGA4Id((string)($seo['ga4_id'] ?? ''));
        if (!$id) return '';
        $e = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        return "<script async src=\"https://www.googletagmanager.com/gtag/js?id={$e}\" data-fx-analytics=\"ga4\"></script>\n<script data-fx-analytics=\"ga4\">window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','{$e}');</script>";
    }

    public static function validatePlausibleDomain(string $d): ?string {
        $d = strtolower(preg_replace('#^https?://|/$#', '', trim($d)));
        return preg_match('/^[a-z0-9][a-z0-9\-\.]*[a-z0-9]$/', $d) ? $d : null;
    }

    public static function plausibleScript(array $seo): string {
        if (empty($seo['plausible_enabled'])) return '';
        $d = self::validatePlausibleDomain((string)($seo['plausible_domain'] ?? ''));
        if (!$d) return '';
        $url = trim((string)($seo['plausible_script_url'] ?? '')) ?: 'https://plausible.io/js/script.js';
        if (!preg_match('#^https://[a-z0-9\-\.]+/[a-z0-9/\-\.]+\.js$#i', $url)) $url = 'https://plausible.io/js/script.js';
        return '<script defer data-domain="' . htmlspecialchars($d, ENT_QUOTES, 'UTF-8') . '" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" data-fx-analytics="plausible"></script>';
    }

    public static function validateFathomId(string $id): ?string {
        $id = strtoupper(trim($id));
        return preg_match('/^[A-Z]{8}$/', $id) ? $id : null;
    }

    public static function fathomScript(array $seo): string {
        if (empty($seo['fathom_enabled'])) return '';
        $id = self::validateFathomId((string)($seo['fathom_id'] ?? ''));
        if (!$id) return '';
        return '<script src="https://cdn.usefathom.com/script.js" data-site="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '" defer data-fx-analytics="fathom"></script>';
    }

    public static function validateUmamiWebsiteId(string $id): ?string {
        $id = strtolower(trim($id));
        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $id) ? $id : null;
    }

    public static function umamiScript(array $seo): string {
        if (empty($seo['umami_enabled'])) return '';
        $url = trim((string)($seo['umami_script_url'] ?? ''));
        $id = self::validateUmamiWebsiteId((string)($seo['umami_website_id'] ?? ''));
        if (!$url || !$id || !preg_match('#^https://[a-z0-9\-\.]+#i', $url)) return '';
        return '<script defer src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" data-website-id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '" data-fx-analytics="umami"></script>';
    }

    public static function validateCloudflareToken(string $t): ?string {
        $t = trim($t);
        if (preg_match('/^[a-f0-9]{32}$/', $t)) return $t;
        if (preg_match('/\b([a-f0-9]{32})\b/', $t, $m)) return $m[1];
        return null;
    }

    public static function cloudflareScript(array $seo): string {
        if (empty($seo['cloudflare_enabled'])) return '';
        $t = self::validateCloudflareToken((string)($seo['cloudflare_token'] ?? ''));
        if (!$t) return '';
        return '<script defer src="https://static.cloudflareinsights.com/beacon.min.js" data-cf-beacon=\'{"token":"' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '"}\' data-fx-analytics="cloudflare"></script>';
    }

    public static function customSnippet(array $seo): string {
        if (empty($seo['custom_analytics_enabled'])) return '';
        $s = trim((string)($seo['custom_analytics_snippet'] ?? ''));
        return $s === '' ? '' : $s;
    }

    /** All enabled scripts, injected via [[seo]]. */
    public static function allScripts(): string {
        $seo = Database::get()->getSetting('seo');
        $out = [];
        if (($s = self::trackingScript()) !== '') $out[] = $s;
        if (($s = self::ga4Script($seo)) !== '') $out[] = $s;
        if (($s = self::plausibleScript($seo)) !== '') $out[] = $s;
        if (($s = self::fathomScript($seo)) !== '') $out[] = $s;
        if (($s = self::umamiScript($seo)) !== '') $out[] = $s;
        if (($s = self::cloudflareScript($seo)) !== '') $out[] = $s;
        if (($s = self::customSnippet($seo)) !== '') $out[] = $s;
        return implode("\n", $out);
    }
}
