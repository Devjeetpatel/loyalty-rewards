# Links 

 Live URL - https://jeetp.site.je/index.php
 ADMIN login - https://jeetp.site.je/admin.php





# Factory Box Loyalty Rewards System

A web application for a physical-goods factory to run a box-based customer loyalty program. Customers prove they purchased a product by entering a unique 12-character code printed inside each box, accumulate points under their mobile number, and redeem rewards. The factory owner manages code batches, CSV exports for printing, reward inventory, pending fulfillments, and brute-force fraud monitoring from a protected dashboard.

## Features

- **Customer Portal (`index.php`, `claim.php`):**
  - 10-digit mobile number identification with returning-customer balance lookup.
  - Forgiving code entry (strips spaces/dashes and uppercases automatically) backed by strict server-side validation.
  - Atomic single-use code redemption inside a database transaction (`UPDATE ... WHERE code = ? AND status = 'unused'`) to prevent race-condition double claims.
  - Row-locked (`FOR UPDATE`) reward redemption that prevents negative points or negative stock.
  - Per-IP rate limiting (default: 10 failed tries per 15 minutes) with generic error messages so attackers cannot probe valid codes.
- **Factory Owner Dashboard (`admin_login.php`, `admin.php`):**
  - Separate admin session (`ADMINSESS`, `SameSite=Strict`, 30-minute idle timeout) authenticated against `ADMIN_USER` and `ADMIN_PASS_HASH` in `.env`, with login throttling (5 fails / 15 min).
  - Batch generator using `random_bytes()` and a 32-character unambiguous alphabet (`A–Z`, `2–9`, excluding `0, O, 1, I`) with instant UTF-8 CSV download for box printing.
  - One-click batch revocation (marks remaining `unused` codes as `revoked` without affecting already-redeemed points).
  - Reward management (add rewards, update stock, toggle active/inactive) and pending redemption fulfillment queue.
  - 24-hour IP-grouped `failed_attempts` fraud log highlighting rate-limited IPs.

## Tech Stack

- **Backend:** PHP 8.0+ (PDO, `mbstring`, zero frameworks or Composer dependencies)
- **Database:** MySQL 8.0+ / MariaDB 10.5+ (InnoDB, `utf8mb4`)
- **Frontend:** Plain HTML, CSS, and vanilla JavaScript with strict Content-Security-Policy (CSP) nonces and CSRF tokens

## Project Structure

- `schema.sql` — Database and table definitions (`customers`, `batches`, `box_codes`, `rewards`, `redemptions`, `failed_attempts`)
- `db.php` — Built-in `.env` loader and shared PDO connection helper
- `.env.example` — Environment configuration template (placeholders only)
- `index.php` — Customer portal (claim form, balance lookup, rewards list, history)
- `claim.php` — POST-only handler for customer actions with transactions and rate limiting
- `admin_login.php` — Throttled login page for the factory owner
- `admin.php` — Factory owner dashboard and CSV batch exporter
- `ASSUMPTIONS.md` — Design decisions, trade-offs, and fraud-prevention rationale
- `ARCHITECTURE.md` — Stack choice, data model, ER/flow diagrams, and request lifecycle
- `TESTS.md` — Manual test plan and verification results
- `AI_LOG.md` — Key AI prompts, issues caught during testing, and fixes applied

## Setup & Run Instructions

### 1. Clone the repository
```bash
git clone https://github.com/Devjeetpatel/loyalty-rewards.git
cd loyalty-rewards
```

### 2. Configure `.env`
Copy the template and generate a password hash for the owner account:
```bash
cp .env.example .env
php -r 'echo password_hash("your-strong-password", PASSWORD_DEFAULT), PHP_EOL;'
```
Edit `.env` with your database credentials and paste the generated hash inside **single quotes** (required because bcrypt hashes contain `$` characters):
```ini
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=loyalty_rewards
DB_USER=your_db_user
DB_PASS=your_db_password
DB_TIMEZONE=+05:30

RATE_LIMIT_MAX=10
RATE_LIMIT_WINDOW_MINUTES=15
APP_TIMEZONE=Asia/Kolkata

ADMIN_USER=owner
ADMIN_PASS_HASH='$2y$12$...'
```

### 3. Import the database schema
```bash
mariadb -u your_db_user -p < schema.sql
```
*(Or import `schema.sql` via phpMyAdmin.)*

### 4. Start the local PHP server
```bash
php -S localhost:8000
```

### 5. Open the application
- **Customer Portal:** `http://localhost:8000/index.php`
- **Factory Owner Dashboard:** `http://localhost:8000/admin_login.php`