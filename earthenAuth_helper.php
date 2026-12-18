<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);








function startSecureSession() {
    // Start the session if it's not already started
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // Regenerate the session ID periodically to prevent session fixation
    if (!isset($_SESSION['CREATED'])) {
        $_SESSION['CREATED'] = time();
    } elseif (time() - $_SESSION['CREATED'] > 1800) { // Regenerate session ID every 30 minutes
        session_regenerate_id(true);
        $_SESSION['CREATED'] = time();
    }
}

// Function to check user login status
function isLoggedIn() {
    return isset($_SESSION['buwana_id']) ? true : false;
}

/**
 * Whether a user may edit or delete a training, or see and message its
 * participants: they are one of its trainers (tb_training_trainers) or a
 * GoBrik admin. Every endpoint that changes a training, or exposes its
 * participants' details, must check this.
 */
function canManageTraining($gobrik_conn, $buwana_id, $training_id) {
    if (!$buwana_id || !$training_id) {
        return false;
    }
    $sql = "SELECT 1
            FROM tb_ecobrickers e
            LEFT JOIN tb_training_trainers tt
                   ON tt.ecobricker_id = e.ecobricker_id AND tt.training_id = ?
            WHERE e.buwana_id = ?
              AND (tt.training_id IS NOT NULL OR LOWER(COALESCE(e.user_roles, '')) LIKE '%admin%')
            LIMIT 1";
    $stmt = $gobrik_conn->prepare($sql);
    if (!$stmt) {
        return false;
    }
    $training_id = (int)$training_id;
    $buwana_id = (int)$buwana_id;
    $stmt->bind_param('ii', $training_id, $buwana_id);
    $stmt->execute();
    $stmt->store_result();
    $allowed = $stmt->num_rows > 0;
    $stmt->close();
    return $allowed;
}

/** Whether a user may create trainings: any GEA trainer or GoBrik admin. */
function canCreateTraining($gobrik_conn, $buwana_id) {
    if (!$buwana_id) {
        return false;
    }
    $sql = "SELECT 1 FROM tb_ecobrickers
            WHERE buwana_id = ?
              AND (LOWER(COALESCE(gea_status, '')) LIKE '%trainer%'
                   OR LOWER(COALESCE(user_roles, '')) LIKE '%admin%')
            LIMIT 1";
    $stmt = $gobrik_conn->prepare($sql);
    if (!$stmt) {
        return false;
    }
    $buwana_id = (int)$buwana_id;
    $stmt->bind_param('i', $buwana_id);
    $stmt->execute();
    $stmt->store_result();
    $allowed = $stmt->num_rows > 0;
    $stmt->close();
    return $allowed;
}

/** Edit an existing training ($training_id > 0) or create a new one (0). */
function canSaveTraining($gobrik_conn, $buwana_id, $training_id) {
    return (int)$training_id > 0
        ? canManageTraining($gobrik_conn, $buwana_id, $training_id)
        : canCreateTraining($gobrik_conn, $buwana_id);
}

/**
 * Whether the user is the maker or owner of an ecobrick. Only they may log, edit or add photos to it.
 * The maker is ecobricker_id (or maker_id on older records). The owner column counts only when it
 * holds an ecobricker ID: names are typed in by hand, so they prove nothing.
 * maker_id 2 is the stand-in for makers who deleted their accounts.
 */
