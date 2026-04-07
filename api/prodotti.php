<?php
// api/prodotti.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

$payload = requireAuth();
$db      = Database::connect();
$method  = $_SERVER['REQUEST_METHOD'];
$id      = isset($_GET['id']) ? (int)$_GET['id'] : null;

// ── Dispatcher ────────────────────────────────────────────────────────────────

match(true) {
    $method === 'GET'    && $id === null => handleList($db),
    $method === 'GET'    && $id !== null => handleGet($db, $id),
    $method === 'POST'   && $id === null => handleCreate($db),
    $method === 'PUT'    && $id !== null => handleUpdate($db, $id),
    $method === 'DELETE' && $id !== null => handleDelete($db, $id, $payload),
    default => sendError(405, 'Metodo non consentito')
};

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/prodotti — Lista con filtri dinamici
// ═════════════════════════════════════════════════════════════════════════════

function handleList(PDO $db): void
{
    $where  = ['1=1'];
    $params = [];

    // Filtri su campi esatti
    $exactFilters = [
        'id_categoria_merceologica',
        'id_partita',
        'id_classe',
        'attivo',
        'in_menu_digitale',
        'unita_di_misura',
    ];
    foreach ($exactFilters as $field) {
        if (isset($_GET[$field]) && $_GET[$field] !== '') {
            $where[]  = "p.{$field} = ?";
            $params[] = $_GET[$field];
        }
    }

    // Filtro per nome (ricerca parziale)
    if (!empty($_GET['nome'])) {
        $where[]  = 'p.nome LIKE ?';
        $params[] = '%' . $_GET['nome'] . '%';
    }

    // Range di costo
    if (isset($_GET['costo_min']) && $_GET['costo_min'] !== '') {
        $where[]  = 'p.costo >= ?';
        $params[] = (float)$_GET['costo_min'];
    }
    if (isset($_GET['costo_max']) && $_GET['costo_max'] !== '') {
        $where[]  = 'p.costo <= ?';
        $params[] = (float)$_GET['costo_max'];
    }

    // Ordinamento — whitelist per prevenire SQL injection
    $allowedSort = ['nome', 'costo', 'id_categoria_merceologica', 'id_classe', 'attivo'];
    $sortBy  = in_array($_GET['sort'] ?? '', $allowedSort) ? $_GET['sort'] : 'nome';
    $sortDir = strtoupper($_GET['dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

    // Paginazione
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 50)));
    $offset  = ($page - 1) * $perPage;

    $whereClause = implode(' AND ', $where);

    // Conteggio totale (per la paginazione lato client)
    $stmtCount = $db->prepare("SELECT COUNT(*) FROM prodotti p WHERE {$whereClause}");
    $stmtCount->execute($params);
    $total = (int)$stmtCount->fetchColumn();

    // Query principale con JOIN alle lookup
    $sql = "
        SELECT
            p.id,
            p.nome,
            p.attivo,
            p.in_menu_digitale,
            p.costo,
            p.quantita_unitaria,
            p.unita_di_misura,
            p.porzione_override,
            p.prezzo_override,
            p.giacenza,
            p.scorta_minima,
            c.id   AS id_categoria,
            c.nome AS categoria_nome,
            pt.id  AS id_partita,
            pt.nome AS partita_nome,
            cl.id  AS id_classe,
            cl.nome AS classe_nome,
            po.id   AS id_porzione_standard,
            po.nome AS porzione_standard_nome,
            vp.prezzo_totale AS prezzo_calcolato
        FROM prodotti p
        LEFT JOIN categorie_merceologiche c ON p.id_categoria_merceologica = c.id
        LEFT JOIN partite  pt               ON p.id_partita = pt.id
        LEFT JOIN classi   cl               ON p.id_classe = cl.id
        LEFT JOIN porzioni po               ON p.id_porzione_standard = po.id
        LEFT JOIN vista_prezzi_prodotti vp  ON p.id = vp.prodotto_id
        WHERE {$whereClause}
        ORDER BY p.{$sortBy} {$sortDir}
        LIMIT ? OFFSET ?
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute([...$params, $perPage, $offset]);
    $prodotti = $stmt->fetchAll();

    sendResponse(200, [
        'data'        => $prodotti,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/prodotti/:id — Dettaglio prodotto con ricetta e prezzo calcolato
// ═════════════════════════════════════════════════════════════════════════════

function handleGet(PDO $db, int $id): void
{
    // Dati prodotto con JOIN lookup e prezzo dalla vista ufficiale
    $stmt = $db->prepare("
        SELECT
            p.*,
            c.nome            AS categoria_nome,
            c.ricarico_mul,
            c.ricarico_fisso,
            pt.nome           AS partita_nome,
            cl.nome           AS classe_nome,
            po.nome           AS porzione_standard_nome,
            po.quantita       AS porzione_standard_quantita,
            vp.prezzo_totale  AS prezzo_calcolato
        FROM prodotti p
        LEFT JOIN categorie_merceologiche c ON p.id_categoria_merceologica = c.id
        LEFT JOIN partite  pt               ON p.id_partita = pt.id
        LEFT JOIN classi   cl               ON p.id_classe = cl.id
        LEFT JOIN porzioni po               ON p.id_porzione_standard = po.id
        LEFT JOIN vista_prezzi_prodotti vp  ON p.id = vp.prodotto_id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $prodotto = $stmt->fetch();

    if (!$prodotto) {
        sendError(404, 'Prodotto non trovato');
    }

    // Ingredienti associati (ricetta corrente) con prezzo calcolato per ognuno
    $stmtRicetta = $db->prepare("
        SELECT
            r.id              AS id_ricetta,
            ing.id            AS id_ingrediente,
            ing.nome,
            ing.unita_di_misura,
            ing.costo,
            ing.porzione_override,
            ing.prezzo_override,
            vp.prezzo_totale  AS prezzo_calcolato
        FROM ricette r
        INNER JOIN prodotti ing             ON r.id_ingrediente = ing.id
        LEFT JOIN vista_prezzi_prodotti vp  ON ing.id = vp.prodotto_id
        WHERE r.id_prodotto = ?
        ORDER BY ing.nome
    ");
    $stmtRicetta->execute([$id]);
    $prodotto['ricetta'] = $stmtRicetta->fetchAll();

    sendResponse(200, $prodotto);
}

// ═════════════════════════════════════════════════════════════════════════════
// POST /api/prodotti — Creazione nuovo prodotto
// ═════════════════════════════════════════════════════════════════════════════

function handleCreate(PDO $db): void
{
    $d = getJsonBody();

    $errors = validateRequired($d, ['nome']);
    if (!empty($errors)) {
        sendError(400, 'Dati mancanti', $errors);
    }

    // Verifica unicità nome
    $stmtCheck = $db->prepare("SELECT id FROM prodotti WHERE nome = ? LIMIT 1");
    $stmtCheck->execute([trim($d['nome'])]);
    if ($stmtCheck->fetch()) {
        sendError(409, "Esiste già un prodotto con nome '{$d['nome']}'");
    }

    $stmt = $db->prepare("
        INSERT INTO prodotti (
            nome, id_categoria_merceologica, id_partita, id_classe,
            quantita_unitaria, unita_di_misura, costo,
            id_porzione_standard, porzione_override, prezzo_override,
            attivo, giacenza, scorta_minima, in_menu_digitale
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        trim($d['nome']),
        $d['id_categoria_merceologica']  ?? null,
        $d['id_partita']                 ?? null,
        $d['id_classe']                  ?? null,
        $d['quantita_unitaria']          ?? null,
        $d['unita_di_misura']            ?? null,
        isset($d['costo'])               ? (float)$d['costo'] : null,
        $d['id_porzione_standard']       ?? null,
        isset($d['porzione_override'])   ? (float)$d['porzione_override'] : null,
        isset($d['prezzo_override'])     ? (float)$d['prezzo_override'] : null,
        isset($d['attivo'])              ? (int)$d['attivo'] : 1,
        isset($d['giacenza'])            ? (float)$d['giacenza'] : null,
        isset($d['scorta_minima'])       ? (float)$d['scorta_minima'] : null,
        isset($d['in_menu_digitale'])    ? (int)$d['in_menu_digitale'] : 0,
    ]);

    $newId = (int)$db->lastInsertId();

    // Restituisce il prodotto appena creato (con prezzo calcolato)
    handleGet($db, $newId);
}

// ═════════════════════════════════════════════════════════════════════════════
// PUT /api/prodotti/:id — Aggiornamento prodotto
// ═════════════════════════════════════════════════════════════════════════════

function handleUpdate(PDO $db, int $id): void
{
    $d = getJsonBody();

    // Verifica esistenza
    $stmtCheck = $db->prepare("SELECT id, nome FROM prodotti WHERE id = ?");
    $stmtCheck->execute([$id]);
    if (!$stmtCheck->fetch()) {
        sendError(404, 'Prodotto non trovato');
    }

    $errors = validateRequired($d, ['nome']);
    if (!empty($errors)) {
        sendError(400, 'Dati mancanti', $errors);
    }

    // Verifica unicità nome (esclude il prodotto corrente)
    $stmtUniq = $db->prepare("SELECT id FROM prodotti WHERE nome = ? AND id != ? LIMIT 1");
    $stmtUniq->execute([trim($d['nome']), $id]);
    if ($stmtUniq->fetch()) {
        sendError(409, "Esiste già un altro prodotto con nome '{$d['nome']}'");
    }

    $stmt = $db->prepare("
        UPDATE prodotti SET
            nome                      = ?,
            id_categoria_merceologica = ?,
            id_partita                = ?,
            id_classe                 = ?,
            quantita_unitaria         = ?,
            unita_di_misura           = ?,
            costo                     = ?,
            id_porzione_standard      = ?,
            porzione_override         = ?,
            prezzo_override           = ?,
            attivo                    = ?,
            giacenza                  = ?,
            scorta_minima             = ?,
            in_menu_digitale          = ?
        WHERE id = ?
    ");
    $stmt->execute([
        trim($d['nome']),
        $d['id_categoria_merceologica']  ?? null,
        $d['id_partita']                 ?? null,
        $d['id_classe']                  ?? null,
        $d['quantita_unitaria']          ?? null,
        $d['unita_di_misura']            ?? null,
        isset($d['costo'])               ? (float)$d['costo'] : null,
        $d['id_porzione_standard']       ?? null,
        isset($d['porzione_override'])   ? (float)$d['porzione_override'] : null,
        isset($d['prezzo_override'])     ? (float)$d['prezzo_override'] : null,
        isset($d['attivo'])              ? (int)$d['attivo'] : 1,
        isset($d['giacenza'])            ? (float)$d['giacenza'] : null,
        isset($d['scorta_minima'])       ? (float)$d['scorta_minima'] : null,
        isset($d['in_menu_digitale'])    ? (int)$d['in_menu_digitale'] : 0,
        $id,
    ]);

    // Restituisce il prodotto aggiornato (con prezzo ricalcolato)
    handleGet($db, $id);
}

// ═════════════════════════════════════════════════════════════════════════════
// DELETE /api/prodotti/:id — Soft delete (solo admin)
// ═════════════════════════════════════════════════════════════════════════════

function handleDelete(PDO $db, int $id, array $payload): void
{
    // Solo gli admin possono disattivare prodotti
    requireRole($payload, 'admin');

    $stmt = $db->prepare("SELECT id, nome, attivo FROM prodotti WHERE id = ?");
    $stmt->execute([$id]);
    $prodotto = $stmt->fetch();

    if (!$prodotto) {
        sendError(404, 'Prodotto non trovato');
    }

    if ((int)$prodotto['attivo'] === 0) {
        sendError(409, "Il prodotto '{$prodotto['nome']}' è già disattivato");
    }

    // Soft delete: preserva integrità referenziale con ricette
    $stmtDel = $db->prepare("UPDATE prodotti SET attivo = 0 WHERE id = ?");
    $stmtDel->execute([$id]);

    sendResponse(200, [
        'message' => "Prodotto '{$prodotto['nome']}' disattivato correttamente",
        'id'      => $id,
    ]);
}
