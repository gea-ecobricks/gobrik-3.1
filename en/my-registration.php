<?php
/* =========================================================
   MY REGISTRATION — guest (email-only) confirm & manage page
   ---------------------------------------------------------
   Reached from the link in a guest's email:
       my-registration.php?t={token}
   No login. The token authorises everything on this page.

   POST action=confirm  'unverified' -> 'confirmed', sends joining details
   POST action=cancel   'unverified'/'confirmed' -> 'cancelled'

   Confirming is a button rather than happening on page load,
   so email scanners that pre-open links can't confirm on the
   guest's behalf.
========================================================= */
require_once '../earthenAuth_helper.php';
require_once '../guestRegistration_helper.php';

// The token is in the URL: keep it out of Referer headers and search engines
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$lang = basename(dirname($_SERVER['SCRIPT_NAME']));
$version = '0.1';
$page = 'my-registration';
$lastModified = date("Y-m-d\TH:i:s\Z", filemtime(__FILE__));
$is_logged_in = isLoggedIn();

// Header defaults for visitors without an account
$first_name = '';
$earthling_emoji = '🌏';
$gea_status = '';
$user_continent_icon = '';
$user_location_watershed = '';
$user_community_name = '';

$token = (string)($_POST['t'] ?? ($_GET['t'] ?? ''));

require_once '../gobrikconn_env.php';

$reg = guestLoadRegistrationByToken($gobrik_conn, $token);

/* ---------------- Actions ---------------- */

if ($reg && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $self = 'my-registration.php?t=' . $token;

    if (!guestCsrfValid($_POST['csrf'] ?? null)) {
        header("Location: $self&err=expired");
        exit();
    }

    if ($action === 'confirm' && $reg['status'] === 'unverified') {
        $gobrik_conn->begin_transaction();
        try {
            $stmt = $gobrik_conn->prepare(
                "UPDATE training_registrations_tb
                 SET status = 'confirmed', confirmed_at = NOW()
                 WHERE registration_id = ? AND status = 'unverified'"
            );
            $stmt->bind_param('i', $reg['registration_id']);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            $stmt = $gobrik_conn->prepare(
                "UPDATE guest_registrants_tb
                 SET email_verified_at = COALESCE(email_verified_at, NOW())
                 WHERE guest_id = ?"
            );
            $stmt->bind_param('i', $reg['guest_id']);
            $stmt->execute();
            $stmt->close();

            $gobrik_conn->commit();
        } catch (Throwable $e) {
            $gobrik_conn->rollback();
            error_log('my-registration.php confirm error: ' . $e->getMessage());
            header("Location: $self&err=failed");
            exit();
        }

        if ($changed > 0) {
            require_once '../emailing/training_emails.php';
            $zoom_link_full = (string)($reg['zoom_link_full'] ?? '');
            sendTrainingConfirmationEmail(
                (string)$reg['first_name'],
                (string)$reg['email'],
                (string)$reg['training_title'],
                !empty($reg['training_date']) ? date('F j, Y', strtotime($reg['training_date'])) : '',
                (string)($reg['zoom_link'] ?? ''),
                $zoom_link_full !== '' ? $zoom_link_full : 'No additional Zoom details available.',
                (string)($reg['training_time_txt'] ?? ''),
                (string)($reg['training_type'] ?? ''),
                (string)($reg['feature_photo1_tmb'] ?? ''),
                (string)($reg['agenda_url'] ?? ''),
                (string)($reg['lead_trainer'] ?? ''),
                (string)($reg['trainer_contact_email'] ?? ''),
                guestManageUrl($reg['lang'] ?: $lang, $token),
                GUEST_BUWANA_SIGNUP_URL
            );
        }
        header("Location: $self&done=confirmed");
        exit();
    }

    if ($action === 'cancel' && in_array($reg['status'], ['unverified', 'confirmed'], true)) {
        $stmt = $gobrik_conn->prepare(
            "UPDATE training_registrations_tb
             SET status = 'cancelled', cancelled_at = NOW()
             WHERE registration_id = ?"
        );
        $stmt->bind_param('i', $reg['registration_id']);
        $stmt->execute();
        $stmt->close();
        header("Location: $self&done=cancelled");
        exit();
    }

    header("Location: $self");
    exit();
}

$gobrik_conn->close();

/* ---------------- Page data ---------------- */

$status = $reg['status'] ?? '';
$done = $_GET['done'] ?? '';
$err = $_GET['err'] ?? '';

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

$training_id = (int)($reg['training_id'] ?? 0);
$training_title = $h($reg['training_title'] ?? '');
$training_type = $h($reg['training_type'] ?? '');
$lead_trainer = $h($reg['lead_trainer'] ?? '');
$training_time_txt = $h($reg['training_time_txt'] ?? '');
$training_date_display = !empty($reg['training_date']) ? date('F j, Y', strtotime($reg['training_date'])) : '';
$feature_photo1_main = $h($reg['feature_photo1_main'] ?? '');
$zoom_link = (string)($reg['zoom_link'] ?? '');
$zoom_link_is_url = (bool)preg_match('#^https?://#i', $zoom_link);
$guest_first_name = $h($reg['first_name'] ?? '');
$guest_email = $h($reg['email'] ?? '');
$csrf = guestCsrfToken();
$token_attr = $h($token);

