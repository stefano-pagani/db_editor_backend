<?php
// helpers/response.php

declare(strict_types=1);

/**
 * Invia una risposta JSON standardizzata e termina l'esecuzione.
 *
 * @param int   $code   Codice HTTP (200, 201, 400, 401, 404, 422, 500…)
 * @param mixed $data   Array o oggetto da serializzare in JSON
 */
function sendResponse(int $code, mixed $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Invia una risposta di errore standardizzata.
 *
 * @param int    $code    Codice HTTP di errore
 * @param string $message Messaggio leggibile per il client
 * @param array  $details Dettagli aggiuntivi opzionali (es. errori di validazione)
 */
function sendError(int $code, string $message, array $details = []): void
{
    $payload = ['error' => $message];
    if (!empty($details)) {
        $payload['details'] = $details;
    }
    sendResponse($code, $payload);
}

/**
 * Legge e decodifica il body JSON della richiesta.
 * Termina con 400 se il body non è JSON valido.
 *
 * @return array
 */
function getJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (empty($raw)) {
        sendError(400, 'Body della richiesta vuoto o mancante');
    }

    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        sendError(400, 'JSON non valido: ' . json_last_error_msg());
    }

    return $data;
}

/**
 * Valida che i campi obbligatori siano presenti nel body.
 * Restituisce un array di errori (vuoto se tutto ok).
 *
 * @param array $data     Dati del body
 * @param array $required Lista dei campi obbligatori
 * @return array          Lista degli errori trovati
 */
function validateRequired(array $data, array $required): array
{
    $errors = [];
    foreach ($required as $field) {
        if (!isset($data[$field]) || $data[$field] === '' || $data[$field] === null) {
            $errors[] = "Il campo '{$field}' è obbligatorio";
        }
    }
    return $errors;
}
