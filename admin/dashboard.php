<?php
// ====== Access control & dependencies ======
include_once '../config/session.php';   // namespaced sessions (admin/staff)
require_once '../config/database.php';

// Load models
require_once '../models/inventory.php';
require_once '../models/supplier.php';
require_once '../models/order.php';
require_once '../models/sales_transaction.php';
require_once '../models/alert_log.php';
require_once '../models/inventory_variation.php';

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

/**
 * Normalize analytics/report date inputs to Y-m-d.
 */
function normalizeReportDate(?string $value, string $fallback): string {
    if (empty($value)) {
        return $fallback;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return $dt ? $dt->format('Y-m-d') : $fallback;
}

/**
 * Ensure analytics report type matches supported options.
 */
function normalizeAnalyticsReportType(?string $value): string {
    $allowed = ['sales', 'inventory', 'orders', 'low_stock'];
    return in_array($value, $allowed, true) ? $value : 'sales';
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

// Fetch stats
$total_inventory  = $inventory->getCount();
$total_suppliers  = $supplier->getCount();
$total_orders     = $order->getCount();
$pending_orders   = $order->getPendingCount();

// Compute total sales directly (no model method required)
$__stmt = $db->prepare("SELECT COALESCE(SUM(total_amount),0) FROM sales_transactions");
$__stmt->execute();
$total_sales = (float)$__stmt->fetchColumn();

try {
    $low_stock_count = (int)$alert->getUnresolvedCount();
} catch (Throwable $e) {
    error_log('Dashboard low stock count error: ' . $e->getMessage());
    $low_stock_count = $inventory->getLowStock()->rowCount();
}

// Check if alert_logs has variation column
$__alertHasVariation = alertsHasVariationColumn($db);

// Get alert history (matching alerts.php logic)
$allAlertsStmt = $alert->readAll();
$allAlertsRows = $allAlertsStmt->fetchAll(PDO::FETCH_ASSOC);

// Limit to recent 5 alerts for dashboard
$recentAlerts = array_slice($allAlertsRows, 0, 5);

// Data for tables
$recent_sales     = $sales->getRecentTransactions(5);
$recent_orders    = $order->getRecentOrders(5);

// ====== Analytics filter state (mirrors admin/reports.php defaults) ======
$analyticsStartDate   = date('Y-m-d', strtotime('-30 days'));
$analyticsEndDate     = date('Y-m-d');
$analyticsReportType  = 'sales';
$analyticsTitle       = 'Sales Analytics';
$analyticsData        = [];
$analyticsErrors      = [];
$analyticsChartMeta   = [
    'labels'     => [],
    'line'       => [],
    'bar'        => [],
    'pie'        => [],
    'lineLabel'  => '',
    'barLabel'   => '',
    'pieLabel'   => '',
    'reportType' => 'sales'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dashboard_analytics_submit'])) {
    $analyticsStartDate = normalizeReportDate($_POST['analytics_start_date'] ?? '', $analyticsStartDate);
    $analyticsEndDate   = normalizeReportDate($_POST['analytics_end_date'] ?? '', $analyticsEndDate);
    $analyticsReportType = normalizeAnalyticsReportType($_POST['analytics_report_type'] ?? 'sales');
    $analyticsChartMeta['reportType'] = $analyticsReportType;

    if ($analyticsStartDate > $analyticsEndDate) {
        $analyticsErrors[] = 'Start date cannot be after end date.';
    }
}

if (empty($analyticsErrors)) {
    try {
        switch ($analyticsReportType) {
            case 'sales':
                $stmt = $sales->getSalesReport($analyticsStartDate, $analyticsEndDate);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $analyticsData[] = $row;
                }
                $analyticsTitle = 'Sales Analytics';
                break;
            case 'inventory':
                $stmt = $inventory->getInventoryReport($analyticsStartDate, $analyticsEndDate);
                while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $invId = (int)($r['inventory_id'] ?? 0);
                    $totalQuantity = 0;
                    $totalValue = 0.0;
                    $avgUnitPrice = 0.0;

                    if ($invId > 0) {
                        try {
                            $invIds = [$invId];
                            $ordChk = $db->prepare("SELECT COUNT(*) as cnt FROM admin_orders WHERE inventory_id IN (" . implode(',', array_fill(0, count($invIds), '?')) . ") AND confirmation_status = 'completed'");
                            $ordChk->execute($invIds);
                            $hasCompleted = ((int)$ordChk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;

                            $vars = [];
                            $ph = implode(',', array_fill(0, count($invIds), '?'));
                            if ($hasCompleted) {
                                $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, SUM(quantity) as total_ordered_qty FROM admin_orders WHERE inventory_id IN ($ph) AND confirmation_status='completed' AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null' GROUP BY variation");
                                $vstmt->execute($invIds);
                                $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                            } else {
                                $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, quantity as total_ordered_qty FROM inventory_variations WHERE inventory_id IN ($ph) AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null' AND quantity>0");
                                $vstmt->execute($invIds);
                                $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                            }

                            foreach ($vars as $orderVar) {
                                $varKey = trim((string)($orderVar['variation'] ?? ''));
                                if ($varKey === '' || strtolower($varKey) === 'null') continue;

                                $orderedQty = (int)($orderVar['total_ordered_qty'] ?? 0);
                                $varPrice = (float)($orderVar['unit_price'] ?? 0);

                                $soldPh = implode(',', array_fill(0, count($invIds), '?'));
                                $soldStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($soldPh) AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                                $soldParams = array_merge($invIds, [$varKey]);
                                $soldStmt->execute($soldParams);
                                $soldRow = $soldStmt->fetch(PDO::FETCH_ASSOC);
                                $soldQty = (int)($soldRow['total_sold'] ?? 0);

                                $varStock = max(0, $orderedQty - $soldQty);
                                $totalQuantity += $varStock;
                                if ($varPrice > 0) {
                                    $totalValue += $varStock * $varPrice;
                                }
                            }

                            if (empty($vars)) {
                                $basePh = implode(',', array_fill(0, count($invIds), '?'));
                                $basePrice = 0;
                                if ($hasCompleted) {
                                    $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM admin_orders WHERE inventory_id IN ($basePh) AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                                    $baseQtyStmt->execute($invIds);
                                    $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);

                                    $basePriceStmt = $db->prepare("SELECT unit_price FROM admin_orders WHERE inventory_id IN ($basePh) AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND unit_price > 0 ORDER BY order_date DESC LIMIT 1");
                                    $basePriceStmt->execute($invIds);
                                    $basePriceRow = $basePriceStmt->fetch(PDO::FETCH_ASSOC);
                                    $basePrice = $basePriceRow ? (float)$basePriceRow['unit_price'] : 0;
                                } else {
                                    $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM inventory_variations WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND quantity>0");
                                    $baseQtyStmt->execute($invIds);
                                    $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);

                                    $basePriceStmt = $db->prepare("SELECT unit_price FROM inventory_variations WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND unit_price > 0 ORDER BY last_updated DESC LIMIT 1");
                                    $basePriceStmt->execute($invIds);
                                    $basePriceRow = $basePriceStmt->fetch(PDO::FETCH_ASSOC);
                                    $basePrice = $basePriceRow ? (float)$basePriceRow['unit_price'] : 0;
                                }

                                $soldBaseStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                                $soldBaseStmt->execute($invIds);
                                $soldBaseQty = (int)($soldBaseStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                                $baseStock = max(0, $orderedBaseQty - $soldBaseQty);

                                $totalQuantity = $baseStock;
                                if (($basePrice ?? 0) > 0) {
                                    $totalValue = $baseStock * $basePrice;
                                }
                            }

                            if ($totalQuantity > 0) {
                                $avgUnitPrice = $totalValue / $totalQuantity;
                            }
                        } catch (Exception $ex) {
                            error_log("Dashboard inventory analytics error: " . $ex->getMessage());
                        }
                    }

                    $r['quantity'] = $totalQuantity;
                    $r['unit_price'] = $avgUnitPrice;
                    $r['total_value'] = $totalValue;
                    $analyticsData[] = $r;
                }
                $analyticsTitle = 'Inventory Analytics';
                break;
            case 'orders':
                $stmt = $order->getOrderReport($analyticsStartDate, $analyticsEndDate);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $analyticsData[] = $row;
                }
                $analyticsTitle = 'Orders Analytics';
                break;
            case 'low_stock':
                $analyticsTitle = 'Alert History Analytics';
                $allAlertsStmt = $alert->readAll();
                $allAlertsRows = $allAlertsStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($allAlertsRows as $row) {
                    $invId = (int)($row['inventory_id'] ?? 0);
                    $itemName = 'Product #' . $invId;
                    $unitPrice = 0;
                    $reorderThreshold = 0;
                    $currentStock = 0;

                    try {
                        $inventory->id = $invId;
                        if ($inventory->readOne()) {
                            $itemName = $inventory->name ?? $itemName;
                            $unitPrice = (float)($inventory->unit_price ?? 0);
                            $reorderThreshold = (int)($inventory->reorder_threshold ?? 0);
                        }
                    } catch (Exception $e) {
                        error_log("Dashboard alert analytics inventory error: " . $e->getMessage());
                    }

                    $variationKey = $row['variation'] ?? null;
                    if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                        $variationKey = null;
                    }

                    try {
                        $stockData = computeCurrentStock($db, $invId, $variationKey);
                        $currentStock = (int)($stockData['stock'] ?? 0);
                        if ($stockData['unit_price'] > 0) {
                            $unitPrice = (float)$stockData['unit_price'];
                        }
                    } catch (Exception $e) {
                        error_log("Dashboard alert analytics stock calc error: " . $e->getMessage());
                    }

                    if ($variationKey && $invId > 0 && $unitPrice == 0) {
                        try {
                            $varPriceStmt = $db->prepare("SELECT unit_price FROM admin_orders WHERE inventory_id = :inv_id AND confirmation_status = 'completed' AND variation = :variation ORDER BY order_date DESC LIMIT 1");
                            $varPriceStmt->execute([':inv_id' => $invId, ':variation' => $variationKey]);
                            $varPriceRow = $varPriceStmt->fetch(PDO::FETCH_ASSOC);
                            if ($varPriceRow && $varPriceRow['unit_price'] > 0) {
                                $unitPrice = (float)$varPriceRow['unit_price'];
                            } else {
                                $varPriceStmt2 = $db->prepare("SELECT unit_price FROM inventory_variations WHERE inventory_id = :inv_id AND variation = :variation ORDER BY last_updated DESC LIMIT 1");
                                $varPriceStmt2->execute([':inv_id' => $invId, ':variation' => $variationKey]);
                                $varPriceRow2 = $varPriceStmt2->fetch(PDO::FETCH_ASSOC);
                                if ($varPriceRow2 && $varPriceRow2['unit_price'] > 0) {
                                    $unitPrice = (float)$varPriceRow2['unit_price'];
                                }
                            }
                        } catch (Exception $e) {
                            // ignore
                        }
                    }

                    $currentAlertType = 'reorder';
                    if ($currentStock <= 0) {
                        $currentAlertType = 'out_of_stock';
                    } elseif ($reorderThreshold > 0 && $currentStock <= $reorderThreshold) {
                        $currentAlertType = 'low_stock';
                    } else {
                        $storedType = $row['alert_type'] ?? 'reorder';
                        if ($storedType === 'low_stock' || $storedType === 'out_of_stock') {
                            $currentAlertType = 'reorder';
                        } else {
                            $currentAlertType = $storedType;
                        }
                    }

                    $analyticsData[] = [
                        'alert_id' => $row['id'],
                        'inventory_id' => $invId,
                        'name' => $itemName,
                        'variation' => $variationKey,
                        'alert_type' => $currentAlertType,
                        'unit_price' => $unitPrice,
                        'alert_date' => $row['alert_date'],
                        'is_resolved' => $row['is_resolved'],
                        'current_stock' => $currentStock,
                        'reorder_threshold' => $reorderThreshold
                    ];
                }
                break;
        }
    } catch (Throwable $e) {
        $analyticsErrors[] = 'Unable to load analytics data right now. Please try again.';
        error_log("Dashboard analytics error: " . $e->getMessage());
    }

    if (count($analyticsData) > 10) {
        $analyticsData = array_slice($analyticsData, 0, 10);
    }
}

