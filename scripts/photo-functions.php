<?php


//FUNCTIONS

function handleFileUploadError($errorCode, $index) {
    $isRequired = ($index == 1); // Assuming photo1_main is index 1
    $errorType = "Photo " . $index;

    if (!$isRequired) {
        $errorType .= " (optional)"; // Marking the photo as optional in the error message
    }

    switch ($errorCode) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return "{$errorType} exceeds the maximum file size allowed.<br>";
        case UPLOAD_ERR_PARTIAL:
            return "{$errorType} was only partially uploaded.<br>";
        case UPLOAD_ERR_NO_FILE:
            // Only report missing file for required photo
            if ($isRequired) {
                return "{$errorType} was not uploaded but is required.<br>";
            }
            break; // Optionally, you could ignore this error for optional photos
        case UPLOAD_ERR_NO_TMP_DIR:
            return "Missing a temporary folder on server.<br>";
        case UPLOAD_ERR_CANT_WRITE:
            return "{$errorType} could not be written to disk.<br>";
        case UPLOAD_ERR_EXTENSION:
            return "A PHP extension stopped the upload of {$errorType}.<br>";
        default:
            return "An unknown error occurred with {$errorType}.<br>";
    }
}


// Function to create a thumbnail using GD library.
// Scales the image so its smallest dimension equals $width (=$height, square target),
// then center-crops the longer dimension — no squishing.
function createThumbnail($source_path, $destination_path, $width, $height, $quality) {
    list($source_width, $source_height, $source_type) = getimagesize($source_path);
    switch ($source_type) {
        case IMAGETYPE_JPEG:
            $source_image = imagecreatefromjpeg($source_path);
            break;
        case IMAGETYPE_PNG:
            $source_image = imagecreatefrompng($source_path);
            break;
        case IMAGETYPE_WEBP:
            $source_image = imagecreatefromwebp($source_path);
            break;
        default:
            return false;
    }

    // Crop a centered square from the source whose side equals min(source_width, source_height).
    // imagecopyresampled will then scale that square to $width×$height in one step.
    $src_size = min($source_width, $source_height);
    $src_x    = (int)(($source_width  - $src_size) / 2);
    $src_y    = (int)(($source_height - $src_size) / 2);

    $thumbnail = imagecreatetruecolor($width, $height);
    imagecopyresampled($thumbnail, $source_image, 0, 0, $src_x, $src_y, $width, $height, $src_size, $src_size);
    imagedestroy($source_image);
    imagewebp($thumbnail, $destination_path, $quality);
    imagedestroy($thumbnail);
    return true;
}


// Function to create a thumbnail with height 200px while maintaining aspect ratio
function createTrainingThumbnail($source_path, $destination_path, $target_height, $quality) {
    list($source_width, $source_height, $source_type) = getimagesize($source_path);
    switch ($source_type) {
        case IMAGETYPE_JPEG:
            $source_image = imagecreatefromjpeg($source_path);
            break;
        case IMAGETYPE_PNG:
            $source_image = imagecreatefrompng($source_path);
            break;
        case IMAGETYPE_WEBP:
            $source_image = imagecreatefromwebp($source_path);
            break;
        default:
            // Log instead of outputting to keep JSON responses clean
            error_log('Unsupported image type for ' . $source_path);
            return false;
    }

    $aspect_ratio = $source_width / $source_height;
    $target_width = intval($target_height * $aspect_ratio); // Cast to integer

    $thumbnail = imagecreatetruecolor($target_width, intval($target_height)); // Cast to integer
    if (imagecopyresampled($thumbnail, $source_image, 0, 0, 0, 0, $target_width, $target_height, $source_width, $source_height)) {
        if (imagewebp($thumbnail, $destination_path, $quality)) {
            imagedestroy($source_image);
            imagedestroy($thumbnail);
            return true;
        } else {
            // Log instead of echoing to the output
            error_log('Failed to save thumbnail to ' . $destination_path);
        }
    } else {
        // Log instead of echoing to the output
        error_log('Failed to create thumbnail for ' . $source_path);
    }
    imagedestroy($source_image);
    imagedestroy($thumbnail);
    return false;
}








