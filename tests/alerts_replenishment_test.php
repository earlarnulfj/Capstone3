<?php
session_start();
$_SESSION['admin'] = ['user_id' => 1, 'role' => 'management'];
require_once __DIR__ . '/../config/database.php';
$db = (new Database())->getConnection();
function out($m){ echo $m . "\n"; }
try {
    $invStmt = $db->query("SELECT id, COALESCE(reorder_threshold,0) AS thr FROM inventory ORDER BY id ASC LIMIT 1");
    $invRow = $invStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invRow) { out('no inventory'); exit(1); }
    $invId = (int)$invRow['id'];
    $thr = (int)$invRow['thr'];
    if ($thr <= 0) { $thr = 1; }
    $db->exec("INSERT INTO alert_logs (inventory_id, alert_type, is_resolved) VALUES ($invId, 'low_stock', 0)");
    $aid = (int)$db->lastInsertId();
    $db->exec("INSERT INTO admin_orders (inventory_id, supplier_id, user_id, quantity, unit_price, is_automated, confirmation_status, unit_type) VALUES ($invId, 1, 1, " . ($thr + 1) . ", 1.00, 0, 'completed', 'per piece')");
    ob_start();
    include __DIR__ . '/../admin/alerts.php';
    ob_end_clean();
    $chk = $db->prepare("SELECT is_resolved FROM alert_logs WHERE id = :id");
    $chk->execute([':id'=>$aid]);
    $row = $chk->fetch(PDO::FETCH_ASSOC);
    $resolved = (int)($row['is_resolved'] ?? 0);
    out($resolved === 1 ? 'single_ok' : 'single_fail');
    $db->exec("INSERT INTO alert_logs (inventory_id, alert_type, is_resolved) VALUES ($invId, 'out_of_stock', 0)");
    $aid2 = (int)$db->lastInsertId();
    $db->exec("INSERT INTO admin_orders (inventory_id, supplier_id, user_id, quantity, unit_price, is_automated, confirmation_status, unit_type) VALUES ($invId, 1, 1, " . ($thr + 2) . ", 1.00, 0, 'completed', 'per piece')");
    ob_start();
    include __DIR__ . '/../admin/alerts.php';
    ob_end_clean();
    $chk2 = $db->prepare("SELECT is_resolved FROM alert_logs WHERE id = :id");
    $chk2->execute([':id'=>$aid2]);
    $row2 = $chk2->fetch(PDO::FETCH_ASSOC);
    $resolved2 = (int)($row2['is_resolved'] ?? 0);
    out($resolved2 === 1 ? 'bulk_ok' : 'bulk_fail');
} catch (Throwable $t) {
    out('err_' . $t->getMessage());
    exit(1);
}
