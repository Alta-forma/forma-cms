<?php
define('ROOT_DIR', dirname(__DIR__));
require_once ROOT_DIR . '/lib/bootstrap.php';
Auth::startSession();

if (Auth::user()) {
    $destination = !empty($_SESSION['forma_oauth_pending'])
        ? forma_site_base_path() . '/oauth/authorize?resume=1'
        : rtrim(forma_admin_base_href(), '/') . '/index.php';
    header('Location: ' . $destination);
    exit;
}

$maxAttempts = 5;
$lockoutWindow = 900;
$error = null;
$db = Database::get();

$fxIdentity = SiteIdentity::check();
$fxMismatch = $fxIdentity['status'] === 'mismatch';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if ($fxMismatch) {
        http_response_code(503);
        $error = 'Sign-in is blocked: this address is serving a different Forma site.';
    } elseif (!Auth::verifyCsrf((string)($_POST['csrf_token'] ?? ''))) {
        $error = 'This sign-in form expired. Please try again.';
    } else {
        $db->execute('DELETE FROM login_attempts WHERE attempted_at < ?', [time() - $lockoutWindow]);
        $attempts = $db->queryOne('SELECT COUNT(*) as c FROM login_attempts WHERE ip = ?', [$ip]);

        if (($attempts['c'] ?? 0) >= $maxAttempts) {
            $error = 'Too many failed attempts. Please wait 15 minutes.';
        } else {
            $row = $db->queryOne('SELECT password_hash FROM users WHERE username = ?', [$username]);
            if ($row && password_verify($password, $row['password_hash'])) {
                $db->execute('DELETE FROM login_attempts WHERE ip = ?', [$ip]);
                Auth::login($username);
                $destination = !empty($_SESSION['forma_oauth_pending'])
                    ? forma_site_base_path() . '/oauth/authorize?resume=1'
                    : rtrim(forma_admin_base_href(), '/') . '/index.php';
                header('Location: ' . $destination);
                exit;
            }
            $db->execute('INSERT INTO login_attempts (ip, attempted_at) VALUES (?, ?)', [$ip, time()]);
            $error = 'Invalid username or password';
        }
    }
}

// Same rule as the in-admin nag bar: any user still on the seeded password counts.
$isDefaultPassword = Auth::usesDefaultPassword();
$siteTitle = forma_site_title();
$showProductSub = $siteTitle !== FORMA_PRODUCT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <base href="<?php echo htmlspecialchars(forma_admin_base_href(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Login — <?php echo htmlspecialchars($siteTitle); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="css/core.css">
</head>
<body>
<div class="login-container">
    <h1><?php echo htmlspecialchars($siteTitle); ?></h1>
    <?php if ($fxMismatch): ?>
        <div class="login-identity-warn" role="alert" style="background:#7f1d1d;color:#fff;border:2px solid #ef4444;border-radius:8px;padding:12px 14px;margin:0 0 1rem;text-align:left">
            <strong>Wrong site: this admin belongs to <?php echo htmlspecialchars(forma_site_title()); ?>.</strong><br>
            <?php echo htmlspecialchars(SiteIdentity::message()); ?>
        </div>
    <?php elseif ($fxIdentity['status'] === 'warn' && in_array('host_mismatch', array_column($fxIdentity['warnings'], 'code'), true)): ?>
        <p class="login-default-warn">You opened this admin at <?php echo htmlspecialchars($fxIdentity['request_host']); ?>, but this site's URL is <?php echo htmlspecialchars($fxIdentity['site_url']); ?>. If that address isn't an alias of this site, stop and check.</p>
    <?php endif; ?>
    <?php if ($showProductSub): ?>
        <p class="login-sub"><?php echo htmlspecialchars(FORMA_PRODUCT); ?></p>
    <?php endif; ?>
    <?php if ($isDefaultPassword): ?>
        <p class="login-default-warn">Default login is still <code>admin</code> / <code>admin</code>. Change it the second you get in — this site is wide open until you do.</p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color:var(--error);text-align:center"><?php echo htmlspecialchars($error); ?></p>
    <?php endif; ?>
    <form method="post" action="login.php">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrf(), ENT_QUOTES, 'UTF-8'); ?>">
        <div class="form-group">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" required autofocus>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
        </div>
        <button type="submit" class="login-btn"><i class="fas fa-right-to-bracket"></i> Sign in</button>
    </form>
</div>
</body>
</html>
