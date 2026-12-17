<?php
/**
 * Forma – Session auth + CSRF for the browser admin.
 */
class Auth {
    public static function startSession(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        ini_set('session.cookie_httponly', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.cookie_path', '/');
        // Keep PHP's GC window in step with the configurable idle timeout, otherwise
        // a longer security.session_lifetime is silently cut back to an hour.
        $gc = 3600;
        try {
            $gc = max(3600, (int)(Database::get()->getSetting('security')['session_lifetime'] ?? 3600));
        } catch (Throwable $e) {
            // DB may not be ready during bootstrap edge cases
        }
        ini_set('session.gc_maxlifetime', (string)$gc);
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            ini_set('session.cookie_secure', '1');
        }
        session_start();
    }

    public static function requireAdmin(bool $isApi = false): void {
        self::startSession();

        $timeout = 3600;
        try {
            $cfg = Database::get()->getSetting('security');
            $timeout = (int)($cfg['session_lifetime'] ?? 3600);
        } catch (Throwable $e) {
            // DB may not be ready during bootstrap edge cases
        }

        if (isset($_SESSION['forma_last_activity']) && (time() - $_SESSION['forma_last_activity'] > $timeout)) {
            session_unset();
            session_destroy();
            self::deny($isApi, 'Session expired', 401);
        }

        if (empty($_SESSION['forma_user'])) {
            self::deny($isApi, 'Unauthorized', 401);
        }

        $_SESSION['forma_last_activity'] = time();

        if (class_exists('SiteIdentity') && SiteIdentity::isMismatch()) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Blocked. ' . SiteIdentity::message();
            exit;
        }

        if (empty($_SESSION['forma_csrf'])) {
            $_SESSION['forma_csrf'] = bin2hex(random_bytes(32));
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN']
                  ?? $_POST['csrf_token']
                  ?? '';
            if (!hash_equals($_SESSION['forma_csrf'], (string)$token)) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode(['error' => 'Invalid CSRF token']);
                exit;
            }
        }
    }

    public static function csrf(): string {
        self::startSession();
        if (empty($_SESSION['forma_csrf'])) {
            $_SESSION['forma_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['forma_csrf'];
    }

    public static function verifyCsrf(string $token): bool {
        self::startSession();
        return !empty($_SESSION['forma_csrf'])
            && $token !== ''
            && hash_equals((string)$_SESSION['forma_csrf'], $token);
    }

    public static function user(): ?string {
        self::startSession();
        return $_SESSION['forma_user'] ?? null;
    }

    public static function login(string $username): void {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['forma_user'] = $username;
        $_SESSION['forma_last_activity'] = time();
        $_SESSION['forma_csrf'] = bin2hex(random_bytes(32));
    }

    /** True if any user still has the seeded password "admin". */
    public static function usesDefaultPassword(): bool {
        try {
            $rows = Database::get()->query('SELECT password_hash FROM users');
        } catch (Throwable $e) {
            return false;
        }
        foreach ($rows as $row) {
            if (!empty($row['password_hash']) && password_verify('admin', (string)$row['password_hash'])) {
                return true;
            }
        }
        return false;
    }

    public static function logout(): void {
        self::startSession();
        session_unset();
        session_destroy();
    }

    private static function deny(bool $isApi, string $message, int $code): void {
        if ($isApi || str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
            header('Content-Type: application/json');
            http_response_code($code);
            echo json_encode(['error' => $message]);
        } else {
            // Absolute admin login path — relative "login.php" breaks on /admin (no trailing slash)
            $login = rtrim(forma_admin_base_href(), '/') . '/login.php';
            header('Location: ' . $login);
        }
        exit;
    }
}
