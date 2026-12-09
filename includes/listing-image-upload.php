<?php

function inspectListingImageUpload(?array $file, int $maxSize = 5242880): ?array
{
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('The photo could not be uploaded. Choose a file smaller than 5 MB and try again.');
    }
    if (
        !isset($file['tmp_name'], $file['size'])
        || (int) $file['size'] > $maxSize
        || !is_uploaded_file($file['tmp_name'])
    ) {
        throw new InvalidArgumentException('Choose an image file smaller than 5 MB.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $imageDetails = @getimagesize($file['tmp_name']);
    $allowedImages = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (
        !isset($allowedImages[$mimeType])
        || !$imageDetails
        || $imageDetails['mime'] !== $mimeType
        || $imageDetails[0] * $imageDetails[1] > 40000000
    ) {
        throw new InvalidArgumentException('Choose a valid JPEG, PNG, or WebP image smaller than 5 MB.');
    }

    return [
        'tmp_name' => $file['tmp_name'],
        'extension' => $allowedImages[$mimeType],
    ];
}

function saveListingImageUpload(array $image): array
{
    $uploadDirectory = dirname(__DIR__) . '/uploads/listings';
    if (
        !is_dir($uploadDirectory)
        && !mkdir($uploadDirectory, 0755, true)
        && !is_dir($uploadDirectory)
    ) {
        throw new RuntimeException('The listing image directory could not be created.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $image['extension'];
    $destination = $uploadDirectory . '/' . $filename;
    if (!move_uploaded_file($image['tmp_name'], $destination)) {
        throw new RuntimeException('The uploaded listing image could not be saved.');
    }

    return [
        'path' => 'uploads/listings/' . $filename,
        'destination' => $destination,
    ];
}
