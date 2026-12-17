<?php
define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/lib/bootstrap.php';
Auth::requireAdmin(false);
require_once ADMIN_DIR . '/partials/_helpers.php';

if (SiteIdentity::isMismatch()) {
    echo fx_toast_oob('Blocked: this address is serving a different Forma site');
    exit;
}
$id = SiteIdentity::stored(true);
$aliases = preg_split('/[\s,]+/', (string)($_POST['aliases'] ?? '')) ?: [];
$aliases = array_values(array_unique(array_filter(array_map(static function ($a) {
    $a = trim((string)$a);
    if ($a === '') {
        return '';
    }
    $h = parse_url(str_contains($a, '://') ? $a : 'http://' . $a, PHP_URL_HOST);
    return is_string($h) ? strtolower($h) : '';
}, $aliases))));
$id['aliases'] = $aliases;
if (!empty($_POST['ack_php'])) {
    $id['last_php'] = PHP_VERSION;
}
if (!empty($_POST['repin'])) {
    $id['path'] = SiteIdentity::installPath();
    $id['pinned_at'] = time();
}
Database::get()->saveSetting('identity', $id);
echo fx_toast_oob('Site identity saved');
