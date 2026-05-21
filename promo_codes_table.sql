-- ============================================================
--  Lustforlife — Admin Promo Codes Table
--  Run this once in phpMyAdmin → SQL tab
--  Database: u648774928_Lustforlife
-- ============================================================

CREATE TABLE IF NOT EXISTS `promo_codes` (
  `id`          INT(11)       NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(50)   NOT NULL COMMENT 'Uppercase promo code, e.g. SUMMER10',
  `percent`     TINYINT(3)    NOT NULL COMMENT 'Discount percent 1-99',
  `active`      TINYINT(1)    NOT NULL DEFAULT 1 COMMENT '1=active, 0=disabled',
  `max_uses`    INT(11)       NOT NULL DEFAULT 0 COMMENT '0 = unlimited uses',
  `uses`        INT(11)       NOT NULL DEFAULT 0 COMMENT 'How many times actually used',
  `created_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Admin-managed multi-use promo codes (separate from single-use game codes)';

-- ============================================================
--  Optional: seed a test code to confirm it works
--  (delete this line after testing)
-- ============================================================
-- INSERT INTO promo_codes (code, percent, active, max_uses) VALUES ('TEST10', 10, 1, 0);
