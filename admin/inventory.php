<?php
/**
 * Separation Policy: Admin inventory pricing changes are decoupled from supplier data.
 *
 * - Admin changes are explicitly saved, validated, and tracked before any sync.
 * - A separate admin-side cache at `cache/admin_inventory` records versioned change history.
 * - Supplier-facing code and storage under `supplier/` must not consume admin caches.
 * - Access control: only `$_SESSION['admin']` may write to admin caches; suppliers are blocked.
 * - This page writes best‑effort change records; failures here do not affect core workflows.
 *
 * Do not introduce direct reads/writes between `admin/*` and `supplier/*`.
 * Any synchronization to POS should read from admin-authorized endpoints only.
 */
// ====== Access control & dependencies (corrected) ======
include_once '../config/session.php';   // namespaced sessions (admin/staff)
require_once '../config/database.php';  // DB connection
require_once '../models/alert_log.php';
require_once '../models/inventory_variation.php';
// Supplier catalog models for mirroring
 

// Load all model classes this page uses
require_once '../models/inventory.php';
require_once '../models/supplier.php';
require_once '../models/order.php';
require_once '../models/admin_order.php';
require_once '../models/payment.php';
require_once '../models/delivery.php';
require_once '../models/sales_transaction.php';
require_once '../models/alert_log.php';
// If your dashboard uses more models, include them here with require_once
require_once '../models/stock_calculator.php';

// ---- Admin auth guard (namespaced) ----
if (empty($_SESSION['admin']['user_id'])) {
    header("Location: ../login.php");
    exit();
}
if (($_SESSION['admin']['role'] ?? null) !== 'management') {
    header("Location: ../login.php");
    exit();
}

// ---- CSRF token setup ----
if (empty($_SESSION['csrf_token'])) {
    try {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        $_SESSION['csrf_token'] = sha1(uniqid('csrf', true));
    }
}

// ---- Instantiate dependencies ----
try {
    $db = (new Database())->getConnection();
} catch (Throwable $e) {
    http_response_code(503);
    echo '<div style="padding:12px;margin:16px;border:1px solid #e33;color:#a00;background:#fee">'
        . 'Database connection failed. Please ensure MySQL is running and configured. '
        . htmlspecialchars($e->getMessage())
        . '</div>';
    exit;
}
$inventory  = new Inventory($db);
$supplier   = new Supplier($db);
$order      = new Order($db);
$adminOrder = new AdminOrder($db);
$paymentModel = new Payment($db);
$deliveryModel = new Delivery($db);
$sales      = new SalesTransaction($db);
$alert      = new AlertLog($db);
$invVariation = new InventoryVariation($db);
$adminId = (int)($_SESSION['admin']['user_id'] ?? 0);

/**
 * Persist variation price and stock edits into inventory_variations.
 * Shared by both AJAX update endpoint and the standard edit form submit.
 */
function applyVariationPriceStockEdits(
    PDO $db,
    InventoryVariation $invVar,
    int $inventoryId,
    string $unitType,
    array $priceKeys,
    array $priceVals,
    array $stockKeys,
    array $stockVals
) {
    if ($inventoryId <= 0) { return; }
    $unitType = $unitType ?: 'per piece';

    // Update prices
    if (!empty($priceKeys) && !empty($priceVals)) {
        foreach ($priceKeys as $idx => $key) {
            $key = trim((string)$key);
            $valRaw = $priceVals[$idx] ?? '';
            if ($key === '') { continue; }
            if ($valRaw === '' && $valRaw !== '0') { continue; }
            $price = (float)$valRaw;
            if ($price < 0) { $price = 0; }
            try {
                $existingPrice = $invVar->getPrice($inventoryId, $key, $unitType);
                $existingStock = $invVar->getStock($inventoryId, $key, $unitType);
                if ($existingPrice === null && $existingStock === 0) {
                    $invVar->createVariant($inventoryId, $key, $unitType, 0, $price);
                } else {
                    $invVar->updatePrice($inventoryId, $key, $unitType, $price);
                }
            } catch (Throwable $ie) {
                error_log("Inventory price update error for variation '{$key}': " . $ie->getMessage());
            }
        }
    }

    // Update stocks
    if (!empty($stockKeys) && !empty($stockVals)) {
        foreach ($stockKeys as $idx => $key) {
            $key = trim((string)$key);
            $stockRaw = $stockVals[$idx] ?? '';
            if ($key === '') { continue; }
            if ($stockRaw === '' && $stockRaw !== '0' && $stockRaw !== 0) { continue; }
            $stock = (int)$stockRaw;
            if ($stock < 0) { $stock = 0; }
            try {
                $existingStock = $invVar->getStock($inventoryId, $key, $unitType);
                if ($existingStock === 0 && $stock > 0) {
                    $existingPrice = $invVar->getPrice($inventoryId, $key, $unitType);
                    $invVar->createVariant($inventoryId, $key, $unitType, $stock, $existingPrice);
                } else {
                    $invVar->updateStock($inventoryId, $key, $unitType, $stock);
                }
            } catch (Throwable $ie) {
                error_log("Inventory stock update error for variation '{$key}': " . $ie->getMessage());
            }
        }
    }
}

/**
 * Format stored variation keys (e.g., "Brand:Adidas|Size:Large") for display.
 * Mirrors the helper used in admin/orders.php so UI remains consistent.
 */
function formatVariationForDisplay(?string $variation): string
{
    $variation = trim((string)$variation);
    if ($variation === '' || strtolower($variation) === 'null') {
        return '';
    }
    if (strpos($variation, '|') === false && strpos($variation, ':') === false) {
        return $variation;
    }
    $parts = explode('|', $variation);
    $labels = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '' || strtolower($part) === 'null') {
            continue;
        }
        $av = explode(':', $part, 2);
        if (count($av) === 2) {
            $labels[] = trim($av[1]);
        } else {
            $labels[] = $part;
        }
    }
    return implode(' - ', array_filter($labels, static function ($label) {
        return $label !== '';
    }));
}

/**
 * Determine if a variation should be displayed in UI dropdowns.
 * Matches the criteria used in admin/orders.php.
 */
function isCombinationVariation(?string $variation): bool
{
    $variation = trim((string)$variation);
    if ($variation === '' || strtolower($variation) === 'null') {
        return false;
    }
    if (strpos($variation, '|') !== false) {
        return true;
    }
    // Allow single labels like "Red" (no colon), but skip raw attribute keys like "Color:Red".
    return strpos($variation, ':') === false;
}

// Initialize unit type and variation mappings for admin inventory
require_once '../lib/unit_variations.php';
$UNIT_TYPE_CODE_MAP = [];
// Augment unit type code map from database
try {
    $stmtUtAll = $db->query("SELECT code, name FROM unit_types WHERE COALESCE(is_deleted,0)=0");
    while ($row = $stmtUtAll->fetch(PDO::FETCH_ASSOC)) {
        $c = isset($row['code']) ? trim((string)$row['code']) : '';
        $n = isset($row['name']) ? trim((string)$row['name']) : '';
        if ($c !== '' && $n !== '') {
            // Normalize to 'per <name>' for consistency with backend
            $norm = 'per ' . strtolower($n);
            $UNIT_TYPE_CODE_MAP[$c] = $norm;
        }
    }
} catch (Throwable $e) { /* best-effort; non-fatal if unit_types is empty */ }



// ====== (Keep your existing page logic below) ======
// From here down, keep your original code (queries, computations, HTML).
// For example, if you previously computed variables like $total_inventory,
// $total_suppliers, $pending_orders, etc., leave that logic as-is.



$inventory = new Inventory($db);
$supplier = new Supplier($db);

// Get all suppliers for dropdown
$suppliers = $supplier->readAll();
$suppliersArr = [];
while ($row = $suppliers->fetch(PDO::FETCH_ASSOC)) {
    $suppliersArr[] = $row;
}

