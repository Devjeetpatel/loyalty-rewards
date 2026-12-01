<?php
declare(strict_types=1);

/**
 * admin.php — factory owner dashboard. Sign in via admin_login.php first.
 *
 * GET  admin.php                 the dashboard
 * GET  admin.php?download=<id>   CSV of one batch's codes (for printing)
 * POST admin.php                 create_batch | revoke_batch | add_reward |
 *                                set_reward_active | set_reward_stock |
 *                                fulfill | logout
 */

require __DIR__ . '/db.php';

const ADMIN_LOGIN_MARKER = 'ADMIN_LOGIN';                         // see admin_login.php
const CODE_ALPHABET      = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';     // 32 symbols: no 0, O, 1, I
const CODE_LENGTH        = 12;
const MAX_BATCH_QTY      = 50000;
const IDLE_SECONDS       = 1800;

/** A problem the owner should see (bad input, stale form, ...). */
class UserError extends RuntimeException {}

// ---------------------------------------------------------------
// Session + auth guard
// ---------------------------------------------------------------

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

$signedIn = !empty($_SESSION['admin'])
    && (time() - (int) ($_SESSION['admin_last'] ?? 0)) <= IDLE_SECONDS;

if (!$signedIn) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin_login.php', true, 303);
    exit;
}
$_SESSION['admin_last'] = time(); // sliding idle timeout

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

// ---------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Format a DB datetime (stored in DB_TIMEZONE) for display in APP_TIMEZONE. */
function fmt_dt(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    try {
        $from = new DateTimeZone(env('DB_TIMEZONE', '+00:00'));
        $to   = new DateTimeZone(env('APP_TIMEZONE', 'Asia/Kolkata'));
        return (new DateTimeImmutable($value, $from))->setTimezone($to)->format('d M Y, g:i A');
    } catch (Throwable) {
        return $value;
    }
}

function flash(string $type, string $message, ?int $download = null): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $message, 'download' => $download];
}

/** Redirect back to the dashboard and stop. */
function back()
{
    header('Location: admin.php', true, 303);
    exit;
}

function post_str(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

function post_int(string $key, int $min, int $max): ?int
{
    $value = filter_var(
        post_str($key),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => $min, 'max_range' => $max]]
    );
    return $value === false ? null : $value;
}

function clean_text(string $raw, int $max): string
{
    $text = mb_scrub($raw);
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_substr($text, 0, $max);
}

/** Stop spreadsheet apps from treating text as a formula. */
function csv_safe(string $value): string
{
    return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
}

/**
 * One random code from random_bytes(). The alphabet has exactly 32 symbols,
 * so "byte & 31" is perfectly uniform (no modulo bias). 32^12 = 2^60 codes.
 */
function generate_code(): string
{
    $bytes = random_bytes(CODE_LENGTH);
    $code  = '';
    for ($i = 0; $i < CODE_LENGTH; $i++) {
        $code .= CODE_ALPHABET[ord($bytes[$i]) & 31];
    }
    return $code;
}

/**
 * Create a batch and its codes in ONE transaction (all or nothing).
 * Codes are inserted in chunks; a code that collides with an existing one is
 * skipped by the no-op ON DUPLICATE KEY clause and replaced by a fresh code,
 * so exactly $quantity codes always end up in the batch.
 */
