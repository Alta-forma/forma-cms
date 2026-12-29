<?php
/**
 * Forma Analytics — Privacy-friendly, first-party visitor analytics,
 * plus optional third-party provider integrations.
 *
 * Built-in tracking records pageviews without cookies, personal data, or
 * full IP addresses. Everything stays in SQLite. No external requests.
 *
 * Third-party providers (GA4, Plausible, Fathom, Umami, Cloudflare) are
 * independently toggleable and inject their scripts via the SEO chip.
 */
class Analytics {
    /** Bot patterns — common crawlers and automation tools. */
    private const BOT_PATTERNS = [
        'bot', 'crawl', 'spider', 'slurp', 'facebook', 'twitter', 'whatsapp',
        'telegram', 'discord', 'slack', 'preview', 'fetch', 'curl', 'wget',
        'python', 'java', 'go-http', 'ruby', 'perl', 'php', 'node', 'axios',
        'headless', 'phantom', 'selenium', 'puppeteer', 'playwright',
        'lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'uptime',
        'monitor', 'check', 'test', 'scan', 'probe', 'index', 'archive',
    ];

    /** Donation/form page indicators. */
    private const FORM_INDICATORS = [
        'give', 'donate', 'donation', 'support', 'contribute', 'checkout',
        'payment', 'form', 'signup', 'register', 'contact', 'apply',
    ];

    /** Third-party form providers we can detect. */
    private const FORM_PROVIDERS = [
        'bloomerang' => 'bloomerang',
        'donorbox' => 'donorbox',
        'givewp' => 'givewp',
        'stripe' => 'stripe',
        'paypal' => 'paypal',
        'kindful' => 'kindful',
        'classy' => 'classy',
        'networkforgood' => 'networkforgood',
    ];