function isEcobrickMakerOrOwner($gobrik_conn, $buwana_id, $ecobrick_unique_id) {
    if (!$buwana_id || !$ecobrick_unique_id) {
        return false;
    }
    $stmt = $gobrik_conn->prepare(
        "SELECT e.ecobricker_id, b.ecobricker_id, b.maker_id, b.owner
         FROM tb_ecobricks b
         JOIN tb_ecobrickers e ON e.buwana_id = ?
         WHERE b.ecobrick_unique_id = ?"
    );
    if (!$stmt) {
        return false;
    }
    $buwana_id = (int)$buwana_id;
    $ecobrick_unique_id = (int)$ecobrick_unique_id;
    $stmt->bind_param('ii', $buwana_id, $ecobrick_unique_id);
    $stmt->execute();
    $stmt->bind_result($user_id, $logger_id, $maker_id, $owner);
    $allowed = false;
    while ($stmt->fetch()) {
        $user_id = (int)$user_id;
        $owner = trim((string)$owner);
        if ($user_id > 0 && (
            (int)$logger_id === $user_id
            || ((int)$maker_id === $user_id && $user_id !== 2)
            || (ctype_digit($owner) && (int)$owner === $user_id)
        )) {
            $allowed = true;
        }
    }
    $stmt->close();
    return $allowed;
}

/** GoBrik admins and ecobrick reviewers: the people who can open admin-review.php and validate-1.php. */
function canReviewEcobricks($gobrik_conn, $buwana_id) {
    if (!$buwana_id) {
        return false;
    }
    $stmt = $gobrik_conn->prepare(
        "SELECT 1 FROM tb_ecobrickers
         WHERE buwana_id = ?
           AND (LOWER(COALESCE(user_roles, '')) LIKE '%admin%'
                OR LOWER(COALESCE(user_capabilities, '')) LIKE '%review ecobricks%')
         LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }
    $buwana_id = (int)$buwana_id;
    $stmt->bind_param('i', $buwana_id);
    $stmt->execute();
    $stmt->store_result();
    $allowed = $stmt->num_rows > 0;
    $stmt->close();
    return $allowed;
}

/** Why the user can't log or edit this ecobrick, in the page's language, or '' if they can. */
function ecobrickEditProblem($gobrik_conn, $buwana_id, $ecobrick_unique_id, $lang = 'en') {
    $messages = [
        'denied' => [
            'en' => "We couldn't find this ecobrick in your account. Only its maker or owner can log or edit it.",
            'id' => "Kami tidak dapat menemukan ecobrick ini di akun Anda. Hanya pembuat atau pemiliknya yang dapat mencatat atau mengeditnya.",
            'es' => "No encontramos este ecoladrillo en tu cuenta. Solo quien lo hizo o su propietario puede registrarlo o editarlo.",
            'fr' => "Cet écobrique est introuvable dans votre compte. Seul son créateur ou son propriétaire peut l'enregistrer ou le modifier.",
        ],
        'authenticated' => [
            'en' => "This ecobrick has been authenticated and can no longer be edited.",
            'id' => "Ecobrick ini telah diautentikasi dan tidak dapat diedit lagi.",
            'es' => "Este ecoladrillo ya fue autenticado y no se puede editar.",
            'fr' => "Cet écobrique a été authentifié et ne peut plus être modifié.",
        ],
    ];

    $problem = '';
    if (!isEcobrickMakerOrOwner($gobrik_conn, $buwana_id, $ecobrick_unique_id)) {
        $problem = 'denied';
    } else {
        $status = null;
        $stmt = $gobrik_conn->prepare("SELECT status FROM tb_ecobricks WHERE ecobrick_unique_id = ?");
        $ecobrick_unique_id = (int)$ecobrick_unique_id;
        $stmt->bind_param('i', $ecobrick_unique_id);
        $stmt->execute();
        $stmt->bind_result($status);
        $stmt->fetch();
        $stmt->close();
        if (strtolower(trim((string)$status)) === 'authenticated') {
            $problem = 'authenticated';
        }
    }
    return $problem === '' ? '' : ($messages[$problem][$lang] ?? $messages[$problem]['en']);
}

/** Show a message, go to the dashboard, and stop. For pages, not for JSON endpoints. */
function stopWithAlert($message) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><script>alert('
        . (json_encode($message, JSON_HEX_TAG) ?: '""')
        . ");window.location.href = 'dashboard.php';</script></body></html>";
    exit();
}

// Define $is_logged_in globally for all scripts including this file
startSecureSession();
$is_logged_in = isLoggedIn();



