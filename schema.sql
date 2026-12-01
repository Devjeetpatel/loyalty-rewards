-- Factory Box Loyalty Rewards System
-- Target: MySQL 8.0+ (MariaDB 10.5+ also works)
-- Usage:  mysql -u root -p < schema.sql

CREATE DATABASE IF NOT EXISTS loyalty_rewards
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE loyalty_rewards;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------
-- customers
-- Phone is the unique identity. Store it normalised (e.g. E.164
-- "+919876543210") so the same number can't be registered twice
-- in different formats.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS customers (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone       VARCHAR(20)     NOT NULL,
  name        VARCHAR(100)    NOT NULL,
  points      INT UNSIGNED    NOT NULL DEFAULT 0,
  created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP
                              ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customers_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- batches
-- One production run of a product; every box in it is worth the
-- same number of points.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS batches (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_name    VARCHAR(150)    NOT NULL,
  points_per_box  INT UNSIGNED    NOT NULL,
  created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batches_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- box_codes
-- One row per printed code. `code` is case-sensitive ascii so
-- "AbC" and "abc" can never collide or be confused by collation.
-- Generate codes in PHP with random_bytes(), never sequentially.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS box_codes (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  batch_id     BIGINT UNSIGNED NOT NULL,
  status       ENUM('unused','redeemed','revoked') NOT NULL DEFAULT 'unused',
  redeemed_by  BIGINT UNSIGNED NULL,
  redeemed_at  DATETIME        NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_box_codes_code (code),
  KEY idx_box_codes_batch_status (batch_id, status),
  KEY idx_box_codes_redeemed_by (redeemed_by),
  CONSTRAINT fk_box_codes_batch
    FOREIGN KEY (batch_id) REFERENCES batches (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_box_codes_customer
    FOREIGN KEY (redeemed_by) REFERENCES customers (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  -- A redeemed code must say who and when; others must not.
  CONSTRAINT chk_box_codes_redeemed CHECK (
    (status = 'redeemed' AND redeemed_by IS NOT NULL AND redeemed_at IS NOT NULL)
    OR (status <> 'redeemed' AND redeemed_by IS NULL AND redeemed_at IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- rewards
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rewards (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title            VARCHAR(150)    NOT NULL,
  points_required  INT UNSIGNED    NOT NULL,
  stock            INT UNSIGNED    NOT NULL DEFAULT 0,
  is_active        TINYINT(1)      NOT NULL DEFAULT 1,
  created_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rewards_active (is_active, points_required)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- redemptions
-- points_spent snapshots the cost at redemption time so later
-- edits to rewards.points_required don't rewrite history.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS redemptions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id   BIGINT UNSIGNED NOT NULL,
  reward_id     BIGINT UNSIGNED NOT NULL,
  points_spent  INT UNSIGNED    NOT NULL,
  status        ENUM('pending','fulfilled') NOT NULL DEFAULT 'pending',
  created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fulfilled_at  DATETIME        NULL,
  PRIMARY KEY (id),
  KEY idx_redemptions_customer (customer_id, created_at),
  KEY idx_redemptions_reward (reward_id),
  KEY idx_redemptions_status (status, created_at),
  CONSTRAINT fk_redemptions_customer
    FOREIGN KEY (customer_id) REFERENCES customers (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_redemptions_reward
    FOREIGN KEY (reward_id) REFERENCES rewards (id)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- failed_attempts
-- Log every invalid / already-used code guess for rate limiting
-- and fraud review. No FK: rows should survive any cleanup.
-- ip is VARCHAR(45) to fit IPv6. Truncate code_tried in PHP
-- before inserting so attackers can't bloat the table.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS failed_attempts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip          VARCHAR(45)     NOT NULL,
  code_tried  VARCHAR(64)     NOT NULL,
  created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_failed_ip_time (ip, created_at),
  KEY idx_failed_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
