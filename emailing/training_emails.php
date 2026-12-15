<?php
/* =========================================================
   TRAINING EMAILS
   Shared Mailgun senders for training registration flows.
   Used by en/registration_confirmation.php (account holders)
   and en/guest_registration.php / en/my-registration.php (guests).
========================================================= */

require_once __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

function sendTrainingConfirmationEmail(
    string $first_name,
    string $email_addr,
    string $training_title,
    string $training_date_formatted,
    string $zoom_link,
    string $zoom_link_full,
    string $training_time_txt,
    string $training_type,
    string $feature_photo1_tmb,
    string $agenda_url,
    string $lead_trainer,
    string $trainer_contact_email,
    string $manage_url = '',
    string $account_url = ''
) {
    $client = new Client(['base_uri' => 'https://api.eu.mailgun.net/v3/']);
    $mailgunApiKey = getenv('MAILGUN_API_KEY');
    $mailgunDomain = 'mail.gobrik.com';
    $zoom_full_html = nl2br($zoom_link_full);
    $first_name_html = htmlspecialchars($first_name, ENT_QUOTES, 'UTF-8');

    // Guest registrations get a link to manage/cancel and an invitation to create an account
    $guest_html = '';
    $guest_text = '';
    if ($manage_url !== '') {
        $manage_url_html = htmlspecialchars($manage_url, ENT_QUOTES, 'UTF-8');
        $guest_html .= "<p>Need to cancel? <a href='$manage_url_html'>Manage your registration</a>.</p>";
        $guest_text .= "\nNeed to cancel? Manage your registration here:\n$manage_url\n";
    }
    if ($account_url !== '') {
        $account_url_html = htmlspecialchars($account_url, ENT_QUOTES, 'UTF-8');
        $guest_html .= "<p>Want to keep track of this and future courses, log ecobricks and more? <a href='$account_url_html'>Create your free GoBrik account</a>.</p>";
        $guest_text .= "\nWant to keep track of this and future courses? Create your free GoBrik account:\n$account_url\n";
    }

    $subject = "Your registration to $training_title is confirmed!";

    $html_body = "
        <div style='text-align: left; font-family: Arial, sans-serif;'>
            <img src='$feature_photo1_tmb' alt='Training Banner' style='max-width: 700px; max-height: 600px; border-radius: 8px; margin-bottom: 20px;'>
            <h2>Hi there, $first_name_html!</h2>
            <p>Alright! 🎉 You're confirmed for our <strong>$training_type</strong> on <strong>$training_date_formatted</strong>.</p>

            <p>You can join <strong>$training_title</strong> on <strong>$training_date_formatted</strong> (that's $training_time_txt) using the following link:</p>
            <p style='font-size: 1.2em;'><a href='$zoom_link' target='_blank' style='color: #0073e6; font-weight: bold;'>🔗 Join Zoom Meeting</a></p>
            <p>The event will open 15 minutes beforehand for a meet & greet.</p>

            <p>Thank you, and see you then!</p>
            $guest_html
            <br><br>
            <p><strong>$lead_trainer</strong></p>
            <p>Contact: <a href='mailto:$trainer_contact_email'>$trainer_contact_email</a></p>
            <br><br><br>
            <hr>
            <p><strong>Full Zoom Invitation:</strong></p>
            <p>$zoom_full_html</p>
        </div>
    ";

    $text_body = <<<EOT
Hi there, $first_name!

You're confirmed for our $training_type on $training_date_formatted.

You can join "$training_title" on $training_date_formatted (that's $training_time_txt) using this link:
$zoom_link

The event will open 15 minutes beforehand for a meet & greet.

Agenda: $agenda_url

Thank you, and see you then!
$guest_text
$lead_trainer
Contact: $trainer_contact_email

-----
Full Zoom Invitation:
$zoom_link_full
EOT;

    try {
        $response = $client->post("$mailgunDomain/messages", [
            'auth' => ['api', $mailgunApiKey],
            'form_params' => [
                'from' => 'GoBrik Team <no-reply@mail.gobrik.com>',
                'to' => $email_addr,
                'subject' => $subject,
                'html' => $html_body,
                'text' => $text_body,
                'h:Reply-To' => $trainer_contact_email,
            ]
        ]);

        return $response->getStatusCode() === 200;
    } catch (RequestException $e) {
        error_log("Mailgun API Exception (confirmation): " . $e->getMessage());
        return false;
    }
}

function sendTrainingPledgeReceivedEmail(
    string $first_name,
    string $email_addr,
    string $training_title,
    string $training_date_formatted,
    string $training_time_txt,
    string $training_type,
    string $feature_photo1_tmb,
    string $lead_trainer,
    string $trainer_contact_email,
    int $pledged_amount_idr,
    string $display_currency,
    string $display_amount,
    string $display_cost,
    ?string $payment_deadline
) {
    $client = new Client(['base_uri' => 'https://api.eu.mailgun.net/v3/']);
    $mailgunApiKey = getenv('MAILGUN_API_KEY');
    $mailgunDomain = 'mail.gobrik.com';

    $subject = "Your pledge for $training_title has been recorded";
    $first_name_html = htmlspecialchars($first_name, ENT_QUOTES, 'UTF-8');

    $payment_deadline_text = '';
    if (!empty($payment_deadline)) {
        $payment_deadline_text = date("F j, Y g:i A", strtotime($payment_deadline));
    }

    $html_body = "
        <div style='text-align: left; font-family: Arial, sans-serif;'>
            <img src='$feature_photo1_tmb' alt='Training Banner' style='max-width: 700px; max-height: 600px; border-radius: 8px; margin-bottom: 20px;'>
            <h2>Hi there, $first_name_html!</h2>

            <p>Your pledge for <strong>$training_title</strong> has been recorded.</p>

            <p>This course uses <strong>Pledge, Proceed and Pay</strong>. That means your pledge helps the course reach the minimum participation and funding threshold needed for it to go ahead.</p>

            <p><strong>Your pledge:</strong> $display_amount $display_currency</p>
            <p><strong>Pledge recorded in system currency:</strong> " . number_format($pledged_amount_idr) . " IDR</p>
            <p><strong>Course pricing display:</strong> $display_cost</p>

            <p>You do <strong>not</strong> need to make payment yet. If the course reaches its threshold, we will email you with the next step to complete payment.</p>
            " . (!empty($payment_deadline_text) ? "<p><strong>If the course proceeds, payment deadline:</strong> $payment_deadline_text</p>" : "") . "

            <p>Training date: <strong>$training_date_formatted</strong><br>
            Time: <strong>$training_time_txt</strong><br>
            Type: <strong>$training_type</strong></p>

            <p>Thank you for helping make this course possible.</p>

            <br><br>
            <p><strong>$lead_trainer</strong></p>
            <p>Contact: <a href='mailto:$trainer_contact_email'>$trainer_contact_email</a></p>
        </div>
    ";

    $text_body = <<<EOT
Hi there, $first_name!

Your pledge for "$training_title" has been recorded.

This course uses Pledge, Proceed and Pay. Your pledge helps the course reach the minimum participation and funding threshold needed for it to go ahead.

Your pledge: $display_amount $display_currency
Pledge recorded in system currency: {$pledged_amount_idr} IDR
Course pricing display: $display_cost

You do not need to make payment yet. If the course reaches its threshold, we will email you with the next step to complete payment.
EOT;

    if (!empty($payment_deadline_text)) {
        $text_body .= "\n\nIf the course proceeds, payment deadline: $payment_deadline_text";
    }

    $text_body .= <<<EOT

Training date: $training_date_formatted
Time: $training_time_txt
Type: $training_type

Thank you for helping make this course possible.

$lead_trainer
Contact: $trainer_contact_email
EOT;

    try {
        $response = $client->post("$mailgunDomain/messages", [
            'auth' => ['api', $mailgunApiKey],
            'form_params' => [
                'from' => 'GoBrik Team <no-reply@mail.gobrik.com>',
                'to' => $email_addr,
                'subject' => $subject,
                'html' => $html_body,
                'text' => $text_body,
                'h:Reply-To' => $trainer_contact_email,
            ]
        ]);

        return $response->getStatusCode() === 200;
    } catch (RequestException $e) {
        error_log("Mailgun API Exception (pledge): " . $e->getMessage());
        return false;
    }
}

/**
 * Email sent right after a guest (email-only) registration.
 * The guest must open the link and press "Confirm" before the
 * registration counts and the joining details are sent.
 */
function sendGuestVerificationEmail(
    string $first_name,
    string $email_addr,
    string $training_title,
    string $training_date_formatted,
    string $training_time_txt,
    string $training_type,
    string $feature_photo1_tmb,
    string $lead_trainer,
    string $trainer_contact_email,
    string $confirm_url,
    bool $has_gobrik_account,
    string $login_url
) {
    $client = new Client(['base_uri' => 'https://api.eu.mailgun.net/v3/']);
    $mailgunApiKey = getenv('MAILGUN_API_KEY');
    $mailgunDomain = 'mail.gobrik.com';

    if (!$mailgunApiKey) {
        error_log('Mailgun (guest verification): MAILGUN_API_KEY is not set for this site');
        return false;
    }

    $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

    $subject = "Please confirm your registration for $training_title";

    $account_html = '';
    $account_text = '';
    if ($has_gobrik_account) {
        $account_html = "<p style='font-size: 0.9em; color: #555;'>It looks like this email already has a GoBrik account. You can also <a href='" . $h($login_url) . "'>log in</a> to see your registrations on your dashboard.</p>";
        $account_text = "\nIt looks like this email already has a GoBrik account. You can also log in to see your registrations on your dashboard:\n$login_url\n";
    }

    $html_body = "
        <div style='text-align: left; font-family: Arial, sans-serif;'>
            " . ($feature_photo1_tmb !== '' ? "<img src='" . $h($feature_photo1_tmb) . "' alt='Training Banner' style='max-width: 700px; max-height: 600px; border-radius: 8px; margin-bottom: 20px;'>" : "") . "
            <h2>Hi there, " . $h($first_name) . "!</h2>
            <p>Thanks for registering for <strong>" . $h($training_title) . "</strong>, our " . $h($training_type) . " on <strong>" . $h($training_date_formatted) . "</strong> (" . $h($training_time_txt) . ").</p>
            <p>Please confirm your email address to secure your spot. Once you confirm, we'll send you the joining details.</p>
            <p style='font-size: 1.2em;'><a href='" . $h($confirm_url) . "' target='_blank' style='color: #0073e6; font-weight: bold;'>✅ Confirm my registration</a></p>
            <p style='font-size: 0.9em; color: #555;'>If you didn't register for this course, you can ignore this email and the registration will be removed automatically within 7 days.</p>
            $account_html
            <br>
            <p><strong>" . $h($lead_trainer) . "</strong></p>
            <p>Contact: <a href='mailto:" . $h($trainer_contact_email) . "'>" . $h($trainer_contact_email) . "</a></p>
        </div>
    ";

    $text_body = "Hi there, $first_name!\n\n"
        . "Thanks for registering for \"$training_title\", our $training_type on $training_date_formatted ($training_time_txt).\n\n"
        . "Please confirm your email address to secure your spot. Once you confirm, we'll send you the joining details:\n"
        . "$confirm_url\n\n"
        . "If you didn't register for this course, you can ignore this email and the registration will be removed automatically within 7 days.\n"
        . $account_text
        . "\n$lead_trainer\nContact: $trainer_contact_email\n";

    $params = [
        'from' => 'GoBrik Team <no-reply@mail.gobrik.com>',
        'to' => $email_addr,
        'subject' => $subject,
        'html' => $html_body,
        'text' => $text_body,
    ];
    if ($trainer_contact_email !== '') {
        $params['h:Reply-To'] = $trainer_contact_email;
    }

    try {
        $response = $client->post("$mailgunDomain/messages", [
            'auth' => ['api', $mailgunApiKey],
            'form_params' => $params,
        ]);
        return $response->getStatusCode() === 200;
    } catch (Throwable $e) { // includes connection failures, which are not RequestExceptions
        error_log("Mailgun API Exception (guest verification): " . $e->getMessage());
        return false;
    }
}
