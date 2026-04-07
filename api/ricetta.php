<?php
// api/ricetta.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

$payload = requireAuth();
$db      = Database::connect();
$method  = $_SERVER['REQUEST_METHOD'];

// Parametri dal router
$id_prodotto   = isset($_GET['id'])     ? (int)$_GET['id']     : null;
$id_ingrediente = isset($_GET['ing_id']) ? (int)$_GET['ing_id'] : null;

if (!$id_prodotto) {
    sendError(400, 'ID prodotto mancante');
}

// ── Verifica che il prodotto esista ──────────────────────────────────────────

$stmtProd = $db->prepare("SELECT id, nome, id_classe FROM prodotti WHERE id = ?");
$stmtProd->execute([$id_prodotto]);
$prodotto = $stmtProd->fetch();

if (!$prodotto) {
    sendError(404, 'Prodotto non trovato');
}

// ── Dispatcher ────────────────────────────────────────────────────────────────

// Distingue tra ricetta e pool ingredienti disponibili
$isPool = str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), 'ingredienti-disponibili');

match(true) {
    $method === 'GET'    && $isPool                               => handlePool($db, $prodotto),
    $method === 'GET'    && !$isPool                              => handleGetRicetta($db, $id_prodotto),
    $method === 'POST'   && !$isPool && $id_ingrediente === null  => handleAddIngrediente($db, $prodotto, $payload),
    $method === 'DELETE' && !$isPool && $id_ingrediente !== null  => handleRemoveIngrediente($db, $id_prodotto, $id_ingrediente, $payload),
    default => sendError(405, 'Metodo non consentito')
};

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/prodotti/:id/ingredienti-disponibili
// Pool degli ingredienti per la classe del prodotto (pivot_classi_prodotti)
// ═════════════════════════════════════════════════════════════════════════════

