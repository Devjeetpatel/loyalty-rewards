# Assumptions and Design Decisions

This document records what the Box Loyalty Rewards System **assumes**, why each decision was made, and where the trade-offs are. It describes the code as built: `schema.sql`, `db.php`, `index.php`, `claim.php`, `admin_login.php`, `admin.php`. See `ARCHITECTURE.md` for how the pieces fit together.

> **Status:** the code has been written and reviewed but has not yet been run against a live MySQL/MariaDB database. Run through the checklist in [section 6](#6-hardening-checklist-before-going-live) and test the concurrent-claim behaviour before real boxes are printed.

---

## 1. How a customer proves they bought a box

**Assumption:** a box code is a *bearer token*. Whoever enters an unused code first gets the points. The system proves that someone had access to a printed code, not that a particular person paid for the box.

### The codes

- Each box gets one unique code, **12 characters** long.
- Characters come from a 32-symbol alphabet: `A–Z` and `2–9`, **excluding `0`, `O`, `1` and `I`**, so a printed code cannot be misread as another character.
- Codes are generated with PHP's `random_bytes()` (a cryptographically secure source). Because the alphabet has exactly 32 symbols, `byte & 31` maps every random byte to a symbol with **no modulo bias**.
- The code space is 32¹² = 2⁶⁰ ≈ 1.15 × 10¹⁸ possible codes. It is not a sequence and cannot be predicted from earlier codes.
- Uniqueness is enforced by the database (`UNIQUE` index on `box_codes.code`). If a freshly generated code ever collides with an existing one, it is silently replaced by a new random code, so a batch always contains exactly the quantity requested.
- `box_codes.code` is stored as case-sensitive ASCII (`ascii_bin`). Customers may type lowercase letters, spaces or dashes; `claim.php` normalises the input (strips whitespace and `-`, uppercases) before comparing. Codes are therefore stored **uppercase with no separators**.

### How guessing is made impractical

With 1,000,000 unused codes outstanding, one random guess succeeds with probability about 1 in 1.15 trillion. At the default rate limit (10 failures per 15 minutes, about 40 per hour per IP), a single IP would need over three million years on average to hit one valid code. Even 10,000 IPs working together would need roughly 300 years. Rate limiting (section 3) is what keeps those numbers true.

### From factory to box

1. The owner creates a batch in `admin.php` (product name, points per box, quantity). The codes are stored as `unused`.
2. The owner downloads the batch as CSV (`batch_id, code, product_name, points_per_box, status`) and gives it to the printer.
3. Codes are printed on the boxes. Customers type the code into `index.php` to earn the batch's `points_per_box`.

### Operational assumptions about the codes

- **The CSV is as sensitive as cash.** Anyone holding it can claim every code in it. Send it only to the printer, delete copies afterwards, and use *Revoke unused* on that batch if it leaks.
- **Print the code where it can't be read in a shop** (inside the carton, under a scratch panel, or on the inner pack). Otherwise someone could photograph codes from boxes they haven't bought. This is a printing decision the software cannot enforce.
- **Points per box are fixed per batch.** Different products or promotions use different batches.
- **Codes never expire.** A code stays claimable until it is claimed or revoked.

---

## 2. Why a 10-digit phone number and no OTP

### What the system does

- A customer is identified by a **10-digit phone number**, stored exactly as 10 digits (non-digits are stripped; anything that isn't exactly 10 digits is rejected). `customers.phone` has a `UNIQUE` index, so one number is one account.
- A new customer also gives a **name** (at least 2 characters) the first time they claim a code. The name is ignored for existing customers.
- Entering a phone number on `index.php` (via "Check my balance", or by claiming a code) signs that browser session in as that customer. No password, PIN or SMS code is involved.

### Rationale

- **Lowest possible friction.** A shopper with a box in hand can claim points in one short form, with no app, password or waiting for an SMS.
- **No SMS/WhatsApp gateway.** No per-message cost, no provider account or approval process, and no extra service that can fail.
- **The code, not the phone, is the real proof of purchase.** The phone number is an account label that groups points together; it is not the credential that protects the points' source.
- The number is also how the owner reaches a customer when a reward is ready for collection.

### Security trade-offs (please read)

Because the phone number is not verified, **anyone who knows or guesses a customer's number can act as that customer**:

| Risk | What an attacker can do | Impact today |
|---|---|---|
| **View account** | Enter the victim's number to see their name, masked number (`******1234`), points balance, last 10 claimed codes and last 5 redemptions. | Privacy leak (name and activity) |
| **Spend points** | Press *Redeem* on a reward the victim has enough points for. | Victim loses points; a pending redemption is created in the victim's name |
| **Squat a number** | Register someone else's number first, under any name, then collect points on it. | The real owner finds the account already exists under a different name |
| **Enumerate customers** | Try numbers in "Check my balance"; the message differs for registered and unregistered numbers. | Reveals who is a customer. Lookups are **not** rate limited today |

### Mitigations that exist

- Rewards are **not delivered automatically**. Every redemption is `pending` until the owner hands the reward over and marks it fulfilled in `admin.php`, so the owner can check the person's identity or phone at handover. This is the main protection and it relies on the owner actually doing that check.
- Points can only be earned with real codes, so an attacker cannot mint points for a victim, only use or waste what exists.
- Redemption asks for confirmation in the browser and is protected by a CSRF token.

### Recommended next step

Before the programme grows or rewards become valuable, add **OTP verification** (SMS or WhatsApp) at sign-in, or at least a **PIN** chosen at first claim. The code is structured so this is a contained change: `sign_in()` in `claim.php` is the single place a session becomes "customer X". Also add per-IP and per-phone throttling to the lookup and redeem actions.

### Phone-format assumption

The system assumes domestic 10-digit mobile numbers. International numbers (country codes, other lengths) are rejected. Supporting them would mean changing `normalize_phone()` in `claim.php`, the input pattern in `index.php`, and storing numbers in a normalised format such as E.164.

---

## 3. How fraud and code reuse are prevented

Several independent layers; each covers a gap the others leave.

### Layer 1: a code can only be claimed once (even simultaneously)

The claim is a **single conditional UPDATE inside a transaction**:

```sql
UPDATE box_codes
   SET status = 'redeemed', redeemed_by = ?, redeemed_at = NOW()
 WHERE code = ? AND status = 'unused';
```

- InnoDB takes a row lock on the code row. If two requests arrive at the same moment, the first UPDATE changes the row from `unused` to `redeemed`; the second then finds no row matching `status = 'unused'` and reports **0 affected rows**.
- `claim.php` treats anything other than exactly 1 affected row as rejection, rolls the whole transaction back, and the second customer gets the generic "invalid or already used" message.
- The points credit is in the **same transaction** as the status change. A code can never be marked redeemed without the points being added, or the reverse.
- A `CHECK` constraint on `box_codes` additionally requires that a `redeemed` row has `redeemed_by` and `redeemed_at`, and that other statuses have neither. (Enforced on MySQL 8.0.16+ and MariaDB 10.2+; older versions ignore it.)
- A cheap `SELECT` before the transaction rejects obviously bad codes early so junk input never creates customer rows. It is only an optimisation; the UPDATE is what guarantees correctness.

### Layer 2: row locks (`SELECT … FOR UPDATE`)

- When claiming, the customer row is created if needed and then locked, so all of one customer's claims and redemptions are processed one at a time.
- When redeeming, `claim.php` locks the **customer row, then the reward row**. Locks are always taken in that order to avoid deadlocks.
- The stock and points updates are also guarded (`WHERE stock > 0`, `WHERE points >= cost`), so stock and points **cannot go negative** even if something else goes wrong.
- If MySQL still picks a request as a deadlock victim (SQLSTATE `40001`), `run_tx()` retries it up to 3 times.

### Layer 3: per-IP rate limiting with `failed_attempts`

- Every **badly formatted, unknown, already-used or revoked** code attempt is logged to `failed_attempts` (IP and the code tried, truncated to 64 characters).
- Before looking at a code, `claim.php` counts that IP's rows in the last **15 minutes**. At **10 or more** it refuses the request. Both numbers are configurable (`RATE_LIMIT_MAX`, `RATE_LIMIT_WINDOW_MINUTES`).
- Blocked requests are **not logged**, so the block lifts by itself once old failures age out of the window.
- The customer sees **one generic message** for invalid, used and revoked codes, so a guesser learns nothing about which codes exist.
- If a customer re-submits a code **they themselves already claimed** (double-click, refresh), they get a friendly message and it is **not** counted as a failure.
- The owner sees failures grouped by IP in `admin.php` (total tries, different codes tried, tries in the current window, "Rate-limited" badge).

### Layer 4: batch revocation

If a batch is faulty, a code sheet is lost, or a CSV leaks, the owner clicks **Revoke unused** on that batch. Every `unused` code becomes `revoked` and can no longer be claimed. Codes already redeemed keep their points (nothing is clawed back). Revocation uses the same conditional-UPDATE pattern, so a claim and a revoke happening together resolve to exactly one winner.

### Layer 5: protecting the admin side

- The admin login checks `ADMIN_USER` and a **bcrypt-style hash** (`ADMIN_PASS_HASH`, from `password_hash()`); no plain password is stored anywhere.
- Failed admin logins are throttled: **5 per 15 minutes per IP**, with a short delay per failure. They are logged to `failed_attempts` under a marker (`ADMIN_LOGIN`), never with the username or password tried.
- The admin session has its own cookie (`ADMINSESS`), `SameSite=Strict`, a 30-minute idle timeout, and a new session ID on login.
- All state-changing requests in both the customer and admin pages need a CSRF token. Pages send a Content-Security-Policy with a per-request nonce and escape all output.

### Known gaps in fraud prevention

- **IP is taken from `REMOTE_ADDR` only.** `X-Forwarded-For` is deliberately not trusted because clients can forge it. Behind a reverse proxy or CDN, configure the server so `REMOTE_ADDR` is the real client address, otherwise every customer looks like one IP.
- **Shared IPs.** Customers on the same mobile-carrier or office network share an IP and therefore a rate-limit budget.
- **Counting is not atomic.** The "count failures, then proceed" check can let a handful of simultaneous requests slip past the limit. Acceptable for "basic" limiting given the size of the code space.
- **Admin-login failures count towards the customer limit.** Both live in `failed_attempts` and the customer check counts all rows for an IP, so mistyping the admin password repeatedly can briefly block that IP from claiming codes.
- **No per-phone limits** and no throttling of lookups or redemptions (see section 2).
- **`failed_attempts` grows forever.** Add a scheduled clean-up, for example `DELETE FROM failed_attempts WHERE created_at < NOW() - INTERVAL 30 DAY;`.
- A code someone has legitimately seen but not bought (a photographed box in a shop) is still claimable. See section 1.

---

## 4. How the factory owner manages rewards and fulfilments

All of this is in `admin.php` after signing in at `admin_login.php`.

### Rewards

- **Add a reward:** title, points required (1 to 1,000,000), starting stock (0 to 1,000,000) and whether it is active.
- **Activate / deactivate:** inactive rewards disappear from the customer page but keep their history.
- **Set stock:** type the number physically on the shelf and press *Set*. This is an absolute value, not "add N", so it matches a stock count. If a customer redeems at the exact moment, that one redemption may be overwritten by the new number.
- Customers always see the **current** points price. Past redemptions are unaffected by later price changes because each redemption stores `points_spent` at the time.
- Rewards cannot be deleted in the interface (they may have redemption history). Deactivate them instead. Changing a reward's title or points price is not in the interface; it needs a direct SQL update.

### What happens when a customer redeems

1. The customer presses *Redeem* (after a confirmation prompt) on a reward they can afford that is in stock.
2. In one transaction the system **deducts the points, decrements the stock** and creates a `redemptions` row with status **`pending`**.
3. The customer sees it under "Your redemptions" as *Pending*.

Points and stock are therefore reserved at redemption time, not at fulfilment time.

### Fulfilment

- The **Pending redemptions** table lists customer name, phone, reward, points and request time, oldest first (up to 100).
- The owner gives the reward to the customer (checking who they are, see section 2) and presses **Mark fulfilled**. The row becomes `fulfilled` with a `fulfilled_at` time, and the customer sees *Fulfilled*.
- Marking is safe to press twice; an already-fulfilled redemption is reported, not changed.
- There is **no cancel or refund** action. If a redemption must be reversed, that is currently a manual database change (return the points, restore the stock, remove or correct the row).

### Batches and monitoring

- **Create batch** (up to 50,000 codes at once), **download CSV** at any time (also for older batches, for reprints), and **revoke unused** codes.
- The summary cards show codes generated, redeemed, unused, pending redemptions and failed code tries in the last 24 hours. Pending redemptions and a high failure count are highlighted.

---

## 5. Other operating assumptions

| Area | Assumption |
|---|---|
| **Admin accounts** | A single owner account, set in `.env`. No multiple admins, roles or audit trail of who did what. |
| **Points** | Whole numbers, never expire, can only go up by claiming codes and down by redeeming rewards. |
| **Redemptions** | One reward per redemption (no quantity). Customers redeem whenever they have enough points. |
| **Time zones** | The database session runs in `DB_TIMEZONE` (default `+00:00`, UTC). Times are shown to people in `APP_TIMEZONE` (default `Asia/Kolkata`). |
| **HTTPS** | The site is served over HTTPS. Session cookies get the `Secure` flag automatically when HTTPS is detected; over plain HTTP the admin password and sessions travel unprotected. |
| **Secrets** | `.env` lives outside the web root (or is blocked by the web server) and is never committed to version control. |
| **Scale** | Sized for a single factory: tens of thousands of codes per batch, thousands of customers. Not designed for high-traffic public traffic or multiple servers (sessions use PHP's default file storage). |
| **Language** | Customer pages are English only. |
| **Data protection** | Customer names and phone numbers are personal data. The owner is responsible for any privacy notice or retention policy that applies. |

---

## 6. Hardening checklist before going live

- [ ] Run `schema.sql` on a test database and test: new customer claim, repeat claim, two simultaneous claims of one code (for example two `curl` calls at once), redeem with exactly enough points, redeem the last item in stock, revoke a batch.
- [ ] Confirm your MySQL/MariaDB version enforces the `CHECK` constraint (MySQL 8.0.16+, MariaDB 10.2+).
- [ ] Set `ADMIN_USER` and a freshly generated `ADMIN_PASS_HASH`; use a long, unique admin password.
- [ ] Serve everything over HTTPS; consider IP-restricting or adding web-server basic auth in front of `/admin*.php`.
- [ ] Make sure `REMOTE_ADDR` is the real client IP if you use a proxy or CDN.
- [ ] Keep `.env` out of the web root and out of Git.
- [ ] Decide how the printer receives the CSV and how copies are destroyed afterwards.
- [ ] Add a cron job to purge old `failed_attempts` rows.
- [ ] Add OTP or a PIN before reward values justify it (section 2).
- [ ] Back up the database regularly. `box_codes` and `redemptions` are the financial records of the programme.