// AJAX: Update inventory attributes with validation and admin auth
if ($_SERVER['REQUEST_METHOD'] === 'POST' 
    && isset($_POST['action']) 
    && $_POST['action'] === 'update_inventory'
) {
    header('Content-Type: application/json');
    if (empty($_SESSION['admin']['user_id'])) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $sku = isset($_POST['sku']) ? trim((string)$_POST['sku']) : '';
    $name = isset($_POST['name']) ? trim((string)$_POST['name']) : '';
    $category = isset($_POST['category']) ? trim((string)$_POST['category']) : '';
    $description = isset($_POST['description']) ? trim((string)$_POST['description']) : '';
    $location = isset($_POST['location']) ? trim((string)$_POST['location']) : '';
    $reorder = isset($_POST['reorder_threshold']) ? (int)$_POST['reorder_threshold'] : 0;
    $varKeys = isset($_POST['variation_price_keys']) && is_array($_POST['variation_price_keys']) ? $_POST['variation_price_keys'] : [];
    $varVals = isset($_POST['variation_price_vals']) && is_array($_POST['variation_price_vals']) ? $_POST['variation_price_vals'] : [];
    $varStockKeys = isset($_POST['variation_stock_keys']) && is_array($_POST['variation_stock_keys']) ? $_POST['variation_stock_keys'] : [];
    $varStockVals = isset($_POST['variation_stock_vals']) && is_array($_POST['variation_stock_vals']) ? $_POST['variation_stock_vals'] : [];
    if ($id <= 0 || $sku === '' || $name === '' || $reorder < 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid input']);
        exit;
    }
    try {
        $db->beginTransaction();
        $inventory->id = $id;
        if (!$inventory->readOne()) {
            $db->rollBack();
            echo json_encode(['success' => false, 'message' => 'Item not found']);
            exit;
        }
        // Update editable fields only; preserve quantity/unit_price/supplier_id
        $inventory->sku = $sku;
        $inventory->name = $name;
        $inventory->description = $description;
        $inventory->reorder_threshold = $reorder;
        $inventory->category = $category;
        $inventory->location = $location;
        if (!$inventory->update()) {
            $db->rollBack();
            echo json_encode(['success' => false, 'message' => 'Update failed']);
            exit;
        }
        // Process variation price and stock updates if provided
        if ((!empty($varKeys) && !empty($varVals)) || (!empty($varStockKeys) && !empty($varStockVals))) {
            try {
                $invVar = new InventoryVariation($db);
                $unitType = $inventory->unit_type ?? 'per piece';
                applyVariationPriceStockEdits(
                    $db,
                    $invVar,
                    (int)$inventory->id,
                    $unitType,
                    $varKeys,
                    $varVals,
                    $varStockKeys,
                    $varStockVals
                );
                // Admin-only cache write for change broadcasting
                try {
                    $baseCacheDir = dirname(__DIR__) . '/cache/admin_inventory';
                    $changesDir = $baseCacheDir . '/changes';
                    if (!is_dir($changesDir)) { @mkdir($changesDir, 0777, true); }
                    $versionsFile = $baseCacheDir . '/versions.json';
                    $versions = [];
                    if (file_exists($versionsFile)) {
                        $raw = file_get_contents($versionsFile);
                        $parsed = json_decode($raw, true);
                        if (is_array($parsed)) { $versions = $parsed; }
                    }
                    $invId = (int)$inventory->id;
                    $newVersion = isset($versions[$invId]) ? (int)$versions[$invId] + 1 : 1;
                    // Collect current variation prices
                    $variantStmt = $invVar->getByInventory($invId);
                    $variants = [];
                    if ($variantStmt) {
                        while ($vr = $variantStmt->fetch(PDO::FETCH_ASSOC)) {
                            $variants[$vr['variation']] = [
                                'unit_type' => $vr['unit_type'] ?? ($inventory->unit_type ?? 'per piece'),
                                'unit_price' => isset($vr['unit_price']) ? (float)$vr['unit_price'] : null,
                                'stock' => isset($vr['stock']) ? (int)$vr['stock'] : null,
                                'last_updated' => $vr['last_updated'] ?? null
                            ];
                        }
                    }
                    $record = [
                        'inventory_id' => $invId,
                        'version' => $newVersion,
                        'committed' => true,
                        'changed_by' => $_SESSION['admin']['user_id'] ?? null,
                        'role' => 'admin',
                        'timestamp' => date('c'),
                        'unit_type' => $inventory->unit_type ?? 'per piece',
                        'unit_price' => (float)$inventory->unit_price,
                        'variants' => $variants
                    ];
                    @file_put_contents($changesDir . "/inventory_{$invId}.json", json_encode($record, JSON_PRETTY_PRINT));
                    $versions[$invId] = $newVersion;
                    @file_put_contents($versionsFile, json_encode($versions, JSON_PRETTY_PRINT));
                } catch (Throwable $e3) { /* ignore cache write failures */ }
            } catch (Throwable $e2) { /* ignore variation processing errors */ }
        }
        $db->commit();
        echo json_encode(['success' => true, 'id' => $id]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
    exit;
}

// Process form submission
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        // CSRF validation for form posts (non-AJAX)
        $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!$isAjax && (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfToken))) {
            $message = "Security check failed. Please refresh and try again.";
            $messageType = "danger";
        } else {
            // Handle unit type operations
            if ($_POST['action'] === 'add_unit_type') {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    $code = isset($_POST['code']) ? trim((string)$_POST['code']) : '';
                    $name = isset($_POST['name']) ? trim((string)$_POST['name']) : '';
                    if ($code === '' || $name === '') {
                        echo json_encode(['success' => false, 'message' => 'Code and name are required']);
                        exit;
                    }
                    if (!preg_match('/^[A-Za-z0-9]{1,16}$/', $code)) {
                        echo json_encode(['success' => false, 'message' => 'Invalid code format']);
                        exit;
                    }
                    try {
                        $db->beginTransaction();
                        $chk = $db->prepare("SELECT COUNT(*) AS c FROM unit_types WHERE code = :c");
                        $chk->execute([':c' => $code]);
                        $cntRow = $chk->fetch(PDO::FETCH_ASSOC);
                        if ((int)($cntRow['c'] ?? 0) > 0) {
                            $db->rollBack();
                            echo json_encode(['success' => false, 'message' => 'Code already exists']);
                            exit;
                        }
                        $stmtIns = $db->prepare("INSERT INTO unit_types (code, name) VALUES (:c, :n)");
                        $stmtIns->execute([':c' => $code, ':n' => $name]);
                        $db->commit();
                        $norm = 'per ' . strtolower($name);
                        echo json_encode(['success' => true, 'code' => $code, 'name' => $name, 'normalized' => $norm]);
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) { $db->rollBack(); }
                        echo json_encode(['success' => false, 'message' => 'Add error: ' . $e->getMessage()]);
                    }
                    exit;
                }
            } elseif ($_POST['action'] === 'update_unit_type') {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    $code = isset($_POST['code']) ? trim((string)$_POST['code']) : '';
                    $name = isset($_POST['name']) ? trim((string)$_POST['name']) : '';
                    if ($code === '' || $name === '') {
                        echo json_encode(['success' => false, 'message' => 'Code and name are required']);
                        exit;
                    }
                    try {
                        $db->beginTransaction();
                        $stmtInfo = $db->prepare("SELECT id FROM unit_types WHERE code = :c LIMIT 1");
                        $stmtInfo->execute([':c' => $code]);
                        $row = $stmtInfo->fetch(PDO::FETCH_ASSOC);
                        $utId = isset($row['id']) ? (int)$row['id'] : 0;
                        if (!$utId) {
                            $db->rollBack();
                            echo json_encode(['success' => false, 'message' => 'Unit type not found']);
                            exit;
                        }
                        $stmtUpd = $db->prepare("UPDATE unit_types SET name = :n WHERE id = :id");
                        $stmtUpd->execute([':n' => $name, ':id' => $utId]);
                        $db->commit();
                        $norm = 'per ' . strtolower($name);
                        echo json_encode(['success' => true, 'code' => $code, 'name' => $name, 'normalized' => $norm]);
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) { $db->rollBack(); }
                        echo json_encode(['success' => false, 'message' => 'Update error: ' . $e->getMessage()]);
                    }
                    exit;
                }
            } elseif ($_POST['action'] === 'delete_unit_type') {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    $code = isset($_POST['code']) ? trim((string)$_POST['code']) : '';
                    if ($code === '') {
                        echo json_encode(['success' => false, 'message' => 'Missing unit type code']);
                        exit;
                    }
                    try {
                        $db->beginTransaction();
                        $stmtInfo = $db->prepare("SELECT id, name FROM unit_types WHERE code = :c LIMIT 1");
                        $stmtInfo->execute([':c' => $code]);
                        $row = $stmtInfo->fetch(PDO::FETCH_ASSOC);
                        $utId = isset($row['id']) ? (int)$row['id'] : 0;
                        if (!$utId) {
                            $db->rollBack();
                            echo json_encode(['success' => false, 'message' => 'Unit type not found']);
                            exit;
                        }
                        $normalized = 'per ' . strtolower($row['name'] ?? '');
                        $fallback = 'per piece';
                        try {
                            $stmtUpdCatalog = $db->prepare("UPDATE inventory SET unit_type = :fallback WHERE unit_type = :norm");
                            $stmtUpdCatalog->execute([':fallback' => $fallback, ':norm' => $normalized]);
                        } catch (Throwable $e) {}
                        try {
                            $stmtUpdVariations = $db->prepare("UPDATE inventory_variations SET unit_type = :fallback WHERE unit_type = :norm");
                            $stmtUpdVariations->execute([':fallback' => $fallback, ':norm' => $normalized]);
                        } catch (Throwable $e) {}
                        $stmtDelUnit = $db->prepare("DELETE FROM unit_types WHERE id = :id");
                        $stmtDelUnit->execute([':id' => $utId]);
                        $db->commit();
                        echo json_encode(['success' => true, 'code' => $code]);
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) { $db->rollBack(); }
                        echo json_encode(['success' => false, 'message' => 'Delete error: ' . $e->getMessage()]);
                    }
                    exit;
                }
            }
            // Add new inventory item
            elseif ($_POST['action'] === 'add') {
                // Basic input validation and normalization
                $sku = trim($_POST['sku'] ?? '');
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $quantity = 0; // Base quantity held at 0; stock tracked per variation
                $reorder_threshold = (int)($_POST['reorder_threshold'] ?? 0);
                $category = trim($_POST['category'] ?? '');
                $unit_price = 0.0; // Base unit price held at 0; price tracked per variation
                $location = trim($_POST['location'] ?? '');

                // Enforce admin-side independence: never link to supplier_id
                $inventory->supplier_id = null;

                // Validate required fields
                if ($sku === '' || $name === '') {
                    $message = "Error: SKU and Name are required.";
                    $messageType = "danger";
                } else if (!is_numeric($reorder_threshold) || (int)$reorder_threshold < 0) {
                    $message = "Error: Reorder threshold must be a non-negative integer.";
                    $messageType = "danger";
                } else {
                    // Check for duplicate SKU
                    try {
                        $checkStmt = $db->prepare("SELECT id FROM inventory WHERE sku = ? LIMIT 1");
                        $checkStmt->execute([$sku]);
                        if ($checkStmt->fetch()) {
                            $message = "Error: SKU already exists. Please use a unique SKU.";
                            $messageType = "danger";
                        } else {
                            $inventory->sku = $sku;
                            $inventory->name = $name;
                            $inventory->description = $description;
                            $inventory->quantity = 0;
                            $inventory->reorder_threshold = (int)$reorder_threshold;
                            $inventory->category = $category;
                            $inventory->unit_price = 0.0;
                            $inventory->location = $location;

                            // Normalize and validate unit_type
                            $unit_type_input = isset($_POST['unit_type']) ? strtolower(trim($_POST['unit_type'])) : 'per piece';
                            $valid_unit_types = ['per piece','per kilo','per box','per meter','per gallon','per bag','per sheet'];
                            if (!in_array($unit_type_input, $valid_unit_types, true)) {
                                $unit_type_input = 'per piece';
                            }
                            
                            try {
                                $db->beginTransaction();
                                
                                // Create inventory item
                                if ($inventory->create()) {
                                    $inventory_id = (int)$db->lastInsertId();
                                    
                                    // Update unit_type and last_updated if columns exist
                                    try {
                                        $checkCol = $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inventory' AND column_name = 'unit_type'")->fetchColumn();
                                        $checkLastUpdated = $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inventory' AND column_name = 'last_updated'")->fetchColumn();
                                        
                                        $updateFields = [];
                                        $updateParams = [':iid' => $inventory_id];
                                        
                                        if ($checkCol) {
                                            $updateFields[] = 'unit_type = :ut';
                                            $updateParams[':ut'] = $unit_type_input;
                                        }
                                        
                                        if ($checkLastUpdated) {
                                            $updateFields[] = 'last_updated = NOW()';
                                        }
                                        
                                        if (!empty($updateFields)) {
                                            $updateSql = "UPDATE inventory SET " . implode(', ', $updateFields) . " WHERE id = :iid";
                                            $stmtUpdate = $db->prepare($updateSql);
                                            $stmtUpdate->execute($updateParams);
                                        }
                                    } catch (Exception $e) {
                                        error_log("Error updating unit_type/last_updated: " . $e->getMessage());
                                    }

                                    // Process variations if provided
                                    $track = isset($_POST['track_variations']);
                                    $variations = isset($_POST['variations']) && is_array($_POST['variations']) ? $_POST['variations'] : [];
                                    $variationPrices = isset($_POST['variation_prices']) && is_array($_POST['variation_prices']) ? $_POST['variation_prices'] : [];
                                    $variationStocks = isset($_POST['variation_stocks']) && is_array($_POST['variation_stocks']) ? $_POST['variation_stocks'] : [];
                                    
                                    // Handle variation_price_keys and variation_price_vals format
                                    if (empty($variationPrices) && isset($_POST['variation_price_keys']) && is_array($_POST['variation_price_keys']) && isset($_POST['variation_price_vals']) && is_array($_POST['variation_price_vals'])) {
                                        $variationPrices = [];
                                        foreach ($_POST['variation_price_keys'] as $idx => $key) {
                                            $val = $_POST['variation_price_vals'][$idx] ?? '';
                                            if ($val !== '') { $variationPrices[$key] = $val; }
                                        }
                                    }
                                    
                                    // Handle variation_stock_keys and variation_stock_vals format
                                    if (empty($variationStocks) && isset($_POST['variation_stock_keys']) && is_array($_POST['variation_stock_keys']) && isset($_POST['variation_stock_vals']) && is_array($_POST['variation_stock_vals'])) {
                                        $variationStocks = [];
                                        foreach ($_POST['variation_stock_keys'] as $idx => $key) {
                                            $val = $_POST['variation_stock_vals'][$idx] ?? '';
                                            if ($val !== '' && $val !== null) {
                                                $stockVal = (int)$val;
                                                if ($stockVal >= 0) {
                                                    $variationStocks[$key] = $stockVal;
                                                }
                                            }
                                        }
                                    }
                                    
                                    if ($track && !empty($variations)) {
                                        try {
                                            $invVar = new InventoryVariation($db);
                                            foreach ($variations as $v) {
                                                // Get stock for this variation (mapped from form)
                                                $stock = 0;
                                                if (isset($variationStocks[$v])) {
                                                    $stock = (int)$variationStocks[$v];
                                                } else {
                                                    // Try to find stock from component attributes as fallback
                                                    // Variation format: "Brand:Adidas|Size:Large"
                                                    // Stock keys might be: "Brand:Adidas", "Size:Large"
                                                    $parts = explode('|', $v);
                                                    $componentStocks = [];
                                                    foreach ($parts as $part) {
                                                        $part = trim($part);
                                                        if (isset($variationStocks[$part])) {
                                                            $componentStocks[] = (int)$variationStocks[$part];
                                                        }
                                                    }
                                                    if (!empty($componentStocks)) {
                                                        // Use minimum stock from components (conservative approach)
                                                        $stock = min($componentStocks);
                                                    }
                                                }
                                                if ($stock < 0) { $stock = 0; }
                                                
                                                // Get price for this variation (mapped from form)
                                                $price = null;
                                                if (isset($variationPrices[$v]) && $variationPrices[$v] !== '') {
                                                    $price = (float)$variationPrices[$v];
                                                } else {
                                                    // Try to find price from component attributes as fallback
                                                    $parts = explode('|', $v);
                                                    foreach ($parts as $part) {
                                                        $part = trim($part);
                                                        if (isset($variationPrices[$part]) && $variationPrices[$part] !== '') {
                                                            $price = (float)$variationPrices[$part];
                                                            break; // Use first found price
                                                        }
                                                    }
                                                }
                                                
                                                // Create variant with stock and price
                                                $invVar->createVariant($inventory_id, $v, $unit_type_input, $stock, $price);
                                            }
                                        } catch (Exception $e) {
                                            error_log("Error creating variations: " . $e->getMessage());
                                        }
                                    }

                                    $db->commit();
                                    $message = "Inventory item '{$name}' was added successfully.";
                                    $messageType = "success";
                                    
                                    // Log sync event
                                    try {
                                        $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?)");
                                        $log->execute(['inventory_crud_sync','admin_ui','pos_clients',null,null,'new','created',1,'Inventory item created: ' . $name . ' (ID: ' . $inventory_id . ')']);
                                    } catch (Throwable $e) {}

                                    // Check if AJAX request
                                    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
                                    if ($isAjax) {
                                        header('Content-Type: application/json');
                                        echo json_encode(['success' => true, 'message' => $message, 'id' => $inventory_id]);
                                        exit();
                                    }
                                    
                                    // Redirect to prevent form resubmission
                                    header("Location: inventory.php");
                                    exit();
                                } else {
                                    $db->rollBack();
                                    $message = "Unable to create inventory item.";
                                    $messageType = "danger";
                                }
                            } catch (Exception $e) {
                                if ($db->inTransaction()) { $db->rollBack(); }
                                $message = "Error creating inventory item: " . $e->getMessage();
                                $messageType = "danger";
                            }
                        }
                    } catch (Exception $e) {
                        $message = "Error checking SKU: " . $e->getMessage();
                        $messageType = "danger";
                        
                        // Check if AJAX request
                        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
                        if ($isAjax) {
                            header('Content-Type: application/json');
                            echo json_encode(['success' => false, 'message' => $message]);
                            exit();
                        }
                    }
                }
            }
            // Restore archived inventory item
            elseif ($_POST['action'] === 'restore') {
                $item_id = (int)($_POST['id'] ?? 0);
                $item_name = trim($_POST['name'] ?? '');

                if ($item_id <= 0) {
                    $message = "Invalid item ID.";
                        $messageType = "danger";
                    } else {
                    try {
                        // Check if is_deleted column exists
                        $hasDeletedCol = false;
                            try {
                            $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory' AND COLUMN_NAME = 'is_deleted'");
                            $stmt->execute();
                            $hasDeletedCol = $stmt->fetchColumn() > 0;
                        } catch (Exception $e) { 
                            $hasDeletedCol = false; 
                        }
                        
                        if (!$hasDeletedCol) {
                            $message = "Archive functionality is not available.";
                            $messageType = "warning";
                        } else {
                            // Verify item exists and is archived
                            $checkStmt = $db->prepare("SELECT id, name, is_deleted FROM inventory WHERE id = ?");
                            $checkStmt->execute([$item_id]);
                            $existing_item = $checkStmt->fetch(PDO::FETCH_ASSOC);
                            
                            if (!$existing_item) {
                                $message = "Item not found.";
                                $messageType = "danger";
                            } else if ((int)($existing_item['is_deleted'] ?? 0) === 0) {
                                $message = "Item is not archived.";
                                $messageType = "warning";
                            } else {
                                // Restore the item (set is_deleted = 0)
                                $restoreStmt = $db->prepare("UPDATE inventory SET is_deleted = 0 WHERE id = ?");
                                $restored = $restoreStmt->execute([$item_id]);
                                
                                if ($restored) {
                                    $restoredName = $existing_item['name'];
                                    $message = "Inventory item '{$restoredName}' was restored successfully.";
                                    $messageType = "success";
                                    
                                    // Redirect to active view after restore
                                    header("Location: inventory.php");
                                    exit();
                                } else {
                                    $message = "Unable to restore inventory item.";
                                    $messageType = "danger";
                                }
                                        }
                                    }
                    } catch (Exception $e) {
                        $message = "Error restoring item: " . $e->getMessage();
                            $messageType = "danger";
                    }
                }
            }
            // Update inventory item
            elseif ($_POST['action'] === 'update') {
                // Basic input validation and normalization
                $inventory->id = (int)($_POST['id'] ?? 0);
                $sku = trim($_POST['sku'] ?? '');
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                // Quantity is now variation-based; keep base quantity neutral
                $quantity = 0;
                $reorder_threshold = $_POST['reorder_threshold'] ?? 0;
                $category = trim($_POST['category'] ?? '');
                // Unit price is variation-based; keep base price neutral
                $unit_price = 0;
                $location = trim($_POST['location'] ?? '');

                // Enforce admin-side independence: never link to supplier_id
                $inventory->supplier_id = null;

                // Validate required fields
                if ($sku === '' || $name === '') {
                    $message = "Error: SKU and Name are required.";
                    $messageType = "danger";
                }
                // Skip base unit price and base quantity validation (variation-driven)
                else if (!is_numeric($reorder_threshold) || (int)$reorder_threshold < 0) {
                    $message = "Error: Reorder threshold must be a non-negative integer.";
                    $messageType = "danger";
                }
                else {
                    $inventory->sku = $sku;
                    $inventory->name = $name;
                    $inventory->description = $description;
                    // Base quantity held at 0; stock tracked per variation
                    $inventory->quantity = 0;
                    $inventory->reorder_threshold = (int)$reorder_threshold;
                    $inventory->category = $category;
                    // Base unit price held at 0; price tracked per variation
                    $inventory->unit_price = 0.0;
                    $inventory->location = $location;

                    // Normalize and validate unit_type
                    $unit_type_input = isset($_POST['unit_type']) ? strtolower(trim($_POST['unit_type'])) : 'per piece';
                    $valid_unit_types = ['per piece','per kilo','per box','per meter','per gallon','per bag','per sheet'];
                    if (!in_array($unit_type_input, $valid_unit_types, true)) {
                        $unit_type_input = 'per piece';
                    }
                    
                    try {
                        $db->beginTransaction();
                        // Row-level lock to serialize concurrent updates
                        try {
                            $lock = $db->prepare("SELECT id FROM inventory WHERE id = ? FOR UPDATE");
                            $lock->execute([(int)$inventory->id]);
                        } catch (Throwable $e) { /* proceed even if lock fails */ }
                        if ($inventory->update()) {
                            // Propagate unit type to all variations for this inventory
                            try {
                                $stmtUT = $db->prepare("UPDATE inventory_variations SET unit_type = :ut WHERE inventory_id = :iid");
                                $stmtUT->execute([':ut' => $unit_type_input, ':iid' => (int)$inventory->id]);
                            } catch (Exception $e) {
                                // ignore if table missing
                            }

                            // Variations seeding on update (adds missing variants only)
                            $track = isset($_POST['track_variations']);
                            $variations = isset($_POST['variations']) && is_array($_POST['variations']) ? $_POST['variations'] : [];
                            $variationPrices = isset($_POST['variation_prices']) && is_array($_POST['variation_prices']) ? $_POST['variation_prices'] : [];
                            if (empty($variationPrices) && isset($_POST['variation_price_keys']) && is_array($_POST['variation_price_keys']) && isset($_POST['variation_price_vals']) && is_array($_POST['variation_price_vals'])) {
                                $variationPrices = [];
                                foreach ($_POST['variation_price_keys'] as $idx => $key) {
                                    $val = $_POST['variation_price_vals'][$idx] ?? '';
                                    if ($val !== '') { $variationPrices[$key] = $val; }
                                }
                            }
                            $variationPriceKeysInput = isset($_POST['variation_price_keys']) && is_array($_POST['variation_price_keys']) ? $_POST['variation_price_keys'] : [];
                            $variationPriceValsInput = isset($_POST['variation_price_vals']) && is_array($_POST['variation_price_vals']) ? $_POST['variation_price_vals'] : [];
                            $variationStockKeysInput = isset($_POST['variation_stock_keys']) && is_array($_POST['variation_stock_keys']) ? $_POST['variation_stock_keys'] : [];
                            $variationStockValsInput = isset($_POST['variation_stock_vals']) && is_array($_POST['variation_stock_vals']) ? $_POST['variation_stock_vals'] : [];
                            if ($track && !empty($variations)) {
                                try {
                                    $invVar = new InventoryVariation($db);
                                    $existing = $invVar->getStocksMap((int)$inventory->id, $unit_type_input);
                                    foreach ($variations as $v) {
                                        if (!isset($existing[$v])) {
                                            $invVar->createVariant((int)$inventory->id, $v, $unit_type_input, 0);
                                        }
                                        if (isset($variationPrices[$v]) && $variationPrices[$v] !== '') {
                                            $invVar->updatePrice((int)$inventory->id, $v, $unit_type_input, (float)$variationPrices[$v]);
                                        }
                                    }
                                } catch (Exception $e) {}
                            }

                            // Persist variation price/stock edits from the form (even when not tracking new ones)
                            if (
                                (!empty($variationPriceKeysInput) && !empty($variationPriceValsInput)) ||
                                (!empty($variationStockKeysInput) && !empty($variationStockValsInput))
                            ) {
                                try {
                                    $invVarForEdits = $invVar ?? new InventoryVariation($db);
                                    applyVariationPriceStockEdits(
                                        $db,
                                        $invVarForEdits,
                                        (int)$inventory->id,
                                        $unit_type_input,
                                        $variationPriceKeysInput,
                                        $variationPriceValsInput,
                                        $variationStockKeysInput,
                                        $variationStockValsInput
                                    );
                                } catch (Throwable $e) {
                                    error_log("Inventory edit form variation persistence failed for ID {$inventory->id}: " . $e->getMessage());
                                }
                            }

                            // Update unit_type in pending orders for this inventory, if column exists
                            try {
                                $checkCol = $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'unit_type'")->fetchColumn();
                                if ($checkCol) {
                                    $stmtOrd = $db->prepare("UPDATE orders SET unit_type = :ut WHERE inventory_id = :iid AND confirmation_status = 'pending'");
                                    $stmtOrd->execute([':ut' => $unit_type_input, ':iid' => (int)$inventory->id]);
                                }
                            } catch (Exception $e) {}

                            
                            
                            $db->commit();
                            $message = "Inventory item was updated successfully.";
                            $messageType = "success";
                            // Log sync event (update)
                            try {
                                $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?)");
                                $log->execute(['inventory_crud_sync','admin_ui','pos_clients',null,null,'existing','updated',1,'Inventory item updated: ' . $name . ' (ID: ' . (int)$inventory->id . ')']);
                            } catch (Throwable $e) { /* ignore logging failures */ }

                            // --- Decoupled change tracking: admin-only cache write (supplier isolated) ---
                            try {
                                $baseCacheDir = dirname(__DIR__) . '/cache/admin_inventory';
                                $changesDir = $baseCacheDir . '/changes';
                                if (!is_dir($changesDir)) {
                                    @mkdir($changesDir, 0777, true);
                                }
                                $versionsFile = $baseCacheDir . '/versions.json';
                                $versions = [];
                                if (file_exists($versionsFile)) {
                                    $raw = file_get_contents($versionsFile);
                                    $parsed = json_decode($raw, true);
                                    if (is_array($parsed)) { $versions = $parsed; }
                                }
                                $invId = (int)$inventory->id;
                                $newVersion = isset($versions[$invId]) ? (int)$versions[$invId] + 1 : 1;

                                // Collect current variation prices for tracking
                                $invVarModel = new InventoryVariation($db);
                                $variantStmt = $invVarModel->getByInventory($invId);
                                $variants = [];
                                if ($variantStmt) {
                                    while ($vr = $variantStmt->fetch(PDO::FETCH_ASSOC)) {
                                        $variants[$vr['variation']] = [
                                            'unit_type' => $vr['unit_type'] ?? $unit_type_input,
                                            'unit_price' => isset($vr['unit_price']) ? (float)$vr['unit_price'] : null,
                                            'stock' => isset($vr['stock']) ? (int)$vr['stock'] : null,
                                            'last_updated' => $vr['last_updated'] ?? null
                                        ];
                                    }
                                }

                                $record = [
                                    'inventory_id' => $invId,
                                    'version' => $newVersion,
                                    'committed' => true,
                                    'changed_by' => $_SESSION['admin']['user_id'] ?? null,
                                    'role' => 'admin',
                                    'timestamp' => date('c'),
                                    'unit_type' => $unit_type_input,
                                    'unit_price' => (float)$inventory->unit_price,
                                    'variants' => $variants
                                ];

                                @file_put_contents($changesDir . "/inventory_{$invId}.json", json_encode($record, JSON_PRETTY_PRINT));
                                $versions[$invId] = $newVersion;
                                @file_put_contents($versionsFile, json_encode($versions, JSON_PRETTY_PRINT));
                            } catch (Throwable $e) {
                                // Best-effort cache write; do not affect normal flow
                            }
                        } else {
                            $db->rollBack();
                            $message = "Unable to update inventory item.";
                            $messageType = "danger";
                            try {
                                $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?)");
                                $log->execute(['inventory_crud_sync','admin_ui','pos_clients',null,null,'existing','updated',0,'Update failed for item ID ' . (int)$inventory->id]);
                            } catch (Throwable $e) { }
                        }
                    } catch (Exception $e) {
                        $db->rollBack();
                        $message = "Unable to update inventory item.";
                        $messageType = "danger";
                        try {
                            $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?)");
                            $log->execute(['inventory_crud_sync','admin_ui','pos_clients',null,null,'existing','updated',0,'Update exception for item ID ' . (int)$inventory->id . ': ' . $e->getMessage()]);
                        } catch (Throwable $ie) { }
                    }
                }
            }
            // Delete inventory item
            elseif ($_POST['action'] === 'delete') {
                // Enhanced validation for delete operation
                $item_id = filter_var($_POST['id'], FILTER_VALIDATE_INT);
                $item_name = trim($_POST['name'] ?? '');
                
                // Validate that this request is coming from the correct file
                $current_script = basename($_SERVER['SCRIPT_NAME']);
                if ($current_script !== 'inventory.php') {
                    $message = "Unauthorized delete operation.";
                    $messageType = "danger";
                }
                // Validate required parameters
                else if (!$item_id || $item_id <= 0) {
                    $message = "Invalid inventory item ID.";
                    $messageType = "danger";
                }
                // Check if item exists before deletion
                else {
                    $inventory->id = $item_id;
                    
                    // Verify the item exists and get its details
                    $stmt = $db->prepare("SELECT name FROM inventory WHERE id = ?");
                    $stmt->execute([$item_id]);
                    $existing_item = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if (!$existing_item) {
                        $message = "Inventory item not found.";
                        $messageType = "danger";
                    }
                    // Proceed without client-supplied name check; use server-fetched record
                    // Check if item has any orders (pending, confirmed, or cancelled)
                    else {
                        $stmt = $db->prepare("SELECT COUNT(*) as total_orders, 
                                         SUM(CASE WHEN confirmation_status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
                                         SUM(CASE WHEN confirmation_status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_orders
                                         FROM orders WHERE inventory_id = ?");
                        $stmt->execute([$item_id]);
                        $order_counts = $stmt->fetch(PDO::FETCH_ASSOC);

                        // Compute delivered orders via deliveries table
                        $stmt = $db->prepare("SELECT COUNT(*) FROM deliveries d JOIN orders o ON d.order_id = o.id WHERE o.inventory_id = ? AND d.status = 'delivered'");
                        $stmt->execute([$item_id]);
                        $delivered_orders = (int)$stmt->fetchColumn();
                        
                        // Check for sales transactions
                        $stmt = $db->prepare("SELECT COUNT(*) FROM sales_transactions WHERE inventory_id = ?");
                        $stmt->execute([$item_id]);
                        $sales_count = $stmt->fetchColumn();
                        
                        // Always archive instead of permanently deleting to preserve history
                        try {
                            $db->beginTransaction();
                            
                            // Ensure archive column exists
                            $hasDeletedCol = false;
                            try {
                                $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory' AND COLUMN_NAME = 'is_deleted'");
                                $stmt->execute();
                                $hasDeletedCol = $stmt->fetchColumn() > 0;
                            } catch (Exception $e) { $hasDeletedCol = false; }
                            
                            if (!$hasDeletedCol) {
                                try {
                                    $db->exec("ALTER TABLE inventory ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0, ADD INDEX idx_is_deleted (is_deleted)");
                                } catch (Exception $e) {}
                            }
                            
                            // Cancel any pending orders referencing this inventory so suppliers are notified
                            if ((int)$order_counts['pending_orders'] > 0) {
                                $stmt = $db->prepare("UPDATE orders SET confirmation_status = 'cancelled' WHERE inventory_id = ? AND confirmation_status = 'pending'");
                                $stmt->execute([$item_id]);
                            }
                            try {
                                $stmt = $db->prepare("UPDATE admin_orders SET confirmation_status = 'cancelled' WHERE inventory_id = ? AND confirmation_status = 'pending'");
                                $stmt->execute([$item_id]);
                            } catch (Throwable $e) {}
                            
                            // Flag the inventory item as archived
                            $stmt = $db->prepare("UPDATE inventory SET is_deleted = 1 WHERE id = ?");
                            $stmt->execute([$item_id]);
                            
                            $db->commit();
                            
                            $deletedName = isset($existing_item['name']) ? $existing_item['name'] : $item_name;
                            $message = "Inventory item '{$deletedName}' was archived and moved to View Archived. No data was permanently removed.";
                            $messageType = "success";
                            try {
                                $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?,?)");
                                $log->execute(['inventory_soft_delete','admin_ui','pos_clients',null,null,'active','archived',1,'Inventory item archived (soft delete): ' . $deletedName . ' (ID: ' . $item_id . ')']);
                            } catch (Throwable $e) { }
                        } catch (Exception $e) {
                            if ($db->inTransaction()) { $db->rollBack(); }
                            $message = "Unable to archive inventory item due to a database error.";
                            $messageType = "danger";
                            try {
                                $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?,?)");
                                $log->execute(['inventory_soft_delete','admin_ui','pos_clients',null,null,'active','archived',0,'Inventory archive failed for ID ' . $item_id . ': ' . $e->getMessage()]);
                            } catch (Throwable $ie) { }
                        }
                    }
                }
            }
            // Permanently purge archived inventory item
            elseif ($_POST['action'] === 'purge') {
                $item_id = filter_var($_POST['id'], FILTER_VALIDATE_INT);
                $item_name = trim($_POST['name'] ?? '');
                
                if (!$item_id || $item_id <= 0) {
                    $message = "Invalid inventory item ID.";
                    $messageType = "danger";
                } else {
                    $stmt = $db->prepare("SELECT name, is_deleted FROM inventory WHERE id = ?");
                    $stmt->execute([$item_id]);
                    $existing_item = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if (!$existing_item) {
                        $message = "Inventory item not found.";
                        $messageType = "danger";
                    } else if ((int)($existing_item['is_deleted'] ?? 0) !== 1) {
                        $message = "Permanent delete is only allowed for archived items.";
                        $messageType = "warning";
                    } else {
                        try {
                            $db->beginTransaction();
                            
                            // Cancel pending orders so stakeholders are notified
                            $stmt = $db->prepare("UPDATE orders SET confirmation_status = 'cancelled' WHERE inventory_id = ? AND confirmation_status = 'pending'");
                            $stmt->execute([$item_id]);
                            try {
                                $stmt = $db->prepare("UPDATE admin_orders SET confirmation_status = 'cancelled' WHERE inventory_id = ? AND confirmation_status = 'pending'");
                                $stmt->execute([$item_id]);
                            } catch (Throwable $e) {}
                            
                            // Gather related order IDs
                            $stmt = $db->prepare("SELECT id FROM orders WHERE inventory_id = ?");
                            $stmt->execute([$item_id]);
                            $targetOrderIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
                            if (!empty($targetOrderIds)) {
                                $placeholders = implode(',', array_fill(0, count($targetOrderIds), '?'));
                                $stmt = $db->prepare("DELETE FROM notifications WHERE order_id IN ($placeholders)");
                                $stmt->execute($targetOrderIds);
                                $stmt = $db->prepare("DELETE FROM deliveries WHERE order_id IN ($placeholders)");
                                $stmt->execute($targetOrderIds);
                                $stmt = $db->prepare("DELETE FROM payments WHERE order_id IN ($placeholders)");
                                $stmt->execute($targetOrderIds);
                                $stmt = $db->prepare("DELETE FROM orders WHERE id IN ($placeholders)");
                                $stmt->execute($targetOrderIds);
                            }
                            
                            // Remove admin orders
                            try {
                                $stmt = $db->prepare("SELECT id FROM admin_orders WHERE inventory_id = ?");
                                $stmt->execute([$item_id]);
                                $targetAdminOrderIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
                                if (!empty($targetAdminOrderIds)) {
                                    $placeholders2 = implode(',', array_fill(0, count($targetAdminOrderIds), '?'));
                                    $stmt = $db->prepare("DELETE FROM admin_orders WHERE id IN ($placeholders2)");
                                    $stmt->execute($targetAdminOrderIds);
                                }
                            } catch (Throwable $e) {}
                            
                            // Remove sales transactions and alerts
                            $stmt = $db->prepare("DELETE FROM sales_transactions WHERE inventory_id = ?");
                            $stmt->execute([$item_id]);
                            
                            $stmt = $db->prepare("SELECT id FROM alert_logs WHERE inventory_id = ?");
                            $stmt->execute([$item_id]);
                            $alertIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
                            if (!empty($alertIds)) {
                                $ph = implode(',', array_fill(0, count($alertIds), '?'));
                                $stmt = $db->prepare("DELETE FROM notifications WHERE alert_id IN ($ph)");
                                $stmt->execute($alertIds);
                            }
                            $stmt = $db->prepare("DELETE FROM alert_logs WHERE inventory_id = ?");
                            $stmt->execute([$item_id]);
                            
                            // Remove variation rows
                            try {
                                $stmt = $db->prepare("DELETE FROM inventory_variations WHERE inventory_id = ?");
                                $stmt->execute([$item_id]);
                            } catch (Exception $e) {}
                            
                            // Delete inventory row
                            $stmt = $db->prepare("DELETE FROM inventory WHERE id = ?");
                            $deleted = $stmt->execute([$item_id]);
                            
                            if ($deleted) {
                                $db->commit();
                                $purgedName = $existing_item['name'] ?? $item_name;
                                $message = "Inventory item '{$purgedName}' and all related records were permanently deleted.";
                                $messageType = "success";
                                try {
                                    $log = $db->prepare("INSERT INTO sync_events (event_type, source_system, target_system, order_id, delivery_id, status_before, status_after, success, message) VALUES (?,?,?,?,?,?,?,?,?,?)");
                                    $log->execute(['inventory_crud_sync','admin_ui','pos_clients',null,null,'archived','deleted',1,'Inventory item purged: ' . $purgedName . ' (ID: ' . $item_id . ')']);
                                } catch (Throwable $e) { }
                            } else {
                                $db->rollBack();
                                $message = "Unable to permanently delete inventory item.";
                                $messageType = "danger";
                            }
                        } catch (Exception $e) {
                            if ($db->inTransaction()) { $db->rollBack(); }
                            $message = "Permanent delete failed: " . $e->getMessage();
                            $messageType = "danger";
                        }
                    }
                }
            }
            // Edit admin order (status and customer assignment)
            elseif ($_POST['action'] === 'edit_order') {
                $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
                if ($isAjax) { header('Content-Type: application/json'); }
                $csrfToken = $_POST['csrf_token'] ?? '';
                if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
                    if ($isAjax) { echo json_encode(['success' => false, 'message' => 'Security check failed.']); exit; }
                    else { $message = 'Security check failed.'; $messageType = 'danger'; }
                } else {
                    $oid = (int)($_POST['id'] ?? 0);
                    $status = isset($_POST['confirmation_status']) ? trim((string)$_POST['confirmation_status']) : '';
                    $userId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
                    if ($oid <= 0) { if ($isAjax) { echo json_encode(['success' => false, 'message' => 'Invalid order ID']); exit; } else { $message = 'Invalid order ID.'; $messageType = 'danger'; } }
                    else {
                        $allowed = ['pending','confirmed','delivered','completed','cancelled'];
                        $setClauses = [];
                        $params = [ ':id' => $oid ];
                        if ($status !== '' && in_array($status, $allowed, true)) {
                            $setClauses[] = 'confirmation_status = :st';
                            $params[':st'] = $status;
                            $setClauses[] = 'confirmation_date = NOW()';
                        }
                        if ($userId > 0) {
                            $setClauses[] = 'user_id = :uid';
                            $params[':uid'] = $userId;
                        }
                        if (empty($setClauses)) {
                            if ($isAjax) { echo json_encode(['success' => false, 'message' => 'No changes to apply']); exit; }
                            else { $message = 'No changes to apply.'; $messageType = 'warning'; }
                        } else {
                            try {
                                $sql = 'UPDATE admin_orders SET ' . implode(', ', $setClauses) . ' WHERE id = :id';
                                $upd = $db->prepare($sql);
                                $upd->execute($params);
                                if ($isAjax) { echo json_encode(['success' => true]); exit; }
                                else { $message = 'Order was updated successfully.'; $messageType = 'success'; }
                            } catch (Throwable $e) {
                                if ($isAjax) { echo json_encode(['success' => false, 'message' => 'Update failed']); exit; }
                                else { $message = 'Unable to update order.'; $messageType = 'danger'; }
                            }
                        }
                    }
                }
            }
        }
    }
}

// Get all inventory items including those from completed deliveries (aligned with staff/inventory.php)
// Always show active items only (not archived)
try {
    $stmt = $inventory->readAllIncludingDeliveries();
} catch (Throwable $e) {
    $stmt = $db->prepare("SELECT 1 WHERE 0=1");
    $stmt->execute();
    $message = 'Failed to load inventory records.';
    $messageType = 'danger';
}

$archivedItems = [];
$archivedCount = 0;
$archiveFeatureEnabled = false;
try {
    $colCheck = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory' AND COLUMN_NAME = 'is_deleted'");
    $colCheck->execute();
    $archiveFeatureEnabled = ((int)$colCheck->fetchColumn()) > 0;
} catch (Throwable $e) {
    $archiveFeatureEnabled = false;
}

