<?php
// api/refresh_token.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError(405, 'Metodo non consentito');
}

// ── Lettura e validazione body ───────────────────────────────────────────────

$data = getJsonBody();
$errors = validateRequired($data, ['refresh_token']);
if (!empty($errors)) {
    sendError(400, 'Dati mancanti', $errors);
}

$rawToken  = (string)$data['refresh_token'];
$tokenHash = hash('sha256', $rawToken);   // ri-hasha per confronto col DB

// ── Verifica refresh token ───────────────────────────────────────────────────

$db   = Database::connect();
$stmt = $db->prepare("
    SELECT rt.id, rt.user_id, rt.expires_at, rt.revoked,
           u.username, u.role, u.attivo
    FROM refresh_tokens rt
    INNER JOIN users u ON u.id = rt.user_id
    WHERE rt.token = ?
    LIMIT 1
");
$stmt->execute([$tokenHash]);
$record = $stmt->fetch();

// Token inesistente o manomesso
if (!$record) {
    sendError(401, 'Refresh token non valido');
}

// Token già revocato — possibile attacco di riutilizzo
// Revoca tutti i token dell'utente come misura di sicurezza
if ((int)$record['revoked'] === 1) {
    $stmtRevokeAll = $db->prepare("UPDATE refresh_tokens SET revoked = 1 WHERE user_id = ?");
    $stmtRevokeAll->execute([$record['user_id']]);
    sendError(401, 'Refresh token già utilizzato, effettua nuovamente il login');
}

// Token scaduto
if (strtotime($record['expires_at']) < time()) {
    sendError(401, 'Sessione scaduta, effettua nuovamente il login');
}

// Utente disabilitato
if ((int)$record['attivo'] === 0) {
    sendError(403, 'Account disabilitato');
}

// ── Rotazione token (refresh token rotation) ─────────────────────────────────
// Il vecchio token viene revocato e ne viene emesso uno nuovo.
// Questo limita la finestra di utilizzo anche se un token venisse rubato.

$stmtRevoke = $db->prepare("UPDATE refresh_tokens SET revoked = 1 WHERE id = ?");
$stmtRevoke->execute([$record['id']]);

$newRefreshToken = generateRefreshToken();
$newTokenHash    = hash('sha256', $newRefreshToken);
$expiresAt       = date('Y-m-d H:i:s', time() + (int)($_ENV['JWT_REFRESH_EXPIRY'] ?? 604800));

$stmtInsert = $db->prepare("
    INSERT INTO refresh_tokens (user_id, token, expires_at)
    VALUES (?, ?, ?)
");
$stmtInsert->execute([$record['user_id'], $newTokenHash, $expiresAt]);

// ── Emissione nuovo access token ─────────────────────────────────────────────

$newAccessToken = generateAccessToken((int)$record['user_id'], $record['role']);

sendResponse(200, [
    'access_token'  => $newAccessToken,
    'token_type'    => 'Bearer',
    'expires_in'    => (int)($_ENV['JWT_EXPIRY'] ?? 3600),
    'refresh_token' => $newRefreshToken,
]);
