<?php
require_once '../earthenAuth_helper.php';
require_once '../auth/session_start.php';
require '../vendor/autoload.php';
require_once '../emailing/training_emails.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

ob_start();

if (!isLoggedIn()) {
    header("Location: login.php?redirect=register.php");
    exit();
}

require_once '../gobrikconn_env.php';

$buwana_id = $_SESSION['buwana_id'];

$training_id   = isset($_GET['id']) ? intval($_GET['id']) : 0;
$ecobricker_id = isset($_GET['ecobricker_id']) ? intval($_GET['ecobricker_id']) : 0;
$mode          = trim($_GET['mode'] ?? 'free');

$pledged_amount_idr = isset($_GET['pledged_amount_idr']) ? intval($_GET['pledged_amount_idr']) : 0;
$display_currency   = trim($_GET['display_currency'] ?? 'IDR');
$display_amount     = isset($_GET['display_amount']) ? trim((string)$_GET['display_amount']) : null;

if ($training_id <= 0 || $ecobricker_id <= 0) {
    header("Location: register.php?error=invalid");
    exit();
}

/* ---------------------------------------------------------
   Validate logged-in user matches ecobricker record
--------------------------------------------------------- */
$sql_user = "SELECT ecobricker_id, first_name, email_addr, buwana_id, full_name
             FROM tb_ecobrickers
             WHERE ecobricker_id = ?";
$stmt_user = $gobrik_conn->prepare($sql_user);
$stmt_user->bind_param("i", $ecobricker_id);
$stmt_user->execute();
$stmt_user->bind_result($db_ecobricker_id, $first_name, $email_addr, $user_buwana_id, $full_name);
$stmt_user->fetch();
$stmt_user->close();

if (!$db_ecobricker_id || (int)$user_buwana_id !== (int)$buwana_id) {
    header("Location: register.php?id=$training_id&error=unauthorized");
    exit();
}

/* ---------------------------------------------------------
   Load training
--------------------------------------------------------- */
$sql_training = "SELECT
    training_title,
    training_date,
    zoom_link,
    training_time_txt,
    training_type,
    feature_photo1_tmb,
    training_agenda,
    agenda_url,
    lead_trainer,
    trainer_contact_email,
    zoom_link_full,
    payment_mode,
    default_price_idr,
    funding_goal_idr,
    min_participants_required,
    threshold_status,
    pledge_deadline,
    payment_deadline,
    display_cost
FROM tb_trainings
WHERE training_id = ?";

$stmt_training = $gobrik_conn->prepare($sql_training);
$stmt_training->bind_param("i", $training_id);
$stmt_training->execute();
$stmt_training->bind_result(
    $training_title,
    $training_date,
    $zoom_link,
    $training_time_txt,
    $training_type,
    $feature_photo1_tmb,
    $training_agenda,
    $agenda_url,
    $lead_trainer,
    $trainer_contact_email,
    $zoom_link_full,
    $payment_mode,
    $default_price_idr,
    $funding_goal_idr,
    $min_participants_required,
    $threshold_status,
    $pledge_deadline,
    $payment_deadline,
    $display_cost
);
$stmt_training->fetch();
$stmt_training->close();

if (empty($training_title)) {
    header("Location: register.php?error=invalid");
    exit();
}

// Ensure optional fields are safe strings
$feature_photo1_tmb    = $feature_photo1_tmb ?? '';
$agenda_url            = $agenda_url ?? '';
$lead_trainer          = $lead_trainer ?? '';
$trainer_contact_email = $trainer_contact_email ?? '';
$zoom_link_full        = $zoom_link_full ?? '';
$zoom_link             = $zoom_link ?? '';
$payment_mode          = $payment_mode ?? 'free';
$display_cost          = $display_cost ?? 'Free / Donation';

if (empty($zoom_link_full)) {
    $zoom_link_full = "No additional Zoom details available.";
}

$training_date_formatted = !empty($training_date)
    ? date("F j, Y", strtotime($training_date))
    : '';

/* ---------------------------------------------------------
   Normalize mode from training, not user input
--------------------------------------------------------- */
$effective_mode = ($payment_mode === 'pledge_threshold') ? 'pledge_threshold' : 'free';

if ($effective_mode === 'free') {
    $mode = 'free';
} else {
    $mode = 'pledge_threshold';
}