// Why an uploaded photo can't be used, in the page's language, or '' if it is fine (or wasn't sent).
function photoUploadProblem($file, $lang = 'en') {
    $messages = [
        'type' => [
            'en' => "We couldn't read this photo: %s. Please upload it as a JPG, PNG or WebP image.",
            'id' => "Kami tidak dapat membaca foto ini: %s. Silakan unggah sebagai gambar JPG, PNG, atau WebP.",
            'es' => "No pudimos leer esta foto: %s. Súbela como imagen JPG, PNG o WebP.",
            'fr' => "Nous n'avons pas pu lire cette photo : %s. Veuillez l'envoyer au format JPG, PNG ou WebP.",
        ],
        'size' => [
            'en' => "This photo is too large: %s. Please upload a smaller one.",
            'id' => "Foto ini terlalu besar: %s. Silakan unggah foto yang lebih kecil.",
            'es' => "Esta foto es demasiado grande: %s. Sube una más pequeña.",
            'fr' => "Cette photo est trop volumineuse : %s. Veuillez en envoyer une plus petite.",
        ],
        'failed' => [
            'en' => "This photo didn't finish uploading: %s. Please try again.",
            'id' => "Foto ini tidak selesai diunggah: %s. Silakan coba lagi.",
            'es' => "Esta foto no terminó de subirse: %s. Inténtalo de nuevo.",
            'fr' => "L'envoi de cette photo n'a pas abouti : %s. Veuillez réessayer.",
        ],
    ];

    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if ($error === UPLOAD_ERR_OK) {
        $info = @getimagesize($file['tmp_name']);
        if ($info && $info[0] > 0 && $info[1] > 0
            && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return '';
        }
        $reason = 'type';
    } elseif ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        $reason = 'size';
    } else {
        $reason = 'failed';
    }

    error_log("Photo upload refused ({$reason}, code {$error}, " . (int)($file['size'] ?? 0) . ' bytes, .'
        . preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION))) . ')');
    $text = $messages[$reason][$lang] ?? $messages[$reason]['en'];
    return sprintf($text, htmlspecialchars($file['name'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}


// Shrinks a JPG, PNG or WebP so neither side is longer than $maxDim and saves it as WebP.
// Returns false if the file isn't an image we can read, or can't be saved.
function resizeAndConvertToWebP($sourcePath, $targetPath, $maxDim, $compressionQuality) {
    // Check the contents, not the name: PHP's temporary upload files have no extension
    $info = @getimagesize($sourcePath);
    if (!$info || $info[0] < 1 || $info[1] < 1) {
        return false;
    }

    switch ($info[2]) {
        case IMAGETYPE_JPEG:
            $src = @imagecreatefromjpeg($sourcePath);
            break;
        case IMAGETYPE_PNG:
            $src = @imagecreatefrompng($sourcePath);
            break;
        case IMAGETYPE_WEBP:
            $src = @imagecreatefromwebp($sourcePath);
            break;
        default:
            return false;
    }
    if (!$src) {
        return false;
    }

    // Phones save photos sideways plus a note saying which way is up; WebP loses the note, so turn them here
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($sourcePath);
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 0] ?? 0;
        $turned = $angle ? imagerotate($src, $angle, 0) : false;
        if ($turned) {
            imagedestroy($src);
            $src = $turned;
        }
    }

    $width = imagesx($src);
    $height = imagesy($src);
    $scale = min(1, $maxDim / $width, $maxDim / $height);
    $newWidth = max(1, (int)round($width * $scale));
    $newHeight = max(1, (int)round($height * $scale));

    $dst = imagecreatetruecolor($newWidth, $newHeight);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    $saved = imagewebp($dst, $targetPath, $compressionQuality);

    imagedestroy($src);
    imagedestroy($dst);
    if (!$saved) {
        error_log('Could not save photo to ' . $targetPath);
    }
    return $saved;
}


// Function to resize original image to 1020px width and convert to WebP format
function resizeAndConvertTrainingToWebP($sourcePath, $targetPath, $maxWidth, $compressionQuality) {
    $fileType = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));

    // Correct orientation based on EXIF data for JPEGs only
    if ($fileType === 'jpeg' || $fileType === 'jpg') {
        correctImageOrientation($sourcePath);
    }

    list($width, $height, $type) = getimagesize($sourcePath);

    // Calculate new dimensions while maintaining aspect ratio
    if ($width > $maxWidth) {
        $newWidth = $maxWidth;
        $newHeight = intval(($height / $width) * $newWidth);
    } else {
        $newWidth = $width;
        $newHeight = $height;
    }

    // Initialize image source
    $src = null;
    switch ($type) {
        case IMAGETYPE_JPEG:
            $src = imagecreatefromjpeg($sourcePath);
            break;
        case IMAGETYPE_PNG:
            $src = imagecreatefrompng($sourcePath);
            break;
        default:
            // Log to server instead of outputting script tags
            error_log('Unsupported image type');
            return false;
    }

    if ($src) {
        // Create a true color image for the destination
        $dst = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);

        // Copy and resize the image
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        // Save the resized image as WebP
        if (imagewebp($dst, $targetPath, $compressionQuality)) {
            // Log to server instead of outputting script tags
            error_log('Image resized to: ' . $newWidth . 'px x ' . $newHeight . 'px and saved to ' . $targetPath);
        } else {
            // Log the failure instead of echoing script tags
            error_log('Failed to save image as WebP');
            imagedestroy($src);
            imagedestroy($dst);
            return false;
        }

        // Free up memory
        imagedestroy($src);
        imagedestroy($dst);

        // Verify the resized image
        list($newWidthVerified, $newHeightVerified) = getimagesize($targetPath);
        // Log verification info instead of echoing script tags
        error_log('Verified resized dimensions: ' . $newWidthVerified . 'px x ' . $newHeightVerified . 'px');
    } else {
        // Log instead of echoing to keep response clean
        error_log('Failed to create image resource');
        return false;
    }

    return true;
}









