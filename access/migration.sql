-- =========================================================
-- Admin Monitoring Console — schema migration
-- =========================================================
-- Run once via: mysql -u root atl_db < access/migration.sql
-- (or import through phpMyAdmin — same convention as database.sql / doc/3V_supp.sql)
--
-- Every DDL step below is guarded so this file is safe to run more than once.
-- The guard pattern (information_schema check -> SET @sql -> PREPARE/EXECUTE
-- /DEALLOCATE PREPARE) is used instead of MariaDB-only "IF NOT EXISTS" sugar
-- on ALTER, since production's exact MySQL/MariaDB version is not guaranteed.
--
-- Every table here carries a `5_` prefix (5_priv_roles, 5_priv_users, etc.)
-- — the same leading-digit convention used across the rest of the schema
-- this session. A leading digit means Medoo's own query builder can't
-- address these tables (it errors with "Incorrect table name"), so every
-- PHP model that reads/writes them (access/models/Role.php, AppSettings.php,
-- ActivityLog.php, AccessUser.php, Permission.php, models/User.php) goes
-- through raw PDO instead of Medoo's query builder.

-- ---------------------------------------------------------
-- 1. 5_priv_roles — source of truth for valid user roles
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_roles` (
    `id`          INT AUTO_INCREMENT PRIMARY KEY,
    `name`        VARCHAR(32) NOT NULL UNIQUE,
    `description` VARCHAR(255) NOT NULL DEFAULT '',
    `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `5_priv_roles` (`name`, `description`) VALUES
    ('admin',     'Full access - every tab, permissions, backups.'),
    ('developer', 'System developer - full access to every page and every change; cannot be restricted.'),
    ('customer',  'No admin console access by default.');