/* ---------------------------------------------------------
   Prevent duplicates in new registration system
--------------------------------------------------------- */
$sql_check_reg = "SELECT registration_id, status
                  FROM training_registrations_tb
                  WHERE training_id = ? AND buwana_id = ?
                  LIMIT 1";
$stmt_check_reg = $gobrik_conn->prepare($sql_check_reg);
$stmt_check_reg->bind_param("ii", $training_id, $buwana_id);
$stmt_check_reg->execute();
$stmt_check_reg->bind_result($existing_registration_id, $existing_registration_status);
$already_has_registration = $stmt_check_reg->fetch();
$stmt_check_reg->close();

if ($already_has_registration) {
    if ($effective_mode === 'pledge_threshold') {
        $redirectUrl = "register.php?id=$training_id&pledged=1";
        if ($pledged_amount_idr > 0) {
            $redirectUrl .= "&pledged_amount_idr=" . urlencode((string)$pledged_amount_idr);
        }
        if (!empty($display_currency)) {
            $redirectUrl .= "&display_currency=" . urlencode($display_currency);
        }
        if ($display_amount !== null && $display_amount !== '') {
            $redirectUrl .= "&display_amount=" . urlencode($display_amount);
        }
        header("Location: $redirectUrl");
    } else {
        header("Location: register.php?id=$training_id&registered=1");
    }
    exit();
}

/* ---------------------------------------------------------
   Begin transaction
--------------------------------------------------------- */
$gobrik_conn->begin_transaction();