if (!empty($analyticsData)) {
    $labels = [];
    $lineData = [];
    $barData = [];
    $pieData = [];

    switch ($analyticsReportType) {
        case 'sales':
            foreach ($analyticsData as $row) {
                $labels[] = $row['date'] ?? 'N/A';
                $lineData[] = (float)($row['total_amount'] ?? 0);
                $barData[] = (int)($row['total_quantity'] ?? 0);
                $pieData[] = (float)($row['total_amount'] ?? 0);
            }
            $analyticsChartMeta['lineLabel'] = 'Total Sales Amount (₱)';
            $analyticsChartMeta['barLabel']  = 'Total Quantity Sold';
            $analyticsChartMeta['pieLabel']  = 'Sales Amount Share';
            break;

        case 'inventory':
            foreach ($analyticsData as $row) {
                $labels[] = $row['name'] ?? ('Item #' . ($row['inventory_id'] ?? ''));
                $lineData[] = (int)($row['quantity'] ?? 0);
                $value = (float)($row['total_value'] ?? 0);
                $barData[] = $value;
                $pieData[] = $value;
            }
            $analyticsChartMeta['lineLabel'] = 'Quantity on Hand';
            $analyticsChartMeta['barLabel']  = 'Inventory Value (₱)';
            $analyticsChartMeta['pieLabel']  = 'Value Share by Item';
            break;

        case 'orders':
            foreach ($analyticsData as $row) {
                $labels[] = '#' . ($row['id'] ?? 'N/A');
                $lineData[] = (int)($row['quantity'] ?? 0);
                $amount = (float)($row['total_amount'] ?? 0);
                $barData[] = $amount;
                $pieData[] = $amount;
            }
            $analyticsChartMeta['lineLabel'] = 'Units Ordered';
            $analyticsChartMeta['barLabel']  = 'Order Amount (₱)';
            $analyticsChartMeta['pieLabel']  = 'Order Value Share';
            break;

        case 'low_stock':
            foreach ($analyticsData as $row) {
                $variationKey = $row['variation'] ?? null;
                $label = $row['name'] ?? 'Alert';
                if ($variationKey && strtolower(trim((string)$variationKey)) !== 'null') {
                    $label .= ' (' . formatVariationForDisplay($variationKey) . ')';
                }
                $labels[] = $label;
                $currentStock = (int)($row['current_stock'] ?? 0);
                $lineData[] = $currentStock;
                $price = (float)($row['unit_price'] ?? 0);
                $barData[] = $price;
                $pieData[] = max(0, $currentStock);
            }
            $analyticsChartMeta['lineLabel'] = 'Current Stock';
            $analyticsChartMeta['barLabel']  = 'Unit Price (₱)';
            $analyticsChartMeta['pieLabel']  = 'Stock Share by Alert';
            break;
    }

    $analyticsChartMeta['labels'] = $labels;
    $analyticsChartMeta['line']   = $lineData;
    $analyticsChartMeta['bar']    = $barData;
    $analyticsChartMeta['pie']    = $pieData;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Dashboard - Inventory & Stock Control</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
  <link href="../assets/css/style.css" rel="stylesheet">
  <script src="assets/js/notification-badge.js"></script>
  <style>
    .chart-wrapper {
      min-height: 260px;
      position: relative;
    }
    .chart-wrapper canvas {
      width: 100% !important;
      height: 100% !important;
    }
    .analytics-filter-row .analytics-report-type {
      padding-right: 1rem;
    }
    @media (max-width: 767.98px) {
      .analytics-filter-row .analytics-report-type {
        padding-right: 0;
        margin-bottom: 0.5rem;
      }
    }
    .btn-analytics-apply {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 0;
      width: auto;
      padding: 0.45rem 0.9rem;
      border-radius: 0.25rem;
      font-size: 0.85rem;
    }
  </style>
</head>
<body>
  <?php include_once 'includes/header.php'; ?>
  <div class="container-fluid">
    <div class="row">
      <?php include_once 'includes/sidebar.php'; ?>

      <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 py-4">
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 border-bottom">
          <h1 class="h2">Dashboard</h1>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4">
          <div class="col-md-3">
            <div class="card text-white bg-primary mb-3">
              <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                  <h6>Total Inventory</h6>
                  <h3><?= $total_inventory ?></h3>
                </div>
                <i class="bi bi-box-seam fs-2"></i>
              </div>
            </div>
          </div>
          <div class="col-md-3">
            <div class="card text-white bg-success mb-3">
              <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                  <h6>Total Sales</h6>
                  <h3>₱<?= number_format($total_sales,2) ?></h3>
                </div>
                <i class="bi bi-cash-stack fs-2"></i>
              </div>
            </div>
          </div>
          <div class="col-md-3">
            <div class="card text-white bg-warning mb-3">
              <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                  <h6>Pending Orders</h6>
                  <h3><?= $pending_orders ?></h3>
                </div>
                <i class="bi bi-truck fs-2"></i>
              </div>
            </div>
          </div>
          <div class="col-md-3">
            <div class="card text-white bg-danger mb-3">
              <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                  <h6>Low Stock Items</h6>
                  <h3><?= $low_stock_count ?></h3>
                </div>
                <i class="bi bi-exclamation-triangle fs-2"></i>
              </div>
            </div>
          </div>
        </div>

        <!-- Analytics & Filters -->
        <div class="card mb-4">
          <div class="card-header">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center">
              <div class="mb-3 mb-md-0">
                <h5 class="mb-0">Analytics & Filters</h5>
                <small class="text-muted">Powered by Reports filters for quick insights</small>
              </div>
              <form method="POST" class="w-100 flex-grow-1">
                <div class="row g-3 align-items-end analytics-filter-row">
                  <div class="col-md-3">
                    <label class="form-label mb-1">Start Date</label>
                    <input type="date" name="analytics_start_date" class="form-control" value="<?= htmlspecialchars($analyticsStartDate) ?>">
                  </div>
                  <div class="col-md-3">
                    <label class="form-label mb-1">End Date</label>
                    <input type="date" name="analytics_end_date" class="form-control" value="<?= htmlspecialchars($analyticsEndDate) ?>">
                  </div>
                  <div class="col-md-3 analytics-report-type">
                    <label class="form-label mb-1">Report Type</label>
                    <select name="analytics_report_type" class="form-select">
                      <option value="sales"     <?= $analyticsReportType==='sales'?'selected':'' ?>>Sales</option>
                      <option value="inventory" <?= $analyticsReportType==='inventory'?'selected':'' ?>>Inventory</option>
                      <option value="orders"    <?= $analyticsReportType==='orders'?'selected':'' ?>>Orders</option>
                      <option value="low_stock" <?= $analyticsReportType==='low_stock'?'selected':'' ?>>Low Stock</option>
                    </select>
                  </div>
                  <div class="col-md-3 col-lg-2 col-xl-1 d-flex align-items-end justify-content-md-end">
                    <input type="hidden" name="dashboard_analytics_submit" value="1">
                    <button class="btn btn-primary btn-sm btn-analytics-apply" type="submit">
                      Apply
                    </button>
                  </div>
                </div>
              </form>
            </div>
          </div>
          <?php if (!empty($analyticsErrors)): ?>
            <div class="alert alert-danger m-3" role="alert">
              <ul class="mb-0 ps-3">
                <?php foreach ($analyticsErrors as $error): ?>
                  <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <h6 class="text-uppercase text-muted fw-semibold mb-0"><?= htmlspecialchars($analyticsTitle) ?></h6>
              <small class="text-muted">Showing up to 10 rows</small>
            </div>
            <?php if (!empty($analyticsChartMeta['labels']) && empty($analyticsErrors)): ?>
              <div class="row g-4 mb-4">
                <div class="col-lg-4">
                  <div class="border rounded p-3 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                      <span class="fw-semibold">Line Chart</span>
                      <small class="text-muted"><?= htmlspecialchars($analyticsChartMeta['lineLabel']) ?></small>
                    </div>
                    <div class="chart-wrapper">
                      <canvas id="analyticsLineChart"></canvas>
                    </div>
                  </div>
                </div>
                <div class="col-lg-4">
                  <div class="border rounded p-3 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                      <span class="fw-semibold">Bar Chart</span>
                      <small class="text-muted"><?= htmlspecialchars($analyticsChartMeta['barLabel']) ?></small>
                    </div>
                    <div class="chart-wrapper">
                      <canvas id="analyticsBarChart"></canvas>
                    </div>
                  </div>
                </div>
                <div class="col-lg-4">
                  <div class="border rounded p-3 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                      <span class="fw-semibold">Pie Chart</span>
                      <small class="text-muted"><?= htmlspecialchars($analyticsChartMeta['pieLabel']) ?></small>
                    </div>
                    <div class="chart-wrapper">
                      <canvas id="analyticsPieChart"></canvas>
                    </div>
                  </div>
                </div>
              </div>
              <div class="alert alert-warning d-none" id="chartErrorAlert" role="alert">
                Unable to render analytics charts. Please refresh or check your connection.
              </div>
            <?php endif; ?>

            <?php if (!empty($analyticsData) && empty($analyticsErrors)): ?>
              <hr class="text-muted">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0">Detailed Breakdown</h6>
                <small class="text-muted">Data powering the visualizations</small>
              </div>
              <div class="table-responsive">
              <table class="table table-striped table-hover table-sm align-middle mb-0">
                <thead class="table-light">
                  <tr>
                    <?php if ($analyticsReportType === 'sales'): ?>
                      <th>Date</th>
                      <th>Item Name</th>
                      <th>Per Unit</th>
                      <th>Variations</th>
                      <th>Total Qty</th>
                      <th>Total Amount</th>
                      <th>Transactions</th>
                      <th>Cashier</th>
                    <?php elseif ($analyticsReportType === 'inventory'): ?>
                      <th>SKU</th>
                      <th>Product</th>
                      <th>Category</th>
                      <th>Quantity</th>
                      <th>Unit Price</th>
                      <th>Per Unit</th>
                      <th>Variations</th>
                      <th>Total Value</th>
                      <th>Supplier</th>
                      <th>Location</th>
                    <?php elseif ($analyticsReportType === 'orders'): ?>
                      <th>Order ID</th>
                      <th>Date</th>
                      <th>Item</th>
                      <th>Per Unit</th>
                      <th>Variation</th>
                      <th>Supplier</th>
                      <th>Qty</th>
                      <th>Unit Price</th>
                      <th>Total Amount</th>
                      <th>Status</th>
                      <th>Order Type</th>
                      <th>Ordered By</th>
                    <?php else: ?>
                      <th>ID</th>
                      <th>Product</th>
                      <th>Variation</th>
                      <th>Type</th>
                      <th>Per-Unit Price</th>
                      <th>Date</th>
                      <th>Status</th>
                    <?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($analyticsData as $row): ?>
                    <?php if ($analyticsReportType === 'sales'): ?>
                      <?php
                        $unit_types_str = $row['unit_types'] ?? '';
                        $variations_str = $row['variations'] ?? '';
                        $perUnitDisplay = !empty($unit_types_str) ? $unit_types_str : 'N/A';
                        if (!empty($variations_str)) {
                            $var_parts = explode(', ', $variations_str);
                            $formatted_vars = array_map('formatVariationForDisplay', $var_parts);
                            $variationDisplay = implode(', ', $formatted_vars);
                        } else {
                            $variationDisplay = 'N/A';
                        }
                      ?>
                      <tr>
                        <td><?= htmlspecialchars($row['date']) ?></td>
                        <td><?= htmlspecialchars($row['item_name'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($perUnitDisplay) ?></td>
                        <td><?= htmlspecialchars($variationDisplay) ?></td>
                        <td><?= htmlspecialchars($row['total_quantity']) ?></td>
                        <td>₱<?= number_format($row['total_amount'], 2) ?></td>
                        <td><?= htmlspecialchars($row['transaction_count']) ?></td>
                        <td><?= htmlspecialchars($row['cashier'] ?? 'N/A') ?></td>
                      </tr>
                    <?php elseif ($analyticsReportType === 'inventory'): ?>
                      <?php
                        $invId = (int)($row['inventory_id'] ?? 0);
                        $varsRow = [];
                        try {
                            $varsRow = $invVariation->getByInventory($invId);
                        } catch (Throwable $e) {
                            $varsRow = [];
                        }
                        $unitTypes = array_unique(array_filter(array_map(fn($v) => $v['unit_type'] ?? null, $varsRow)));
                        $perUnitDisplay = count($unitTypes) === 1 ? $unitTypes[0] : (count($unitTypes) > 1 ? 'Mixed' : '');
                        $varNames = array_filter(array_map(fn($v) => $v['variation'] ?? '', $varsRow));
                        $formattedNames = array_map('formatVariationForDisplay', $varNames);
                        $variationDisplay = implode(', ', $formattedNames);
                      ?>
                      <tr>
                        <td><?= htmlspecialchars($row['sku']) ?></td>
                        <td><?= htmlspecialchars($row['name']) ?></td>
                        <td><?= htmlspecialchars($row['category']) ?></td>
                        <td><?= (int)$row['quantity'] ?></td>
                        <td>₱<?= number_format($row['unit_price'], 2) ?></td>
                        <td><?= htmlspecialchars($perUnitDisplay) ?></td>
                        <td><?= htmlspecialchars($variationDisplay) ?></td>
                        <td>₱<?= number_format($row['total_value'], 2) ?></td>
                        <td><?= htmlspecialchars($row['supplier_name'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($row['location']) ?></td>
                      </tr>
                    <?php elseif ($analyticsReportType === 'orders'): ?>
                      <tr>
                        <td><?= htmlspecialchars($row['id']) ?></td>
                        <td><?= date('M d, Y', strtotime($row['order_date'])) ?></td>
                        <td><?= htmlspecialchars($row['item_name'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($row['unit_type'] ?? '') ?></td>
                        <td><?= htmlspecialchars(formatVariationForDisplay($row['variation'] ?? '')) ?></td>
                        <td><?= htmlspecialchars($row['supplier_name'] ?? 'N/A') ?></td>
                        <td><?= (int)$row['quantity'] ?></td>
                        <td>₱<?= number_format($row['unit_price'], 2) ?></td>
                        <td>₱<?= number_format($row['total_amount'], 2) ?></td>
                        <td><?= htmlspecialchars($row['confirmation_status']) ?></td>
                        <td><?= htmlspecialchars($row['order_type']) ?></td>
                        <td><?= htmlspecialchars($row['ordered_by'] ?? 'N/A') ?></td>
                      </tr>
                    <?php else: ?>
                      <?php
                        $variationKey = $row['variation'] ?? null;
                        if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                            $variationKey = null;
                        }
                        $typeDisplay = $row['alert_type'] ?? 'reorder';
                      ?>
                      <tr>
                        <td><?= htmlspecialchars($row['alert_id'] ?? $row['id'] ?? '') ?></td>
                        <td><?= htmlspecialchars($row['name'] ?? $row['item_name'] ?? 'N/A') ?></td>
                        <td>
                          <?php if ($variationKey): ?>
                            <span class="badge bg-info"><?= htmlspecialchars(formatVariationForDisplay($variationKey)) ?></span>
                          <?php else: ?>
                            <span class="badge bg-secondary">Base Stock</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($typeDisplay === 'low_stock'): ?>
                            <span class="badge bg-warning text-dark">Low Stock</span>
                          <?php elseif ($typeDisplay === 'out_of_stock'): ?>
                            <span class="badge bg-danger">Out</span>
                          <?php else: ?>
                            <span class="badge bg-info">Reorder</span>
                          <?php endif; ?>
                        </td>
                        <td>₱<?= number_format($row['unit_price'] ?? 0, 2) ?></td>
                        <td><?= date('M d, Y', strtotime($row['alert_date'] ?? 'now')) ?></td>
                        <td>
                          <?php if ($row['is_resolved'] ?? 0): ?>
                            <span class="badge bg-success">Resolved</span>
                          <?php else: ?>
                            <span class="badge bg-danger">Unresolved</span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </tbody>
              </table>
              </div>
            <?php else: ?>
              <p class="text-muted mb-0">No analytics data found for the selected filters.</p>
            <?php endif; ?>
          </div>
        </div>

        <!-- Recent Sales -->
        <div class="row">
          <div class="col-md-6 mb-4">
            <div class="card">
              <div class="card-header d-flex justify-content-between align-items-center">
                <h5>Recent Sales</h5>
                <a href="sales.php" class="btn btn-sm btn-primary">View All</a>
              </div>
              <div class="card-body table-responsive">
                <table class="table table-striped table-sm">
                  <thead><tr><th>Item</th><th>Per Unit</th><th>Variations</th><th>Qty</th><th>Amount</th><th>Date</th></tr></thead>
                  <tbody>
                    <?php while($row = $recent_sales->fetch(PDO::FETCH_ASSOC)): ?>
                    <?php
                      $unit = '';
                      $variationStr = '';
                      if (!empty($row['inventory_id'])) {
                        try {
                          $variants = $invVariation->getByInventory((int)$row['inventory_id']);
                          if (is_array($variants) && count($variants) > 0) {
                            $unitTypes = [];
                            $names = [];
                            foreach ($variants as $v) {
                              $ut = trim((string)($v['unit_type'] ?? ''));
                              if ($ut !== '') { $unitTypes[$ut] = true; }
                            $vn = trim((string)($v['variation'] ?? ''));
                            if ($vn !== '') { 
                              // Format variation for display (combine values only)
                              $formatted = formatVariationForDisplay($vn);
                              $names[] = $formatted; 
                            }
                          }
                          $keys = array_keys($unitTypes);
                          if (count($keys) > 1)      { $unit = 'Mixed'; }
                          elseif (count($keys) === 1) { $unit = $keys[0]; }
                          $variationStr = implode(', ', $names);
                          }
                        } catch (Throwable $e) { /* ignore */ }
                      }
                    ?>
                    <tr>
                      <td><?= htmlspecialchars($row['item_name']) ?></td>
                      <td><?= htmlspecialchars($unit) ?></td>
                      <td><?= htmlspecialchars($variationStr) ?></td>
                      <td><?= $row['quantity'] ?></td>
                      <td>₱<?= number_format($row['total_amount'],2) ?></td>
                      <td><?= date('M d, Y',strtotime($row['transaction_date'])) ?></td>
                    </tr>
                    <?php endwhile; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Alert History -->
          <div class="col-md-6 mb-4">
            <div class="card">
              <div class="card-header d-flex justify-content-between align-items-center">
                <h5>Alert History</h5>
                <a href="alerts.php" class="btn btn-sm btn-primary">View All</a>
              </div>
              <div class="card-body table-responsive">
                <table class="table table-striped table-sm">
                  <thead>
                    <tr>
                      <th>Product</th>
                      <th>Variation</th>
                      <th>Type</th>
                      <th>Date</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php 
                    $historyCount = 0;
                    foreach ($recentAlerts as $row): 
                      $historyCount++;
                      
                      // Get inventory details
                      $invId = (int)($row['inventory_id'] ?? 0);
                      $itemName = 'Product #' . $invId;
                      $unitPrice = 0;
                      $reorderThreshold = 0;
                      $currentStock = 0;
                      
                      try {
                        $inventory->id = $invId;
                        if ($inventory->readOne()) {
                          $itemName = $inventory->name ?? $itemName;
                          $unitPrice = (float)($inventory->unit_price ?? 0);
                          $reorderThreshold = (int)($inventory->reorder_threshold ?? 0);
                        }
                      } catch (Exception $e) {
                        error_log("Error loading inventory for alert: " . $e->getMessage());
                      }
                      
                      // Get variation and calculate current stock
                      $variationKey = $row['variation'] ?? null;
                      if ($variationKey && strtolower(trim((string)$variationKey)) === 'null') {
                        $variationKey = null;
                      }
                      
                      // Calculate current stock based on inventory.php logic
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
                      
                      // Determine alert type based on CURRENT stock (matching alerts.php logic)
                      $currentAlertType = 'reorder'; // default
                      
                      if ($currentStock <= 0) {
                        $currentAlertType = 'out_of_stock';
                      } elseif ($reorderThreshold > 0 && $currentStock <= $reorderThreshold) {
                        $currentAlertType = 'low_stock';
                      } else {
                        $storedType = $row['alert_type'] ?? 'reorder';
                        if ($storedType === 'low_stock' || $storedType === 'out_of_stock') {
                          $currentAlertType = 'reorder';
                        } else {
                          $currentAlertType = $storedType;
                        }
                      }
                    ?>
                    <tr class="<?= $row['is_resolved'] ? '' : ($currentAlertType === 'out_of_stock' ? 'table-danger' : 'table-warning') ?>">
                      <td><?= htmlspecialchars($itemName) ?></td>
                      <td>
                        <?php if ($variationKey): ?>
                          <span class="badge bg-info"><?= htmlspecialchars(formatVariationForDisplay($variationKey)) ?></span>
                        <?php else: ?>
                          <span class="text-muted">Base Stock</span>
                        <?php endif; ?>
                      </td>
                      <td>
                        <?php if ($currentAlertType === 'low_stock'): ?>
                          <span class="badge bg-warning">Low Stock</span>
                        <?php elseif ($currentAlertType === 'out_of_stock'): ?>
                          <span class="badge bg-danger">Out of Stock</span>
                        <?php else: ?>
                          <span class="badge bg-info">Reorder</span>
                        <?php endif; ?>
                      </td>
                      <td><?= date('M d, Y', strtotime($row['alert_date'])) ?></td>
                      <td>
                        <?php if ($row['is_resolved']): ?>
                          <span class="badge bg-success">Resolved</span>
                        <?php else: ?>
                          <span class="badge bg-danger">Unresolved</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                    <?php 
                    endforeach;
                    if ($historyCount === 0): 
                    ?>
                    <tr>
                      <td colspan="5" class="text-center py-4 text-muted">No alert history found.</td>
                    </tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Recent Orders -->
        <div class="row mb-4">
          <div class="col-12">
            <div class="card">
              <div class="card-header d-flex justify-content-between align-items-center">
                <h5>Recent Orders</h5>
                <a href="orders.php" class="btn btn-sm btn-primary">View All</a>
              </div>
              <div class="card-body table-responsive">
                <table class="table table-striped table-sm">
                  <thead>
                    <tr><th>#</th><th>Item</th><th>Per Unit</th><th>Variation</th><th>Supplier</th><th>Qty</th><th>Status</th><th>Date</th></tr>
                  </thead>
                  <tbody>
                    <?php while($row = $recent_orders->fetch(PDO::FETCH_ASSOC)): ?>
                    <?php
                      // Prefer using order's stored unit_type and variation if available; fallback to inventory variants
                      $unit = '';
                      $variation = '';
                      if (!empty($row['unit_type'])) {
                        $unit = (string)$row['unit_type'];
                      }
                      if (!empty($row['variation'])) {
                        $variation = (string)$row['variation'];
                      }
                      if ($unit === '' || $variation === '') {
                        if (!empty($row['inventory_id'])) {
                          try {
                            $variants = $invVariation->getByInventory((int)$row['inventory_id']);
                            if (is_array($variants) && count($variants) > 0) {
                              $unitTypes = [];
                              $names = [];
                              foreach ($variants as $v) {
                                $ut = trim((string)($v['unit_type'] ?? ''));
                                if ($ut !== '') { $unitTypes[$ut] = true; }
                                $vn = trim((string)($v['variation'] ?? ''));
                                if ($vn !== '') { $names[] = $vn; }
                              }
                              $keys = array_keys($unitTypes);
                              if ($unit === '') {
                                if (count($keys) > 1)      { $unit = 'Mixed'; }
                                elseif (count($keys) === 1) { $unit = $keys[0]; }
                              }
                              if ($variation === '') { 
                                $formattedNames = array_map('formatVariationForDisplay', $names);
                                $variation = implode(', ', $formattedNames); 
                              }
                            }
                          } catch (Throwable $e) { /* ignore */ }
                        }
                      }
                    ?>
                    <tr>
                      <td><?= $row['id'] ?></td>
                      <td><?= htmlspecialchars($row['item_name']) ?></td>
                      <td><?= htmlspecialchars($unit) ?></td>
                      <td><?= htmlspecialchars($variation) ?></td>
                      <td><?= htmlspecialchars($row['supplier_name']) ?></td>
                      <td><?= $row['quantity'] ?></td>
                      <td>
                        <?php if ($row['confirmation_status'] == 'pending'): ?>
                          <span class="badge bg-warning">Pending</span>
                        <?php elseif ($row['confirmation_status'] == 'confirmed'): ?>
                          <span class="badge bg-success">Confirmed</span>
                        <?php elseif ($row['confirmation_status'] == 'delivered'): ?>
                          <span class="badge bg-primary">Delivered</span>
                        <?php elseif ($row['confirmation_status'] == 'completed'): ?>
                          <span class="badge bg-info">Completed</span>
                        <?php else: ?>
                          <span class="badge bg-danger">Cancelled</span>
                        <?php endif; ?>
                      </td>
                      <td><?= date('M d, Y',strtotime($row['order_date'])) ?></td>
                    </tr>
                    <?php endwhile; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </main>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      const chartErrorAlert = document.getElementById('chartErrorAlert');
      const showChartError = (message) => {
        if (!chartErrorAlert) return;
        chartErrorAlert.classList.remove('d-none');
        if (message) {
          chartErrorAlert.innerText = message;
        }
      };
      const chartPayload = <?= json_encode($analyticsChartMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      if (!chartPayload || !Array.isArray(chartPayload.labels) || chartPayload.labels.length === 0) {
        return;
      }
      if (typeof Chart === 'undefined') {
        showChartError('Charts failed to load. Please check your internet connection.');
        return;
      }

      const palette = ['#4e73df','#1cc88a','#36b9cc','#f6c23e','#e74a3b','#858796','#fd7e14','#20c997','#6610f2','#0dcaf0'];
      const labels = chartPayload.labels;
      const lineData = (chartPayload.line || []).map(val => Number(val) || 0);
      const barData  = (chartPayload.bar  || []).map(val => Number(val) || 0);
      const pieData  = (chartPayload.pie  || []).map(val => Number(val) || 0);

      const commonOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: true, position: 'top' },
          tooltip: { mode: 'index', intersect: false }
        },
        scales: {
          y: {
            beginAtZero: true,
            ticks: { precision: 0 }
          }
        }
      };

      try {
        const lineCtx = document.getElementById('analyticsLineChart');
        if (lineCtx) {
          new Chart(lineCtx, {
            type: 'line',
            data: {
              labels,
              datasets: [{
                label: chartPayload.lineLabel || 'Trend',
                data: lineData,
                borderColor: '#4e73df',
                backgroundColor: 'rgba(78,115,223,0.15)',
                borderWidth: 2,
                tension: 0.35,
                pointRadius: 4,
                fill: true
              }]
            },
            options: commonOptions
          });
        }

        const barCtx = document.getElementById('analyticsBarChart');
        if (barCtx) {
          new Chart(barCtx, {
            type: 'bar',
            data: {
              labels,
              datasets: [{
                label: chartPayload.barLabel || 'Totals',
                data: barData,
                backgroundColor: 'rgba(28,200,138,0.6)',
                borderColor: '#1cc88a',
                borderWidth: 1.5,
                borderRadius: 4,
              }]
            },
            options: commonOptions
          });
        }

        const pieCtx = document.getElementById('analyticsPieChart');
        if (pieCtx) {
          const pieColors = labels.map((_, idx) => palette[idx % palette.length]);
          new Chart(pieCtx, {
            type: 'pie',
            data: {
              labels,
              datasets: [{
                label: chartPayload.pieLabel || 'Share',
                data: pieData,
                backgroundColor: pieColors,
                borderColor: '#ffffff',
                borderWidth: 1
              }]
            },
            options: {
              responsive: true,
              maintainAspectRatio: false,
              plugins: {
                legend: { position: 'bottom' }
              }
            }
          });
        }
      } catch (chartError) {
        console.error('Dashboard analytics chart error:', chartError);
        showChartError('Charts encountered a rendering issue. See console for details.');
      }
    });
  </script>
  <script src="https://kit.fontawesome.com/a076d05399.js" crossorigin="anonymous"></script>
  <script src="assets/js/notifications.js"></script>
</body>
</html>
