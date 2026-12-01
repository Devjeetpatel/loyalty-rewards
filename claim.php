<?php
declare(strict_types=1);

/**
 * claim.php — POST-only handler for index.php.
 *
 * Actions: lookup | claim | redeem | logout
 * Every request ends in a 303 redirect back to index.php (Post/Redirect/Get);
 * results travel back in $_SESSION['flash'].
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

/** A problem the customer should see (bad input, not enough points, ...). */
class UserError extends RuntimeException {}

/** The atomic claim UPDATE matched no row: code invalid, used, or revoked. */
class CodeRejected extends RuntimeException {}

// ---------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $message];
}

/** Redirect to the customer page and stop. */
function back()
{
    header('Location: index.php', true, 303);
    exit;
}

function post_str(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

/**
 * The address the TCP connection came from. X-Forwarded-For is NOT trusted
 * because clients can forge it; if you sit behind a reverse proxy or CDN,
 * set it up so REMOTE_ADDR carries the real client IP.
 */
function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
}

/** Exactly 10 digits after stripping spaces/dashes, else null. */
function normalize_phone(string $raw): ?string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    return strlen($digits) === 10 ? $digits : null;
}

function clean_name(string $raw): string
{
    $name = mb_scrub($raw);
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    return mb_substr($name, 0, 100);
}

/**
 * Codes are stored UPPERCASE A-Z/0-9 with no separators (8-32 chars).
 * Customers may type spaces, dashes, or lowercase; those are forgiven.
 */
function normalize_code(string $raw): ?string
{
    $code = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');
    return preg_match('/^[A-Z0-9]{8,32}$/', $code) === 1 ? $code : null;
}

function sign_in(int $customerId): void
{
    if (($_SESSION['customer_id'] ?? null) !== $customerId) {
        session_regenerate_id(true); // new session id on identity change
    }
    $_SESSION['customer_id'] = $customerId;
}

/**
 * Run $fn inside a transaction. Commits on return, rolls back on any
 * exception, and retries a few times if MySQL picks us as a deadlock victim.
 */
function run_tx(PDO $pdo, callable $fn, int $attempts = 3)
{
    for ($try = 1; ; $try++) {
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $deadlock = $e instanceof PDOException && ($e->errorInfo[0] ?? '') === '40001';
            if ($deadlock && $try < $attempts) {
                usleep(random_int(20000, 80000));
                continue;
            }
            throw $e;
        }
    }
}

// ---------------------------------------------------------------
// Fraud monitoring: failed_attempts + per-IP rate limit
// ---------------------------------------------------------------

function is_rate_limited(PDO $pdo, string $ip): bool
{
    $max    = max(1, (int) env('RATE_LIMIT_MAX', '10'));
    $window = max(1, (int) env('RATE_LIMIT_WINDOW_MINUTES', '15'));

    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM failed_attempts
          WHERE ip = ? AND created_at > (NOW() - INTERVAL ? MINUTE)'
    );
    $st->bindValue(1, $ip);
    $st->bindValue(2, $window, PDO::PARAM_INT);
    $st->execute();

    return (int) $st->fetchColumn() >= $max;
}

function log_failed_attempt(PDO $pdo, string $ip, string $rawCode): void
{
    $tried = mb_scrub($rawCode);
    $tried = preg_replace('/[\x00-\x1F\x7F]/u', '', $tried) ?? '';
    $tried = mb_substr($tried, 0, 64);

    try {
        $pdo->prepare('INSERT INTO failed_attempts (ip, code_tried) VALUES (?, ?)')
            ->execute([$ip, $tried]);
    } catch (Throwable $e) {
        error_log('claim.php: could not log failed attempt: ' . $e->getMessage());
    }
}

/** One generic message for invalid / used / revoked, so guessers learn nothing. */
function reject_code(PDO $pdo, string $ip, string $rawCode): void
{
    log_failed_attempt($pdo, $ip, $rawCode);
    flash('error', 'That code is invalid or has already been used.');
}

