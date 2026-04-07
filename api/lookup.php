<?php
// api/lookup.php
// Espone le tabelle di configurazione in sola lettura per popolare i <select> del client.
// La scrittura è disabilitata oggi ma l'architettura è pronta per abilitarla in futuro.

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

requireAuth();

$db       = Database::connect();
$method   = $_SERVER['REQUEST_METHOD'];
$resource = $_GET['resource'] ?? '';

// ── Whitelist risorse disponibili ─────────────────────────────────────────────

const LOOKUP_CONFIG = [

    'categorie' => [
        'table'        => 'categorie_merceologiche',
        'query'        => "
            SELECT
                c.id,
                c.nome,
                c.id_padre,
                padre.nome  AS nome_padre,
                c.ricarico_mul,
                c.ricarico_fisso
            FROM categorie_merceologiche c
            LEFT JOIN categorie_merceologiche padre ON c.id_padre = padre.id
            ORDER BY padre.nome, c.nome
        ",
        'tree'         => true,
        'parent_field' => 'id_padre',   // campo padre esplicito
    ],

    'classi' => [
        'table'        => 'classi',
        'query'        => "SELECT id, nome FROM classi ORDER BY nome",
        'tree'         => false,
        'parent_field' => null,
    ],

    'partite' => [
        'table'        => 'partite',
        'query'        => "
            SELECT
                p.id,
                p.nome,
                p.id_parent,
                padre.nome AS nome_padre
            FROM partite p
            LEFT JOIN partite padre ON p.id_parent = padre.id
            ORDER BY padre.nome, p.nome
        ",
        'tree'         => true,
        'parent_field' => 'id_parent',  // campo padre esplicito
    ],

    'porzioni' => [
        'table'        => 'porzioni',
        'query'        => "SELECT id, nome, quantita FROM porzioni ORDER BY nome",
        'tree'         => false,
        'parent_field' => null,
    ],
];

// ── Validazione risorsa ───────────────────────────────────────────────────────

if (!array_key_exists($resource, LOOKUP_CONFIG)) {
    $disponibili = implode(', ', array_keys(LOOKUP_CONFIG));
    sendError(404, "Risorsa '{$resource}' non trovata. Risorse disponibili: {$disponibili}");
}

$config = LOOKUP_CONFIG[$resource];

// ── Routing per metodo ────────────────────────────────────────────────────────

match($method) {
    'GET'                          => handleGet($db, $config, $resource),
    'POST', 'PUT', 'DELETE'        => handleWriteDisabled($resource),
    default                        => sendError(405, 'Metodo non consentito'),
};

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/lookup/:resource
// ═════════════════════════════════════════════════════════════════════════════

function handleGet(PDO $db, array $config, string $resource): void
{
    $stmt = $db->query($config['query']);
    $rows = $stmt->fetchAll();

    // Per le risorse con struttura ad albero, costruisce la gerarchia
    $data = $config['tree'] ? buildTree($rows, $config['parent_field']) : $rows;

    sendResponse(200, [
        'resource' => $resource,
        'data'     => $data,
        'totale'   => count($rows),
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// Costruisce una struttura ad albero da una lista piatta con id_padre/id_parent
// ═════════════════════════════════════════════════════════════════════════════

function buildTree(array $rows, string $parentField): array
{
    if (empty($rows)) return [];

    $radici = [];
    $figli  = [];

    foreach ($rows as $row) {
        $parentId = $row[$parentField];
        if ($parentId === null) {
            $radici[] = array_merge($row, ['figli' => []]);
        } else {
            $figli[$parentId][] = $row;
        }
    }

    // Associa i figli ai rispettivi genitori
    foreach ($radici as &$radice) {
        $radice['figli'] = $figli[$radice['id']] ?? [];
    }

    // Elementi orfani (padre definito ma non trovato) — li aggiunge in coda
    $idRadici = array_column($radici, 'id');
    foreach ($figli as $parentId => $gruppo) {
        if (!in_array($parentId, $idRadici)) {
            foreach ($gruppo as $figlio) {
                $radici[] = array_merge($figlio, ['figli' => []]);
            }
        }
    }

    return $radici;
}

// ═════════════════════════════════════════════════════════════════════════════
// POST / PUT / DELETE — Disabilitati, pronti per abilitazione futura
// ═════════════════════════════════════════════════════════════════════════════

function handleWriteDisabled(string $resource): void
{
    sendResponse(503, [
        'error'       => 'Gestione lookup non disponibile via API',
        'resource'    => $resource,
        'message'     => 'Usa phpMyAdmin per modificare questa tabella.',
        'future_note' => 'Questa funzionalità è pianificata per una versione futura del sistema.',
    ]);
}