function correctImageOrientation($filepath) {
    $fileType = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if ($fileType !== 'jpeg' && $fileType !== 'jpg') {
        // Skip EXIF processing for non-JPEG files
        return;
    }

    $exif = @exif_read_data($filepath);  // Using error control operator to suppress errors
    if (!empty($exif['Orientation'])) {
        $image = imagecreatefromjpeg($filepath);
        if (!$image) return;  // Ensure the image was successfully created

        switch ($exif['Orientation']) {
            case 3:
                $image = imagerotate($image, 180, 0);
                break;
            case 6:
                $image = imagerotate($image, -90, 0);
                break;
            case 8:
                $image = imagerotate($image, 90, 0);
                break;
        }
        imagejpeg($image, $filepath, 90); // Save corrected image
        imagedestroy($image);
    }
}


function deleteProject($projectId, $conn) {
    if ($conn->connect_error) {
        return "Connection failed: " . $conn->connect_error;
    }

    $deleteStmt = $conn->prepare("DELETE FROM tb_projects WHERE project_id = ?");
    $deleteStmt->bind_param("i", $projectId);
    if (!$deleteStmt->execute()) {
        return "Error deleting project: " . $deleteStmt->error;
    }
    $deleteStmt->close();
    return true;
}




if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'delete_training') {
    $training_id = (int)($_POST['training_id'] ?? 0);

    // This file is included by many pages, so the check has to live here
    require_once __DIR__ . '/../earthenAuth_helper.php';
    $auth_conn = $gobrik_conn ?? ($conn ?? null);
    if (!$auth_conn || !isLoggedIn() || !canManageTraining($auth_conn, $_SESSION['buwana_id'], $training_id)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You do not have permission to delete this training.']);
        exit;
    }

    $deleteResult = deleteTraining($training_id, $conn);
    if ($deleteResult === true) {
        // Simple JSON confirmation for AJAX handlers
        echo json_encode(['success' => true]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => $deleteResult]);
        exit;
    }
}



function deleteTraining($trainingId, $conn) {
    if ($conn->connect_error) {
        return "Connection failed: " . $conn->connect_error;
    }

    $deleteStmt = $conn->prepare("DELETE FROM tb_trainings WHERE training_id = ?");
    $deleteStmt->bind_param("i", $trainingId);
    if (!$deleteStmt->execute()) {
        return "Error deleting training: " . $deleteStmt->error;
    }
    $deleteStmt->close();
    return true;
}




function uploadTrainingImage($training_id, $photo_field, $file, $conn) {
    if ($file['error'] == UPLOAD_ERR_OK) {
        $file_tmp = $file['tmp_name'];
        $file_name = time() . "_" . basename($file['name']);
        $upload_path = "../uploads/trainings/" . $file_name;

        // Check if an old image exists and delete it before uploading the new one
        deleteTrainingImage($training_id, $photo_field, $conn);

        // Move the new uploaded file
        if (move_uploaded_file($file_tmp, $upload_path)) {
            // Update the database with the new image filename
            $update_query = "UPDATE tb_trainings SET $photo_field = ? WHERE training_id = ?";
            $stmt = $conn->prepare($update_query);
            $stmt->bind_param("si", $file_name, $training_id);
            $stmt->execute();
            $stmt->close();
            return true;
        }
    }
    return false;
}


/**
 * ✅ Function to delete a training image from the database and server
 */
function deleteTrainingImage($training_id, $photo_field, $gobrik_conn) {
    // ✅ Determine the corresponding thumbnail field
    $thumbnail_field = str_replace('_main', '_tmb', $photo_field);

    // ✅ Fetch existing file paths before deletion
    $sql_fetch = "SELECT {$photo_field}, {$thumbnail_field} FROM tb_trainings WHERE training_id = ?";
    $stmt_fetch = $gobrik_conn->prepare($sql_fetch);
    $stmt_fetch->bind_param("i", $training_id);
    $stmt_fetch->execute();
    $stmt_fetch->bind_result($photo_path, $thumbnail_path);
    $stmt_fetch->fetch();
    $stmt_fetch->close();

    // ✅ Delete the files from the server (if they exist)
    if (!empty($photo_path) && file_exists($photo_path)) {
        unlink($photo_path);
    }
    if (!empty($thumbnail_path) && file_exists($thumbnail_path)) {
        unlink($thumbnail_path);
    }

    // ✅ Update the database to set both fields to NULL
    $sql_update = "UPDATE tb_trainings SET {$photo_field} = NULL, {$thumbnail_field} = NULL WHERE training_id = ?";
    $stmt_update = $gobrik_conn->prepare($sql_update);
    $stmt_update->bind_param("i", $training_id);
    $stmt_update->execute();
    $stmt_update->close();
}


?>