/** Customer id if this phone already claimed this exact code, else null. */
function claimed_by_phone(PDO $pdo, string $code, string $phone): ?int
{
    $st = $pdo->prepare(
        "SELECT c.id
           FROM box_codes bc
           JOIN customers c ON c.id = bc.redeemed_by
          WHERE bc.code = ? AND bc.status = 'redeemed' AND c.phone = ?"
    );
    $st->execute([$code, $phone]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

/**
 * The code can't be claimed. If it was this same customer's own earlier
 * claim (double-click, refresh), be friendly and don't count it as a failure.
 */
function code_unavailable(PDO $pdo, string $ip, string $phone, string $code, string $rawCode): void
{
    $ownerId = claimed_by_phone($pdo, $code, $phone);
    if ($ownerId !== null) {
        sign_in($ownerId);
        flash('info', 'You already claimed this code, so your points were added earlier.');
        return;
    }
    reject_code($pdo, $ip, $rawCode);
}

// ---------------------------------------------------------------
// Actions
// ---------------------------------------------------------------

function do_lookup(PDO $pdo): void
{
    $phone = normalize_phone(post_str('phone'));
    if ($phone === null) {
        flash('error', 'Please enter your 10-digit mobile number.');
        return;
    }

    $st = $pdo->prepare('SELECT id FROM customers WHERE phone = ?');
    $st->execute([$phone]);
    $id = $st->fetchColumn();

    if ($id === false) {
        flash('error', "We couldn't find that number. Enter a box code above to join and earn your first points.");
        return;
    }
    sign_in((int) $id);
}

function do_claim(PDO $pdo): void
{
    $ip      = client_ip();
    $phone   = normalize_phone(post_str('phone'));
    $name    = clean_name(post_str('name'));
    $rawCode = post_str('code');

    if ($phone === null) {
        flash('error', 'Please enter your 10-digit mobile number.');
        return;
    }
    if (trim($rawCode) === '') {
        flash('error', 'Please enter the code from your box.');
        return;
    }

    // Rate limit before touching the code, so a blocked IP can't keep guessing.
    // Blocked requests are not logged, so the block expires on its own.
    if (is_rate_limited($pdo, $ip)) {
        flash('error', 'Too many incorrect codes. Please wait a few minutes and try again.');
        return;
    }

    $st = $pdo->prepare('SELECT 1 FROM customers WHERE phone = ?');
    $st->execute([$phone]);
    $isNew = $st->fetchColumn() === false;
    if ($isNew && mb_strlen($name) < 2) {
        flash('error', "You're new here. Please enter your name to join.");
        return;
    }

    $code = normalize_code($rawCode);
    if ($code === null) {
        reject_code($pdo, $ip, $rawCode);
        return;
    }

    // Cheap pre-check so junk codes never create a customer row.
    // This is only an optimisation; the UPDATE below is what guarantees one claim.
    $st = $pdo->prepare('SELECT status FROM box_codes WHERE code = ?');
    $st->execute([$code]);
    if ($st->fetchColumn() !== 'unused') {
        code_unavailable($pdo, $ip, $phone, $code, $rawCode);
        return;
    }

    try {
        $res = run_tx($pdo, function () use ($pdo, $phone, $name, $code): array {
            // Get-or-create the customer, then lock their row so all of this
            // customer's claims/redemptions are serialised.
            $pdo->prepare(
                'INSERT INTO customers (phone, name) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE phone = phone'
            )->execute([$phone, $name]);

            $st = $pdo->prepare('SELECT id FROM customers WHERE phone = ? FOR UPDATE');
            $st->execute([$phone]);
            $customerId = (int) $st->fetchColumn();

            // THE one-time claim. MySQL row-locks the code row, so if two requests
            // arrive together, exactly one UPDATE matches 'unused'; the other sees
            // 0 affected rows.
            $st = $pdo->prepare(
                "UPDATE box_codes
                    SET status = 'redeemed', redeemed_by = ?, redeemed_at = NOW()
                  WHERE code = ? AND status = 'unused'"
            );
            $st->execute([$customerId, $code]);
            if ($st->rowCount() !== 1) {
                throw new CodeRejected();
            }

            $st = $pdo->prepare(
                'SELECT b.product_name, b.points_per_box
                   FROM box_codes bc
                   JOIN batches b ON b.id = bc.batch_id
                  WHERE bc.code = ?'
            );
            $st->execute([$code]);
            $batch  = $st->fetch();
            $points = (int) $batch['points_per_box'];

            $pdo->prepare('UPDATE customers SET points = points + ? WHERE id = ?')
                ->execute([$points, $customerId]);

            return [
                'customer_id' => $customerId,
                'points'      => $points,
                'product'     => (string) $batch['product_name'],
            ];
        });
    } catch (CodeRejected) {
        // Lost the race (or the code changed state after the pre-check).
        code_unavailable($pdo, $ip, $phone, $code, $rawCode);
        return;
    }

    sign_in($res['customer_id']);
    flash('ok', sprintf('+%d points added for %s!', $res['points'], $res['product']));
}

function do_redeem(PDO $pdo): void
{
    $customerId = (int) ($_SESSION['customer_id'] ?? 0);
    $rewardId   = filter_var(post_str('reward_id'), FILTER_VALIDATE_INT);

    if ($customerId <= 0) {
        flash('error', 'Please enter your mobile number first.');
        return;
    }
    if ($rewardId === false || $rewardId <= 0) {
        flash('error', 'Please choose a reward.');
        return;
    }

    try {
        $res = run_tx($pdo, function () use ($pdo, $customerId, $rewardId): array {
            // Lock order is always customer -> reward, same as do_claim's customer-first order.
            $st = $pdo->prepare('SELECT points FROM customers WHERE id = ? FOR UPDATE');
            $st->execute([$customerId]);
            $points = $st->fetchColumn();
            if ($points === false) {
                throw new UserError("We couldn't find your account.");
            }
            $points = (int) $points;

            $st = $pdo->prepare(
                'SELECT title, points_required, stock, is_active
                   FROM rewards WHERE id = ? FOR UPDATE'
            );
            $st->execute([$rewardId]);
            $reward = $st->fetch();

            if (!$reward || (int) $reward['is_active'] !== 1) {
                throw new UserError('That reward is no longer available.');
            }
            if ((int) $reward['stock'] < 1) {
                throw new UserError('Sorry, that reward is out of stock.');
            }
            $cost = (int) $reward['points_required'];
            if ($points < $cost) {
                throw new UserError(sprintf('You need %d more points for that reward.', $cost - $points));
            }

            // Guarded updates: belt and braces on top of the row locks.
            $st = $pdo->prepare('UPDATE rewards SET stock = stock - 1 WHERE id = ? AND stock > 0');
            $st->execute([$rewardId]);
            if ($st->rowCount() !== 1) {
                throw new UserError('Sorry, that reward just ran out of stock.');
            }

            $st = $pdo->prepare('UPDATE customers SET points = points - ? WHERE id = ? AND points >= ?');
            $st->execute([$cost, $customerId, $cost]);
            if ($st->rowCount() !== 1 && $cost > 0) {
                throw new UserError('You do not have enough points for that reward.');
            }

            $pdo->prepare(
                "INSERT INTO redemptions (customer_id, reward_id, points_spent, status)
                 VALUES (?, ?, ?, 'pending')"
            )->execute([$customerId, $rewardId, $cost]);

            return ['title' => (string) $reward['title'], 'cost' => $cost];
        });
    } catch (UserError $e) {
        flash('error', $e->getMessage());
        return;
    }

    flash('ok', sprintf(
        'Redeemed "%s" for %d points. It is pending; we will fulfil it soon.',
        $res['title'],
        $res['cost']
    ));
}

// ---------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    back();
}

$expectedToken = (string) ($_SESSION['csrf'] ?? '');
if ($expectedToken === '' || !hash_equals($expectedToken, post_str('csrf'))) {
    flash('error', 'Your page expired. Please try again.');
    back();
}

try {
    $pdo = db();

    switch (post_str('action')) {
        case 'lookup':
            do_lookup($pdo);
            break;
        case 'claim':
            do_claim($pdo);
            break;
        case 'redeem':
            do_redeem($pdo);
            break;
        case 'logout':
            unset($_SESSION['customer_id']);
            session_regenerate_id(true);
            break;
        default:
            flash('error', 'Unknown request.');
    }
} catch (Throwable $e) {
    error_log('claim.php: ' . $e->getMessage());
    flash('error', 'Something went wrong. Please try again.');
}

back();
