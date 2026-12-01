# Architecture

A small server-rendered web app that lets customers turn codes printed on factory boxes into reward points, and lets the factory owner create code batches, manage rewards and hand over rewards.

See `ASSUMPTIONS.md` for the reasoning behind the security and fraud decisions.

> **Status:** written and reviewed, but not yet run against a live database. Test the concurrent-claim path before launch.

---

## 1. Overview

```
 Browser (customer)  ──►  index.php  ──► claim.php (POST) ──┐
                                                            ├──►  db.php (PDO)  ──►  MySQL / MariaDB
 Browser (owner)     ──►  admin_login.php ──► admin.php ────┘
```

- **Customer side:** `index.php` shows the page; every action is a POST to `claim.php`, which ends in a redirect back to `index.php` (Post/Redirect/Get).
- **Owner side:** `admin_login.php` signs the owner in; `admin.php` is both the dashboard and the handler for its own POST actions.
- **Database:** six InnoDB tables; all correctness guarantees (one claim per code, no negative stock or points) come from transactions, row locks and constraints, not from application-side checks alone.
- **Configuration:** a `.env` file, read by a small loader in `db.php`.

---

## 2. Why plain PHP 8 and MariaDB/MySQL

| Reason | Detail |
|---|---|
| **Runs almost anywhere** | PHP + MySQL/MariaDB is available on nearly every shared host and VPS. There is nothing to compile, no Node or container runtime, no queue or cache service. |
| **No framework, no Composer dependencies** | The whole app is five PHP files plus a schema. Nothing to keep patched except PHP and the database, and every request path can be read top to bottom. |
| **The database does the hard part** | The key requirement (a code can be claimed once, even by simultaneous requests) needs real transactions and row locking. InnoDB provides that directly: conditional `UPDATE`, `SELECT … FOR UPDATE`, unique indexes, foreign keys and `CHECK` constraints. |
| **PDO with real prepared statements** | `ATTR_EMULATE_PREPARES` is off, so SQL and values are sent separately. All queries are parameterised, which removes SQL injection as a class of bug. |
| **Server-rendered HTML** | Works on low-end phones and slow connections, needs almost no JavaScript (only confirmation prompts and disabling buttons after submit), and has no API surface to secure separately. |
| **MariaDB and MySQL are interchangeable here** | The schema and queries use features common to both (see requirements below). |

### Trade-offs of this choice

- No router or templating engine: small helpers (`e()`, `fmt_dt()`, session set-up) are repeated across files instead of shared.
- No automated tests and no migration tool: `schema.sql` creates tables if missing but is not an upgrade path.
- Sessions use PHP's default file storage, which suits a single server; multiple servers would need shared session storage.

### Requirements

- **PHP 8.0+** with `pdo_mysql` and `mbstring`
- **MySQL 8.0.16+** or **MariaDB 10.2+** (older versions work but silently ignore the `CHECK` constraint)
- HTTPS in production

---

## 3. Data model

```mermaid
erDiagram
    CUSTOMERS ||--o{ BOX_CODES : "redeemed_by"
    BATCHES ||--|{ BOX_CODES : "batch_id"
    CUSTOMERS ||--o{ REDEMPTIONS : "customer_id"
    REWARDS ||--o{ REDEMPTIONS : "reward_id"

    CUSTOMERS {
        bigint id PK
        varchar phone UK
        varchar name
        int points
    }
    BATCHES {
        bigint id PK
        varchar product_name
        int points_per_box
        timestamp created_at
    }
    BOX_CODES {
        bigint id PK
        varchar code UK
        bigint batch_id FK
        enum status
        bigint redeemed_by FK
        datetime redeemed_at
    }
    REWARDS {
        bigint id PK
        varchar title
        int points_required
        int stock
        tinyint is_active
    }
    REDEMPTIONS {
        bigint id PK
        bigint customer_id FK
        bigint reward_id FK
        int points_spent
        enum status
        timestamp created_at
        datetime fulfilled_at
    }
    FAILED_ATTEMPTS {
        bigint id PK
        varchar ip
        varchar code_tried
        timestamp created_at
    }
```

