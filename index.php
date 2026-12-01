<?php
declare(strict_types=1);

/**
 * index.php — customer page (GET only).
 * Shows the claim form, points balance, recent claimed codes, and rewards.
 * All state changes are POSTed to claim.php.
 */

require __DIR__ . '/db.php';

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf  = $_SESSION['csrf'];
$nonce = base64_encode(random_bytes(16));

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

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

// One-time message from claim.php
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$flashType = in_array($flash['type'] ?? '', ['ok', 'error', 'info'], true) ? $flash['type'] : 'info';

$customer    = null;
$claims      = [];
$redemptions = [];
$rewards     = [];
$dbError     = false;

try {
    $pdo = db();

    if (!empty($_SESSION['customer_id'])) {
        $st = $pdo->prepare('SELECT id, phone, name, points FROM customers WHERE id = ?');
        $st->execute([(int) $_SESSION['customer_id']]);
        $customer = $st->fetch() ?: null;
        if ($customer === null) {
            unset($_SESSION['customer_id']);
        }
    }

    if ($customer !== null) {
        $st = $pdo->prepare(
            'SELECT bc.code, b.product_name, b.points_per_box, bc.redeemed_at
               FROM box_codes bc
               JOIN batches b ON b.id = bc.batch_id
              WHERE bc.redeemed_by = ?
              ORDER BY bc.redeemed_at DESC
              LIMIT 10'
        );
        $st->execute([(int) $customer['id']]);
        $claims = $st->fetchAll();

        $st = $pdo->prepare(
            'SELECT r.title, d.points_spent, d.status, d.created_at
               FROM redemptions d
               JOIN rewards r ON r.id = d.reward_id
              WHERE d.customer_id = ?
              ORDER BY d.id DESC
              LIMIT 5'
        );
        $st->execute([(int) $customer['id']]);
        $redemptions = $st->fetchAll();
    }

    $rewards = $pdo->query(
        'SELECT id, title, points_required, stock
           FROM rewards
          WHERE is_active = 1
          ORDER BY points_required ASC, id ASC'
    )->fetchAll();
} catch (Throwable $e) {
    error_log('index.php: ' . $e->getMessage());
    $dbError = true;
}

