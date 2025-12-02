<?php
// ====== Access control & dependencies (corrected) ======
include_once '../config/session.php';   // namespaced sessions (admin/staff)
require_once '../config/database.php';  // DB connection

// Load all model classes this page uses
require_once '../models/inventory.php';
require_once '../models/supplier.php';
require_once '../models/order.php';
require_once '../models/sales_transaction.php';
require_once '../models/alert_log.php';
require_once '../models/inventory_variation.php';
// If your dashboard uses more models, include them here with require_once

// ---- Admin auth guard (namespaced) ----
if (empty($_SESSION['admin']['user_id'])) {
    header("Location: ../login.php");
    exit();
}
if (($_SESSION['admin']['role'] ?? null) !== 'management') {
    header("Location: ../login.php");
    exit();
}

// ====== Helper functions for variation display and stock calculation ======
// Format variation for display: "Color:Red|Size:Small" -> "Red - Small" (matching alerts.php)
function formatVariationForDisplay($variation) {
    if (empty($variation)) return '';
    if (strpos($variation, '|') === false && strpos($variation, ':') === false) return $variation;
    
    $parts = explode('|', $variation);
    $values = [];
    foreach ($parts as $part) {
        $av = explode(':', trim($part), 2);
        if (count($av) === 2) {
            $values[] = trim($av[1]);
        } else {
            $values[] = trim($part);
        }
    }
    return implode(' - ', $values);
}

// Calculate current stock (matching alerts.php logic)
function computeCurrentStock(PDO $db, int $inventoryId, ?string $variation): array {
    $orderedQty = 0;
    $soldQty = 0;
    $unitType = null;
    $unitPrice = 0.0;
    if ($variation) {
        $stmt = $db->prepare("SELECT SUM(quantity) AS total_qty FROM admin_orders WHERE inventory_id = :inv_id AND confirmation_status = 'completed' AND variation = :variation");
        $stmt->execute([':inv_id' => $inventoryId, ':variation' => $variation]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $orderedQty = (int)($row['total_qty'] ?? 0);
        $stmt2 = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = :inv_id AND variation = :variation");
        $stmt2->execute([':inv_id' => $inventoryId, ':variation' => $variation]);
        $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
        $soldQty = (int)($row2['total_sold'] ?? 0);
        $stmt3 = $db->prepare("SELECT unit_type, unit_price FROM admin_orders WHERE inventory_id = :inv_id AND confirmation_status = 'completed' AND variation = :variation ORDER BY order_date DESC, id DESC LIMIT 1");
        $stmt3->execute([':inv_id' => $inventoryId, ':variation' => $variation]);
        $row3 = $stmt3->fetch(PDO::FETCH_ASSOC);
        if ($row3) { $unitType = $row3['unit_type'] ?? null; $unitPrice = (float)($row3['unit_price'] ?? 0); }
    } else {
        $stmt = $db->prepare("SELECT SUM(quantity) AS total_qty FROM admin_orders WHERE inventory_id = :inv_id AND confirmation_status = 'completed' AND (variation IS NULL OR variation = '' OR LOWER(TRIM(variation)) = 'null')");
        $stmt->execute([':inv_id' => $inventoryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $orderedQty = (int)($row['total_qty'] ?? 0);
        $stmt2 = $db->prepare("SELECT SUM(quantity) AS total_sold FROM sales_transactions WHERE inventory_id = :inv_id AND (variation IS NULL OR variation = '' OR LOWER(TRIM(variation)) = 'null')");
        $stmt2->execute([':inv_id' => $inventoryId]);
        $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
        $soldQty = (int)($row2['total_sold'] ?? 0);
        $stmt3 = $db->prepare("SELECT unit_type, unit_price FROM admin_orders WHERE inventory_id = :inv_id AND confirmation_status = 'completed' AND (variation IS NULL OR variation = '' OR LOWER(TRIM(variation)) = 'null') ORDER BY order_date DESC, id DESC LIMIT 1");
        $stmt3->execute([':inv_id' => $inventoryId]);
        $row3 = $stmt3->fetch(PDO::FETCH_ASSOC);
        if ($row3) { $unitType = $row3['unit_type'] ?? null; $unitPrice = (float)($row3['unit_price'] ?? 0); }
    }
    $stock = max(0, $orderedQty - $soldQty);
    return ['stock' => $stock, 'unit_type' => $unitType, 'unit_price' => $unitPrice];
}

// Check if alert_logs table has variation column
function alertsHasVariationColumn($db) {
    try {
        $stmt = $db->prepare("SELECT COUNT(*) AS cnt FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'alert_logs' AND column_name = 'variation'");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return isset($row['cnt']) ? ((int)$row['cnt'] > 0) : false;
    } catch (Exception $e) {
        return false;
    }
}

// ---- Instantiate dependencies ----
$db         = (new Database())->getConnection();
$inventory  = new Inventory($db);
$supplier   = new Supplier($db);
$order      = new Order($db);
$sales      = new SalesTransaction($db);
$alert      = new AlertLog($db);
$invVariation = new InventoryVariation($db);

// ====== (Keep your existing page logic below) ======
// From here down, keep your original code (queries, computations, HTML).
// For example, if you previously computed variables like $total_inventory,
// $total_suppliers, $pending_orders, etc., leave that logic as-is.


$sales     = new SalesTransaction($db);
$inventory = new Inventory($db);
$order     = new Order($db);
$supplier  = new Supplier($db);

// Default: last 30 days, sales report
$start_date  = date('Y-m-d', strtotime('-30 days'));
$end_date    = date('Y-m-d');
$report_type = 'sales';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['generate_report'])) {
        $start_date  = $_POST['start_date']  ?: $start_date;
        $end_date    = $_POST['end_date']    ?: $end_date;
        $report_type = $_POST['report_type'] ?: $report_type;
    }
    
    
}

