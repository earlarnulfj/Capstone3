<?php
header('Content-Type: application/json');

try {
    require_once '../../config/database.php';
    require_once '../../models/inventory.php';
    require_once '../../models/supplier.php';
    require_once '../../models/inventory_variation.php';

    $db = (new Database())->getConnection();
    $inventory = new Inventory($db);
    $supplier = new Supplier($db);
    $invVar = new InventoryVariation($db);

    // Build supplier id->name map
    $suppliersStmt = $supplier->readAll();
    $supplierMap = [];
    while ($row = $suppliersStmt->fetch(PDO::FETCH_ASSOC)) {
        $supplierMap[$row['id']] = $row['name'];
    }

    // Read ALL inventory items - show all products including newly added ones
    $query = "SELECT i.*, s.name as supplier_name
              FROM inventory i
              LEFT JOIN suppliers s ON i.supplier_id = s.id
              WHERE COALESCE(i.is_deleted, 0) = 0
              ORDER BY i.last_updated DESC, i.name";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $items = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Skip archived (soft-deleted) items if column exists
        if (!empty($row['is_deleted']) && intval($row['is_deleted']) === 1) {
            continue;
        }

        // Compute variations, prices, and AVAILABLE stocks (orders minus sales, with safe fallbacks)
        $variationList = [];
        $variationPrices = [];
        $variationStocks = [];
        $unitType = 'per piece';
        try {
            $varsRows = $invVar->getByInventory((int)$row['id']);
            if (!empty($varsRows)) {
                foreach ($varsRows as $vr) {
                    $variationList[] = (string)$vr['variation'];
                    if (isset($vr['unit_price']) && $vr['unit_price'] !== null && $vr['unit_price'] !== '') {
                        $variationPrices[$vr['variation']] = (float)$vr['unit_price'];
                    }
                }
                if (isset($varsRows[0]['unit_type']) && $varsRows[0]['unit_type'] !== '') {
                    $unitType = strtolower($varsRows[0]['unit_type']);
                }
            }
        } catch (Throwable $e) {
            $varsRows = [];
        }

        // Determine if there are completed orders for this inventory
        $hasCompleted = false;
        try {
            $chk = $db->prepare("SELECT COUNT(*) AS cnt FROM admin_orders WHERE inventory_id = ? AND confirmation_status = 'completed'");
            $chk->execute([(int)$row['id']]);
            $hasCompleted = ((int)($chk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0)) > 0;
        } catch (Throwable $e) { $hasCompleted = false; }

        $orderVariationList = [];
        try {
            if ($hasCompleted) {
                // Use completed orders as source of ordered quantities per variation
                $vstmt = $db->prepare("SELECT variation, SUM(quantity) AS total_ordered_qty
                                       FROM admin_orders
                                       WHERE inventory_id = ? AND confirmation_status='completed'
                                         AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null'
                                       GROUP BY variation");
                $vstmt->execute([(int)$row['id']]);
                $orders = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($orders as $ov) {
                    $vk = trim((string)($ov['variation'] ?? ''));
                    if ($vk === '' || strtolower($vk) === 'null') continue;
                    $orderedQty = (int)($ov['total_ordered_qty'] ?? 0);
                    $orderVariationList[] = $vk;
                    $soldStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                    $soldStmt->execute([(int)$row['id'], $vk]);
                    $soldQty = (int)($soldStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                    $variationStocks[$vk] = max(0, $orderedQty - $soldQty);
                }
            } else {
                // Use variation table as source, subtract sales for safety
                $stockStmt = $db->prepare("SELECT variation, quantity FROM inventory_variations WHERE inventory_id = ?");
                $stockStmt->execute([(int)$row['id']]);
                while ($sr = $stockStmt->fetch(PDO::FETCH_ASSOC)) {
                    $vk = (string)$sr['variation'];
                    $baseQty = (int)$sr['quantity'];
                    $soldStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                    $soldStmt->execute([(int)$row['id'], $vk]);
                    $soldQty = (int)($soldStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                    $variationStocks[$vk] = max(0, $baseQty - $soldQty);
                }
            }
        } catch (Throwable $e) {
            // On error, fallback to raw variation stocks (no sales subtraction)
            try { $variationStocks = $invVar->getStocksMap((int)$row['id'], $unitType); } catch (Throwable $e2) { $variationStocks = []; }
        }

        // Compute available_total for badge convenience
        $availableTotal = 0;
        try {
            if (!empty($variationStocks)) {
                foreach ($variationStocks as $q) { $availableTotal += (int)$q; }
            } else {
                if ($hasCompleted) {
                    $baseStmt = $db->prepare("SELECT SUM(quantity) AS total_qty FROM admin_orders WHERE inventory_id = ? AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR LOWER(TRIM(variation))='null')");
                    $baseStmt->execute([(int)$row['id']]);
                    $orderedBase = (int)($baseStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);
                } else {
                    $baseInv = (int)($row['quantity'] ?? 0);
                    $orderedBase = $baseInv;
                }
                $soldBaseStmt = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = ? AND (variation IS NULL OR variation='' OR LOWER(TRIM(variation))='null')");
                $soldBaseStmt->execute([(int)$row['id']]);
                $soldBase = (int)($soldBaseStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                $availableTotal = max(0, $orderedBase - $soldBase);
            }
        } catch (Throwable $e) { $availableTotal = 0; }

        // Attach unified fields expected by supplier/products.php structure
        $row['variations'] = $variationList; // array of strings
        $row['variation_prices'] = $variationPrices; // map variation => price(float)
        $row['variation_stocks'] = $variationStocks; // map variation => stock(int)
        $row['order_variations'] = array_values(array_unique($orderVariationList));
        $row['unit_type'] = $unitType; // lower-case string
        $row['available_total'] = $availableTotal; // convenience for UI badges
        $row['supplier_name'] = isset($supplierMap[$row['supplier_id']]) ? $supplierMap[$row['supplier_id']] : 'Admin';
        // Remove any origin-related fields before output
        if (isset($row['source_type'])) { unset($row['source_type']); }
        $items[] = $row;
    }

    echo json_encode(['success' => true, 'data' => $items]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}