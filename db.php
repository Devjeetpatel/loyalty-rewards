<?php
declare(strict_types=1);

/**
 * db.php — .env loader + shared PDO connection.
 * Requires PHP 8.0+ with the pdo_mysql extension.
 *
 * Usage:
 *   require __DIR__ . '/db.php';
 *   $pdo = db();
 *   $stmt = $pdo->prepare('SELECT * FROM customers WHERE phone = ?');
 *   $stmt->execute([$phone]);
 *
 * Keep .env OUTSIDE the web root if you can. If you can't, block
 * access to it in your web server config. Point ENV_PATH at it
 * (real environment variable) to load it from a custom location.
 */

/**
 * Load KEY=VALUE pairs from a .env file into $_ENV / putenv().
 * Real environment variables always win over the file.
 */
function load_env(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = ltrim(substr($line, 7));
        }

        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }

        $key   = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }

        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            // Quoted value: take everything up to the closing quote.
            $quote = $value[0];
            $end   = strrpos($value, $quote);
            $value = ($end !== false && $end > 0)
                ? substr($value, 1, $end - 1)
                : substr($value, 1);
            if ($quote === '"') {
                $value = str_replace(['\\n', '\\"'], ["\n", '"'], $value);
            }
        } else {
            // Unquoted value: strip trailing " # comment".
            $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
        }

        // Don't override variables already set by the real environment.
        if (getenv($key) !== false || isset($_ENV[$key])) {
            continue;
        }

        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}

/** Read a config value from the environment. */
function env(string $key, ?string $default = null): ?string
{
    $value = $_ENV[$key] ?? getenv($key);
    return ($value === false || $value === null) ? $default : (string) $value;
}

// Load once, when this file is first included.
load_env(getenv('ENV_PATH') ?: __DIR__ . '/.env');

/**
 * Shared PDO connection (created on first call, reused after).
 *
 * @throws RuntimeException with a generic message on failure, so
 *         credentials never leak into error pages. Details go to error_log.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = env('DB_HOST', '127.0.0.1');
    $port = env('DB_PORT', '3306');
    $name = env('DB_NAME');
    $user = env('DB_USER');
    $pass = env('DB_PASS', '');
    $tz   = env('DB_TIMEZONE', '+00:00');

    if ($name === null || $name === '' || $user === null || $user === '') {
        error_log('db.php: DB_NAME and DB_USER must be set (check your .env).');
        throw new RuntimeException('Database is not configured.');
    }

    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // real prepared statements
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Keep every session in one timezone so created_at / redeemed_at
        // values are consistent. Default is UTC.
        if (preg_match('/^[+-](0\d|1[0-4]):[0-5]\d$/', $tz) === 1) {
            $pdo->exec("SET time_zone = '{$tz}'");
        }
    } catch (PDOException $e) {
        // Log the cause, but don't chain $e: its trace can contain the DSN/password.
        error_log('db.php: connection failed: ' . $e->getMessage());
        $pdo = null;
        throw new RuntimeException('Database connection failed.');
    }

    return $pdo;
}