All tables are InnoDB, `utf8mb4_unicode_ci`, in the database `loyalty_rewards`. Every `id` is `BIGINT UNSIGNED AUTO_INCREMENT`. All foreign keys use `ON DELETE RESTRICT ON UPDATE CASCADE`, so records with history can't be deleted by accident.

### `customers`

| Column | Notes |
|---|---|
| `phone` `VARCHAR(20)` | **Unique** (`uq_customers_phone`). Stored as the 10 digits the customer typed. This is the account identity. |
| `name` `VARCHAR(100)` | Set at first claim. |
| `points` `INT UNSIGNED` | Current balance, default 0. Only changed inside transactions. |
| `created_at`, `updated_at` | `updated_at` refreshes automatically. |

### `batches`

| Column | Notes |
|---|---|
| `product_name` `VARCHAR(150)` | Shown to customers when a code is claimed. |
| `points_per_box` `INT UNSIGNED` | Points every code in the batch is worth. |
| `created_at` | Indexed, used for ordering. |

### `box_codes`

| Column | Notes |
|---|---|
| `code` `VARCHAR(32)` | **Unique** (`uq_box_codes_code`), `ascii_bin` collation so matching is exact and case-sensitive. Real codes are 12 characters. |
| `batch_id` | FK to `batches`. |
| `status` | `ENUM('unused','redeemed','revoked')`, default `unused`. |
| `redeemed_by` | FK to `customers`, `NULL` until claimed. |
| `redeemed_at` | `DATETIME`, `NULL` until claimed. |

Indexes: `(batch_id, status)` for per-batch counts and revocation, `redeemed_by` for a customer's claim history.
Constraint: `chk_box_codes_redeemed` requires `redeemed_by` and `redeemed_at` to be set **if and only if** `status = 'redeemed'`.

### `rewards`

| Column | Notes |
|---|---|
| `title` `VARCHAR(150)` | |
| `points_required` `INT UNSIGNED` | Current price in points. |
| `stock` `INT UNSIGNED` | Units left; decremented on redemption. |
| `is_active` `TINYINT(1)` | Default 1. Inactive rewards are hidden from customers. |

Index: `(is_active, points_required)` for the customer reward list.

### `redemptions`

| Column | Notes |
|---|---|
| `customer_id`, `reward_id` | FKs. |
| `points_spent` `INT UNSIGNED` | Price **at the time of redemption**, so later price changes don't rewrite history. |
| `status` | `ENUM('pending','fulfilled')`, default `pending`. |
| `created_at` / `fulfilled_at` | When requested / when the owner handed it over. |

Indexes: `(customer_id, created_at)`, `reward_id`, `(status, created_at)` for the owner's pending list.

### `failed_attempts`

| Column | Notes |
|---|---|
| `ip` `VARCHAR(45)` | Fits IPv6. |
| `code_tried` `VARCHAR(64)` | What was typed, truncated and cleaned. For failed admin logins this holds the marker `ADMIN_LOGIN` instead. |
| `created_at` | |

Indexes: `(ip, created_at)` for rate-limit lookups, `created_at` for the 24-hour dashboard. **No foreign keys**, so the log is independent of every other table.

---

## 4. The files

```
schema.sql        database schema
.env.example      configuration template (copy to .env)
db.php            .env loader + shared PDO connection
index.php         customer page (read-only, GET)
claim.php         customer actions (POST only)
admin_login.php   owner sign-in
admin.php         owner dashboard + its actions
```

### `db.php`

- `load_env($path)` reads `KEY=VALUE` lines into `$_ENV` / `putenv()`. It supports comments, `export`, single and double quotes. **Real environment variables always win** over the file. The path defaults to `.env` next to `db.php`, or the `ENV_PATH` environment variable.
- `env($key, $default)` reads a setting.
- `db()` returns one shared PDO connection per request: `utf8mb4`, exceptions on error, associative fetches, real prepared statements. It sets the session time zone from `DB_TIMEZONE` (validated as an offset like `+05:30`).
- On failure it logs the real error with `error_log()` and throws a **generic** exception, so credentials never reach a browser.

### `index.php` (customer page)

