<?php
// index.php — Router principale (entry point unico)

declare(strict_types=1);

// Buffer di output: cattura qualsiasi output spurio
ob_start();

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers/response.php';
require_once __DIR__ . '/middleware/auth.php';

// Intercetta errori fatali e li restituisce come JSON leggibile
set_exception_handler(function (Throwable $e) {
    ob_end_clean(); // svuota qualsiasi output bufferizzato prima di scrivere
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error'   => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
        'trace'   => $e->getTraceAsString(),
    ]);
    exit;
});
set_error_handler(function ($severity, $message, $file, $line) {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

// ── Header globali ────────────────────────────────────────────────────────────

header('Content-Type: application/json; charset=utf-8');

// CORS
$allowedOrigin = $_ENV['CORS_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400'); // Cache preflight per 24h

// Risponde subito alle preflight OPTIONS (richieste CORS del browser)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Intestazioni di sicurezza
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

// ── Routing ───────────────────────────────────────────────────────────────────

// Estrae il path pulito dalla request URI (rimuove query string e prefisso base)
$basePath   = '/blue_backend';      // index.php è alla root del progetto
$requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Rimuove il basePath e normalizza: elimina slash finale, aggiunge slash iniziale
$path       = '/' . trim(str_replace($basePath, '', $requestUri), '/');

// Metodo HTTP
$method = $_SERVER['REQUEST_METHOD'];

// ── Tabella di routing ────────────────────────────────────────────────────────
// Formato: ['METODO', '/pattern', 'file_handler']
// I segmenti :id vengono catturati e passati come $_GET['id']

$routes = [
    // Auth (pubblica)
    ['POST',   '/login',                                    'api/login.php'],
    ['POST',   '/refresh-token',                            'api/refresh_token.php'],
    ['POST',   '/logout',                                   'api/logout.php'],

    // Prodotti
    ['GET',    '/prodotti',                                 'api/prodotti.php'],
    ['POST',   '/prodotti',                                 'api/prodotti.php'],
    ['GET',    '/prodotti/:id',                             'api/prodotti.php'],
    ['PUT',    '/prodotti/:id',                             'api/prodotti.php'],
    ['DELETE', '/prodotti/:id',                             'api/prodotti.php'],
    ['GET',    '/prodotti/:id/prezzo',                      'api/prodotti.php'],

    // Ricette (ingredienti del prodotto)
    ['GET',    '/prodotti/:id/ricetta',                     'api/ricetta.php'],
    ['POST',   '/prodotti/:id/ricetta',                     'api/ricetta.php'],
    ['DELETE', '/prodotti/:id/ricetta/:ing_id',             'api/ricetta.php'],

    // Ingredienti disponibili (pool dalla pivot_classi_prodotti)
    ['GET',    '/prodotti/:id/ingredienti-disponibili',     'api/ricetta.php'],

    // Pivot classi-prodotti
    ['GET',    '/pivot-classi-prodotti',                    'api/pivot_classi_prodotti.php'],
    ['POST',   '/pivot-classi-prodotti',                    'api/pivot_classi_prodotti.php'],
    ['DELETE', '/pivot-classi-prodotti/:id',                'api/pivot_classi_prodotti.php'],

    // Lookup (GET attivo, scrittura restituisce 503 — pronta per CRUD futuro)
    ['GET',    '/lookup/:resource',                         'api/lookup.php'],
    ['POST',   '/lookup/:resource',                         'api/lookup.php'],
    ['PUT',    '/lookup/:resource',                         'api/lookup.php'],
    ['DELETE', '/lookup/:resource',                         'api/lookup.php'],

    // Prezzi (vista ufficiale)
    ['GET',    '/prezzi',                                   'api/prezzi.php'],
];

// ── Dispatcher ────────────────────────────────────────────────────────────────

$matched = false;

foreach ($routes as [$routeMethod, $routePattern, $handler]) {

    if ($method !== $routeMethod) continue;

    // Converte il pattern in regex catturando i segmenti :nome
    $regex = preg_replace('/:([a-z_]+)/', '(?P<$1>[^/]+)', $routePattern);
    $regex = '#^' . $regex . '$#';

    if (preg_match($regex, $path, $matches)) {
        // Inserisce i parametri catturati in $_GET
        foreach ($matches as $key => $value) {
            if (is_string($key)) {
                $_GET[$key] = $value;
            }
        }

        $matched = true;
        $handlerPath = __DIR__ . '/' . $handler;

        if (!file_exists($handlerPath)) {
            sendError(500, "Handler non trovato: {$handler}");
        }

        require $handlerPath;
        break;
    }
}

if (!$matched) {
    sendError(404, "Endpoint non trovato: {$method} {$path}");
}