if ($archiveFeatureEnabled) {
    try {
        $archiveStmt = $db->prepare("SELECT i.*, s.name AS supplier_name
                                     FROM inventory i
                                     LEFT JOIN suppliers s ON i.supplier_id = s.id
                                     WHERE COALESCE(i.is_deleted, 0) = 1
                                     ORDER BY i.last_updated DESC, i.name ASC");
        $archiveStmt->execute();
        $archivedItems = $archiveStmt->fetchAll(PDO::FETCH_ASSOC);
        $archivedCount = count($archivedItems);
    } catch (Throwable $e) {
        $archivedItems = [];
        $archivedCount = 0;
    }
}
// Orders-related helpers removed
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Management - Inventory & Stock Control System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/add_form.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css">
    <script src="assets/js/notification-badge.js"></script>
    <style>
      .shp-variations { background: #fff; }
      .shp-variations__header .shp-label { 
        font-weight: 600; 
        color: #6b7280; 
        font-size: 0.9rem; 
        margin-bottom: 0.5rem;
        display: block;
      }
      .shp-variations__controls .shp-control-group { 
        display: flex; 
        flex-direction: column; 
        gap: 0; 
        width: 100%;
        align-items: stretch;
      }
      .shp-variations__controls .col-12.col-md {
        display: flex;
        flex-direction: column;
        align-items: stretch;
        width: 100%;
      }
      .shp-variations__header .col-12.col-md {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
      }
      .custom-checkbox-dropdown {
        position: relative;
        width: 100%;
        margin-top: 0.25rem;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox {
        width: 100%;
        text-align: left;
        position: relative;
        padding: 0.5rem 2.5rem 0.5rem 0.75rem;
        font-size: 0.875rem;
        border: 1px solid #ced4da;
        border-radius: 0.375rem;
        background: #fff;
        color: #6c757d;
        transition: all 0.15s ease-in-out;
        display: flex;
        align-items: center;
        justify-content: space-between;
        min-height: 38px;
        font-weight: 400;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox .dropdown-text {
        flex: 1;
        text-align: left;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox:hover {
        border-color: #adb5bd;
        background-color: #f8f9fa;
        color: #495057;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox:focus,
      .custom-checkbox-dropdown .dropdown-toggle-checkbox:active {
        border-color: #86b7fe;
        outline: 0;
        box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.25);
        background-color: #fff;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox::after {
        position: absolute;
        right: 0.75rem;
        top: 50%;
        transform: translateY(-50%);
        margin-left: 0;
        vertical-align: 0;
        border-top: 0.35em solid;
        border-right: 0.35em solid transparent;
        border-bottom: 0;
        border-left: 0.35em solid transparent;
        transition: transform 0.15s ease-in-out;
        flex-shrink: 0;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox[aria-expanded="true"]::after {
        transform: translateY(-50%) rotate(180deg);
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox.has-selection {
        color: #212529;
        font-weight: 500;
        border-color: #0d6efd;
        background-color: #fff;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox.has-selection:hover {
        border-color: #0a58ca;
        background-color: #f0f4ff;
      }
      .custom-checkbox-dropdown .dropdown-toggle-checkbox.has-selection:focus {
        border-color: #0a58ca;
        box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.25);
      }
      .checkbox-dropdown-menu {
        padding: 0.5rem 0;
        min-width: 100%;
        max-height: 300px;
        overflow-y: auto;
      }
      .checkbox-dropdown-menu .dropdown-item {
        padding: 0.5rem 1rem;
        display: flex;
        align-items: center;
        cursor: pointer;
        transition: background-color 0.15s ease-in-out;
      }
      .checkbox-dropdown-menu .dropdown-item:hover {
        background-color: #f8f9fa;
      }
      .checkbox-dropdown-menu .dropdown-item .form-check-input {
        margin-top: 0;
        cursor: pointer;
      }
      .checkbox-dropdown-menu .dropdown-item .form-check-label {
        cursor: pointer;
        user-select: none;
        flex: 1;
      }
      .shp-variations__controls .shp-control-group select {
        width: 100%;
        font-size: 0.875rem;
        padding: 0.375rem 0.75rem;
        border: 1px solid #dee2e6;
        border-radius: 0.375rem;
        background: #fff;
        color: #495057;
        transition: all 0.15s ease-in-out;
      }
      .shp-variations__controls .shp-control-group select:hover {
        border-color: #9ca3af;
      }
      .shp-variations__controls .shp-control-group select:focus {
        border-color: #0d6efd;
        outline: 0;
        box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.25);
      }
      .btn-check + .shp-chip {
        padding: 0.375rem 0.75rem;
        font-size: 0.875rem;
        border: 1px solid #dee2e6;
        background: #fff;
        color: #495057;
        transition: all 0.15s ease-in-out;
      }
      .btn-check:checked + .shp-chip {
        background: #0d6efd;
        border-color: #0d6efd;
        color: #fff;
      }
      .btn-check:focus-visible + .shp-chip { outline: 2px solid #0d6efd; outline-offset: 2px; }
      .shp-chip:hover { border-color: #9ca3af; }
      .shp-name-echo { padding: 0.375rem 0.75rem; font-weight: 500; color: #495057; background: #f8f9fa; border-radius: 0.375rem; }
      @media (max-width: 768px) {
        .btn-check + .shp-chip { width: 100%; justify-content: center; }
        .shp-variations__controls .shp-control-group select { width: 100%; }
      }
      .inventory-card {
        border: 1px solid #e5e7eb;
        border-radius: 0.75rem;
        background: #fff;
      }
      .inventory-card .card-header {
        background: #fff;
        border-bottom: 1px solid #edf2f7;
        padding: 1rem 1.5rem;
      }
      .inventory-card .card-body {
        padding: 1.5rem;
      }
      .inventory-table-wrapper {
        border-radius: 0.5rem;
        overflow-x: auto;
      }
      #inventoryTable {
        width: 100%;
      }
      #inventoryTable th {
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.75rem;
        letter-spacing: .05em;
      }
      #inventoryTable th,
      #inventoryTable td {
        vertical-align: middle;
        white-space: nowrap;
      }
      @media (max-width: 992px) {
        #inventoryTable th,
        #inventoryTable td {
          white-space: normal;
        }
      }
      .variation-select {
        max-width: 100%;
        min-width: auto;
      }
      .btn-group {
        flex-wrap: wrap;
      }
      .btn-group-sm .btn {
        padding: 0.125rem 0.25rem;
        font-size: 0.75rem;
      }
    </style>
</head>
<body>
    <?php include_once 'includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include_once 'includes/sidebar.php'; ?>
            
            <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 pt-2">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-1 pb-2 mb-3 border-bottom">
                    <h1 class="h2">Inventory Management</h1>
                    <div class="btn-toolbar mb-2 mb-md-0"></div>
                </div>
                
                <?php if (!empty($message)): ?>
                    <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
                        <?php echo $message; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <?php if (isset($_GET['added'])): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle me-2"></i>Product added successfully! It should now appear in the list below.
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                
                <div class="card mb-4 shadow-sm border-0 inventory-card">
                    <div class="card-header d-flex justify-content-between flex-wrap gap-2 align-items-center">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-box-seam text-primary"></i>
                            <span class="fw-semibold">Inventory Items</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php if ($archiveFeatureEnabled): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#archivedItemsModal">
                                    <i class="bi bi-archive me-1"></i>View Archived
                                    <?php if ($archivedCount > 0): ?>
                                        <span class="badge bg-secondary ms-1"><?php echo $archivedCount; ?></span>
                                    <?php endif; ?>
                                </button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-outline-danger btn-sm" id="bulkDeleteBtn">
                                <i class="bi bi-trash me-1"></i>Delete Selected
                            </button>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addInventoryModal">
                                <i class="bi bi-plus-circle me-1"></i>Add Product
                            </button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive inventory-table-wrapper">
                            <table id="inventoryTable" class="table table-striped table-hover align-middle mb-0">
                                <thead class="table-light text-uppercase small text-muted">
                                    <tr>
                                        <th class="text-center">
                                            <input type="checkbox" id="selectAllInventory">
                                        </th>
                                        <th class="text-start">SKU</th>
                                        <th class="text-start">Name</th>
                                        <th class="text-center">Category</th>
                                        <th class="text-center">Available</th>
                                        <th class="text-center">Reorder Threshold</th>
                                        <th class="text-center">Unit Type</th>
                                        <th class="text-center">Variations</th>
                                        <th class="text-start">Supplier</th>
                                        <th class="text-start">Location</th>
                                        <th class="text-center">Source</th>
                                        <th class="text-center">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    
                                    <?php while ($row = $stmt->fetch(PDO::FETCH_ASSOC)): ?>
                                        <?php
                                        // Get variations from inventory_variations table (shows all variations including newly added)
                                        $__vars_row = $invVariation->getByInventory($row['id']);
                                        $__names_row = [];
                                        $__inventory_variation_keys = [];
                                        $__order_variations = [];
                                        $__price_map = [];
                                        $__stock_map_from_variations = []; // Stock directly from inventory_variations
                                        foreach ($__vars_row as $__vr) { 
                                            $__names_row[] = $__vr['variation']; 
                                            $__inventory_variation_keys[] = $__vr['variation'];
                                            $__price_map[$__vr['variation']] = isset($__vr['unit_price']) ? (float)$__vr['unit_price'] : null;
                                            // Get stock directly from inventory_variations for newly added products
                                            $__stock_map_from_variations[$__vr['variation']] = isset($__vr['quantity']) ? (int)$__vr['quantity'] : 0;
                                        }
                                        
                                        // For products with completed orders, get prices and variations from admin_orders (latest price per variation)
                                        // This ensures we show the current price from orders, which can then be edited
                                        try {
                                            $item_id = (int)$row['id'];
                                            $invIds = [$item_id];
                                            $ordChk = $db->prepare("SELECT COUNT(*) as cnt FROM admin_orders WHERE inventory_id IN (" . implode(',', array_fill(0, count($invIds), '?')) . ") AND confirmation_status = 'completed'");
                                            $ordChk->execute($invIds);
                                            $hasCompleted = ((int)$ordChk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
                                            
                                            if ($hasCompleted) {
                                                // Get latest prices from completed orders for each variation
                                                $ph = implode(',', array_fill(0, count($invIds), '?'));
                                                // Get base price (non-variation)
                                                $basePriceStmt = $db->prepare("SELECT unit_price FROM admin_orders 
                                                                              WHERE inventory_id IN ($ph) 
                                                                                AND confirmation_status = 'completed'
                                                                                AND unit_price > 0
                                                                                AND (variation IS NULL OR variation = '' OR variation = 'null' OR LOWER(TRIM(variation)) = 'null')
                                                                              ORDER BY order_date DESC, id DESC
                                                                              LIMIT 1");
                                                $basePriceStmt->execute($invIds);
                                                $basePriceRow = $basePriceStmt->fetch(PDO::FETCH_ASSOC);
                                                if ($basePriceRow && isset($basePriceRow['unit_price']) && $basePriceRow['unit_price'] > 0) {
                                                    // Store base price for non-variation items
                                                    $__price_map[''] = (float)$basePriceRow['unit_price'];
                                                }
                                                
                                                // Get latest prices and variations from completed orders
                                                // Get all orders and process in PHP to get latest price per variation
                                                $varPriceStmt = $db->prepare("SELECT variation, unit_price, order_date, id
                                                                              FROM admin_orders 
                                                                              WHERE inventory_id IN ($ph) 
                                                                                AND confirmation_status = 'completed'
                                                                                AND unit_price > 0
                                                                                AND variation IS NOT NULL
                                                                                AND variation != ''
                                                                                AND LOWER(TRIM(variation)) != 'null'
                                                                              ORDER BY variation, order_date DESC, id DESC");
                                                $varPriceStmt->execute($invIds);
                                                $orderPrices = [];
                                                $orderVariations = [];
                                                while ($orderPriceRow = $varPriceStmt->fetch(PDO::FETCH_ASSOC)) {
                                                    $varKey = trim((string)($orderPriceRow['variation'] ?? ''));
                                                    if ($varKey === '' || strtolower($varKey) === 'null') continue;
                                                    // Use the first (latest) price for each variation (ordered by date DESC, id DESC)
                                                    if (!isset($orderPrices[$varKey])) {
                                                        $orderPrices[$varKey] = (float)$orderPriceRow['unit_price'];
                                                        $orderVariations[] = $varKey; // Track variations from orders
                                                    }
                                                }
                                                
                                                $__order_variations = array_values(array_unique($orderVariations));
                                                if (!empty($__order_variations)) {
                                                    $__names_row = $__order_variations;
                                                }
                                                
                                                // Merge order prices into price map (order prices take precedence)
                                                foreach ($orderPrices as $varKey => $orderPrice) {
                                                    $__price_map[$varKey] = $orderPrice;
                                                }
                                            }
                                        } catch (Throwable $e) {
                                            // If error getting order prices, continue with inventory_variations prices
                                            error_log("Error getting order prices for inventory ID {$row['id']}: " . $e->getMessage());
                                        }
                                            $__display_names = [];
                                            $__variation_option_keys = !empty($__order_variations) ? $__order_variations : $__inventory_variation_keys;
                                            $__variation_option_keys = array_values(array_unique(array_filter(array_map('trim', $__variation_option_keys))));
                                            foreach ($__names_row as $__rawName) {
                                                if (!isCombinationVariation($__rawName)) { continue; }
                                                $formatted = formatVariationForDisplay($__rawName);
                                                if ($formatted !== '') {
                                                    $__display_names[] = $formatted;
                                                }
                                            }
                                            $__display_row = !empty($__display_names)
                                                ? implode(', ', array_slice($__display_names, 0, 6))
                                                : '';
                                            $__unit_type_row = (!empty($__vars_row) && isset($__vars_row[0]['unit_type'])) ? $__vars_row[0]['unit_type'] : 'Per Piece';
                                            $__price_map_json = htmlspecialchars(json_encode($__price_map), ENT_QUOTES);
                                            $__order_variations_json = htmlspecialchars(json_encode($__order_variations, JSON_UNESCAPED_SLASHES), ENT_QUOTES);
                                            // Available stocks map using Admin POS logic:
                                            // stock = (SUM completed admin_orders) - (SUM sales_transactions)
                                            $__stock_map = [];
                                            $__available_total = 0;
                                            try {
                                                $item_id = (int)$row['id'];
                                                $invIds = [$item_id];
                                                // Completed orders check
                                                $ordChk = $db->prepare("SELECT COUNT(*) as cnt FROM admin_orders WHERE inventory_id IN (" . implode(',', array_fill(0, count($invIds), '?')) . ") AND confirmation_status = 'completed'");
                                                $ordChk->execute($invIds);
                                                $hasCompleted = ((int)$ordChk->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0) > 0;
                                                // Variations list source: admin_orders if completed exists, else inventory_variations
                                                // For newly added products, show variations from inventory_variations even with 0 stock
                                                $vars = [];
                                                if ($hasCompleted) {
                                                    $ph = implode(',', array_fill(0, count($invIds), '?'));
                                                    $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, SUM(quantity) as total_ordered_qty FROM admin_orders WHERE inventory_id IN ($ph) AND confirmation_status='completed' AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null' GROUP BY variation");
                                                    $vstmt->execute($invIds);
                                                    $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                                                } else {
                                                    // Show all variations from inventory_variations (including 0 stock for newly added products)
                                                    $ph = implode(',', array_fill(0, count($invIds), '?'));
                                                    $vstmt = $db->prepare("SELECT variation, unit_type, unit_price, quantity as total_ordered_qty FROM inventory_variations WHERE inventory_id IN ($ph) AND variation IS NOT NULL AND variation!='' AND LOWER(TRIM(variation))!='null'");
                                                    $vstmt->execute($invIds);
                                                    $vars = $vstmt->fetchAll(PDO::FETCH_ASSOC);
                                                }
                                                foreach ($vars as $orderVar) {
                                                    $varKey = trim((string)($orderVar['variation'] ?? ''));
                                                    if ($varKey === '' || strtolower($varKey) === 'null') continue;
                                                    $orderedQty = (int)($orderVar['total_ordered_qty'] ?? 0);
                                                    
                                                    // For newly added products (no completed orders), use quantity directly from inventory_variations
                                                    if (!$hasCompleted) {
                                                        $varStock = $orderedQty; // This is the quantity from inventory_variations table
                                                    } else {
                                                        // For products with completed orders, calculate: orders - sales
                                                        $soldPh = implode(',', array_fill(0, count($invIds), '?'));
                                                        $soldStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($soldPh) AND variation = ? AND (variation IS NOT NULL AND variation!='' AND variation!='null')");
                                                        $soldParams = array_merge($invIds, [$varKey]);
                                                        $soldStmt->execute($soldParams);
                                                        $soldRow = $soldStmt->fetch(PDO::FETCH_ASSOC);
                                                        $soldQty = (int)($soldRow['total_sold'] ?? 0);
                                                        $varStock = max(0, $orderedQty - $soldQty);
                                                    }
                                                    
                                                    $__stock_map[$varKey] = (isset($__stock_map[$varKey]) ? $__stock_map[$varKey] : 0) + $varStock;
                                                }
                                                
                                                // For newly added products without completed orders, merge stock from inventory_variations
                                                if (!$hasCompleted && !empty($__stock_map_from_variations)) {
                                                    foreach ($__stock_map_from_variations as $varKey => $varStockQty) {
                                                        if (!isset($__stock_map[$varKey])) {
                                                            $__stock_map[$varKey] = $varStockQty;
                                                        }
                                                    }
                                                }
                                                
                                                // Base stock if no variations
                                                if (empty($__stock_map)) {
                                                    if ($hasCompleted) {
                                                        $basePh = implode(',', array_fill(0, count($invIds), '?'));
                                                        $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM admin_orders WHERE inventory_id IN ($basePh) AND confirmation_status='completed' AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                                                        $baseQtyStmt->execute($invIds);
                                                        $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);
                                                    } else {
                                                        $basePh = implode(',', array_fill(0, count($invIds), '?'));
                                                        $baseQtyStmt = $db->prepare("SELECT SUM(quantity) as total_qty FROM inventory_variations WHERE inventory_id IN ($basePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null') AND quantity>0");
                                                        $baseQtyStmt->execute($invIds);
                                                        $orderedBaseQty = (int)($baseQtyStmt->fetch(PDO::FETCH_ASSOC)['total_qty'] ?? 0);
                                                        // Fallback to base inventory quantity when no completed orders and no variation quantities
                                                        if ($orderedBaseQty === 0) {
                                                            try {
                                                                $baseInvStmt = $db->prepare("SELECT quantity FROM inventory WHERE id = ?");
                                                                $baseInvStmt->execute([$item_id]);
                                                                $orderedBaseQty = (int)($baseInvStmt->fetch(PDO::FETCH_ASSOC)['quantity'] ?? 0);
                                                            } catch (Throwable $e2) { /* ignore */ }
                                                        }
                                                    }
                                                    $soldBasePh = implode(',', array_fill(0, count($invIds), '?'));
                                                    $soldBaseStmt = $db->prepare("SELECT SUM(quantity) as total_sold FROM sales_transactions WHERE inventory_id IN ($soldBasePh) AND (variation IS NULL OR variation='' OR variation='null' OR LOWER(TRIM(variation))='null')");
                                                    $soldBaseStmt->execute($invIds);
                                                    $soldBaseQty = (int)($soldBaseStmt->fetch(PDO::FETCH_ASSOC)['total_sold'] ?? 0);
                                                    $baseStock = max(0, $orderedBaseQty - $soldBaseQty);
                                                    $__available_total = $baseStock;
                                                } else {
                                                    foreach ($__stock_map as $__sv) { $__available_total += (int)$__sv; }
                                                }
                                                
                                                // If no stock calculated and we have variations from inventory_variations, use those
                                                if ($__available_total === 0 && !empty($__stock_map_from_variations)) {
                                                    foreach ($__stock_map_from_variations as $varStock) {
                                                        $__available_total += (int)$varStock;
                                                    }
                                                    // Merge into stock_map for display
                                                    foreach ($__stock_map_from_variations as $varKey => $varStock) {
                                                        if (!isset($__stock_map[$varKey])) {
                                                            $__stock_map[$varKey] = $varStock;
                                                        }
                                                    }
                                                }
                                            } catch (Throwable $e) {
                                                $__stock_map = [];
                                                $__available_total = 0;
                                                // Fallback: use stock from inventory_variations if available
                                                if (!empty($__stock_map_from_variations)) {
                                                    foreach ($__stock_map_from_variations as $varStock) {
                                                        $__available_total += (int)$varStock;
                                                    }
                                                    $__stock_map = $__stock_map_from_variations;
                                                }
                                            }
                                            $__stock_map_json = htmlspecialchars(json_encode($__stock_map), ENT_QUOTES);
                                        ?>
                                        <tr>
                                            <td class="text-center align-middle">
                                                <input type="checkbox" class="inv-select" value="<?php echo (int)$row['id']; ?>">
                                            </td>
                                            <td class="text-start align-middle fw-semibold">
                                                <strong><?php echo htmlspecialchars($row['sku']); ?></strong>
                                            </td>
                                            <td class="text-start align-middle fw-semibold">
                                                <strong><?php echo htmlspecialchars($row['name']); ?></strong>
                                            </td>
                                            <td class="text-center align-middle">
                                                <span class="badge bg-info"><?php echo htmlspecialchars($row['category']); ?></span>
                                            </td>
                                            <td class="text-center align-middle">
                                                <?php 
                                                    $avail = (int)$__available_total; 
                                                    $reorder = (int)$row['reorder_threshold'];
                                                    $badgeClass = $avail <= 0 ? 'bg-danger' : ($avail <= $reorder ? 'bg-warning' : 'bg-success');
                                                    $badgeText = $avail <= 0 ? 'Out of stock' : ($avail <= $reorder ? ('Low: '.$avail.' left') : ($avail.' in stock'));
                                                ?>
                                                <span class="badge <?php echo $badgeClass; ?>" data-order="<?php echo $avail; ?>"><?php echo $badgeText; ?></span>
                                            </td>
                                            <td class="text-center align-middle">
                                                <span class="badge bg-secondary"><?php echo $row['reorder_threshold']; ?></span>
                                            </td>
                                            <td class="text-center align-middle">
                                                <span class="badge bg-secondary"><?php echo htmlspecialchars($__unit_type_row); ?></span>
                                            </td>
                                            <td class="text-center align-middle">
                                                <?php if (!empty($__variation_option_keys)) { ?>
                                                    <select class="form-select form-select-sm variation-select" aria-label="Select variation" style="min-width: 150px;">
                                                        <?php foreach ($__variation_option_keys as $__varKey) { 
                                                            $vName = trim((string)$__varKey);
                                                            if (!isCombinationVariation($vName)) { continue; }
                                                            $vDisplay = formatVariationForDisplay($vName) ?: $vName;
                                                            $vPrice = isset($__price_map[$vName]) ? $__price_map[$vName] : 0;
                                                            $vStock = isset($__stock_map[$vName]) ? $__stock_map[$vName] : 0;
                                                            $lowClass = ($vStock <= (int)$row['reorder_threshold']) ? ' text-warning' : '';
                                                            $stockClass = $vStock > 0 ? 'text-success fw-bold' : 'text-danger';
                                                        ?>
                                                            <option value="<?php echo htmlspecialchars($vName); ?>" data-price="<?php echo htmlspecialchars($vPrice); ?>" data-stock="<?php echo htmlspecialchars($vStock); ?>" class="<?php echo $lowClass; ?> <?php echo $stockClass; ?>">
                                                                <?php echo htmlspecialchars($vDisplay); ?> — ₱<?php echo number_format((float)$vPrice, 2); ?> (Stock: <?php echo $vStock; ?>)
                                                            </option>
                                                        <?php } ?>
                                                    </select>
                                                <?php } else { echo '<span class="text-muted">—</span>'; } ?>
                                            </td>
                                            <td class="text-start align-middle">
                                                <?php echo htmlspecialchars($row['supplier_name'] ?: 'N/A'); ?>
                                            </td>
                                            <td class="text-start align-middle">
                                                <?php echo htmlspecialchars($row['location'] ?: '—'); ?>
                                            </td>
                                            <td class="text-center align-middle">
                                                <span class="badge <?php echo (($row['source_type'] ?? 'Admin Created') === 'Admin Created') ? 'bg-primary' : 'bg-success'; ?>">
                                                    <?php echo htmlspecialchars($row['source_type'] ?? 'Admin Created'); ?>
                                                </span>
                                            </td>
                                            <td class="text-center align-middle">
                                                <div class="btn-group btn-group-sm" role="group">
                                                    <button type="button" class="btn btn-info view-btn" 
                                                        data-id="<?php echo $row['id']; ?>"
                                                        data-sku="<?php echo $row['sku']; ?>"
                                                        data-name="<?php echo $row['name']; ?>"
                                                        data-description="<?php echo $row['description']; ?>"
                                                        data-reorder="<?php echo $row['reorder_threshold']; ?>"
                                                        data-supplier="<?php echo $row['supplier_id']; ?>"
                                                        data-category="<?php echo $row['category']; ?>"
                                                        data-location="<?php echo $row['location']; ?>"
                                                        data-source="<?php echo htmlspecialchars($row['source_type'] ?? 'Admin Created'); ?>"
                                                        data-variations="<?php echo htmlspecialchars($__display_row); ?>"
                                                        data-unit_type="<?php echo htmlspecialchars($__unit_type_row); ?>"
                                                        data-variation_prices="<?php echo $__price_map_json; ?>"
                                                        data-variation_stocks="<?php echo $__stock_map_json; ?>"
                                                        data-order_variations="<?php echo $__order_variations_json; ?>"
                                                        data-bs-toggle="modal" data-bs-target="#viewInventoryModal"
                                                        title="View">
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                    <button type="button" class="btn btn-primary edit-btn" 
                                                        data-id="<?php echo $row['id']; ?>"
                                                        data-sku="<?php echo $row['sku']; ?>"
                                                        data-name="<?php echo $row['name']; ?>"
                                                        data-description="<?php echo $row['description']; ?>"
                                                        data-reorder="<?php echo $row['reorder_threshold']; ?>"
                                                        data-supplier="<?php echo $row['supplier_id']; ?>"
                                                        data-category="<?php echo $row['category']; ?>"
                                                        data-location="<?php echo $row['location']; ?>"
                                                        data-source="<?php echo htmlspecialchars($row['source_type'] ?? 'Admin Created'); ?>"
                                                        data-variations="<?php echo htmlspecialchars($__display_row); ?>"
                                                        data-unit_type="<?php echo htmlspecialchars($__unit_type_row); ?>"
                                                        data-variation_prices="<?php echo $__price_map_json; ?>"
                                                        data-variation_stocks="<?php echo $__stock_map_json; ?>"
                                                        data-order_variations="<?php echo $__order_variations_json; ?>"
                                                        data-bs-toggle="modal" data-bs-target="#editInventoryModal"
                                                        title="Edit">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                        <nav>
                            <ul class="pagination pagination-sm mb-0">
                                <?php $prev = max(1, ($page ?? 1) - 1); $next = min(($adminPages ?? 1), ($page ?? 1) + 1); ?>
                                <li class="page-item <?php echo (($page ?? 1) <= 1) ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="?page=<?php echo $prev; ?>">Prev</a>
                                </li>
                                <li class="page-item disabled"><span class="page-link">Page <?php echo ($page ?? 1); ?> of <?php echo ($adminPages ?? 1); ?></span></li>
                                <li class="page-item <?php echo (($page ?? 1) >= ($adminPages ?? 1)) ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="?page=<?php echo $next; ?>">Next</a>
                                </li>
                            </ul>
                        </nav>
                    </div>
                </div>


            </main>
        </div>
    </div>
    
    <!-- Add Inventory Modal -->
    <div class="modal fade" id="addInventoryModal" tabindex="-1" aria-labelledby="addInventoryModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addInventoryModalLabel">Add New Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" id="addInventoryForm">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="add-sku" class="form-label">SKU *</label>
                                <input type="text" class="form-control" id="add-sku" name="sku" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="add-name" class="form-label">Product Name *</label>
                                <input type="text" class="form-control" id="add-name" name="name" required>
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="add-category" class="form-label">Category *</label>
                                <select class="form-select" id="add-category" name="category" required>
                                    <option value="">Select Category</option>
                                    <option value="Construction">Construction</option>
                                    <option value="Tools">Tools</option>
                                    <option value="Electrical">Electrical</option>
                                    <option value="Plumbing">Plumbing</option>
                                    <option value="Paints">Paints</option>
                                    <option value="Hardware">Hardware</option>
                                    <option value="Fasteners">Fasteners</option>
                                    <option value="Garden">Garden</option>
                                    <option value="Fixtures">Fixtures</option>
                                    <option value="Household">Household</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="add-reorder_threshold" class="form-label">Reorder Threshold *</label>
                                <input type="number" class="form-control" id="add-reorder_threshold" name="reorder_threshold" min="0" value="10" required>
                            </div>
                        </div>

                        <!-- Unit Type selection -->
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label mb-0">Unit Type *</label>
                                <div id="unitTypeRadios" class="row g-2"></div>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btnUnitTypeAdd">
                                        <i class="bi bi-plus-circle me-1"></i>Add Unit Type
                                    </button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btnUnitTypeEdit">
                                        <i class="bi bi-pencil me-1"></i>Edit Unit Type
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm" id="btnUnitTypeDelete">
                                        <i class="bi bi-trash me-1"></i>Delete Unit Type
                                    </button>
                                </div>
                                <small class="text-muted d-block mt-1">Maintain unit type presets without leaving this form.</small>
                            </div>
                        </div>

                        <!-- Dynamic variation attributes per unit type -->
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label mb-0">Variation Attributes</label>
                                <div class="d-flex flex-wrap gap-2 mb-2">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btnVariationAdd">
                                        <i class="bi bi-plus-circle me-1"></i>Add Attribute/Option
                                    </button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btnVariationEdit">
                                        <i class="bi bi-pencil me-1"></i>Edit Attribute/Option
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm" id="btnVariationDelete">
                                        <i class="bi bi-trash me-1"></i>Delete Attribute/Option
                                    </button>
                                </div>
                                <div id="unitVariationContainer" class="border rounded p-2 mb-3"></div>
                                <small class="text-muted">Select variation attributes to create product variations.</small>
                            </div>
                        </div>

                        <!-- Overall Variation Price and Stock -->
                        <div class="row g-3" id="addVariationPriceStockSection" style="display: none;">
                            <div class="col-md-6 mb-3">
                                <label for="add-overall-variation-price" class="form-label">Overall Variation Price *</label>
                                <div class="input-group">
                                    <span class="input-group-text">₱</span>
                                    <input type="number" class="form-control" id="add-overall-variation-price" name="overall_variation_price" step="0.01" min="0" placeholder="0.00">
                                </div>
                                <small class="text-muted">This price will apply to all variations.</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="add-overall-variation-stock" class="form-label">Overall Variation Stock *</label>
                                <div class="input-group">
                                    <span class="input-group-text">Qty</span>
                                    <input type="number" class="form-control" id="add-overall-variation-stock" name="overall_variation_stock" min="0" placeholder="0" value="0">
                                </div>
                                <small class="text-muted">This stock quantity will apply to all variations.</small>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label for="add-location" class="form-label">Location</label>
                                <input type="text" class="form-control" id="add-location" name="location" placeholder="e.g., Warehouse A, Shelf 1">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="add-description" class="form-label">Description</label>
                            <textarea class="form-control" id="add-description" name="description" rows="3"></textarea>
                        </div>
                        <input type="hidden" id="add-quantity" name="quantity" value="0">
                        <input type="hidden" id="add-unit_price" name="unit_price" value="0">
                        <input type="hidden" id="add-unit_type" name="unit_type" value="per piece">
                        <div id="add-variations-container" class="d-none"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" id="addProductSubmitBtn" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Add Product
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- View Inventory Modal -->
    <div class="modal fade" id="viewInventoryModal" tabindex="-1" aria-labelledby="viewInventoryModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewInventoryModalLabel">View Inventory Item</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <p><strong>SKU:</strong> <span id="view-sku"></span></p>
                        </div>
                        <div class="col-md-6">
                            <p><strong>Name:</strong> <span id="view-name"></span></p>
                        </div>
                    </div>
                    <div class="mb-3">
                        <p><strong>Description:</strong> <span id="view-description"></span></p>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <p><strong>Reorder Threshold:</strong> <span id="view-reorder"></span></p>
                        </div>
                        <div class="col-md-8">
                            <div class="row g-2 align-items-center">
                                <div class="col-md-6">
                                    <label class="form-label mb-0">Variation</label>
                                    <select id="view-variation-select" class="form-select form-select-sm" aria-label="Select variation"></select>
                                </div>
                                <div class="col-md-6">
                                    <span class="badge bg-light text-dark me-2">Price ₱<span id="view-selected-price">0.00</span></span>
                                    <span class="badge bg-light text-dark">Stock <span id="view-selected-stock">0</span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <p><strong>Category:</strong> <span id="view-category"></span></p>
                        </div>
                        <div class="col-md-4">
                            <p><strong>Supplier:</strong> <span id="view-supplier"></span></p>
                        </div>
                        <div class="col-md-4">
                            <p><strong>Location:</strong> <span id="view-location"></span></p>
                        </div>
                        <div class="col-md-4">
                            <p><strong>Source:</strong> <span id="view-source"></span></p>
                        </div>
                    </div>
                    <div class="mb-3">
                        <p><strong>Variations:</strong></p>
                        <div id="view-variation-list"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Edit Inventory Modal -->
    <div class="modal fade" id="editInventoryModal" tabindex="-1" aria-labelledby="editInventoryModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editInventoryModalLabel">Edit Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" id="editInventoryForm">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" id="edit-id">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="edit-sku" class="form-label">SKU</label>
                                <input type="text" class="form-control" id="edit-sku" name="sku" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="edit-name" class="form-label">Product Name</label>
                                <input type="text" class="form-control" id="edit-name" name="name" required>
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="edit-category" class="form-label">Category</label>
                                <select class="form-select" id="edit-category" name="category" required>
                                    <option value="">Select Category</option>
                                    <option value="Construction">Construction</option>
                                    <option value="Tools">Tools</option>
                                    <option value="Electrical">Electrical</option>
                                    <option value="Plumbing">Plumbing</option>
                                    <option value="Paints">Paints</option>
                                    <option value="Hardware">Hardware</option>
                                    <option value="Fasteners">Fasteners</option>
                                    <option value="Garden">Garden</option>
                                    <option value="Fixtures">Fixtures</option>
                                    <option value="Household">Household</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Variation Prices & Stock</label>
                                <div id="editVariationPriceContainer" class="row g-2"></div>
                                <div class="d-flex gap-2 mt-2">
                                  <button type="button" class="btn btn-sm btn-primary" id="saveVariationPricesBtn">
                                    <i class="bi bi-check-lg me-1"></i>Save Prices & Stock
                                  </button>
                                  <button type="button" class="btn btn-sm btn-secondary" id="cancelVariationPricesBtn">Cancel</button>
                                </div>
                                <small class="text-muted">Enter numeric prices and stock quantities. Changes save without page refresh.</small>
                            </div>
                        </div>

                        <!-- Unit Type selection (read-only) -->
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label mb-0">Unit Type</label>
                                <div id="editUnitTypeRadios" class="row g-2"></div>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnUnitTypeAdd">
                                        <i class="bi bi-plus-circle me-1"></i>Add Unit Type
                                    </button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnUnitTypeEdit">
                                        <i class="bi bi-pencil me-1"></i>Edit Unit Type
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm" id="editBtnUnitTypeDelete">
                                        <i class="bi bi-trash me-1"></i>Delete Unit Type
                                    </button>
                                </div>
                                <div class="d-flex align-items-center mt-2">
                                    <small class="text-muted me-2">Unit type information is read-only.</small>
                                </div>
                            </div>
                        </div>

                        <!-- Dynamic variation attributes per unit type (read-only) -->
                        <label class="form-label mb-0">Variation Attributes</label>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnVariationAdd">
                                <i class="bi bi-plus-circle me-1"></i>Add Attribute/Option
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnVariationEdit">
                                <i class="bi bi-pencil me-1"></i>Edit Attribute/Option
                            </button>
                            <button type="button" class="btn btn-outline-danger btn-sm" id="editBtnVariationDelete">
                                <i class="bi bi-trash me-1"></i>Delete Attribute/Option
                            </button>
                        </div>
                        <div id="editUnitVariationContainer" class="border rounded p-2 mb-3"></div>
                        <small class="text-muted">Variation attributes are read-only.</small>

                        <div class="row g-3">
                            <div class="col-md-4 mb-3">
                                <label for="edit-reorder_threshold" class="form-label">Reorder Threshold *</label>
                                <input type="number" class="form-control" id="edit-reorder_threshold" name="reorder_threshold" min="0" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="edit-location" class="form-label">Location</label>
                                <input type="text" class="form-control" id="edit-location" name="location" placeholder="e.g., Warehouse A, Shelf 1">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Variation</label>
                                <div class="row g-2 align-items-center">
                                    <div class="col-md-6">
                                        <select id="edit-variation-select" name="variation" class="form-select form-select-sm" aria-label="Select variation" disabled></select>
                                    </div>
                                    <div class="col-md-6">
                                        <span class="badge bg-light text-dark me-2">Price ₱<span id="edit-selected-price">0.00</span></span>
                                        <span class="badge bg-light text-dark">Stock <span id="edit-selected-stock">0</span></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit-description" class="form-label">Description</label>
                            <textarea class="form-control" id="edit-description" name="description" rows="3"></textarea>
                        </div>
                        <input type="hidden" id="edit-quantity" name="quantity" value="0">
                        <input type="hidden" id="edit-unit_price" name="unit_price" value="0">
                        <div id="edit-variations-container" class="d-none"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <?php if ($archiveFeatureEnabled): ?>
    <!-- Archived Items Modal -->
    <div class="modal fade" id="archivedItemsModal" tabindex="-1" aria-labelledby="archivedItemsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="archivedItemsModalLabel">Archived Products</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($archivedCount === 0): ?>
                        <div class="alert alert-info mb-0">
                            <i class="bi bi-info-circle me-2"></i>No archived products at the moment.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-striped table-hover align-middle" id="archivedItemsTable">
                                <thead class="table-light">
                                    <tr>
                                        <th>SKU</th>
                                        <th>Name</th>
                                        <th>Category</th>
                                        <th>Archived On</th>
                                        <th style="width: 140px;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($archivedItems as $archived): ?>
                                        <?php
                                            $archivedDate = '—';
                                            if (!empty($archived['last_updated'])) {
                                                try {
                                                    $archivedDate = date('M d, Y h:i A', strtotime($archived['last_updated']));
                                                } catch (Throwable $e) {
                                                    $archivedDate = htmlspecialchars($archived['last_updated']);
                                                }
                                            }
                                        ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($archived['sku'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($archived['name'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($archived['category'] ?? '—'); ?></td>
                                            <td><?php echo $archivedDate; ?></td>
                                            <td>
                                                <button type="button"
                                                        class="btn btn-success btn-sm restore-btn"
                                                        data-id="<?php echo (int)($archived['id'] ?? 0); ?>"
                                                        data-name="<?php echo htmlspecialchars($archived['name'] ?? ''); ?>">
                                                    <i class="bi bi-arrow-counterclockwise me-1"></i>Restore
                                                </button>
                                                <button type="button"
                                                        class="btn btn-danger btn-sm purge-btn mt-1"
                                                        data-id="<?php echo (int)($archived['id'] ?? 0); ?>"
                                                        data-name="<?php echo htmlspecialchars($archived['name'] ?? ''); ?>">
                                                    <i class="bi bi-trash me-1"></i>Delete
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    
    <!-- Unit Type Management Modal -->
    <div class="modal fade" id="unitTypeManageModal" tabindex="-1" aria-labelledby="unitTypeManageLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="unitTypeManageLabel">Manage Unit Type</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="unitTypeManageStatus" class="visually-hidden" aria-live="polite"></div>
                    <div class="mb-2">
                        <span class="badge bg-primary" id="selectedUnitBadge">Selected: -</span>
                    </div>
                    <!-- Add Section -->
                    <div id="unitManageAddSection" class="d-none">
                        <div class="mb-2">
                            <label for="unitAddCode" class="form-label">Code</label>
                            <input type="text" class="form-control" id="unitAddCode" placeholder="e.g., pkt">
                            <div class="invalid-feedback" id="unitAddCodeError"></div>
                        </div>
                        <div class="mb-2">
                            <label for="unitAddName" class="form-label">Name</label>
                            <input type="text" class="form-control" id="unitAddName" placeholder="e.g., Packet">
                            <div class="invalid-feedback" id="unitAddNameError"></div>
                        </div>
                    </div>
                    <!-- Edit Section -->
                    <div id="unitManageEditSection" class="d-none">
                        <div class="mb-2">
                            <label for="unitEditName" class="form-label">New Name</label>
                            <input type="text" class="form-control" id="unitEditName" placeholder="e.g., Bundle">
                            <div class="invalid-feedback" id="unitEditNameError"></div>
                        </div>
                    </div>
                    <!-- Delete Section -->
                    <div id="unitManageDeleteSection" class="d-none">
                        <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-2"></i>Confirm deletion of this unit type. This will remove it from selection.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary d-none" id="unitManageSaveBtn">
                        <span class="spinner-border spinner-border-sm d-none" id="unitManageLoading" role="status" aria-hidden="true"></span>
                        <span id="unitManageSaveText">Save</span>
                    </button>
                    <button type="button" class="btn btn-danger d-none" id="unitManageDeleteBtn">
                        <span class="spinner-border spinner-border-sm d-none" id="unitManageDeleteLoading" role="status" aria-hidden="true"></span>
                        <span id="unitManageDeleteText">Delete</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Variation Options Management Modal -->
    <div class="modal fade" id="variationManageModal" tabindex="-1" aria-labelledby="variationManageLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="variationManageLabel">Manage Variation Options</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="variationManageStatus" class="visually-hidden" aria-live="polite"></div>
                    <div class="mb-2">
                        <span class="badge bg-primary" id="variationSelectedUnitBadge">Unit: -</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2" id="variationModeSwitch" aria-label="Choose action">
                        <small class="text-muted">Action</small>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Variation manage actions">
                            <input type="radio" class="btn-check" name="variationManageMode" id="vmAdd" autocomplete="off">
                            <label class="btn btn-outline-primary" for="vmAdd">Add</label>
                            <input type="radio" class="btn-check" name="variationManageMode" id="vmEdit" autocomplete="off">
                            <label class="btn btn-outline-primary" for="vmEdit">Edit</label>
                            <input type="radio" class="btn-check" name="variationManageMode" id="vmDelete" autocomplete="off">
                            <label class="btn btn-outline-danger" for="vmDelete">Delete</label>
                        </div>
                    </div>
                    <div id="variationManageAddSection" class="d-none">
                        <div class="mb-3">
                            <label for="variationExistingAttrSelect" class="form-label">Choose Existing Attribute</label>
                            <div class="input-group">
                                <select id="variationExistingAttrSelect" class="form-select" aria-label="Existing attributes"></select>
                                <button type="button" class="btn btn-outline-secondary" id="variationAttrRefreshBtn">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                            <small id="variationAttrLoading" class="text-muted">Loading attributes…</small>
                        </div>
                        <div class="mb-3">
                            <label for="variationAddAttrName" class="form-label">New Attribute</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="variationAddAttrName" placeholder="e.g., Brand">
                                <button type="button" class="btn btn-outline-primary" id="variationAddAttrBtn">Add Attribute</button>
                            </div>
                            <div class="invalid-feedback" id="variationAddAttrError"></div>
                            <small class="text-muted">Attribute names must be unique and non-empty.</small>
                        </div>
                        <div class="mb-3" id="optionManagementSection" style="display: none;">
                            <label class="form-label">Options for Selected Attribute</label>
                            <div class="border rounded p-3 bg-light">
                                <div id="selectedAttributeName" class="fw-bold text-primary mb-2"></div>
                                <div id="optionsList" class="mb-3"></div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-success" id="addOptionBtn">
                                        <i class="bi bi-plus-circle me-1"></i>Add Option
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="clearOptionsBtn">
                                        <i class="bi bi-x-circle me-1"></i>Clear All
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="mb-3" id="optionsPreview" style="display: none;">
                            <label class="form-label">Preview</label>
                            <div class="border rounded p-2 bg-white" style="min-height: 60px;">
                                <div id="previewContent" class="text-muted">No options added yet</div>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Attributes & Options</label>
                            <div id="variationAddTreeContainer" class="list-group" style="max-height: 280px; overflow:auto"></div>
                        </div>
                    </div>
                    <div id="variationManageEditSection" class="d-none">
                        <div class="alert alert-info mb-2">
                            <i class="bi bi-info-circle me-2"></i>
                            Select attributes or options to edit. Checked items become editable inline.
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="small text-muted">Selected <span class="badge bg-secondary" id="variationEditSelectedCount">0</span></div>
                            <div>
                                <button type="button" class="btn btn-sm btn-outline-secondary me-2" id="variationEditSelectAll">Select All</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="variationEditClear">Clear</button>
                            </div>
                        </div>
                        <div id="variationEditTreeContainer" class="list-group" style="max-height: 280px; overflow:auto"></div>
                    </div>
                    <div id="variationManageDeleteSection" class="d-none">
                        <div class="alert alert-info mb-2">
                            <i class="bi bi-info-circle me-2"></i>
                            Select attributes to delete all their options, or select individual options to delete only those.
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="small text-muted">Selected <span class="badge bg-secondary" id="variationDeleteSelectedCount">0</span></div>
                            <div>
                                <button type="button" class="btn btn-sm btn-outline-secondary me-2" id="variationDeleteSelectAll">Select All</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="variationDeleteClear">Clear</button>
                            </div>
                        </div>
                        <div id="variationDeleteTreeContainer" class="list-group" style="max-height: 280px; overflow:auto"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary d-none" id="variationManageSaveBtn">
                        <span class="spinner-border spinner-border-sm d-none" id="variationManageLoading" role="status" aria-hidden="true"></span>
                        <span id="variationManageSaveText">Save</span>
                    </button>
                    <button type="button" class="btn btn-danger d-none" id="variationManageDeleteBtn">
                        <span class="spinner-border spinner-border-sm d-none" id="variationManageDeleteLoading" role="status" aria-hidden="true"></span>
                        <span id="variationManageDeleteText">Delete Selected</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Delete Inventory Modal removed as per requirements -->
    
    <style>
        /* Styling for read-only fields in edit modal */
        #editInventoryModal input[readonly], 
        #editInventoryModal select[disabled], 
        #editInventoryModal textarea[readonly] {
            background-color: #f8f9fa;
            border-color: #dee2e6;
            color: #6c757d;
            cursor: not-allowed;
        }
        
        #editInventoryModal input[type="radio"][disabled] {
            cursor: not-allowed;
            opacity: 0.6;
        }
        
        #editInventoryModal .form-check-input[disabled] ~ .form-check-label {
            color: #6c757d;
            cursor: not-allowed;
        }
        
        /* Ensure the reorder threshold field stands out as editable */
        #edit-reorder_threshold {
            background-color: #ffffff;
            border-color: #86b7fe;
            color: #212529;
            cursor: auto;
        }
        
        #edit-reorder_threshold:focus {
            border-color: #86b7fe;
            box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.25);
        }
    </style>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
    <script src="../js/unit_utils.js"></script>
    <script>
        // Unit type and variation mappings for admin inventory
        const UNIT_TYPE_CODE_MAP = <?php echo json_encode($UNIT_TYPE_CODE_MAP); ?>;
        const UNIT_VARIATION_OPTIONS = <?php echo json_encode($UNIT_VARIATION_OPTIONS); ?>;
        const CSRF_TOKEN = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
        
        // Mutable maps for client-side management
        const UNIT_TYPE_MAP = { ...UNIT_TYPE_CODE_MAP };
        // Start with empty map - will be loaded from database
        const VARIATION_OPTIONS_MAP = {};
        
        function displayNameFromNormalized(norm) {
            const base = (norm || '').replace(/^per\s+/i, '').trim();
            return base ? base.replace(/\b\w/g, c => c.toUpperCase()) : 'Piece';
        }

        // Match admin/orders.php formatting for variation display.
        function formatVariationLabel(name) {
            if (name === undefined || name === null) { return ''; }
            const raw = String(name).trim();
            if (!raw || raw.toLowerCase() === 'null') { return ''; }
            if (raw.indexOf('|') === -1 && raw.indexOf(':') === -1) { return raw; }
            return raw.split('|').map(part => {
                const cleaned = part.trim();
                if (!cleaned || cleaned.toLowerCase() === 'null') { return ''; }
                const bits = cleaned.split(':');
                if (bits.length === 2) { return bits[1].trim(); }
                return cleaned;
            }).filter(Boolean).join(' - ');
        }

        function isCombinationVariationKey(name) {
            if (name === undefined || name === null) { return false; }
            const raw = String(name).trim().toLowerCase();
            if (!raw || raw === 'null') { return false; }
            if (raw.includes('|')) { return true; }
            // Allow simple labels (no colon), skip raw attribute/value pairs
            return raw.indexOf(':') === -1;
        }
        
        // Render variation attributes for the selected unit type
        function renderUnitVariations(unitCode) {
            const container = document.getElementById('unitVariationContainer');
            if (!container) return;
            
            // Ensure container is visible
            container.style.display = '';
            container.classList.remove('d-none');
            
            const priceContainer = document.getElementById('variationPriceContainer');
            if (priceContainer) { priceContainer.innerHTML = ''; }
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            
            // Check if there are any variations
            const hasVariations = Object.keys(opts).length > 0;
            
            if (!hasVariations || (Object.keys(opts).length === 1 && Object.keys(opts)[0] === 'Name')) {
                // No variations available - show helpful message
                const emptyMsg = document.createElement('div');
                emptyMsg.className = 'alert alert-info mb-0';
                emptyMsg.innerHTML = '<i class="bi bi-info-circle me-2"></i>No variations are available for this unit type. Click "Add" above to create variation options, or select a different unit type.';
                container.appendChild(emptyMsg);
                return;
            }
            
            const wrapper = document.createElement('div');
            wrapper.className = 'shp-variations border rounded p-3';
            
            const title = document.createElement('label');
            title.className = 'form-label mb-2';
            title.textContent = 'Variations';
            wrapper.appendChild(title);
            
            // Determine display order: Name, Brand, Type, then others
            const originalAttrs = Object.keys(opts);
            const prioritized = [];
            if (originalAttrs.includes('Brand')) prioritized.push('Brand');
            if (originalAttrs.includes('Type')) prioritized.push('Type');
            const others = originalAttrs.filter(a => !prioritized.includes(a));
            const displayAttrs = ['Name', ...prioritized, ...others];
            
            // Header row
            const headerRow = document.createElement('div');
            headerRow.className = 'shp-variations__header row gx-3';
            displayAttrs.forEach(attr => {
                const col = document.createElement('div');
                col.className = 'col-12 col-md';
                const lbl = document.createElement('div');
                lbl.className = 'shp-label mb-1';
                lbl.textContent = attr;
                col.appendChild(lbl);
                headerRow.appendChild(col);
            });
            wrapper.appendChild(headerRow);
            
            // Controls row
            const controlsRow = document.createElement('div');
            controlsRow.className = 'shp-variations__controls row gx-3';
            displayAttrs.forEach(attr => {
                const col = document.createElement('div');
                col.className = 'col-12 col-md';
                const group = document.createElement('div');
                group.className = 'shp-control-group';
                
                if (attr === 'Name') {
                    const nameEcho = document.createElement('div');
                    nameEcho.className = 'shp-name-echo';
                    nameEcho.id = 'shpProductNameEcho';
                    const nameInput = document.getElementById('productName');
                    const updateEcho = () => { nameEcho.textContent = (nameInput?.value?.trim() || '—'); };
                    updateEcho();
                    nameInput?.addEventListener('input', updateEcho);
                    group.appendChild(nameEcho);
                } else {
                    const values = opts[attr] || [];
                    values.forEach((val, idx) => {
                        const id = `var_${attr.replace(/\s+/g,'_')}_${idx}`;
                        const check = document.createElement('input');
                        check.type = 'checkbox';
                        check.className = 'btn-check';
                        check.id = id;
                        check.name = `variation_attrs[${attr}][]`;
                        check.value = val;
                        const label = document.createElement('label');
                        label.className = 'btn btn-outline-secondary shp-chip';
                        label.setAttribute('for', id);
                        label.setAttribute('role', 'button');
                        label.setAttribute('aria-pressed', 'false');
                        label.textContent = val;
                        group.appendChild(check);
                        group.appendChild(label);
                    });
                }
                col.appendChild(group);
                controlsRow.appendChild(col);
            });
            wrapper.appendChild(controlsRow);
            container.appendChild(wrapper);
            
            // Update aria-pressed on toggle
            container.querySelectorAll('input[type="checkbox"][name^="variation_attrs["]').forEach(cb => {
                cb.addEventListener('change', (e) => {
                    const label = container.querySelector(`label[for="${cb.id}"]`);
                    if (label) { label.setAttribute('aria-pressed', cb.checked ? 'true' : 'false'); }
                    onVariationAttrChange(e);
                });
            });
        }
        
        // Handle variation attribute changes - show/hide price inputs
        function onVariationAttrChange(evt) {
            const cb = evt.target;
            if (!cb || cb.type !== 'checkbox') return;
            const container = document.getElementById('variationPriceContainer');
            if (!container) return;
            
            // Build variation key from checkbox
            const name = cb.getAttribute('name') || '';
            const m = name.match(/^variation_attrs\[(.+)\]\[\]$/);
            if (!m) return;
            const attr = m[1];
            const val = cb.value;
            const key = `${attr}:${val}`;
            
            if (cb.checked) {
                // Check if price input already exists
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) { 
                    existing.disabled = false; 
                    existing.closest('.col-md-6')?.classList.remove('d-none');
                    return; 
                }
                // Create price input block
                const col = document.createElement('div');
                col.className = 'col-md-6';
                const label = document.createElement('label');
                label.className = 'form-label small';
                label.textContent = `${attr}: ${val}`;
                col.appendChild(label);
                const inputGroup = document.createElement('div');
                inputGroup.className = 'input-group input-group-sm';
                const span = document.createElement('span');
                span.className = 'input-group-text';
                span.textContent = '₱';
                const priceInput = document.createElement('input');
                priceInput.type = 'number';
                priceInput.className = 'form-control var-price';
                priceInput.setAttribute('data-key', key);
                priceInput.name = 'variation_prices[' + key + ']';
                priceInput.step = '0.01';
                priceInput.min = '0';
                priceInput.placeholder = 'Price';
                inputGroup.appendChild(span);
                inputGroup.appendChild(priceInput);
                col.appendChild(inputGroup);
                container.appendChild(col);
            } else {
                // Hide price input
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) {
                    existing.value = '';
                    existing.closest('.col-md-6')?.classList.add('d-none');
                }
            }
        }
        
        // Unit type management functions
        function normalizedFromName(name) {
            return 'per ' + (name || '').trim().toLowerCase();
        }
        
        async function reloadUnitTypesFromDB() {
            try {
                const response = await fetch('../api/unit_types.php', {
                    method: 'GET',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await response.json();
                if (Array.isArray(data)) {
                    Object.keys(UNIT_TYPE_MAP).forEach(k => delete UNIT_TYPE_MAP[k]);
                    data.forEach(u => {
                        if (u.code && u.name) {
                            const norm = 'per ' + u.name.toLowerCase();
                            UNIT_TYPE_MAP[u.code] = norm;
                        }
                    });
                    return true;
                }
                return false;
            } catch (err) {
                console.error('Failed to reload unit types', err);
                return false;
            }
        }
        
        function renderUnitTypesInto(containerId, isEdit = false) {
            const container = document.getElementById(containerId);
            if (!container) return;
            container.innerHTML = '';
            const row = document.createElement('div');
            row.className = 'row g-2';
            Object.keys(UNIT_TYPE_MAP).forEach(code => {
                const norm = UNIT_TYPE_MAP[code];
                const labelName = displayNameFromNormalized(norm);
                const col = document.createElement('div');
                col.className = 'col-auto';
                const checkWrap = document.createElement('div');
                checkWrap.className = 'form-check';
                const input = document.createElement('input');
                input.className = 'form-check-input';
                input.type = 'radio';
                input.name = 'unit_type_code';
                input.id = (isEdit ? 'editUnitCode_' : 'unitCode_') + code;
                input.value = code;
                // Make radio buttons read-only in edit mode
                if (isEdit) {
                    input.disabled = true;
                }
                const label = document.createElement('label');
                label.className = 'form-check-label';
                label.setAttribute('for', input.id);
                label.textContent = `${labelName} (${code})`;
                checkWrap.appendChild(input);
                checkWrap.appendChild(label);
                col.appendChild(checkWrap);
                row.appendChild(col);
            });
            container.appendChild(row);
            
            // Bind change listeners for variation rendering (only for non-edit mode)
            if (!isEdit) {
                document.querySelectorAll(`#${containerId} input[type="radio"]`).forEach(r => {
                    r.addEventListener('change', async () => {
                        if (!r.checked) return;
                        const code = r.value;
                        hydratedUnitCodes.delete(code); // Force refresh
                        if (containerId === 'unitTypeRadios') {
                            await hydrateUnitVariations(code, true);
                            renderUnitVariations(code);
                        }
                    });
                });
            }
        }
        
        

        let unitManageModalInst = null;
        function setUnitManageMode(mode) {
            const add = document.getElementById('unitManageAddSection');
            const edit = document.getElementById('unitManageEditSection');
            const del = document.getElementById('unitManageDeleteSection');
            const saveBtn = document.getElementById('unitManageSaveBtn');
            const delBtn = document.getElementById('unitManageDeleteBtn');
            if (add) add.classList.toggle('d-none', mode !== 'add');
            if (edit) edit.classList.toggle('d-none', mode !== 'edit');
            if (del) del.classList.toggle('d-none', mode !== 'delete');
            if (saveBtn) saveBtn.classList.toggle('d-none', !(mode === 'add' || mode === 'edit'));
            if (delBtn) delBtn.classList.toggle('d-none', mode !== 'delete');
            const title = document.getElementById('unitTypeManageLabel');
            if (title) {
                if (mode === 'add') title.textContent = 'Add Unit Type';
                else if (mode === 'edit') title.textContent = 'Edit Unit Type';
                else if (mode === 'delete') title.textContent = 'Delete Unit Type';
                else title.textContent = 'Manage Unit Type';
            }
        }
        
        function openUnitManageModal(mode) {
            const modalEl = document.getElementById('unitTypeManageModal');
            if (!modalEl) return;
            if (!unitManageModalInst) unitManageModalInst = new bootstrap.Modal(modalEl);
            setUnitManageMode(mode);
            const badge = document.getElementById('selectedUnitBadge');
            const code = getSelectedUnitCode('unitTypeRadios');
            const norm = UNIT_TYPE_MAP[code];
            const name = norm ? displayNameFromNormalized(norm) : '-';
            if (badge) badge.textContent = `Selected: ${name} (${code || '-'})`;
            const editName = document.getElementById('unitEditName');
            if (editName) editName.value = name !== '-' ? name : '';
            const addCode = document.getElementById('unitAddCode');
            const addName = document.getElementById('unitAddName');
            if (addCode) { addCode.value = ''; addCode.classList.remove('is-invalid'); }
            if (addName) { addName.value = ''; addName.classList.remove('is-invalid'); }
            unitManageModalInst.show();
            
            const saveBtn = document.getElementById('unitManageSaveBtn');
            const delBtn = document.getElementById('unitManageDeleteBtn');
            if (saveBtn) {
                saveBtn.onclick = () => {
                    if (mode === 'add') {
                        const codeInput = document.getElementById('unitAddCode');
                        const nameInput = document.getElementById('unitAddName');
                        const codeVal = (codeInput?.value || '').trim();
                        const nameVal = (nameInput?.value || '').trim();
                        const normalized = normalizedFromName(nameVal);
                        let valid = true;
                        if (!/^[A-Za-z0-9]{1,16}$/.test(codeVal)) {
                            valid = false; codeInput?.classList.add('is-invalid');
                        } else if (UNIT_TYPE_MAP[codeVal]) {
                            valid = false; codeInput?.classList.add('is-invalid');
                        } else { codeInput?.classList.remove('is-invalid'); }
                        if (!nameVal) {
                            valid = false; nameInput?.classList.add('is-invalid');
                        } else { nameInput?.classList.remove('is-invalid'); }
                        if (!valid) return;
                        toggleManageLoading('save', true);
                        const form = new FormData();
                        form.append('action', 'add_unit_type');
                        form.append('ajax', '1');
                        form.append('csrf_token', CSRF_TOKEN);
                        form.append('code', codeVal);
                        form.append('name', nameVal);
                        fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(r => r.json())
                        .then(async data => {
                            if (data && data.success) {
                                await reloadUnitTypesFromDB();
                                renderUnitTypesInto('unitTypeRadios', false);
                                unitManageModalInst.hide();
                                toggleManageLoading('save', false);
                                alert(`Unit type ${codeVal} added.`);
                            } else {
                                toggleManageLoading('save', false);
                                alert(data?.message || 'Add failed.');
                            }
                        })
                        .catch(err => {
                            toggleManageLoading('save', false);
                            alert('Network error: ' + err);
                        });
                    } else if (mode === 'edit' && code) {
                        const nameInput = document.getElementById('unitEditName');
                        const newName = (nameInput?.value || '').trim();
                        if (!newName) {
                            nameInput?.classList.add('is-invalid');
                            return;
                        }
                        nameInput?.classList.remove('is-invalid');
                        toggleManageLoading('save', true);
                        const form = new FormData();
                        form.append('action', 'update_unit_type');
                        form.append('ajax', '1');
                        form.append('csrf_token', CSRF_TOKEN);
                        form.append('code', code);
                        form.append('name', newName);
                        fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(r => r.json())
                        .then(async data => {
                            if (data && data.success) {
                                await reloadUnitTypesFromDB();
                                renderUnitTypesInto('unitTypeRadios', false);
                                unitManageModalInst.hide();
                                toggleManageLoading('save', false);
                                alert(`Unit type ${code} updated.`);
                            } else {
                                toggleManageLoading('save', false);
                                alert(data?.message || 'Update failed.');
                            }
                        })
                        .catch(err => {
                            toggleManageLoading('save', false);
                            alert('Network error: ' + err);
                        });
                    }
                };
            }
            if (delBtn && code) {
                delBtn.onclick = () => {
                    const ok = confirm(`Delete unit type "${code}"?`);
                    if (!ok) return;
                    toggleManageLoading('delete', true);
                    const prevName = UNIT_TYPE_MAP[code] || null;
                    delete UNIT_TYPE_MAP[code];
                    renderUnitTypesInto('unitTypeRadios', false);
                    const form = new FormData();
                    form.append('action', 'delete_unit_type');
                    form.append('ajax', '1');
                    form.append('csrf_token', CSRF_TOKEN);
                    form.append('code', code);
                    fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(r => r.json())
                    .then(async data => {
                        if (data && data.success) {
                            await reloadUnitTypesFromDB();
                            renderUnitTypesInto('unitTypeRadios', false);
                            unitManageModalInst.hide();
                            toggleManageLoading('delete', false);
                            alert(`Unit type ${code} deleted.`);
                        } else {
                            if (prevName) { UNIT_TYPE_MAP[code] = prevName; }
                            renderUnitTypesInto('unitTypeRadios', false);
                            toggleManageLoading('delete', false);
                            alert(data?.message || 'Delete failed.');
                        }
                    })
                    .catch(err => {
                        if (prevName) { UNIT_TYPE_MAP[code] = prevName; }
                        renderUnitTypesInto('unitTypeRadios', false);
                        toggleManageLoading('delete', false);
                        alert('Network error: ' + err);
                    });
                };
            }
        }
        
        function toggleManageLoading(which, isLoading) {
            if (which === 'save') {
                const btn = document.getElementById('unitManageSaveBtn');
                const sp = document.getElementById('unitManageLoading');
                const tx = document.getElementById('unitManageSaveText');
                if (btn) btn.disabled = isLoading;
                if (sp) sp.classList.toggle('d-none', !isLoading);
                if (tx) tx.textContent = isLoading ? 'Saving...' : 'Save';
            } else {
                const btn = document.getElementById('unitManageDeleteBtn');
                const sp = document.getElementById('unitManageDeleteLoading');
                const tx = document.getElementById('unitManageDeleteText');
                if (btn) btn.disabled = isLoading;
                if (sp) sp.classList.toggle('d-none', !isLoading);
                if (tx) tx.textContent = isLoading ? 'Deleting...' : 'Delete';
            }
        }
        
        function getSelectedUnitCode(containerId) {
            const sel = document.querySelector(`#${containerId} input[type="radio"]:checked`);
            return sel ? sel.value : null;
        }
        
        // Variation management helpers
        const hydratedUnitCodes = new Set();
        async function hydrateUnitVariations(unitCode, forceRefresh = false) {
            try {
                if (!unitCode) {
                    // If no unit code, ensure container shows a message
                    const container = document.getElementById('unitVariationContainer');
                    if (container && container.innerHTML.trim() === '') {
                        container.innerHTML = '<div class="text-muted p-3 text-center">Please select a unit type above to view available variations...</div>';
                        container.style.display = '';
                        container.classList.remove('d-none');
                    }
                    return;
                }
                if (!forceRefresh && hydratedUnitCodes.has(unitCode)) return;
                const url = `../api/attributes.php?action=attribute_options_by_unit&unit_type_code=${encodeURIComponent(unitCode)}`;
                const resp = await fetch(url, { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await resp.json();
                if (data && data.success && data.attribute_options) {
                    VARIATION_OPTIONS_MAP[unitCode] = data.attribute_options;
                    hydratedUnitCodes.add(unitCode);
                } else {
                    // If no variations found, set empty object
                    VARIATION_OPTIONS_MAP[unitCode] = {};
                    hydratedUnitCodes.add(unitCode);
                }
            } catch (err) {
                console.error('Failed to hydrate unit variations', err);
                // On error, set empty object so rendering can show appropriate message
                VARIATION_OPTIONS_MAP[unitCode] = {};
                hydratedUnitCodes.add(unitCode);
            }
        }
        
        let selectedAttribute = '';
        let attributeCache = [];
        let variationEditState = { attrs: new Map(), options: new Map() };
        let variationDeleteState = { attrs: new Set(), options: new Map() };
        let currentVariationContext = '';
        let currentVariationMode = '';
        let currentVariationUnitCode = '';
        let variationManageModalInst = null;
        
        function setVariationManageStatus(type, message) {
            const status = document.getElementById('variationManageStatus');
            if (!status) return;
            status.classList.remove('visually-hidden', 'alert-success', 'alert-danger', 'alert-warning');
            status.classList.add('alert', type === 'success' ? 'alert-success' : type === 'warning' ? 'alert-warning' : 'alert-danger');
            status.textContent = message;
        }
        
        function showStatus(containerId, type, message) {
            const el = document.getElementById(containerId);
            if (!el) return;
            el.classList.remove('visually-hidden');
            el.className = type === 'success' ? 'alert alert-success' : type === 'warning' ? 'alert alert-warning' : 'alert alert-danger';
            el.textContent = message;
            setTimeout(() => { try { el.className = 'visually-hidden'; el.textContent = ''; } catch(_){} }, 2500);
        }
        
        
        function toggleVariationLoading(which, isLoading) {
            if (which === 'save') {
                const btn = document.getElementById('variationManageSaveBtn');
                const sp = document.getElementById('variationManageLoading');
                const tx = document.getElementById('variationManageSaveText');
                if (btn) btn.disabled = isLoading;
                if (sp) sp.classList.toggle('d-none', !isLoading);
                if (tx) tx.textContent = isLoading ? 'Saving...' : 'Save';
            } else {
                const btn = document.getElementById('variationManageDeleteBtn');
                const sp = document.getElementById('variationManageDeleteLoading');
                const tx = document.getElementById('variationManageDeleteText');
                if (btn) btn.disabled = isLoading;
                if (sp) sp.classList.toggle('d-none', !isLoading);
                if (tx) tx.textContent = isLoading ? 'Deleting...' : 'Delete Selected';
            }
        }
        
        function setVariationManageMode(mode) {
            const add = document.getElementById('variationManageAddSection');
            const edit = document.getElementById('variationManageEditSection');
            const del = document.getElementById('variationManageDeleteSection');
            const saveBtn = document.getElementById('variationManageSaveBtn');
            const delBtn = document.getElementById('variationManageDeleteBtn');
            if (add) add.classList.toggle('d-none', mode !== 'add');
            if (edit) edit.classList.toggle('d-none', mode !== 'edit');
            if (del) del.classList.toggle('d-none', mode !== 'delete');
            if (saveBtn) saveBtn.classList.toggle('d-none', !(mode === 'add' || mode === 'edit'));
            if (delBtn) delBtn.classList.toggle('d-none', mode !== 'delete');
            const title = document.getElementById('variationManageLabel');
            if (title) {
                if (mode === 'add') title.textContent = 'Add Variation Option';
                else if (mode === 'edit') title.textContent = 'Edit Attributes / Options';
                else if (mode === 'delete') title.textContent = 'Delete Attributes / Options';
            }
        }
        
        
        function populateVariationModal(unitCode, mode) {
            const badge = document.getElementById('variationSelectedUnitBadge');
            const norm = UNIT_TYPE_MAP[unitCode];
            const name = norm ? displayNameFromNormalized(norm) : '-';
            if (badge) badge.textContent = `Unit: ${name} (${unitCode || '-'})`;
            selectedAttribute = '';
            
            if (mode === 'add') {
                renderVariationAddTree(unitCode);
                setupOptionManagementEventHandlers(unitCode);
                const addAttrBtn = document.getElementById('variationAddAttrBtn');
                if (addAttrBtn) addAttrBtn.onclick = async () => await handleAddAttribute(unitCode);
                
                // Load attributes for dropdown
                (async () => {
                    const select = document.getElementById('variationExistingAttrSelect');
                    const loading = document.getElementById('variationAttrLoading');
                    if (loading) loading.textContent = 'Loading attributes…';
                    if (select) {
                        const attrs = await loadAttributesFromAPI();
                        const merged = getAllKnownAttributes(unitCode);
                        const list = (Array.isArray(attrs) && attrs.length) ? attrs : merged;
                        select.innerHTML = '';
                        const ph = document.createElement('option');
                        ph.value = '';
                        ph.textContent = '— Select an attribute —';
                        select.appendChild(ph);
                        list.forEach(a => {
                            const o = document.createElement('option');
                            o.value = a;
                            o.textContent = a;
                            select.appendChild(o);
                        });
                        if (loading) loading.textContent = list.length ? 'Select an attribute to add options.' : 'No attributes found. Add a new one below.';
                        select.onchange = () => {
                            selectedAttribute = (select.value || '').trim();
                            initializeOptionManagementForAttribute(selectedAttribute, unitCode);
                            const addNameInput = document.getElementById('variationAddAttrName');
                            if (addNameInput) {
                                addNameInput.value = '';
                                addNameInput.classList.remove('is-invalid');
                                const err = document.getElementById('variationAddAttrError');
                                if (err) err.textContent = '';
                            }
                        };
                        const refreshBtn = document.getElementById('variationAttrRefreshBtn');
                        if (refreshBtn) refreshBtn.onclick = async () => {
                            if (loading) loading.textContent = 'Refreshing…';
                            await loadAttributesFromAPI();
                            const updated = getAllKnownAttributes(unitCode);
                            select.innerHTML = '';
                            const ph2 = document.createElement('option');
                            ph2.value = '';
                            ph2.textContent = '— Select an attribute —';
                            select.appendChild(ph2);
                            updated.forEach(a => {
                                const o = document.createElement('option');
                                o.value = a;
                                o.textContent = a;
                                select.appendChild(o);
                            });
                            if (loading) loading.textContent = 'Select an attribute to add options.';
                        };
                    }
                })();
                
                const addNameInput = document.getElementById('variationAddAttrName');
                if (addNameInput) {
                    addNameInput.addEventListener('input', () => {
                        selectedAttribute = (addNameInput.value || '').trim();
                        initializeOptionManagementForAttribute(selectedAttribute, unitCode);
                        const err = document.getElementById('variationAddAttrError');
                        if (err) err.textContent = '';
                        addNameInput.classList.remove('is-invalid');
                    });
                }
            }
            if (mode === 'edit') {
                resetVariationEditState();
                renderVariationEditTree(unitCode);
            }
            if (mode === 'delete') {
                resetVariationDeleteState();
                renderVariationDeleteTree(unitCode);
            }
        }
        
        async function openVariationManageModal(mode) {
            // Try to get unit code from edit form first, fallback to checking for any selected
            let unitCode = getSelectedUnitCode('editUnitTypeRadios');
            if (!unitCode) {
                unitCode = getSelectedUnitCode('unitTypeRadios');
            }
            if (!unitCode) { alert('Please select a unit type first.'); return; }
            const modalEl = document.getElementById('variationManageModal');
            if (!modalEl) return;
            if (!variationManageModalInst) variationManageModalInst = new bootstrap.Modal(modalEl);
            setVariationManageMode(mode);
            currentVariationContext = 'editForm';
            currentVariationMode = mode;
            currentVariationUnitCode = unitCode;
            hydratedUnitCodes.delete(unitCode); // Force refresh before opening
            await hydrateUnitVariations(unitCode, true);
            populateVariationModal(unitCode, mode);
            variationManageModalInst.show();
            
            // Wire mode switch radios
            try {
                const vmAdd = document.getElementById('vmAdd');
                const vmEdit = document.getElementById('vmEdit');
                const vmDelete = document.getElementById('vmDelete');
                if (vmAdd && vmEdit && vmDelete) {
                    vmAdd.checked = (mode === 'add');
                    vmEdit.checked = (mode === 'edit');
                    vmDelete.checked = (mode === 'delete');
                    const setMode = async (m) => {
                        currentVariationMode = m;
                        setVariationManageMode(m);
                        hydratedUnitCodes.delete(unitCode); // Force refresh
                        await hydrateUnitVariations(unitCode, true);
                        populateVariationModal(unitCode, m);
                    };
                    vmAdd.onchange = () => setMode('add');
                    vmEdit.onchange = () => setMode('edit');
                    vmDelete.onchange = () => setMode('delete');
                }
            } catch (_) {}
            
            // Save and Delete handlers
            const saveBtn = document.getElementById('variationManageSaveBtn');
            const delBtn = document.getElementById('variationManageDeleteBtn');
            
            if (saveBtn) {
                saveBtn.onclick = async () => {
                    const mode = currentVariationMode;
                    if (mode === 'add') {
                        const addNameInput = document.getElementById('variationAddAttrName');
                        const attr = (selectedAttribute || (addNameInput ? addNameInput.value : '') || '').trim();
                        if (!attr) {
                            if (addNameInput) {
                                addNameInput.classList.add('is-invalid');
                                const err = document.getElementById('variationAddAttrError');
                                if (err) err.textContent = 'Please enter an attribute name first.';
                            }
                            return;
                        }
                        const options = collectOptions();
                        if (!options || options.length === 0) {
                            setVariationManageStatus('warning', 'Please add at least one option.');
                            return;
                        }
                        const existingList = VARIATION_OPTIONS_MAP[unitCode]?.[attr] || [];
                        const deduped = options.filter(v => !existingList.includes(v));
                        if (deduped.length === 0) {
                            setVariationManageStatus('warning', 'All options already exist.');
                            return;
                        }
                        toggleVariationLoading('save', true);
                        for (const opt of deduped) {
                            try { await saveAttributeOption(attr, opt, unitCode); } catch (_) {}
                        }
                        hydratedUnitCodes.delete(unitCode); // Force refresh
                        await hydrateUnitVariations(unitCode, true);
                        variationManageModalInst.hide();
                        toggleVariationLoading('save', false);
                        alert('Variations added and saved to database.');
                    } else if (mode === 'edit') {
                        const attrRenames = [];
                        variationEditState.attrs.forEach((newName, oldName) => {
                            const nn = (newName || '').trim();
                            if (nn && nn !== oldName) attrRenames.push({ current: oldName, new: nn });
                        });
                        const optionRenames = [];
                        variationEditState.options.forEach((map, a) => {
                            map.forEach((nn, cur) => {
                                const val = (nn || '').trim();
                                if (val && val !== cur) optionRenames.push({ attribute: a, current: cur, new: val });
                            });
                        });
                        if (attrRenames.length === 0 && optionRenames.length === 0) {
                            setVariationManageStatus('warning', 'No changes selected.');
                            return;
                        }
                        for (const { current, new: nn } of attrRenames) {
                            const exists = Object.prototype.hasOwnProperty.call(VARIATION_OPTIONS_MAP[unitCode] || {}, nn);
                            if (exists) { setVariationManageStatus('danger', `Attribute "${nn}" already exists.`); return; }
                        }
                        for (const { attribute, current, new: nn } of optionRenames) {
                            const list = VARIATION_OPTIONS_MAP[unitCode]?.[attribute] || [];
                            if (list.includes(nn)) { setVariationManageStatus('danger', `Option "${nn}" already exists under ${attribute}.`); return; }
                        }
                        toggleVariationLoading('save', true);
                        try {
                            for (const ren of attrRenames) {
                                const body = { action: 'rename_attribute', unit_type_code: unitCode, current: ren.current, new: ren.new };
                                const r = await fetch('../api/attributes.php', {
                                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                                });
                                const data = await r.json();
                                if (!data?.success) throw new Error(data?.error || 'Failed to rename attribute');
                                const arr = VARIATION_OPTIONS_MAP[unitCode]?.[ren.current] || [];
                                if (!VARIATION_OPTIONS_MAP[unitCode]) VARIATION_OPTIONS_MAP[unitCode] = {};
                                VARIATION_OPTIONS_MAP[unitCode][ren.new] = arr;
                                try { delete VARIATION_OPTIONS_MAP[unitCode][ren.current]; } catch(_){}
                            }
                            for (const ren of optionRenames) {
                                const body = { action: 'rename_option', unit_type_code: unitCode, attribute: ren.attribute, current: ren.current, new: ren.new };
                                const r1 = await fetch('../api/attributes.php', {
                                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                                });
                                const d1 = await r1.json();
                                if (!d1?.success) throw new Error(d1?.error || 'Failed to rename option');
                                const arr = VARIATION_OPTIONS_MAP[unitCode]?.[ren.attribute] || [];
                                const idx = arr.indexOf(ren.current);
                                if (idx >= 0) arr[idx] = ren.new;
                            }
                            hydratedUnitCodes.delete(unitCode); // Force refresh
                            await hydrateUnitVariations(unitCode, true);
                            variationManageModalInst.hide();
                            toggleVariationLoading('save', false);
                            alert('Edits applied and saved to database.');
                        } catch (err) {
                            console.error(err);
                            alert('Error saving edits: ' + String(err));
                            toggleVariationLoading('save', false);
                        }
                    }
                };
            }
            
            if (delBtn) {
                delBtn.onclick = async () => {
                    const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
                    const selectedVars = [];
                    variationDeleteState.attrs.forEach(attr => {
                        (opts[attr] || []).forEach(val => selectedVars.push(attr + ':' + val));
                    });
                    variationDeleteState.options.forEach((set, attr) => {
                        set.forEach(val => selectedVars.push(attr + ':' + val));
                    });
                    if (selectedVars.length === 0) { alert('Select attributes or options to delete.'); return; }
                    const attrCount = variationDeleteState.attrs.size;
                    let optCount = 0;
                    variationDeleteState.options.forEach(set => optCount += set.size);
                    const ok = confirm(`Delete ${attrCount} attribute(s) and ${optCount} option(s)? This can be undone.`);
                    if (!ok) return;
                    toggleVariationLoading('delete', true);
                    try {
                        for (const attr of Array.from(variationDeleteState.attrs)) {
                            const opts_list = VARIATION_OPTIONS_MAP[unitCode]?.[attr] || [];
                            for (const val of opts_list) {
                                try {
                                    const body = { action: 'delete_attribute_option', unit_type_code: unitCode, attribute: attr, value: val };
                                    const r = await fetch('../api/attributes.php', {
                                        method: 'DELETE',
                                        headers: { 'Content-Type': 'application/json' },
                                        body: JSON.stringify(body)
                                    });
                                    const data = await r.json();
                                    if (data && data.success) {
                                        const arr = VARIATION_OPTIONS_MAP[unitCode]?.[attr] || [];
                                        const idx = arr.indexOf(val);
                                        if (idx >= 0) { arr.splice(idx, 1); }
                                    }
                                } catch (err) {
                                    console.error('Error deleting option', err);
                                }
                            }
                            if ((VARIATION_OPTIONS_MAP[unitCode]?.[attr] || []).length === 0) {
                                try { delete VARIATION_OPTIONS_MAP[unitCode][attr]; } catch(_){}
                            }
                        }
                        for (const [attr, optionSet] of Array.from(variationDeleteState.options.entries())) {
                            for (const val of Array.from(optionSet)) {
                                try {
                                    const body = { action: 'delete_attribute_option', unit_type_code: unitCode, attribute: attr, value: val };
                                    const r = await fetch('../api/attributes.php', {
                                        method: 'DELETE',
                                        headers: { 'Content-Type': 'application/json' },
                                        body: JSON.stringify(body)
                                    });
                                    const data = await r.json();
                                    if (data && data.success) {
                                        const arr = VARIATION_OPTIONS_MAP[unitCode]?.[attr] || [];
                                        const idx = arr.indexOf(val);
                                        if (idx >= 0) { arr.splice(idx, 1); }
                                        if (arr.length === 0) { try { delete VARIATION_OPTIONS_MAP[unitCode][attr]; } catch(_){} }
                                    }
                                } catch (err) {
                                    console.error('Error deleting option', err);
                                }
                            }
                        }
                        hydratedUnitCodes.delete(unitCode); // Force refresh
                        await hydrateUnitVariations(unitCode, true);
                        selectedAttribute = '';
                        variationManageModalInst.hide();
                        toggleVariationLoading('delete', false);
                        alert('Selected variations deleted from database.');
                    } catch (err) {
                        console.error('Error in delete operation', err);
                        toggleVariationLoading('delete', false);
                        alert('Error deleting variations. Some may not have been removed.');
                    }
                };
            }
        }
        
        function renderVariationAddTree(unitCode) {
            const container = document.getElementById('variationAddTreeContainer');
            if (!container) return;
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            const attrs = Object.keys(opts);
            if (attrs.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'list-group-item text-muted';
                empty.textContent = 'No attributes yet. Add one above to get started.';
                container.appendChild(empty);
                return;
            }
            attrs.forEach(attr => {
                const liAttr = document.createElement('div');
                liAttr.className = 'list-group-item';
                const attrRow = document.createElement('div');
                attrRow.className = 'd-flex justify-content-between align-items-center mb-2';
                const title = document.createElement('div');
                title.innerHTML = `<span class="fw-semibold">${attr}</span>`;
                const badge = document.createElement('div');
                badge.className = 'badge bg-light text-dark';
                badge.textContent = `${(opts[attr]||[]).length} options`;
                attrRow.appendChild(title); attrRow.appendChild(badge);
                liAttr.appendChild(attrRow);
                const optList = document.createElement('div');
                optList.className = 'mb-2 ps-3';
                (opts[attr] || []).forEach(val => {
                    const chip = document.createElement('span');
                    chip.className = 'badge bg-secondary me-2 mb-2';
                    chip.textContent = val;
                    optList.appendChild(chip);
                });
                liAttr.appendChild(optList);
                const addOptRow = document.createElement('div');
                addOptRow.className = 'input-group input-group-sm';
                const addInput = document.createElement('input');
                addInput.type = 'text';
                addInput.className = 'form-control';
                addInput.placeholder = 'Add option...';
                const addBtn = document.createElement('button');
                addBtn.type = 'button';
                addBtn.className = 'btn btn-outline-success';
                addBtn.textContent = 'Add';
                addBtn.onclick = async () => {
                    const val = addInput.value.trim();
                    if (!val) return;
                    const existing = opts[attr] || [];
                    if (existing.includes(val)) {
                        alert('Option already exists.');
                        return;
                    }
                    await saveAttributeOption(attr, val, unitCode);
                    hydratedUnitCodes.delete(unitCode); // Force refresh
                    await hydrateUnitVariations(unitCode, true);
                    renderVariationAddTree(unitCode);
                    renderUnitVariations(unitCode);
                    addInput.value = '';
                    setVariationManageStatus('success', `Option "${val}" added to ${attr}.`);
                };
                addOptRow.appendChild(addInput);
                addOptRow.appendChild(addBtn);
                liAttr.appendChild(addOptRow);
                container.appendChild(liAttr);
            });
        }
        
        async function loadOptionsForAttribute(attribute, unitCode) {
            try {
                const endpoint = unitCode
                    ? `../api/attributes.php?action=options_for_attribute_by_unit&attribute=${encodeURIComponent(attribute)}&unit_type_code=${encodeURIComponent(unitCode)}`
                    : `../api/attributes.php?action=options&attribute=${encodeURIComponent(attribute)}`;
                const response = await fetch(endpoint, {
                    method: 'GET',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await response.json();
                if (data.success) {
                    return Array.isArray(data.options) ? data.options : [];
                }
                return [];
            } catch (err) {
                console.error('Error loading options for attribute:', err);
                return [];
            }
        }
        
        async function loadAttributesFromAPI() {
            try {
                const response = await fetch('../api/attributes.php?action=attributes', {
                    method: 'GET',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await response.json();
                if (data && data.success && Array.isArray(data.attributes)) {
                    return data.attributes;
                }
                return [];
            } catch (err) {
                console.error('Error loading attributes:', err);
                return [];
            }
        }
        
        function getAllKnownAttributes(unitCode) {
            const fromMap = Object.keys(VARIATION_OPTIONS_MAP[unitCode] || {});
            const merged = [...new Set([...attributeCache, ...fromMap])];
            return merged.sort((a, b) => a.localeCompare(b));
        }
        
        function addOptionInput(value = '') {
            const list = document.getElementById('optionsList');
            if (!list) return;
            const row = document.createElement('div');
            row.className = 'input-group input-group-sm mb-2 option-row';
            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control option-input';
            input.placeholder = 'e.g., 750ml';
            input.value = value;
            const btnWrap = document.createElement('div');
            btnWrap.className = 'input-group-text p-0 border-0 bg-transparent';
            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn-outline-danger btn-sm';
            removeBtn.innerHTML = '<i class="bi bi-trash"></i>';
            removeBtn.addEventListener('click', () => {
                try { row.remove(); updateOptionsPreview(); } catch (_) {}
            });
            btnWrap.appendChild(removeBtn);
            row.appendChild(input);
            row.appendChild(btnWrap);
            list.appendChild(row);
            input.addEventListener('input', () => {
                input.classList.remove('is-invalid');
                updateOptionsPreview();
            });
            updateOptionsPreview();
        }
        
        function clearAllOptions() {
            const list = document.getElementById('optionsList');
            if (!list) return;
            list.innerHTML = '';
            updateOptionsPreview();
        }
        
        function collectOptions() {
            const inputs = Array.from(document.querySelectorAll('#optionsList .option-input'));
            const vals = inputs
                .map(i => (i.value || '').trim())
                .filter(v => v !== '');
            const seen = new Set();
            const unique = [];
            vals.forEach(v => { if (!seen.has(v)) { seen.add(v); unique.push(v); } });
            const counts = vals.reduce((acc, v) => { acc[v] = (acc[v]||0) + 1; return acc; }, {});
            inputs.forEach(i => {
                const v = (i.value || '').trim();
                if (v && counts[v] > 1) i.classList.add('is-invalid'); else i.classList.remove('is-invalid');
            });
            return unique;
        }
        
        function updateOptionsPreview() {
            const preview = document.getElementById('optionsPreview');
            const content = document.getElementById('previewContent');
            if (!preview || !content) return;
            const options = collectOptions();
            if (options.length === 0) {
                preview.style.display = 'none';
                content.textContent = 'No options added yet';
                return;
            }
            preview.style.display = '';
            content.innerHTML = '';
            options.forEach(v => {
                const chip = document.createElement('span');
                chip.className = 'badge bg-secondary me-2 mb-2';
                chip.textContent = v;
                content.appendChild(chip);
            });
        }
        
        async function initializeOptionManagementForAttribute(attribute, unitCode) {
            const section = document.getElementById('optionManagementSection');
            const nameEl = document.getElementById('selectedAttributeName');
            const list = document.getElementById('optionsList');
            if (!section || !nameEl || !list) return;
            nameEl.textContent = attribute ? `Attribute: ${attribute}` : '';
            section.style.display = attribute ? '' : 'none';
            clearAllOptions();
            if (!attribute) { updateOptionsPreview(); return; }
            const existing = (VARIATION_OPTIONS_MAP[unitCode]?.[attribute] || []);
            if (existing.length === 0) {
                try {
                    const fromApi = await loadOptionsForAttribute(attribute, unitCode);
                    fromApi.forEach(v => addOptionInput(v));
                } catch (_) { /* ignore */ }
            } else {
                existing.forEach(v => addOptionInput(v));
            }
            updateOptionsPreview();
        }
        
        function setupOptionManagementEventHandlers(unitCode) {
            const addBtn = document.getElementById('addOptionBtn');
            const clearBtn = document.getElementById('clearOptionsBtn');
            if (addBtn) addBtn.onclick = () => addOptionInput('');
            if (clearBtn) clearBtn.onclick = () => clearAllOptions();
        }
        
        async function saveAttributeOption(attribute, option, unitCode) {
            try {
                const formData = new FormData();
                formData.append('action', 'add_attribute_option');
                formData.append('attribute', attribute);
                formData.append('value', option);
                if (unitCode) { formData.append('unit_type_code', unitCode); }
                const response = await fetch('../api/attributes.php', {
                    method: 'POST',
                    body: formData,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await response.json();
                if (data && data.success) {
                    if (!attributeCache.includes(attribute)) {
                        attributeCache.push(attribute);
                        attributeCache.sort();
                    }
                    return true;
                } else {
                    console.error('Failed to save attribute option:', data?.error || data?.message);
                    return false;
                }
            } catch (error) {
                console.error('Error saving attribute option:', error);
                return false;
            }
        }
        
        async function handleAddAttribute(unitCode) {
            const input = document.getElementById('variationAddAttrName');
            const err = document.getElementById('variationAddAttrError');
            if (!input || !err) return;
            const name = (input.value || '').trim();
            if (!name) { input.classList.add('is-invalid'); err.textContent = 'Attribute name is required.'; return; }
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            if (Object.keys(opts).includes(name)) { input.classList.add('is-invalid'); err.textContent = 'Attribute already exists.'; return; }
            input.classList.remove('is-invalid'); err.textContent = '';
            if (!VARIATION_OPTIONS_MAP[unitCode]) VARIATION_OPTIONS_MAP[unitCode] = {};
            VARIATION_OPTIONS_MAP[unitCode][name] = [];
            if (!attributeCache.includes(name)) {
                attributeCache.push(name);
                attributeCache.sort((a,b) => a.localeCompare(b));
            }
            // Refresh from DB to get latest state
            hydratedUnitCodes.delete(unitCode); // Force refresh
            await hydrateUnitVariations(unitCode, true);
            selectedAttribute = name;
            initializeOptionManagementForAttribute(selectedAttribute, unitCode);
            renderVariationAddTree(unitCode);
            rerenderVariations(unitCode);
            setVariationManageStatus('success', 'Attribute added. Add options below to persist for edits.');
            input.value = '';
        }
        
        function rerenderVariations(unitCode) {
            renderUnitVariations(unitCode);
        }
        
        function updateDeleteSelectionSummary() {
            const badge = document.getElementById('variationDeleteSelectedCount');
            if (!badge) return;
            let count = variationDeleteState.attrs.size;
            variationDeleteState.options.forEach(set => { count += set.size; });
            badge.textContent = String(count);
        }
        
        function resetVariationDeleteState() {
            variationDeleteState = { attrs: new Set(), options: new Map() };
            updateDeleteSelectionSummary();
        }
        
        function renderVariationDeleteTree(unitCode) {
            const container = document.getElementById('variationDeleteTreeContainer');
            if (!container) return;
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            Object.keys(opts).forEach(attr => {
                const liAttr = document.createElement('div');
                liAttr.className = 'list-group-item';
                const attrRow = document.createElement('div');
                attrRow.className = 'd-flex justify-content-between align-items-center';
                const left = document.createElement('div');
                left.className = 'form-check';
                const cbAttr = document.createElement('input');
                cbAttr.type = 'checkbox';
                cbAttr.className = 'form-check-input';
                cbAttr.id = `del-attr-${attr}`;
                cbAttr.title = 'Delete attribute and all its options';
                const lblAttr = document.createElement('label');
                lblAttr.className = 'form-check-label fw-semibold';
                lblAttr.setAttribute('for', cbAttr.id);
                lblAttr.textContent = attr;
                left.appendChild(cbAttr); left.appendChild(lblAttr);
                const right = document.createElement('div');
                right.className = 'badge bg-light text-dark';
                right.textContent = `${(opts[attr]||[]).length} options`;
                attrRow.appendChild(left); attrRow.appendChild(right);
                liAttr.appendChild(attrRow);
                const optsWrap = document.createElement('div');
                optsWrap.className = 'mt-2 ps-4';
                (opts[attr] || []).forEach(val => {
                    const optRow = document.createElement('div');
                    optRow.className = 'form-check';
                    const cbOpt = document.createElement('input');
                    cbOpt.type = 'checkbox';
                    cbOpt.className = 'form-check-input';
                    cbOpt.id = `del-opt-${attr}-${val}`;
                    cbOpt.title = 'Delete only this option';
                    const lblOpt = document.createElement('label');
                    lblOpt.className = 'form-check-label';
                    lblOpt.setAttribute('for', cbOpt.id);
                    lblOpt.textContent = val;
                    optRow.appendChild(cbOpt); optRow.appendChild(lblOpt);
                    optsWrap.appendChild(optRow);
                    cbOpt.addEventListener('change', () => {
                        if (variationDeleteState.attrs.has(attr)) {
                            variationDeleteState.attrs.delete(attr);
                            cbAttr.checked = false;
                            liAttr.classList.remove('border', 'border-danger');
                        }
                        let set = variationDeleteState.options.get(attr);
                        if (!set) { set = new Set(); variationDeleteState.options.set(attr, set); }
                        if (cbOpt.checked) set.add(val); else set.delete(val);
                        updateDeleteSelectionSummary();
                    });
                });
                liAttr.appendChild(optsWrap);
                cbAttr.addEventListener('change', () => {
                    if (cbAttr.checked) {
                        variationDeleteState.attrs.add(attr);
                        variationDeleteState.options.delete(attr);
                        optsWrap.querySelectorAll('input[type="checkbox"]').forEach(c => { c.checked = false; });
                        liAttr.classList.add('border', 'border-danger');
                    } else {
                        variationDeleteState.attrs.delete(attr);
                        liAttr.classList.remove('border', 'border-danger');
                    }
                    updateDeleteSelectionSummary();
                });
                container.appendChild(liAttr);
            });
            const btnAll = document.getElementById('variationDeleteSelectAll');
            const btnClear = document.getElementById('variationDeleteClear');
            if (btnAll) btnAll.onclick = () => {
                resetVariationDeleteState();
                container.querySelectorAll('input[id^="del-attr-"]').forEach(cb => { cb.checked = true; cb.dispatchEvent(new Event('change')); });
            };
            if (btnClear) btnClear.onclick = () => {
                container.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = false; });
                resetVariationDeleteState();
            };
        }
        
        function resetVariationEditState() {
            variationEditState = { attrs: new Map(), options: new Map() };
            updateEditSelectionSummary();
        }
        
        function updateEditSelectionSummary() {
            const badge = document.getElementById('variationEditSelectedCount');
            if (!badge) return;
            let count = 0;
            variationEditState.attrs.forEach(() => { count += 1; });
            variationEditState.options.forEach(map => { count += map.size; });
            badge.textContent = String(count);
        }
        
        function renderVariationEditTree(unitCode) {
            const container = document.getElementById('variationEditTreeContainer');
            if (!container) return;
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            const attrs = Object.keys(opts);
            if (attrs.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'list-group-item text-muted';
                empty.textContent = 'No attributes yet. Add one in Add mode first.';
                container.appendChild(empty);
                return;
            }
            attrs.forEach(attr => {
                const liAttr = document.createElement('div');
                liAttr.className = 'list-group-item';
                const row = document.createElement('div');
                row.className = 'd-flex justify-content-between align-items-center gap-2';
                const left = document.createElement('div');
                left.className = 'd-flex align-items-center gap-2';
                const formCheck = document.createElement('div');
                formCheck.className = 'form-check';
                const cbAttr = document.createElement('input');
                cbAttr.type = 'checkbox';
                cbAttr.className = 'form-check-input';
                cbAttr.id = `edit-attr-${attr}`;
                cbAttr.title = 'Edit attribute name';
                const lbl = document.createElement('label');
                lbl.className = 'form-check-label fw-semibold';
                lbl.setAttribute('for', cbAttr.id);
                lbl.textContent = attr;
                formCheck.appendChild(cbAttr); formCheck.appendChild(lbl);
                const inputAttr = document.createElement('input');
                inputAttr.type = 'text';
                inputAttr.className = 'form-control form-control-sm';
                inputAttr.style.maxWidth = '220px';
                inputAttr.placeholder = 'New attribute name';
                inputAttr.value = attr;
                inputAttr.disabled = true;
                left.appendChild(formCheck); left.appendChild(inputAttr);
                const right = document.createElement('div');
                right.className = 'badge bg-light text-dark';
                right.textContent = `${(opts[attr]||[]).length} options`;
                row.appendChild(left); row.appendChild(right);
                liAttr.appendChild(row);
                const optsWrap = document.createElement('div');
                optsWrap.className = 'mt-2 ps-4';
                (opts[attr] || []).forEach(val => {
                    const optRow = document.createElement('div');
                    optRow.className = 'd-flex align-items-center gap-2';
                    const fc = document.createElement('div'); fc.className = 'form-check';
                    const cbOpt = document.createElement('input'); cbOpt.type = 'checkbox'; cbOpt.className = 'form-check-input'; cbOpt.id = `edit-opt-${attr}-${val}`; cbOpt.title = 'Edit option name';
                    const lblOpt = document.createElement('label'); lblOpt.className = 'form-check-label'; lblOpt.setAttribute('for', cbOpt.id); lblOpt.textContent = val;
                    fc.appendChild(cbOpt); fc.appendChild(lblOpt);
                    const inputVal = document.createElement('input'); inputVal.type = 'text'; inputVal.className = 'form-control form-control-sm'; inputVal.style.maxWidth = '220px'; inputVal.placeholder = 'New option name'; inputVal.value = val; inputVal.disabled = true;
                    optRow.appendChild(fc); optRow.appendChild(inputVal);
                    optsWrap.appendChild(optRow);
                    cbOpt.addEventListener('change', () => {
                        inputVal.disabled = !cbOpt.checked;
                        optRow.classList.toggle('border', cbOpt.checked);
                        optRow.classList.toggle('border-primary', cbOpt.checked);
                        optRow.classList.toggle('bg-light', cbOpt.checked);
                        let map = variationEditState.options.get(attr);
                        if (!map) { map = new Map(); variationEditState.options.set(attr, map); }
                        if (cbOpt.checked) { map.set(val, inputVal.value.trim()); } else { map.delete(val); }
                        updateEditSelectionSummary();
                    });
                    inputVal.addEventListener('input', () => {
                        const map = variationEditState.options.get(attr);
                        if (map && map.has(val)) { map.set(val, inputVal.value.trim()); }
                        updateEditSelectionSummary();
                    });
                    cbOpt.disabled = !variationEditState.attrs.has(attr);
                });
                liAttr.appendChild(optsWrap);
                cbAttr.addEventListener('change', () => {
                    inputAttr.disabled = !cbAttr.checked;
                    if (cbAttr.checked) {
                        variationEditState.attrs.set(attr, inputAttr.value.trim());
                        liAttr.classList.add('border', 'border-primary', 'bg-light');
                        optsWrap.querySelectorAll('input[type="checkbox"]').forEach(c => { c.disabled = false; });
                    } else {
                        variationEditState.attrs.delete(attr);
                        liAttr.classList.remove('border', 'border-primary', 'bg-light');
                        optsWrap.querySelectorAll('input[type="checkbox"]').forEach(c => { c.checked = false; c.disabled = true; c.dispatchEvent(new Event('change')); });
                    }
                    updateEditSelectionSummary();
                });
                inputAttr.addEventListener('input', () => {
                    if (variationEditState.attrs.has(attr)) { variationEditState.attrs.set(attr, inputAttr.value.trim()); }
                    updateEditSelectionSummary();
                });
                container.appendChild(liAttr);
            });
            const btnAll = document.getElementById('variationEditSelectAll');
            const btnClear = document.getElementById('variationEditClear');
            if (btnAll) btnAll.onclick = () => {
                resetVariationEditState();
                container.querySelectorAll('input[id^="edit-attr-"]').forEach(cb => { cb.checked = true; cb.dispatchEvent(new Event('change')); });
                container.querySelectorAll('input[id^="edit-opt-"]').forEach(cb => { cb.checked = true; cb.dispatchEvent(new Event('change')); });
            };
            if (btnClear) btnClear.onclick = () => {
                container.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = false; cb.dispatchEvent(new Event('change')); });
                resetVariationEditState();
            };
        }
        
        // Listen to unit type radio selection (for edit form only)
        document.addEventListener('DOMContentLoaded', function() {
            const unitButtons = [
                { id: 'btnUnitTypeAdd', mode: 'add' },
                { id: 'btnUnitTypeEdit', mode: 'edit' },
                { id: 'btnUnitTypeDelete', mode: 'delete' },
                { id: 'editBtnUnitTypeAdd', mode: 'add' },
                { id: 'editBtnUnitTypeEdit', mode: 'edit' },
                { id: 'editBtnUnitTypeDelete', mode: 'delete' }
            ];
            unitButtons.forEach(({ id, mode }) => {
                const btn = document.getElementById(id);
                if (!btn) { return; }
                btn.addEventListener('click', () => openUnitManageModal(mode));
            });

            function bindVariationButton(id, mode, containerId, emptyMessage) {
                const btn = document.getElementById(id);
                if (!btn) { return; }
                btn.addEventListener('click', () => {
                    const code = getSelectedUnitCode(containerId);
                    if (!code) {
                        alert(emptyMessage || 'Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal(mode);
                });
            }

            bindVariationButton('btnVariationAdd', 'add', 'unitTypeRadios');
            bindVariationButton('btnVariationEdit', 'edit', 'unitTypeRadios');
            bindVariationButton('btnVariationDelete', 'delete', 'unitTypeRadios');
            bindVariationButton('editBtnVariationAdd', 'add', 'editUnitTypeRadios', 'Select a unit type in the edit form first.');
            bindVariationButton('editBtnVariationEdit', 'edit', 'editUnitTypeRadios', 'Select a unit type in the edit form first.');
            bindVariationButton('editBtnVariationDelete', 'delete', 'editUnitTypeRadios', 'Select a unit type in the edit form first.');
        });
    </script>
    <script>
      (function(){
        function refreshAlertBadge(){
          $.ajax({
            url: 'ajax/get_alert_counts.php',
            method: 'GET',
            dataType: 'json'
          }).done(function(r){
            var c = parseInt((r && (r.active_stock_alerts||r.total_alerts||0)) ,10) || 0;
            var $b = $('#sidebarAlertBadge');
            if(c>0){
              if($b.length===0){
                $('a[href="alerts.php"]').append('<span class="badge bg-danger ms-1" id="sidebarAlertBadge">'+c+'</span>');
              } else {
                $b.text(c).show();
              }
            } else if($b.length){
              $b.hide();
            }
          });
        }
        setInterval(refreshAlertBadge,30000);
      })();
    </script>
    <script>
        // Variation price helpers
        function syncVarPriceInputs(containerSelector){
            var $c = $(containerSelector);
            $c.find('.variation-price').each(function(){
                var key = ($(this).data('variant') || '').toString();
                // Escape quotes and backslashes for safe attribute selector matching
                var keyEsc = key.replace(/(["'\\])/g, '\\$1');
                var $chk = $c.find('input.form-check-input[name="variations[]"][value="'+keyEsc+'"]');
                if ($chk.length === 0) {
                    // Fallback: match by exact value via filter
                    $chk = $c.find('input.form-check-input[name="variations[]"]').filter(function(){ return ($(this).val() || '') === key; });
                }
                var enabled = $chk.is(':checked');
                $(this).prop('disabled', !enabled);
                if (!enabled) { $(this).val(''); }
            });
        }
        function prefillVarPriceInputs(containerSelector, priceMap){
            var $c = $(containerSelector);
            priceMap = priceMap || {};
            $c.find('.variation-price').each(function(){
                var key = ($(this).data('variant') || '').toString();
                if (Object.prototype.hasOwnProperty.call(priceMap, key) && priceMap[key] != null) {
                    var val = parseFloat(priceMap[key]);
                    if (!isNaN(val)) { $(this).val(val.toFixed(2)); }
                }
            });
        }
        $(document).ready(function() {
            // Improve accessibility for variation price inputs
            $('.variation-price').attr('inputmode','decimal').each(function(){ $(this).attr('aria-label', (($(this).data('variant')||'') + ' price')); });
            // Initialize DataTable
            // Note: SQL query orders by last_updated DESC, so we want newly added products first
            // DataTables will maintain this order initially, but users can sort by any column
            var columnDefs = [];
            // Disable sorting on Select (0) and Actions (11) columns
            columnDefs.push({ orderable: false, targets: [0, 11] });
            $('#inventoryTable').DataTable({
                columnDefs: columnDefs,
                responsive: true,
                scrollX: false,
                autoWidth: true,
                order: [], // No initial client-side sorting - respect server-side order (last_updated DESC)
                pageLength: 25,
                language: {
                    search: "Search:",
                    lengthMenu: "Show _MENU_ entries"
                },
                // Disable state saving to ensure fresh data on each load
                stateSave: false
            });

            <?php if ($archiveFeatureEnabled && $archivedCount > 0): ?>
            let archivedTableInitialized = false;
            $('#archivedItemsModal').on('shown.bs.modal', function () {
                if (archivedTableInitialized) { return; }
                const $archivedTable = $('#archivedItemsTable');
                if ($archivedTable.length) {
                    $archivedTable.DataTable({
                        responsive: true,
                        pageLength: 10,
                        lengthChange: false,
                        order: [[1, 'asc']],
                        stateSave: false
                    });
                    archivedTableInitialized = true;
                }
            });
            <?php elseif ($archiveFeatureEnabled): ?>
            $('#archivedItemsModal').on('shown.bs.modal', function () {
                const $infoAlert = $(this).find('.alert-info');
                if ($infoAlert.length) {
                    $infoAlert.attr('tabindex', '-1').focus();
                }
            });
            <?php endif; ?>
            
            // Initialize Add Product Modal
            function initializeAddModal() {
                // Render unit types for add modal
                renderUnitTypesInto('unitTypeRadios', false);
                
                // Handle unit type selection change
                $('#unitTypeRadios input[type="radio"]').on('change', async function() {
                    if (!$(this).is(':checked')) return;
                    const code = $(this).val();
                    const norm = UNIT_TYPE_MAP[code] || 'per piece';
                    $('#add-unit_type').val(norm);
                    
                    // Force refresh and render variations
                    hydratedUnitCodes.delete(code);
                    await hydrateUnitVariations(code, true);
                    renderAddUnitVariations(code);
                });
                
                // Handle variation attribute changes (for checkbox dropdowns)
                $(document).on('change', '#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]', function() {
                    onAddVariationAttrChange($(this));
                });
                
                // Handle track variations checkbox
                // Variations are automatically tracked when attributes are selected
            }
            
            // Render variations for add modal
            function renderAddUnitVariations(unitCode) {
                const container = document.getElementById('unitVariationContainer');
                if (!container) return;
                
                container.style.display = '';
                container.classList.remove('d-none');
                
                // Hide overall price/stock section when unit type changes
                const priceStockSection = document.getElementById('addVariationPriceStockSection');
                if (priceStockSection) { priceStockSection.style.display = 'none'; }
                container.innerHTML = '';
                const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
                
                const hasVariations = Object.keys(opts).length > 0;
                if (!hasVariations || (Object.keys(opts).length === 1 && Object.keys(opts)[0] === 'Name')) {
                    const emptyMsg = document.createElement('div');
                    emptyMsg.className = 'alert alert-info mb-0';
                    emptyMsg.innerHTML = '<i class="bi bi-info-circle me-2"></i>No variations are available for this unit type. Click "Manage Variations" to create variation options.';
                    container.appendChild(emptyMsg);
                    return;
                }
                
                const wrapper = document.createElement('div');
                wrapper.className = 'shp-variations border rounded p-3';
                
                const title = document.createElement('label');
                title.className = 'form-label mb-2';
                title.textContent = 'Variations';
                wrapper.appendChild(title);
                
                const originalAttrs = Object.keys(opts);
                const prioritized = [];
                if (originalAttrs.includes('Brand')) prioritized.push('Brand');
                if (originalAttrs.includes('Type')) prioritized.push('Type');
                const others = originalAttrs.filter(a => !prioritized.includes(a));
                const displayAttrs = ['Name', ...prioritized, ...others];
                
                // Header row
                const headerRow = document.createElement('div');
                headerRow.className = 'shp-variations__header row gx-3';
                displayAttrs.forEach(attr => {
                    const col = document.createElement('div');
                    col.className = 'col-12 col-md';
                    const lbl = document.createElement('div');
                    lbl.className = 'shp-label mb-1';
                    lbl.textContent = attr;
                    col.appendChild(lbl);
                    headerRow.appendChild(col);
                });
                wrapper.appendChild(headerRow);
                
                // Controls row
                const controlsRow = document.createElement('div');
                controlsRow.className = 'shp-variations__controls row gx-3';
                displayAttrs.forEach(attr => {
                    const col = document.createElement('div');
                    col.className = 'col-12 col-md';
                    const group = document.createElement('div');
                    group.className = 'shp-control-group';
                    
                    if (attr === 'Name') {
                        const nameEcho = document.createElement('div');
                        nameEcho.className = 'shp-name-echo';
                        nameEcho.id = 'shpAddProductNameEcho';
                        const nameInput = document.getElementById('add-name');
                        const updateEcho = () => { nameEcho.textContent = (nameInput?.value?.trim() || '—'); };
                        updateEcho();
                        nameInput?.addEventListener('input', updateEcho);
                        group.appendChild(nameEcho);
                    } else {
                        // Create custom dropdown with checkboxes inside
                        const dropdownWrapper = document.createElement('div');
                        dropdownWrapper.className = 'custom-checkbox-dropdown';
                        dropdownWrapper.setAttribute('data-attr', attr);
                        
                        // Dropdown button
                        const dropdownButton = document.createElement('button');
                        dropdownButton.type = 'button';
                        dropdownButton.className = 'btn btn-outline-secondary dropdown-toggle-checkbox w-100';
                        dropdownButton.id = `add_var_dropdown_${attr.replace(/\s+/g,'_')}`;
                        dropdownButton.setAttribute('data-bs-toggle', 'dropdown');
                        dropdownButton.setAttribute('aria-expanded', 'false');
                        dropdownButton.innerHTML = '<span class="dropdown-text">— Select ' + attr + ' —</span>';
                        dropdownButton.style.textAlign = 'left';
                        dropdownButton.style.cursor = 'pointer';
                        dropdownButton.style.display = 'flex';
                        dropdownButton.style.alignItems = 'center';
                        dropdownButton.style.justifyContent = 'space-between';
                        
                        // Dropdown menu with checkboxes
                        const dropdownMenu = document.createElement('div');
                        dropdownMenu.className = 'dropdown-menu checkbox-dropdown-menu';
                        dropdownMenu.setAttribute('aria-labelledby', dropdownButton.id);
                        dropdownMenu.style.maxHeight = '300px';
                        dropdownMenu.style.overflowY = 'auto';
                        
                        // Add all options as checkboxes
                        const values = opts[attr] || [];
                        values.forEach((val) => {
                            const menuItem = document.createElement('div');
                            menuItem.className = 'dropdown-item';
                            menuItem.style.padding = '0.5rem 1rem';
                            
                            const checkbox = document.createElement('input');
                            checkbox.type = 'checkbox';
                            checkbox.className = 'form-check-input me-2';
                            checkbox.id = `add_var_${attr.replace(/\s+/g,'_')}_${val.replace(/\s+/g,'_')}`;
                            checkbox.name = `variation_attrs[${attr}][]`;
                            checkbox.value = val;
                            
                            const label = document.createElement('label');
                            label.className = 'form-check-label';
                            label.setAttribute('for', checkbox.id);
                            label.textContent = val;
                            label.style.cursor = 'pointer';
                            label.style.width = '100%';
                            
                            menuItem.appendChild(checkbox);
                            menuItem.appendChild(label);
                            dropdownMenu.appendChild(menuItem);
                            
                            // Update button text when checkbox changes
                            checkbox.addEventListener('change', function() {
                                updateDropdownButtonText(dropdownButton, dropdownMenu, attr);
                                onAddVariationAttrChange($(checkbox));
                            });
                            
                            // Prevent dropdown from closing when clicking checkbox
                            menuItem.addEventListener('click', function(e) {
                                if (e.target !== checkbox && e.target !== label) {
                                    e.preventDefault();
                                    e.stopPropagation();
                                }
                            });
                        });
                        
                        dropdownWrapper.appendChild(dropdownButton);
                        dropdownWrapper.appendChild(dropdownMenu);
                        group.appendChild(dropdownWrapper);
                        
                        // Initialize Bootstrap dropdown
                        if (typeof bootstrap !== 'undefined') {
                            new bootstrap.Dropdown(dropdownButton);
                        }
                    }
                    col.appendChild(group);
                    controlsRow.appendChild(col);
                });
                wrapper.appendChild(controlsRow);
                container.appendChild(wrapper);
            }
            
            // Update dropdown button text based on selected checkboxes
            function updateDropdownButtonText(button, menu, attr) {
                const checkedBoxes = menu.querySelectorAll('input[type="checkbox"]:checked');
                const textSpan = button.querySelector('.dropdown-text');
                if (checkedBoxes.length === 0) {
                    if (textSpan) {
                        textSpan.textContent = '— Select ' + attr + ' —';
                    } else {
                        button.innerHTML = '<span class="dropdown-text">— Select ' + attr + ' —</span>';
                    }
                    button.classList.remove('has-selection');
                } else if (checkedBoxes.length === 1) {
                    if (textSpan) {
                        textSpan.textContent = checkedBoxes[0].value;
                    } else {
                        button.innerHTML = '<span class="dropdown-text">' + checkedBoxes[0].value + '</span>';
                    }
                    button.classList.add('has-selection');
                } else {
                    if (textSpan) {
                        textSpan.textContent = checkedBoxes.length + ' selected';
                    } else {
                        button.innerHTML = '<span class="dropdown-text">' + checkedBoxes.length + ' selected</span>';
                    }
                    button.classList.add('has-selection');
                }
            }
            
            // Handle variation attribute changes for add modal - show/hide overall price/stock section
            function onAddVariationAttrChange($el) {
                const el = $el[0];
                if (!el) return;
                
                // Check if any variation attributes are selected (from checkbox dropdowns)
                let hasSelected = false;
                $('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]:checked').each(function() {
                    hasSelected = true;
                    return false; // break
                });
                
                const priceStockSection = document.getElementById('addVariationPriceStockSection');
                const priceInput = document.getElementById('add-overall-variation-price');
                const stockInput = document.getElementById('add-overall-variation-stock');
                
                if (hasSelected && priceStockSection) {
                    priceStockSection.style.display = '';
                    // Make inputs required when variations are selected
                    if (priceInput) priceInput.setAttribute('required', 'required');
                    if (stockInput) stockInput.setAttribute('required', 'required');
                } else if (priceStockSection) {
                    priceStockSection.style.display = 'none';
                    // Remove required when no variations selected
                    if (priceInput) priceInput.removeAttribute('required');
                    if (stockInput) stockInput.removeAttribute('required');
                }
            }
            
            // Initialize add modal on show
            $('#addInventoryModal').on('show.bs.modal', function() {
                initializeAddModal();
                // Reset form
                var form = document.getElementById('addInventoryForm');
                if (form) {
                    form.reset();
                }
                $('#add-unit_type').val('per piece');
                $('#add-quantity').val('0');
                $('#add-unit_price').val('0');
                $('#addVariationPriceStockSection').hide();
                $('#add-overall-variation-price').val('');
                $('#add-overall-variation-stock').val('0');
                $('#unitVariationContainer').empty();
                
                // Form submit handler is already bound, no need to rebind
                
                // Set default unit type selection (per piece)
                // Find the radio button that corresponds to 'per piece'
                setTimeout(function() {
                    let defaultRadio = null;
                    $('#unitTypeRadios input[type="radio"]').each(function() {
                        const code = $(this).val();
                        const norm = UNIT_TYPE_MAP[code] || '';
                        if (norm === 'per piece' || norm.toLowerCase() === 'per piece') {
                            defaultRadio = $(this);
                            return false; // break
                        }
                    });
                    
                    if (!defaultRadio || defaultRadio.length === 0) {
                        // If 'per piece' doesn't exist, select first available
                        defaultRadio = $('#unitTypeRadios input[type="radio"]').first();
                    }
                    
                    if (defaultRadio.length > 0) {
                        defaultRadio.prop('checked', true).trigger('change');
                    }
                }, 200);
            });
            
            // View Item
            $('.view-btn').click(function() {
                $('#view-sku').text($(this).data('sku'));
                $('#view-name').text($(this).data('name'));
                $('#view-description').text($(this).data('description'));
                $('#view-reorder').text($(this).data('reorder'));
                $('#view-category').text($(this).data('category'));
                $('#view-location').text($(this).data('location'));
                
                // Get supplier name
                var supplierId = $(this).data('supplier');
                var supplierName = '';
                <?php foreach ($suppliersArr as $supplier): ?>
                    if (supplierId == <?php echo $supplier['id']; ?>) {
                        supplierName = '<?php echo $supplier['name']; ?>';
                    }
                <?php endforeach; ?>
                $('#view-supplier').text(supplierName);
                var storedUnitType = $(this).data('unit_type');
                var autoUnitType = unitUtils.getAutoUnitType($(this).data('name'), $(this).data('category'));
                $('#view-unit-type').text(storedUnitType || autoUnitType);
                $('#view-source').text($(this).data('source'));

                // Build variation dropdown and list
                var priceRaw = $(this).attr('data-variation_prices') || '';
                var stockRaw = $(this).attr('data-variation_stocks') || '';
                var priceMap = {}, stockMap = {};
                if (priceRaw) { try { priceMap = JSON.parse(priceRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (stockRaw) { try { stockMap = JSON.parse(stockRaw.replace(/&quot;/g, '"')); } catch(e){} }
                var orderVarRaw = $(this).attr('data-order_variations') || '';
                var orderVariations = [];
                if (orderVarRaw) { try { orderVariations = JSON.parse(orderVarRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (!Array.isArray(orderVariations)) { orderVariations = []; }
                orderVariations = orderVariations.filter(function(name){
                    return typeof name === 'string' && name.trim() !== '';
                });
                var reorder = parseInt($(this).data('reorder'), 10) || 0;
                var $sel = $('#view-variation-select');
                $sel.empty();
                var listHtml = '';
                var variationKeySet = new Set();
                Object.keys(priceMap).forEach(function(k){ variationKeySet.add(k); });
                Object.keys(stockMap).forEach(function(k){ variationKeySet.add(k); });
                orderVariations.forEach(function(k){ variationKeySet.add(k); });
                var orderedKeys;
                if (orderVariations.length > 0) {
                    var orderIndex = {};
                    orderVariations.forEach(function(key, idx){ orderIndex[key] = idx; });
                    orderedKeys = Array.from(variationKeySet).filter(function(key){
                        return Object.prototype.hasOwnProperty.call(orderIndex, key);
                    }).sort(function(a,b){
                        return orderIndex[a] - orderIndex[b];
                    });
                } else {
                    orderedKeys = Array.from(variationKeySet).sort(function(a,b){
                        var aLabel = formatVariationLabel(a) || '';
                        var bLabel = formatVariationLabel(b) || '';
                        return aLabel.localeCompare(bLabel);
                    });
                }
                orderedKeys.forEach(function(name){
                    if (!isCombinationVariationKey(name)) { return; }
                    var displayName = formatVariationLabel(name);
                    if (!displayName) { return; }
                    var price = parseFloat(priceMap[name] || 0);
                    var stock = parseInt((stockMap[name] || 0), 10);
                    var lowClass = stock <= reorder ? ' text-warning' : '';
                    $sel.append('<option value="'+name.replace(/"/g,'&quot;')+'" data-price="'+price.toFixed(2)+'" data-stock="'+stock+'" class="'+lowClass+'">'+displayName+' — ₱'+price.toFixed(2)+'</option>');
                    listHtml += '<span class="badge bg-light text-dark me-1'+lowClass+'">'+displayName+' — ₱'+price.toFixed(2)+' — Qty '+stock+'</span>';
                });
                $('#view-variation-list').html(listHtml || '<span class="text-muted">No variations</span>');
                // Set selected info
                var $opt = $sel.find('option').first();
                var selPrice = $opt.length ? $opt.data('price') : '0.00';
                var selStock = $opt.length ? $opt.data('stock') : '0';
                $('#view-selected-price').text(selPrice);
                $('#view-selected-stock').text(selStock);
                $sel.off('change').on('change', function(){
                    var $o = $(this).find('option:selected');
                    $('#view-selected-price').text(($o.data('price')||'0.00'));
                    $('#view-selected-stock').text(($o.data('stock')||'0'));
                });
            });
            
            // Edit Item
            $('.edit-btn').off('click').on('click', function() {
                $('#edit-id').val($(this).data('id'));
                $('#edit-sku').val($(this).data('sku'));
                $('#edit-name').val($(this).data('name'));
                $('#edit-description').val($(this).data('description'));
                $('#edit-reorder_threshold').val($(this).data('reorder'));
                $('#edit-category').val($(this).data('category'));
                // Always disable supplier editing on edit modal
                $('#edit-supplier_id')
                    .val($(this).data('supplier'))
                    .prop('disabled', true)
                    .attr('title', 'Supplier cannot be changed on edit.')
                    .trigger('change');
                $('#edit-location').val($(this).data('location'));

                // Also set unit type and variations like initial binding
                var storedUnitType = $(this).data('unit_type');
                var autoUnitType = unitUtils.getAutoUnitType($(this).data('name'), $(this).data('category'));
                var selectedUnitType = (storedUnitType || autoUnitType || 'per piece').toLowerCase();
                $('#edit-unit-type').val(selectedUnitType);
                $('#edit-auto-unit-type-hint').text(autoUnitType);
                renderUnitTypesInto('editUnitTypeRadios', true);
                try {
                    var matchCode = Object.keys(UNIT_TYPE_MAP || {}).find(function(code) {
                        var norm = (UNIT_TYPE_MAP[code] || '').toLowerCase();
                        return norm === selectedUnitType;
                    });
                    if (matchCode) {
                        var editRadio = document.getElementById('editUnitCode_' + CSS.escape(matchCode));
                        if (editRadio) {
                            editRadio.checked = true;
                            editRadio.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }
                } catch (_) {}
                // Build edit variation select options
                var priceRaw = $(this).attr('data-variation_prices') || '';
                var stockRaw = $(this).attr('data-variation_stocks') || '';
                var priceMap = {}, stockMap = {};
                if (priceRaw) { try { priceMap = JSON.parse(priceRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (stockRaw) { try { stockMap = JSON.parse(stockRaw.replace(/&quot;/g, '"')); } catch(e){} }
                var orderVarRaw = $(this).attr('data-order_variations') || '';
                var orderVariationKeys = [];
                if (orderVarRaw) { try { orderVariationKeys = JSON.parse(orderVarRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (!Array.isArray(orderVariationKeys)) { orderVariationKeys = []; }
                orderVariationKeys = orderVariationKeys.filter(function(name){
                    return typeof name === 'string' && name.trim() !== '';
                });
                var reorder = parseInt($(this).data('reorder'), 10) || 0;
                var $sel = $('#edit-variation-select');
                $sel.empty();
                var listHtml = '';
                
                // Populate variation price/stock container with editable inputs
                var $priceContainer = $('#editVariationPriceContainer');
                $priceContainer.empty();
                
                var variationKeySet = new Set();
                Object.keys(priceMap || {}).forEach(function(k){ variationKeySet.add(k); });
                Object.keys(stockMap || {}).forEach(function(k){ variationKeySet.add(k); });
                orderVariationKeys.forEach(function(k){ variationKeySet.add(k); });
                var allVariations = Array.from(variationKeySet).map(function(name){
                    return {
                        key: name,
                        display: formatVariationLabel(name) || ''
                    };
                }).filter(function(item){
                    if (!isCombinationVariationKey(item.key)) { return false; }
                    return (item.display || '').trim() !== '';
                });
                if (orderVariationKeys.length > 0) {
                    var orderIndex = {};
                    orderVariationKeys.forEach(function(key, idx){ orderIndex[key] = idx; });
                    allVariations = allVariations.filter(function(item){
                        return Object.prototype.hasOwnProperty.call(orderIndex, item.key);
                    }).sort(function(a,b){
                        var aIdx = orderIndex[a.key];
                        var bIdx = orderIndex[b.key];
                        if (aIdx !== bIdx) { return aIdx - bIdx; }
                        return a.display.localeCompare(b.display);
                    });
                } else {
                    allVariations.sort(function(a,b){ return a.display.localeCompare(b.display); });
                }
                
                allVariations.forEach(function(variation) {
                    var variationName = variation.key;
                    var price = parseFloat(priceMap[variationName] || 0);
                    var stock = parseInt((stockMap[variationName] || 0), 10);
                    var lowClass = stock <= reorder ? ' text-warning' : '';
                    
                    // Add to dropdown
                    $sel.append('<option value="'+variationName.replace(/"/g,'&quot;')+'" data-price="'+price.toFixed(2)+'" data-stock="'+stock+'" class="'+lowClass+'">'+variation.display+' — ₱'+price.toFixed(2)+'</option>');
                    listHtml += '<span class="badge bg-light text-dark me-1'+lowClass+'">'+variation.display+' — ₱'+price.toFixed(2)+' — Qty '+stock+'</span>';
                    
                    // Create editable input fields for price and stock
                    var $row = $('<div class="col-md-12 mb-2"></div>');
                    var $label = $('<label class="form-label small">'+variation.display+'</label>');
                    var $inputGroup = $('<div class="row g-2"></div>');
                    
                    // Price input (editable)
                    var $priceCol = $('<div class="col-md-6"></div>');
                    var $priceInputGroup = $('<div class="input-group input-group-sm"></div>');
                    $priceInputGroup.append('<span class="input-group-text">₱</span>');
                    var $priceInput = $('<input type="text" class="form-control var-price" inputmode="decimal" placeholder="Price" name="variation_price_vals[]">');
                    $priceInput.attr('data-key', variationName);
                    $priceInput.attr('data-variant', variationName);
                    var originalPrice = price > 0 ? price.toFixed(2) : '';
                    $priceInput.val(originalPrice);
                    $priceInput.attr('data-original-price', originalPrice);
                    $priceInput.on('input', function(){
                      $(this).removeClass('is-invalid');
                    });
                    $priceInput.on('blur', function(){
                      var v = $(this).val();
                      if (v === '') return;
                      var num = parseFloat(v);
                      if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); }
                      else { $(this).removeClass('is-invalid'); $(this).val(num.toFixed(2)); }
                    });
                    $priceInputGroup.append($priceInput);
                    var $keyHidden = $('<input type="hidden" name="variation_price_keys[]">').val(variationName);
                    $priceInputGroup.append($keyHidden);
                    $priceCol.append($priceInputGroup);
                    
                    // Stock input (editable)
                    var $stockCol = $('<div class="col-md-6"></div>');
                    var $stockInputGroup = $('<div class="input-group input-group-sm"></div>');
                    $stockInputGroup.append('<span class="input-group-text">Qty</span>');
                    var $stockInput = $('<input type="number" class="form-control var-stock" min="0" placeholder="Stock" name="variation_stock_vals[]">');
                    $stockInput.attr('data-key', variationName);
                    $stockInput.attr('data-variant', variationName);
                    var originalStock = stock > 0 ? stock : '0';
                    $stockInput.val(originalStock);
                    $stockInput.attr('data-original-stock', originalStock);
                    $stockInput.on('input blur', function(){
                      var v = $(this).val();
                      if (v === '') return;
                      var num = parseInt(v, 10);
                      if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); }
                      else { $(this).removeClass('is-invalid'); $(this).val(num); }
                    });
                    $stockInputGroup.append($stockInput);
                    var $stockKeyHidden = $('<input type="hidden" name="variation_stock_keys[]">').val(variationName);
                    $stockInputGroup.append($stockKeyHidden);
                    $stockCol.append($stockInputGroup);
                    
                    $inputGroup.append($priceCol);
                    $inputGroup.append($stockCol);
                    $row.append($label);
                    $row.append($inputGroup);
                    $priceContainer.append($row);
                });
                
                $('#edit-variation-list').html(listHtml || '<span class="text-muted">No variations</span>');
                var $opt = $sel.find('option').first();
                var selPrice = $opt.length ? $opt.data('price') : '0.00';
                var selStock = $opt.length ? $opt.data('stock') : '0';
                $('#edit-selected-price').text(selPrice);
                $('#edit-selected-stock').text(selStock);
                $sel.off('change').on('change', function(){
                    var $o = $(this).find('option:selected');
                    $('#edit-selected-price').text(($o.data('price')||'0.00'));
                    $('#edit-selected-stock').text(($o.data('stock')||'0'));
                });
            });

            // Add Product Form Submission Handler
            function handleAddProductFormSubmit(e) {
                e.preventDefault();
                e.stopPropagation();
                
                var sku = ($('#add-sku').val() || '').trim();
                var name = ($('#add-name').val() || '').trim();
                var category = ($('#add-category').val() || '').trim();
                var description = ($('#add-description').val() || '').trim();
                var location = ($('#add-location').val() || '').trim();
                var reorder = parseInt($('#add-reorder_threshold').val(), 10);
                
                // Get unit type from selected radio button or default
                var selectedRadio = $('#unitTypeRadios input[type="radio"]:checked');
                var unitType = 'per piece';
                if (selectedRadio.length > 0) {
                    var code = selectedRadio.val();
                    unitType = (typeof UNIT_TYPE_MAP !== 'undefined' && UNIT_TYPE_MAP[code]) ? UNIT_TYPE_MAP[code] : 'per piece';
                }
                $('#add-unit_type').val(unitType);
                
                // Validation
                if (!sku || !name || !category || isNaN(reorder) || reorder < 0) {
                    alert('Please fill out all required fields correctly.\n\nRequired: SKU, Product Name, Category, and Reorder Threshold (must be 0 or greater).');
                    return false;
                }
                
                if (!unitType || unitType === '') {
                    alert('Please select a unit type.');
                    return false;
                }
                
                // Check CSRF token
                if (typeof CSRF_TOKEN === 'undefined' || !CSRF_TOKEN) {
                    alert('Security token missing. Please refresh the page and try again.');
                    return false;
                }
                
                // Collect variations from dropdown selects
                var variations = [];
                var variationPrices = {};
                var variationStocks = {};
                var selectedAttrs = {};
                
                // Get selected variation attributes from checkbox dropdowns
                $('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]:checked').each(function() {
                    var name = $(this).attr('name');
                    var m = name.match(/^variation_attrs\[(.+)\]\[\]$/);
                    if (m) {
                        var attr = m[1];
                        var val = $(this).val();
                        // Only include if a value is selected
                        if (val && val !== '') {
                            if (!selectedAttrs[attr]) {
                                selectedAttrs[attr] = [];
                            }
                            selectedAttrs[attr].push(val);
                        }
                    }
                });
                
                // Build variation keys (combinations) and map stocks/prices
                var attrNames = Object.keys(selectedAttrs);
                if (attrNames.length > 0) {
                    // Generate all combinations
                    function generateCombinations(attrs, current = [], index = 0) {
                        if (index === attrs.length) {
                            if (current.length > 0) {
                                variations.push(current.join('|'));
                            }
                            return;
                        }
                        var attr = attrs[index];
                        var values = selectedAttrs[attr];
                        if (values.length === 0) {
                            generateCombinations(attrs, current, index + 1);
                        } else {
                            values.forEach(function(val) {
                                generateCombinations(attrs, [...current, attr + ':' + val], index + 1);
                            });
                        }
                    }
                    generateCombinations(attrNames);
                }
                
                // Check if variations are selected
                var hasVariations = variations.length > 0;
                
                // Get overall price and stock for all variations
                var overallPrice = parseFloat($('#add-overall-variation-price').val() || '0');
                var overallStock = parseInt($('#add-overall-variation-stock').val() || '0', 10);
                
                // Validate overall price and stock if variations are selected
                if (hasVariations) {
                    if (isNaN(overallPrice) || overallPrice < 0) {
                        alert('Please enter a valid overall variation price.');
                        $('#add-overall-variation-price').focus();
                        return false;
                    }
                    if (isNaN(overallStock) || overallStock < 0) {
                        alert('Please enter a valid overall variation stock.');
                        $('#add-overall-variation-stock').focus();
                        return false;
                    }
                    
                    // Apply overall price and stock to all variations
                    variations.forEach(function(variation) {
                        variationPrices[variation] = overallPrice;
                        variationStocks[variation] = overallStock;
                    });
                }
                
                // Build form data
                var form = new FormData();
                form.append('action', 'add');
                form.append('csrf_token', CSRF_TOKEN);
                form.append('sku', sku);
                form.append('name', name);
                form.append('category', category);
                form.append('description', description);
                form.append('location', location);
                form.append('reorder_threshold', reorder);
                form.append('unit_type', unitType);
                form.append('quantity', '0');
                form.append('unit_price', '0');
                
                // Automatically track variations if any are selected
                if (variations.length > 0) {
                    form.append('track_variations', '1');
                    variations.forEach(function(v) {
                        form.append('variations[]', v);
                        // Send price for this variation if available
                        if (variationPrices[v] !== undefined) {
                            form.append('variation_price_keys[]', v);
                            form.append('variation_price_vals[]', variationPrices[v]);
                        }
                        // Send stock for this variation if available
                        if (variationStocks[v] !== undefined) {
                            form.append('variation_stock_keys[]', v);
                            form.append('variation_stock_vals[]', variationStocks[v]);
                        }
                    });
                }
                
                // Show loading state
                var $submitBtn = $('#addInventoryForm button[type="submit"]');
                var originalBtnText = $submitBtn.html();
                $submitBtn.prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Adding...');
                
                // Submit form using jQuery AJAX for better compatibility
                $.ajax({
                    url: window.location.href,
                    method: 'POST',
                    data: form,
                    processData: false,
                    contentType: false,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    success: function(response) {
                        $submitBtn.prop('disabled', false).html(originalBtnText);
                        
                        try {
                            var json = typeof response === 'string' ? JSON.parse(response) : response;
                            if (json && json.success) {
                                // Close modal first
                                var modalEl = document.getElementById('addInventoryModal');
                                if (modalEl) {
                                    var modal = bootstrap.Modal.getInstance(modalEl);
                                    if (modal) {
                                        modal.hide();
                                    }
                                }
                                
                                // Show success message briefly, then reload
                                alert('Product added successfully! The page will refresh to show the new product.');
                                
                                // Force a hard reload to ensure new product appears
                                // Add cache buster to prevent browser caching
                                // Use replace to avoid adding to browser history
                                setTimeout(function() {
                                    window.location.replace(window.location.pathname + '?added=' + (json.id || Date.now()) + '&_t=' + Date.now());
                                }, 500);
                            } else {
                                alert(json?.message || json?.error || 'Failed to add product.');
                            }
                        } catch(e) {
                            console.error('Error parsing response:', e);
                            // If not JSON, might be HTML redirect or success
                            var modalEl = document.getElementById('addInventoryModal');
                            if (modalEl) {
                                var modal = bootstrap.Modal.getInstance(modalEl);
                                if (modal) {
                                    modal.hide();
                                }
                            }
                            // Assume success if we get here - force reload
                            alert('Product added successfully! The page will refresh.');
                            setTimeout(function() {
                                window.location.replace(window.location.pathname + '?added=' + Date.now() + '&_t=' + Date.now());
                            }, 500);
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('AJAX error:', xhr, status, error);
                        $submitBtn.prop('disabled', false).html(originalBtnText);
                        
                        var errorMsg = 'Error adding product: ';
                        try {
                            if (xhr.responseText) {
                                var json = typeof xhr.responseText === 'string' ? JSON.parse(xhr.responseText) : xhr.responseJSON;
                                errorMsg += (json?.message || json?.error || error || 'Unknown error');
                            } else {
                                errorMsg += (error || 'Network error. Please check your connection.');
                            }
                        } catch(e) {
                            errorMsg += (error || 'Unknown error. Status: ' + xhr.status);
                        }
                        alert(errorMsg);
                    }
                });
                
                return false;
            }
            
            // Bind form submit handler
            $(document).ready(function() {
                $('#addInventoryForm').off('submit').on('submit', handleAddProductFormSubmit);
                
                // Also bind click handler to submit button as fallback
                $('#addProductSubmitBtn').off('click').on('click', function(e) {
                    e.preventDefault();
                    $('#addInventoryForm').submit();
                });
            });
            
            // Re-bind when modal is shown (in case form was recreated)
            $('#addInventoryModal').on('shown.bs.modal', function() {
                $('#addInventoryForm').off('submit').on('submit', handleAddProductFormSubmit);
                
                // Re-bind button click handler
                $('#addProductSubmitBtn').off('click').on('click', function(e) {
                    e.preventDefault();
                    $('#addInventoryForm').submit();
                });
            });

            $('#edit-name, #edit-category').on('input change', function(){
                var autoUnitType = unitUtils.getAutoUnitType($('#edit-name').val(), $('#edit-category').val());
                $('#edit-auto-unit-type-hint').text(autoUnitType);
                var show = $('#edit-track_variations').is(':checked') || unitUtils.isNails($('#edit-name').val(), $('#edit-category').val());
                $('#edit-variations-container').toggle(show);
                if (!show) {
                    $('#edit-variations-container input[type=checkbox]').prop('checked', false);
                }
            });

            $('#edit-track_variations').on('change', function(){
                var show = $(this).is(':checked') || unitUtils.isNails($('#edit-name').val(), $('#edit-category').val());
                $('#edit-variations-container').toggle(show);
                if (!show) {
                    $('#edit-variations-container input[type=checkbox]').prop('checked', false);
                }
            });

            $('#editInventoryForm').on('submit', function(e){
                e.preventDefault();
                var id = parseInt($('#edit-id').val(), 10) || 0;
                var name = ($('#edit-name').val() || '').trim();
                var sku = ($('#edit-sku').val() || '').trim();
                var category = ($('#edit-category').val() || '').trim();
                var description = ($('#edit-description').val() || '').trim();
                var loc = ($('#edit-location').val() || '').trim();
                var reorder = parseInt($('#edit-reorder_threshold').val(), 10);
                if (!id || !name || !sku || isNaN(reorder) || reorder < 0) {
                    alert('Please fill out required fields correctly.');
                    return;
                }
                var form = new FormData();
                form.append('action', 'update_inventory');
                form.append('ajax', '1');
                form.append('csrf_token', CSRF_TOKEN);
                form.append('id', id);
                form.append('sku', sku);
                form.append('name', name);
                form.append('category', category);
                form.append('description', description);
                form.append('location', loc);
                form.append('reorder_threshold', reorder);
                fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                  .then(r => r.json())
                  .then(data => {
                    if (data && data.success) {
                        try { bootstrap.Modal.getOrCreateInstance(document.getElementById('editInventoryModal')).hide(); } catch(_) {}
                        try {
                          var payload = {
                            id: id,
                            sku: sku,
                            name: name,
                            category: category,
                            description: description,
                            location: loc,
                            reorder_threshold: reorder,
                            ts: Date.now()
                          };
                          localStorage.setItem('admin_inventory_update', JSON.stringify(payload));
                          localStorage.setItem('inventory_last_update', String(payload.ts));
                        } catch(_) {}
                        try { refreshInventoryTable(); } catch(_) {}
                    } else {
                        alert(data?.message || 'Update failed.');
                    }
                  })
                  .catch(err => { alert('Network error: ' + err); });
            });

            // Delete Item - Enhanced validation
            // Restore archived item
            $(document).on('click', '.restore-btn', function() {
                const itemId = $(this).data('id');
                const itemName = $(this).data('name');
                
                if (!confirm(`Are you sure you want to restore "${itemName}"? It will become active again.`)) {
                    return;
                }
                
                const form = $('<form method="POST"></form>');
                form.append($('<input>').attr({type: 'hidden', name: 'action', value: 'restore'}));
                form.append($('<input>').attr({type: 'hidden', name: 'id', value: itemId}));
                form.append($('<input>').attr({type: 'hidden', name: 'name', value: itemName}));
                form.append($('<input>').attr({type: 'hidden', name: 'csrf_token', value: '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>'}));
                
                $('body').append(form);
                form.submit();
            });
            
            // Permanently delete archived item
            $(document).on('click', '.purge-btn', function() {
                const itemId = $(this).data('id');
                const itemName = $(this).data('name');
                
                if (!confirm(`Permanently delete "${itemName}"? This will remove all related data and cannot be undone.`)) {
                    return;
                }
                
                const form = $('<form method="POST"></form>');
                form.append($('<input>').attr({type: 'hidden', name: 'action', value: 'purge'}));
                form.append($('<input>').attr({type: 'hidden', name: 'id', value: itemId}));
                form.append($('<input>').attr({type: 'hidden', name: 'name', value: itemName}));
                form.append($('<input>').attr({type: 'hidden', name: 'csrf_token', value: '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>'}));
                
                $('body').append(form);
                form.submit();
            });
            
            // Delete button functionality removed as per requirements
            
            // Real-time inventory refresh
            function refreshInventoryTable() {
                // Add timestamp to prevent caching
                var cacheBuster = '?_=' + new Date().getTime();
                $.ajax({
                    url: 'ajax/refresh_inventory.php' + cacheBuster,
                    type: 'GET',
                    dataType: 'json',
                    cache: false,
                    success: function(response) {
                        if (response.success) {
                            // Clear existing table data
                            var table = $('#inventoryTable').DataTable();
                            table.clear();
                            
                            // Add new data
                            response.data.forEach(function(item) {
                                var rowClass = '';
                                var unitBadge = '<span class="badge bg-secondary">' + ( (item.unit_type ? (item.unit_type.charAt(0).toUpperCase() + item.unit_type.slice(1)) : 'Per piece').replace(/\b(\w)/g, function(m){return m.toUpperCase();}) ) + '</span>';
                                var variationsDisplay = '';
                                var orderVarList = Array.isArray(item.order_variations) ? item.order_variations : [];
                                var vp = item.variation_prices ? JSON.stringify(item.variation_prices).replace(/\"/g, '&quot;') : '';
                                // Ensure we get the latest stock values from variation_stocks
                                var vs = item.variation_stocks ? JSON.stringify(item.variation_stocks).replace(/\"/g, '&quot;') : '{}';
                                var variationKeySet = new Set();
                                if (item.variation_prices) {
                                    Object.keys(item.variation_prices).forEach(function(k) { variationKeySet.add(k); });
                                }
                                if (item.variation_stocks) {
                                    Object.keys(item.variation_stocks).forEach(function(k) { variationKeySet.add(k); });
                                }
                                orderVarList.forEach(function(k){ variationKeySet.add(k); });
                                
                                if (variationKeySet.size > 0) {
                                    var reorder = parseInt(item.reorder_threshold, 10) || 0;
                                    var variationKeysOrdered;
                                    if (orderVarList.length > 0) {
                                        var orderIndex = {};
                                        orderVarList.forEach(function(key, idx){ orderIndex[key] = idx; });
                                        variationKeysOrdered = Array.from(variationKeySet).filter(function(key){
                                            return Object.prototype.hasOwnProperty.call(orderIndex, key);
                                        }).sort(function(a,b){
                                            return orderIndex[a] - orderIndex[b];
                                        });
                                    } else {
                                        variationKeysOrdered = Array.from(variationKeySet).sort(function(a,b){
                                            var aLabel = formatVariationLabel(a) || '';
                                            var bLabel = formatVariationLabel(b) || '';
                                            return aLabel.localeCompare(bLabel);
                                        });
                                    }
                                    var varList = variationKeysOrdered.map(function(name){
                                        return {
                                            key: name,
                                            display: formatVariationLabel(name) || ''
                                        };
                                    }).filter(function(v){
                                        if (!isCombinationVariationKey(v.key)) { return false; }
                                        return (v.display || '').trim() !== '';
                                    });
                                    variationsDisplay = '<select class="form-select form-select-sm variation-select" aria-label="Select variation">';
                                    varList.forEach(function(v){
                                        var price = parseFloat((item.variation_prices && item.variation_prices[v.key]) || 0);
                                        var stock = parseInt((item.variation_stocks && item.variation_stocks[v.key]) || 0, 10);
                                        var lowClass = stock <= reorder ? ' text-warning' : '';
                                        var stockClass = stock > 0 ? 'text-success fw-bold' : 'text-danger';
                                        variationsDisplay += '<option value="'+v.key.replace(/\"/g,'&quot;')+'" data-price="'+price.toFixed(2)+'" data-stock="'+stock+'" class="'+lowClass+' '+stockClass+'">'+v.display+'</option>';
                                    });
                                    variationsDisplay += '</select>';
                                }
                                var vt = item.unit_type ? item.unit_type : 'per piece';
                                var avail = 0;
                                if (typeof item.available_total !== 'undefined' && item.available_total !== null) {
                                  avail = parseInt(item.available_total, 10) || 0;
                                } else {
                                  try {
                                    if (item.variation_stocks) {
                                      Object.keys(item.variation_stocks).forEach(function(k){ var v = parseInt(item.variation_stocks[k],10); if(!isNaN(v)) avail += v; });
                                    }
                                  } catch(_) {}
                                  if (avail <= 0) {
                                    var baseQty = parseInt(item.quantity, 10) || 0;
                                    var hasVarStocks = item.variation_stocks && Object.keys(item.variation_stocks).length > 0;
                                    if (!hasVarStocks && baseQty > 0) { avail = baseQty; }
                                  }
                                }
                                var reorder = parseInt(item.reorder_threshold, 10) || 0;
                                var badgeClass = (avail <= 0) ? 'bg-danger' : ((avail <= reorder) ? 'bg-warning' : 'bg-success');
                                var badgeText = (avail <= 0) ? 'Out of stock' : ((avail <= reorder) ? ('Low: ' + avail + ' left') : (avail + ' in stock'));
                                var availBadge = '<span class="badge ' + badgeClass + '" data-order="' + avail + '">' + badgeText + '</span>';

                                var orderVarAttr = JSON.stringify(orderVarList || []).replace(/\"/g, '&quot;');
                                var sourceType = item.source_type || 'Admin Created';
                                var sourceClass = sourceType === 'Admin Created' ? 'bg-primary' : 'bg-success';
                                var sourceBadge = '<span class="badge ' + sourceClass + '">' + sourceType + '</span>';
                                var actionsHtml = '<button type="button" class="btn btn-sm btn-info view-btn" data-id="' + item.id + '" data-sku="' + item.sku + '" data-name="' + item.name + '" data-description="' + (item.description || '') + '" data-reorder="' + item.reorder_threshold + '" data-supplier="' + (item.supplier_id || '') + '" data-category="' + item.category + '" data-location="' + item.location + '" data-source="' + sourceType + '" data-unit_type="' + vt + '" data-variation_prices="' + vp + '" data-variation_stocks="' + vs + '" data-order_variations="' + orderVarAttr + '" data-bs-toggle="modal" data-bs-target="#viewInventoryModal"><i class="bi bi-eye"></i></button> ' +
                                                  '<button type="button" class="btn btn-sm btn-warning edit-btn" data-id="' + item.id + '" data-sku="' + item.sku + '" data-name="' + item.name + '" data-description="' + (item.description || '') + '" data-reorder="' + item.reorder_threshold + '" data-supplier="' + (item.supplier_id || '') + '" data-category="' + item.category + '" data-location="' + item.location + '" data-source="' + sourceType + '" data-unit_type="' + vt + '" data-variation_prices="' + vp + '" data-variation_stocks="' + vs + '" data-order_variations="' + orderVarAttr + '" data-bs-toggle="modal" data-bs-target="#editInventoryModal"><i class="bi bi-pencil"></i></button> ' +
                                                  '<button type="button" class="btn btn-sm btn-danger delete-btn" title="Delete" data-id="' + item.id + '" data-name="' + item.name + '"><i class="bi bi-trash"></i></button>';

                                var row = [
                                    '<input type="checkbox" class="inv-select" value="'+item.id+'">',
                                    item.sku,
                                    item.name,
                                    item.category,
                                    availBadge,
                                    item.reorder_threshold,
                                    unitBadge,
                                    variationsDisplay || '—',
                                    item.supplier_name || '',
                                    item.location || '',
                                    sourceBadge,
                                    actionsHtml
                                ];
                                var addedRow = table.row.add(row).draw(false);
                                if (rowClass) {
                                    $(addedRow.node()).addClass(rowClass);
                                }
                                
                            });
                            
                            // Re-bind event handlers
                            bindEventHandlers();
                        }
                    },
                    error: function() {
                        // Error refreshing inventory data
                    }
                });
            }

            // Function to bind event handlers to dynamically added elements
            function bindEventHandlers() {
                // Row-level view button
                $('.view-btn').off('click').on('click', function() {
                    $('#view-sku').text($(this).data('sku'));
                    $('#view-name').text($(this).data('name'));
                    $('#view-description').text($(this).data('description'));
                    $('#view-reorder').text($(this).data('reorder'));
                    $('#view-category').text($(this).data('category'));
                    $('#view-location').text($(this).data('location'));
                    
                    var supplierId = $(this).data('supplier');
                    var supplierName = '';
                    <?php foreach ($suppliersArr as $supplier): ?>
                        if (supplierId == <?php echo $supplier['id']; ?>) {
                            supplierName = '<?php echo $supplier['name']; ?>';
                        }
                    <?php endforeach; ?>
                    $('#view-supplier').text(supplierName);

                    var priceRaw = $(this).attr('data-variation_prices') || '';
                    var stockRaw = $(this).attr('data-variation_stocks') || '';
                    var priceMap = {}, stockMap = {};
                    if (priceRaw) { try { priceMap = JSON.parse(priceRaw.replace(/&quot;/g, '"')); } catch(e){} }
                    if (stockRaw) { try { stockMap = JSON.parse(stockRaw.replace(/&quot;/g, '"')); } catch(e){} }
                    var orderVarRaw = $(this).attr('data-order_variations') || '';
                    var orderVariations = [];
                    if (orderVarRaw) { try { orderVariations = JSON.parse(orderVarRaw.replace(/&quot;/g, '"')); } catch(e){} }
                    if (!Array.isArray(orderVariations)) { orderVariations = []; }
                    orderVariations = orderVariations.filter(function(name){
                        return typeof name === 'string' && name.trim() !== '';
                    });
                    var reorder = parseInt($(this).data('reorder'), 10) || 0;
                    var $sel = $('#view-variation-select');
                    $sel.empty();
                    var listHtml = '';
                    var variationKeySet = new Set();
                    Object.keys(priceMap).forEach(function(k){ variationKeySet.add(k); });
                    Object.keys(stockMap).forEach(function(k){ variationKeySet.add(k); });
                    orderVariations.forEach(function(k){ variationKeySet.add(k); });
                    var orderedKeys;
                    if (orderVariations.length > 0) {
                        var orderIndex = {};
                        orderVariations.forEach(function(key, idx){ orderIndex[key] = idx; });
                        orderedKeys = Array.from(variationKeySet).filter(function(key){
                            return Object.prototype.hasOwnProperty.call(orderIndex, key);
                        }).sort(function(a,b){
                            return orderIndex[a] - orderIndex[b];
                        });
                    } else {
                        orderedKeys = Array.from(variationKeySet).sort(function(a,b){
                            var aLabel = formatVariationLabel(a) || '';
                            var bLabel = formatVariationLabel(b) || '';
                            return aLabel.localeCompare(bLabel);
                        });
                    }
                    orderedKeys.forEach(function(name){
                        if (!isCombinationVariationKey(name)) { return; }
                        var displayName = formatVariationLabel(name);
                        if (!displayName) { return; }
                        var price = parseFloat(priceMap[name] || 0);
                        var stock = parseInt((stockMap[name] || 0), 10);
                        var lowClass = stock <= reorder ? ' text-warning' : '';
                        $sel.append('<option value="'+name.replace(/"/g,'&quot;')+'" data-price="'+price.toFixed(2)+'" data-stock="'+stock+'" class="'+lowClass+'">'+displayName+' — ₱'+price.toFixed(2)+'</option>');
                        listHtml += '<span class="badge bg-light text-dark me-1'+lowClass+'">'+displayName+' — ₱'+price.toFixed(2)+' — Qty '+stock+'</span>';
                    });
                    $('#view-variation-list').html(listHtml || '<span class="text-muted">No variations</span>');
                    var $opt = $sel.find('option').first();
                    var selPrice = $opt.length ? $opt.data('price') : '0.00';
                    var selStock = $opt.length ? $opt.data('stock') : '0';
                    $('#view-selected-price').text(selPrice);
                    $('#view-selected-stock').text(selStock);
                    $sel.off('change').on('change', function(){
                        var $o = $(this).find('option:selected');
                        $('#view-selected-price').text(($o.data('price')||'0.00'));
                        $('#view-selected-stock').text(($o.data('stock')||'0'));
                    });
                });

                // Row-level edit button
                $('.edit-btn').off('click').on('click', function() {
                    $('#edit-id').val($(this).data('id'));
                    $('#edit-sku').val($(this).data('sku'));
                    $('#edit-name').val($(this).data('name'));
                    $('#edit-description').val($(this).data('description'));
                    $('#edit-reorder_threshold').val($(this).data('reorder'));
                    $('#edit-category').val($(this).data('category'));
                    // Always disable supplier editing on edit modal
                    $('#edit-supplier_id')
                        .val($(this).data('supplier'))
                        .prop('disabled', true)
                        .attr('title', 'Supplier cannot be changed on edit.')
                        .trigger('change');
                    $('#edit-location').val($(this).data('location'));

                    // Also set unit type and variations like initial binding
                    var storedUnitType = $(this).data('unit_type');
                    var autoUnitType = unitUtils.getAutoUnitType($(this).data('name'), $(this).data('category'));
                    var selectedUnitType = (storedUnitType || autoUnitType || 'per piece').toLowerCase();
                    $('#edit-unit-type').val(selectedUnitType);
                    $('#edit-auto-unit-type-hint').text(autoUnitType);

                var priceRaw = $(this).attr('data-variation_prices') || '';
                var stockRaw = $(this).attr('data-variation_stocks') || '';
                var priceMap = {}, stockMap = {};
                if (priceRaw) { try { priceMap = JSON.parse(priceRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (stockRaw) { try { stockMap = JSON.parse(stockRaw.replace(/&quot;/g, '"')); } catch(e){} }
                var orderVarRaw = $(this).attr('data-order_variations') || '';
                var orderVariationKeys = [];
                if (orderVarRaw) { try { orderVariationKeys = JSON.parse(orderVarRaw.replace(/&quot;/g, '"')); } catch(e){} }
                if (!Array.isArray(orderVariationKeys)) { orderVariationKeys = []; }
                orderVariationKeys = orderVariationKeys.filter(function(name){
                    return typeof name === 'string' && name.trim() !== '';
                });
                var reorder = parseInt($(this).data('reorder'), 10) || 0;
                var $sel = $('#edit-variation-select');
                $sel.empty();
                var listHtml = '';
                
                var $priceContainer = $('#editVariationPriceContainer');
                $priceContainer.empty();
                
                var variationKeySet = new Set();
                Object.keys(priceMap || {}).forEach(function(k){ variationKeySet.add(k); });
                Object.keys(stockMap || {}).forEach(function(k){ variationKeySet.add(k); });
                orderVariationKeys.forEach(function(k){ variationKeySet.add(k); });
                var allVariations = Array.from(variationKeySet).map(function(name){
                    return {
                        key: name,
                        display: formatVariationLabel(name) || ''
                    };
                }).filter(function(item){
                    if (!isCombinationVariationKey(item.key)) { return false; }
                    return (item.display || '').trim() !== '';
                });
                if (orderVariationKeys.length > 0) {
                    var orderIndex = {};
                    orderVariationKeys.forEach(function(key, idx){ orderIndex[key] = idx; });
                    allVariations = allVariations.filter(function(item){
                        return Object.prototype.hasOwnProperty.call(orderIndex, item.key);
                    }).sort(function(a,b){
                        var aIdx = orderIndex[a.key];
                        var bIdx = orderIndex[b.key];
                        if (aIdx !== bIdx) { return aIdx - bIdx; }
                        return a.display.localeCompare(b.display);
                    });
                } else {
                    allVariations.sort(function(a,b){ return a.display.localeCompare(b.display); });
                }

                allVariations.forEach(function(variation) {
                    var variationName = variation.key;
                    var price = parseFloat(priceMap[variationName] || 0);
                    var stock = parseInt((stockMap[variationName] || 0), 10);
                    var lowClass = stock <= reorder ? ' text-warning' : '';
                    
                    $sel.append('<option value="'+variationName.replace(/"/g,'&quot;')+'" data-price="'+price.toFixed(2)+'" data-stock="'+stock+'" class="'+lowClass+'">'+variation.display+' — ₱'+price.toFixed(2)+'</option>');
                    listHtml += '<span class="badge bg-light text-dark me-1'+lowClass+'">'+variation.display+' — ₱'+price.toFixed(2)+' — Qty '+stock+'</span>';
                    
                    var $row = $('<div class="col-md-12 mb-2"></div>');
                    var $label = $('<label class="form-label small">'+variation.display+'</label>');
                    var $inputGroup = $('<div class="row g-2"></div>');
                        
                        var $priceCol = $('<div class="col-md-6"></div>');
                        var $priceInputGroup = $('<div class="input-group input-group-sm"></div>');
                        $priceInputGroup.append('<span class="input-group-text">₱</span>');
                        var $priceInput = $('<input type="text" class="form-control var-price" inputmode="decimal" placeholder="Price" name="variation_price_vals[]">');
                        $priceInput.attr('data-key', variationName);
                        $priceInput.attr('data-variant', variationName);
                        var originalPrice = price > 0 ? price.toFixed(2) : '';
                        $priceInput.val(originalPrice);
                        $priceInput.attr('data-original-price', originalPrice);
                        $priceInput.on('input', function(){
                          $(this).removeClass('is-invalid');
                        });
                        $priceInput.on('blur', function(){
                          var v = $(this).val();
                          if (v === '') return;
                          var num = parseFloat(v);
                          if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); }
                          else { $(this).removeClass('is-invalid'); $(this).val(num.toFixed(2)); }
                        });
                        $priceInputGroup.append($priceInput);
                        var $keyHidden = $('<input type="hidden" name="variation_price_keys[]">').val(variationName);
                        $priceInputGroup.append($keyHidden);
                        $priceCol.append($priceInputGroup);
                        
                        var $stockCol = $('<div class="col-md-6"></div>');
                        var $stockInputGroup = $('<div class="input-group input-group-sm"></div>');
                        $stockInputGroup.append('<span class="input-group-text">Qty</span>');
                        var $stockInput = $('<input type="number" class="form-control var-stock" min="0" placeholder="Stock" name="variation_stock_vals[]">');
                        $stockInput.attr('data-key', variationName);
                        $stockInput.attr('data-variant', variationName);
                        var originalStock = stock > 0 ? stock : '0';
                        $stockInput.val(originalStock);
                        $stockInput.attr('data-original-stock', originalStock);
                        $stockInput.on('input blur', function(){
                          var v = $(this).val();
                          if (v === '') return;
                          var num = parseInt(v, 10);
                          if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); }
                          else { $(this).removeClass('is-invalid'); $(this).val(num); }
                        });
                        $stockInputGroup.append($stockInput);
                        var $stockKeyHidden = $('<input type="hidden" name="variation_stock_keys[]">').val(variationName);
                        $stockInputGroup.append($stockKeyHidden);
                        $stockCol.append($stockInputGroup);
                        
                        $inputGroup.append($priceCol);
                        $inputGroup.append($stockCol);
                        $row.append($label);
                        $row.append($inputGroup);
                        $priceContainer.append($row);
                    });
                    
                    $('#edit-variation-list').html(listHtml || '<span class="text-muted">No variations</span>');
                    var $opt = $sel.find('option').first();
                    var selPrice = $opt.length ? $opt.data('price') : '0.00';
                    var selStock = $opt.length ? $opt.data('stock') : '0';
                    $('#edit-selected-price').text(selPrice);
                    $('#edit-selected-stock').text(selStock);
                    $sel.off('change').on('change', function(){
                        var $o = $(this).find('option:selected');
                        $('#edit-selected-price').text(($o.data('price')||'0.00'));
                        $('#edit-selected-stock').text(($o.data('stock')||'0'));
                    });
                });

                $('#saveVariationPricesBtn').off('click').on('click', function(){
                  var id = parseInt($('#edit-id').val(), 10) || 0;
                  if (!id) { alert('Invalid product.'); return; }
                  // Validate price inputs
                  var invalid = false;
                  $('#editVariationPriceContainer input.var-price').each(function(){
                    var v = $(this).val();
                    if (v !== '') {
                      var num = parseFloat(v);
                      if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); invalid = true; }
                    }
                  });
                  // Validate stock inputs
                  $('#editVariationPriceContainer input.var-stock').each(function(){
                    var v = $(this).val();
                    if (v !== '' && v !== null) {
                      var num = parseInt(v, 10);
                      if (isNaN(num) || num < 0) { $(this).addClass('is-invalid'); invalid = true; }
                    }
                  });
                  if (invalid) { alert('Please fix invalid price or stock values.'); return; }
                  if (!confirm('Save price and stock changes?')) return;
                  var form = new FormData(document.getElementById('editInventoryForm'));
                  form.set('action', 'update_inventory');
                  form.set('ajax', '1');
                  form.set('csrf_token', CSRF_TOKEN);
                  fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(r => r.json())
                    .then(data => {
                      if (data && data.success) {
                        try { bootstrap.Modal.getOrCreateInstance(document.getElementById('editInventoryModal')).hide(); } catch(_) {}
                        try {
                          var payload = { id: id, ts: Date.now(), variation_prices: {}, variation_stocks: {} };
                          $('#editVariationPriceContainer input.var-price').each(function(){
                            var key = $(this).attr('data-key');
                            var val = $(this).val();
                            if (key && val !== '') { payload.variation_prices[key] = parseFloat(val); }
                          });
                          $('#editVariationPriceContainer input.var-stock').each(function(){
                            var key = $(this).attr('data-key');
                            var val = $(this).val();
                            if (key && val !== '' && val !== null) { payload.variation_stocks[key] = parseInt(val, 10); }
                          });
                          localStorage.setItem('inventory_price_update', JSON.stringify(payload));
                          localStorage.setItem('inventory_stock_update', JSON.stringify(payload));
                          localStorage.setItem('inventory_last_update', String(payload.ts));
                        } catch(_) {}
                        try { refreshInventoryTable(); } catch(_) {}
                        alert('Prices and stock updated successfully.');
                      } else {
                        alert(data?.message || 'Update failed.');
                      }
                    })
                    .catch(err => { alert('Network error: ' + err); });
                });

                $('#cancelVariationPricesBtn').off('click').on('click', function(){
                  // Reset inputs to original values
                  $('#editVariationPriceContainer input.var-price').each(function(){
                    var orig = $(this).attr('data-original-price') || $(this).val();
                    $(this).val(orig).removeClass('is-invalid');
                  });
                  $('#editVariationPriceContainer input.var-stock').each(function(){
                    var orig = $(this).attr('data-original-stock') || $(this).val();
                    $(this).val(orig).removeClass('is-invalid');
                  });
                });
                // Row-level single delete button
                $('.delete-btn').off('click').on('click', function(e){
                    var id = $(this).data('id');
                    var name = $(this).data('name') || '';
                    var force = '1';
                    var msg = 'Delete this item and related records?';
                    if (!confirm(msg)) return;
                    var form = new FormData();
                    form.append('action','delete');
                    form.append('id', String(id));
                    form.append('name', name);
                    form.append('force_delete', force);
                    form.append('csrf_token', CSRF_TOKEN);
                    fetch('', { method: 'POST', body: form, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(function(){ try { refreshInventoryTable(); } catch(_){} })
                        .catch(function(){});
                });

                // Header "select all" checkbox
                $('#selectAllInventory').off('change').on('change', function() {
                    var checked = $(this).is(':checked');
                    $('.inv-select').prop('checked', checked);
                });

                // Bulk delete button
                $('#bulkDeleteBtn').off('click').on('click', function() {
                    var ids = $('.inv-select:checked').map(function(){ return $(this).val(); }).get();
                    if (!ids.length) {
                        alert('Please select at least one product to delete.');
                        return;
                    }
                    if (!confirm('Delete ' + ids.length + ' selected item(s)? This may also remove related orders and sales history.')) {
                        return;
                    }
                    // Perform sequential AJAX deletes using existing delete action
                    (async function runBulkDelete() {
                        for (const id of ids) {
                            try {
                                var form = new FormData();
                                form.append('action','delete');
                                form.append('id', String(id));
                                form.append('name','');
                                form.append('force_delete','1');
                                form.append('csrf_token', CSRF_TOKEN);
                                await fetch('', {
                                    method: 'POST',
                                    body: form,
                                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                                });
                            } catch (e) {
                                console.error('Bulk delete error for id '+id, e);
                            }
                        }
                        try { refreshInventoryTable(); } catch(_) {}
                    })();
                });

                
            }

            // Save Variation Prices & Stock functionality removed as per requirements

            // Refresh inventory every 30 seconds
            // Initial refresh to ensure UI reflects latest variants
            refreshInventoryTable();
            // Refresh after closing edit modal
            $('#editInventoryModal').on('hidden.bs.modal', function(){
                refreshInventoryTable();
            });
            
            setInterval(refreshInventoryTable, 30000);
            
            // Also refresh when page becomes visible (user switches back to tab)
            document.addEventListener('visibilitychange', function() {
                if (!document.hidden) {
                    refreshInventoryTable();
                }
            });
        });
</script>
<script src="../js/unit_types.js"></script>
<script src="../js/form_state.js"></script>
<script src="../js/add_form_validation.js"></script>
<script>
// Initialize dynamic unit type lists and inline add controls
document.addEventListener('DOMContentLoaded', function(){
  try {
    // Add modal unit type select (if present) and Edit modal select
    UnitTypes.populateSelects(['#unit_type', '#edit-unit-type']);
    // Persist form fields for Edit modal across refresh
    FormState.initForSelectors([
      { form: '#editInventoryModal form', key: 'admin_edit_inventory_v1' }
    ]);
  } catch(e) { console.warn('UnitTypes init error', e); }
});
</script>
</body>
</html>
    