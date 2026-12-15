<?php
/* =========================================================
   GUEST (EMAIL-ONLY) REGISTRATION — form handler
   ---------------------------------------------------------
   POSTed from the guest form in register.php. Records an
   'unverified' registration linked to a guest_registrants_tb
   row (no Buwana account), then emails a confirmation link to
   my-registration.php. Always redirects back to register.php.

   Phase 1: free trainings only.
========================================================= */
require_once '../earthenAuth_helper.php';
require_once '../guestRegistration_helper.php';

$lang = basename(dirname($_SERVER['SCRIPT_NAME']));
$training_id = isset($_POST['training_id']) ? intval($_POST['training_id']) : 0;

function guestRedirect(int $training_id, string $query): void {
    if ($training_id <= 0) {
        header('Location: courses.php');
    } else {
        header("Location: register.php?id=$training_id&$query");
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $training_id <= 0) {
    guestRedirect($training_id, 'guest_error=invalid');
}

// Logged-in users register through their account
if (isLoggedIn()) {
    guestRedirect($training_id, 'status=relanding');
}

if (!guestCsrfValid($_POST['csrf'] ?? null)) {
    guestRedirect($training_id, 'guest_error=expired');
}

// Bots: hidden honeypot field filled in, or form submitted instantly.
// Pretend it worked so they learn nothing.
if (trim((string)($_POST['website'] ?? '')) !== '' || !guestFormShownLongEnough($training_id)) {
    guestRedirect($training_id, 'guest=sent');
}

/* ---------------- Validate input ---------------- */

$full_name = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['full_name'] ?? ''))));
$email     = strtolower(trim((string)($_POST['email'] ?? '')));
$consent   = !empty($_POST['consent']);
$guest_lang = in_array($_POST['lang'] ?? '', ['en', 'id', 'es', 'fr'], true) ? $_POST['lang'] : $lang;

if (mb_strlen($full_name) < 2 || mb_strlen($full_name) > 255) {
    guestRedirect($training_id, 'guest_error=name');
}
if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    guestRedirect($training_id, 'guest_error=email');
}
if (!$consent) {
    guestRedirect($training_id, 'guest_error=consent');
}
$first_name = guestFirstName($full_name);

require_once '../gobrikconn_env.php';

/* ---------------- Load training ---------------- */

$stmt = $gobrik_conn->prepare(
    "SELECT training_title, training_date, training_time_txt, training_type, lead_trainer,
            trainer_contact_email, feature_photo1_tmb, payment_mode, ready_to_show, allow_guest_signup
     FROM tb_trainings WHERE training_id = ?"
);
$stmt->bind_param('i', $training_id);
$stmt->execute();
$training = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$training || (int)$training['ready_to_show'] !== 1) {
    header('Location: courses.php');
    exit();
}
// Phase 1: guest registration is only for free trainings, and only if the trainer allows it
if (($training['payment_mode'] ?? 'free') !== 'free' || (int)$training['allow_guest_signup'] !== 1) {
    guestRedirect($training_id, 'guest_error=not_available');
}

/* ---------------- Rate limit by IP ---------------- */

$ip_hash = guestIpHash();
$stmt = $gobrik_conn->prepare(
    "SELECT COUNT(*) FROM training_registrations_tb
     WHERE created_ip_hash = ? AND created_at > (NOW() - INTERVAL 1 HOUR)"
);
$stmt->bind_param('s', $ip_hash);
$stmt->execute();
$stmt->bind_result($recent_count);
$stmt->fetch();
$stmt->close();

if ((int)$recent_count >= GUEST_MAX_REGISTRATIONS_PER_IP_PER_HOUR) {
    guestRedirect($training_id, 'guest_error=rate');
}

/* ---------------- Create / update records ---------------- */

$token = guestGenerateToken();
$token_hash = guestHashToken($token);
$token_expires = guestTokenExpiry($training['training_date'] ?? null);
$send_email = true;

