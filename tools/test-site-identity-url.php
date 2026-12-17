<?php
/**
 * Test that SiteIdentity reads site URL from settings correctly.
 * The site setting stores the address as 'url', not 'site_url'.
 *
 *   php tools/test-site-identity-url.php
 */
$tmp = sys_get_temp_dir() . '/forma-identity-' . bin2hex(random_bytes(3));
if (!mkdir($tmp, 0777, true) && !is_dir($tmp)) {
    fwrite(STDERR, "Could not create $tmp\n");
    exit(1);
}
mkdir($tmp . '/database', 0777, true);
mkdir($tmp . '/lib', 0777, true);

define('ROOT_DIR', $tmp);
define('ADMIN_DIR', $tmp . '/admin');
define('DB_FILE', $tmp . '/database/forma.db');

$fail = 0;
function expect($ok, $msg) {
    global $fail;
    if ($ok) {
        echo "ok  $msg\n";
        return;
    }
    echo "FAIL  $msg\n";
    $fail++;
}

// Create a minimal database with the 'url' key (not 'site_url')
$pdo = new PDO('sqlite:' . DB_FILE);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE settings (section TEXT PRIMARY KEY, value TEXT)');
$pdo->exec("INSERT INTO settings (section, value) VALUES ('site', '" . json_encode(['url' => 'https://example.com', 'title' => 'Test Site']) . "')");
$pdo->exec("INSERT INTO settings (section, value) VALUES ('identity', '" . json_encode(['uuid' => 'test123', 'path' => $tmp]) . "')");

// Minimal Database mock
class Database {
    private static $instance;
    private $pdo;
    
    public static function get() {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->pdo = new PDO('sqlite:' . DB_FILE);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    
    public function getSetting(string $section): array {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE section = ?');
        $stmt->execute([$section]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? json_decode($row['value'], true) : [];
    }
    
    public function saveSetting(string $section, array $data): void {
        $stmt = $this->pdo->prepare('INSERT OR REPLACE INTO settings (section, value) VALUES (?, ?)');
        $stmt->execute([$section, json_encode($data)]);
    }
}

require dirname(__DIR__) . '/lib/SiteIdentity.php';

// Test that check() reads the site URL correctly
$check = SiteIdentity::check(true);
expect(isset($check['site_url']), 'check() returns site_url key');
expect($check['site_url'] === 'https://example.com', "site_url is 'https://example.com' (got: " . ($check['site_url'] ?? 'null') . ")");

// Test siteHost() via reflection
$class = new ReflectionClass('SiteIdentity');
$method = $class->getMethod('siteHost');
$method->setAccessible(true);
$host = $method->invoke(null);
expect($host === 'example.com', "siteHost() returns 'example.com' (got: " . $host . ")");

// Test with legacy 'site_url' key (should also work for backwards compatibility)
$pdo->exec("UPDATE settings SET value = '" . json_encode(['site_url' => 'https://legacy.example.com', 'title' => 'Legacy Site']) . "' WHERE section = 'site'");
SiteIdentity::check(true); // force fresh
$method2 = $class->getMethod('siteHost');
$method2->setAccessible(true);
$host2 = $method2->invoke(null);
expect($host2 === 'legacy.example.com', "siteHost() works with legacy 'site_url' key (got: " . $host2 . ")");

// Cleanup
@unlink(DB_FILE);
@rmdir($tmp . '/database');
@rmdir($tmp . '/lib');
@rmdir($tmp);

echo "\n";
if ($fail === 0) {
    echo "All tests passed.\n";
    exit(0);
} else {
    echo "$fail test(s) failed.\n";
    exit(1);
}