// Example function to handle null for integer binding
function getUserFirstName($buwana_conn, $buwana_id) {
    $first_name = '';

    // Ensure $buwana_id is an integer; otherwise, default to 0
    $buwana_id = $buwana_id ?? 0;

    $sql_user_info = "SELECT first_name FROM users_tb WHERE buwana_id = ?";
    $stmt_user_info = $buwana_conn->prepare($sql_user_info);

    if ($stmt_user_info) {
        $stmt_user_info->bind_param('i', $buwana_id);
        if ($stmt_user_info->execute()) {
            $stmt_user_info->bind_result($first_name);
            $stmt_user_info->fetch();
        }
        $stmt_user_info->close();
    } else {
        error_log("Failed to prepare statement in getUserFirstName: " . $buwana_conn->error);
    }

    // Handle empty result
    return $first_name ?: '👤';
}


function getWatershedName($buwana_conn, $buwana_id) {
    $watershed_name = '';
    // Query to get the user's watershed name from users_tb
    $sql_watershed = "SELECT location_watershed FROM users_tb WHERE buwana_id = ?";
    $stmt_watershed = $buwana_conn->prepare($sql_watershed);

    if ($stmt_watershed) {
        $stmt_watershed->bind_param('s', $buwana_id); // Assuming buwana_id is a string
        if ($stmt_watershed->execute()) {
            $stmt_watershed->bind_result($watershed_name);
            $stmt_watershed->fetch();
            $stmt_watershed->close();
        }
    }

    // If $watershed_name is still empty or null, set a default value
    if (empty($watershed_name)) {
        $watershed_name = 'Unknown Watershed'; // Default value if no valid watershed name is found
    }

    return $watershed_name;
}


function getFirstName($buwana_conn, $buwana_id) {
    $first_name = '';

    // Query to get the user's first name from users_tb
    $sql_firstName = "SELECT first_name FROM users_tb WHERE buwana_id = ?";
    $stmt_firstName = $buwana_conn->prepare($sql_firstName);

    if ($stmt_firstName) {
        $stmt_firstName->bind_param('i', $buwana_id); // Assuming buwana_id is an integer
        if ($stmt_firstName->execute()) {
            $stmt_firstName->bind_result($first_name); // Fetch result into $first_name
            $stmt_firstName->fetch();
            $stmt_firstName->close();
        }
    }

    // If $first_name is still empty or null, set a default value
    if (empty($first_name)) {
        $first_name = '👤'; // Default value if no valid first name is found
    }

    return $first_name;
}


function getCommunityName($buwana_conn, $buwana_id) {
    $community_name = ''; // Default initialization

    // Step 1: Get community_id from users_tb
    $sql_community_id = "SELECT community_id FROM users_tb WHERE buwana_id = ?";
    $stmt_community_id = $buwana_conn->prepare($sql_community_id);

    if ($stmt_community_id) {
        $stmt_community_id->bind_param('i', $buwana_id);
        if ($stmt_community_id->execute()) {
            $stmt_community_id->bind_result($community_id);
            $stmt_community_id->fetch();
            $stmt_community_id->close();

            // Step 2: Lookup com_name from communities_tb using community_id
            if (!empty($community_id)) {
                $sql_community_name = "SELECT com_name FROM communities_tb WHERE community_id = ?";
                $stmt_community_name = $buwana_conn->prepare($sql_community_name);

                if ($stmt_community_name) {
                    $stmt_community_name->bind_param('i', $community_id);
                    if ($stmt_community_name->execute()) {
                        $stmt_community_name->bind_result($community_name);
                        $stmt_community_name->fetch();
                        $stmt_community_name->close();
                    }
                }
            }
        }
    }

    // Default fallback
    return !empty($community_name) ? $community_name : 'Unknown Community';
}


startSecureSession();
error_reporting(E_ALL);
ini_set('display_errors', 1);