$gobrik_conn->begin_transaction();
try {
    // Find or create the guest
    $guest_id = 0;
    $email_verified_at = null;
    $stored_full_name = '';
    $stored_first_name = '';
    $stmt = $gobrik_conn->prepare("SELECT guest_id, email_verified_at, full_name, first_name FROM guest_registrants_tb WHERE email = ? FOR UPDATE");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->bind_result($guest_id, $email_verified_at, $stored_full_name, $stored_first_name);
    $found_guest = $stmt->fetch();
    $stmt->close();

    if ($found_guest) {
        // Only an unverified guest's name can be changed by a new submission;
        // otherwise anyone could rename a confirmed guest by typing their email.
        if (!empty($email_verified_at)) {
            $full_name = $stored_full_name;
            $first_name = $stored_first_name;
        } else {
            $stmt = $gobrik_conn->prepare("UPDATE guest_registrants_tb SET full_name = ?, first_name = ?, lang = ? WHERE guest_id = ?");
            $stmt->bind_param('sssi', $full_name, $first_name, $guest_lang, $guest_id);
            $stmt->execute();
            $stmt->close();
        }
    } else {
        $stmt = $gobrik_conn->prepare(
            "INSERT INTO guest_registrants_tb (email, full_name, first_name, lang, consent_at)
             VALUES (?, ?, ?, ?, NOW())"
        );
        $stmt->bind_param('ssss', $email, $full_name, $first_name, $guest_lang);
        if (!$stmt->execute()) {
            throw new Exception('Could not create guest.');
        }
        $guest_id = $gobrik_conn->insert_id;
        $stmt->close();
    }

    // Existing registration for this training?
    $existing_id = 0;
    $existing_status = '';
    $existing_sent_at = null;
    $stmt = $gobrik_conn->prepare(
        "SELECT registration_id, status, token_sent_at FROM training_registrations_tb
         WHERE training_id = ? AND guest_id = ? FOR UPDATE"
    );
    $stmt->bind_param('ii', $training_id, $guest_id);
    $stmt->execute();
    $stmt->bind_result($existing_id, $existing_status, $existing_sent_at);
    $found_reg = $stmt->fetch();
    $stmt->close();

    if ($found_reg) {
        if (!empty($existing_sent_at) && (time() - strtotime($existing_sent_at)) < GUEST_RESEND_COOLDOWN_SECONDS) {
            // Just emailed — don't flood their inbox. Same response either way.
            $send_email = false;
        } else {
            // Re-send: issue a fresh link (the old one stops working).
            // A cancelled registration starts again as unverified.
            $new_status = ($existing_status === 'cancelled' || $existing_status === 'expired') ? 'unverified' : $existing_status;
            $stmt = $gobrik_conn->prepare(
                "UPDATE training_registrations_tb
                 SET status = ?, access_token_hash = ?, access_token_expires = ?, token_sent_at = NOW(),
                     attendee_name = ?, attendee_email = ?, cancelled_at = NULL
                 WHERE registration_id = ?"
            );
            $stmt->bind_param('sssssi', $new_status, $token_hash, $token_expires, $full_name, $email, $existing_id);
            if (!$stmt->execute()) {
                throw new Exception('Could not refresh registration.');
            }
            $stmt->close();
        }
    } else {
        $status = 'unverified';
        $stmt = $gobrik_conn->prepare(
            "INSERT INTO training_registrations_tb
                (training_id, buwana_id, guest_id, status, created_at, attendee_name, attendee_email,
                 access_token_hash, access_token_expires, token_sent_at, created_ip_hash)
             VALUES (?, NULL, ?, ?, NOW(), ?, ?, ?, ?, NOW(), ?)"
        );
        $stmt->bind_param('iissssss', $training_id, $guest_id, $status, $full_name, $email, $token_hash, $token_expires, $ip_hash);
        if (!$stmt->execute()) {
            throw new Exception('Could not create guest registration.');
        }
        $stmt->close();
    }

    $gobrik_conn->commit();
} catch (Throwable $e) {
    $gobrik_conn->rollback();
    error_log('guest_registration.php error: ' . $e->getMessage());
    guestRedirect($training_id, 'guest_error=failed');
}

/* ---------------- Email the confirmation link ---------------- */

if ($send_email) {
    require_once '../emailing/training_emails.php';

    $training_date_formatted = !empty($training['training_date'])
        ? date('F j, Y', strtotime($training['training_date']))
        : '';

    $sent = sendGuestVerificationEmail(
        $first_name,
        $email,
        (string)$training['training_title'],
        $training_date_formatted,
        (string)($training['training_time_txt'] ?? ''),
        (string)($training['training_type'] ?? ''),
        (string)($training['feature_photo1_tmb'] ?? ''),
        (string)($training['lead_trainer'] ?? ''),
        (string)($training['trainer_contact_email'] ?? ''),
        guestManageUrl($guest_lang, $token),
        guestEmailHasAccount($gobrik_conn, $email),
        guestLoginUrl($guest_lang, $training_id)
    );

    if (!$sent) {
        // Nothing went out, so don't let the resend cooldown block the next try
        $stmt = $gobrik_conn->prepare("UPDATE training_registrations_tb SET token_sent_at = NULL WHERE access_token_hash = ?");
        $stmt->bind_param('s', $token_hash);
        $stmt->execute();
        $stmt->close();
        guestRedirect($training_id, 'guest_error=email_send');
    }
}

$gobrik_conn->close();
guestRedirect($training_id, 'guest=sent');
