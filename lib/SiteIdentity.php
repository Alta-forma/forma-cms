<?php
/**
 * Site identity fingerprint to prevent updating the wrong Forma install.
 *
 * DreamHost vhosts (and similar shared hosting) run as the same Unix user,
 * so an errant SSH command or FTP drag could point a script at the wrong
 * site directory. This class generates a stable per-install fingerprint
 * stored in the SQLite database and verifies the running environment matches
 * before allowing a CMS update.
 */
class SiteIdentity {

    private const SETTING_KEY = 'identity';

    /**
     * Returns the stored identity, creating one if it doesn't exist.
     * @return array{fingerprint:string,created_at:int,domain:string,root:string}
     */
    public static function get(): array {
        $db = Database::get();
        $stored = $db->getSetting(self::SETTING_KEY);
        if (!empty($stored['fingerprint'])) {
            return $stored;
        }
        $identity = self::generate();
        $db->saveSetting(self::SETTING_KEY, $identity);
        return $identity;
    }

    /**
     * Verify that the current environment matches the stored identity.
     * @return array{ok:bool,stored:array,current:array,mismatches:list<string>}
     */
    public static function verify(): array {
        $stored = self::get();
        $current = self::currentEnvironment();
        $mismatches = [];

        if ($stored['root'] !== $current['root']) {
            $mismatches[] = 'ROOT_DIR changed: stored ' . $stored['root'] . ', now ' . $current['root'];
        }

        if ($stored['db_path'] !== $current['db_path']) {
            $mismatches[] = 'Database path changed: stored ' . $stored['db_path'] . ', now ' . $current['db_path'];
        }

        if (!empty($stored['domain']) && !empty($current['domain']) && $stored['domain'] !== $current['domain']) {
            $mismatches[] = 'Domain changed: stored ' . $stored['domain'] . ', now ' . $current['domain'];
        }

        return [
            'ok' => empty($mismatches),
            'stored' => $stored,
            'current' => $current,
            'mismatches' => $mismatches,
        ];
    }

    /**
     * Check if identity verification passes. Used as a gate before updates.
     */
    public static function isValid(): bool {
        return self::verify()['ok'];
    }

    /**
     * Reset identity to match current environment. Admin-only after conscious decision.
     */
    public static function reset(): array {
        $identity = self::generate();
        Database::get()->saveSetting(self::SETTING_KEY, $identity);
        return $identity;
    }

    /**
     * Generate a new identity from the current environment.
     */
    private static function generate(): array {
        $env = self::currentEnvironment();
        $raw = $env['root'] . '|' . $env['db_path'] . '|' . ($env['domain'] ?: 'localhost') . '|' . time();
        return [
            'fingerprint' => hash('sha256', $raw),
            'created_at' => time(),
            'domain' => $env['domain'],
            'root' => $env['root'],
            'db_path' => $env['db_path'],
        ];
    }

    /**
     * Collect current environment details for comparison.
     */
    private static function currentEnvironment(): array {
        $domain = '';
        if (!empty($_SERVER['HTTP_HOST'])) {
            $domain = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']));
        } elseif (!empty($_SERVER['SERVER_NAME'])) {
            $domain = strtolower($_SERVER['SERVER_NAME']);
        }
        $cfg = Database::get()->getSetting('site');
        if (empty($domain) && !empty($cfg['url'])) {
            $parsed = parse_url($cfg['url']);
            $domain = strtolower($parsed['host'] ?? '');
        }

        return [
            'root' => defined('ROOT_DIR') ? realpath(ROOT_DIR) ?: ROOT_DIR : getcwd(),
            'db_path' => defined('DB_FILE') ? realpath(DB_FILE) ?: DB_FILE : '',
            'domain' => $domain,
        ];
    }

    /**
     * Admin alert if identity verification fails.
     * @return list<array{id:string,level:string,title:string,detail:string,href:string,cta:string}>
     */
    public static function adminAlerts(): array {
        $verification = self::verify();
        if ($verification['ok']) {
            return [];
        }
        return [[
            'id' => 'site_identity_mismatch',
            'level' => 'fail',
            'title' => 'Site identity mismatch',
            'detail' => 'This install may have been moved or duplicated. Updates are blocked until verified. ' .
                        implode(' ', $verification['mismatches']),
            'href' => 'index.php?section=settings&sub=server',
            'cta' => 'Review',
        ]];
    }

    /**
     * Status for the update UI.
     */
    public static function status(): array {
        $verification = self::verify();
        return [
            'ok' => $verification['ok'],
            'fingerprint' => $verification['stored']['fingerprint'] ?? '',
            'domain' => $verification['stored']['domain'] ?? '',
            'created_at' => $verification['stored']['created_at'] ?? 0,
            'mismatches' => $verification['mismatches'],
        ];
    }
}
