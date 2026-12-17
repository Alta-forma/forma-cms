<?php
/**
 * Forma – Site identity guard.
 *
 * Detects "this request is executing a different Forma install than the one
 * the web server's document root belongs to" — e.g. a per-PHP-version
 * php.ini doc_root (DreamHost ~/.php/<ver>/phprc) or a symlinked index.php /
 * admin/ pointing at another site. On Dec 16, 2026 alta-forma.com served
 * tribemarketing.shop's Forma for every PHP request while Apache kept
 * serving alta-forma.com's static HTML cache, so nobody noticed for weeks.
 *
 * Signals (all cheap, no DB needed for the critical ones):
 *  - script_outside_docroot: the install root that holds the script the web
 *    server asked for (walk up from SCRIPT_FILENAME *without* resolving
 *    symlinks) differs from realpath(ROOT_DIR), the install actually running.
 *  - docroot_mismatch: realpath(DOCUMENT_ROOT) is set and the running install
 *    is neither it nor inside it (subdirectory installs are inside it).
 *  - ini_doc_root: ini_get('doc_root') — reported as the likely cause.
 *  - host_mismatch: HTTP_HOST is not the configured site URL host, its www
 *    twin, or a listed alias. Warning only (aliases, staging, IP access).
 *  - cache_mismatch: the static HTML cache under DOCUMENT_ROOT carries a
 *    different site's identity marker than this install.
 *  - moved: pinned install path differs from the running path (moved/copied).
 *
 * Storage: settings section "identity" (uuid, path, aliases, last_php, …) plus
 * database/site-identity.json holding the same uuid (detects a swapped DB).
 */
class SiteIdentity {
    private static ?array $result = null;

    public static function installPath(): string {
        $r = realpath(ROOT_DIR);
        return $r !== false ? $r : ROOT_DIR;
    }

    private static function norm(string $p): string {
        return rtrim(str_replace('\\', '/', $p), '/');
    }

    private static function inside(string $child, string $parent): bool {
        $child = self::norm($child);
        $parent = self::norm($parent);
        return $parent !== '' && ($child === $parent || str_starts_with($child, $parent . '/'));
    }

    /** Walk up from a script path to the folder holding lib/bootstrap.php + version.php, without resolving symlinks. */
    private static function rootFromScript(string $script): ?string {
        if ($script === '') {
            return null;
        }
        $dir = dirname($script);
        for ($i = 0; $i < 4; $i++) {
            if (is_file($dir . '/lib/bootstrap.php') && is_file($dir . '/version.php')) {
                $r = realpath($dir);
                return $r !== false ? $r : $dir;
            }
            $up = dirname($dir);
            if ($up === $dir) {
                break;
            }
            $dir = $up;
        }
        return null;
    }

