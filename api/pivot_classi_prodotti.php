<?php
// api/pivot_classi_prodotti.php
// Gestisce il pool di ingredienti disponibili per classe (pivot_classi_prodotti)

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

$payload = requireAuth();
$db      = Database::connect();
$method  = $_SERVER['REQUEST_METHOD'];
$id      = isset($_GET['id']) ? (int)$_GET['id'] : null;

match(true) {
    $method === 'GET'    && $id === null => handleList($db),
    $method === 'POST'   && $id === null => handleCreate($db, $payload),
    $method === 'DELETE' && $id !== null => handleDelete($db, $id, $payload),
    default => sendError(405, 'Metodo non consentito')
};

// ═════════════════════════════════════════════════════════════════════════════
// GET /api/pivot-classi-prodotti
// Lista delle associazioni classe ↔ prodotto, con filtri opzionali
// ═════════════════════════════════════════════════════════════════════════════

function handleList(PDO $db): void
{
    $where  = ['1=1'];
    $params = [];

    // Filtro per classe
    if (isset($_GET['id_classe']) && $_GET['id_classe'] !== '') {
        $where[]  = 'pcp.id_classe = ?';
        $params[] = (int)$_GET['id_classe'];
    }

    // Filtro per prodotto
    if (isset($_GET['id_prodotto']) && $_GET['id_prodotto'] !== '') {
        $where[]  = 'pcp.id_prodotto = ?';
        $params[] = (int)$_GET['id_prodotto'];
    }

    // Ricerca per nome prodotto
    if (!empty($_GET['nome_prodotto'])) {
        $where[]  = 'p.nome LIKE ?';
        $params[] = '%' . $_GET['nome_prodotto'] . '%';
    }

    $whereClause = implode(' AND ', $where);

    $stmt = $db->prepare("
        SELECT
            pcp.id,
            pcp.id_classe,
            cl.nome     AS classe_nome,
            pcp.id_prodotto,
            p.nome      AS prodotto_nome,
            p.unita_di_misura,
            p.attivo    AS prodotto_attivo,
            vp.prezzo_totale AS prezzo_calcolato
        FROM pivot_classi_prodotti pcp
        INNER JOIN classi cl                ON pcp.id_classe = cl.id
        INNER JOIN prodotti p               ON pcp.id_prodotto = p.id
        LEFT JOIN vista_prezzi_prodotti vp  ON p.id = vp.prodotto_id
        WHERE {$whereClause}
        ORDER BY cl.nome, p.nome
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Raggruppa per classe per comodità del client
    $grouped = [];
    foreach ($rows as $row) {
        $classeKey = $row['id_classe'];
        if (!isset($grouped[$classeKey])) {
            $grouped[$classeKey] = [
                'id_classe'   => $row['id_classe'],
                'classe_nome' => $row['classe_nome'],
                'prodotti'    => [],
            ];
        }
        $grouped[$classeKey]['prodotti'][] = [
            'id'               => $row['id'],
            'id_prodotto'      => $row['id_prodotto'],
            'prodotto_nome'    => $row['prodotto_nome'],
            'unita_di_misura'  => $row['unita_di_misura'],
            'prodotto_attivo'  => (int)$row['prodotto_attivo'],
            'prezzo_calcolato' => $row['prezzo_calcolato'],
        ];
    }

    sendResponse(200, [
        'data'   => array_values($grouped),
        'totale' => count($rows),
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// POST /api/pivot-classi-prodotti
// Aggiunge un prodotto al pool di una classe
// ═════════════════════════════════════════════════════════════════════════════

function handleCreate(PDO $db, array $payload): void
{
    $d = getJsonBody();
    $errors = validateRequired($d, ['id_classe', 'id_prodotto']);
    if (!empty($errors)) {
        sendError(400, 'Dati mancanti', $errors);
    }

    $id_classe   = (int)$d['id_classe'];
    $id_prodotto = (int)$d['id_prodotto'];

    // Verifica che la classe esista
    $stmtCl = $db->prepare("SELECT id, nome FROM classi WHERE id = ?");
    $stmtCl->execute([$id_classe]);
    $classe = $stmtCl->fetch();
    if (!$classe) {
        sendError(404, 'Classe non trovata');
    }

    // Verifica che il prodotto esista e sia attivo
    $stmtPr = $db->prepare("SELECT id, nome, attivo FROM prodotti WHERE id = ?");
    $stmtPr->execute([$id_prodotto]);
    $prodotto = $stmtPr->fetch();
    if (!$prodotto) {
        sendError(404, 'Prodotto non trovato');
    }
    if (!(int)$prodotto['attivo']) {
        sendError(422, "Il prodotto '{$prodotto['nome']}' è disattivato");
    }

    // Verifica assenza duplicati
    $stmtDup = $db->prepare("
        SELECT 1 FROM pivot_classi_prodotti
        WHERE id_classe = ? AND id_prodotto = ? LIMIT 1
    ");
    $stmtDup->execute([$id_classe, $id_prodotto]);
    if ($stmtDup->fetch()) {
        sendError(409, "'{$prodotto['nome']}' è già nel pool della classe '{$classe['nome']}'");
    }

    $stmtIns = $db->prepare("
        INSERT INTO pivot_classi_prodotti (id_classe, id_prodotto) VALUES (?, ?)
    ");
    $stmtIns->execute([$id_classe, $id_prodotto]);

    sendResponse(201, [
        'id'           => (int)$db->lastInsertId(),
        'id_classe'    => $id_classe,
        'classe_nome'  => $classe['nome'],
        'id_prodotto'  => $id_prodotto,
        'prodotto_nome'=> $prodotto['nome'],
        'message'      => "'{$prodotto['nome']}' aggiunto al pool della classe '{$classe['nome']}'",
    ]);
}

// ═════════════════════════════════════════════════════════════════════════════
// DELETE /api/pivot-classi-prodotti/:id
// Rimuove un prodotto dal pool di una classe
// ═════════════════════════════════════════════════════════════════════════════

function handleDelete(PDO $db, int $id, array $payload): void
{
    // Solo admin può modificare il pool
    requireRole($payload, 'admin');

    // Recupera il record prima di eliminarlo (per il messaggio di risposta)
    $stmtCheck = $db->prepare("
        SELECT pcp.id, cl.nome AS classe_nome, p.nome AS prodotto_nome
        FROM pivot_classi_prodotti pcp
        INNER JOIN classi cl   ON pcp.id_classe = cl.id
        INNER JOIN prodotti p  ON pcp.id_prodotto = p.id
        WHERE pcp.id = ?
    ");
    $stmtCheck->execute([$id]);
    $record = $stmtCheck->fetch();

    if (!$record) {
        sendError(404, 'Associazione non trovata');
    }

    // Avvisa se il prodotto è attualmente usato in qualche ricetta tramite questa classe
    $stmtUsed = $db->prepare("
        SELECT COUNT(*) FROM ricette r
        INNER JOIN prodotti prod_padre ON prod_padre.id = r.id_prodotto
                                      AND prod_padre.id_classe = (
                                          SELECT id_classe FROM pivot_classi_prodotti WHERE id = ?
                                      )
        WHERE r.id_ingrediente = (
            SELECT id_prodotto FROM pivot_classi_prodotti WHERE id = ?
        )
    ");
    $stmtUsed->execute([$id, $id]);
    $inUso = (int)$stmtUsed->fetchColumn();

    if ($inUso > 0) {
        sendError(409, implode(' ', [
            "'{$record['prodotto_nome']}' è attualmente usato come ingrediente in {$inUso}",
            $inUso === 1 ? 'ricetta.' : 'ricette.',
            "Rimuovilo prima dalle ricette che lo utilizzano.",
        ]));
    }

    $stmtDel = $db->prepare("DELETE FROM pivot_classi_prodotti WHERE id = ?");
    $stmtDel->execute([$id]);

    sendResponse(200, [
        'message' => "'{$record['prodotto_nome']}' rimosso dal pool della classe '{$record['classe_nome']}'",
    ]);
}
