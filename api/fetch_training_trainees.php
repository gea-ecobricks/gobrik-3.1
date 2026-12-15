<?php
require_once '../earthenAuth_helper.php';
require_once '../gobrikconn_env.php';

header('Content-Type: application/json'); // Ensure correct JSON response header

$training_id = isset($_GET['training_id']) ? intval($_GET['training_id']) : 0;

if ($training_id <= 0) {
    http_response_code(400);
    echo json_encode(["error" => "Invalid training ID."]);
    exit();
}

// Participant names and emails: only this training's trainers and admins
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Please log in.']);
    exit();
}
if (!canManageTraining($gobrik_conn, $_SESSION['buwana_id'], $training_id)) {
    http_response_code(403);
    echo json_encode(['error' => 'You do not have access to this training.']);
    exit();
}

// Account holders come from the legacy trainee table; guests (email-only,
// no Buwana account) exist only in training_registrations_tb.
$sql = "SELECT e.first_name, e.email_addr, e.gea_status, t.rsvp_status, t.date_registered
        FROM tb_training_trainees t
        INNER JOIN tb_ecobrickers e ON t.ecobricker_id = e.ecobricker_id
        WHERE t.training_id = ?
        UNION ALL
        SELECT g.first_name, g.email, 'Guest (no account)', r.status, r.created_at
        FROM training_registrations_tb r
        INNER JOIN guest_registrants_tb g ON g.guest_id = r.guest_id
        WHERE r.training_id = ?
          AND r.buwana_id IS NULL
          AND r.status = 'confirmed'
          AND g.purged_at IS NULL";

$stmt = $gobrik_conn->prepare($sql);

if (!$stmt) {
    http_response_code(500);
    echo json_encode(["error" => "Database error: " . $gobrik_conn->error]);
    exit();
}

$stmt->bind_param("ii", $training_id, $training_id);
$stmt->execute();
$result = $stmt->get_result();

$trainees = [];
while ($row = $result->fetch_assoc()) {
    $trainees[] = $row;
}

$stmt->close();

// Close connection only if it's open
if ($gobrik_conn) {
    $gobrik_conn->close();
}

// Return trainees as JSON
echo json_encode($trainees);
?>
