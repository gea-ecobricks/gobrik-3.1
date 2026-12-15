<?php
require_once '../earthenAuth_helper.php';
require_once '../gobrikconn_env.php';

header('Content-Type: application/json');

$training_id = isset($_GET['training_id']) ? intval($_GET['training_id']) : 0;

if ($training_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid training ID.']);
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

// Join registrations with ecobrickers (for name/email/gea_status) and pledges (for amounts/status)
$sql = "SELECT
    COALESCE(e.first_name, SUBSTRING_INDEX(r.attendee_name, ' ', 1)) AS first_name,
    COALESCE(e.email_addr, r.attendee_email)                          AS email_addr,
    CASE WHEN r.guest_id IS NOT NULL THEN 'Guest (no account)' ELSE e.gea_status END AS gea_status,
    r.status         AS registration_status,
    p.pledge_status,
    p.pledged_amount_idr,
    p.display_currency,
    p.display_amount,
    p.confirmed_at   AS pledged_at
FROM training_registrations_tb r
LEFT JOIN tb_ecobrickers e
       ON e.buwana_id = r.buwana_id
LEFT JOIN training_pledges_tb p
       ON p.training_id   = r.training_id
      AND p.buwana_id     = r.buwana_id
      AND p.pledge_status NOT IN ('cancelled','expired','failed')
WHERE r.training_id = ?
  AND r.status NOT IN ('cancelled','expired','unverified')
ORDER BY p.confirmed_at ASC";

$stmt = $gobrik_conn->prepare($sql);

if (!$stmt) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error: ' . $gobrik_conn->error]);
    exit();
}

$stmt->bind_param('i', $training_id);
$stmt->execute();
$result = $stmt->get_result();

$pledgers = [];
while ($row = $result->fetch_assoc()) {
    $pledgers[] = $row;
}

$stmt->close();
$gobrik_conn->close();

echo json_encode($pledgers);
?>
