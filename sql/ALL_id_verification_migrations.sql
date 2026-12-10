-- SafeTrade ID verification: ALL migrations (phases 1-4) in order. Idempotent.

-- ===== id_screening_migration.sql =====
-- =====================================================================
-- SafeTrade · AI-assisted ID screening — Phase 1 migration
-- Target: MariaDB 10.4 (XAMPP). Idempotent: safe to re-run any number of times.
-- No foreign keys on purpose, so deleting a user never gets blocked by these tables.
--
-- Run:  mysql -u root safetrade < sql/id_screening_migration.sql
--   or: phpMyAdmin -> safetrade -> Import (or paste into the SQL tab).
-- =====================================================================

-- 1) One row per screening run (auto decisions, quality-gate retries, admin decisions).
CREATE TABLE IF NOT EXISTS `id_screenings` (
  `id`                 int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`            int(11)       NOT NULL,
  `government_id_id`   int(11)       NOT NULL DEFAULT 0,
  `attempt_no`         int(11)       NOT NULL DEFAULT 1,
  `source`             varchar(10)   NOT NULL DEFAULT 'auto' COMMENT 'auto | admin',
  `outcome`            enum('pass','admin','reject','retry') NOT NULL,
  `risk_level`         enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `authenticity_score` tinyint(3) unsigned DEFAULT NULL COMMENT 'Phase 2: 0-100, NULL = not run',
  `face_distance`      decimal(6,4)  DEFAULT NULL COMMENT 'Phase 3: ID photo vs registered face, NULL = not run',
  `detected_id_type`   varchar(60)   DEFAULT NULL,
  `extracted_json`     longtext      DEFAULT NULL COMMENT 'masked/parsed fields (never the full ID number)',
  `checks_json`        longtext      DEFAULT NULL COMMENT '[{name,result,severity,detail,user_msg}]',
  `reasons`            text          DEFAULT NULL,
  `created_at`         datetime      NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_idscreen_user` (`user_id`, `created_at`),
  KEY `idx_idscreen_outcome` (`outcome`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Appeals / "please have an admin look at this" requests.
CREATE TABLE IF NOT EXISTS `id_appeals` (
  `id`           int(11)     NOT NULL AUTO_INCREMENT,
  `user_id`      int(11)     NOT NULL,
  `screening_id` int(11)     DEFAULT NULL,
  `message`      text        NOT NULL,
  `status`       enum('open','resolved') NOT NULL DEFAULT 'open',
  `resolved_by`  int(11)     DEFAULT NULL,
  `resolved_at`  datetime    DEFAULT NULL,
  `created_at`   datetime    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_idappeal_user` (`user_id`, `status`),
  KEY `idx_idappeal_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) government_ids: salted ID-number hash + image hashes (MariaDB supports IF NOT EXISTS here).
ALTER TABLE `government_ids`
  ADD COLUMN IF NOT EXISTS `id_number_hash` char(64) DEFAULT NULL COMMENT 'HMAC-SHA256(salt, type|number); never the plaintext',
  ADD COLUMN IF NOT EXISTS `image_hash`     char(64) DEFAULT NULL COMMENT 'SHA-256 of the raw uploaded front image',
  ADD COLUMN IF NOT EXISTS `image_phash`    char(16) DEFAULT NULL COMMENT '64-bit difference hash (hex) of the front image';

ALTER TABLE `government_ids`
  ADD INDEX IF NOT EXISTS `idx_gid_number_hash` (`id_number_hash`),
  ADD INDEX IF NOT EXISTS `idx_gid_image_hash`  (`image_hash`);

-- 4) users: failed-screening counter (only auto-rejects count; quality retries do not).
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `id_attempts` int(11) NOT NULL DEFAULT 0;

-- ===== id_screening_phase3_migration.sql =====
-- =====================================================================
-- SafeTrade · ID screening — Phase 3 migration (ID photo vs registered face)
-- Idempotent (safe to re-run). Run AFTER sql/id_screening_migration.sql.
-- Without it, Phase 3 still works but cannot detect "same face on another account's ID".
-- =====================================================================
ALTER TABLE `government_ids`
  ADD COLUMN IF NOT EXISTS `id_face_descriptor` longtext DEFAULT NULL
  COMMENT '128-float face descriptor of the photo ON the ID (computed in the browser by face-api.js)';

-- ===== id_screening_phase4_migration.sql =====
-- =====================================================================
-- SafeTrade · ID screening — Phase 4 migration (threshold tuning). Idempotent.
-- Run after the Phase 1-3 migrations:  mysql -u root safetrade < sql/id_screening_phase4_migration.sql
-- =====================================================================

-- 1) One row per screening that an admin later judged. A SNAPSHOT of the numbers the system saw
--    plus the admin's verdict. Holds NO personal data (no user id, name, email or ID number), so it
--    survives deleting the account and can be kept for tuning.
CREATE TABLE IF NOT EXISTS `id_tuning_labels` (
  `id`                 int(11)       NOT NULL AUTO_INCREMENT,
  `screening_id`       int(11)       NOT NULL COMMENT 'id_screenings.id the verdict is about (no FK on purpose)',
  `system_outcome`     enum('pass','admin','reject') NOT NULL,
  `risk_level`         enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `was_audit`          tinyint(1)    NOT NULL DEFAULT 0 COMMENT '1 = random audit sample of a would-be pass',
  `face_distance`      decimal(6,4)  DEFAULT NULL,
  `face_reliable`      tinyint(1)    DEFAULT NULL COMMENT '1 = detector score and face size were adequate',
  `authenticity_score` tinyint(3) unsigned DEFAULT NULL,
  `id_type`            varchar(60)   DEFAULT NULL,
  `checks_json`        text          DEFAULT NULL COMMENT '[[name,result],...] only',
  `verdict`            enum('approved','rejected') NOT NULL COMMENT 'what the admin finally decided',
  `verdict_via`        varchar(30)   NOT NULL DEFAULT '' COMMENT 'verify | revoke | reject_retry | reject_delete',
  `decided_by`         int(11)       DEFAULT NULL,
  `decided_at`         datetime      NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tuning_screening` (`screening_id`),
  KEY `idx_tuning_outcome` (`system_outcome`, `verdict`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Threshold overrides chosen by an admin on the Tuning page (whitelisted keys only, bounds checked in PHP).
CREATE TABLE IF NOT EXISTS `id_settings` (
  `k`          varchar(40)  NOT NULL,
  `v`          varchar(40)  NOT NULL,
  `updated_by` int(11)      DEFAULT NULL,
  `updated_at` datetime     NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== digital_id_migration.sql =====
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
