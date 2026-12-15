<?php
require_once '../auth/session_start.php';
require_once '../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

if (!isset($_SESSION['buwana_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$training_id = intval($_POST['training_id'] ?? 0);
$test = isset($_POST['test']) ? intval($_POST['test']) : 0;
$custom_message = trim($_POST['message'] ?? '');
$custom_title = trim($_POST['title'] ?? '');

if ($training_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid training']);
    exit();
}

require_once '../gobrikconn_env.php';
require_once '../earthenAuth_helper.php';

// Only this training's trainers and admins may message its participants
if (!canManageTraining($gobrik_conn, $_SESSION['buwana_id'], $training_id)) {
    echo json_encode(['success' => false, 'message' => 'You do not have access to this training.']);
    exit();
}

$sql = "SELECT training_title, training_time_txt, training_type, lead_trainer, trainer_contact_email, zoom_link_full FROM tb_trainings WHERE training_id = ?";
$stmt = $gobrik_conn->prepare($sql);
$stmt->bind_param('i', $training_id);
$stmt->execute();
$stmt->bind_result($training_title, $training_time_txt, $training_type, $lead_trainer, $trainer_contact_email, $zoom_link_full);
$stmt->fetch();
$stmt->close();

$lead_trainer = $lead_trainer ?? '';
$trainer_contact_email = $trainer_contact_email ?? '';
$training_title = $training_title ?? '';
$training_time_txt = $training_time_txt ?? '';
$training_type = $training_type ?? '';
$zoom_link_full = $zoom_link_full ?? '';

$client = new Client(['base_uri' => 'https://api.eu.mailgun.net/v3/']); // EU-based endpoint
$mailgunApiKey = getenv('MAILGUN_API_KEY'); // Use environment variable for Mailgun API key
$mailgunDomain = 'mail.gobrik.com'; // Your Mailgun domain

if (!$mailgunApiKey) {
    echo json_encode(['success' => false, 'message' => 'MAILGUN_API_KEY is not configured on this server.']);
    exit();
}

function sendMsg($to, $first_name, $vars, $override = '', $subject_override = '') {
    global $client, $mailgunApiKey, $mailgunDomain, $trainer_contact_email, $lead_trainer, $training_title, $training_type;
    $first_name = trim($first_name);
    if ($first_name === '') {
        $first_name = 'ecobricker';
    }
    $body = <<<EOT
Hi there {$first_name},

Thank you again for registering for our {$vars['title']} event!


This is a reminder that today, at {$vars['time_txt']} the {$training_type} begins!

The training is on Zoom.  Here's the full zoom link and invite you will need to access:

------------------------

{$vars['zoom']}

------------------------

We'll be opening up the meeting 15 minutes earlier to test systems and audio.  Feel free to join early for a meet and greet.

Meanwhile, we're also setting up a support chat for the week.  I don't know about you, but I've got a lot of plastic saved up and it needs packing.  So after the workshop we're going to use the group to let you (and us!) share our ecobricking progress and ask questions.

We do our best to avoid meta products in the same way we avoid single-use plastic products, so sorry no whatsapp.  We use Signal (a free, open-source, foundation-run equivalent).  Click the link to join the group now or after the workshop:

https://signal.group/#CjQKICIVvzmbBXqB7_9-5XyXd53zbdw7RLqVWKbQ8UzX2EkREhC0_jo3SCAr40xIO_jePrmT

Unlike some of our GEA workshops, no need to bring anything to this workshop except your curiousity.  It will be interactive, so be prepared to share and anwser questions via mic and via chat.

Alright, see you soon!

{$lead_trainer}
{$trainer_contact_email}
EOT;

    if ($override !== '') {
        // Replace any $first_name placeholder in the custom message
        $body = str_replace([
            '$first_name',
            '{first_name}',
            '{$first_name}'
        ], $first_name, $override);
    }

    $html = nl2br($body);

    $subject = $subject_override !== '' ? $subject_override : "Reminder: {$training_title} starts today";

    try {
        $response = $client->post("{$mailgunDomain}/messages", [
            'auth' => ['api', $mailgunApiKey],
            'form_params' => [
                'from' => "GoBrik Course System | {$lead_trainer} <no-reply@mail.gobrik.com>",
                'to' => $to,
                'cc' => $trainer_contact_email,
                'bcc' => 'russmaier@gmail.com',
                'subject' => $subject,
                'html' => $html,
                'text' => $body,
                'h:Reply-To' => $trainer_contact_email,
                'o:stop-retrying' => 'yes',
                'o:deliverytime' => gmdate('D, d M Y H:i:s T', strtotime('-1 hour'))
            ]
        ]);
        return $response->getStatusCode() == 200;
    } catch (Exception $e) {
        error_log('TraineeSender error: ' . $e->getMessage());
        return false;
    }
}

$vars = ['title' => $training_title, 'time_txt' => $training_time_txt, 'zoom' => $zoom_link_full];

$messages = [];
$success = true;

if ($test) {
    $ok = sendMsg($trainer_contact_email, $lead_trainer, $vars, $custom_message, $custom_title);
    $success = $ok;
    $messages[] = $ok ? "Test sent to $trainer_contact_email" : "Failed to send test";
} else {
    // UNION: legacy free-course registrants (tb_training_trainees) + 3P pledge registrants (training_registrations_tb)
    $sql = "SELECT e.first_name, e.email_addr
            FROM tb_training_trainees t
            INNER JOIN tb_ecobrickers e ON t.ecobricker_id = e.ecobricker_id
            WHERE t.training_id = ?
            UNION
            SELECT
                COALESCE(e2.first_name, SUBSTRING_INDEX(r.attendee_name, ' ', 1)) AS first_name,
                COALESCE(e2.email_addr, r.attendee_email)                          AS email_addr
            FROM training_registrations_tb r
            LEFT JOIN tb_ecobrickers e2 ON e2.buwana_id = r.buwana_id
            WHERE r.training_id = ?
              AND r.status NOT IN ('cancelled', 'expired', 'unverified')";
    $stmt = $gobrik_conn->prepare($sql);
    $stmt->bind_param('ii', $training_id, $training_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $ok = sendMsg($row['email_addr'], $row['first_name'], $vars, $custom_message, $custom_title);
        $messages[] = $ok ? "Sent to {$row['email_addr']}" : "Failed to {$row['email_addr']}";
        if (!$ok) $success = false;
    }
    $stmt->close();
}

$gobrik_conn->close();

error_log('[TraineeSender] '.implode(' | ', $messages));

echo json_encode(['success' => $success, 'messages' => $messages]);
