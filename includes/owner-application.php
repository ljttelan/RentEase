<?php

function inspectOwnerApplicationUpload(array $file, string $label, int $maxSize = 5242880): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException($label . ' must be 5 MB or smaller.');
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('Upload both your government ID and proof of ownership.');
        }
        throw new InvalidArgumentException('The ' . strtolower($label) . ' could not be uploaded. Try again.');
    }

    if (
        !isset($file['tmp_name'], $file['size'])
        || !is_string($file['tmp_name'])
        || (int) $file['size'] < 1
        || (int) $file['size'] > $maxSize
        || !is_uploaded_file($file['tmp_name'])
    ) {
        throw new InvalidArgumentException($label . ' must be a valid file no larger than 5 MB.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowedTypes = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (!isset($allowedTypes[$mimeType])) {
        throw new InvalidArgumentException($label . ' must be a PDF, JPEG, or PNG file.');
    }

    if ($mimeType === 'application/pdf') {
        $handle = fopen($file['tmp_name'], 'rb');
        $signature = $handle ? fread($handle, 5) : false;
        if ($handle) {
            fclose($handle);
        }
        if ($signature !== '%PDF-') {
            throw new InvalidArgumentException($label . ' is not a valid PDF document.');
        }
    } else {
        $imageDetails = @getimagesize($file['tmp_name']);
        if (
            !$imageDetails
            || $imageDetails['mime'] !== $mimeType
            || $imageDetails[0] * $imageDetails[1] > 40000000
        ) {
            throw new InvalidArgumentException($label . ' must be a valid JPEG or PNG image.');
        }
    }

    return [
        'tmp_name' => $file['tmp_name'],
        'extension' => $allowedTypes[$mimeType],
    ];
}

function ownerApplicationStorageDirectory(): string
{
    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($documentRoot === false) {
        throw new RuntimeException('Private document storage is not configured.');
    }

    return dirname($documentRoot)
        . DIRECTORY_SEPARATOR . 'rentease-private'
        . DIRECTORY_SEPARATOR . 'owner-verification';
}

function storeOwnerApplicationDocuments(array $files): array
{
    $documents = [
        'government_id_file' => inspectOwnerApplicationUpload(
            $files['government_id'] ?? [],
            'Government ID'
        ),
        'ownership_proof_file' => inspectOwnerApplicationUpload(
            $files['ownership_proof'] ?? [],
            'Proof of ownership'
        ),
    ];
    $directory = ownerApplicationStorageDirectory();
    if (
        !is_dir($directory)
        && !mkdir($directory, 0700, true)
        && !is_dir($directory)
    ) {
        throw new RuntimeException('The private document directory could not be created.');
    }

    $storedFiles = [];
    try {
        foreach ($documents as $key => $document) {
            $filename = bin2hex(random_bytes(16)) . '.' . $document['extension'];
            $destination = $directory . DIRECTORY_SEPARATOR . $filename;
            if (!move_uploaded_file($document['tmp_name'], $destination)) {
                throw new RuntimeException('A verification document could not be saved.');
            }
            $storedFiles[$key] = $filename;
        }
    } catch (Throwable $exception) {
        deleteOwnerApplicationDocuments($storedFiles);
        throw $exception;
    }

    return $storedFiles;
}

function deleteOwnerApplicationDocuments(array $filenames): void
{
    $directory = ownerApplicationStorageDirectory();
    foreach ($filenames as $filename) {
        if (
            !is_string($filename)
            || !preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpg|png)\z/', $filename)
        ) {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (is_file($path) && !unlink($path)) {
            error_log('RentEase could not delete a reviewed owner verification document.');
        }
    }
}