// Initialize user variables
$first_name = '';
$buwana_id = '';
$watershed_id = '';
$location_watershed = '';
$is_logged_in = isLoggedIn(); // Check if the user is logged in using the helper function



function getUserFullLocation($buwana_conn, $buwana_id) {
    $location_full = '';

    // Query to get the user's full location from the users_tb table
    $sql_location = "SELECT location_full FROM users_tb WHERE buwana_id = ?";
    $stmt_location = $buwana_conn->prepare($sql_location);

    if ($stmt_location) {
        $stmt_location->bind_param('i', $buwana_id);
        if ($stmt_location->execute()) {
            $stmt_location->bind_result($location_full);
            $stmt_location->fetch();
            $stmt_location->close();
        }
    }

    // If $location_full is still empty or null, set a default value
    if (empty($location_full)) {
        $location_full = 'Unknown Location'; // Default value if no valid location is found
    }

    return $location_full;
}

function getUserEarthlingEmoji($buwana_conn, $buwana_id) {
    $earthling_emoji = '';

    $sql = "SELECT earthling_emoji FROM users_tb WHERE buwana_id = ?";
    $stmt = $buwana_conn->prepare($sql);

    if ($stmt) {
        $stmt->bind_param('i', $buwana_id);
        if ($stmt->execute()) {
            $stmt->bind_result($emoji);
            if ($stmt->fetch()) {
                $earthling_emoji = $emoji ?? ''; // Use empty string if NULL
            }
        }
        $stmt->close();
    }

    return $earthling_emoji;
}



function getUserContinent($buwana_conn, $buwana_id) {
    $continent_code = '';
    $country_icon = '';

    // Query to get the user's continent_code from users_tb
    $sql_continent = "SELECT continent_code FROM users_tb WHERE buwana_id = ?";
    $stmt_continent = $buwana_conn->prepare($sql_continent);

    if ($stmt_continent) {
        $stmt_continent->bind_param('i', $buwana_id);
        if ($stmt_continent->execute()) {
            $stmt_continent->bind_result($continent_code);
            $stmt_continent->fetch();
            $stmt_continent->close();
        }
    }

    // Use the default globe if no continent code was found
    if (empty($continent_code)) {
        return '🌐';
    }

    // Determine the globe emoticon based on the continent_code
    switch (strtoupper($continent_code)) {
        case 'AF':
            $country_icon = '🌍'; // Africa
            break;
        case 'EU':
            $country_icon = '🌍'; // Europe
            break;
        case 'AS':
            $country_icon = '🌏'; // Asia
            break;
        case 'NA':
        case 'SA':
            $country_icon = '🌎'; // North America, South America
            break;
        case 'AU':
        case 'OC':
            $country_icon = '🌏'; // Australia, Oceania
            break;
        case 'AN':
            $country_icon = '❄️'; // Antarctica
            break;
        default:
            $country_icon = '🌐'; // Default icon if continent is not recognized
            break;
    }

    return $country_icon;
}





