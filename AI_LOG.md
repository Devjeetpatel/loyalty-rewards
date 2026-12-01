# AI Interaction Log

This log documents the key prompts used to design and build the Factory Box Loyalty Rewards System, along with the real bugs and issues I caught during local testing and how I fixed them.

---

## Key Prompts & Iterations

### 1. Database Schema & PDO Connection (`schema.sql`, `db.php`, `.env.example`)
**Prompt:**
> build the mysql schema (schema.sql), db.php (pdo + .env loader), and .env.example for a factory box loyalty rewards system. tables needed: customers (phone as unique key, name, points), batches (product_name, points_per_box, created_at), box_codes (unique random code, batch_id, status unused/redeemed/revoked, redeemed_by, redeemed_at), rewards (title, points_required, stock, is_active), redemptions (customer_id, reward_id, status pending/fulfilled, created_at), and failed_attempts (ip, code_tried, created_at) for fraud monitoring.

**Outcome:** Generated the 6-table schema with `points_spent` snapshots, `CHECK` constraints, and `RESTRICT` foreign keys, plus a zero-dependency `.env` loader and PDO singleton in `db.php`.

---

### 2. Customer Portal & Atomic Claiming (`index.php`, `claim.php`)
**Prompt:**
> now build the customer side (index.php and claim.php) using my db.php and schema.sql. customers enter their 10-digit phone number (and name if new) plus a box code to earn points. also show their current points balance, recent claimed codes, and let them redeem available rewards from the rewards table. make sure a box code can only be claimed once even if two requests hit at the same time, and log any invalid or already-used code tries into failed_attempts with basic rate limiting per IP.

**Outcome:** Built `index.php` and `claim.php` using Post/Redirect/Get, CSRF tokens, atomic `UPDATE box_codes ... WHERE status = 'unused'` inside a transaction with deadlock retries, `FOR UPDATE` row locks for reward redemptions, and per-IP rate limiting via `failed_attempts`.

---

### 3. Factory Owner Dashboard (`admin_login.php`, `admin.php`)
**Prompt:**
> now build the factory owner dashboard (admin_login.php and admin.php) using my db.php and schema.sql. protect it with a simple login using ADMIN_USER and ADMIN_PASS_HASH from .env (update .env.example too). inside admin.php let the owner: view summary stats, create a new batch which generates random 12-char uppercase codes using random_bytes() and lets them download the batch as a CSV for printing on boxes, revoke an entire batch, add or toggle rewards, view pending customer redemptions and mark them as fulfilled, and view the recent failed_attempts log grouped by IP to spot brute-force fraud.

**Outcome:** Built `admin_login.php` (timing-safe comparison, 5-attempt throttle, separate `ADMINSESS` cookie) and `admin.php` (32-symbol unambiguous code alphabet, UTF-8 BOM CSV export with formula-injection protection, batch revocation, stock updates, and 24-hour IP fraud table).

---

### 4. Architecture & Design Assumptions (`ASSUMPTIONS.md`, `ARCHITECTURE.md`)
**Prompt:**
> write ASSUMPTIONS.md and ARCHITECTURE.md based on the code we built. in ASSUMPTIONS.md cover: how customers prove they bought a box, why we used a 10-digit phone number without OTP, how fraud and code reuse are prevented, and how the factory owner manages rewards and fulfillments. in ARCHITECTURE.md explain why we chose plain PHP 8 + MariaDB/MySQL, list all 6 tables and key columns/constraints, explain the files, and include a Mermaid diagram showing the flow from batch creation to customer claim and reward fulfillment.

**Outcome:** Generated both architecture and assumptions documents with ER and flow Mermaid diagrams and security trade-off tables.

---

## Mistakes Caught & Fixed During Testing

### Catch #1 — `schema.sql` Failed to Import on MariaDB (`ERROR 1901`)
- **What the AI got wrong:** The AI wrote a `CHECK` constraint (`chk_box_codes_redeemed`) referencing `redeemed_by` on the same table where `redeemed_by` had a foreign key with `ON UPDATE CASCADE`. Because the AI could not run MariaDB in its sandbox, it assumed this was valid.
- **How I noticed:** When importing `schema.sql` locally (`mariadb -u dev -pdev123 < schema.sql`), MariaDB aborted halfway with:
  `ERROR 1901 (HY000) at line 51: Function or expression 'redeemed_by' cannot be used in the CHECK clause of chk_box_codes_redeemed`.
  Running `SHOW TABLES;` showed only `batches` and `customers` had been created, leaving `box_codes`, `rewards`, `redemptions`, and `failed_attempts` missing.
- **How I fixed it:** Since auto-increment primary keys (`batches.id`, `customers.id`) never change, `ON UPDATE CASCADE` is unnecessary. I removed `ON UPDATE CASCADE` from the foreign keys in `schema.sql` (`sed -i 's/ ON UPDATE CASCADE//g' schema.sql`), re-imported the schema, and verified all 6 tables were created with `SHOW TABLES;`.

### Catch #2 — Admin Login Failure Due to `.env` First-Value-Wins Behavior & Missing `failed_attempts` Table
- **What went wrong:** After setting up `admin_login.php`, signing in with valid credentials kept failing with a generic error.
- **How I noticed:** I debugged directly from the CLI using `php -r` to inspect `env('DB_USER')` and `password_verify(...)`, and ran a query against `failed_attempts` in MariaDB. That exposed two stacked issues:
  1. `db.php`'s `.env` parser intentionally skips keys that were already defined earlier in the file, so duplicate placeholder lines left at the top of `.env` (`DB_USER=loyalty_app`, `ADMIN_PASS_HASH='PASTE_YOUR_HASH_HERE'`) were silently overriding the real values at the bottom.
  2. Because `schema.sql` had aborted before creating `failed_attempts` (Catch #1), `login_throttled()` in `admin_login.php` threw `ERROR 1146: Table 'loyalty_rewards.failed_attempts' doesn't exist`, which was caught and masked as a generic error.
- **How I fixed it:** Deduplicated `.env` so each key appears once, verified `password_verify()` returned `bool(true)` via CLI, and re-imported the fixed `schema.sql`. Admin login then worked immediately.