function create_batch(PDO $pdo, string $product, int $points, int $quantity): int
{
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO batches (product_name, points_per_box) VALUES (?, ?)')
            ->execute([$product, $points]);
        $batchId = (int) $pdo->lastInsertId();

        $seen     = [];
        $inserted = 0;
        $stalls   = 0;

        while ($inserted < $quantity) {
            $want  = min(500, $quantity - $inserted);
            $codes = [];
            while (count($codes) < $want) {
                $code = generate_code();
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;
                $codes[]     = $code;
            }

            $params = [];
            foreach ($codes as $code) {
                $params[] = $code;
                $params[] = $batchId;
            }
            $sql = 'INSERT INTO box_codes (code, batch_id) VALUES '
                 . implode(',', array_fill(0, count($codes), '(?, ?)'))
                 . ' ON DUPLICATE KEY UPDATE id = id';
            $st = $pdo->prepare($sql);
            $st->execute($params);

            $added = $st->rowCount(); // only genuinely new rows count
            $inserted += $added;
            $stalls = $added === 0 ? $stalls + 1 : 0;
            if ($stalls > 5) {
                throw new RuntimeException('Could not generate unique codes.');
            }
        }

        $pdo->commit();
        return $batchId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ---------------------------------------------------------------
// Actions (all POST, all CSRF-checked, all redirect afterwards)
// ---------------------------------------------------------------

function act_create_batch(PDO $pdo): void
{
    $product = clean_text(post_str('product_name'), 150);
    $points  = post_int('points_per_box', 1, 100000);
    $qty     = post_int('quantity', 1, MAX_BATCH_QTY);

    if ($product === '') {
        throw new UserError('Please enter a product name.');
    }
    if ($points === null) {
        throw new UserError('Points per box must be a whole number from 1 to 100,000.');
    }
    if ($qty === null) {
        throw new UserError('Quantity must be a whole number from 1 to ' . number_format(MAX_BATCH_QTY) . '.');
    }

    // One-time form token: a double-click or refresh can't create the batch twice.
    $token = (string) ($_SESSION['batch_nonce'] ?? '');
    unset($_SESSION['batch_nonce']);
    if ($token === '' || !hash_equals($token, post_str('nonce'))) {
        throw new UserError('That form was already submitted. Check the batch list before creating another.');
    }

    $batchId = create_batch($pdo, $product, $points, $qty);
    flash(
        'ok',
        sprintf('Batch #%d created: %s codes for "%s", %d points each.', $batchId, number_format($qty), $product, $points),
        $batchId
    );
}

function act_revoke_batch(PDO $pdo): void
{
    $batchId = post_int('batch_id', 1, PHP_INT_MAX);
    if ($batchId === null) {
        throw new UserError('Unknown batch.');
    }

    // Only unused codes change. Redeemed codes keep their points.
    // If a customer claims at the same moment, the row lock lets exactly one UPDATE win.
    $st = $pdo->prepare("UPDATE box_codes SET status = 'revoked' WHERE batch_id = ? AND status = 'unused'");
    $st->execute([$batchId]);
    $n = $st->rowCount();

    flash(
        $n > 0 ? 'ok' : 'info',
        $n > 0
            ? sprintf('Revoked %s unused codes in batch #%d.', number_format($n), $batchId)
            : sprintf('Batch #%d has no unused codes left to revoke.', $batchId)
    );
}

function act_add_reward(PDO $pdo): void
{
    $title  = clean_text(post_str('title'), 150);
    $points = post_int('points_required', 1, 1000000);
    $stock  = post_int('stock', 0, 1000000);
    $active = isset($_POST['is_active']) ? 1 : 0;

    if ($title === '') {
        throw new UserError('Please enter a reward title.');
    }
    if ($points === null) {
        throw new UserError('Points required must be a whole number of at least 1.');
    }
    if ($stock === null) {
        throw new UserError('Stock must be a whole number (0 or more).');
    }

    $pdo->prepare('INSERT INTO rewards (title, points_required, stock, is_active) VALUES (?, ?, ?, ?)')
        ->execute([$title, $points, $stock, $active]);
    flash('ok', sprintf('Reward "%s" added.', $title));
}

function act_set_reward_active(PDO $pdo): void
{
    $id     = post_int('reward_id', 1, PHP_INT_MAX);
    $active = post_int('active', 0, 1);
    if ($id === null || $active === null) {
        throw new UserError('Unknown reward.');
    }
    $pdo->prepare('UPDATE rewards SET is_active = ? WHERE id = ?')->execute([$active, $id]);
    flash('ok', $active === 1 ? 'Reward is now active.' : 'Reward is now inactive.');
}

function act_set_reward_stock(PDO $pdo): void
{
    $id    = post_int('reward_id', 1, PHP_INT_MAX);
    $stock = post_int('stock', 0, 1000000);
    if ($id === null || $stock === null) {
        throw new UserError('Stock must be a whole number (0 or more).');
    }
    $pdo->prepare('UPDATE rewards SET stock = ? WHERE id = ?')->execute([$stock, $id]);
    flash('ok', sprintf('Stock set to %s.', number_format($stock)));
}

function act_fulfill(PDO $pdo): void
{
    $id = post_int('redemption_id', 1, PHP_INT_MAX);
    if ($id === null) {
        throw new UserError('Unknown redemption.');
    }
    $st = $pdo->prepare(
        "UPDATE redemptions SET status = 'fulfilled', fulfilled_at = NOW()
          WHERE id = ? AND status = 'pending'"
    );
    $st->execute([$id]);
    if ($st->rowCount() === 1) {
        flash('ok', sprintf('Redemption #%d marked as fulfilled.', $id));
    } else {
        flash('info', sprintf('Redemption #%d was already fulfilled.', $id));
    }
}

// ---------------------------------------------------------------
// CSV download (GET)
// ---------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['download'])) {
    $batchId = filter_var($_GET['download'], FILTER_VALIDATE_INT);
    session_write_close(); // don't hold the session lock while streaming

    try {
        $pdo = db();
        $st  = $pdo->prepare('SELECT id, product_name, points_per_box FROM batches WHERE id = ?');
        $st->execute([(int) $batchId]);
        $batch = $st->fetch();
    } catch (Throwable $e) {
        error_log('admin.php download: ' . $e->getMessage());
        http_response_code(500);
        exit('Server error.');
    }
    if (!$batch) {
        http_response_code(404);
        exit('Batch not found.');
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="batch-' . (int) $batch['id'] . '-codes.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows non-English product names correctly
    fputcsv($out, ['batch_id', 'code', 'product_name', 'points_per_box', 'status'], ',', '"', '');

    $rows = $pdo->prepare('SELECT code, status FROM box_codes WHERE batch_id = ? ORDER BY id');
    $rows->execute([(int) $batch['id']]);
    $product = csv_safe((string) $batch['product_name']);
    while ($row = $rows->fetch()) {
        fputcsv($out, [(int) $batch['id'], $row['code'], $product, (int) $batch['points_per_box'], $row['status']], ',', '"', '');
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------
// POST dispatcher
// ---------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals((string) $csrf, post_str('csrf'))) {
        flash('error', 'Your page expired. Please try again.');
        back();
    }

    $action = post_str('action');

    if ($action === 'logout') {
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'secure'   => (bool) $p['secure'],
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_destroy();
        header('Location: admin_login.php', true, 303);
        exit;
    }

    try {
        $pdo = db();
        switch ($action) {
            case 'create_batch':       act_create_batch($pdo);       break;
            case 'revoke_batch':       act_revoke_batch($pdo);       break;
            case 'add_reward':         act_add_reward($pdo);         break;
            case 'set_reward_active':  act_set_reward_active($pdo);  break;
            case 'set_reward_stock':   act_set_reward_stock($pdo);   break;
            case 'fulfill':            act_fulfill($pdo);            break;
            default:                   flash('error', 'Unknown request.');
        }
    } catch (UserError $e) {
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        error_log('admin.php: ' . $e->getMessage());
        flash('error', 'Something went wrong. Nothing was changed; please try again.');
    }
    back();
}

// ---------------------------------------------------------------
// Load dashboard data (GET)
// ---------------------------------------------------------------

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$flashType = in_array($flash['type'] ?? '', ['ok', 'error', 'info'], true) ? $flash['type'] : 'info';

if (empty($_SESSION['batch_nonce']) || !is_string($_SESSION['batch_nonce'])) {
    $_SESSION['batch_nonce'] = bin2hex(random_bytes(16));
}
$batchNonce = $_SESSION['batch_nonce'];

$rateMax    = max(1, (int) env('RATE_LIMIT_MAX', '10'));
$rateWindow = max(1, (int) env('RATE_LIMIT_WINDOW_MINUTES', '15'));

$stats   = ['total' => 0, 'redeemed' => 0, 'unused' => 0, 'revoked' => 0, 'pending' => 0, 'failed24' => 0];
$pending = $batches = $rewards = $ipRows = [];
$dbError = false;

try {
    $pdo = db();

    $row = $pdo->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'redeemed'), 0) AS redeemed,
                COALESCE(SUM(status = 'unused'), 0)   AS unused,
                COALESCE(SUM(status = 'revoked'), 0)  AS revoked
           FROM box_codes"
    )->fetch();
    foreach (['total', 'redeemed', 'unused', 'revoked'] as $k) {
        $stats[$k] = (int) $row[$k];
    }

    $stats['pending'] = (int) $pdo->query("SELECT COUNT(*) FROM redemptions WHERE status = 'pending'")->fetchColumn();

    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM failed_attempts
          WHERE created_at > (NOW() - INTERVAL 24 HOUR) AND code_tried <> ?'
    );
    $st->execute([ADMIN_LOGIN_MARKER]);
    $stats['failed24'] = (int) $st->fetchColumn();

    $pending = $pdo->query(
        "SELECT d.id, d.points_spent, d.created_at, c.name, c.phone, r.title
           FROM redemptions d
           JOIN customers c ON c.id = d.customer_id
           JOIN rewards r   ON r.id = d.reward_id
          WHERE d.status = 'pending'
          ORDER BY d.id ASC
          LIMIT 100"
    )->fetchAll();

    $batches = $pdo->query(
        "SELECT b.id, b.product_name, b.points_per_box, b.created_at,
                COUNT(bc.id) AS total,
                COALESCE(SUM(bc.status = 'unused'), 0)   AS unused,
                COALESCE(SUM(bc.status = 'redeemed'), 0) AS redeemed,
                COALESCE(SUM(bc.status = 'revoked'), 0)  AS revoked
           FROM (SELECT id, product_name, points_per_box, created_at
                   FROM batches ORDER BY id DESC LIMIT 25) b
           LEFT JOIN box_codes bc ON bc.batch_id = b.id
          GROUP BY b.id, b.product_name, b.points_per_box, b.created_at
          ORDER BY b.id DESC"
    )->fetchAll();

    $rewards = $pdo->query(
        'SELECT id, title, points_required, stock, is_active
           FROM rewards
          ORDER BY is_active DESC, points_required ASC, id ASC'
    )->fetchAll();

    $st = $pdo->prepare(
        'SELECT ip,
                COUNT(*) AS total,
                SUM(code_tried <> ?) AS code_tries,
                SUM(code_tried = ?)  AS login_tries,
                COUNT(DISTINCT CASE WHEN code_tried <> ? THEN code_tried END) AS distinct_codes,
                SUM(created_at > (NOW() - INTERVAL ? MINUTE)) AS recent,
                MAX(created_at) AS last_seen
           FROM failed_attempts
          WHERE created_at > (NOW() - INTERVAL 24 HOUR)
          GROUP BY ip
          ORDER BY total DESC, last_seen DESC
          LIMIT 25'
    );
    $st->bindValue(1, ADMIN_LOGIN_MARKER);
    $st->bindValue(2, ADMIN_LOGIN_MARKER);
    $st->bindValue(3, ADMIN_LOGIN_MARKER);
    $st->bindValue(4, $rateWindow, PDO::PARAM_INT);
    $st->execute();
    $ipRows = $st->fetchAll();
} catch (Throwable $e) {
    error_log('admin.php: ' . $e->getMessage());
    $dbError = true;
}