- Starts the session (`HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS), creates a CSRF token, and sends a Content-Security-Policy with a per-request nonce.
- Shows: one-time messages, the balance card (name, masked phone, points), the **claim form** (phone, name for new customers, box code), a **"check my balance"** form, the **rewards** list, the customer's **last 10 claimed boxes** and **last 5 redemptions**.
- Reward buttons are enabled only when the customer has enough points and the reward is in stock; otherwise it shows "Need N more", "Out of stock" or "Enter your number to redeem".
- Performs no writes. Every form posts to `claim.php`.

### `claim.php` (customer actions)

POST only, CSRF-checked, always ends with a `303` redirect to `index.php`. The `action` field selects:

| Action | What it does |
|---|---|
| `lookup` | Finds the customer by phone and signs the session in as them. |
| `claim` | Validates input, checks the per-IP rate limit, pre-checks the code, then runs the claim transaction (see section 5). |
| `redeem` | Transaction: lock customer, lock reward, check active / stock / points, guarded stock and points updates, insert a `pending` redemption with `points_spent`. |
| `logout` | Clears the customer from the session. |

Helpers worth knowing: `normalize_phone()` (exactly 10 digits), `normalize_code()` (strip spaces and dashes, uppercase, `^[A-Z0-9]{8,32}$`), `is_rate_limited()`, `log_failed_attempt()`, `run_tx()` (transaction with deadlock retry), `sign_in()` (regenerates the session ID).

### `admin_login.php`

- Reads `ADMIN_USER` and `ADMIN_PASS_HASH` from `.env`. If either is missing, login stays disabled and says so.
- Checks the username with `hash_equals()` and the password with `password_verify()`; both always run.
- Throttles by IP (5 failures per 15 minutes, counted in `failed_attempts` under the `ADMIN_LOGIN` marker) and adds a small delay on each failure.
- On success: new session ID, session `admin = true`, fresh CSRF token, redirect to `admin.php`.
- Uses its own session cookie name (`ADMINSESS`, `SameSite=Strict`) so it never mixes with customer sessions.

### `admin.php`

Requires a valid admin session (30-minute sliding idle timeout), else redirects to `admin_login.php`.

- **`GET`:** the dashboard: summary cards, pending redemptions, batches (create form + recent 25 with unused / redeemed / revoked counts), rewards, failed attempts by IP (last 24 hours, top 25).
- **`GET ?download=<id>`:** streams a batch's codes as CSV (`batch_id, code, product_name, points_per_box, status`) with a UTF-8 BOM, and neutralises spreadsheet-formula text in the product name.
- **`POST` actions:** `create_batch`, `revoke_batch`, `add_reward`, `set_reward_active`, `set_reward_stock`, `fulfill`, `logout`.
- **Code generation:** `generate_code()` takes 12 bytes from `random_bytes()` and maps each with `byte & 31` onto the 32-symbol alphabet `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (uniform, no modulo bias). `create_batch()` inserts the batch and its codes in **one transaction**, in chunks of 500, with a no-op `ON DUPLICATE KEY UPDATE` so any colliding code is skipped and replaced. A one-time form token prevents double-submits.

---

## 5. End-to-end flow

From batch creation to customer claim to reward fulfilment:

```mermaid
flowchart TD
    subgraph OWNER["Factory owner (admin_login.php, admin.php)"]
        A["Sign in"] --> B["Create batch: product, points per box, quantity"]
        B --> C["Generate random 12-char codes, stored as unused in box_codes"]
        C --> D["Download CSV and send to the printer"]
        R["Revoke batch: unused becomes revoked"]
    end

    D --> E["Codes printed on boxes and sold"]

    subgraph CUSTOMER["Customer (index.php, claim.php)"]
        E --> F["Enter phone, name if new, and box code"]
        F --> G{"IP over the rate limit?"}
        G -->|"yes"| H["Blocked for a few minutes, nothing logged"]
        G -->|"no"| I{"Code format valid and status unused?"}
        I -->|"no"| J["Log to failed_attempts, show generic error"]
        I -->|"yes"| K["Transaction: create or lock customer, then UPDATE box_codes WHERE status = unused"]
        K --> L{"Exactly 1 row updated?"}
        L -->|"no, lost the race"| J
        L -->|"yes"| M["Add points_per_box to customer and commit"]
        M --> N["Customer sees new balance and claim history"]
        N --> O["Redeem a reward: lock customer and reward, deduct points, decrement stock"]
        O --> P["Redemption saved as pending, points_spent recorded"]
    end

    R -.->|"revoked codes fail the unused check"| I

    subgraph FULFIL["Fulfilment (admin.php)"]
        P --> Q["Owner sees it under Pending redemptions"]
        Q --> S["Owner hands over the reward and checks the customer"]
        S --> T["Mark fulfilled: status fulfilled, fulfilled_at set"]
    end

    T -.->|"customer sees Fulfilled"| N
    J -.->|"visible as failures per IP"| Q
```

### The claim transaction in detail

This is the part that must be correct under concurrency (`do_claim()` in `claim.php`):

1. `INSERT INTO customers … ON DUPLICATE KEY UPDATE phone = phone`: create the customer if new, otherwise do nothing.
2. `SELECT id FROM customers WHERE phone = ? FOR UPDATE`: lock the customer row.
3. `UPDATE box_codes SET status='redeemed', redeemed_by=?, redeemed_at=NOW() WHERE code=? AND status='unused'`: the single atomic claim. MySQL row-locks the code row, so of two simultaneous requests exactly one sees `1` affected row.
4. If affected rows ≠ 1: roll back (the new customer row, if any, disappears too) and treat it as a failed attempt, unless the same customer already owns the code.
5. Read `points_per_box` via a join to `batches`, then `UPDATE customers SET points = points + ?`.
6. Commit. On a deadlock (`40001`) the whole transaction is retried, up to 3 attempts.

Lock order is always **customer, then code** (claim) and **customer, then reward** (redeem), so the two operations cannot deadlock each other.

---

## 6. Configuration (`.env`)

| Variable | Default | Purpose |
|---|---|---|
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | Database server |
| `DB_NAME`, `DB_USER`, `DB_PASS` | none (name and user required) | Database credentials |
| `DB_TIMEZONE` | `+00:00` | Offset applied to each DB session; all stored times use it |
| `APP_TIMEZONE` | `Asia/Kolkata` | Time zone used to display dates to people |
| `RATE_LIMIT_MAX` | `10` | Failed code tries allowed per IP inside the window |
| `RATE_LIMIT_WINDOW_MINUTES` | `15` | Length of that window |
| `ADMIN_USER` | none | Owner username (login disabled if empty) |
| `ADMIN_PASS_HASH` | none | `password_hash()` output; keep the single quotes in `.env` because it contains `$` |
| `ENV_PATH` | `.env` beside `db.php` | Load settings from another location (set as a real environment variable) |

---

## 7. Setup in short

1. Create the database objects: `mysql -u root -p < schema.sql`
2. Create a limited database user with `SELECT, INSERT, UPDATE` on `loyalty_rewards.*`. The app never deletes rows or alters tables.
3. `cp .env.example .env` and fill in the database settings.
4. Generate the admin hash: `php -r 'echo password_hash(readline("Password: "), PASSWORD_DEFAULT), PHP_EOL;'` and put it in `ADMIN_PASS_HASH`.
5. Upload the PHP files, keep `.env` outside the web root (or block it), and serve over HTTPS.
6. Sign in at `/admin_login.php`, add a reward, create a small test batch, and claim one code from `index.php`.

---

## 8. Known limitations and natural extensions

- **Identity without OTP:** anyone who knows a phone number can act as that customer; add OTP or a PIN (single integration point: `sign_in()`). See `ASSUMPTIONS.md`.
- **Admin gaps:** no multi-user admin, no audit log, no UI to cancel or refund a redemption, edit a reward's title or price, or un-revoke a batch.
- **`failed_attempts` retention:** rows are never purged; schedule a clean-up job.
- **Shared code:** session set-up, `e()`, `fmt_dt()` and `client_ip()` are duplicated across files; a small `lib.php` would remove that when the app grows.
- **No automated tests:** a first target would be a script that fires two simultaneous claims of the same code and asserts exactly one succeeds.
- **Single-server assumptions:** file-based sessions and `REMOTE_ADDR`-based rate limiting.