try {
    $new_registration_id = null;
    $new_pledge_id = null;

    if ($effective_mode === 'free') {
        /* -------------------------------------------------
           FREE COURSE FLOW
        ------------------------------------------------- */

        $registration_status = 'confirmed';
        $confirmed_at = date('Y-m-d H:i:s');

        $sql_insert_reg = "INSERT INTO training_registrations_tb
            (training_id, buwana_id, status, created_at, confirmed_at, attendee_name, attendee_email)
            VALUES (?, ?, ?, NOW(), ?, ?, ?)";
        $stmt_insert_reg = $gobrik_conn->prepare($sql_insert_reg);
        if (!$stmt_insert_reg) {
            throw new Exception("Could not prepare free registration insert.");
        }

        $stmt_insert_reg->bind_param(
            "iissss",
            $training_id,
            $buwana_id,
            $registration_status,
            $confirmed_at,
            $full_name,
            $email_addr
        );

        if (!$stmt_insert_reg->execute()) {
            throw new Exception("Could not create free registration.");
        }

        $new_registration_id = $gobrik_conn->insert_id;
        $stmt_insert_reg->close();

        // Legacy sync: keep old table alive for now
        $sql_check_legacy = "SELECT id FROM tb_training_trainees WHERE training_id = ? AND ecobricker_id = ?";
        $stmt_check_legacy = $gobrik_conn->prepare($sql_check_legacy);
        $stmt_check_legacy->bind_param("ii", $training_id, $ecobricker_id);
        $stmt_check_legacy->execute();
        $stmt_check_legacy->store_result();

        if ($stmt_check_legacy->num_rows === 0) {
            $stmt_check_legacy->close();

            $sql_insert_legacy = "INSERT INTO tb_training_trainees (training_id, ecobricker_id, rsvp_status)
                                  VALUES (?, ?, 'confirmed')";
            $stmt_insert_legacy = $gobrik_conn->prepare($sql_insert_legacy);
            if (!$stmt_insert_legacy) {
                throw new Exception("Could not prepare legacy trainee insert.");
            }
            $stmt_insert_legacy->bind_param("ii", $training_id, $ecobricker_id);

            if (!$stmt_insert_legacy->execute()) {
                throw new Exception("Could not insert legacy trainee row.");
            }
            $stmt_insert_legacy->close();
        } else {
            $stmt_check_legacy->close();
        }

        $gobrik_conn->commit();

        sendTrainingConfirmationEmail(
            $first_name,
            $email_addr,
            $training_title,
            $training_date_formatted,
            $zoom_link,
            $zoom_link_full,
            $training_time_txt,
            $training_type,
            $feature_photo1_tmb,
            $agenda_url,
            $lead_trainer,
            $trainer_contact_email
        );

        header("Location: register.php?id=$training_id&registered=1");
        exit();
    }

    /* -----------------------------------------------------
       3P COURSE FLOW
    ----------------------------------------------------- */

    if ($pledged_amount_idr < 0) {
        throw new Exception("Invalid pledge amount.");
    }

    if ($display_currency === '') {
        $display_currency = 'IDR';
    }

    // If display amount was not provided, fall back to pledge amount
    if ($display_amount === null || $display_amount === '') {
        $display_amount = (string)$pledged_amount_idr;
    }

    $registration_status = 'pledged';

    $sql_insert_reg = "INSERT INTO training_registrations_tb
        (training_id, buwana_id, status, created_at, attendee_name, attendee_email)
        VALUES (?, ?, ?, NOW(), ?, ?)";
    $stmt_insert_reg = $gobrik_conn->prepare($sql_insert_reg);
    if (!$stmt_insert_reg) {
        throw new Exception("Could not prepare 3P registration insert.");
    }

    $stmt_insert_reg->bind_param(
        "iisss",
        $training_id,
        $buwana_id,
        $registration_status,
        $full_name,
        $email_addr
    );

    if (!$stmt_insert_reg->execute()) {
        throw new Exception("Could not create 3P registration.");
    }

    $new_registration_id = $gobrik_conn->insert_id;
    $stmt_insert_reg->close();

    // Snapshot the suggested amount at the moment of pledge
    $suggested_amount_idr = (int)($default_price_idr ?? 0);

    $pledge_status = 'active';

    $sql_insert_pledge = "INSERT INTO training_pledges_tb
        (
            training_id,
            buwana_id,
            pledge_currency,
            pledged_amount_idr,
            display_currency,
            display_amount,
            suggested_amount_idr,
            pledge_status,
            confirmed_at,
            created_at,
            updated_at
        )
        VALUES (?, ?, 'IDR', ?, ?, ?, ?, ?, NOW(), NOW(), NOW())";

    $stmt_insert_pledge = $gobrik_conn->prepare($sql_insert_pledge);
    if (!$stmt_insert_pledge) {
        throw new Exception("Could not prepare pledge insert.");
    }

    $stmt_insert_pledge->bind_param(
        "iiissis",
        $training_id,
        $buwana_id,
        $pledged_amount_idr,
        $display_currency,
        $display_amount,
        $suggested_amount_idr,
        $pledge_status
    );

    if (!$stmt_insert_pledge->execute()) {
        throw new Exception("Could not create pledge row.");
    }

    $new_pledge_id = $gobrik_conn->insert_id;
    $stmt_insert_pledge->close();

    // Link pledge to registration
    $sql_link_reg = "UPDATE training_registrations_tb SET pledge_id = ? WHERE registration_id = ?";
    $stmt_link_reg = $gobrik_conn->prepare($sql_link_reg);
    if (!$stmt_link_reg) {
        throw new Exception("Could not prepare registration pledge linkage.");
    }
    $stmt_link_reg->bind_param("ii", $new_pledge_id, $new_registration_id);

    if (!$stmt_link_reg->execute()) {
        throw new Exception("Could not link pledge to registration.");
    }
    $stmt_link_reg->close();

    $gobrik_conn->commit();

    sendTrainingPledgeReceivedEmail(
        $first_name,
        $email_addr,
        $training_title,
        $training_date_formatted,
        $training_time_txt,
        $training_type,
        $feature_photo1_tmb,
        $lead_trainer,
        $trainer_contact_email,
        $pledged_amount_idr,
        $display_currency,
        $display_amount,
        $display_cost,
        $payment_deadline
    );

    $redirectUrl = "register.php?id=$training_id&pledged=1";
    $redirectUrl .= "&pledged_amount_idr=" . urlencode((string)$pledged_amount_idr);
    $redirectUrl .= "&display_currency=" . urlencode($display_currency);
    $redirectUrl .= "&display_amount=" . urlencode((string)$display_amount);

    header("Location: $redirectUrl");
    exit();

} catch (Throwable $e) {
    $gobrik_conn->rollback();
    error_log("registration_confirmation.php error: " . $e->getMessage());
    header("Location: register.php?id=$training_id&error=failed");
    exit();
}

$gobrik_conn->close();