$message = $message ?? '';
$messageType = $messageType ?? 'success';

// Gather report data
$report_data  = [];
$report_title = '';
switch ($report_type) {
    case 'sales':
        $stmt = $sales->getSalesReport($start_date, $end_date);
        $report_title = 'Sales Report';
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $report_data[] = $r;
        }
        break;
    case 'inventory':
        // Get inventory report and calculate actual stock/price values (matching inventory.php logic)
        $stmt = $inventory->getInventoryReport($start_date, $end_date);
        $report_title = 'Inventory Report';
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $invId = (int)($r['inventory_id'] ?? 0);
            $totalQuantity = 0;
            $totalValue = 0.0;
            $avgUnitPrice = 0.0;
            
            if ($invId > 0) {
                try {
                    // Calculate actual stock and prices from variations (matching inventory.php logic)
                    $item_id = $invId;
                    $invIds = [$item_id];
                    
                    // Check if has completed orders
                    $ordChk = $db->prepare("SELECT COUNT(*) as cnt FROM admin_orders WHERE inventory_id IN (" . implode(',', array_fill(0, count($invIds), '?')) . ") AND confirmation_status = 'completed'");
                    $ordChk->execute($invIds);
                    $hasCompleted = ((int)$ordChk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
                    
                    // Get variations from completed orders or inventory_variations
                    $vars = [];
                    if ($hasCompleted) {
                        $ph = implode(',', array_fill(0, count($invIds), '?'));
                        $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, SUM(quantity) as total_ordered_qty FROM admin_orders WHERE inventory_id IN ($ph) AND confirmation_status='completed' AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null' GROUP BY variation");
                        $vstmt->execute($invIds);
                        $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                    } else {
                        $ph = implode(',', array_fill(0, count($invIds), '?'));
                        $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, quantity as total_ordered_qty FROM inventory_variations WHERE inventory_id IN ($ph) AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null' AND quantity>0");
                        $vstmt->execute($invIds);
                        $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                    
                    // Calculate stock for each variation and accumulate
                    foreach ($vars as $orderVar) {
                        $varKey = trim((string)($orderVar['variation'] ?? ''));
                        if ($varKey === '' || strtolower($varKey) === 'null') continue;
                        
                        $orderedQty = (int)($orderVar['total_ordered_qty'] ?? 0);
                        $varPrice = (float)($orderVar['unit_price'] ?? 0);
                        
                        // Get sold quantity
                        $soldPh = implode(',', array_fill(0, count($invIds), '?'));
                        $soldStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($soldPh) AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                        $soldParams = array_merge($invIds, [$varKey]);
                        $soldStmt->execute($soldParams);
                        $soldRow = $soldStmt->fetch(PDO::FETCH_ASSOC);
                        $soldQty = (int)($soldRow['total_sold'] ?? 0);
                        
                        // Available stock = ordered - sold
                        $varStock = max(0, $orderedQty - $soldQty);
                        
                        // Accumulate quantity and value
                        $totalQuantity += $varStock;
                        if ($varPrice > 0) {
                            $totalValue += $varStock * $varPrice;
                        }
                    }
                    
                    // If no variations, calculate base stock
                    if (empty($vars)) {
                        if ($hasCompleted) {
                            $basePh = implode(',', array_fill(0, count($invIds), '?'));
                            $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM admin_orders WHERE inventory_id IN ($basePh) AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                            $baseQtyStmt->execute($invIds);
                            $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);
                            
                            // Get base price from latest order
                            $basePriceStmt = $db->prepare("SELECT unit_price FROM admin_orders WHERE inventory_id IN ($basePh) AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND unit_price > 0 ORDER BY order_date DESC LIMIT 1");
                            $basePriceStmt->execute($invIds);
                            $basePriceRow = $basePriceStmt->fetch(PDO::FETCH_ASSOC);
                            $basePrice = $basePriceRow ? (float)$basePriceRow['unit_price'] : 0;
                        } else {
                            $basePh = implode(',', array_fill(0, count($invIds), '?'));
                            $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM inventory_variations WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND quantity>0");
                            $baseQtyStmt->execute($invIds);
                            $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);
                            
                            // Get base price from inventory_variations
                            $basePriceStmt = $db->prepare("SELECT unit_price FROM inventory_variations WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND unit_price > 0 ORDER BY last_updated DESC LIMIT 1");
                            $basePriceStmt->execute($invIds);
                            $basePriceRow = $basePriceStmt->fetch(PDO::FETCH_ASSOC);
                            $basePrice = $basePriceRow ? (float)$basePriceRow['unit_price'] : 0;
                        }
                        
                        $soldBasePh = implode(',', array_fill(0, count($invIds), '?'));
                        $soldBaseStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($soldBasePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                        $soldBaseStmt->execute($invIds);
                        $soldBaseQty = (int)($soldBaseStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                        $baseStock = max(0, $orderedBaseQty - $soldBaseQty);
                        
                        $totalQuantity = $baseStock;
                        if ($basePrice > 0) {
                            $totalValue = $baseStock * $basePrice;
                        }
                    }
                    
                    // Calculate average unit price
                    if ($totalQuantity > 0) {
                        $avgUnitPrice = $totalValue / $totalQuantity;
                    }
                } catch (Exception $e) {
                    error_log("Error calculating inventory values for report: " . $e->getMessage());
                }
            }
            
            // Update report data with calculated values
            $r['quantity'] = $totalQuantity;
            $r['unit_price'] = $avgUnitPrice;
            $r['total_value'] = $totalValue;
            
            $report_data[] = $r;
        }
        break;
    case 'orders':
        $stmt = $order->getOrderReport($start_date, $end_date);
        $report_title = 'Orders Report';
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $report_data[] = $r;
        }
        break;
    case 'low_stock':
        // Use alert history instead of low stock report (matching alerts.php logic)
        $report_title = 'Alert History Report';
        $__alertHasVariation = alertsHasVariationColumn($db);
        
        // Get all alerts from database for report (matching alerts.php - shows all history)
        $allAlertsStmt = $alert->readAll();
        $allAlertsRows = $allAlertsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Process all alerts (matching alerts.php - shows ALL alerts, no date filtering)
        // This matches alerts.php which displays all alert history regardless of date
        foreach ($allAlertsRows as $row) {
            $invId = (int)($row['inventory_id'] ?? 0);
            $itemName = 'Product #' . $invId;
            $unitPrice = 0;
            $reorderThreshold = 0;
            $currentStock = 0;
            $sku = '';
            $category = '';
            $supplierName = 'N/A';
            
            try {
                $inventory->id = $invId;
                if ($inventory->readOne()) {
                    $itemName = $inventory->name ?? $itemName;
                    $unitPrice = (float)($inventory->unit_price ?? 0);
                    $reorderThreshold = (int)($inventory->reorder_threshold ?? 0);
                    $sku = $inventory->sku ?? '';
                    $category = $inventory->category ?? '';
                }
            } catch (Exception $e) {
                error_log("Error loading inventory for alert: " . $e->getMessage());
            }
            
            // Get variation and calculate current stock
            $variationKey = $row['variation'] ?? null;
            if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                $variationKey = null;
            }
            
            // Calculate current stock based on alerts.php logic
            try {
                $stockData = computeCurrentStock($db, $invId, $variationKey);
                $currentStock = (int)($stockData['stock'] ?? 0);
                
                if ($stockData['unit_price'] > 0) {
                    $unitPrice = (float)$stockData['unit_price'];
                }
            } catch (Exception $e) {
                error_log("Error calculating stock for alert: " . $e->getMessage());
            }
            
            // Get variation price if variation exists
            if ($variationKey && $invId > 0 && $unitPrice == 0) {
                try {
                    $varPriceStmt = $db->prepare("SELECT unit_price FROM admin_orders 
                                                  WHERE inventory_id = :inv_id 
                                                    AND confirmation_status = 'completed'
                                                    AND variation = :variation 
                                                  ORDER BY order_date DESC LIMIT 1");
                    $varPriceStmt->execute([':inv_id' => $invId, ':variation' => $variationKey]);
                    $varPriceRow = $varPriceStmt->fetch(PDO::FETCH_ASSOC);
                    if ($varPriceRow && $varPriceRow['unit_price'] > 0) {
                        $unitPrice = (float)$varPriceRow['unit_price'];
                    } else {
                        $varPriceStmt2 = $db->prepare("SELECT unit_price FROM inventory_variations 
                                                      WHERE inventory_id = :inv_id 
                                                        AND variation = :variation 
                                                      ORDER BY last_updated DESC LIMIT 1");
                        $varPriceStmt2->execute([':inv_id' => $invId, ':variation' => $variationKey]);
                        $varPriceRow2 = $varPriceStmt2->fetch(PDO::FETCH_ASSOC);
                        if ($varPriceRow2 && $varPriceRow2['unit_price'] > 0) {
                            $unitPrice = (float)$varPriceRow2['unit_price'];
                        }
                    }
                } catch (Exception $e) {
                    // Use base price if variation price not found
                }
            }
            
            // Get supplier name
            try {
                $supplierStmt = $db->prepare("SELECT s.name FROM suppliers s 
                                               JOIN admin_orders o ON s.id = o.supplier_id 
                                               WHERE o.inventory_id = :inv_id 
                                               LIMIT 1");
                $supplierStmt->execute([':inv_id' => $invId]);
                $supplierRow = $supplierStmt->fetch(PDO::FETCH_ASSOC);
                if ($supplierRow && $supplierRow['name']) {
                    $supplierName = $supplierRow['name'];
                }
            } catch (Exception $e) {
                // Use default
            }
            
            // Determine alert type based on CURRENT stock (matching alerts.php logic exactly)
            // This ensures the type reflects the actual current status based on available stock
            $currentAlertType = 'reorder'; // default
            
            // Calculate type based on current stock vs threshold (same logic as alerts.php)
            // Only show "out_of_stock" or "low_stock" if the condition actually applies based on CURRENT stock
            if ($currentStock <= 0) {
                $currentAlertType = 'out_of_stock';
            } elseif ($reorderThreshold > 0 && $currentStock <= $reorderThreshold) {
                $currentAlertType = 'low_stock';
            } else {
                // Stock is above threshold - item is well stocked
                // Don't show "low_stock" or "out_of_stock" if stock > threshold
                // Use stored type only if it's not "low_stock" or "out_of_stock"
                $storedType = $row['alert_type'] ?? 'reorder';
                
                // If stored type is "low_stock" or "out_of_stock" but current stock > threshold,
                // don't show those types - show "reorder" or the stored type if it's something else
                if ($storedType === 'low_stock' || $storedType === 'out_of_stock') {
                    // Was low/out, but now above threshold - show "reorder" to indicate it's resolved/well-stocked
                    $currentAlertType = 'reorder';
                } else {
                    // Use stored type if it's not low/out of stock
                    $currentAlertType = $storedType;
                }
            }
            
            // Include ALL alerts (matching alerts.php - shows all history, not just active ones)
            $report_data[] = [
                'id' => $row['id'],
                'alert_id' => $row['id'],
                'inventory_id' => $invId,
                'item_name' => $itemName,
                'name' => $itemName,
                'variation' => $variationKey,
                'variations' => $variationKey ? formatVariationForDisplay($variationKey) : 'Base Stock',
                'display_variation' => formatVariationForDisplay($variationKey),
                'alert_type' => $currentAlertType,
                'unit_price' => $unitPrice,
                'alert_date' => $row['alert_date'],
                'is_resolved' => $row['is_resolved']
            ];
        }
        break;
}

// CSV export
if (isset($_POST['export_csv'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment;filename="report.csv"');
    $out = fopen('php://output','w');

    switch ($report_type) {
        case 'sales':
            fputcsv($out, ['Date','Item Name','Per Unit','Variations','Total Quantity','Total Amount','Transaction Count','Cashier']);
            foreach ($report_data as $r) {
                // Get unit_types and variations directly from sales report query
                $perUnit = $r['unit_types'] ?? 'N/A';
                $variations = $r['variations'] ?? 'N/A';

                fputcsv($out, [
                    $r['date'],
                    $r['item_name'],
                    $perUnit,
                    $variations,
                    $r['total_quantity'],
                    $r['total_amount'],
                    $r['transaction_count'],
                    $r['cashier'] ?? ''
                ]);
            }
            break;

        case 'inventory':
            fputcsv($out, ['SKU','Product Name','Category','Quantity','Unit Price','Per Unit','Variations','Total Value','Supplier','Location']);
            foreach ($report_data as $r) {
                $vars = [];
                try {
                    $vars = $invVariation->getByInventory((int)($r['inventory_id'] ?? 0));
                } catch (Throwable $e) { $vars = []; }
                $unitTypes = array_unique(array_filter(array_map(function($v){ return $v['unit_type'] ?? null; }, $vars)));
                $varNames  = array_filter(array_map(function($v){ return $v['variation'] ?? ''; }, $vars));
                $perUnit   = count($unitTypes) === 1 ? $unitTypes[0] : (count($unitTypes) > 1 ? 'Mixed' : '');
                $variations = implode('|', $varNames);
                
                fputcsv($out, [
                    $r['sku'],
                    $r['name'],
                    $r['category'],
                    $r['quantity'],
                    $r['unit_price'],
                    $perUnit,
                    $variations,
                    $r['total_value'],
                    $r['supplier_name'],
                    $r['location']
                ]);
            }
            break;

        case 'orders':
            fputcsv($out, ['Order ID','Order Date','Item','Per Unit','Variation','SKU','Supplier','Quantity','Unit Price','Total Amount','Status','Order Type','Ordered By']);
            foreach ($report_data as $r) {
                fputcsv($out, [
                    $r['id'],
                    $r['order_date'],
                    $r['item_name'],
                    $r['unit_type'] ?? '',
                    $r['variation'] ?? '',
                    $r['sku'],
                    $r['supplier_name'],
                    $r['quantity'],
                    $r['unit_price'],
                    $r['total_amount'],
                    $r['confirmation_status'],
                    $r['order_type'],
                    $r['ordered_by']
                ]);
            }
            break;

        case 'low_stock':
            fputcsv($out, ['ID','Product','Variation','Type','Per-Unit Price','Date','Status']);
            foreach ($report_data as $r) {
                $variationKey = $r['variation'] ?? null;
                if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                    $variationKey = null;
                }
                $variationDisplay = $variationKey ? formatVariationForDisplay($variationKey) : 'Base Stock';
                $displayAlertType = $r['alert_type'] ?? 'reorder';
                $typeDisplay = $displayAlertType === 'low_stock' ? 'Low Stock' : ($displayAlertType === 'out_of_stock' ? 'Out of Stock' : 'Reorder');
                
                fputcsv($out, [
                    $r['alert_id'] ?? $r['id'] ?? '',
                    $r['name'] ?? $r['item_name'] ?? '',
                    $variationDisplay,
                    $typeDisplay,
                    $r['unit_price'] ?? 0,
                    $r['alert_date'] ?? '',
                    ($r['is_resolved'] ?? 0) ? 'Resolved' : 'Unresolved'
                ]);
            }
            break;
    }

    fclose($out);
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Reports - Inventory & Stock Control</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
  <link href="../assets/css/style.css" rel="stylesheet">
  <link href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css" rel="stylesheet">
  <link href="https://cdn.datatables.net/buttons/2.2.2/css/buttons.bootstrap5.min.css" rel="stylesheet">
  <style>
    .spinner {
      display: none;
      position: fixed; top:50%; left:50%;
      transform: translate(-50%,-50%);
      border:4px solid #f3f3f3; border-top:4px solid #3498db;
      border-radius:50%; width:40px; height:40px;
      animation:spin 1s linear infinite;
    }
    @keyframes spin {0%{transform:rotate(0)}100%{transform:rotate(360deg)}}
    
    /* Alert History Report table alignment (matching alerts.php) */
    #report_table.low-stock-report {
      width: 100% !important;
    }
    #report_table.low-stock-report th {
      text-align: center;
      vertical-align: middle;
      font-weight: 600;
      white-space: nowrap;
    }
    #report_table.low-stock-report td {
      text-align: center;
      vertical-align: middle;
    }
    #report_table.low-stock-report td:nth-child(1) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(2) {
      text-align: left;
    }
    #report_table.low-stock-report td:nth-child(3) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(4) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(5) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(6) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(7) {
      text-align: right;
    }
    #report_table.low-stock-report td:nth-child(8) {
      text-align: left;
    }
    #report_table.low-stock-report td:nth-child(9) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(10) {
      text-align: center;
    }
    #report_table.low-stock-report td:nth-child(11) {
      text-align: center;
    }
    
    /* Print styles - hide form elements, show only table content */
    @media print {
      .no-print,
      header,
      .sidebar,
      .btn-toolbar,
      .btn-group,
      button,
      .dropdown-menu,
      form,
      .alert,
      #selectAllReports,
      label[for="selectAllReports"],
      #deleteSelectedBtn,
      th:first-child,
      td:first-child,
      .dataTables_wrapper .dataTables_filter,
      .dataTables_wrapper .dataTables_length,
      .dataTables_wrapper .dataTables_info,
      .dataTables_wrapper .dataTables_paginate {
        display: none !important;
      }
      
      body {
        margin: 0;
        padding: 20px;
      }
      
      h1, h2 {
        margin-top: 0;
      }
      
      .table-responsive {
        overflow: visible;
      }
      
      table {
        width: 100% !important;
        border-collapse: collapse;
      }
      
      th, td {
        border: 1px solid #ddd;
        padding: 8px;
      }
    }
  </style>