echo '<!DOCTYPE html>
<html lang="' . $lang . '">
<head>
<meta charset="UTF-8">
';
?>

<?php require_once("../includes/my-registration-inc.php"); ?>

<div class="myreg-shell">
    <div class="myreg-card">

    <?php if (!$reg): ?>

        <h1>🔗</h1>
        <h2 data-lang-id="001-link-invalid-title">This link is no longer valid</h2>
        <p data-lang-id="002-link-invalid-body">The registration link may have expired or been replaced by a newer one. Register again from the course page to get a fresh link sent to your email.</p>
        <a href="courses.php" class="confirm-button enabled myreg-button" data-lang-id="003-browse-courses">Browse courses</a>

    <?php else: ?>

        <?php if ($feature_photo1_main !== ''): ?>
            <img src="<?php echo $feature_photo1_main; ?>" class="myreg-photo" alt="">
        <?php endif; ?>

        <h2 class="myreg-title"><?php echo $training_title; ?></h2>
        <p class="myreg-meta">
            <?php echo $h($training_date_display); ?> | <?php echo $training_time_txt; ?><br>
            <?php echo $training_type; ?> · <?php echo $lead_trainer; ?>
        </p>

        <?php if ($err === 'expired' || $err === 'failed'): ?>
            <p class="myreg-error" data-lang-id="004-action-failed">Sorry, something went wrong. Please try again.</p>
        <?php endif; ?>

        <?php if ($status === 'unverified'): ?>

            <div class="myreg-status">
                <h3><span data-lang-id="005-hi">Hi</span> <?php echo $guest_first_name; ?>!</h3>
                <p data-lang-id="006-confirm-prompt">Please confirm your registration to secure your spot. We'll then email you the joining details.</p>
            </div>
            <form method="post" action="my-registration.php">
                <input type="hidden" name="t" value="<?php echo $token_attr; ?>">
                <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="confirm">
                <button type="submit" class="confirm-button enabled myreg-button" data-lang-id="007-confirm-button">✅ Confirm my registration</button>
            </form>

        <?php elseif ($status === 'confirmed'): ?>

            <div class="myreg-status">
                <h3>🎉 <span data-lang-id="008-registered-title">You're registered!</span></h3>
                <?php if ($done === 'confirmed'): ?>
                    <p><span data-lang-id="009-details-sent">We've emailed the joining details to</span> <b><?php echo $guest_email; ?></b>.</p>
                <?php endif; ?>
                <?php if ($zoom_link_is_url): ?>
                    <p><a href="<?php echo $h($zoom_link); ?>" target="_blank" rel="noopener noreferrer" class="myreg-join-link" data-lang-id="010-join-link">🔗 Join link</a></p>
                <?php endif; ?>
            </div>

        <?php elseif ($status === 'cancelled'): ?>

            <div class="myreg-status">
                <h3>😿 <span data-lang-id="011-cancelled-title">Your registration is cancelled</span></h3>
                <p data-lang-id="012-cancelled-body">Changed your mind? You can register again from the course page.</p>
            </div>
            <a href="register.php?id=<?php echo $training_id; ?>" class="confirm-button enabled myreg-button" data-lang-id="013-back-to-course">Back to the course</a>

        <?php else: ?>

            <div class="myreg-status">
                <p><span data-lang-id="014-status">Registration status:</span> <b><?php echo $h($status); ?></b></p>
            </div>

        <?php endif; ?>

        <!-- Account invitation: always offered -->
        <div class="myreg-account">
            <h4 data-lang-id="015-account-title">Keep track of your courses</h4>
            <p data-lang-id="016-account-body">Create a free GoBrik account to see this and future registrations on your dashboard, log your ecobricks and join the community.</p>
            <a href="<?php echo $h(GUEST_BUWANA_SIGNUP_URL); ?>" class="confirm-button enabled myreg-button" data-lang-id="017-create-account">Create my GoBrik account</a>
            <?php if (!$is_logged_in): ?>
                <p class="myreg-small">
                    <span data-lang-id="018-have-account">Already have an account?</span>
                    <a href="/auth/redirect.php?redirect=<?php echo urlencode('/' . $lang . '/register.php?id=' . $training_id); ?>" data-lang-id="019-log-in">Log in</a>
                </p>
            <?php endif; ?>
        </div>

        <?php if (in_array($status, ['unverified', 'confirmed'], true)): ?>
            <form method="post" action="my-registration.php" class="myreg-cancel-form" id="myreg-cancel-form">
                <input type="hidden" name="t" value="<?php echo $token_attr; ?>">
                <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="cancel">
                <button type="submit" class="myreg-cancel-button" data-lang-id="020-cancel-button">Cancel my registration</button>
            </form>
        <?php endif; ?>

    <?php endif; ?>

    </div>
</div>

</div>

<script>
(function () {
    var form = document.getElementById('myreg-cancel-form');
    if (!form) return;
    form.addEventListener('submit', function (e) {
        var msg = (typeof translations !== 'undefined' && translations['021-cancel-confirm'])
            ? translations['021-cancel-confirm']
            : 'Are you sure you want to cancel your registration?';
        if (!window.confirm(msg)) {
            e.preventDefault();
        }
    });
})();
</script>

<?php require_once("../footer-2026.php"); ?>

</body>
</html>
