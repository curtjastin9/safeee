-- =====================================================================
-- SafeTrade · Digital ID support — migration. Idempotent (safe to re-run). MariaDB 10.4+.
-- Run AFTER the existing ID-screening migrations (sql/ALL_id_verification_migrations.sql).
--
--   mysql -u root safetrade < sql/digital_id_migration.sql
--   or phpMyAdmin -> safetrade -> Import.
--
-- Without it the site still works: Digital IDs are screened, but the optional live photo is not stored and
-- QR-reuse across accounts cannot be detected (the admin panel and the checks say so).
-- =====================================================================

-- 1) Optional live photo of the Digital ID inside the official app/site + how the file arrived.
ALTER TABLE `government_ids`
  ADD COLUMN IF NOT EXISTS `live_data`     longblob     DEFAULT NULL COMMENT 'optional live photo of the Digital ID shown in its official app/site (re-encoded JPEG)',
  ADD COLUMN IF NOT EXISTS `live_mime`     varchar(50)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `source_format` varchar(10)  DEFAULT NULL COMMENT 'image | pdf (Digital IDs only; a PDF is rasterised and never stored)';

-- 2) Audit trail of Digital ID verification results. Holds NO raw QR payload and NO name / ID number:
--    only a salted HMAC of the payload (to catch the same QR on two accounts) and the outcome labels.
CREATE TABLE IF NOT EXISTS `digital_id_verifications` (
  `id`               int(11)      NOT NULL AUTO_INCREMENT,
  `user_id`          int(11)      NOT NULL,
  `government_id_id` int(11)      NOT NULL DEFAULT 0,
  `screening_id`     int(11)      NOT NULL DEFAULT 0,
  `id_type`          varchar(30)  NOT NULL COMMENT 'digital_app | digital_ephilid | digital_portal',
  `qr_state`         varchar(12)  NOT NULL COMMENT 'decoded | absent | unreadable',
  `qr_result`        varchar(12)  NOT NULL COMMENT 'VERIFIED | UNVERIFIED | INVALID | MISMATCH',
  `method`           varchar(40)  NOT NULL DEFAULT 'none' COMMENT 'jws_signature | official_endpoint | adapter:* | none',
  `issuer`           varchar(60)  NOT NULL DEFAULT '',
  `payload_kind`     varchar(12)  NOT NULL DEFAULT '',
  `payload_hash`     char(64)     DEFAULT NULL COMMENT 'HMAC-SHA256(salt, qr|payload); never the payload',
  `overall_status`   varchar(12)  NOT NULL COMMENT 'verified | unverified | suspicious | invalid',
  `created_at`       datetime     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_didv_payload` (`payload_hash`),
  KEY `idx_didv_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
