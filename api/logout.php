<?php
// api/logout.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError(405, 'Metodo non consentito');
}

// L'access token deve essere valido per fare logout
$payload = requireAuth();

$data = getJsonBody();
$rawRefreshToken = isset($data['refresh_token']) ? (string)$data['refresh_token'] : null;

$db = Database::connect();

if ($rawRefreshToken) {
    // Logout da questo dispositivo: revoca solo il refresh token fornito
    $tokenHash  = hash('sha256', $rawRefreshToken);
    $stmt = $db->prepare("
        UPDATE refresh_tokens
        SET revoked = 1
        WHERE token = ? AND user_id = ?
    ");
    $stmt->execute([$tokenHash, $payload['uid']]);

    sendResponse(200, ['message' => 'Logout effettuato correttamente']);
} else {
    // Logout da tutti i dispositivi: revoca tutti i refresh token dell'utente
    $stmt = $db->prepare("UPDATE refresh_tokens SET revoked = 1 WHERE user_id = ?");
    $stmt->execute([$payload['uid']]);

    sendResponse(200, ['message' => 'Logout effettuato da tutti i dispositivi']);
}