function retryEcobrick($gobrik_conn, $ecobrick_unique_id) {
    $ecobrick_unique_id = intval($ecobrick_unique_id);

    // ✅ Now also select community_name from the record
    $sql = "SELECT ecobricker_maker, volume_ml, weight_g, sequestration_type, plastic_from, brand_name,
                   community_id, community_name, location_full, bottom_colour, location_lat, location_long,
                   location_watershed, country_id, status
            FROM tb_ecobricks WHERE ecobrick_unique_id = ?";

    $stmt = $gobrik_conn->prepare($sql);

    if ($stmt) {
        $stmt->bind_param("i", $ecobrick_unique_id);
        $stmt->execute();
        $stmt->bind_result(
            $ecobricker_maker, $volume_ml, $weight_g, $sequestration_type, $plastic_from,
            $brand_name, $community_id, $community_name, $location_full, $bottom_colour, $location_lat, $location_long,
            $location_watershed, $country_id, $status
        );

        if ($stmt->fetch()) {
            $stmt->close();

            // Ensure variables are not null to prevent warnings
            $ecobricker_maker = $ecobricker_maker ?? '';
            $volume_ml = $volume_ml ?? '';
            $weight_g = $weight_g ?? '';
            $sequestration_type = $sequestration_type ?? '';
            $plastic_from = $plastic_from ?? '';
            $brand_name = $brand_name ?? '';
            $community_id = $community_id ?? '';
            $community_name = $community_name ?? '';
            $location_full = $location_full ?? '';
            $bottom_colour = $bottom_colour ?? '';
            $location_lat = $location_lat ?? '';
            $location_long = $location_long ?? '';
            $location_watershed = $location_watershed ?? '';
            $country_id = $country_id ?? '';
            $status = $status ?? '';

            // Prevent retrying authenticated ecobricks
            if ($status === "authenticated") {
                echo "<script>
                        alert('Ecobrick is authenticated. You cannot edit an authenticated ecobrick. Retry function skipped.');
                        window.location.href = 'log.php';
                      </script>";
                return;
            }

            // ✅ Inject all values (community_name now included directly)
            echo "<script>
                document.addEventListener('DOMContentLoaded', function() {
                    document.getElementById('ecobricker_maker').value = '" . htmlspecialchars($ecobricker_maker, ENT_QUOTES) . "';
                    document.getElementById('volume_ml').value = '" . htmlspecialchars($volume_ml, ENT_QUOTES) . "';
                    document.getElementById('weight_g').value = '" . htmlspecialchars($weight_g, ENT_QUOTES) . "';
                    document.getElementById('sequestration_type').value = '" . htmlspecialchars($sequestration_type, ENT_QUOTES) . "';
                    document.getElementById('plastic_from').value = '" . htmlspecialchars($plastic_from, ENT_QUOTES) . "';
                    document.getElementById('brand_name').value = '" . htmlspecialchars($brand_name, ENT_QUOTES) . "';
                    document.getElementById('community_select').value = '" . htmlspecialchars($community_name, ENT_QUOTES) . "';
                    document.getElementById('community_id').value = '" . htmlspecialchars($community_id, ENT_QUOTES) . "';
                    document.getElementById('location_full').value = '" . htmlspecialchars($location_full, ENT_QUOTES) . "';
                    document.getElementById('lat').value = '" . htmlspecialchars($location_lat, ENT_QUOTES) . "';
                    document.getElementById('lon').value = '" . htmlspecialchars($location_long, ENT_QUOTES) . "';
                    document.getElementById('location_watershed').value = '" . htmlspecialchars($location_watershed, ENT_QUOTES) . "';
                    document.getElementById('country_id').value = '" . htmlspecialchars($country_id, ENT_QUOTES) . "';

                    // Set bottom color dropdown selection
                    const bottomColorSelect = document.getElementById('bottom_colour');
                    const bottomColorValue = '" . htmlspecialchars($bottom_colour, ENT_QUOTES) . "';
                    for (let i = 0; i < bottomColorSelect.options.length; i++) {
                        if (bottomColorSelect.options[i].value === bottomColorValue) {
                            bottomColorSelect.options[i].selected = true;
                            break;
                        }
                    }
                });
            </script>";
        } else {
            $stmt->close();
            echo "<script>alert('No ecobrick found with this unique ID.'); window.location.href = 'log.php';</script>";
        }

    } else {
        error_log("Error preparing retryEcobrick statement: " . $gobrik_conn->error);
        echo "<script>alert('An error occurred while fetching the ecobrick data. Please try again later.'); window.location.href = 'log.php';</script>";
    }
}







