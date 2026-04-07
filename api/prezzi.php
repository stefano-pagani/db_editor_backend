<?php
// api/prezzi.php
// Espone la vista ufficiale vista_prezzi_prodotti con filtri e ordinamento.

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError(405, 'Metodo non consentito');
}

$db = Database::connect();

// ── Filtri opzionali ──────────────────────────────────────────────────────────

$where  = ['1=1'];
$params = [];

// Filtro per nome prodotto (ricerca parziale)
if (!empty($_GET['nome'])) {
    $where[]  = 'vp.nome_prodotto LIKE ?';
    $params[] = '%' . $_GET['nome'] . '%';
}

// Filtro per categoria
if (isset($_GET['id_categoria']) && $_GET['id_categoria'] !== '') {
    $where[]  = 'p.id_categoria_merceologica = ?';
    $params[] = (int)$_GET['id_categoria'];
}

// Filtro per classe
if (isset($_GET['id_classe']) && $_GET['id_classe'] !== '') {
    $where[]  = 'p.id_classe = ?';
    $params[] = (int)$_GET['id_classe'];
}

// Filtro solo prodotti attivi (default: true)
$soloAttivi = ($_GET['solo_attivi'] ?? '1') !== '0';
if ($soloAttivi) {
    $where[]  = 'p.attivo = 1';
}

// Filtro solo prodotti in menu digitale
if (isset($_GET['in_menu_digitale']) && $_GET['in_menu_digitale'] !== '') {
    $where[]  = 'p.in_menu_digitale = ?';
    $params[] = (int)$_GET['in_menu_digitale'];
}

// Range di prezzo calcolato
if (isset($_GET['prezzo_min']) && $_GET['prezzo_min'] !== '') {
    $where[]  = 'vp.prezzo_totale >= ?';
    $params[] = (float)$_GET['prezzo_min'];
}
if (isset($_GET['prezzo_max']) && $_GET['prezzo_max'] !== '') {
    $where[]  = 'vp.prezzo_totale <= ?';
    $params[] = (float)$_GET['prezzo_max'];
}

// ── Ordinamento — whitelist ───────────────────────────────────────────────────

$allowedSort = ['nome_prodotto', 'prezzo_totale', 'categoria_nome', 'classe_nome'];
$sortBy  = in_array($_GET['sort'] ?? '', $allowedSort) ? $_GET['sort'] : 'nome_prodotto';
$sortDir = strtoupper($_GET['dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

$whereClause = implode(' AND ', $where);

// ── Query principale ──────────────────────────────────────────────────────────
// Arricchisce la vista con campi utili al pannello editor

$sql = "
    SELECT
        vp.prodotto_id,
        vp.nome_prodotto,
        vp.prezzo_totale        AS prezzo_calcolato,

        -- Indica se il prezzo è manuale o calcolato automaticamente
        CASE WHEN p.prezzo_override IS NOT NULL
             THEN 1 ELSE 0 END  AS prezzo_manuale,
        p.prezzo_override,

        -- Dettaglio costo base e ricarico per trasparenza
        p.costo                 AS costo_base,
        p.porzione_override,
        po.quantita             AS porzione_standard_quantita,
        po.nome                 AS porzione_standard_nome,

        -- Ricarico applicato dalla categoria
        c.nome                  AS categoria_nome,
        c.ricarico_mul,
        c.ricarico_fisso,

        -- Classe e partita per filtraggio
        cl.nome                 AS classe_nome,
        pt.nome                 AS partita_nome,

        p.attivo,
        p.in_menu_digitale,

        -- Conteggio ingredienti nella ricetta
        (SELECT COUNT(*) FROM ricette r WHERE r.id_prodotto = p.id) AS n_ingredienti

    FROM vista_prezzi_prodotti vp
    INNER JOIN prodotti p               ON p.id = vp.prodotto_id
    LEFT JOIN categorie_merceologiche c ON p.id_categoria_merceologica = c.id
    LEFT JOIN classi cl                 ON p.id_classe = cl.id
    LEFT JOIN partite pt                ON p.id_partita = pt.id
    LEFT JOIN porzioni po               ON p.id_porzione_standard = po.id
    WHERE {$whereClause}
    ORDER BY {$sortBy} {$sortDir}
";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$prezzi = $stmt->fetchAll();

// ── Statistiche aggregate (utili per il pannello di riepilogo) ────────────────

$totale        = count($prezzi);
$prezziValori  = array_column($prezzi, 'prezzo_calcolato');
$prezziValori  = array_filter($prezziValori, fn($v) => $v !== null);

$stats = [];
if (!empty($prezziValori)) {
    $stats = [
        'min'    => round((float)min($prezziValori), 2),
        'max'    => round((float)max($prezziValori), 2),
        'media'  => round(array_sum($prezziValori) / count($prezziValori), 2),
    ];
}

// Conta prodotti con prezzo manuale vs automatico
$manuali    = count(array_filter($prezzi, fn($p) => (int)$p['prezzo_manuale'] === 1));
$automatici = $totale - $manuali;

sendResponse(200, [
    'data'  => $prezzi,
    'meta'  => [
        'totale'              => $totale,
        'prezzi_automatici'   => $automatici,
        'prezzi_manuali'      => $manuali,
        'statistiche_prezzo'  => $stats,
    ],
]);
