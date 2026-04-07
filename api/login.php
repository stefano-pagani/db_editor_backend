<?php
// api/login.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

// Solo POST è accettato su questo endpoint
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError(405, 'Metodo non consentito');
}

// ── Lettura e validazione del body ───────────────────────────────────────────

$data = getJsonBody();

$errors = validateRequired($data, ['username', 'password']);
if (!empty($errors)) {
    sendError(400, 'Dati mancanti', $errors);
}

$username = trim((string)$data['username']);
$password = (string)$data['password'];

// Sanità minima: evita query su stringhe assurde
if (strlen($username) > 50 || strlen($password) > 200) {
    sendError(400, 'Credenziali non valide');
}

// ── Recupero utente dal DB ───────────────────────────────────────────────────

$db = Database::connect();

$stmt = $db->prepare("
    SELECT id, username, password_hash, role, attivo
    FROM users
    WHERE username = ?
    LIMIT 1
");
$stmt->execute([$username]);
$user = $stmt->fetch();

// Verifica credenziali — il messaggio è volutamente generico per non
// rivelare se lo username esiste o meno (prevenzione user enumeration)
if (!$user || !password_verify($password, $user['password_hash'])) {
    // Piccolo delay per mitigare brute force (anche senza rate limiter dedicato)
    usleep(random_int(200000, 400000)); // 200–400ms
    sendError(401, 'Credenziali non valide');
}

if ((int)$user['attivo'] === 0) {
    sendError(403, 'Account disabilitato, contatta l\'amministratore');
}

// ── Aggiornamento last_login_at ──────────────────────────────────────────────

$stmtUpdate = $db->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?");
$stmtUpdate->execute([$user['id']]);

// ── Generazione token ────────────────────────────────────────────────────────

$accessToken  = generateAccessToken((int)$user['id'], $user['role']);
$refreshToken = generateRefreshToken();

// Salva il refresh token nel DB (hash SHA-256 per non conservarlo in chiaro)
$tokenHash  = hash('sha256', $refreshToken);
$expiresAt  = date('Y-m-d H:i:s', time() + (int)($_ENV['JWT_REFRESH_EXPIRY'] ?? 604800));

// Revoca eventuali refresh token precedenti dello stesso utente
// (policy: un solo refresh token attivo per utente)
$stmtRevoke = $db->prepare("UPDATE refresh_tokens SET revoked = 1 WHERE user_id = ?");
$stmtRevoke->execute([$user['id']]);

// Inserisce il nuovo refresh token
$stmtInsert = $db->prepare("
    INSERT INTO refresh_tokens (user_id, token, expires_at)
    VALUES (?, ?, ?)
");
$stmtInsert->execute([$user['id'], $tokenHash, $expiresAt]);

// ── Risposta ─────────────────────────────────────────────────────────────────

sendResponse(200, [
    'access_token'  => $accessToken,
    'token_type'    => 'Bearer',
    'expires_in'    => (int)($_ENV['JWT_EXPIRY'] ?? 3600),
    'refresh_token' => $refreshToken,   // inviato al client in chiaro, poi dimenticato
    'user' => [
        'id'       => (int)$user['id'],
        'username' => $user['username'],
        'role'     => $user['role'],
    ],
]);
