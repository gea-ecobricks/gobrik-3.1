<?php
require_once '../earthenAuth_helper.php';
require_once '../auth/session_start.php';

if (!isset($_SESSION['buwana_id'])) {
    header('Location: login.php');
    exit();
}

$buwana_id = $_SESSION['buwana_id'];

require_once '../gobrikconn_env.php';
require_once '../buwanaconn_env.php';

// Ensure POST request
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: log.php");
    exit();
}

try {
    // STEP 1: Generate ecobrick serial and ID
    $ecobrick_unique_id = 0; // Default ID for new ecobricks
    if (!empty($_POST['retry_id'])) {
        $ecobrick_unique_id = (int)$_POST['retry_id'];
    }

    // Editing: only the maker or owner, and not once it is authenticated
    $is_edit = $ecobrick_unique_id > 0;
    if ($is_edit) {
        $problem = ecobrickEditProblem($gobrik_conn, $buwana_id, $ecobrick_unique_id, basename(dirname($_SERVER['SCRIPT_NAME'])));
        if ($problem !== '') {
            stopWithAlert($problem);
        }
    }

    $ids = setSerialNumber($gobrik_conn, $ecobrick_unique_id);
    $ecobrick_unique_id = $ids['ecobrick_unique_id'];
    $serial_no = $ids['serial_no'];

    // STEP 2: Gather form inputs
    $ecobricker_maker = trim($_POST['ecobricker_maker']);
    $volume_ml = (int)trim($_POST['volume_ml']);
    $weight_g = (int)trim($_POST['weight_g']);
    $sequestration_type = trim($_POST['sequestration_type']);
    $plastic_from = trim($_POST['plastic_from']);
    $brand_name = trim($_POST['brand_name']);
    $location_full = trim($_POST['location_full']);
    $bottom_colour = trim($_POST['bottom_colour']);
    $location_lat = (float)trim($_POST['latitude']);
    $location_long = (float)trim($_POST['longitude']);
    $location_watershed = trim($_POST['location_watershed']);
    $community_name = trim($_POST['community_select']);
    $community_id = isset($_POST['community_id']) ? (int)$_POST['community_id'] : 0;

    // STEP 3: Derived values
    $user_ecobricker_id = getEcobrickerID($buwana_id);
    $ecobricker_id = $user_ecobricker_id;
    $owner = $ecobricker_maker;
    $status = "not ready";
    $density = $weight_g / $volume_ml;
    $universal_volume_ml = $volume_ml;
    $date_logged_ts = date("Y-m-d H:i:s");
    $date_published_ts = $date_logged_ts;
    $CO2_kg = ($weight_g * 6.1) / 1000;
    $last_ownership_change = date("Y-m-d");
    $actual_maker_name = $ecobricker_maker;
    $brik_notes = "Directly logged on beta.GoBrik.com";

    // STEP 4: Get country_id
    $country_id = null;
    $location_parts = explode(',', $location_full);
    $country_name = trim(end($location_parts));

    $stmt_country = $gobrik_conn->prepare("SELECT country_id FROM countries_tb WHERE country_name = ?");
    if ($stmt_country) {
        $stmt_country->bind_param('s', $country_name);
        $stmt_country->execute();
        $stmt_country->bind_result($country_id);
        $stmt_country->fetch();
        $stmt_country->close();
    }







    // STEP 7: Update or insert
    // A new ecobrick is always inserted, so two people logging at once can't overwrite each other
    if ($is_edit) {
        // UPDATE (an owner recorded by ecobricker ID stays the owner; only a typed name is replaced)
        $sql = "UPDATE tb_ecobricks
                SET ecobricker_maker=?, volume_ml=?, weight_g=?, sequestration_type=?,
                    plastic_from=?, location_full=?, bottom_colour=?, location_lat=?, location_long=?,
                    brand_name=?, owner=IF(owner REGEXP '^[0-9]+$', owner, ?), status=?, universal_volume_ml=?, density=?, date_logged_ts=?,
                    CO2_kg=?, last_ownership_change=?, actual_maker_name=?, brik_notes=?, date_published_ts=?,
                    location_watershed=?, community_id=?, country_id=?, community_name=?
                WHERE ecobrick_unique_id=?";
        $stmt = $gobrik_conn->prepare($sql);
        $stmt->bind_param(
            "siissssddsssidsdsssssiisi",
            $ecobricker_maker, $volume_ml, $weight_g, $sequestration_type,
            $plastic_from, $location_full, $bottom_colour, $location_lat, $location_long,
            $brand_name, $owner, $status, $universal_volume_ml, $density, $date_logged_ts,
            $CO2_kg, $last_ownership_change, $actual_maker_name, $brik_notes, $date_published_ts,
            $location_watershed, $community_id, $country_id, $community_name, $ecobrick_unique_id
        );
    } else {
        // INSERT
        $sql = "INSERT INTO tb_ecobricks (
                    ecobrick_unique_id, serial_no, ecobricker_maker, volume_ml, weight_g, sequestration_type,
                    plastic_from, location_full, bottom_colour, location_lat, location_long, brand_name, owner, status,
                    universal_volume_ml, density, date_logged_ts, CO2_kg, last_ownership_change,
                    actual_maker_name, brik_notes, date_published_ts, location_watershed, community_id, country_id, ecobricker_id, community_name
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $gobrik_conn->prepare($sql);
        $stmt->bind_param(
            "issiissssddsssidsdsssssiiis",
            $ecobrick_unique_id, $serial_no, $ecobricker_maker, $volume_ml, $weight_g,
            $sequestration_type, $plastic_from, $location_full, $bottom_colour, $location_lat, $location_long,
            $brand_name, $owner, $status, $universal_volume_ml, $density, $date_logged_ts,
            $CO2_kg, $last_ownership_change, $actual_maker_name, $brik_notes, $date_published_ts,
            $location_watershed, $community_id, $country_id, $ecobricker_id, $community_name
        );
    }

    // STEP 8: Execute query
    if ($stmt === false) {
        throw new Exception("Error preparing SQL statement: " . $gobrik_conn->error);
    }

    if ($stmt->execute()) {
        $stmt->close();
        $gobrik_conn->close();
        header("Location: log-2.php?id=" . urlencode($serial_no));
        exit();
    } else {
        throw new Exception("Database error: " . $stmt->error);
    }

} catch (Exception $e) {
    error_log("Log Process Error: " . $e->getMessage());
    echo "An error occurred: " . htmlspecialchars($e->getMessage());
}
