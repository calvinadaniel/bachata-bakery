<?php
/**
 * admin/login.php
 *
 * Named admin login. Accounts live in users.php as bcrypt hashes.
 * ADMIN_USER + ADMIN_PASS in .env still signs in, when both are set.
 * After five failed attempts, the form locks for 15 minutes.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

// Already authenticated — go straight to dashboard
if (!empty($_SESSION['bb_admin_authed'])) {
    header('Location: dashboard.php');
    exit;
}

require_once dirname(__DIR__) . '/api/helpers/db.php';
require_once dirname(__DIR__) . '/api/helpers/store.php';
load_env();

// Lockout is per IP and stored in the DB, so clearing cookies doesn't reset it.
const LOGIN_MAX_FAILS     = 5;
const LOGIN_LOCK_MINUTES  = 15;
const ADMIN_PASS_MIN_PROD = 16;

$error  = '';
$pdo    = db();
$ipHash = clientIpHash();

$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM checkout_attempts
      WHERE ip_hash = ? AND outcome = 'admin_fail' AND created_at >= NOW() - INTERVAL " . LOGIN_LOCK_MINUTES . ' MINUTE'
);
$stmt->execute([$ipHash]);
$fails     = (int) $stmt->fetchColumn();
$lockedOut = $fails >= LOGIN_MAX_FAILS;

$adminPass  = $_ENV['ADMIN_PASS'] ?? '';
$adminUser  = strtolower(trim((string) ($_ENV['ADMIN_USER'] ?? '')));
$accounts   = adminAccounts();
$weakPass   = $accounts === []
          && $adminUser === ''
          && ($_ENV['APP_ENV'] ?? 'sandbox') === 'production'
          && (strlen($adminPass) < ADMIN_PASS_MIN_PROD || $adminPass === 'changeme');

if ($weakPass) {
    $error = 'Admin login is disabled: set a strong ADMIN_PASS (16+ characters) in .env.';
} elseif ($lockedOut) {
    $error = 'Too many failed attempts. Try again in ' . LOGIN_LOCK_MINUTES . ' minutes.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$lockedOut && !$weakPass) {
    $username  = strtolower(trim((string) ($_POST['username'] ?? '')));
    $submitted = (string) ($_POST['password'] ?? '');
    $valid     = adminCredentialsOk($username, $submitted, $accounts, $adminUser, $adminPass);

    if ($valid) {
        session_regenerate_id(true);
        $_SESSION['bb_admin_authed'] = true;
        $_SESSION['bb_admin_user']   = $username;
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
        header('Location: dashboard.php');
        exit;
    }

    recordAttempt($pdo, $ipHash, 'admin_fail');
    $remaining = LOGIN_MAX_FAILS - $fails - 1;

    $error = $remaining > 0
        ? "Incorrect username or password. {$remaining} attempt(s) remaining."
        : 'Too many failed attempts. Try again in ' . LOGIN_LOCK_MINUTES . ' minutes.';
}

/** @return array<string, string> lowercase username => bcrypt hash */
function adminAccounts(): array
{
    $path = __DIR__ . '/users.php';
    if (!is_file($path)) {
        return [];
    }
    $loaded = require $path;
    if (!is_array($loaded)) {
        return [];
    }
    $accounts = [];
    foreach ($loaded as $name => $hash) {
        if (!is_string($name) || !is_string($hash) || $name === '' || $hash === '') {
            continue;
        }
        $accounts[strtolower($name)] = $hash;
    }
    return $accounts;
}

/**
 * Check a named account, or ADMIN_USER + ADMIN_PASS when that username is submitted.
 * A missing username still runs password_verify so the response time stays even.
 */
function adminCredentialsOk(string $username, string $password, array $accounts, string $legacyUser, string $legacyPass): bool
{
    $dummy = '$2y$10$CtqUa4QCiWsmVPPPR36XAeFyBwvrpkntugfB/zcQQ6XxCq0p64aT2';
    $known = $username !== '' && isset($accounts[$username]);
    $namedOk = $known && password_verify($password, $accounts[$username]);
    if (!$known) {
        password_verify($password, $dummy);
    }
    $legacyOk = $legacyUser !== ''
        && $username === $legacyUser
        && $legacyPass !== ''
        && hash_equals($legacyPass, $password);
    return $namedOk || $legacyOk;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Admin login — Bachata Bakery</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;1,500&family=EB+Garamond:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="admin.css">
</head>
<body class="login-body">
  <div class="login-card">
    <div class="login-header">
      <img class="login-logo" src="bachata-bakery-red-logo-landscape.jpeg?v=1" alt="Bachata Bakery" width="320" height="140">
      <p>Owner desk</p>
    </div>
    <div class="login-body-inner">
      <?php if ($error !== ''): ?>
        <p class="login-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
      <?php endif; ?>
      <form method="POST" autocomplete="on">
        <div class="field-group">
          <label class="login-label" for="username">Username</label>
          <input class="input" type="text" id="username" name="username"
                 autofocus autocomplete="username" required maxlength="64" spellcheck="false">
        </div>
        <div class="field-group">
          <label class="login-label" for="password">Password</label>
          <input class="input" type="password" id="password" name="password"
                 autocomplete="current-password" required>
        </div>
        <button class="btn btn-primary" type="submit">Sign in</button>
      </form>
    </div>
  </div>
</body>
</html>