$balance = $customer !== null ? (int) $customer['points'] : 0;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Box Rewards</title>
<style nonce="<?= e($nonce) ?>">
  :root {
    --bg: #f6f7f9; --card: #ffffff; --ink: #1c2430; --muted: #667085; --line: #e4e7ec;
    --brand: #0b6b4f; --brand-ink: #ffffff;
    --ok-bg: #e8f6ef; --ok-ink: #0b5a40;
    --err-bg: #fdecec; --err-ink: #9b1c1c;
    --info-bg: #eef3fb; --info-ink: #244a8a;
  }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink);
         font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  main { max-width: 560px; margin: 0 auto; padding: 20px 16px 48px; }
  h1 { font-size: 1.4rem; margin: 8px 0 16px; }
  h2 { font-size: 1.05rem; margin: 0 0 8px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px;
          padding: 16px; margin-bottom: 16px; }
  label { display: block; font-size: .9rem; font-weight: 600; margin: 12px 0 4px; }
  .hint { font-weight: 400; color: var(--muted); }
  input[type=text], input[type=tel] { width: 100%; font: inherit; padding: 12px;
          border: 1px solid #c9ced6; border-radius: 10px; background: #fff; color: var(--ink); }
  input:focus-visible, button:focus-visible { outline: 3px solid #9ad3bf; outline-offset: 1px; }
  button { font: inherit; font-weight: 600; padding: 12px 16px; border: 0; border-radius: 10px;
           background: var(--brand); color: var(--brand-ink); cursor: pointer; }
  button:disabled { opacity: .5; cursor: not-allowed; }
  button.link { background: none; color: var(--muted); padding: 4px 0; font-weight: 500;
                text-decoration: underline; white-space: nowrap; }
  button.full { width: 100%; margin-top: 16px; }
  .msg { border-radius: 10px; padding: 12px 14px; margin-bottom: 16px; }
  .msg.ok { background: var(--ok-bg); color: var(--ok-ink); }
  .msg.error { background: var(--err-bg); color: var(--err-ink); }
  .msg.info { background: var(--info-bg); color: var(--info-ink); }
  .balance { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
  .points { font-size: 2.3rem; font-weight: 700; line-height: 1.1; }
  .muted { color: var(--muted); font-size: .9rem; }
  .row { display: flex; justify-content: space-between; align-items: center; gap: 12px;
         padding: 10px 0; border-top: 1px solid var(--line); }
  .row:first-of-type { border-top: 0; }
  .row .right { text-align: right; white-space: nowrap; }
  code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; letter-spacing: .03em; }
  .badge { font-size: .75rem; font-weight: 600; padding: 2px 8px; border-radius: 99px;
           background: var(--info-bg); color: var(--info-ink); }
  .badge.fulfilled { background: var(--ok-bg); color: var(--ok-ink); }
</style>
</head>
<body>
<main>
  <h1>Box Rewards</h1>

  <?php if ($flash): ?>
    <div class="msg <?= e($flashType) ?>" role="status"><?= e($flash['msg'] ?? '') ?></div>
  <?php endif; ?>

  <?php if ($dbError): ?>
    <div class="msg error" role="alert">We're having trouble right now. Please try again in a few minutes.</div>
  <?php endif; ?>

  <?php if ($customer !== null): ?>
    <section class="card balance">
      <div>
        <div class="muted">Hi, <?= e($customer['name']) ?> &middot; ******<?= e(substr((string) $customer['phone'], -4)) ?></div>
        <div class="points"><?= number_format($balance) ?> <span class="muted">points</span></div>
      </div>
      <form method="post" action="claim.php">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit" class="link">Not you?</button>
      </form>
    </section>
  <?php endif; ?>

  <section class="card">
    <h2>Add points from a box</h2>
    <form method="post" action="claim.php">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="claim">

      <label for="phone">Mobile number <span class="hint">(10 digits)</span></label>
      <input type="tel" id="phone" name="phone" inputmode="numeric" pattern="[0-9]{10}"
             maxlength="10" autocomplete="tel-national" required
             value="<?= $customer !== null ? e($customer['phone']) : '' ?>">

      <?php if ($customer === null): ?>
        <label for="name">Your name <span class="hint">(first time only)</span></label>
        <input type="text" id="name" name="name" maxlength="100" autocomplete="name">
      <?php endif; ?>

      <label for="code">Code from the box</label>
      <input type="text" id="code" name="code" maxlength="40" required
             autocomplete="off" autocapitalize="characters" spellcheck="false">

      <button type="submit" class="full">Claim points</button>
    </form>
  </section>

  <?php if ($customer === null): ?>
    <section class="card">
      <h2>Already collecting points?</h2>
      <form method="post" action="claim.php">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="lookup">
        <label for="lookup_phone">Mobile number</label>
        <input type="tel" id="lookup_phone" name="phone" inputmode="numeric" pattern="[0-9]{10}"
               maxlength="10" autocomplete="tel-national" required>
        <button type="submit" class="full">Check my balance</button>
      </form>
    </section>
  <?php endif; ?>

  <section class="card">
    <h2>Rewards</h2>
    <?php if ($rewards === []): ?>
      <p class="muted">No rewards are available right now. Check back soon!</p>
    <?php endif; ?>
    <?php foreach ($rewards as $r):
        $cost  = (int) $r['points_required'];
        $stock = (int) $r['stock'];
    ?>
      <div class="row">
        <div>
          <strong><?= e($r['title']) ?></strong>
          <div class="muted"><?= number_format($cost) ?> points<?php if ($stock > 0 && $stock <= 5): ?> &middot; only <?= $stock ?> left<?php endif; ?></div>
        </div>
        <div class="right">
          <?php if ($stock < 1): ?>
            <span class="muted">Out of stock</span>
          <?php elseif ($customer === null): ?>
            <span class="muted">Enter your number to redeem</span>
          <?php elseif ($balance < $cost): ?>
            <span class="muted">Need <?= number_format($cost - $balance) ?> more</span>
          <?php else: ?>
            <form method="post" action="claim.php"
                  data-confirm="<?= e('Redeem "' . $r['title'] . '" for ' . $cost . ' points?') ?>">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="redeem">
              <input type="hidden" name="reward_id" value="<?= (int) $r['id'] ?>">
              <button type="submit">Redeem</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </section>

  <?php if ($customer !== null): ?>
    <section class="card">
      <h2>Recent boxes you've claimed</h2>
      <?php if ($claims === []): ?>
        <p class="muted">No boxes claimed yet.</p>
      <?php endif; ?>
      <?php foreach ($claims as $c): ?>
        <div class="row">
          <div>
            <strong><?= e($c['product_name']) ?></strong>
            <div class="muted"><code><?= e($c['code']) ?></code> &middot; <?= e(fmt_dt($c['redeemed_at'])) ?></div>
          </div>
          <div class="right"><strong>+<?= number_format((int) $c['points_per_box']) ?></strong></div>
        </div>
      <?php endforeach; ?>
    </section>

    <?php if ($redemptions !== []): ?>
      <section class="card">
        <h2>Your redemptions</h2>
        <?php foreach ($redemptions as $d): ?>
          <div class="row">
            <div>
              <strong><?= e($d['title']) ?></strong>
              <div class="muted"><?= number_format((int) $d['points_spent']) ?> points &middot; <?= e(fmt_dt($d['created_at'])) ?></div>
            </div>
            <div class="right"><span class="badge <?= e($d['status']) ?>"><?= e(ucfirst((string) $d['status'])) ?></span></div>
          </div>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>
  <?php endif; ?>
</main>

<script nonce="<?= e($nonce) ?>">
  // Confirm before redeeming; disable buttons after submit to stop double-clicks.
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