function handlePool(PDO $db, array $prodotto): void
{
    // Se il prodotto non ha una classe, il pool è vuoto
    if (empty($prodotto['id_classe'])) {
        sendResponse(200, [
            'data'    => [],
            'message' => 'Il prodotto non ha una classe assegnata: nessun ingrediente disponibile',
        ]);
    }

    // Recupera tutti i prodotti nel pool della classe,
    // marcando quelli già presenti nella ricetta del prodotto corrente
    $stmt = $db->prepare("
        SELECT
            p.id,
            p.nome,
            p.unita_di_misura,
            p.costo,
            p.porzione_override,
            p.prezzo_override,
            p.attivo,
            vp.prezzo_totale        AS prezzo_calcolato,
            po.nome                 AS porzione_standard_nome,
            po.quantita             AS porzione_standard_quantita,
            -- Flag: 1 se l'ingrediente è già nella ricetta del prodotto
            CASE WHEN r.id_ingrediente IS NOT NULL THEN 1 ELSE 0 END AS gia_in_ricetta
        FROM pivot_classi_prodotti pcp
        INNER JOIN prodotti p               ON pcp.id_prodotto = p.id
        LEFT JOIN porzioni po               ON p.id_porzione_standard = po.id
        LEFT JOIN vista_prezzi_prodotti vp  ON p.id = vp.prodotto_id
        LEFT JOIN ricette r                 ON r.id_ingrediente = p.id
                                           AND r.id_prodotto = ?
        WHERE pcp.id_classe = ?
          AND p.id != ?          -- un prodotto non può essere ingrediente di se stesso
          AND p.attivo = 1
        ORDER BY p.nome
    ");
    $stmt->execute([$prodotto['id'], $prodotto['id_classe'], $prodotto['id']]);
    $pool = $stmt->fetchAll();

    // Separa disponibili e già in uso per comodità del client
    $disponibili  = array_values(array_filter($pool, fn($p) => !(int)$p['gia_in_ricetta']));
    $inRicetta    = array_values(array_filter($pool, fn($p) =>  (int)$p['gia_in_ricetta']));

    sendResponse(200, [
        'id_prodotto'      => $prodotto['id'],
        'nome_prodotto'    => $prodotto['nome'],
        'id_classe'        => $prodotto['id_classe'],
        'totale_pool'      => count($pool),
        'disponibili'      => $disponibili,
        'gia_in_ricetta'   => $inRicetta,
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/prodotti/:id/ricetta
// Ingredienti effettivamente associati al prodotto
// ═════════════════════════════════════════════════════════════════════════════

function handleGetRicetta(PDO $db, int $id_prodotto): void
{
    $stmt = $db->prepare("
        SELECT
            r.id                    AS id_ricetta,
            ing.id                  AS id_ingrediente,
            ing.nome,
            ing.unita_di_misura,
            ing.costo,
            ing.porzione_override,
            ing.prezzo_override,
            vp.prezzo_totale        AS prezzo_calcolato,
            po.nome                 AS porzione_standard_nome,
            po.quantita             AS porzione_standard_quantita,
            c.nome                  AS categoria_nome,
            c.ricarico_mul,
            c.ricarico_fisso
        FROM ricette r
        INNER JOIN prodotti ing             ON r.id_ingrediente = ing.id
        LEFT JOIN porzioni po               ON ing.id_porzione_standard = po.id
        LEFT JOIN categorie_merceologiche c ON ing.id_categoria_merceologica = c.id
        LEFT JOIN vista_prezzi_prodotti vp  ON ing.id = vp.prodotto_id
        WHERE r.id_prodotto = ?
        ORDER BY ing.nome
    ");
    $stmt->execute([$id_prodotto]);
    $ingredienti = $stmt->fetchAll();

    // Somma il contributo degli ingredienti al prezzo finale
    $totaleIngredienti = array_sum(array_column($ingredienti, 'prezzo_calcolato'));

    sendResponse(200, [
        'id_prodotto'        => $id_prodotto,
        'ingredienti'        => $ingredienti,
        'totale_ingredienti' => round((float)$totaleIngredienti, 2),
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// POST /api/prodotti/:id/ricetta
// Aggiunge un ingrediente alla ricetta del prodotto
// ═════════════════════════════════════════════════════════════════════════════

function handleAddIngrediente(PDO $db, array $prodotto, array $payload): void
{
    $d = getJsonBody();
    $errors = validateRequired($d, ['id_ingrediente']);
    if (!empty($errors)) {
        sendError(400, 'Dati mancanti', $errors);
    }

    $id_ingrediente = (int)$d['id_ingrediente'];
    $id_prodotto    = (int)$prodotto['id'];

    // 1. Verifica che l'ingrediente esista e sia attivo
    $stmtIng = $db->prepare("SELECT id, nome, id_classe, attivo FROM prodotti WHERE id = ?");
    $stmtIng->execute([$id_ingrediente]);
    $ingrediente = $stmtIng->fetch();

    if (!$ingrediente) {
        sendError(404, 'Ingrediente non trovato');
    }
    if (!(int)$ingrediente['attivo']) {
        sendError(422, "Il prodotto '{$ingrediente['nome']}' è disattivato e non può essere usato come ingrediente");
    }

    // 2. Un prodotto non può essere ingrediente di se stesso
    if ($id_ingrediente === $id_prodotto) {
        sendError(422, 'Un prodotto non può essere ingrediente di se stesso');
    }

    // 3. Verifica che l'ingrediente sia nel pool della classe del prodotto
    if (!empty($prodotto['id_classe'])) {
        $stmtPool = $db->prepare("
            SELECT 1 FROM pivot_classi_prodotti
            WHERE id_classe = ? AND id_prodotto = ?
            LIMIT 1
        ");
        $stmtPool->execute([$prodotto['id_classe'], $id_ingrediente]);
        if (!$stmtPool->fetch()) {
            sendError(422, "'{$ingrediente['nome']}' non appartiene al pool della classe di questo prodotto");
        }
    }

    // 4. Evita duplicati
    $stmtDup = $db->prepare("
        SELECT 1 FROM ricette WHERE id_prodotto = ? AND id_ingrediente = ? LIMIT 1
    ");
    $stmtDup->execute([$id_prodotto, $id_ingrediente]);
    if ($stmtDup->fetch()) {
        sendError(409, "'{$ingrediente['nome']}' è già presente nella ricetta");
    }

    // 5. Inserimento
    $stmtIns = $db->prepare("INSERT INTO ricette (id_prodotto, id_ingrediente) VALUES (?, ?)");
    $stmtIns->execute([$id_prodotto, $id_ingrediente]);

    // Restituisce la ricetta aggiornata
    handleGetRicetta($db, $id_prodotto);
}

// ═════════════════════════════════════════════════════════════════════════════
// DELETE /api/prodotti/:id/ricetta/:ing_id
// Rimuove un ingrediente dalla ricetta
// ═════════════════════════════════════════════════════════════════════════════

function handleRemoveIngrediente(PDO $db, int $id_prodotto, int $id_ingrediente, array $payload): void
{
    $stmt = $db->prepare("
        DELETE FROM ricette WHERE id_prodotto = ? AND id_ingrediente = ?
    ");
    $stmt->execute([$id_prodotto, $id_ingrediente]);

    if ($stmt->rowCount() === 0) {
        sendError(404, 'Associazione ricetta non trovata');
    }

    // Restituisce la ricetta aggiornata
    handleGetRicetta($db, $id_prodotto);
}