$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

/** Hidden CSRF + action fields shared by every form. */
function form_fields(string $csrf, string $action): string
{
    return '<input type="hidden" name="csrf" value="' . e($csrf) . '">'
         . '<input type="hidden" name="action" value="' . e($action) . '">';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Factory dashboard</title>
<style nonce="<?= e($nonce) ?>">
  :root {
    --bg: #f6f7f9; --card: #fff; --ink: #1c2430; --muted: #667085; --line: #e4e7ec;
    --brand: #0b6b4f; --danger: #b42318;
    --ok-bg: #e8f6ef; --ok-ink: #0b5a40; --err-bg: #fdecec; --err-ink: #9b1c1c;
    --info-bg: #eef3fb; --info-ink: #244a8a; --warn-bg: #fff4e5; --warn-ink: #9a5b00;
  }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink);
         font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  main { max-width: 1040px; margin: 0 auto; padding: 16px 16px 64px; }
  header.top { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 16px; }
  h1 { font-size: 1.35rem; margin: 0; }
  h2 { font-size: 1.05rem; margin: 0 0 4px; }
  h3 { font-size: .95rem; margin: 18px 0 6px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 16px; margin-bottom: 16px; }
  .muted { color: var(--muted); font-size: .88rem; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 16px; }
  .stat { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 14px; }
  .stat .n { font-size: 1.7rem; font-weight: 700; line-height: 1.15; }
  .stat.alert .n { color: var(--danger); }
  .msg { border-radius: 10px; padding: 12px 14px; margin-bottom: 16px; }
  .msg.ok { background: var(--ok-bg); color: var(--ok-ink); }
  .msg.error { background: var(--err-bg); color: var(--err-ink); }
  .msg.info { background: var(--info-bg); color: var(--info-ink); }
  .scroll { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; margin-top: 8px; }
  th, td { text-align: left; padding: 8px 10px; border-top: 1px solid var(--line); vertical-align: middle; white-space: nowrap; }
  th { font-size: .78rem; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); border-top: 0; }
  td.num, th.num { text-align: right; }
  .formrow { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-top: 10px; }
  .field { display: flex; flex-direction: column; gap: 4px; }
  .field label { font-size: .82rem; font-weight: 600; }
  input[type=text], input[type=number] { font: inherit; padding: 9px 10px; border: 1px solid #c9ced6; border-radius: 9px; background: #fff; color: var(--ink); }
  input.wide { min-width: 220px; }
  input.num { width: 96px; }
  label.check { display: flex; align-items: center; gap: 6px; font-size: .9rem; padding-bottom: 9px; }
  button, a.btn { font: inherit; font-weight: 600; padding: 9px 14px; border: 0; border-radius: 9px; background: var(--brand);
                  color: #fff; cursor: pointer; text-decoration: none; display: inline-block; }
  button.small, a.btn.small { padding: 5px 10px; font-size: .85rem; }
  button.secondary, a.btn.secondary { background: #fff; color: var(--ink); border: 1px solid #c9ced6; }
  button.danger { background: var(--danger); }
  button:disabled { opacity: .5; cursor: not-allowed; }
  input:focus-visible, button:focus-visible, a.btn:focus-visible { outline: 3px solid #9ad3bf; outline-offset: 1px; }
  form.inline { display: inline-flex; gap: 6px; align-items: center; margin: 0; }
  .actions { display: flex; gap: 8px; }
  .badge { font-size: .74rem; font-weight: 600; padding: 2px 8px; border-radius: 99px; background: var(--info-bg); color: var(--info-ink); }
  .badge.on { background: var(--ok-bg); color: var(--ok-ink); }
  .badge.off { background: #eceef2; color: var(--muted); }
  .badge.warn { background: var(--warn-bg); color: var(--warn-ink); }
  code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
</style>
</head>
<body>
<main>
  <header class="top">
    <h1>Factory dashboard</h1>
    <form method="post" action="admin.php" class="inline">
      <?= form_fields($csrf, 'logout') ?>
      <button type="submit" class="secondary small">Sign out</button>
    </form>
  </header>

  <?php if ($flash): ?>
    <div class="msg <?= e($flashType) ?>" role="status">
      <?= e($flash['msg'] ?? '') ?>
      <?php if (!empty($flash['download'])): ?>
        <a class="btn small" href="admin.php?download=<?= (int) $flash['download'] ?>">Download CSV for printing</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($dbError): ?>
    <div class="msg error" role="alert">Could not load data from the database. Check the server error log.</div>
  <?php endif; ?>

  <!-- ===== Summary ===== -->
  <div class="grid">
    <div class="stat"><div class="muted">Codes generated</div><div class="n"><?= number_format($stats['total']) ?></div>
      <div class="muted"><?= number_format($stats['revoked']) ?> revoked</div></div>
    <div class="stat"><div class="muted">Redeemed</div><div class="n"><?= number_format($stats['redeemed']) ?></div></div>
    <div class="stat"><div class="muted">Unused</div><div class="n"><?= number_format($stats['unused']) ?></div></div>
    <div class="stat <?= $stats['pending'] > 0 ? 'alert' : '' ?>"><div class="muted">Pending redemptions</div><div class="n"><?= number_format($stats['pending']) ?></div></div>
    <div class="stat <?= $stats['failed24'] >= $rateMax ? 'alert' : '' ?>"><div class="muted">Failed code tries (24h)</div><div class="n"><?= number_format($stats['failed24']) ?></div></div>
  </div>

  <!-- ===== Pending redemptions ===== -->
  <section class="card">
    <h2>Pending redemptions</h2>
    <p class="muted">Oldest first. Hand over the reward, then mark it fulfilled.</p>
    <?php if ($pending === []): ?>
      <p class="muted">No pending redemptions.</p>
    <?php else: ?>
      <div class="scroll"><table>
        <thead><tr><th>#</th><th>Customer</th><th>Phone</th><th>Reward</th><th class="num">Points</th><th>Requested</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($pending as $p): ?>
          <tr>
            <td><?= (int) $p['id'] ?></td>
            <td><?= e($p['name']) ?></td>
            <td><code><?= e($p['phone']) ?></code></td>
            <td><?= e($p['title']) ?></td>
            <td class="num"><?= number_format((int) $p['points_spent']) ?></td>
            <td><?= e(fmt_dt($p['created_at'])) ?></td>
            <td>
              <form method="post" action="admin.php" class="inline"
                    data-confirm="<?= e('Mark redemption #' . (int) $p['id'] . ' (' . $p['title'] . ' for ' . $p['name'] . ') as fulfilled?') ?>">
                <?= form_fields($csrf, 'fulfill') ?>
                <input type="hidden" name="redemption_id" value="<?= (int) $p['id'] ?>">
                <button type="submit" class="small">Mark fulfilled</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <!-- ===== Batches ===== -->
  <section class="card">
    <h2>Code batches</h2>
    <p class="muted">Each code is 12 characters from A–Z and 2–9 (no 0, O, 1 or I, so printed codes are hard to misread).</p>

    <form method="post" action="admin.php">
      <?= form_fields($csrf, 'create_batch') ?>
      <input type="hidden" name="nonce" value="<?= e($batchNonce) ?>">
      <div class="formrow">
        <div class="field"><label for="product_name">Product name</label>
          <input class="wide" type="text" id="product_name" name="product_name" maxlength="150" required></div>
        <div class="field"><label for="points_per_box">Points per box</label>
          <input class="num" type="number" id="points_per_box" name="points_per_box" min="1" max="100000" required></div>
        <div class="field"><label for="quantity">Quantity</label>
          <input class="num" type="number" id="quantity" name="quantity" min="1" max="<?= MAX_BATCH_QTY ?>" required></div>
        <button type="submit">Generate batch</button>
      </div>
      <p class="muted">Up to <?= number_format(MAX_BATCH_QTY) ?> codes per batch. After it's created you can download the CSV.</p>
    </form>

    <h3>Recent batches</h3>
    <?php if ($batches === []): ?>
      <p class="muted">No batches yet.</p>
    <?php else: ?>
      <div class="scroll"><table>
        <thead><tr><th>#</th><th>Product</th><th class="num">Pts/box</th><th>Created</th>
          <th class="num">Total</th><th class="num">Unused</th><th class="num">Redeemed</th><th class="num">Revoked</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): $unused = (int) $b['unused']; ?>
          <tr>
            <td><?= (int) $b['id'] ?></td>
            <td><?= e($b['product_name']) ?></td>
            <td class="num"><?= number_format((int) $b['points_per_box']) ?></td>
            <td><?= e(fmt_dt($b['created_at'])) ?></td>
            <td class="num"><?= number_format((int) $b['total']) ?></td>
            <td class="num"><?= number_format($unused) ?></td>
            <td class="num"><?= number_format((int) $b['redeemed']) ?></td>
            <td class="num"><?= number_format((int) $b['revoked']) ?></td>
            <td class="actions">
              <a class="btn small secondary" href="admin.php?download=<?= (int) $b['id'] ?>">CSV</a>
              <?php if ($unused > 0): ?>
                <form method="post" action="admin.php" class="inline"
                      data-confirm="<?= e('Revoke all ' . number_format($unused) . ' unused codes in batch #' . (int) $b['id'] . '? Customers will no longer be able to claim them. Codes already claimed keep their points.') ?>">
                  <?= form_fields($csrf, 'revoke_batch') ?>
                  <input type="hidden" name="batch_id" value="<?= (int) $b['id'] ?>">
                  <button type="submit" class="small danger">Revoke unused</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <!-- ===== Rewards ===== -->
  <section class="card">
    <h2>Rewards</h2>
    <form method="post" action="admin.php">
      <?= form_fields($csrf, 'add_reward') ?>
      <div class="formrow">
        <div class="field"><label for="title">Title</label>
          <input class="wide" type="text" id="title" name="title" maxlength="150" required></div>
        <div class="field"><label for="points_required">Points required</label>
          <input class="num" type="number" id="points_required" name="points_required" min="1" max="1000000" required></div>
        <div class="field"><label for="stock">Stock</label>
          <input class="num" type="number" id="stock" name="stock" min="0" max="1000000" value="0" required></div>
        <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
        <button type="submit">Add reward</button>
      </div>
    </form>

    <?php if ($rewards === []): ?>
      <p class="muted">No rewards yet.</p>
    <?php else: ?>
      <div class="scroll"><table>
        <thead><tr><th>Title</th><th class="num">Points</th><th>Stock</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rewards as $r): $isActive = (int) $r['is_active'] === 1; ?>
          <tr>
            <td><?= e($r['title']) ?></td>
            <td class="num"><?= number_format((int) $r['points_required']) ?></td>
            <td>
              <form method="post" action="admin.php" class="inline">
                <?= form_fields($csrf, 'set_reward_stock') ?>
                <input type="hidden" name="reward_id" value="<?= (int) $r['id'] ?>">
                <input class="num" type="number" name="stock" min="0" max="1000000" value="<?= (int) $r['stock'] ?>" aria-label="Stock for <?= e($r['title']) ?>">
                <button type="submit" class="small secondary">Set</button>
              </form>
            </td>
            <td><span class="badge <?= $isActive ? 'on' : 'off' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></td>
            <td>
              <form method="post" action="admin.php" class="inline">
                <?= form_fields($csrf, 'set_reward_active') ?>
                <input type="hidden" name="reward_id" value="<?= (int) $r['id'] ?>">
                <input type="hidden" name="active" value="<?= $isActive ? 0 : 1 ?>">
                <button type="submit" class="small secondary"><?= $isActive ? 'Deactivate' : 'Activate' ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <!-- ===== Failed attempts by IP ===== -->
  <section class="card">
    <h2>Failed attempts by IP <span class="muted">(last 24 hours)</span></h2>
    <p class="muted">Many tries or many different codes from one IP suggests guessing.
      "Rate-limited" means the IP is currently blocked (<?= $rateMax ?> failures within <?= $rateWindow ?> minutes).</p>
    <?php if ($ipRows === []): ?>
      <p class="muted">No failed attempts in the last 24 hours.</p>
    <?php else: ?>
      <div class="scroll"><table>
        <thead><tr><th>IP address</th><th class="num">Total</th><th class="num">Code tries</th><th class="num">Different codes</th>
          <th class="num">Admin-login fails</th><th class="num">Last <?= $rateWindow ?> min</th><th>Last seen</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($ipRows as $r): $recent = (int) $r['recent']; ?>
          <tr>
            <td><code><?= e($r['ip']) ?></code></td>
            <td class="num"><?= number_format((int) $r['total']) ?></td>
            <td class="num"><?= number_format((int) $r['code_tries']) ?></td>
            <td class="num"><?= number_format((int) $r['distinct_codes']) ?></td>
            <td class="num"><?= number_format((int) $r['login_tries']) ?></td>
            <td class="num"><?= number_format($recent) ?></td>
            <td><?= e(fmt_dt($r['last_seen'])) ?></td>
            <td><?php if ($recent >= $rateMax): ?><span class="badge warn">Rate-limited</span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
</main>

<script nonce="<?= e($nonce) ?>">
  // Confirm risky actions; disable submit buttons after submit to stop double-clicks.
  document.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      var msg = form.getAttribute('data-confirm');
      if (msg && !window.confirm(msg)) { ev.preventDefault(); return; }
      form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
    });
  });
  // Back/forward cache can restore buttons in a disabled state.
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) { window.location.reload(); } });
</script>
</body>
</html>
