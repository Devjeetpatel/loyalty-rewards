# Manual Test Plan

Manual verification plan for the Factory Box Loyalty Rewards System. Run each test against a local or staging database and record **Pass** or **Fail** (with any notes) in the **Actual result** column.

- **Tester:** Devjeet Patel
- **Date:** 2026-12-01
- **Environment:** PHP 8+ (built-in server `localhost:8000`), MariaDB (InnoDB, `utf8mb4`) on CachyOS

---

## 1. Admin Setup, Batches & Rewards (`admin_login.php`, `admin.php`)

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| AD-1 | Admin login (happy path) | 1) Open `admin_login.php`.<br>2) Enter valid `ADMIN_USER` and plain password matching `ADMIN_PASS_HASH` in `.env`.<br>3) Click **Sign in**. | Redirects to `admin.php` showing summary cards, pending redemptions, batches, rewards, and failed attempts. | |
| AD-2 | Admin wrong-password throttle | 1) Sign out.<br>2) Submit a wrong password 5 times in a row on `admin_login.php`.<br>3) Try a 6th login attempt. | First 5 attempts show *"Incorrect username or password."* and log `ADMIN_LOGIN` in `failed_attempts`. The 6th attempt shows *"Too many failed attempts. Please wait a few minutes and try again."* | |
| AD-3 | Create a batch & download CSV | 1) Sign in to `admin.php`.<br>2) Under **Code batches**, enter Product: `Widget Box`, Points: `50`, Quantity: `5`, and click **Generate batch**.<br>3) Click **Download CSV for printing**. | Batch appears in the table with `Total: 5`, `Unused: 5`. Downloaded `batch-<id>-codes.csv` contains 5 unique 12-character uppercase codes (no `0, O, 1, I`) with columns `batch_id, code, product_name, points_per_box, status`. | |
| AD-4 | Add, restock, and toggle rewards | 1) Under **Rewards**, add `₹50 Cashback` (`50` points, stock `2`, Active checked).<br>2) Add `T-Shirt` (`200` points, stock `0`, Active checked).<br>3) Toggle a reward to **Inactive** and back to **Active**, and update stock with **Set**. | Both rewards appear in the table. Stock updates persist, and toggling status switches the badge between `Active` and `Inactive`. | |
| AD-5 | Revoke unused codes in a batch | 1) Claim 1 code from the batch in AD-3 (see CU-1).<br>2) In `admin.php`, click **Revoke unused** on that batch and confirm. | The 4 unused codes change to `Revoked: 4` and `Unused: 0`. The 1 already-redeemed code stays `Redeemed: 1` and the customer keeps their points. | |

---

## 2. Customer Check-in, Code Claiming & Fraud Controls (`index.php`, `claim.php`)

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| CU-1 | New customer claims a valid code | 1) Open `index.php`.<br>2) Enter 10-digit phone `9876500001`, name `Test User`, and an unused 12-char code from the CSV (try lowercase with dashes to test normalization).<br>3) Click **Claim points**. | Redirects back with green message `"+50 points added for Widget Box!"`. Balance card shows `50 points` and the code appears under **Recent boxes you've claimed**. | |
| CU-2 | Returning customer lookup | 1) Click **Not you?** to sign out.<br>2) Under **Already collecting points?**, enter `9876500001` and click **Check my balance**. | Signs the customer back in and displays their `50 points` balance, recent claimed boxes, and available rewards. | |
| CU-3 | Re-claiming an already-used code (same customer) | 1) While signed in as `9876500001`, submit the exact same code claimed in CU-1 again. | Shows blue info message *"You already claimed this code, so your points were added earlier."* Points do not increase, and no row is added to `failed_attempts`. | |
| CU-4 | Re-claiming an already-used code (different customer) | 1) Sign out.<br>2) Enter a different phone `9876500002`, name `Other User`, and the code already claimed in CU-1.<br>3) Click **Claim points**. | Shows generic red error *"That code is invalid or has already been used."* No customer row is created for `9876500002`, and 1 row is logged in `failed_attempts`. | |
| CU-5 | Invalid & revoked code rejection | 1) Enter `9876500001` and a fake code `INVALID12345`.<br>2) Repeat using a revoked code from AD-5. | Both show the same generic error *"That code is invalid or has already been used."* Both attempts are logged in `failed_attempts`. | |
| CU-6 | Trigger per-IP rate limit | 1) Submit invalid codes repeatedly from the same browser until 10 failed attempts are logged within 15 minutes.<br>2) Try submitting a valid unused code on the 11th attempt. | The 11th attempt is blocked immediately with *"Too many incorrect codes. Please wait a few minutes and try again."* even though the code is valid. | |

---

## 3. Reward Redemption & Owner Fulfillment

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| RD-1 | Redeem reward (enough points) | 1) As `9876500001` (with `50` points), click **Redeem** on `₹50 Cashback` (`50` points, stock `2`) and confirm. | Balance drops to `0 points`, reward stock drops to `1`, and `₹50 Cashback` appears under **Your redemptions** with a `Pending` badge. | |
| RD-2 | Reward with not enough points / out of stock | 1) Check the Rewards list on `index.php` for `T-Shirt` (`200` points, stock `0`) and `₹50 Cashback` (`50` points, balance `0`). | `T-Shirt` shows `Out of stock` (no Redeem button). `₹50 Cashback` shows `Need 50 more` (no Redeem button). | |
| RD-3 | Mark redemption fulfilled | 1) Open `admin.php` and locate the pending redemption from RD-1.<br>2) Click **Mark fulfilled** and confirm.<br>3) Refresh `index.php`. | Redemption disappears from **Pending redemptions** on `admin.php`, `fulfilled_at` is set in the database, and the badge on `index.php` changes to `Fulfilled`. | |
| RD-4 | Fraud monitoring table on `admin.php` | 1) After running CU-4, CU-5, and CU-6, open `admin.php` and scroll to **Failed attempts by IP (last 24 hours)**. | Local IP appears with accurate counts for `Total`, `Code tries`, `Different codes`, `Admin-login fails`, and `Last 15 min`, plus a `Rate-limited` badge if `>= 10` recent failures. | |