    public static function ensureTable(): void {
        $db = Database::get();
        $db->pdo()->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS analytics_pageviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                path TEXT NOT NULL,
                referrer_domain TEXT,
                utm_source TEXT,
                utm_medium TEXT,
                utm_campaign TEXT,
                device_type TEXT NOT NULL DEFAULT 'desktop',
                is_form_page INTEGER NOT NULL DEFAULT 0,
                form_provider TEXT,
                created_at INTEGER NOT NULL DEFAULT (strftime('%s','now'))
            );
            CREATE INDEX IF NOT EXISTS idx_analytics_created ON analytics_pageviews(created_at);
            CREATE INDEX IF NOT EXISTS idx_analytics_path ON analytics_pageviews(path);
        SQL);

        $db->pdo()->exec(<<<'SQL'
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
        $seo = Database::get()->getSetting('seo');
        return !empty($seo['analytics_enabled']);
    }

    public static function isBot(string $userAgent): bool {
        $ua = strtolower($userAgent);
        foreach (self::BOT_PATTERNS as $pattern) {
            if (str_contains($ua, $pattern)) {
                return true;
            }
        }
        return false;
    }

    public static function parseDeviceType(string $userAgent): string {
        $ua = strtolower($userAgent);
        if (preg_match('/mobile|android|iphone|ipod|blackberry|iemobile|opera mini|opera mobi/i', $ua)) {
            return 'mobile';
        }
        if (preg_match('/ipad|tablet|kindle|silk|playbook/i', $ua)) {
            return 'tablet';
        }
        return 'desktop';
    }

    public static function parseReferrerDomain(string $referrer): ?string {
        if ($referrer === '' || $referrer === '-') {
            return null;
        }
        $host = parse_url($referrer, PHP_URL_HOST);
        if (!$host) {
            return null;
        }
        $host = strtolower($host);
        $host = preg_replace('/^www\./', '', $host);
        $siteUrl = Seo::siteUrl();
        $ownHost = strtolower(parse_url($siteUrl, PHP_URL_HOST) ?? '');
        $ownHost = preg_replace('/^www\./', '', $ownHost);
        if ($host === $ownHost) {
            return null;
        }
        return $host;
    }

    public static function isFormPage(string $path): bool {
        $path = strtolower($path);
        foreach (self::FORM_INDICATORS as $indicator) {
            if (str_contains($path, $indicator)) {
                return true;
            }
        }
        return false;
    }

    public static function detectFormProvider(string $path, ?string $pageContent = null): ?string {
        $path = strtolower($path);
        foreach (self::FORM_PROVIDERS as $key => $name) {
            if (str_contains($path, $key)) {
                return $name;
            }
        }
        if ($pageContent !== null) {
            $content = strtolower($pageContent);
            foreach (self::FORM_PROVIDERS as $key => $name) {
                if (str_contains($content, $key)) {
                    return $name;
                }
            }
        }
        return null;
    }

    /**
     * Record a pageview. Called from the beacon endpoint.
     */
    public static function record(array $data): bool {
        if (!self::isEnabled()) {
            return false;
        }

        $userAgent = $data['user_agent'] ?? '';
        if (self::isBot($userAgent)) {
            return false;
        }

        $path = trim($data['path'] ?? '/');
        if ($path === '' || str_starts_with($path, '/admin') || str_starts_with($path, '/api')) {
            return false;
        }
        $path = '/' . ltrim($path, '/');

        $referrer = $data['referrer'] ?? '';
        $referrerDomain = self::parseReferrerDomain($referrer);
        $deviceType = self::parseDeviceType($userAgent);
        $isFormPage = self::isFormPage($path) ? 1 : 0;
        $formProvider = $data['form_provider'] ?? null;
        if ($formProvider === '' || $formProvider === 'null') {
            $formProvider = null;
        }

        $utmSource = self::sanitizeUtm($data['utm_source'] ?? '');
        $utmMedium = self::sanitizeUtm($data['utm_medium'] ?? '');
        $utmCampaign = self::sanitizeUtm($data['utm_campaign'] ?? '');

        self::ensureTable();

        Database::get()->execute(
            'INSERT INTO analytics_pageviews (path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page, form_provider)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$path, $referrerDomain, $utmSource ?: null, $utmMedium ?: null, $utmCampaign ?: null, $deviceType, $isFormPage, $formProvider]
        );

        return true;
    }

    private static function sanitizeUtm(?string $value): ?string {
        if ($value === null || $value === '') {
            return null;
        }
        $value = trim($value);
        $value = preg_replace('/[^\w\-_.@]/u', '', $value);
        return mb_substr($value, 0, 100) ?: null;
    }

    /**
     * Rollup old pageviews into daily aggregates. Run from housekeeping.
     * Keeps detailed data for 7 days, then aggregates to daily buckets.
     */
    public static function rollup(int $keepDetailDays = 7): int {
        self::ensureTable();
        $db = Database::get();
        $cutoff = time() - ($keepDetailDays * 86400);
        $cutoffDate = date('Y-m-d', $cutoff);

        $rows = $db->query(
            "SELECT date(created_at, 'unixepoch') as date, path, referrer_domain,
                    utm_source, utm_medium, utm_campaign, device_type, is_form_page,
                    COUNT(*) as pageviews
             FROM analytics_pageviews
             WHERE created_at < ?
             GROUP BY date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page",
            [$cutoff]
        );

        $inserted = 0;
        foreach ($rows as $row) {
            $db->execute(
                'INSERT INTO analytics_daily (date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page, pageviews)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT(date, path, referrer_domain, utm_source, utm_medium, utm_campaign, device_type, is_form_page)
                 DO UPDATE SET pageviews = pageviews + excluded.pageviews',
                [$row['date'], $row['path'], $row['referrer_domain'], $row['utm_source'],
                 $row['utm_medium'], $row['utm_campaign'], $row['device_type'], $row['is_form_page'], $row['pageviews']]
            );
            $inserted++;
        }

        $db->execute('DELETE FROM analytics_pageviews WHERE created_at < ?', [$cutoff]);

        $oldCutoff = time() - (365 * 86400);
        $db->execute('DELETE FROM analytics_daily WHERE date < ?', [date('Y-m-d', $oldCutoff)]);

        return $inserted;
    }

    /**
     * Get summary stats for a date range.
     */
    public static function getSummary(int $startTs, int $endTs): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailedTotal = (int)($db->queryOne(
            'SELECT COUNT(*) as c FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ?',
            [$startTs, $endTs]
        )['c'] ?? 0);

        $dailyTotal = (int)($db->queryOne(
            'SELECT COALESCE(SUM(pageviews), 0) as c FROM analytics_daily WHERE date >= ? AND date <= ?',
            [$startDate, $endDate]
        )['c'] ?? 0);

        $detailedFormViews = (int)($db->queryOne(
            'SELECT COUNT(*) as c FROM analytics_pageviews WHERE created_at >= ? AND created_at <= ? AND is_form_page = 1',
            [$startTs, $endTs]
        )['c'] ?? 0);

        $dailyFormViews = (int)($db->queryOne(
            'SELECT COALESCE(SUM(pageviews), 0) as c FROM analytics_daily WHERE date >= ? AND date <= ? AND is_form_page = 1',
            [$startDate, $endDate]
        )['c'] ?? 0);

        return [
            'total_pageviews' => $detailedTotal + $dailyTotal,
            'form_page_views' => $detailedFormViews + $dailyFormViews,
        ];
    }

    /**
     * Get top pages for a date range.
     */
    public static function getTopPages(int $startTs, int $endTs, int $limit = 20): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            'SELECT path, COUNT(*) as views, MAX(is_form_page) as is_form_page
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ?
             GROUP BY path',
            [$startTs, $endTs]
        );

        $daily = $db->query(
            'SELECT path, SUM(pageviews) as views, MAX(is_form_page) as is_form_page
             FROM analytics_daily
             WHERE date >= ? AND date <= ?
             GROUP BY path',
            [$startDate, $endDate]
        );

        $combined = [];
        foreach ($detailed as $row) {
            $combined[$row['path']] = [
                'path' => $row['path'],
                'views' => (int)$row['views'],
                'is_form_page' => (int)$row['is_form_page'],
            ];
        }
        foreach ($daily as $row) {
            $path = $row['path'];
            if (isset($combined[$path])) {
                $combined[$path]['views'] += (int)$row['views'];
                $combined[$path]['is_form_page'] = max($combined[$path]['is_form_page'], (int)$row['is_form_page']);
            } else {
                $combined[$path] = [
                    'path' => $path,
                    'views' => (int)$row['views'],
                    'is_form_page' => (int)$row['is_form_page'],
                ];
            }
        }

        usort($combined, static fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    /**
     * Get top sources/referrers for a date range.
     */
    public static function getTopSources(int $startTs, int $endTs, int $limit = 20): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            "SELECT COALESCE(referrer_domain, 'direct') as source, COUNT(*) as views
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ?
             GROUP BY source",
            [$startTs, $endTs]
        );

        $daily = $db->query(
            "SELECT COALESCE(referrer_domain, 'direct') as source, SUM(pageviews) as views
             FROM analytics_daily
             WHERE date >= ? AND date <= ?
             GROUP BY source",
            [$startDate, $endDate]
        );

        $combined = [];
        foreach ($detailed as $row) {
            $combined[$row['source']] = ['source' => $row['source'], 'views' => (int)$row['views']];
        }
        foreach ($daily as $row) {
            $source = $row['source'];
            if (isset($combined[$source])) {
                $combined[$source]['views'] += (int)$row['views'];
            } else {
                $combined[$source] = ['source' => $source, 'views' => (int)$row['views']];
            }
        }

        usort($combined, static fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    /**
     * Get UTM campaigns for a date range.
     */
    public static function getUtmCampaigns(int $startTs, int $endTs, int $limit = 20): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            'SELECT utm_source, utm_medium, utm_campaign, COUNT(*) as views
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ? AND utm_source IS NOT NULL
             GROUP BY utm_source, utm_medium, utm_campaign',
            [$startTs, $endTs]
        );

        $daily = $db->query(
            'SELECT utm_source, utm_medium, utm_campaign, SUM(pageviews) as views
             FROM analytics_daily
             WHERE date >= ? AND date <= ? AND utm_source IS NOT NULL
             GROUP BY utm_source, utm_medium, utm_campaign',
            [$startDate, $endDate]
        );

        $combined = [];
        foreach ($detailed as $row) {
            $key = ($row['utm_source'] ?? '') . '|' . ($row['utm_medium'] ?? '') . '|' . ($row['utm_campaign'] ?? '');
            $combined[$key] = [
                'utm_source' => $row['utm_source'],
                'utm_medium' => $row['utm_medium'],
                'utm_campaign' => $row['utm_campaign'],
                'views' => (int)$row['views'],
            ];
        }
        foreach ($daily as $row) {
            $key = ($row['utm_source'] ?? '') . '|' . ($row['utm_medium'] ?? '') . '|' . ($row['utm_campaign'] ?? '');
            if (isset($combined[$key])) {
                $combined[$key]['views'] += (int)$row['views'];
            } else {
                $combined[$key] = [
                    'utm_source' => $row['utm_source'],
                    'utm_medium' => $row['utm_medium'],
                    'utm_campaign' => $row['utm_campaign'],
                    'views' => (int)$row['views'],
                ];
            }
        }

        usort($combined, static fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    /**
     * Get sources that led to a specific page.
     */
    public static function getSourcesForPage(string $path, int $startTs, int $endTs, int $limit = 20): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            "SELECT COALESCE(referrer_domain, 'direct') as source,
                    utm_source, utm_medium, utm_campaign, COUNT(*) as views
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ? AND path = ?
             GROUP BY source, utm_source, utm_medium, utm_campaign",
            [$startTs, $endTs, $path]
        );

        $daily = $db->query(
            "SELECT COALESCE(referrer_domain, 'direct') as source,
                    utm_source, utm_medium, utm_campaign, SUM(pageviews) as views
             FROM analytics_daily
             WHERE date >= ? AND date <= ? AND path = ?
             GROUP BY source, utm_source, utm_medium, utm_campaign",
            [$startDate, $endDate, $path]
        );

        $combined = [];
        foreach (array_merge($detailed, $daily) as $row) {
            $key = ($row['source'] ?? 'direct') . '|' . ($row['utm_source'] ?? '') . '|' . ($row['utm_medium'] ?? '') . '|' . ($row['utm_campaign'] ?? '');
            if (isset($combined[$key])) {
                $combined[$key]['views'] += (int)$row['views'];
            } else {
                $combined[$key] = [
                    'source' => $row['source'] ?? 'direct',
                    'utm_source' => $row['utm_source'],
                    'utm_medium' => $row['utm_medium'],
                    'utm_campaign' => $row['utm_campaign'],
                    'views' => (int)$row['views'],
                ];
            }
        }

        usort($combined, static fn($a, $b) => $b['views'] <=> $a['views']);
        return array_slice($combined, 0, $limit);
    }

    /**
     * Get daily breakdown of visits over time.
     */
    public static function getDailyBreakdown(int $startTs, int $endTs): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            "SELECT date(created_at, 'unixepoch') as date, COUNT(*) as views
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ?
             GROUP BY date",
            [$startTs, $endTs]
        );

        $daily = $db->query(
            'SELECT date, SUM(pageviews) as views
             FROM analytics_daily
             WHERE date >= ? AND date <= ?
             GROUP BY date',
            [$startDate, $endDate]
        );

        $combined = [];
        foreach ($detailed as $row) {
            $combined[$row['date']] = (int)$row['views'];
        }
        foreach ($daily as $row) {
            if (isset($combined[$row['date']])) {
                $combined[$row['date']] += (int)$row['views'];
            } else {
                $combined[$row['date']] = (int)$row['views'];
            }
        }

        ksort($combined);

        $result = [];
        foreach ($combined as $date => $views) {
            $result[] = ['date' => $date, 'views' => $views];
        }
        return $result;
    }

    /**
     * Get device type breakdown.
     */
    public static function getDeviceBreakdown(int $startTs, int $endTs): array {
        self::ensureTable();
        $db = Database::get();
        $startDate = date('Y-m-d', $startTs);
        $endDate = date('Y-m-d', $endTs);

        $detailed = $db->query(
            'SELECT device_type, COUNT(*) as views
             FROM analytics_pageviews
             WHERE created_at >= ? AND created_at <= ?
             GROUP BY device_type',
            [$startTs, $endTs]
        );

        $daily = $db->query(
            'SELECT device_type, SUM(pageviews) as views
             FROM analytics_daily
             WHERE date >= ? AND date <= ?
             GROUP BY device_type',
            [$startDate, $endDate]
        );

        $combined = ['desktop' => 0, 'mobile' => 0, 'tablet' => 0];
        foreach ($detailed as $row) {
            $combined[$row['device_type']] = (int)$row['views'];
        }
        foreach ($daily as $row) {
            $combined[$row['device_type']] = ($combined[$row['device_type']] ?? 0) + (int)$row['views'];
        }

        return $combined;
    }

    /**
     * Generate the tracking script for injection.
     */
    public static function trackingScript(): string {
        if (!self::isEnabled()) {
            return '';
        }

        return <<<'JS'
<script data-fx-analytics="forma">
(function(){
    if(typeof navigator!=='undefined'&&navigator.webdriver)return;
    var d=document,w=window,p=w.location.pathname,r=d.referrer||'',
        u=new URL(w.location.href),utm={
            s:u.searchParams.get('utm_source')||'',
            m:u.searchParams.get('utm_medium')||'',
            c:u.searchParams.get('utm_campaign')||''
        },
        fp=null;
    try{
        var iframes=d.querySelectorAll('iframe[src]');
        for(var i=0;i<iframes.length;i++){
            var src=iframes[i].src.toLowerCase();
            if(src.indexOf('bloomerang')>-1){fp='bloomerang';break;}
            if(src.indexOf('donorbox')>-1){fp='donorbox';break;}
            if(src.indexOf('stripe')>-1){fp='stripe';break;}
            if(src.indexOf('paypal')>-1){fp='paypal';break;}
        }
    }catch(e){}
    var data={
        path:p,referrer:r,
        utm_source:utm.s,utm_medium:utm.m,utm_campaign:utm.c,
        form_provider:fp
    };
    if(navigator.sendBeacon){
        navigator.sendBeacon('/api/v1/analytics/beacon',JSON.stringify(data));
    }else{
        var x=new XMLHttpRequest();
        x.open('POST','/api/v1/analytics/beacon',true);
        x.setRequestHeader('Content-Type','application/json');
        x.send(JSON.stringify(data));
    }
})();
</script>
JS;
    }

    // =========================================================================
    // Third-party analytics providers
    // =========================================================================

    /**
     * Validate a Google Analytics 4 measurement ID (G-XXXXXXXXXX).
     */
    public static function validateGA4Id(string $id): ?string {
        $id = strtoupper(trim($id));
        if ($id === '') {
            return null;
        }
        if (preg_match('/^G-[A-Z0-9]{6,12}$/', $id)) {
            return $id;
        }
        if (preg_match('/\b(G-[A-Z0-9]{6,12})\b/i', $id, $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    /**
     * Generate Google Analytics 4 script.
     */
    public static function ga4Script(array $seo): string {
        if (empty($seo['ga4_enabled'])) {
            return '';
        }
        $id = self::validateGA4Id((string)($seo['ga4_id'] ?? ''));
        if (!$id) {
            return '';
        }
        $esc = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        return '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $esc . '" data-fx-analytics="ga4"></script>' . "\n"
            . '<script data-fx-analytics="ga4">window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag(\'js\',new Date());gtag(\'config\',\'' . $esc . '\');</script>';
    }

    /**
     * Validate a Plausible domain.
     */
    public static function validatePlausibleDomain(string $domain): ?string {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            return null;
        }
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = rtrim($domain, '/');
        if (preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)+$/', $domain)) {
            return $domain;
        }
        return null;
    }

    /**
     * Validate a Plausible script URL.
     */
    public static function validatePlausibleScript(string $url): ?string {
        $url = trim($url);
        if ($url === '') {
            return 'https://plausible.io/js/script.js';
        }
        if (!preg_match('#^https://[a-z0-9\-\.]+/[a-z0-9/\-\.]+\.js$#i', $url)) {
            return null;
        }
        return $url;
    }

    /**
     * Generate Plausible Analytics script.
     */
    public static function plausibleScript(array $seo): string {
        if (empty($seo['plausible_enabled'])) {
            return '';
        }
        $domain = self::validatePlausibleDomain((string)($seo['plausible_domain'] ?? ''));
        if (!$domain) {
            return '';
        }
        $scriptUrl = self::validatePlausibleScript((string)($seo['plausible_script_url'] ?? ''));
        if (!$scriptUrl) {
            $scriptUrl = 'https://plausible.io/js/script.js';
        }
        $escDomain = htmlspecialchars($domain, ENT_QUOTES, 'UTF-8');
        $escScript = htmlspecialchars($scriptUrl, ENT_QUOTES, 'UTF-8');
        return '<script defer data-domain="' . $escDomain . '" src="' . $escScript . '" data-fx-analytics="plausible"></script>';
    }

    /**
     * Validate a Fathom site ID.
     */
    public static function validateFathomId(string $id): ?string {
        $id = strtoupper(trim($id));
        if ($id === '') {
            return null;
        }
        if (preg_match('/^[A-Z]{8}$/', $id)) {
            return $id;
        }
        return null;
    }

    /**
     * Generate Fathom Analytics script.
     */
    public static function fathomScript(array $seo): string {
        if (empty($seo['fathom_enabled'])) {
            return '';
        }
        $id = self::validateFathomId((string)($seo['fathom_id'] ?? ''));
        if (!$id) {
            return '';
        }
        $esc = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        return '<script src="https://cdn.usefathom.com/script.js" data-site="' . $esc . '" defer data-fx-analytics="fathom"></script>';
    }

    /**
     * Validate an Umami script URL.
     */
    public static function validateUmamiScript(string $url): ?string {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (!preg_match('#^https://[a-z0-9\-\.]+(/[a-z0-9/\-\.]*)?$#i', $url)) {
            return null;
        }
        return $url;
    }

    /**
     * Validate an Umami website ID (UUID format).
     */
    public static function validateUmamiWebsiteId(string $id): ?string {
        $id = strtolower(trim($id));
        if ($id === '') {
            return null;
        }
        if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $id)) {
            return $id;
        }
        return null;
    }

    /**
     * Generate Umami Analytics script.
     */
    public static function umamiScript(array $seo): string {
        if (empty($seo['umami_enabled'])) {
            return '';
        }
        $scriptUrl = self::validateUmamiScript((string)($seo['umami_script_url'] ?? ''));
        $websiteId = self::validateUmamiWebsiteId((string)($seo['umami_website_id'] ?? ''));
        if (!$scriptUrl || !$websiteId) {
            return '';
        }
        $escScript = htmlspecialchars($scriptUrl, ENT_QUOTES, 'UTF-8');
        $escId = htmlspecialchars($websiteId, ENT_QUOTES, 'UTF-8');
        return '<script defer src="' . $escScript . '" data-website-id="' . $escId . '" data-fx-analytics="umami"></script>';
    }

    /**
     * Validate a Cloudflare Web Analytics token.
     */
    public static function validateCloudflareToken(string $token): ?string {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            return $token;
        }
        if (preg_match('/\btoken=([a-f0-9]{32})\b/', $token, $m)) {
            return $m[1];
        }
        if (preg_match('/\b([a-f0-9]{32})\b/', $token, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Generate Cloudflare Web Analytics script.
     */
    public static function cloudflareScript(array $seo): string {
        if (empty($seo['cloudflare_enabled'])) {
            return '';
        }
        $token = self::validateCloudflareToken((string)($seo['cloudflare_token'] ?? ''));
        if (!$token) {
            return '';
        }
        $esc = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        return '<script defer src="https://static.cloudflareinsights.com/beacon.min.js" data-cf-beacon=\'{"token":"' . $esc . '"}\' data-fx-analytics="cloudflare"></script>';
    }

    /**
     * Get the custom analytics snippet (admin-only, raw HTML).
     * This is stored separately and only editable by admins.
     */
    public static function customSnippet(array $seo): string {
        if (empty($seo['custom_analytics_enabled'])) {
            return '';
        }
        $snippet = trim((string)($seo['custom_analytics_snippet'] ?? ''));
        if ($snippet === '') {
            return '';
        }
        return '<!-- Custom analytics -->' . "\n" . $snippet;
    }

    /**
     * Generate all enabled analytics scripts for injection.
     */
    public static function allScripts(): string {
        $seo = Database::get()->getSetting('seo');
        $scripts = [];

        $forma = self::trackingScript();
        if ($forma !== '') {
            $scripts[] = $forma;
        }

        $ga4 = self::ga4Script($seo);
        if ($ga4 !== '') {
            $scripts[] = $ga4;
        }

        $plausible = self::plausibleScript($seo);
        if ($plausible !== '') {
            $scripts[] = $plausible;
        }

        $fathom = self::fathomScript($seo);
        if ($fathom !== '') {
            $scripts[] = $fathom;
        }

        $umami = self::umamiScript($seo);
        if ($umami !== '') {
            $scripts[] = $umami;
        }

        $cloudflare = self::cloudflareScript($seo);
        if ($cloudflare !== '') {
            $scripts[] = $cloudflare;
        }

        $custom = self::customSnippet($seo);
        if ($custom !== '') {
            $scripts[] = $custom;
        }

        return implode("\n", $scripts);
    }
}
