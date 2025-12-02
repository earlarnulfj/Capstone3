<?php
require_once __DIR__ . '/../config/database.php';

function assertTrue($cond, $msg) {
    if (!$cond) { echo "FAIL: $msg\n"; exit(1); }
}

try {
    $db = (new Database())->getConnection();
    $db->beginTransaction();

    // Helper to compute available stock for an inventory id
    $computeAvailable = function(PDO $db, int $invId) {
        // Variation stocks: orders completed minus sales; fallback to inv_variations minus sales; else base minus sales
        $available = 0;
        // Check completed orders
        $hasCompleted = false;
        $chk = $db->prepare("SELECT COUNT(*) AS cnt FROM admin_orders WHERE inventory_id = ? AND confirmation_status = 'completed'");
        $chk->execute([$invId]);
        $hasCompleted = ((int)($chk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0)) > 0;

        if ($hasCompleted) {
            $vstmt = $db->prepare("SELECT variation, SUM(quantity) AS total_ordered_qty FROM admin_orders WHERE inventory_id = ? AND confirmation_status='completed' AND (variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null') GROUP BY variation");
            $vstmt->execute([$invId]);
            $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($vars as $ov) {
                $vk = (string)$ov['variation'];
                $orderedQty = (int)($ov['total_ordered_qty'] ?? 0);
                $soldStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                $soldStmt->execute([$invId, $vk]);
                $soldQty = (int)($soldStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                $available += max(0, $orderedQty - $soldQty);
            }
        }

        if ($available === 0) {
            // No variation available from orders; try variation table
            $stmt = $db->prepare("SELECT variation, quantity FROM inventory_variations WHERE inventory_id = ?");
            $stmt->execute([$invId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                foreach ($rows as $sr) {
                    $vk = (string)$sr['variation'];
                    $baseQty = (int)$sr['quantity'];
                    $soldStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                    $soldStmt->execute([$invId, $vk]);
                    $soldQty = (int)($soldStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                    $available += max(0, $baseQty - $soldQty);
                }
            } else {
                // Base inventory fallback
                $baseStmt = $db->prepare("SELECT quantity FROM inventory WHERE id = ?");
                $baseStmt->execute([$invId]);
                $baseQty = (int)($baseStmt->fetch(PDO::FETCH_ASSOC)['quantity'] ?? 0);
                $soldBaseStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND (variation IS NULL OR variation='' OR LOWER(TRIM(variation))='null')");
                $soldBaseStmt->execute([$invId]);
                $soldBase = (int)($soldBaseStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                $available = max(0, $baseQty - $soldBase);
            }
        }
        return $available;
    };

    // Case 1: Base inventory only
    $sku1 = 'TESTSKU_' . uniqid();
    $ins1 = $db->prepare("INSERT INTO inventory (sku, name, description, category, quantity, reorder_threshold, unit_type, unit_price, supplier_id, location, last_updated) VALUES (?, 'Test Item Base', '', 'TestCat', 10, 5, 'per piece', 0, NULL, 'TestLoc', NOW())");
    $ins1->execute([$sku1]);
    $invId1 = (int)$db->lastInsertId();

    $avail1 = $computeAvailable($db, $invId1);
    assertTrue($avail1 === 10, 'Base inventory initial availability should be 10');

    // Record sale of 3 (base)
    $db->prepare("INSERT INTO sales_transactions (inventory_id, user_id, quantity, total_amount, unit_type, variation, transaction_date) VALUES (?, NULL, 3, 0, 'per piece', NULL, NOW())")->execute([$invId1]);
    $avail1b = $computeAvailable($db, $invId1);
    assertTrue($avail1b === 7, 'After selling 3, availability should be 7');

    // Record sale of 7 -> out of stock
    $db->prepare("INSERT INTO sales_transactions (inventory_id, user_id, quantity, total_amount, unit_type, variation, transaction_date) VALUES (?, NULL, 7, 0, 'per piece', NULL, NOW())")->execute([$invId1]);
    $avail1c = $computeAvailable($db, $invId1);
    assertTrue($avail1c === 0, 'After selling remaining 7, availability should be 0');

    // Case 2: Variation inventory
    $sku2 = 'TESTSKU_' . uniqid();
    $ins2 = $db->prepare("INSERT INTO inventory (sku, name, description, category, quantity, reorder_threshold, unit_type, unit_price, supplier_id, location, last_updated) VALUES (?, 'Test Item Var', '', 'TestCat', 0, 2, 'per piece', 0, NULL, 'TestLoc', NOW())");
    $ins2->execute([$sku2]);
    $invId2 = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_variations (inventory_id, variation, unit_type, quantity, unit_price, last_updated) VALUES (?, 'Color:Red', 'per piece', 5, NULL, NOW())")->execute([$invId2]);

    $avail2 = $computeAvailable($db, $invId2);
    assertTrue($avail2 === 5, 'Variation initial availability should be 5');

    // Sell 2 of variation
    $db->prepare("INSERT INTO sales_transactions (inventory_id, user_id, quantity, total_amount, unit_type, variation, transaction_date) VALUES (?, NULL, 2, 0, 'per piece', 'Color:Red', NOW())")->execute([$invId2]);
    $avail2b = $computeAvailable($db, $invId2);
    assertTrue($avail2b === 3, 'After selling 2 variation, availability should be 3');

    // Sell 3 remaining -> out of stock
    $db->prepare("INSERT INTO sales_transactions (inventory_id, user_id, quantity, total_amount, unit_type, variation, transaction_date) VALUES (?, NULL, 3, 0, 'per piece', 'Color:Red', NOW())")->execute([$invId2]);
    $avail2c = $computeAvailable($db, $invId2);
    assertTrue($avail2c === 0, 'After selling remaining 3 variation, availability should be 0');

    // Clean up
    $db->rollBack(); // discard test inserts to leave DB unchanged
    echo "PASS: Inventory availability tests succeeded\n";
    exit(0);

} catch (Throwable $e) {
    echo "FAIL: " . $e->getMessage() . "\n";
    exit(1);
}