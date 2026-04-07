<?php
// middleware/auth.php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;

/**
 * Verifica il token JWT nell'header Authorization.
 * Termina con 401 se il token è assente, non valido o scaduto.
 *
 * @return array  Il payload decodificato del token
 */
function requireAuth(): array
{
    // Su Aruba FastCGI, getallheaders() non restituisce Authorization.
    // Lo leggiamo direttamente da $_SERVER in tutti i formati possibili.
    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
               ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
               ?? '';

    // Fallback: getallheaders() normalizzato in lowercase
    if (empty($authHeader)) {
        $headers      = getallheaders();
        $headersLower = array_change_key_case($headers, CASE_LOWER);
        $authHeader   = $headersLower['authorization'] ?? '';
    }

    if (empty($authHeader) || !str_starts_with($authHeader, 'Bearer ')) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Token di autenticazione mancante']);
        exit;
    }

    $token = substr($authHeader, 7);

    try {
        $decoded = JWT::decode(
            $token,
            new Key($_ENV['JWT_SECRET'], 'HS256')
        );
        return (array) $decoded;

    } catch (ExpiredException $e) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Token scaduto, effettua nuovamente il login']);
        exit;

    } catch (SignatureInvalidException $e) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Token non valido']);
        exit;

    } catch (\Exception $e) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Autenticazione fallita']);
        exit;
    }
}

/**
 * Genera un nuovo access token JWT.
 *
 * @param int    $userId ID dell'utente
 * @param string $role   Ruolo dell'utente (admin | staff)
 * @return string        Il token JWT firmato
 */
function generateAccessToken(int $userId, string $role): string
{
    $payload = [
        'iss'  => 'pub-backend',
        'iat'  => time(),
        'exp'  => time() + (int)($_ENV['JWT_EXPIRY'] ?? 3600),
        'uid'  => $userId,
        'role' => $role,
    ];

    return JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256');
}

/**
 * Genera un refresh token opaco (stringa casuale sicura).
 * Deve essere salvato nel DB associato all'utente.
 *
 * @return string  Token esadecimale da 64 caratteri
 */
function generateRefreshToken(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Verifica che l'utente autenticato abbia il ruolo richiesto.
 * Termina con 403 se il ruolo non è sufficiente.
 *
 * @param array  $payload  Payload JWT decodificato da requireAuth()
 * @param string $required Ruolo minimo richiesto ('admin' | 'staff')
 */
function requireRole(array $payload, string $required): void
{
    $hierarchy = ['staff' => 1, 'admin' => 2];
    $userLevel     = $hierarchy[$payload['role'] ?? ''] ?? 0;
    $requiredLevel = $hierarchy[$required] ?? 99;

    if ($userLevel < $requiredLevel) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Permessi insufficienti per questa operazione']);
        exit;
    }
}