// Function to generate or return a serial number
function setSerialNumber($gobrik_conn, $ecobrick_unique_id = null) {
    // If the ecobrick_unique_id is provided, use it directly
    if (!is_null($ecobrick_unique_id) && !empty($ecobrick_unique_id)) {
        return [
            'ecobrick_unique_id' => $ecobrick_unique_id,
            'serial_no' => $ecobrick_unique_id // In this case, use the same ID for serial_no
        ];
    }

    // If no ecobrick_unique_id, generate a new one from the database
    $query = "SELECT MAX(ecobrick_unique_id) as max_unique_id FROM tb_ecobricks";
    $result = $gobrik_conn->query($query);

    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        return [
            'ecobrick_unique_id' => $row['max_unique_id'] + 1,
            'serial_no' => $row['max_unique_id'] + 1
        ];
    } else {
        throw new Exception('No records found in the database.');
    }
}





function getGEA_status($buwana_id) {
    // Include the database connection if not already included
    global $gobrik_conn; // Use the existing connection variable

    // Prepare the SQL statement to fetch the gea_status
    $sql = "SELECT gea_status FROM tb_ecobrickers WHERE buwana_id = ?";
    $stmt = $gobrik_conn->prepare($sql);

    // Check if the statement was prepared successfully
    if ($stmt) {
        $stmt->bind_param("i", $buwana_id);
        $stmt->execute();
        $stmt->bind_result($gea_status);
        $stmt->fetch();
        $stmt->close();

        // Return the fetched gea_status
        return $gea_status;
    } else {
        // Log error or handle it appropriately
        error_log("Database error: " . $gobrik_conn->error);
        return null;
    }
}

function getUser_Role($buwana_id) {
    // Use the existing connection variable
    global $gobrik_conn;

    // Prepare your query to select the user_role
    $sql = "SELECT user_roles FROM tb_ecobrickers WHERE buwana_id = ?";
    $stmt = $gobrik_conn->prepare($sql);

    // Check if the statement was prepared successfully
    if ($stmt) {
        $stmt->bind_param("i", $buwana_id);
        $stmt->execute();

        // Bind the result to a variable
        $stmt->bind_result($user_roles);
        $stmt->fetch();
        $stmt->close();

        // Return the fetched user_role
        return $user_roles;
    } else {
        // Log error or handle it appropriately
        error_log("Database error: " . $gobrik_conn->error);
        return null;
    }
}




function getEcobrickerID($buwana_id) {
    // Include the database connection if not already included
    global $gobrik_conn; // Use the existing connection variable

    // Prepare the SQL statement to fetch the ecobricker_id
    $sql = "SELECT ecobricker_id FROM tb_ecobrickers WHERE buwana_id = ?";
    $stmt = $gobrik_conn->prepare($sql);

    // Check if the statement was prepared successfully
    if ($stmt) {
        // Bind the buwana_id as an integer to the SQL statement
        $stmt->bind_param("i", $buwana_id);
        $stmt->execute();

        // Bind the result to the ecobricker_id variable
        $stmt->bind_result($ecobricker_id);
        $stmt->fetch();

        // Close the prepared statement
        $stmt->close();

        // Return the fetched ecobricker_id
        return $ecobricker_id;
    } else {
        // Log error or handle it appropriately
        error_log("Database error: " . $gobrik_conn->error);
        return null;
    }
}





// Function to display alert message in different languages
function getNoEcobrickAlert($lang) {
    switch ($lang) {
        case 'fr':
            return "Whoop ! Aucun ecobrick n'a pu être trouvé pour la mise à jour. Quelque chose s'est mal passé lors du processus d'enregistrement ou vous avez supprimé cet ecobrick. Essayez d'enregistrer à nouveau.";
        case 'es':
            return "¡Whoop! No se pudo encontrar un ecobrick para actualizar. Algo salió mal en el proceso de registro o eliminaste este ecobrick. Intenta registrarte nuevamente.";
        case 'id':
            return "Whoop! Tidak ada ecobrick yang dapat ditemukan untuk diperbarui. Ada yang salah dalam proses pencatatan atau Anda telah menghapus ecobrick ini. Cobalah mencatat lagi.";
        default: // English as default
            return "Whoop! No ecobrick could be found to update. Something went wrong in the logging process or you've deleted this ecobrick. Try logging again.";
    }
}




?>
