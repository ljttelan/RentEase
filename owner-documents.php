<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/owner-application.php';

if (!isset($_SESSION['user_id']) || !isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    http_response_code(403);
    exit('You are not allowed to view verification documents.');
}

$userId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
$documentType = (string) ($_GET['type'] ?? '');
if (!$userId || $userId < 1 || !in_array($documentType, ['identity', 'ownership'], true)) {
    http_response_code(404);
    exit('Document not found.');
}

$pdo = getDBConnection();
$statement = $pdo->prepare(
    "SELECT government_id_file, ownership_proof_file
     FROM owner_applications
     WHERE user_id = :user_id AND status = 'Pending'
     LIMIT 1"
);
$statement->execute(['user_id' => $userId]);
$application = $statement->fetch();
$filename = $application
    ? ($documentType === 'identity'
        ? $application['government_id_file']
        : $application['ownership_proof_file'])
    : null;

if (
    !is_string($filename)
    || !preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpg|png)\z/', $filename)
) {
    http_response_code(404);
    exit('Document not found.');
}

$path = ownerApplicationStorageDirectory() . DIRECTORY_SEPARATOR . $filename;
if (!is_file($path)) {
    http_response_code(404);
    exit('Document not found.');
}

$mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
    http_response_code(415);
    exit('This document type cannot be downloaded.');
}

$downloadName = $documentType === 'identity' ? 'government-id' : 'proof-of-ownership';
$extension = pathinfo($filename, PATHINFO_EXTENSION);
header('Content-Type: ' . $mimeType);
header('Content-Disposition: attachment; filename="' . $downloadName . '.' . $extension . '"');
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($path);