</head>
<body>
  <?php include_once 'includes/header.php'; ?>

  <div class="container-fluid">
    <div class="row">
      <?php include_once 'includes/sidebar.php'; ?>

      <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 py-4">
        <div id="spinner" class="spinner"></div>

        <div class="d-flex justify-content-between align-items-center mb-3 border-bottom no-print">
          <h1 class="h2">Reports</h1>
          <div class="btn-toolbar">
            
            <div class="btn-group me-2">
              <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown">
                <i class="bi bi-funnel"></i> Filter
              </button>
              <div class="dropdown-menu p-3">
                <form method="POST" onsubmit="return validateDates() && showSpinner()">
                  <div class="mb-3">
                    <label class="form-label">Start Date</label>
                    <input type="date" name="start_date" id="start_date" class="form-control" value="<?= $start_date ?>">
                  </div>
                  <div class="mb-3">
                    <label class="form-label">End Date</label>
                    <input type="date" name="end_date" id="end_date" class="form-control" value="<?= $end_date ?>">
                  </div>
                  <div class="mb-3">
                    <label class="form-label">Report Type</label>
                    <select name="report_type" class="form-select">
                      <option value="sales"      <?= $report_type==='sales'?'selected':'' ?>>Sales</option>
                      <option value="inventory"  <?= $report_type==='inventory'?'selected':'' ?>>Inventory</option>
                      <option value="orders"     <?= $report_type==='orders'?'selected':'' ?>>Orders</option>
                      <option value="low_stock"  <?= $report_type==='low_stock'?'selected':'' ?>>Low Stock</option>
                    </select>
                  </div>
                  <button name="generate_report" class="btn btn-primary w-100">Generate</button>
                </form>
              </div>
            </div>
            <form method="POST" class="me-2">
              <button name="export_csv" class="btn btn-sm btn-outline-secondary">Export CSV</button>
            </form>
            <button class="btn btn-sm btn-outline-secondary" onclick="window.print()">
              <i class="bi bi-printer"></i> Print
            </button>
          </div>
        </div>

        <?php if ($message): ?>
          <div class="alert alert-<?= $messageType ?> alert-dismissible fade show no-print" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
          </div>
        <?php endif; ?>

        <h2><?= htmlspecialchars($report_title) ?></h2>

        <?php if ($report_data): ?>
          <input type="hidden" id="currentReportType" value="<?= htmlspecialchars($report_type) ?>">
          
          <div class="table-responsive">
            <table id="report_table" class="table table-striped table-bordered <?= $report_type === 'low_stock' ? 'low-stock-report' : '' ?>">
              <thead class="<?= $report_type === 'low_stock' ? 'table-light' : '' ?>">
                <tr>
                  
                  <?php if ($report_type==='sales'): ?>
                    <th>Date</th>
                    <th>Item Name</th>
                    <th>Per Unit</th>
                    <th>Variations</th>
                    <th>Total Quantity</th>
                    <th>Total Amount</th>
                    <th>Transaction Count</th>
                    <th>Cashier</th>
                  <?php elseif($report_type==='inventory'): ?>
                    <th>SKU</th>
                    <th>Product Name</th>
                    <th>Category</th>
                    <th>Quantity</th>
                    <th>Unit Price</th>
                    <th>Per Unit</th>
                    <th>Variations</th>
                    <th>Total Value</th>
                    <th>Supplier</th>
                    <th>Location</th>
                  <?php elseif($report_type==='orders'): ?>
                    <th>Order ID</th>
                    <th>Order Date</th>
                    <th>Item</th>
                    <th>Per Unit</th>
                    <th>Variation</th>
                    <th>Supplier</th>
                    <th>Quantity</th>
                    <th>Unit Price</th>
                    <th>Total Amount</th>
                    <th>Status</th>
                    <th>Order Type</th>
                    <th>Ordered By</th>
                  <?php else: /* low_stock - Alert History (matching alerts.php) */ ?>
                    <th style="width: 60px; text-align: center;">ID</th>
                    <th style="min-width: 150px; text-align: left;">Product</th>
                    <th style="min-width: 120px; text-align: center;">Variation</th>
                    <th style="width: 100px; text-align: center;">Type</th>
                    <th style="width: 120px; text-align: right;">Per-Unit Price</th>
                    <th style="width: 140px; text-align: center;">Date</th>
                    <th style="width: 100px; text-align: center;">Status</th>
                  <?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php foreach($report_data as $r): ?>
                  <tr>
                    <?php if ($report_type==='sales'): ?>
                      <?php 
                        // Get unit_types and variations directly from sales report query
                        $unit_types_str = $r['unit_types'] ?? '';
                        $variations_str = $r['variations'] ?? '';
                        $__per_unit = !empty($unit_types_str) ? $unit_types_str : 'N/A';
                        if (!empty($variations_str)) {
                          // Format each variation in the comma-separated list
                          $var_parts = explode(', ', $variations_str);
                          $formatted_vars = array_map('formatVariationForDisplay', $var_parts);
                          $__variations = implode(', ', $formatted_vars);
                        } else {
                          $__variations = 'N/A';
                        }
                      ?>
                      <td><?= htmlspecialchars($r['date']) ?></td>
                      <td><?= htmlspecialchars($r['item_name'] ?? 'N/A') ?></td>
                      <td><?= htmlspecialchars($__per_unit) ?></td>
                      <td><?= htmlspecialchars($__variations) ?></td>
                      <td><?= htmlspecialchars($r['total_quantity']) ?></td>
                      <td>₱<?= number_format($r['total_amount'],2) ?></td>
                      <td><?= htmlspecialchars($r['transaction_count']) ?></td>
                      <td><?= htmlspecialchars($r['cashier'] ?? 'N/A') ?></td>
                    <?php elseif($report_type==='inventory'): ?>
                      <?php 
                        $__vars_row = $invVariation->getByInventory((int)($r['inventory_id'] ?? 0));
                        $__unit_types = array_unique(array_filter(array_map(fn($v) => $v['unit_type'] ?? null, $__vars_row)));
                        $__per_unit = count($__unit_types) === 1 ? $__unit_types[0] : (count($__unit_types) > 1 ? 'Mixed' : '');
                        $__var_names = array_filter(array_map(fn($v) => $v['variation'] ?? '', $__vars_row));
                        $__formatted_names = array_map('formatVariationForDisplay', $__var_names);
                        $__variations = implode(', ', $__formatted_names);
                      ?>
                      <td><?= htmlspecialchars($r['sku']) ?></td>
                      <td><?= htmlspecialchars($r['name']) ?></td>
                      <td><?= htmlspecialchars($r['category']) ?></td>
                      <td><?= $r['quantity'] ?></td>
                      <td>₱<?= number_format($r['unit_price'],2) ?></td>
                      <td><?= htmlspecialchars($__per_unit) ?></td>
                      <td><?= htmlspecialchars($__variations) ?></td>
                      <td>₱<?= number_format($r['total_value'],2) ?></td>
                      <td><?= htmlspecialchars($r['supplier_name'] ?? 'N/A') ?></td>
                      <td><?= htmlspecialchars($r['location']) ?></td>
                    <?php elseif($report_type==='orders'): ?>
                      <td><?= $r['id'] ?></td>
                      <td><?= date('M d, Y', strtotime($r['order_date'])) ?></td>
                      <td><?= htmlspecialchars($r['item_name'] ?? 'N/A') ?></td>
                      <td><?= htmlspecialchars($r['unit_type'] ?? '') ?></td>
                      <td><?= htmlspecialchars(formatVariationForDisplay($r['variation'] ?? '')) ?></td>
                      <td><?= htmlspecialchars($r['supplier_name'] ?? 'N/A') ?></td>
                      <td><?= $r['quantity'] ?></td>
                      <td>₱<?= number_format($r['unit_price'],2) ?></td>
                      <td>₱<?= number_format($r['total_amount'],2) ?></td>
                      <td><?= htmlspecialchars($r['confirmation_status']) ?></td>
                      <td><?= htmlspecialchars($r['order_type']) ?></td>
                      <td><?= htmlspecialchars($r['ordered_by'] ?? 'N/A') ?></td>
                    <?php else: /* low_stock - Alert History (matching alerts.php exactly) */ ?>
                      <td style="text-align: center; vertical-align: middle; font-weight: 600;">
                        <?= $r['alert_id'] ?? $r['id'] ?? '' ?>
                      </td>
                      <td style="text-align: left; vertical-align: middle;">
                        <strong><?= htmlspecialchars($r['name'] ?? $r['item_name'] ?? 'N/A') ?></strong>
                      </td>
                      <td style="text-align: center; vertical-align: middle;">
                        <?php 
                        $variationKey = $r['variation'] ?? null;
                        if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                            $variationKey = null;
                        }
                        if ($variationKey): ?>
                          <span class="badge bg-info"><?= htmlspecialchars(formatVariationForDisplay($variationKey)) ?></span>
                        <?php else: ?>
                          <span class="badge bg-secondary">Base Stock</span>
                        <?php endif; ?>
                      </td>
                      <td style="text-align: center; vertical-align: middle;">
                        <?php 
                        $displayAlertType = $r['alert_type'] ?? 'reorder';
                        if ($displayAlertType === 'low_stock'): ?>
                          <span class="badge bg-warning text-dark">Low Stock</span>
                        <?php elseif ($displayAlertType === 'out_of_stock'): ?>
                          <span class="badge bg-danger">Out of Stock</span>
                        <?php else: ?>
                          <span class="badge bg-info">Reorder</span>
                        <?php endif; ?>
                      </td>
                      <td style="text-align: right; vertical-align: middle;">
                        <span class="fw-bold" style="color: #2470dc;">₱<?= number_format($r['unit_price'] ?? 0, 2) ?></span>
                      </td>
                      <td style="text-align: center; vertical-align: middle;">
                        <span style="font-size: 0.875rem; color: #6c757d;">
                          <?= date('M d, Y', strtotime($r['alert_date'] ?? 'now')) ?><br>
                          <small class="text-muted"><?= date('H:i', strtotime($r['alert_date'] ?? 'now')) ?></small>
                        </span>
                      </td>
                      <td style="text-align: center; vertical-align: middle;">
                        <?php if ($r['is_resolved'] ?? 0): ?>
                          <span class="badge bg-success">Resolved</span>
                        <?php else: ?>
                          <span class="badge bg-danger">Unresolved</span>
                        <?php endif; ?>
                      </td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-muted">No data available for that range/type.</p>
        <?php endif; ?>
      </main>
    </div>
  </div>

  <!-- JS -->
  <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
  <script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
  <script>
    
    $(function(){
      $('#report_table').DataTable({
        dom: 'Bfrtip',
        buttons: ['csv','excel','print']
      });
    });
    function showSpinner(){ $('#spinner').show(); return true; }
    function validateDates(){
      let sd = $('#start_date').val(), ed = $('#end_date').val();
      if(sd > ed){ alert('Start date cannot be after end date.'); return false; }
      return true;
    }
  </script>
</body>
</html>
