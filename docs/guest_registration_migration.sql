-- ============================================================
-- Guest (email-only) registration — Phase 1 migration
-- ============================================================
-- Lets someone register for a FREE training with just a name and
-- email address, without creating a Buwana account.
--
-- Flow:
--   register.php (guest form) -> guest_registration.php (POST)
--     -> row in training_registrations_tb with status 'unverified'
--     -> email with a link to my-registration.php?t=<token>
--   my-registration.php: guest presses "Confirm" -> status 'confirmed'
--     -> confirmation email with joining details
--
-- Retention (processes/purge_guest_registrations.php, run daily by cron):
--   * 'unverified' registrations are deleted after 7 days
--   * guests never linked to a Buwana account have their name/email
--     purged 3 months after their most recent training date
--
-- Phase 2 (3P pledges/payments for guests) will add guest_id to
-- training_pledges_tb and payments_tb. Phase 3 links guests to
-- Buwana accounts via guest_registrants_tb.buwana_id.
--
-- Trainers can turn guest signups on or off per training from the
-- bottom of launch-training.php (tb_trainings.allow_guest_signup).
--
-- Run BEFORE deploying the code, which depends on these columns.
-- Run once against the GoBrik database (MariaDB 10.11 in production;
-- CHECK constraints are enforced from MariaDB 10.2).
-- ============================================================

CREATE TABLE IF NOT EXISTS guest_registrants_tb (
    guest_id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email              VARCHAR(255) NOT NULL,
    full_name          VARCHAR(255) NOT NULL,
    first_name         VARCHAR(100) NOT NULL,
    lang               CHAR(2) NOT NULL DEFAULT 'en',

    email_verified_at  DATETIME DEFAULT NULL,
    consent_at         DATETIME NOT NULL,

    -- Phase 3: set when the guest creates or logs in to a Buwana account
    buwana_id          BIGINT UNSIGNED DEFAULT NULL,
    linked_at          DATETIME DEFAULT NULL,

    -- Set by the retention job; name/email are overwritten at that point
    purged_at          DATETIME DEFAULT NULL,

    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (guest_id),
    UNIQUE KEY uq_guest_email (email),
    KEY idx_guest_buwana (buwana_id),
    KEY idx_guest_purged (purged_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


ALTER TABLE training_registrations_tb
    MODIFY buwana_id BIGINT UNSIGNED NULL,
    ADD COLUMN guest_id BIGINT UNSIGNED NULL AFTER buwana_id,

    -- sha256 of the token emailed to the guest (the raw token is never stored)
    ADD COLUMN access_token_hash CHAR(64) NULL,
    ADD COLUMN access_token_expires DATETIME NULL,
    ADD COLUMN token_sent_at DATETIME NULL,

    -- sha256 of the registering IP, used only for rate limiting
    ADD COLUMN created_ip_hash CHAR(64) NULL,

    ADD KEY idx_reg_guest (guest_id),
    ADD UNIQUE KEY uq_reg_token (access_token_hash),
    ADD UNIQUE KEY uq_reg_training_guest (training_id, guest_id),
    ADD KEY idx_reg_ip_created (created_ip_hash, created_at),

    ADD CONSTRAINT fk_reg_guest
        FOREIGN KEY (guest_id) REFERENCES guest_registrants_tb(guest_id)
        ON DELETE CASCADE,

    ADD CONSTRAINT chk_reg_owner
        CHECK (buwana_id IS NOT NULL OR guest_id IS NOT NULL);

-- New registration status value (column is VARCHAR, no ALTER needed):
--   'unverified' — guest registration awaiting email confirmation.
-- Every query that counts registrants must exclude it, along with
-- 'cancelled' and 'expired'.


-- Per-training switch for guest signups. Defaults to 1 (on).
-- Has no effect on 3P trainings until Phase 2.
ALTER TABLE tb_trainings
    ADD COLUMN allow_guest_signup TINYINT(1) NOT NULL DEFAULT 1
        COMMENT 'Allow guest (email-only) signups on the registration page'
        AFTER show_signup_count;