    public static function normalizeHost(string $host): string {
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $host = rtrim($host, '.');
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function isIpOrLocal(string $host): bool {
        $h = preg_replace('/:\d+$/', '', strtolower($host)) ?? $host;
        return $h === 'localhost' || str_ends_with($h, '.localhost') || str_ends_with($h, '.local')
            || str_ends_with($h, '.test') || filter_var(trim($h, '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /** Stored identity. Created lazily the first time the site is healthy. */
    public static function stored(bool $createIfHealthy = false): array {
        $db = Database::get();
        $id = $db->getSetting('identity');
        if (empty($id['uuid']) && $createIfHealthy) {
            $id = self::pin($id);
        }
        return $id;
    }

    /** Pin current path + generate uuid. Only call when no critical mismatch is present. */
    public static function pin(array $id = []): array {
        $db = Database::get();
        $id['uuid'] = !empty($id['uuid']) ? (string)$id['uuid'] : bin2hex(random_bytes(16));
        $id['path'] = self::installPath();
        $id['pinned_at'] = time();
        $id['aliases'] = array_values(array_unique(array_map('strval', (array)($id['aliases'] ?? []))));
        $id['last_php'] = PHP_VERSION;
        $id['last_doc_root_ini'] = (string)ini_get('doc_root');
        $db->saveSetting('identity', $id);
        @file_put_contents(dirname(DB_FILE) . '/site-identity.json', json_encode(['uuid' => $id['uuid']], JSON_UNESCAPED_SLASHES));
        return $id;
    }

    /** Re-pin identity to current path. Use when the site was intentionally moved. */
    public static function reset(): array {
        self::$result = null;
        $existing = self::stored();
        return self::pin($existing);
    }

    public static function check(bool $fresh = false): array {
        if (self::$result !== null && !$fresh) {
            return self::$result;
        }
        $cli = PHP_SAPI === 'cli';
        $running = self::installPath();
        $problems = [];
        $warnings = [];

        $docRaw = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $doc = $docRaw !== '' ? realpath($docRaw) : false;
        $doc = $doc !== false ? $doc : null;
        $script = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
        $asked = $cli ? null : self::rootFromScript($script);
        $iniDoc = trim((string)ini_get('doc_root'));
        $iniDocReal = $iniDoc !== '' ? (realpath($iniDoc) ?: $iniDoc) : '';

        if (!$cli && $asked !== null && $asked !== $running) {
            $problems[] = [
                'code'   => 'script_outside_docroot',
                'detail' => 'The web server asked for a script in ' . $asked . ' but PHP executed ' . $running . '.',
            ];
        }
        if (!$cli && $doc !== null && !self::inside($running, $doc)) {
            $problems[] = [
                'code'   => 'docroot_mismatch',
                'detail' => 'DOCUMENT_ROOT is ' . $doc . ' but PHP is running the Forma install at ' . $running . '.',
            ];
        }

        $cache = null;
        if (!$cli && $doc !== null) {
            $cache = self::cacheIdentity($doc . '/fallback');
            if ($cache !== null) {
                $mine = self::marker();
                $minePrefix = substr((string)($mine['uuid'] ?? ''), 0, 12);
                if (($cache['uuid'] ?? '') !== '' && $minePrefix !== '' && $cache['uuid'] !== $minePrefix) {
                    $problems[] = [
                        'code'   => 'cache_mismatch',
                        'detail' => 'The static HTML cache in ' . $doc . '/fallback belongs to ' . ($cache['host'] ?: 'another site')
                            . ' but PHP is running ' . ($mine['host'] ?: $running) . '.',
                    ];
                } elseif (($cache['uuid'] ?? '') === '' && ($cache['host'] ?? '') !== '') {
                    $mineHost = self::siteHost();
                    if ($mineHost !== '' && self::normalizeHost($cache['host']) !== $mineHost
                        && !in_array(self::normalizeHost($cache['host']), self::aliasHosts(), true)) {
                        $warnings[] = [
                            'code'   => 'cache_host_differs',
                            'detail' => 'Cached pages in ' . $doc . '/fallback have canonical host ' . $cache['host']
                                . ' but this install\'s Site URL host is ' . $mineHost . '.',
                        ];
                    }
                }
            }
        }

        $stored = [];
        $siteUrl = '';
        try {
            $stored = Database::get()->getSetting('identity');
            $s = Database::get()->getSetting('site');
            $siteUrl = trim((string)($s['url'] ?? $s['site_url'] ?? ''));
        } catch (Throwable $e) {
        }

        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $siteHost = self::siteHost();
        if (!$cli && $host !== '' && $siteHost !== '' && !self::isIpOrLocal($host)) {
            $h = self::normalizeHost($host);
            if ($h !== $siteHost && !in_array($h, self::aliasHosts(), true)) {
                $warnings[] = [
                    'code'   => 'host_mismatch',
                    'detail' => 'Requested host ' . $host . ' is not this install\'s Site URL host (' . $siteHost . ').',
                ];
            }
        }

        if (!empty($stored['path']) && $stored['path'] !== $running && !$problems) {
            $warnings[] = [
                'code'   => 'moved',
                'detail' => 'This install was pinned at ' . $stored['path'] . ' but is running from ' . $running . '.',
            ];
        }
        if (!empty($stored['uuid'])) {
            $f = dirname(DB_FILE) . '/site-identity.json';
            $side = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
            if (is_array($side) && !empty($side['uuid']) && $side['uuid'] !== $stored['uuid']) {
                $warnings[] = [
                    'code'   => 'uuid_mismatch',
                    'detail' => 'database/site-identity.json does not match the database identity (database restored from another site?).',
                ];
            }
        }
        if (!empty($stored['last_php']) && $stored['last_php'] !== PHP_VERSION) {
            $warnings[] = [
                'code'   => 'php_changed',
                'detail' => 'PHP version changed from ' . $stored['last_php'] . ' to ' . PHP_VERSION . ' since the last healthy check.',
            ];
        }
        if ($iniDoc !== '' && !$problems) {
            $warnings[] = [
                'code'   => 'ini_doc_root_set',
                'detail' => 'PHP doc_root is set to ' . $iniDoc . '. It currently resolves to this install, but on shared hosting it applies to every site using this PHP version.',
            ];
        }

        $status = $problems ? 'mismatch' : ($warnings ? 'warn' : 'ok');
        self::$result = [
            'status'        => $status,
            'problems'      => $problems,
            'warnings'      => $warnings,
            'uuid'          => (string)($stored['uuid'] ?? ''),
            'site_url'      => $siteUrl,
            'request_host'  => $host,
            'running_path'  => $running,
            'asked_path'    => $asked,
            'document_root' => $doc ?? $docRaw,
            'script'        => $script,
            'ini_doc_root'  => $iniDoc,
            'open_basedir'  => (string)ini_get('open_basedir'),
            'php'           => PHP_VERSION,
            'sapi'          => PHP_SAPI,
            'pinned_path'   => (string)($stored['path'] ?? ''),
            'last_php'      => (string)($stored['last_php'] ?? ''),
            'cache'         => $cache,
        ];
        return self::$result;
    }

    public static function isMismatch(): bool {
        return self::check()['status'] === 'mismatch';
    }

    private static function siteHost(): string {
        try {
            $s = Database::get()->getSetting('site');
            $u = trim((string)($s['url'] ?? $s['site_url'] ?? ''));
        } catch (Throwable $e) {
            return '';
        }
        $h = $u !== '' ? (string)(parse_url($u, PHP_URL_HOST) ?? '') : '';
        return $h !== '' ? self::normalizeHost($h) : '';
    }

    private static function aliasHosts(): array {
        try {
            $a = (array)(Database::get()->getSetting('identity')['aliases'] ?? []);
        } catch (Throwable $e) {
            return [];
        }
        return array_values(array_filter(array_map(static fn($x) => self::normalizeHost((string)$x), $a)));
    }

    /** Short identity marker for this install: uuid (if pinned) + site host. */
    public static function marker(): array {
        $uuid = '';
        try {
            $uuid = (string)(Database::get()->getSetting('identity')['uuid'] ?? '');
        } catch (Throwable $e) {
        }
        return ['uuid' => $uuid, 'host' => self::siteHost()];
    }

    public static function markerComment(): string {
        $m = self::marker();
        if ($m['uuid'] === '' && $m['host'] === '') {
            return '';
        }
        return '<!-- forma-site ' . substr($m['uuid'], 0, 12) . ' ' . $m['host'] . ' -->';
    }

    /** Read the identity of a static cache dir: marker comment first, then canonical host. */
    public static function cacheIdentity(string $fallbackDir): ?array {
        $f = $fallbackDir . '/index.html';
        if (!is_file($f) || !is_readable($f)) {
            return null;
        }
        $html = (string)@file_get_contents($f, false, null, 0, 65536);
        if (preg_match('/<!-- forma-site ([0-9a-f]{0,12}) ([^\s>]*) -->/', $html, $m)) {
            return ['uuid' => $m[1], 'host' => $m[2], 'source' => 'marker'];
        }
        if (preg_match('/<link[^>]+rel=["\']canonical["\'][^>]*href=["\']([^"\']+)["\']/i', $html, $m)
            || preg_match('/<link[^>]+href=["\']([^"\']+)["\'][^>]*rel=["\']canonical["\']/i', $html, $m)) {
            $h = (string)(parse_url($m[1], PHP_URL_HOST) ?? '');
            return ['uuid' => '', 'host' => strtolower($h), 'source' => 'canonical'];
        }
        return ['uuid' => '', 'host' => '', 'source' => 'none'];
    }

    /** Send X-Forma-Site on every PHP response. Never includes filesystem paths. */
    public static function sendHeaders(): void {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        $r = self::check();
        $m = self::marker();
        $host = $m['host'] !== '' ? $m['host'] : '-';
        header('X-Forma-Site: ' . $host . '; id=' . ($m['uuid'] !== '' ? substr($m['uuid'], 0, 12) : '-') . '; status=' . $r['status']);
    }

    /** Record last-seen PHP/path once a day, only while healthy. */
    public static function rememberHealthy(): void {
        $r = self::check();
        if ($r['status'] === 'mismatch' || PHP_SAPI === 'cli') {
            return;
        }
        try {
            $id = self::stored(true);
            $phpChanged = !empty($id['last_php']) && $id['last_php'] !== PHP_VERSION;
            if (empty($id['last_php'])
                || (!$phpChanged && (($id['seen_path'] ?? '') !== self::installPath()
                || (time() - (int)($id['seen_at'] ?? 0)) > 86400))) {
                if (!$phpChanged) {
                    $id['last_php'] = PHP_VERSION;
                }
                $id['seen_path'] = self::installPath();
                $id['seen_at'] = time();
                Database::get()->saveSetting('identity', $id);
                self::$result = null;
            }
        } catch (Throwable $e) {
        }
    }

    public static function logOnce(): void {
        $r = self::check();
        if ($r['status'] !== 'mismatch') {
            return;
        }
        $codes = implode(',', array_column($r['problems'], 'code'));
        error_log('Forma site identity MISMATCH [' . $codes . '] host=' . $r['request_host']
            . ' running=' . $r['running_path'] . ' asked=' . (string)$r['asked_path']
            . ' document_root=' . $r['document_root'] . ' doc_root_ini=' . $r['ini_doc_root']);
    }

    /** Public JSON-safe summary (no absolute paths) for /up and unauthenticated callers. */
    public static function publicSummary(): array {
        $r = self::check();
        $m = self::marker();
        return [
            'status'   => $r['status'],
            'id'       => $m['uuid'] !== '' ? substr($m['uuid'], 0, 12) : null,
            'site'     => $m['host'] !== '' ? $m['host'] : null,
            'problems' => array_column($r['problems'], 'code'),
            'warnings' => array_column($r['warnings'], 'code'),
        ];
    }

    /** Full report for admin + authenticated agents. */
    public static function report(): array {
        $r = self::check();
        $r['message'] = self::message();
        return $r;
    }

    public static function message(): string {
        $r = self::check();
        if ($r['status'] !== 'mismatch') {
            return '';
        }
        $asked = $r['asked_path'] ?: $r['document_root'];
        $cause = $r['ini_doc_root'] !== ''
            ? ' PHP\'s doc_root setting is "' . $r['ini_doc_root'] . '" (on DreamHost: ~/.php/<version>/phprc, which applies to every site using that PHP version).'
            : ' Check for symlinked index.php, admin/ or api/ folders.';
        return 'This address is serving a different Forma site. Requests for ' . $asked
            . ' are being executed by the Forma install at ' . $r['running_path']
            . ' (Site URL ' . ($r['site_url'] ?: 'unset') . ').' . $cause
            . ' Editing here would change that other site. Public pages from the HTML cache may still show the original site.';
    }

    /** Payload fragment for API/MCP responses. */
    public static function agentWarning(): ?array {
        $r = self::check();
        if ($r['status'] === 'ok') {
            return null;
        }
        return [
            'status'  => $r['status'],
            'message' => $r['status'] === 'mismatch'
                ? 'SITE IDENTITY MISMATCH: you are connected to the Forma install at ' . $r['running_path']
                    . ' (' . ($r['site_url'] ?: 'site URL unset') . '), but the request arrived for '
                    . ($r['asked_path'] ?: $r['document_root']) . ' / host ' . $r['request_host']
                    . '. Do not write. Tell the human before doing anything else.'
                : implode(' ', array_column($r['warnings'], 'detail')),
            'codes'   => array_column(array_merge($r['problems'], $r['warnings']), 'code'),
        ];
    }
}