-- Preserve any legacy role value already in use on `5_priv_users` (e.g. the
-- old schema's 'finance') so the FK added in step 5 can never fail on real
-- data.
INSERT IGNORE INTO `5_priv_roles` (`name`, `description`)
    SELECT DISTINCT `role`, 'Legacy role — auto-preserved during migration.'
    FROM `5_priv_users`
    WHERE `role` IS NOT NULL AND `role` <> '' AND `role` NOT IN (SELECT `name` FROM `5_priv_roles`);

-- ---------------------------------------------------------
-- 2. 5_priv_users.role — ENUM -> VARCHAR(32) so it can carry an FK
-- ---------------------------------------------------------
SET @needs_convert := (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'role' AND `DATA_TYPE` = 'enum'
);
SET @sql := IF(@needs_convert > 0,
    'ALTER TABLE `5_priv_users` MODIFY COLUMN `role` VARCHAR(32) NOT NULL DEFAULT ''developer''',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_exists := (
    SELECT COUNT(*) FROM `information_schema`.`TABLE_CONSTRAINTS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `CONSTRAINT_NAME` = 'fk_priv_users_role_priv_roles'
);
SET @sql := IF(@fk_exists = 0,
    'ALTER TABLE `5_priv_users` ADD CONSTRAINT `fk_priv_users_role_priv_roles` FOREIGN KEY (`role`) REFERENCES `5_priv_roles`(`name`) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 3. 5_priv_admin_permissions — role -> tab_key access matrix
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_admin_permissions` (
    `id`         INT AUTO_INCREMENT PRIMARY KEY,
    `role`       VARCHAR(32) NOT NULL,
    `tab_key`    VARCHAR(128) NOT NULL,
    `allowed`    TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_role_tab` (`role`, `tab_key`),
    CONSTRAINT `fk_priv_admin_permissions_role` FOREIGN KEY (`role`) REFERENCES `5_priv_roles`(`name`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Default seed: `admin` gets full access to every table-monitor tab that
-- exists right now, plus the activity log, permissions and backup — all of
-- it editable/revocable afterward from the Permissions & Roles matrix, since
-- admin is an ordinary role here, not a bypass. `customer` gets nothing.
-- `developer` needs no rows at all — see access/models/Permission.php::can():
-- it is the one role with the unconditional code-level bypass, and is never
-- shown as a column in the matrix UI precisely because a row here would be
-- meaningless for it.
INSERT IGNORE INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`)
    SELECT 'admin', CONCAT('db_table:', `TABLE_NAME`), 1
    FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE';

INSERT IGNORE INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`) VALUES
    ('admin', 'activity_log', 1),
    ('admin', 'permissions', 1),
    ('admin', 'backup', 1);

-- ---------------------------------------------------------
-- 4. 5_priv_admin_activity_log — audit trail
-- ---------------------------------------------------------
-- user_id is deliberately nullable with NO foreign key, and username/role are
-- denormalized snapshots, so an audit row outlives a deleted or renamed account.
CREATE TABLE IF NOT EXISTS `5_priv_admin_activity_log` (
    `id`         BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT NULL,
    `username`   VARCHAR(50) NULL,
    `role`       VARCHAR(32) NULL,
    `action`     VARCHAR(64) NOT NULL,
    `table_name` VARCHAR(128) NULL,
    `record_id`  VARCHAR(64) NULL,
    `details`    TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_created_at` (`created_at`),
    KEY `idx_action` (`action`),
    KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------
-- 5. 5_priv_users.status — active / blocked, checked at login (both doors) and on
--    every dashboard load, so a block takes effect even mid-session.
-- ---------------------------------------------------------
SET @has_status := (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'status'
);
SET @sql := IF(@has_status = 0,
    'ALTER TABLE `5_priv_users` ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT ''active'' AFTER `role`',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 6. 5_priv_app_settings — a one-row singleton for global app state (maintenance
--    mode today; anything else global belongs here rather than a new table
--    per setting).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_app_settings` (
    `id`                    TINYINT NOT NULL PRIMARY KEY DEFAULT 1,
    `maintenance_mode`      TINYINT(1) NOT NULL DEFAULT 0,
    `maintenance_message`   VARCHAR(255) NOT NULL DEFAULT 'The system is undergoing maintenance. Please contact an administrator.',
    `updated_at`            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `5_priv_app_settings` (`id`) VALUES (1);

-- ---------------------------------------------------------
-- 7. Main-app tab/section visibility — reuses 5_priv_admin_permissions (same
--    role -> tab_key -> allowed model the admin console itself uses) under
--    a new `app_tab:*` / `app_section:*` key namespace, so Permission::can()
--    and the existing Permissions matrix UI need no code changes to support
--    it — new rows just show up.
--
--    Seeded ALLOWED for every current role (unlike the admin console's own
--    tabs, which default-deny): before this migration the main workflow
--    console had no tab-level gating at all, so every existing user could
--    already reach every one of these — seeding anything less than "allow"
--    would silently take access away from people who have always had it.
--    An admin narrows this afterward from the Permissions & Roles tab,
--    same as any other row in the matrix.
-- ---------------------------------------------------------
-- 'manage' matches L2_TABS' own id for the tab labeled "View" in
-- workflow-console.js (not "report") — the two names must stay identical,
-- since applyAppTabPermissions() there filters L2_TABS by t.id.
INSERT IGNORE INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`)
    SELECT r.name, k.tab_key, 1
    FROM `5_priv_roles` r
    CROSS JOIN (
        SELECT 'app_tab:add' AS tab_key UNION ALL
        SELECT 'app_tab:edit' UNION ALL
        SELECT 'app_tab:duplicate' UNION ALL
        SELECT 'app_tab:manage' UNION ALL
        SELECT 'app_section:supplementary' UNION ALL
        SELECT 'app_section:plugmaster' UNION ALL
        SELECT 'app_section:prefix' UNION ALL
        SELECT 'app_section:trim'
    ) k
    WHERE r.name <> 'developer';

-- Corrects an earlier version of this migration that seeded 'app_tab:report'
-- instead of 'app_tab:manage' for the same tab. Deleted rather than renamed,
-- since the INSERT IGNORE above already seeded 'app_tab:manage' for every
-- role at its correct default (allowed) — a rename would collide with that
-- row under the (role, tab_key) unique key. Safe no-op if 'app_tab:report'
-- was never used (fresh installs never see this row at all).
DELETE FROM `5_priv_admin_permissions` WHERE `tab_key` = 'app_tab:report';

-- Tabs are now set per module: app_tab:<module>:<tab> replaces the four
-- shared app_tab:add / edit / duplicate / manage (see
-- Permission::APP_TAB_KEYS / APP_MODULES). Each new row starts as whatever
-- the role had on the shared key it replaces, allowed where there was none.
-- Permission::ensureAppTabDefaults() makes the same rows on first use, and
-- also carries users' own overrides on the shared keys across — which it
-- does only when it is the one making the rows, so leave this out where
-- users have overrides on app_tab:add / edit / duplicate / manage.
INSERT IGNORE INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`)
    SELECT r.name, k.tab_key,
           COALESCE((SELECT p.allowed FROM `5_priv_admin_permissions` p
                     WHERE p.role = r.name AND p.tab_key = k.legacy_key LIMIT 1), 1)
    FROM `5_priv_roles` r
    CROSS JOIN (
        SELECT 'app_tab:supplementary:create' AS tab_key, 'app_tab:add' AS legacy_key UNION ALL
        SELECT 'app_tab:supplementary:edit', 'app_tab:edit' UNION ALL
        SELECT 'app_tab:supplementary:duplicate', 'app_tab:duplicate' UNION ALL
        SELECT 'app_tab:supplementary:report', 'app_tab:manage' UNION ALL
        SELECT 'app_tab:plugmaster:create', 'app_tab:add' UNION ALL
        SELECT 'app_tab:plugmaster:edit', 'app_tab:edit' UNION ALL
        SELECT 'app_tab:plugmaster:duplicate', 'app_tab:duplicate' UNION ALL
        SELECT 'app_tab:plugmaster:report', 'app_tab:manage' UNION ALL
        SELECT 'app_tab:prefix:create', 'app_tab:add' UNION ALL
        SELECT 'app_tab:prefix:edit', 'app_tab:edit' UNION ALL
        SELECT 'app_tab:prefix:duplicate', 'app_tab:duplicate' UNION ALL
        SELECT 'app_tab:prefix:report', 'app_tab:manage' UNION ALL
        SELECT 'app_tab:trim:create', 'app_tab:add' UNION ALL
        SELECT 'app_tab:trim:rows', 'app_tab:add' UNION ALL
        SELECT 'app_tab:trim:edit', 'app_tab:edit' UNION ALL
        SELECT 'app_tab:trim:msrp', 'app_tab:edit' UNION ALL
        SELECT 'app_tab:trim:report', 'app_tab:manage'
    ) k
    WHERE r.name <> 'developer';

-- ---------------------------------------------------------
-- 8. 5_priv_admin_user_permissions — per-user overrides on top of the role matrix.
--    An absent row means "use the role default" (5_priv_admin_permissions above);
--    a present row always wins, regardless of what the role says, in either
--    direction (it can both grant something the role denies and revoke
--    something the role grants). No rows are seeded here — every user starts
--    with nothing but their role's permissions, and gets a row only the
--    moment an admin overrides one specific key for them.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_admin_user_permissions` (
    `id`         INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT NOT NULL,
    `tab_key`    VARCHAR(128) NOT NULL,
    `allowed`    TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_user_tab` (`user_id`, `tab_key`),
    CONSTRAINT `fk_priv_admin_user_permissions_user` FOREIGN KEY (`user_id`) REFERENCES `5_priv_users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------
-- 9. Two-factor authentication (TOTP) on 5_priv_users.
--    totp_secret      the authenticator secret, encrypted with APP_ENC_KEY
--                     from core/.env (AES-256-GCM) — never stored in clear.
--    totp_enabled_at  NULL = 2FA off, the default for every account. Each
--                     user switches it on themselves; only roles listed in
--                     TWO_FACTOR_REQUIRED_ROLES (core/.env) are made to
--                     (see access/models/TwoFactor.php).
--    totp_last_step   the last 30-second step a code was accepted for, so a
--                     code seen over someone's shoulder cannot be replayed.
--    None of the three is visible or writable in the admin table editor
--    (TableRegistry::SENSITIVE_COLUMNS).
-- ---------------------------------------------------------
SET @has_col := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'totp_secret');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE `5_priv_users` ADD COLUMN `totp_secret` VARCHAR(255) NULL AFTER `status`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'totp_enabled_at');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE `5_priv_users` ADD COLUMN `totp_enabled_at` DATETIME NULL AFTER `totp_secret`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'totp_last_step');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE `5_priv_users` ADD COLUMN `totp_last_step` BIGINT NULL AFTER `totp_enabled_at`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 10. 5_priv_user_recovery_codes — one-time 2FA recovery codes, stored hashed
--     (password_hash), shown to the user once when generated.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_user_recovery_codes` (
    `id`         INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT NOT NULL,
    `code_hash`  VARCHAR(255) NOT NULL,
    `used_at`    DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_user` (`user_id`),
    CONSTRAINT `fk_priv_recovery_codes_user` FOREIGN KEY (`user_id`) REFERENCES `5_priv_users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------
-- 11. 5_priv_password_history — previous password hashes, so a password
--     change cannot cycle back to a recent one. Kept apart from the activity
--     log on purpose: the log is readable and exportable from the admin
--     console, and hashes must never be.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_password_history` (
    `id`            INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`       INT NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_user` (`user_id`, `id`),
    CONSTRAINT `fk_priv_password_history_user` FOREIGN KEY (`user_id`) REFERENCES `5_priv_users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------
-- 12. 5_priv_user_sessions — one row per signed-in browser, so a user (or an
--     admin) can see where an account is signed in and end one session, or
--     all of them, remotely. `token_hash` is SHA-256 of a random token held
--     only in that PHP session — not the PHP session id, which rotates.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `5_priv_user_sessions` (
    `id`             BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id`        INT NOT NULL,
    `token_hash`     CHAR(64) NOT NULL,
    `door`           VARCHAR(16) NOT NULL DEFAULT 'main',
    `ip_address`     VARCHAR(45) NULL,
    `user_agent`     VARCHAR(255) NULL,
    `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `revoked_at`     DATETIME NULL,
    `revoked_reason` VARCHAR(32) NULL,
    UNIQUE KEY `uniq_token` (`token_hash`),
    KEY `idx_user_active` (`user_id`, `revoked_at`),
    CONSTRAINT `fk_priv_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `5_priv_users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------
-- 13. 5_priv_users.totp_required — an admin has switched 2FA on for this
--     account from Permissions & Roles. Until the user sets it up they are
--     taken straight to the setup screen, and once set up they cannot switch
--     it off themselves. Cleared when an admin switches it off again.
--     Hidden from the admin table editor (TableRegistry::SENSITIVE_COLUMNS).
-- ---------------------------------------------------------
SET @has_col := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '5_priv_users' AND `COLUMN_NAME` = 'totp_required');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE `5_priv_users` ADD COLUMN `totp_required` TINYINT(1) NOT NULL DEFAULT 0 AFTER `totp_last_step`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 14. Reference-table column tidy-up. Each step checks information_schema
--     first, so re-running is harmless.
--     Table names are looked up in information_schema (any capitals), so
--     this runs as-is on Linux hosting where the tables keep their case.
--     a) `personel` -> `personnel` on 3v_vehiclemodels, 5_engine and
--        5_vehiclebodytype (no code reads these columns).
--     b) vehicleprices: `body` dropped (never filled in); `vinyear` renamed
--        to `year`, index idx_vinyear -> idx_year. models/Trim.php and
--        controllers/TrimController.php use `year`.
--     c) category (the field -> form section map): F Type now closes
--        Vehicle Details secondary. Type (UI only, always n/a) has no
--        column, so it has no row here.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '3v_vehiclemodels' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '3v_vehiclemodels' AND `COLUMN_NAME` = 'personel');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` CHANGE `personel` `personnel` VARCHAR(64) NULL DEFAULT NULL'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_engine' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_engine' AND `COLUMN_NAME` = 'personel');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` CHANGE `personel` `personnel` VARCHAR(25) NOT NULL'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_vehiclebodytype' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_vehiclebodytype' AND `COLUMN_NAME` = 'personel');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` CHANGE `personel` `personnel` VARCHAR(25) NOT NULL DEFAULT '''''), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' AND `COLUMN_NAME` = 'body');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` DROP COLUMN `body`'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' AND `COLUMN_NAME` = 'vinyear');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` CHANGE `vinyear` `year` VARCHAR(16) NOT NULL'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'vehicleprices' AND `INDEX_NAME` = 'idx_vinyear');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` DROP INDEX `idx_vinyear`, ADD INDEX `idx_year` (`year`)'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'category' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = 'category' AND `COLUMN_NAME` = 'stage');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('UPDATE `', @t, '` SET `category` = ''Vehicle Details secondary'', `stage` = ''STAGE4'' WHERE `description` = ''ftype'''), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 15. 5_m_countries: `vmi` -> `countryreference`, holding 2-character codes
--     (JT, 2F, 38, ...). The VMI is now a VIN's first 2 characters
--     (VinDetail::VMI_LENGTH) and the country/manufacturer lookup matches it
--     against this column. Longer codes are cut to 2; rows that end up
--     sharing a code are all kept (the earliest id answers the lookup).
--     Table name looked up in any capitals, as in section 14.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' AND `COLUMN_NAME` = 'vmi');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` CHANGE `vmi` `countryreference` VARCHAR(10) NOT NULL'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' AND `INDEX_NAME` = 'idx_country_wmi');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('ALTER TABLE `', @t, '` DROP INDEX `idx_country_wmi`, ADD INDEX `idx_countryreference` (`countryreference`)'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' AND `COLUMN_NAME` = 'countryreference');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('UPDATE `', @t, '` SET `countryreference` = LEFT(`countryreference`, 2) WHERE CHAR_LENGTH(`countryreference`) > 2'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 16. 5_m_countries data tidy-up after the country-code import: codes lose
--     a stray '?' (e.g. '8W?' -> '8W') and are trimmed/uppercased, so a VIN
--     can match them; the garbled 'J?Japan' becomes 'Japan'.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' LIMIT 1);
SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_m_countries' AND `COLUMN_NAME` = 'countryreference');
SET @sql := IF(@t IS NOT NULL AND @c > 0, CONCAT('UPDATE `', @t, '` SET `countryreference` = UPPER(TRIM(REPLACE(`countryreference`, ''?'', ''''))) WHERE `countryreference` LIKE ''%?%'' OR `countryreference` <> TRIM(`countryreference`)'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@t IS NOT NULL, CONCAT('UPDATE `', @t, '` SET `countryofmanufaturer` = ''Japan'' WHERE `countryofmanufaturer` = ''J?Japan'''), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 17. 5_vdetails: module sub `supp` under module `mo`, as on the live site
--     (VFAMLEN 10, cod 10P, serial length n/a, year position 10). Added only
--     when no `supp` row exists; an existing one is left as it is.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_vdetails' LIMIT 1);
SET @sql := IF(@t IS NOT NULL, CONCAT(
    'INSERT INTO `', @t, '` (`vin`,`cod`,`seriallength`,`vmi`,`vfam`,`vfamlen`,`module`,`modulesub`,`yearpos`,`note`,`personel`,`datasource`,`transactiondate`) ',
    'SELECT ''AHTBB9JE000027557'',''10P'',''n/a'',''AHT'',''AHTBB9JE00'',10,''mo'',''supp'',''10'','''','''','''','''' FROM DUAL ',
    'WHERE NOT EXISTS (SELECT 1 FROM `', @t, '` WHERE `modulesub` = ''supp'')'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 18. 5_vdetails: rows learned from saved VINs were all cut in the ch11
--     shape (8 + '*' + 2, cod 11P) whatever their module sub — an ma9 row
--     held JF2SHGHC*DH. Each such row (one that has a VIN and is not the
--     first row of its module + module sub) is recut from its own VIN by
--     that first row's rule: vfamlen characters, and a cod ending in "ch"
--     masks position 9. The first rows themselves are left as they are.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_vdetails' LIMIT 1);
SET @sql := IF(@t IS NOT NULL, CONCAT(
    'UPDATE `', @t, '` d ',
    'JOIN (SELECT `module`, `modulesub`, MIN(`id`) AS `mid` FROM `', @t, '` GROUP BY `module`, `modulesub`) f ',
    '  ON f.`module` = d.`module` AND f.`modulesub` = d.`modulesub` ',
    'JOIN `', @t, '` r ON r.`id` = f.`mid` ',
    'SET d.`vfamlen` = r.`vfamlen`, ',
    '    d.`cod` = r.`cod`, ',
    '    d.`vmi` = LEFT(UPPER(d.`vin`), 3), ',
    '    d.`vfam` = IF((r.`cod` LIKE ''%ch'' OR (r.`cod` NOT LIKE ''%p'' AND r.`modulesub` LIKE ''ch%'')) AND r.`vfamlen` >= 9, ',
    '        CONCAT(LEFT(UPPER(d.`vin`), 8), ''*'', SUBSTRING(UPPER(d.`vin`), 10, r.`vfamlen` - 9)), ',
    '        LEFT(UPPER(d.`vin`), r.`vfamlen`)) ',
    'WHERE d.`id` <> r.`id` AND TRIM(d.`vin`) <> '''' AND r.`vfamlen` BETWEEN 1 AND 17 ',
    '  AND CHAR_LENGTH(TRIM(d.`vin`)) >= r.`vfamlen`'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------
-- 19. Table-name case on a case-sensitive host (GoDaddy runs with
--     lower_case_table_names=0).
--  a) The engine-layout table was renamed 5_enginelayouts -> 1v_enginelayouts
--     locally; a host still on the old name is renamed the same way (same
--     columns: id, englayout, cylinders, datasource, note, personnel,
--     transactdate). Skipped when a 1V/1v_enginelayouts table already exists.
--  b) Admin-console tab keys ('db_table:<name>') were copied from a
--     case-folding host, so they read 'db_table:3v_supplementary' where the
--     table is 3V_supplementary. Each key is rewritten to its table's real
--     name, in both the role matrix and the per-user overrides. A key whose
--     name already matches a table exactly is left alone.
-- ---------------------------------------------------------
SET @old := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '5_enginelayouts' LIMIT 1);
SET @new := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '1v_enginelayouts' LIMIT 1);
SET @sql := IF(@old IS NOT NULL AND @new IS NULL, CONCAT('RENAME TABLE `', @old, '` TO `1v_enginelayouts`'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE `5_priv_admin_permissions` p
JOIN `information_schema`.`TABLES` t
  ON t.`TABLE_SCHEMA` = DATABASE() AND t.`TABLE_TYPE` = 'BASE TABLE'
 AND LOWER(CONVERT(t.`TABLE_NAME` USING utf8mb4)) COLLATE utf8mb4_general_ci = LOWER(SUBSTRING(p.`tab_key`, 10))
SET p.`tab_key` = CONCAT('db_table:', CONVERT(t.`TABLE_NAME` USING utf8mb4))
WHERE p.`tab_key` LIKE 'db_table:%'
  AND BINARY p.`tab_key` <> BINARY CONCAT('db_table:', CONVERT(t.`TABLE_NAME` USING utf8mb4))
  AND NOT EXISTS (SELECT 1 FROM `information_schema`.`TABLES` x
      WHERE x.`TABLE_SCHEMA` = DATABASE() AND BINARY x.`TABLE_NAME` = BINARY SUBSTRING(p.`tab_key`, 10));

UPDATE `5_priv_admin_user_permissions` p
JOIN `information_schema`.`TABLES` t
  ON t.`TABLE_SCHEMA` = DATABASE() AND t.`TABLE_TYPE` = 'BASE TABLE'
 AND LOWER(CONVERT(t.`TABLE_NAME` USING utf8mb4)) COLLATE utf8mb4_general_ci = LOWER(SUBSTRING(p.`tab_key`, 10))
SET p.`tab_key` = CONCAT('db_table:', CONVERT(t.`TABLE_NAME` USING utf8mb4))
WHERE p.`tab_key` LIKE 'db_table:%'
  AND BINARY p.`tab_key` <> BINARY CONCAT('db_table:', CONVERT(t.`TABLE_NAME` USING utf8mb4))
  AND NOT EXISTS (SELECT 1 FROM `information_schema`.`TABLES` x
      WHERE x.`TABLE_SCHEMA` = DATABASE() AND BINARY x.`TABLE_NAME` = BINARY SUBSTRING(p.`tab_key`, 10));

-- ---------------------------------------------------------
-- 20. 3V_supplementary.wmi — the Country Reference(VMI) — is the VIN's first
--     3 characters again (JTD for JTD123456789). While it was 2, records
--     were saved with a 2-character code (JT, or the matched country code
--     such as NT); those are set back to the VIN's first 3. Rows already
--     holding 3 characters are left as they are.
-- ---------------------------------------------------------
SET @t := (SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`TABLE_NAME`) = '3v_supplementary' LIMIT 1);
SET @sql := IF(@t IS NOT NULL, CONCAT(
    'UPDATE `', @t, '` SET `wmi` = UPPER(LEFT(TRIM(`vin`), 3)) ',
    'WHERE CHAR_LENGTH(TRIM(`wmi`)) <= 2 AND CHAR_LENGTH(TRIM(`vin`)) >= 3'), 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
