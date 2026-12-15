<?php
/* =========================================================
   GUEST (EMAIL-ONLY) REGISTRATION HELPERS
   ---------------------------------------------------------
   Shared by:
     en/register.php            — renders the guest form (CSRF token)
     en/guest_registration.php  — handles the form POST
     en/my-registration.php     — token-based confirm / manage page
   Schema: docs/guest_registration_migration.sql

   Guests never get a PHP session identity. Every action on a
   guest registration is authorised by a random token that was
   emailed to them; only its sha256 hash is stored.
========================================================= */

// Registration statuses that count as a real, active registrant.
// 'unverified' (guest has not clicked their email link yet),
// 'cancelled' and 'expired' are excluded everywhere we count.
const GUEST_ACTIVE_REG_STATUSES_SQL = "('reserved','pledged','awaiting_payment','confirmed')";

const GUEST_MAX_REGISTRATIONS_PER_IP_PER_HOUR = 5;
const GUEST_RESEND_COOLDOWN_SECONDS = 120;
const GUEST_MIN_FORM_SECONDS = 3;

const GUEST_BUWANA_SIGNUP_URL = 'https://buwana.ecobricks.org/en/signup-1.php?app=gbrk_f2c61a85a4cd4b8b89a7';

function guestGenerateToken(): string {
    return bin2hex(random_bytes(32));
}

function guestHashToken(string $token): string {
    return hash('sha256', $token);
}

function guestTokenLooksValid(string $token): bool {
    return (bool)preg_match('/^[a-f0-9]{64}$/', $token);
}

/**
 * Base URL for links in emails. Never built from the Host header
 * alone, so a forged Host cannot redirect guests elsewhere.
 */
function guestSiteBaseUrl(): string {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    if ($host === 'beta.gobrik.com') {
        return 'https://beta.gobrik.com';
    }
    return 'https://gobrik.com';
}

function guestManageUrl(string $lang, string $token): string {
    return guestSiteBaseUrl() . '/' . rawurlencode($lang) . '/my-registration.php?t=' . $token;
}

function guestLoginUrl(string $lang, int $training_id): string {
    return guestSiteBaseUrl() . '/auth/redirect.php?redirect='
        . urlencode('/' . $lang . '/register.php?id=' . $training_id);
}

/** Hash of the client IP, used only to rate-limit guest sign-ups. */
function guestIpHash(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $salt = getenv('GUEST_IP_SALT') ?: 'gobrik-guest-registration';
    return hash('sha256', $salt . '|' . $ip);
}

/**
 * When a guest link stops working: 30 days after the training,
 * and never less than 7 days from now.
 */
function guestTokenExpiry(?string $training_date): string {
    $min = time() + 7 * 86400;
    $ts = $training_date ? strtotime($training_date) : false;
    $expires = $ts ? max($ts + 30 * 86400, $min) : $min;
    return date('Y-m-d H:i:s', $expires);
}

/* ---------------- CSRF (session-based) ---------------- */

function guestCsrfToken(): string {
    if (empty($_SESSION['guest_csrf'])) {
        $_SESSION['guest_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['guest_csrf'];
}

function guestCsrfValid(?string $submitted): bool {
    return !empty($_SESSION['guest_csrf'])
        && is_string($submitted)
        && hash_equals($_SESSION['guest_csrf'], $submitted);
}

/** Remember when the guest form was shown, to reject instant bot submissions. */
function guestMarkFormShown(int $training_id): void {
    if (!isset($_SESSION['guest_form_shown']) || !is_array($_SESSION['guest_form_shown'])) {
        $_SESSION['guest_form_shown'] = [];
    }
    $_SESSION['guest_form_shown'][$training_id] = time();
}

function guestFormShownLongEnough(int $training_id): bool {
    $shown = $_SESSION['guest_form_shown'][$training_id] ?? 0;
    return $shown > 0 && (time() - $shown) >= GUEST_MIN_FORM_SECONDS;
}

/* ---------------- Lookups ---------------- */

/**
 * Load a guest registration (with guest and training details) by its
 * emailed token. Returns null if the token is unknown or expired.
 */
function guestLoadRegistrationByToken(mysqli $conn, string $token): ?array {
    if (!guestTokenLooksValid($token)) {
        return null;
    }
    $hash = guestHashToken($token);

    $sql = "SELECT
                r.registration_id, r.training_id, r.guest_id, r.status,
                r.created_at, r.confirmed_at, r.cancelled_at, r.access_token_expires,
                g.email, g.full_name, g.first_name, g.lang, g.email_verified_at,
                t.training_title, t.training_date, t.training_time_txt, t.training_type,
                t.lead_trainer, t.trainer_contact_email, t.zoom_link, t.zoom_link_full,
                t.agenda_url, t.feature_photo1_tmb, t.feature_photo1_main, t.payment_mode
            FROM training_registrations_tb r
            INNER JOIN guest_registrants_tb g ON g.guest_id = r.guest_id
            INNER JOIN tb_trainings t ON t.training_id = r.training_id
            WHERE r.access_token_hash = ?
              AND r.guest_id IS NOT NULL
              AND g.purged_at IS NULL
            LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }
    if (!empty($row['access_token_expires']) && strtotime($row['access_token_expires']) < time()) {
        return null;
    }
    return $row;
}

/** Whether an email already belongs to a GoBrik/Buwana account. */
function guestEmailHasAccount(mysqli $conn, string $email): bool {
    $stmt = $conn->prepare("SELECT 1 FROM tb_ecobrickers WHERE email_addr = ? AND buwana_id IS NOT NULL LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->store_result();
    $found = $stmt->num_rows > 0;
    $stmt->close();
    return $found;
}

/** First word of a full name, for greetings. */
function guestFirstName(string $full_name): string {
    $parts = preg_split('/\s+/u', trim($full_name));
    return mb_substr($parts[0] ?? '', 0, 100);
}
