<?php
include_once '../../config/session.php';
require_once '../../config/database.php';
require_once '../../models/inventory.php';
require_once '../../models/inventory_variation.php';

if (empty($_SESSION['admin']['user_id'])) {
    echo 'Unauthorized';
    exit();
}
if (($_SESSION['admin']['role'] ?? null) !== 'management') {
    echo 'Forbidden';
    exit();
}

$db = (new Database())->getConnection();
$inventory = new Inventory($db);
$invVar = new InventoryVariation($db);

$results = [];
function assertEq($a, $b, $label, &$results) { $results[] = [$label, ($a === $b) ? 'PASS' : ('FAIL: got ' . var_export($a,true) . ', expected ' . var_export($b,true))]; }
function cleanup(PDO $db) {
    try {
        $db->exec("DELETE FROM inventory_variations WHERE inventory_id IN (SELECT id FROM inventory WHERE name LIKE 'TEST INVENTORY REPORT%')");
        $db->exec("DELETE FROM inventory WHERE name LIKE 'TEST INVENTORY REPORT%'");
    } catch (Throwable $e) {}
}

cleanup($db);

try {
    // Create base inventory with unit_price that differs from some variants
    $stmt = $db->prepare("INSERT INTO inventory (sku, name, category, quantity, unit_price, reorder_threshold, location, is_deleted, last_updated) VALUES (:sku, :name, :cat, :qty, :price, 1, 'TEST', 0, NOW())");
    $stmt->execute([':sku'=>'TINV-001', ':name'=>'TEST INVENTORY REPORT ITEM', ':cat'=>'Test', ':qty'=>0, ':price'=>12.00]);
    $invId = (int)$db->lastInsertId();

    // Variants: two with same price 10, one with price 15, one invalid negative to ensure clamping
    $invVar->createVariant($invId, 'A', 'per piece', 5, 10.00);
    $invVar->createVariant($invId, 'B', 'per piece', 3, 10.00);
    $invVar->createVariant($invId, 'C', 'per piece', 2, 15.00);
    $invVar->createVariant($invId, 'NEG', 'per piece', -4, -5.00);

    // Aggregate like reports.php
    $rows = $invVar->getByInventory($invId);
    $qtySum = array_sum(array_map(function($v){ return max(0,(int)($v['quantity'] ?? 0)); }, $rows));
    $prices = array_unique(array_filter(array_map(function($v){ $p = $v['unit_price'] ?? null; return is_numeric($p) && (float)$p > 0 ? (float)$p : null; }, $rows)));
    $unitPriceDisp = count($prices) === 1 ? (float)$prices[0] : 12.00; // fall back to base unit_price
    $totalValueCalc = 0.0; foreach ($rows as $v) { $q = max(0,(int)($v['quantity'] ?? 0)); $p = $v['unit_price'] ?? null; if (is_numeric($p) && (float)$p > 0) { $totalValueCalc += $q * (float)$p; } }
    $totalValueDisp = $totalValueCalc > 0 ? $totalValueCalc : 0.0;

    // Expected: qty=10, unit price fallback=12.00 because mixed, total value=110.00
    assertEq($qtySum, 10, 'Aggregated quantity from variations', $results);
    assertEq($unitPriceDisp, 12.00, 'Fallback unit price when mixed variant prices', $results);
    assertEq($totalValueDisp, 110.00, 'Aggregated total value from variations', $results);

    // Edge cases: zero quantity and negative prices
    $stmt2 = $db->prepare("INSERT INTO inventory (sku, name, category, quantity, unit_price, reorder_threshold, location, is_deleted, last_updated) VALUES (:sku, :name, :cat, :qty, :price, 1, 'TEST', 0, NOW())");
    $stmt2->execute([':sku'=>'TINV-002', ':name'=>'TEST INVENTORY REPORT ZERO', ':cat'=>'Test', ':qty'=>0, ':price'=>0.00]);
    $invId2 = (int)$db->lastInsertId();
    $invVar->createVariant($invId2, 'Z', 'per piece', 0, -1.00);
    $rows2 = $invVar->getByInventory($invId2);
    $qtySum2 = array_sum(array_map(function($v){ return max(0,(int)($v['quantity'] ?? 0)); }, $rows2));
    $prices2 = array_unique(array_filter(array_map(function($v){ $p = $v['unit_price'] ?? null; return is_numeric($p) && (float)$p > 0 ? (float)$p : null; }, $rows2)));
    $unitPriceDisp2 = count($prices2) === 1 ? (float)$prices2[0] : 0.00;
    $totalValueCalc2 = 0.0; foreach ($rows2 as $v) { $q = max(0,(int)($v['quantity'] ?? 0)); $p = $v['unit_price'] ?? null; if (is_numeric($p) && (float)$p > 0) { $totalValueCalc2 += $q * (float)$p; } }
    $totalValueDisp2 = $totalValueCalc2 > 0 ? $totalValueCalc2 : 0.0;
    assertEq($qtySum2, 0, 'Zero quantity variations aggregate to 0', $results);
    assertEq($unitPriceDisp2, 0.00, 'Negative price ignored, fallback 0', $results);
    assertEq($totalValueDisp2, 0.00, 'Total value zero with zero qty/invalid prices', $results);

} catch (Throwable $e) {
    $results[] = ['Unexpected error', 'FAIL: ' . $e->getMessage()];
}

header('Content-Type: text/plain');
foreach ($results as $r) { echo $r[0] . ': ' . $r[1] . "\n"; }

