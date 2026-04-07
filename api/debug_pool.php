<?php
// debug_pool.php — DA ELIMINARE DOPO IL TEST
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
header('Content-Type: application/json');

$db = Database::connect();
$id_prodotto = (int)($_GET['id'] ?? 0);

// Recupera classe del prodotto
$stmt = $db->prepare("SELECT id, nome, id_classe FROM prodotti WHERE id = ?");
$stmt->execute([$id_prodotto]);
$prodotto = $stmt->fetch();

// Conta righe nella pivot per quella classe
$stmtPivot = $db->prepare("SELECT * FROM pivot_classi_prodotti WHERE id_classe = ?");
$stmtPivot->execute([$prodotto['id_classe']]);
$pivot = $stmtPivot->fetchAll();

echo json_encode([
    'prodotto'       => $prodotto,
    'pivot_rows'     => $pivot,
    'pivot_count'    => count($pivot),
], JSON_PRETTY_PRINT);