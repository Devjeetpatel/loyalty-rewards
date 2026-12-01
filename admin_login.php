<?php
declare(strict_types=1);

/**
 * admin_login.php — login for the factory owner dashboard.
 *
 * Credentials come from .env:
 *   ADMIN_USER       the username
 *   ADMIN_PASS_HASH  a password_hash() value (never the plain password)
 */

require __DIR__ . '/db.php';

const ADMIN_LOGIN_MARKER     = 'ADMIN_LOGIN'; // stored in failed_attempts.code_tried (never the username/password tried)
const ADMIN_LOGIN_MAX_FAILS  = 5;
const ADMIN_LOGIN_WINDOW_MIN = 15;
const IDLE_SECONDS           = 1800;

ini_set('session.use_strict_mode', '1');
session_name('ADMINSESS');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$nonce = base64_encode(random_bytes(16));
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post_str(string $key, int $max = 256): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? substr($value, 0, $max) : '';
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
}

function login_throttled(PDO $pdo, string $ip): bool
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM failed_attempts
          WHERE ip = ? AND code_tried = ? AND created_at > (NOW() - INTERVAL ? MINUTE)'
    );
    $st->bindValue(1, $ip);
    $st->bindValue(2, ADMIN_LOGIN_MARKER);
    $st->bindValue(3, ADMIN_LOGIN_WINDOW_MIN, PDO::PARAM_INT);
    $st->execute();
    return (int) $st->fetchColumn() >= ADMIN_LOGIN_MAX_FAILS;
}

// Already signed in? Go straight to the dashboard.
if (!empty($_SESSION['admin']) && (time() - (int) ($_SESSION['admin_last'] ?? 0)) <= IDLE_SECONDS) {
    header('Location: admin.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$adminUser  = (string) env('ADMIN_USER', '');
$adminHash  = (string) env('ADMIN_PASS_HASH', '');
$configured = $adminUser !== '' && $adminHash !== '';
$error      = $configured ? null : 'Admin login is not set up yet. Add ADMIN_USER and ADMIN_PASS_HASH to your .env file.';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $configured) {
    if (!hash_equals((string) $_SESSION['csrf'], post_str('csrf'))) {
        $error = 'Your page expired. Please try again.';
    } else {
        try {
            $pdo = db();
            $ip  = client_ip();

            if (login_throttled($pdo, $ip)) {
                $error = 'Too many failed attempts. Please wait a few minutes and try again.';
            } else {
                // Evaluate both checks every time so timing doesn't reveal which one failed.
                $userOk = hash_equals($adminUser, post_str('username'));
                $passOk = password_verify(post_str('password'), $adminHash);

                if ($userOk && $passOk) {
                    session_regenerate_id(true);
                    $_SESSION['admin']      = true;
                    $_SESSION['admin_last'] = time();
                    $_SESSION['csrf']       = bin2hex(random_bytes(32));
                    header('Location: admin.php', true, 303);
                    exit;
                }

                try {
                    $pdo->prepare('INSERT INTO failed_attempts (ip, code_tried) VALUES (?, ?)')
                        ->execute([$ip, ADMIN_LOGIN_MARKER]);
                } catch (Throwable $e) {
                    error_log('admin_login.php: could not log failed login: ' . $e->getMessage());
                }
                usleep(400000); // small delay slows down guessing
                $error = 'Incorrect username or password.';
            }
        } catch (Throwable $e) {
            error_log('admin_login.php: ' . $e->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Admin login</title>
<style nonce="<?= e($nonce) ?>">
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px;
         background: #f6f7f9; color: #1c2430;
         font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  .card { width: 100%; max-width: 380px; background: #fff; border: 1px solid #e4e7ec;
          border-radius: 14px; padding: 24px; }
  h1 { font-size: 1.3rem; margin: 0 0 16px; }
  label { display: block; font-size: .9rem; font-weight: 600; margin: 14px 0 4px; }
  input { width: 100%; font: inherit; padding: 12px; border: 1px solid #c9ced6; border-radius: 10px; }
  input:focus-visible, button:focus-visible { outline: 3px solid #9ad3bf; outline-offset: 1px; }
  button { width: 100%; margin-top: 20px; font: inherit; font-weight: 600; padding: 12px;
           border: 0; border-radius: 10px; background: #0b6b4f; color: #fff; cursor: pointer; }
  .err { background: #fdecec; color: #9b1c1c; border-radius: 10px; padding: 10px 12px; margin-bottom: 8px; }
</style>
</head>
<body>
  <main class="card">
    <h1>Factory dashboard</h1>
    <?php if ($error !== null): ?>
      <div class="err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="admin_login.php">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <label for="username">Username</label>
      <input id="username" name="username" autocomplete="username" required autofocus>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <button type="submit">Sign in</button>
    </form>
  </main>
</body>
</html>
