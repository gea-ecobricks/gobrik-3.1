<?php
require_once '../earthenAuth_helper.php'; // starts the session

// Include the database connection
require_once '../gobrikconn_env.php'; // Ensure this file sets up $gobrik_conn correctly

// Ensure proper response headers for JSON response
header('Content-Type: application/json');

// Check if the request is a POST request
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Retrieve the serial_no from the POST data
    $serial_no = $_POST['serial_no'] ?? null;
    $ecobrick_unique_id = (int)($_POST['ecobrick_unique_id'] ?? 0); // log-3.php sends this instead

    if (!isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Please log in.']);
        exit();
    }

    // Find the exact ecobrick, so the one we check is the one we delete
    if ($ecobrick_unique_id <= 0 && $serial_no) {
        $stmt = $gobrik_conn->prepare("SELECT ecobrick_unique_id FROM tb_ecobricks WHERE serial_no = ? LIMIT 1");
        $stmt->bind_param('s', $serial_no);
        $stmt->execute();
        $stmt->bind_result($ecobrick_unique_id);
        $stmt->fetch();
        $stmt->close();
        $ecobrick_unique_id = (int)$ecobrick_unique_id;
    }

    // Its maker or owner, or an admin or reviewer working from admin-review.php
    if ($ecobrick_unique_id > 0
        && !isEcobrickMakerOrOwner($gobrik_conn, $_SESSION['buwana_id'], $ecobrick_unique_id)
        && !canReviewEcobricks($gobrik_conn, $_SESSION['buwana_id'])) {
        echo json_encode(['success' => false, 'error' => 'Only the maker or owner of this ecobrick can delete it.']);
        exit();
    }

    if ($ecobrick_unique_id > 0) {
        try {
            $sql = "DELETE FROM tb_ecobricks WHERE ecobrick_unique_id = ?";
            $stmt = $gobrik_conn->prepare($sql);

            // Check if the query was successfully prepared
            if ($stmt) {
                $stmt->bind_param('i', $ecobrick_unique_id);

                // Execute the query
                if ($stmt->execute()) {
                    // If the deletion was successful, send success response
                    echo json_encode(['success' => true, 'message' => 'Ecobrick deleted successfully']);
                } else {
                    // If there was an error executing the query, send error response
                    echo json_encode(['success' => false, 'error' => 'Failed to delete ecobrick: ' . $stmt->error]);
                }

                // Close the statement
                $stmt->close();
            } else {
                // If preparing the query failed, send error response
                echo json_encode(['success' => false, 'error' => 'Failed to prepare statement: ' . $gobrik_conn->error]);
            }
        } catch (Exception $e) {
            // Catch any exception that occurred and send error response
            echo json_encode(['success' => false, 'error' => 'Exception occurred: ' . $e->getMessage()]);
        }
    } else {
        // If the ecobrick is missing or doesn't exist, send error response
        echo json_encode(['success' => false, 'error' => 'Invalid ecobrick serial number provided']);
    }
} else {
    // If the request is not POST, send error response
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
}

// Close the database connection
if (isset($gobrik_conn)) {
    $gobrik_conn->close();
}
?>
