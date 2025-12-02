<?php
/**
 * Supplier Products Management Page
 * Handles product catalog CRUD operations for suppliers with variation support
 */
require_once '../config/session.php';

$currentLoginToken = getCurrentLoginToken();

// CSRF token setup
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Authentication check - supports both namespaced and legacy sessions
$hasSupplierSession = isset($_SESSION['supplier']) && !empty($_SESSION['supplier']);
$hasLegacySession = isset($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'supplier';

if (!$hasSupplierSession && !$hasLegacySession) {
    header("Location: login.php");
    exit();
}

$supplier_id_raw = $_SESSION['supplier']['user_id'] ?? $_SESSION['user_id'] ?? null;

if (!$supplier_id_raw || $supplier_id_raw <= 0) {
    header("Location: login.php");
    exit();
}

// Database and model includes
require_once '../config/database.php';
require_once '../models/supplier_catalog.php';
require_once '../models/supplier.php';
require_once '../models/supplier_product_variation.php';
require_once '../lib/unit_variations.php';
require_once '../lib/deletion_service.php';

// Database connection
try {
    $db = (new Database())->getConnection();
    $db->query("SELECT 1");
    $pdo = $db; // For sidebar compatibility (orders badge count)
} catch (PDOException $e) {
    die("Database connection failed: " . htmlspecialchars($e->getMessage()));
}

// Ensure upload directory exists and images table is available (requires DB connection)
try {
    $uploadBase = __DIR__ . '/../uploads/suppliers';
    if (!is_dir($uploadBase)) { @mkdir($uploadBase, 0775, true); }
    $db->exec("CREATE TABLE IF NOT EXISTS supplier_catalog_images (
        id INT AUTO_INCREMENT PRIMARY KEY,
        supplier_id INT NOT NULL,
        catalog_id INT NOT NULL,
        filename VARCHAR(255) NOT NULL,
        path VARCHAR(255) NOT NULL,
        uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_supplier (supplier_id),
        KEY idx_catalog (catalog_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $e) { /* no-op */ }

// Resolve supplier ID
$supplier_id = (int)$supplier_id_raw;
try {
    $chk = $db->prepare("SELECT id FROM suppliers WHERE id = :id LIMIT 1");
    $chk->execute([':id' => $supplier_id]);
    if (!$chk->fetchColumn()) {
        $uname = $_SESSION['supplier']['username'] ?? $_SESSION['username'] ?? null;
        if ($uname) {
            $res = $db->prepare("SELECT id FROM suppliers WHERE username = :u LIMIT 1");
            $res->execute([':u' => $uname]);
            $resolvedId = $res->fetchColumn();
            if ($resolvedId) {
                $supplier_id = (int)$resolvedId;
                $_SESSION['supplier'] = $_SESSION['supplier'] ?? [];
                $_SESSION['supplier']['user_id'] = $supplier_id;
            }
        }
    }
} catch (Throwable $e) {
    error_log("Warning: Could not resolve supplier_id: " . $e->getMessage());
}

if ($supplier_id <= 0) {
    header("Location: login.php");
    exit();
}

// Initialize models
$catalog = new SupplierCatalog($db);
$supplier = new Supplier($db);
$spVariation = new SupplierProductVariation($db);

// Get supplier info
$supplier_info = $supplier->readOne($supplier_id);
$supplier_name = $supplier_info['company_name'] ?? $_SESSION['supplier']['username'] ?? 'Supplier';

// Initialize unit type mappings
$UNIT_TYPE_CODE_MAP = [];
try {
    $stmtUtAll = $db->query("SELECT code, name FROM unit_types WHERE COALESCE(is_deleted,0)=0");
    while ($row = $stmtUtAll->fetch(PDO::FETCH_ASSOC)) {
        $c = trim((string)$row['code'] ?? '');
        $n = trim((string)$row['name'] ?? '');
        if ($c !== '' && $n !== '') {
            $norm = 'per ' . strtolower($n);
            $UNIT_TYPE_CODE_MAP[$c] = $norm;
        }
    }
} catch (Throwable $e) {}

// Process AJAX requests
$isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAjax) {
    header('Content-Type: application/json');
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrfToken)) {
        echo json_encode(['success' => false, 'message' => 'CSRF token mismatch']);
        exit;
    }
    
    $action = $_POST['action'] ?? '';
    
    // Get price and stock input HTML for variation
    if ($action === 'get_price_input') {
        $key = $_POST['key'] ?? '';
        if ($key) {
            $parts = explode(':', $key, 2);
            $attr = htmlspecialchars($parts[0] ?? '');
            $val = htmlspecialchars($parts[1] ?? '');
            $html = '<div class="col-md-6 mb-3">';
            $html .= '<label class="form-label small">' . $attr . ': ' . $val . '</label>';
            $html .= '<div class="input-group input-group-sm mb-2">';
            $html .= '<span class="input-group-text">₱</span>';
            $html .= '<input type="number" class="form-control var-price" data-key="' . htmlspecialchars($key) . '" name="variation_prices[' . htmlspecialchars($key) . ']" step="0.01" min="0" placeholder="Price">';
            $html .= '</div>';
            $html .= '<div class="input-group input-group-sm">';
            $html .= '<span class="input-group-text">Qty</span>';
            $html .= '<input type="number" class="form-control var-stock" data-key="' . htmlspecialchars($key) . '" name="variation_stocks[' . htmlspecialchars($key) . ']" step="1" min="0" placeholder="Stock" value="0">';
            $html .= '</div>';
            $html .= '<div class="form-check mt-1">';
            $html .= '<input class="form-check-input var-delete" type="checkbox" value="' . htmlspecialchars($key) . '" id="del_' . htmlspecialchars($key) . '" name="delete_variations[]">';
            $html .= '<label class="form-check-label" for="del_' . htmlspecialchars($key) . '">Remove this variation</label>';
            $html .= '</div></div>';
            echo json_encode(['success' => true, 'html' => $html]);
            exit;
        }
    }
    if ($action === 'upload_image') {
        $pid = isset($_POST['product_id']) ? (int)$_POST['product_id'] : 0;
        if ($pid <= 0 || !isset($_FILES['image_file'])) { echo json_encode(['success' => false, 'message' => 'Missing product or file']); exit; }
        try {
            $catStmt = $db->prepare("SELECT id, supplier_id, name FROM supplier_catalog WHERE id = :id AND supplier_id = :sid AND is_deleted = 0 LIMIT 1");
            $catStmt->execute([':id' => $pid, ':sid' => $supplier_id]);
            $cat = $catStmt->fetch(PDO::FETCH_ASSOC);
            if (!$cat) { echo json_encode(['success' => false, 'message' => 'Product not found']); exit; }
            $file = $_FILES['image_file'];
            if ($file['error'] !== UPLOAD_ERR_OK) { echo json_encode(['success' => false, 'message' => 'Upload error']); exit; }
            $maxBytes = 5 * 1024 * 1024; // 5MB
            if ($file['size'] > $maxBytes) { echo json_encode(['success' => false, 'message' => 'File too large']); exit; }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            $allowed = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ];
            if (!isset($allowed[$mime])) { echo json_encode(['success' => false, 'message' => 'Invalid file type']); exit; }
            $ext = $allowed[$mime];
            $safeBase = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($cat['name'] ?? 'product'));
            $finalName = sprintf('cat_%d_%s_%s.%s', (int)$pid, $safeBase, date('YmdHis'), $ext);
            $dirRel = 'uploads/suppliers/' . (int)$supplier_id . '/catalog_' . (int)$pid;
            $dirAbs = realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR . $dirRel;
            if (!is_dir($dirAbs)) { @mkdir($dirAbs, 0775, true); }
            $destAbs = $dirAbs . DIRECTORY_SEPARATOR . $finalName;
            if (!move_uploaded_file($file['tmp_name'], $destAbs)) { echo json_encode(['success' => false, 'message' => 'Failed to store file']); exit; }
            // Optional compression using GD if available
            try {
                if (function_exists('imagecreatefromjpeg') && ($mime === 'image/jpeg')) {
                    $img = @imagecreatefromjpeg($destAbs);
                    if ($img) { @imagejpeg($img, $destAbs, 85); @imagedestroy($img); }
                } elseif (function_exists('imagecreatefrompng') && ($mime === 'image/png')) {
                    $img = @imagecreatefrompng($destAbs);
                    if ($img) { @imagepng($img, $destAbs, 6); @imagedestroy($img); }
                }
            } catch (Throwable $e) { /* ignore compression errors */ }
            $pathRel = $dirRel . '/' . $finalName;
            // Save as main image_path for catalog
            $upStmt = $db->prepare("UPDATE supplier_catalog SET image_path = :p WHERE id = :id AND supplier_id = :sid");
            $upStmt->execute([':p' => $pathRel, ':id' => $pid, ':sid' => $supplier_id]);
            // Insert into images table with metadata
            $ins = $db->prepare("INSERT INTO supplier_catalog_images (supplier_id, catalog_id, filename, path) VALUES (:sid, :cid, :fn, :p)");
            $ins->execute([':sid' => $supplier_id, ':cid' => $pid, ':fn' => $finalName, ':p' => $pathRel]);
            echo json_encode(['success' => true, 'path' => $pathRel]);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => 'Server error']);
            exit;
        }
    }
    
    // List variations for a product
    if ($action === 'list_variations') {
        $product_id = (int)($_POST['product_id'] ?? 0);
        if ($product_id > 0) {
            $variations = $spVariation->getByProduct($product_id);
            echo json_encode(['success' => true, 'variations' => $variations]);
            exit;
        }
    }
    
    // Get full product details for edit
    if ($action === 'get_product') {
        $product_id = (int)($_POST['product_id'] ?? 0);
        if ($product_id > 0 && $catalog->belongsToSupplier($product_id, $supplier_id)) {
            $stmt = $db->prepare("SELECT id, sku, name, description, category, unit_type, supplier_quantity, reorder_threshold, location, COALESCE(is_deleted,0) AS is_deleted FROM supplier_catalog WHERE id = :id AND supplier_id = :sid LIMIT 1");
            $stmt->execute([':id' => $product_id, ':sid' => $supplier_id]);
            $prod = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($prod) {
                $vars = $spVariation->getByProduct($product_id);
                echo json_encode(['success' => true, 'product' => $prod, 'variations' => $vars]);
                exit;
            }
        }
        echo json_encode(['success' => false, 'message' => 'Product not found']);
        exit;
    }
    if ($action === 'attribute_options_by_unit') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        if ($code !== '') {
            $map = get_db_unit_variation_options($db, $code);
            if (empty($map)) { $map = get_unit_variation_options($code); }
            echo json_encode(['success' => true, 'attribute_options' => $map]);
            exit;
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'attributes_for_unit') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        if ($code !== '') {
            $map = get_db_unit_variation_options($db, $code);
            if (empty($map)) { $map = get_unit_variation_options($code); }
            echo json_encode(['success' => true, 'attributes' => array_keys($map)]);
            exit;
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'options_for_unit_attribute') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        $attr = trim((string)($_POST['attribute'] ?? ''));
        if ($code !== '' && $attr !== '') {
            $map = get_db_unit_variation_options($db, $code);
            if (empty($map)) { $map = get_unit_variation_options($code); }
            $opts = isset($map[$attr]) && is_array($map[$attr]) ? $map[$attr] : [];
            echo json_encode(['success' => true, 'options' => $opts]);
            exit;
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'add_attribute_option') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        $attr = trim((string)($_POST['attribute'] ?? ''));
        $val = trim((string)($_POST['value'] ?? ''));
        if ($code !== '' && $attr !== '' && $val !== '') {
            if (strlen($attr) > 64 || !preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $attr)) { echo json_encode(['success' => false, 'message' => 'Invalid attribute']); exit; }
            if (strlen($val) > 128 || !preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $val)) { echo json_encode(['success' => false, 'message' => 'Invalid value']); exit; }
            $utId = get_unit_type_id($db, $code);
            if ($utId) {
                require_once __DIR__ . '/../models/unit_type_variation.php';
                $utv = new UnitTypeVariation($db);
                $existing = $utv->getByUnique($utId, $attr, $val);
                if ($existing && (int)($existing['is_deleted'] ?? 0) === 1) { $utv->restore((int)$existing['id']); echo json_encode(['success' => true, 'restored' => true]); exit; }
                if ($existing) { echo json_encode(['success' => true, 'duplicate' => true]); exit; }
                $ok = $utv->create($utId, $attr, $val);
                echo json_encode(['success' => (bool)$ok]);
                exit;
            }
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'rename_attribute') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        $current = trim((string)($_POST['current'] ?? ''));
        $next = trim((string)($_POST['new'] ?? ''));
        if ($code !== '' && $current !== '' && $next !== '') {
            if (strlen($next) > 64 || !preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $next)) { echo json_encode(['success' => false, 'message' => 'Invalid attribute']); exit; }
            $utId = get_unit_type_id($db, $code);
            if ($utId) {
                $stmt = $db->prepare("UPDATE unit_type_variations SET attribute = :next, updated_at = CURRENT_TIMESTAMP WHERE unit_type_id = :utid AND attribute = :cur");
                $ok = $stmt->execute([':next' => $next, ':utid' => $utId, ':cur' => $current]);
                echo json_encode(['success' => (bool)$ok]);
                exit;
            }
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'rename_option') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        $attr = trim((string)($_POST['attribute'] ?? ''));
        $current = trim((string)($_POST['current'] ?? ''));
        $next = trim((string)($_POST['new'] ?? ''));
        if ($code !== '' && $attr !== '' && $current !== '' && $next !== '') {
            if (strlen($next) > 128 || !preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $next)) { echo json_encode(['success' => false, 'message' => 'Invalid value']); exit; }
            $utId = get_unit_type_id($db, $code);
            if ($utId) {
                require_once __DIR__ . '/../models/unit_type_variation.php';
                $utv = new UnitTypeVariation($db);
                $ok = $utv->renameValue($utId, $attr, $current, $next);
                echo json_encode(['success' => (bool)$ok]);
                exit;
            }
        }
        echo json_encode(['success' => false]);
        exit;
    }
    if ($action === 'delete_attribute_option') {
        $code = trim((string)($_POST['unit_type_code'] ?? ''));
        $attr = trim((string)($_POST['attribute'] ?? ''));
        $val = trim((string)($_POST['value'] ?? ''));
        if ($code !== '' && $attr !== '' && $val !== '') {
            $utId = get_unit_type_id($db, $code);
            if ($utId) {
                require_once __DIR__ . '/../models/unit_type_variation.php';
                $utv = new UnitTypeVariation($db);
                $row = $utv->getByUnique($utId, $attr, $val);
                if ($row && isset($row['id'])) {
                    $ok = $utv->softDelete((int)$row['id']);
                    echo json_encode(['success' => (bool)$ok]);
                    exit;
                }
            }
        }
        echo json_encode(['success' => false]);
        exit;
    }
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}

// Process form submissions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isAjax) {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrfToken)) {
        $message = "Security check failed. Please refresh and try again.";
        $messageType = "danger";
    } else {
        $action = $_POST['action'] ?? '';
        
        // Add new product
        if ($action === 'add') {
            try {
                $sku = trim($_POST['sku'] ?? '');
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $category = trim($_POST['category'] ?? '');
                $unit_type = trim($_POST['unit_type'] ?? 'per piece');
                $unit_type_code = $_POST['unit_type_code'] ?? '';
                $location = trim($_POST['location'] ?? '');
                $reorder_threshold = (int)($_POST['reorder_threshold'] ?? 10);
                $supplier_quantity = (int)($_POST['supplier_quantity'] ?? 0);
                
                // Validate
                if (empty($sku) || empty($name)) {
                    throw new Exception("SKU and Name are required.");
                }
                // Validate unit type selection against code map
                if (empty($unit_type_code) || !isset($UNIT_TYPE_CODE_MAP[$unit_type_code])) {
                    throw new Exception("Invalid unit type selection.");
                }
                if ($UNIT_TYPE_CODE_MAP[$unit_type_code] !== $unit_type) {
                    throw new Exception("Unit type mismatch with selected unit code.");
                }
                
                // Check for duplicate SKU
                if ($catalog->skuExistsForSupplier($sku, $supplier_id)) {
                    $sku = $catalog->generateUniqueSkuForSupplier($sku, $supplier_id);
                }
                
                if ($unit_type_code) {
                    $unit_type = normalize_unit_type_from_code($db, $unit_type_code) ?? $unit_type;
                }
                
                $db->beginTransaction();
                
                // Create catalog entry
                $catalog->sku = $sku;
                $catalog->name = $name;
                $catalog->description = $description;
                $catalog->category = $category;
                $catalog->unit_price = 0; // Base price, variations have individual prices
                $catalog->unit_type = $unit_type;
                $catalog->supplier_quantity = $supplier_quantity;
                $catalog->reorder_threshold = $reorder_threshold;
                $catalog->location = $location;
                
                if (!$catalog->createForSupplier($supplier_id)) {
                    throw new Exception("Failed to create product. SKU may already exist.");
                }
                
                $product_id = (int)$db->lastInsertId();
                
                // Verify product_id - if AUTO_INCREMENT is missing, retrieve it manually
                if ($product_id <= 0) {
                    error_log("Product creation: lastInsertId returned 0, attempting to retrieve ID manually for SKU: {$sku}, supplier_id: {$supplier_id}");
                    
                    // Try method 1: Get by SKU and supplier_id (most reliable)
                    $verifyStmt = $db->prepare("SELECT id FROM supplier_catalog WHERE supplier_id = :sid AND sku = :sku ORDER BY id DESC LIMIT 1");
                    $verifyStmt->execute([':sid' => $supplier_id, ':sku' => $sku]);
                    $verifyRow = $verifyStmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($verifyRow && isset($verifyRow['id']) && (int)$verifyRow['id'] > 0) {
                        $product_id = (int)$verifyRow['id'];
                        error_log("Product creation: Retrieved product ID {$product_id} for SKU: {$sku} (method 1)");
                    } else {
                        // Try method 2: Get the most recent product for this supplier
                        $verifyStmt2 = $db->prepare("SELECT id FROM supplier_catalog WHERE supplier_id = :sid ORDER BY id DESC LIMIT 1");
                        $verifyStmt2->execute([':sid' => $supplier_id]);
                        $verifyRow2 = $verifyStmt2->fetch(PDO::FETCH_ASSOC);
                        
                        if ($verifyRow2 && isset($verifyRow2['id']) && (int)$verifyRow2['id'] > 0) {
                            $product_id = (int)$verifyRow2['id'];
                            error_log("Product creation: Retrieved product ID {$product_id} for SKU: {$sku} (method 2 - most recent)");
                        } else {
                            // Try method 3: Get by name and supplier_id as fallback
                            $verifyStmt3 = $db->prepare("SELECT id FROM supplier_catalog WHERE supplier_id = :sid AND name = :name ORDER BY id DESC LIMIT 1");
                            $verifyStmt3->execute([':sid' => $supplier_id, ':name' => $name]);
                            $verifyRow3 = $verifyStmt3->fetch(PDO::FETCH_ASSOC);
                            
                            if ($verifyRow3 && isset($verifyRow3['id']) && (int)$verifyRow3['id'] > 0) {
                                $product_id = (int)$verifyRow3['id'];
                                error_log("Product creation: Retrieved product ID {$product_id} for SKU: {$sku} (method 3 - by name)");
                            } else {
                                error_log("Product creation: All methods failed to retrieve product ID for SKU: {$sku}");
                                error_log("Product creation: Checked SKU: {$sku}, Name: {$name}, Supplier ID: {$supplier_id}");
                                
                                // Check if the product was actually inserted
                                $checkInsert = $db->prepare("SELECT COUNT(*) as cnt FROM supplier_catalog WHERE supplier_id = :sid AND sku = :sku");
                                $checkInsert->execute([':sid' => $supplier_id, ':sku' => $sku]);
                                $insertCount = (int)$checkInsert->fetch(PDO::FETCH_ASSOC)['cnt'];
                                
                                if ($insertCount > 0) {
                                    error_log("Product creation: Product exists in database but ID retrieval failed. This indicates AUTO_INCREMENT is missing.");
                                    throw new Exception("Product was created but ID retrieval failed. Please run the AUTO_INCREMENT fix script: database/fix_supplier_catalog_autoincrement_simple.sql");
                                } else {
                                    error_log("Product creation: Product was not inserted into database.");
                                    throw new Exception("Failed to create product. The product was not inserted into the database. Please check database connection and table structure.");
                                }
                            }
                        }
                    }
                }
                
                error_log("Product creation: Created product with ID {$product_id}, SKU: {$sku}");
                
                // Process variations
                $variations = $_POST['variations'] ?? [];
                $variation_prices = $_POST['variation_prices'] ?? [];
                $variation_stocks = $_POST['variation_stocks'] ?? [];
                if (!empty($variations) && is_array($variations)) {
                    foreach ($variations as $vk) {
                        if (!validate_variation_key($db, $unit_type_code, (string)$vk, [])) {
                            throw new Exception("Invalid variation '$vk' for unit type code '$unit_type_code'.");
                        }
                    }
                }
                
                if (!empty($variations) && is_array($variations)) {
                    foreach ($variations as $varKey) {
                        $price = isset($variation_prices[$varKey]) ? (float)$variation_prices[$varKey] : null;
                        $stock = isset($variation_stocks[$varKey]) ? (int)$variation_stocks[$varKey] : 0;
                        $spVariation->createVariant($product_id, $varKey, $unit_type, $stock, $price);
                    }
                } else {
                    // Check for variation_attrs checkboxes
                    $variation_attrs = $_POST['variation_attrs'] ?? [];
                    if (!empty($variation_attrs) && is_array($variation_attrs)) {
                        $selectedCombos = [];
                        // Build combinations from selected attributes while keeping attribute labels
                        $attrs = [];
                        foreach ($variation_attrs as $attr => $values) {
                            $attrName = trim((string)$attr);
                            if ($attrName === '' || !is_array($values) || empty($values)) {
                                continue;
                            }
                            $cleanValues = [];
                            foreach ($values as $value) {
                                $value = trim((string)$value);
                                if ($value === '') { continue; }
                                $key = $attrName . ':' . $value;
                                if (!validate_variation_key($db, $unit_type_code, $key, [])) {
                                    throw new Exception("Invalid variation option '$attrName:$value' for unit type code '$unit_type_code'.");
                                }
                                $cleanValues[] = $value;
                            }
                            if (!empty($cleanValues)) {
                                $attrs[] = [
                                    'name' => $attrName,
                                    'values' => $cleanValues
                                ];
                            }
                        }
                        if (!empty($attrs)) {
                            /**
                             * Generate attribute combinations using the format "Attr:Value|Attr2:Value2"
                             */
                            $generateCombinations = function ($arrays, $index = 0, $current = []) use (&$generateCombinations) {
                                if ($index >= count($arrays)) {
                                    return [implode('|', $current)];
                                }
                                $result = [];
                                $attrName = $arrays[$index]['name'];
                                foreach ($arrays[$index]['values'] as $value) {
                                    $current[] = $attrName . ':' . $value;
                                    $result = array_merge($result, $generateCombinations($arrays, $index + 1, $current));
                                    array_pop($current);
                                }
                                return $result;
                            };
                            $selectedCombos = $generateCombinations($attrs);
                        }
                        
                        foreach ($selectedCombos as $combo) {
                            $price = isset($variation_prices[$combo]) ? (float)$variation_prices[$combo] : null;
                            $stock = isset($variation_stocks[$combo]) ? (int)$variation_stocks[$combo] : 0;
                            $spVariation->createVariant($product_id, $combo, $unit_type, $stock, $price);
                        }
                    }
                }
                
                // Update supplier_quantity to sum of all variation stocks
                $totalStock = 0;
                $variationsCreated = $spVariation->getByProduct($product_id);
                foreach ($variationsCreated as $var) {
                    $totalStock += (int)($var['stock'] ?? 0);
                }
                if ($totalStock > 0) {
                    $updateQty = $db->prepare("UPDATE supplier_catalog SET supplier_quantity = :qty WHERE id = :id");
                    $updateQty->execute([':qty' => $totalStock, ':id' => $product_id]);
                }
                
                $db->commit();
                
                // Verify product exists in database before redirecting
                $finalCheck = $db->prepare("SELECT id, sku, name FROM supplier_catalog WHERE id = :id AND supplier_id = :sid LIMIT 1");
                $finalCheck->execute([':id' => $product_id, ':sid' => $supplier_id]);
                $finalProduct = $finalCheck->fetch(PDO::FETCH_ASSOC);
                
                if (!$finalProduct) {
                    error_log("Product creation: WARNING - Product ID {$product_id} not found after commit!");
                    throw new Exception("Product created but verification failed. Please refresh the page.");
                }
                
                error_log("Product creation: Successfully created and verified product ID {$product_id}, SKU: {$finalProduct['sku']}, Variations: " . count($variationsCreated));
                
                // Store success message in session for display after redirect
                $_SESSION['product_added_message'] = "Product added successfully! (ID: {$product_id})";
                $_SESSION['product_added_message_type'] = "success";
                
                // Redirect to refresh the page and show the new product
                header("Location: products.php?added=1&product_id={$product_id}");
                exit();
            } catch (PDOException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $message = "Database error: " . htmlspecialchars($e->getMessage());
                $messageType = "danger";
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $message = htmlspecialchars($e->getMessage());
                $messageType = "danger";
            }
        }
        
        // Edit product
        elseif ($action === 'edit') {
            try {
                $product_id = (int)($_POST['product_id'] ?? 0);
                if (!$catalog->belongsToSupplier($product_id, $supplier_id)) {
                    throw new Exception("Product not found or access denied.");
                }
                
                // Get current product data for sync
                $currentProduct = $db->prepare("SELECT sku, name, description, category, location, reorder_threshold, unit_type FROM supplier_catalog WHERE id = :id AND supplier_id = :sid");
                $currentProduct->execute([':id' => $product_id, ':sid' => $supplier_id]);
                $current = $currentProduct->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    throw new Exception("Product not found.");
                }
                $sku = $current['sku'];
                
                // Validate posted unit type code and normalize (allow change with validation)
                $unit_type_code = $_POST['unit_type_code'] ?? '';
                if (empty($unit_type_code) || !isset($UNIT_TYPE_CODE_MAP[$unit_type_code])) {
                    throw new Exception("Invalid unit type selection.");
                }
                $normalizedPosted = $UNIT_TYPE_CODE_MAP[$unit_type_code];
                
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $category = trim($_POST['category'] ?? '');
                $location = trim($_POST['location'] ?? '');
                
                if (empty($name)) {
                    throw new Exception("Name is required.");
                }
                
                $db->beginTransaction();
                
                $catalog->id = $product_id;
                $catalog->sku = $sku;
                $catalog->name = $name;
                $catalog->description = $description;
                $catalog->category = $category;
                $catalog->location = $location;
                $catalog->unit_type = $normalizedPosted;
                
                if (!$catalog->updateBySupplier($supplier_id)) {
                    throw new Exception("Failed to update product.");
                }
                
                // Update supplier variations only (do NOT sync to inventory)
                // Inventory edits are independent and should not be overridden by supplier edits
                $variation_prices = $_POST['variation_prices'] ?? [];
                $variation_stocks = $_POST['variation_stocks'] ?? [];
                $variations = $_POST['variations'] ?? [];
                $delete_variations = $_POST['delete_variations'] ?? [];
                
                if (!empty($variations) && is_array($variations)) {
                    $existingRows = $spVariation->getByProduct($product_id);
                    $existingKeys = [];
                    foreach ($existingRows as $er) { $existingKeys[] = (string)($er['variation'] ?? ''); }
                    foreach ($variations as $vk) {
                        if (!validate_variation_key($db, $unit_type_code, (string)$vk, $existingKeys)) {
                            throw new Exception("Invalid variation '$vk' for unit type code '$unit_type_code'.");
                        }
                    }
                }
                
                if (!empty($variations) && is_array($variations)) {
                    $existingRows = $spVariation->getByProduct($product_id);
                    $existingKeys = [];
                    foreach ($existingRows as $er) { $existingKeys[] = (string)($er['variation'] ?? ''); }
                    foreach ($variations as $varKey) {
                        if (!validate_variation_key($db, $unit_type_code, (string)$varKey, $existingKeys)) {
                            throw new Exception("Invalid variation '$varKey' for unit type code '$unit_type_code'.");
                        }
                        $rawPrice = $variation_prices[$varKey] ?? null;
                        $rawStock = $variation_stocks[$varKey] ?? 0;
                        $price = ($rawPrice === null || $rawPrice === '') ? null : (float)$rawPrice;
                        if ($price !== null && (!is_numeric($rawPrice) || $price < 0)) {
                            throw new Exception("Invalid price for variation '$varKey'.");
                        }
                        $stock = (int)$rawStock;
                        if (!is_numeric($rawStock) || $stock < 0) {
                            throw new Exception("Invalid stock for variation '$varKey'.");
                        }
                        if (!in_array($varKey, $existingKeys, true)) {
                            $spVariation->createVariant($product_id, $varKey, $normalizedPosted, $stock, $price);
                        } else {
                            $spVariation->updateStock($product_id, $varKey, $current['unit_type'], $stock);
                            if ($price !== null) {
                                $spVariation->updatePrice($product_id, $varKey, $current['unit_type'], $price);
                            }
                        }
                    }
                }

                if (!empty($delete_variations) && is_array($delete_variations)) {
                    $spVariation->deleteVariantsBulk($product_id, array_values($delete_variations));
                }

                $totalStock = 0;
                $minPrice = null;
                foreach ($spVariation->getByProduct($product_id) as $var) {
                    $totalStock += (int)($var['stock'] ?? 0);
                    $vp = $var['unit_price'] ?? null;
                    if ($vp !== null && is_numeric($vp)) {
                        $fvp = (float)$vp;
                        if ($fvp >= 0 && ($minPrice === null || $fvp < $minPrice)) { $minPrice = $fvp; }
                    }
                }
                $upQty = $db->prepare("UPDATE supplier_catalog SET supplier_quantity = :qty, unit_price = :up WHERE id = :id AND supplier_id = :sid");
                $upQty->execute([':qty' => $totalStock, ':up' => ($minPrice === null ? 0 : $minPrice), ':id' => $product_id, ':sid' => $supplier_id]);
                
                // Note: Edits from supplier/products.php do NOT sync to inventory
                // All edits in admin/inventory.php will reflect in admin/supplier_details.php
                
                $db->commit();
                $message = "Product updated successfully!";
                $messageType = "success";
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $message = htmlspecialchars($e->getMessage());
                $messageType = "danger";
            }
        }
        
        // Delete product (full cascade via DeletionService)
        elseif ($action === 'delete') {
            try {
                $product_id = (int)($_POST['product_id'] ?? 0);
                $product_sku = trim($_POST['product_sku'] ?? '');
                
                error_log("Delete attempt: product_id={$product_id}, sku={$product_sku}, supplier_id={$supplier_id}");

                if ($product_id <= 0 && empty($product_sku)) {
                    error_log("Delete failed: Missing product identifier (ID or SKU). POST: " . print_r($_POST, true));
                    throw new Exception("Invalid product ID. Please refresh the page and try again.");
                }

                // If product_id is 0 but SKU is provided, try to resolve ID from SKU
                if ($product_id === 0 && !empty($product_sku)) {
                    $resolveStmt = $db->prepare("SELECT id FROM supplier_catalog WHERE supplier_id = :sid AND sku = :sku AND is_deleted = 0 LIMIT 1");
                    $resolveStmt->execute([':sid' => $supplier_id, ':sku' => $product_sku]);
                    $resolvedRow = $resolveStmt->fetch(PDO::FETCH_ASSOC);
                    if ($resolvedRow && isset($resolvedRow['id']) && (int)$resolvedRow['id'] > 0) {
                        $product_id = (int)$resolvedRow['id'];
                        error_log("Delete: Resolved product ID {$product_id} from SKU {$product_sku}");
                    } else {
                        error_log("Delete failed: Could not resolve product ID from SKU {$product_sku} for supplier ID {$supplier_id}.");
                        throw new Exception("Product not found for the given SKU. Please refresh the page and try again.");
                    }
                }

                if ($product_id <= 0) {
                    error_log("Delete failed: Final product ID is invalid after all attempts. Product ID: {$product_id}, SKU: {$product_sku}");
                    throw new Exception("Invalid product ID. Please refresh the page and try again.");
                }

                // Verify product exists and belongs to supplier
                if (!$catalog->belongsToSupplier($product_id, $supplier_id)) {
                    error_log("Delete failed: Product ID {$product_id} not found or does not belong to supplier ID {$supplier_id}.");
                    // Log all products for debugging
                    $allProductsStmt = $catalog->readBySupplier($supplier_id);
                    $allProducts = $allProductsStmt->fetchAll(PDO::FETCH_ASSOC);
                    error_log("Available products for supplier ID {$supplier_id}: " . print_r(array_map(function($p) { return ['id' => $p['id'], 'sku' => $p['sku'], 'name' => $p['name']]; }, $allProducts), true));
                    throw new Exception("Product not found or you don't have permission to delete it. Please refresh the page and try again.");
                }

                $result = DeletionService::deleteSupplierProduct($db, $supplier_id, [
                    'actor_role'  => 'supplier',
                    'actor_id'    => $supplier_id,
                    'catalog_id'  => $product_id,
                ]);

                if (empty($result['success'])) {
                    $errorMsg = $result['message'] ?? 'Failed to delete product.';
                    error_log("Delete failed for product ID {$product_id}: {$errorMsg}");
                    throw new Exception($errorMsg);
                }

                error_log("Delete success: Product ID {$product_id} deleted successfully.");
                $message = "Product and its linked inventory were deleted successfully.";
                $messageType = "success";
            } catch (Exception $e) {
                $message = htmlspecialchars($e->getMessage());
                $messageType = "danger";
                error_log("Exception during product deletion: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
            }
        }
        // Bulk delete products (via DeletionService)
        elseif ($action === 'bulk_delete') {
            try {
                $idsRaw = $_POST['product_ids'] ?? '';
                if (is_array($idsRaw)) {
                    $ids = array_map('intval', $idsRaw);
                } else {
                    $ids = array_filter(array_map('intval', explode(',', (string)$idsRaw)));
                }
                $ids = array_values(array_unique(array_filter($ids, function($v){ return $v > 0; })));
                if (empty($ids)) {
                    throw new Exception("No products selected for deletion.");
                }

                $deletedCount = 0;
                foreach ($ids as $pid) {
                    $res = DeletionService::deleteSupplierProduct($db, $supplier_id, [
                        'actor_role'  => 'supplier',
                        'actor_id'    => $supplier_id,
                        'catalog_id'  => $pid,
                    ]);
                    if (!empty($res['success'])) {
                        $deletedCount++;
                    }
                }

                if ($deletedCount === 0) {
                    throw new Exception("No selected products could be deleted.");
                }

                $message = $deletedCount . " product(s) deleted successfully (including linked inventory where applicable).";
                $messageType = "success";
            } catch (Exception $e) {
                $message = htmlspecialchars($e->getMessage());
                $messageType = "danger";
            }
        }
    }
}

// Get products for this supplier
$productsStmt = $catalog->readBySupplier($supplier_id);
$products = [];
while ($row = $productsStmt->fetch(PDO::FETCH_ASSOC)) {
    $productId = (int)($row['id'] ?? 0);
    
    // Skip products with invalid IDs
    if ($productId <= 0) {
        error_log("WARNING: Skipping product with invalid ID in listing: " . print_r($row, true));
        continue;
    }
    
    $variations = $spVariation->getByProduct($productId);
    $row['variations'] = $variations;
    
    // Log if variations are missing for debugging
    if (empty($variations) && !empty($row['sku'])) {
        error_log("Product ID {$productId} (SKU: {$row['sku']}) has no variations loaded.");
    }
    
    // Calculate total stock from variations
    $totalStock = 0;
    foreach ($variations as $var) {
        $totalStock += (int)($var['stock'] ?? 0);
    }
    $row['total_stock'] = $totalStock;
    $products[] = $row;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - Supplier Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <style>
        body {
            min-height: 100vh;
        }

        .sidebar {
            min-height: 100vh;
        }

        .main-content {
            background: rgba(255, 255, 255, 0.95);
            min-height: 100vh;
            padding: 30px;
            backdrop-filter: blur(10px);
        }

        .page-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 40px 30px;
            border-radius: 15px;
            margin-bottom: 40px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }

        .page-header h2 {
            font-size: 2.2rem;
            font-weight: 700;
            margin-bottom: 10px;
        }

        .page-header .subtitle {
            font-size: 1.1rem;
            opacity: 0.9;
        }

        .stats-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
            border: none;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            margin-bottom: 25px;
        }

        .stats-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 40px rgba(0,0,0,0.15);
        }

        .stats-card .card-body {
            padding: 0;
        }

        .stats-card h3 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .stats-card .text-muted {
            font-size: 0.95rem;
            font-weight: 500;
        }

        .card {
            border-radius: 15px;
            border: none;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
            margin-bottom: 30px;
        }

        .card-header {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-bottom: 2px solid #dee2e6;
            border-radius: 15px 15px 0 0 !important;
            padding: 20px 25px;
        }

        .card-header h5 {
            margin: 0;
            font-weight: 600;
            color: #2c3e50;
        }

        .table {
            margin-bottom: 0;
        }

        .table thead th {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border: none;
            font-weight: 600;
            color: #2c3e50;
            padding: 15px;
            font-size: 0.9rem;
        }

        .table tbody tr {
            transition: all 0.3s ease;
        }

        .table tbody tr:hover {
            background-color: rgba(102, 126, 234, 0.05);
            transform: scale(1.01);
        }

        .table tbody td {
            padding: 15px;
            vertical-align: middle;
            border-color: #f1f3f4;
        }

        .variation-select {
            min-width: 220px;
        }
        @media (max-width: 576px) {
            .variation-select {
                width: 100%;
            }
        }

        .variation-chip {
            display: inline-block;
            padding: 0.25rem 0.5rem;
            margin: 0.1rem;
            background: #f0f0f0;
            border-radius: 0.25rem;
            font-size: 0.85rem;
        }

        .shp-variations {
            margin-top: 1rem;
        }

        .shp-variations__header {
            font-weight: 600;
            margin-bottom: 0.5rem;
        }
        .shp-variations__header .shp-label { 
            font-weight: 600; 
            color: #6b7280; 
            font-size: 0.9rem; 
            margin-bottom: 0.5rem;
            display: block;
        }

        .shp-variations__controls {
            margin-bottom: 1rem;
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

        .shp-chip {
            margin: 0.25rem;
            cursor: pointer;
        }

        .btn-check:checked + .shp-chip {
            background-color: #0d6efd;
            color: white;
            border-color: #0d6efd;
        }

        .action-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            justify-content: center;
        }

        .action-buttons .btn {
            margin: 2px;
            font-size: 0.8rem;
            padding: 6px 12px;
            border-radius: 8px;
            font-weight: 500;
            transition: all 0.3s ease;
        }

        .action-buttons .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.2);
        }

        .btn-primary {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
        }

        .btn-danger {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            border: none;
        }

        .btn-warning {
            background: linear-gradient(135deg, #f59e0b, #d97706);
            border: none;
        }

        .btn-success {
            background: linear-gradient(135deg, #10b981, #059669);
            border: none;
        }

        .dataTables_wrapper .dataTables_filter {
            margin-bottom: 20px;
        }
        
        .dataTables_wrapper .dataTables_filter label {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 16px;
        }
        
        .dataTables_wrapper .dataTables_filter input {
            border: 2px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px 15px;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        
        .dataTables_wrapper .dataTables_filter input:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
            outline: none;
        }

        @media (max-width: 768px) {
            .main-content {
                padding: 15px;
            }

            .page-header {
                padding: 20px 15px;
                margin-bottom: 20px;
            }

            .page-header h2 {
                font-size: 1.6rem;
            }
        }
    </style>
</head>
<body>
    <?php include_once 'includes/header.php'; ?>
    <div class="container-fluid">
        <div class="row">
            <?php include_once 'includes/sidebar.php'; ?>

            <!-- Main content -->
            <main class="col-md-9 ms-sm-auto col-lg-10 main-content">
                <div class="page-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h2><i class="bi bi-box-seam me-3"></i>Product Management</h2>
                            <p class="subtitle mb-0">Manage your product catalog</p>
                        </div>
                        <button type="button" class="btn btn-light" data-bs-toggle="modal" data-bs-target="#addProductModal">
                            <i class="bi bi-plus-circle me-2"></i>Add New Product
                        </button>
                    </div>
                </div>

                <?php 
                // Check for success message from redirect
                if (isset($_SESSION['product_added_message'])) {
                    $message = $_SESSION['product_added_message'];
                    $messageType = $_SESSION['product_added_message_type'] ?? 'success';
                    unset($_SESSION['product_added_message']);
                    unset($_SESSION['product_added_message_type']);
                }
                ?>
                <?php if ($message): ?>
                    <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
                        <?php echo htmlspecialchars($message); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php
                // Calculate statistics
                $total_products = count(array_filter($products, function($p) { return $p['is_deleted'] == 0; }));
                $active_products = $total_products;
                $total_variations = array_sum(array_map(function($p) { return count($p['variations'] ?? []); }, $products));
                $low_stock = count(array_filter($products, function($p) { 
                    return $p['is_deleted'] == 0 && isset($p['supplier_quantity']) && isset($p['reorder_threshold']) && $p['supplier_quantity'] <= $p['reorder_threshold']; 
                }));
                ?>

                <!-- Statistics Cards -->
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="stats-card">
                            <div class="card-body text-center">
                                <h3 class="text-primary"><?php echo $total_products; ?></h3>
                                <p class="text-muted mb-0">Total Products</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="stats-card">
                            <div class="card-body text-center">
                                <h3 class="text-success"><?php echo $active_products; ?></h3>
                                <p class="text-muted mb-0">Active Products</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="stats-card">
                            <div class="card-body text-center">
                                <h3 class="text-info"><?php echo $total_variations; ?></h3>
                                <p class="text-muted mb-0">Total Variations</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="stats-card">
                            <div class="card-body text-center">
                                <h3 class="text-warning"><?php echo $low_stock; ?></h3>
                                <p class="text-muted mb-0">Low Stock Items</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Products Table -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><i class="bi bi-list-ul me-2"></i>All Products</h5>
                        <button type="button" class="btn btn-outline-danger btn-sm" id="bulkDeleteProductsBtn">
                            <i class="bi bi-trash me-1"></i>Delete Selected
                        </button>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover" id="productsTable">
                                <thead>
                                    <tr>
                                        <th style="width:40px; text-align:center;">
                                            <input type="checkbox" id="selectAllProducts">
                                        </th>
                                        <th>SKU</th>
                                        <th>Product Name</th>
                                        <th class="d-none d-md-table-cell">Category</th>
                                        <th class="d-none d-md-table-cell">Unit Type</th>
                                        <th class="d-none d-lg-table-cell">Variations</th>
                                        <th>Quantity</th>
                                        <th class="d-none d-lg-table-cell">Reorder Threshold</th>
                                        <th class="d-none d-xl-table-cell">Location</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $activeProducts = array_filter($products, function($p) { return ($p['is_deleted'] ?? 0) == 0; });
                                    foreach ($activeProducts as $product): 
                                        // Skip products with invalid IDs
                                        if ((int)($product['id'] ?? 0) === 0) {
                                            error_log("WARNING: Skipping product with invalid ID in display: " . print_r($product, true));
                                            continue;
                                        }
                                    ?>
                                        <tr>
                                            <td style="text-align:center;">
                                                <input type="checkbox" class="product-select" value="<?php echo (int)($product['id'] ?? 0); ?>">
                                            </td>
                                            <td><strong><?php echo htmlspecialchars($product['sku'] ?? ''); ?></strong></td>
                                            <td>
                                                <div class="product-name"><?php echo htmlspecialchars($product['name'] ?? ''); ?></div>
                                                <?php if (!empty($product['description'])): ?>
                                                    <small class="text-muted"><?php echo htmlspecialchars(substr($product['description'], 0, 50)) . (strlen($product['description']) > 50 ? '...' : ''); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="d-none d-md-table-cell"><?php echo htmlspecialchars($product['category'] ?? ''); ?></td>
                                            <td class="d-none d-md-table-cell"><?php echo htmlspecialchars($product['unit_type'] ?? 'per piece'); ?></td>
                                            <td class="d-none d-lg-table-cell">
                                                <?php if (!empty($product['variations'])): ?>
                                                    <select class="form-select form-select-sm variation-select" aria-label="Select variation">
                                                        <?php 
                                                        foreach ($product['variations'] as $var): 
                                                            $rawName = (string)($var['variation'] ?? '');
                                                            $vName = htmlspecialchars($rawName);
                                                            $vPrice = isset($var['unit_price']) ? (float)$var['unit_price'] : 0;
                                                            $vStock = isset($var['stock']) ? (int)$var['stock'] : 0;
                                                            $unitLabel = trim((string)($var['unit_type'] ?? $product['unit_type'] ?? ''));
                                                            $unitSuffix = $unitLabel !== '' ? ' — ' . $unitLabel : '';
                                                            $lowClass = ($vStock <= (int)($product['reorder_threshold'] ?? 10)) ? ' text-warning' : '';
                                                            $stockClass = $vStock > 0 ? 'text-success fw-bold' : 'text-danger';
                                                            // Build display that shows all attribute values, and attribute name when available
                                                            $segments = explode(':', $rawName);
                                                            if (count($segments) === 2 && strpos($rawName, ':') !== false && $segments[0] !== '' && $segments[1] !== '') {
                                                                $display = trim($segments[0]) . ': ' . trim($segments[1]);
                                                            } else {
                                                                $display = implode(' • ', array_map('trim', array_filter($segments, function($s){ return $s !== ''; })));
                                                            }
                                                        ?>
                                                            <option value="<?php echo htmlspecialchars($rawName); ?>" data-price="<?php echo htmlspecialchars($vPrice); ?>" data-stock="<?php echo htmlspecialchars($vStock); ?>" class="<?php echo $lowClass; ?> <?php echo $stockClass; ?>">
                                                                <?php echo htmlspecialchars($display); ?><?php echo htmlspecialchars($unitSuffix); ?> — ₱<?php echo number_format($vPrice, 2); ?> — Stock: <?php echo $vStock; ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                <?php else: ?>
                                                    <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="<?php echo (isset($product['total_stock']) && isset($product['reorder_threshold']) && (int)$product['total_stock'] <= (int)$product['reorder_threshold']) ? 'text-danger fw-bold' : ''; ?>">
                                                    <?php echo isset($product['total_stock']) ? (int)$product['total_stock'] : 0; ?>
                                                </span>
                                            </td>
                                            <td class="d-none d-lg-table-cell"><?php echo isset($product['reorder_threshold']) ? (int)$product['reorder_threshold'] : 10; ?></td>
                                            <td class="d-none d-xl-table-cell"><?php echo htmlspecialchars($product['location'] ?? '—'); ?></td>
                                            <td>
                                                <div class="action-buttons">
                                                    <?php 
                                                        $vks = []; $vps = []; $vss = [];
                                                        if (!empty($product['variations'])) {
                                                            foreach ($product['variations'] as $v) {
                                                                $key = htmlspecialchars($v['variation'] ?? '', ENT_QUOTES);
                                                                $price = isset($v['unit_price']) ? (float)$v['unit_price'] : '';
                                                                $stock = isset($v['stock']) ? (int)$v['stock'] : 0;
                                                                if ($key !== '') {
                                                                    $vks[] = $key;
                                                                    $vps[] = $key . '=' . $price;
                                                                    $vss[] = $key . '=' . $stock;
                                                                }
                                                            }
                                                        }
                                                        $varKeysStr = implode('|', $vks);
                                                        $varPricesStr = implode('|', $vps);
                                                        $varStocksStr = implode('|', $vss);
                                                    ?>
                                                    <button type="button" class="btn btn-sm btn-primary me-2 edit-btn"
                                                        data-bs-toggle="modal" data-bs-target="#editProductModal"
                                                        data-id="<?php echo (int)($product['id'] ?? 0); ?>"
                                                        data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>"
                                                        data-unit_type="<?php echo htmlspecialchars($product['unit_type'] ?? 'per piece', ENT_QUOTES); ?>"
                                                        data-category="<?php echo htmlspecialchars($product['category'] ?? '', ENT_QUOTES); ?>"
                                                        data-location="<?php echo htmlspecialchars($product['location'] ?? '', ENT_QUOTES); ?>"
                                                        data-description="<?php echo htmlspecialchars($product['description'] ?? '', ENT_QUOTES); ?>"
                                                        data-variation_keys="<?php echo htmlspecialchars($varKeysStr, ENT_QUOTES); ?>"
                                                        data-variation_prices="<?php echo htmlspecialchars($varPricesStr, ENT_QUOTES); ?>"
                                                        data-variation_stocks="<?php echo htmlspecialchars($varStocksStr, ENT_QUOTES); ?>">
                                                        <i class="bi bi-pencil"></i> Edit
                                                    </button>
                                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this product?');">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="product_id" value="<?php echo (int)($product['id'] ?? 0); ?>">
                                                        <input type="hidden" name="product_sku" value="<?php echo htmlspecialchars($product['sku'] ?? '', ENT_QUOTES); ?>">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                        <button type="submit" class="btn btn-sm btn-danger"
                                                            <?php if ((int)($product['id'] ?? 0) === 0): ?> disabled title="Invalid product ID, cannot delete." <?php endif; ?>>
                                                            <i class="bi bi-trash"></i> Delete
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>
    
    <!-- Edit Product Modal -->
    <div class="modal fade" id="editProductModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editProductModalLabel">
                        <i class="bi bi-pencil-square me-2"></i>Edit Product
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" id="editProductForm" class="supplier-form" aria-labelledby="editProductModalLabel" novalidate enctype="multipart/form-data">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="product_id" id="editProductId" value="">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <div id="editFormStatus" class="visually-hidden" aria-live="polite"></div>
                        <div id="editLoading" class="d-none mb-2"><span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Loading…</div>
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="editName" class="form-label">Product Name *</label>
                                <input type="text" class="form-control" id="editName" name="name" required>
                                <div class="invalid-feedback">Product name is required.</div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="editSku" class="form-label">SKU * <span class="badge bg-secondary">Read-only</span></label>
                                <input type="text" class="form-control" id="editSku" name="sku" pattern="[A-Za-z0-9_-]{2,}" required readonly>
                                <div class="invalid-feedback">SKU is required.</div>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">Product Images</label>
                                <div class="d-flex align-items-center gap-2">
                                    <input type="file" class="form-control" id="editImageFile" name="image_file" accept="image/*" style="max-width: 320px;">
                                    <button type="button" class="btn btn-outline-primary" id="editUploadBtn">
                                        <i class="bi bi-upload me-1"></i>Upload
                                    </button>
                                    <div id="editUploadStatus" class="small text-muted" role="status" aria-live="polite"></div>
                                </div>
                                <small class="text-muted">Max size 5MB. Allowed types: JPG, PNG, WEBP.</small>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="editCategory" class="form-label">Category *</label>
                                <select class="form-select" id="editCategory" name="category" required>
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
                                <div class="invalid-feedback">Please select a category.</div>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <div class="d-flex justify-content-between align-items-center flex-wrap mb-1">
                                    <label class="form-label mb-0">Unit Type</label>
                                    <div id="editFormUnitTypeManageGroup" class="d-flex gap-1 mt-2 mt-sm-0">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnUnitTypeEdit"><i class="bi bi-pencil me-1"></i>Edit</button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnUnitTypeAdd"><i class="bi bi-plus-lg me-1"></i>Add</button>
                                        <button type="button" class="btn btn-outline-danger btn-sm" id="editBtnUnitTypeDelete"><i class="bi bi-trash me-1"></i>Delete</button>
                                    </div>
                                </div>
                                <div id="editUnitTypeRadios" class="row g-2"></div>
                                <div class="d-flex align-items-center mt-2">
                                    <small class="text-muted me-2">Select the unit type; related variations will be shown below.</small>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label mb-0">Variation Attributes</label>
                            <div id="editFormVariationManageGroup" class="d-flex gap-1">
                                <button type="button" class="btn btn-outline-primary btn-sm" id="editBtnVariationAdd"><i class="bi bi-plus-lg me-1"></i>Add</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="editBtnVariationEdit"><i class="bi bi-pencil me-1"></i>Edit</button>
                                <button type="button" class="btn btn-outline-danger btn-sm" id="editBtnVariationDelete"><i class="bi bi-trash me-1"></i>Delete</button>
                            </div>
                        </div>
                        <div id="editUnitVariationContainer" class="border rounded p-2 mb-3"></div>
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">Pricing & Stock</label>
                                <div class="alert alert-info p-2 mb-2">Select variations; set price and stock per selection.</div>
                                <div id="editVariationPriceContainer" class="row g-2"></div>
                                <small class="text-muted">Total quantity is the sum of selected variation stocks.</small>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label for="editLocation" class="form-label">Location</label>
                                <input type="text" class="form-control" id="editLocation" name="location" placeholder="e.g., Warehouse A, Shelf 1">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="editDescription" class="form-label">Description</label>
                            <textarea class="form-control" id="editDescription" name="description" rows="3"></textarea>
                        </div>
                        <input type="hidden" id="edit_quantity" name="quantity" value="0">
                        <input type="hidden" id="edit_reorder_threshold" name="reorder_threshold" value="0">
                        <input type="hidden" id="edit_unit_price" name="unit_price" value="0">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Update Product
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Product Modal -->
    <div class="modal fade" id="addProductModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addProductModalLabel">
                        <i class="bi bi-plus-circle me-2"></i>Add New Product
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" id="addProductForm" class="supplier-form" aria-labelledby="addProductModalLabel" novalidate enctype="multipart/form-data">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <div id="addFormStatus" class="visually-hidden" aria-live="polite"></div>
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="productName" class="form-label">Product Name *</label>
                                <input type="text" class="form-control" id="productName" name="name" required>
                                <div class="invalid-feedback">Product name is required.</div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="productSku" class="form-label">SKU *</label>
                                <input type="text" class="form-control" id="productSku" name="sku" pattern="[A-Za-z0-9_-]{2,}" required>
                                <div class="invalid-feedback">SKU is required.</div>
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-6 mb-3">
                                <label for="productCategory" class="form-label">Category *</label>
                                <select class="form-select" id="productCategory" name="category" required>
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
                                <div class="invalid-feedback">Please select a category.</div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Pricing & Stock</label>
                                <div class="alert alert-info p-2 mb-2">
                                    Select variations below; you may set price and stock for any selection. Stock quantity will be summed for total quantity.
                                </div>
                                <div id="variationPriceContainer" class="row g-2"></div>
                                <small class="text-muted">Set price (₱) and stock quantity for each selected variation. Total quantity will be the sum of all variation stocks.</small>
                            </div>
                        </div>

                        <!-- Unit Type selection (radio buttons) -->
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <div class="d-flex justify-content-between align-items-center flex-wrap mb-1">
                                    <label class="form-label mb-0">Unit Type</label>
                                    <div id="addFormUnitTypeManageGroup" class="d-flex gap-1 mt-2 mt-sm-0" aria-label="Manage unit types in Add Product">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="btnUnitTypeEdit">
                                            <i class="bi bi-pencil me-1"></i>Edit
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="btnUnitTypeAdd">
                                            <i class="bi bi-plus-lg me-1"></i>Add
                                        </button>
                                        <button type="button" class="btn btn-outline-danger btn-sm" id="btnUnitTypeDelete">
                                            <i class="bi bi-trash me-1"></i>Delete
                                        </button>
                                    </div>
                                </div>
                                <div id="unitTypeRadios" class="row g-2">
                                    <?php
                                        require_once '../models/unit_type.php';
                                        $unitTypeModel = new UnitType($db);
                                        $units = $unitTypeModel->readAll();
                                        foreach ($units as $u):
                                            $code = htmlspecialchars($u['code'] ?? '');
                                            $name = htmlspecialchars($u['name'] ?? '');
                                            $label = $name . ' (' . $code . ')';
                                    ?>
                                        <div class="col-auto">
                                            <div class="form-check">
                                                <input class="form-check-input" type="radio" name="unit_type_code" id="unitCode_<?php echo $code; ?>" value="<?php echo $code; ?>">
                                                <label class="form-check-label" for="unitCode_<?php echo $code; ?>"><?php echo $label; ?></label>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="d-flex align-items-center mt-2">
                                    <small class="text-muted me-2">Select the unit type; related variations will be shown below.</small>
                                </div>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">Product Images</label>
                                <div class="d-flex align-items-center gap-2">
                                    <input type="file" class="form-control" id="addImageFile" name="image_file" accept="image/*" style="max-width: 320px;">
                                    <button type="button" class="btn btn-outline-primary" id="addUploadBtn">
                                        <i class="bi bi-upload me-1"></i>Upload
                                    </button>
                                    <div id="addUploadStatus" class="small text-muted" role="status" aria-live="polite"></div>
                                </div>
                                <small class="text-muted">Max size 5MB. Allowed types: JPG, PNG, WEBP.</small>
                            </div>
                        </div>

                        <!-- Dynamic variation attributes per unit type -->
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label mb-0">Variation Attributes</label>
                            <div id="addFormVariationManageGroup" class="d-flex gap-1" aria-label="Manage variation options (Add, Edit, Delete) in Add Product">
                                <button type="button" class="btn btn-outline-primary btn-sm" id="btnVariationAdd" title="Add variation options">
                                    <i class="bi bi-plus-lg me-1"></i>Add
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnVariationEdit" title="Edit variation options">
                                    <i class="bi bi-pencil me-1"></i>Edit
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm" id="btnVariationDelete" title="Delete variation options">
                                    <i class="bi bi-trash me-1"></i>Delete
                                </button>
                            </div>
                        </div>
                        <div id="unitVariationContainer" class="border rounded p-2 mb-3"></div>

                        
                        <div class="row g-3">
                            <div class="col-md-12 mb-3">
                                <label for="productLocation" class="form-label">Location</label>
                                <input type="text" class="form-control" id="productLocation" name="location" placeholder="e.g., Warehouse A, Shelf 1">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="productDescription" class="form-label">Description</label>
                            <textarea class="form-control" id="productDescription" name="description" rows="3"></textarea>
                        </div>
                        <input type="hidden" id="quantity" name="quantity" value="0">
                        <input type="hidden" id="reorder_threshold" name="reorder_threshold" value="0">
                        <input type="hidden" id="unit_price" name="unit_price" value="0">
                        <div id="variations-container" class="d-none"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Add Product
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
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
                            <label for="variationAddAttrName" class="form-label">Create New Attribute</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="variationAddAttrName" placeholder="e.g., Brand, Size, Color" maxlength="64">
                                <button type="button" class="btn btn-outline-primary" id="variationAddAttrBtn">Create Attribute</button>
                            </div>
                            <div class="invalid-feedback" id="variationAddAttrError"></div>
                            <small class="text-muted">Enter a new attribute name (max 64 characters). After creating, you can add option values below.</small>
                        </div>
                        <div class="mb-3" id="optionManagementSection" style="display: none;">
                            <label class="form-label">Options for Selected Attribute</label>
                            <div class="border rounded p-3 bg-light">
                                <div id="selectedAttributeName" class="fw-bold text-primary mb-2"></div>
                                <div id="optionsList" class="mb-3 d-flex flex-wrap gap-1" style="min-height: 30px;"></div>
                                <div class="input-group input-group-sm mb-2">
                                    <span class="input-group-text">Value</span>
                                    <input type="text" class="form-control" id="variationNewOptionValue" placeholder="e.g., Red" maxlength="128">
                                    <button type="button" class="btn btn-outline-success" id="addOptionBtn">
                                        <i class="bi bi-plus-circle me-1"></i>Add
                                    </button>
                                </div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="clearOptionsBtn">
                                        <i class="bi bi-x-circle me-1"></i>Clear All
                                    </button>
                                </div>
                                <small class="text-muted d-block mt-2">Enter option values and click "Add" to add them. Click the X on a badge to remove it.</small>
                            </div>
                        </div>
                        <div class="mb-3" id="optionsPreview" style="display: none;">
                            <label class="form-label">Preview</label>
                            <div class="border rounded p-2 bg-white" style="min-height: 60px;">
                                <div id="previewContent" class="text-muted">No options added yet</div>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Current Attributes & Options</label>
                            <div id="variationAddTreeContainer" class="list-group" style="max-height: 280px; overflow:auto"></div>
                            <small class="text-muted">This shows all existing attributes and their options for the selected unit type.</small>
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
    
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script src="../js/unit_utils.js"></script>
    <script>
        // Unit type and variation mappings - aligned with admin inventory
        const UNIT_TYPE_CODE_MAP = <?php echo json_encode($UNIT_TYPE_CODE_MAP); ?>;
        const CSRF_TOKEN = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
        
        // Mutable maps for client-side management
        const UNIT_TYPE_MAP = { ...UNIT_TYPE_CODE_MAP };
        // Start with empty map - will be loaded from database
        const VARIATION_OPTIONS_MAP = {};
        
        function displayNameFromNormalized(norm) {
            const base = (norm || '').replace(/^per\s+/i, '').trim();
            return base ? base.replace(/\b\w/g, c => c.toUpperCase()) : 'Piece';
        }
        
        function getSelectedUnitCode(containerId) {
            const sel = document.querySelector(`#${containerId} input[type="radio"]:checked`);
            return sel ? sel.value : null;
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
        
        const hydratedUnitCodes = new Set();
        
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
        
        // Render variation attributes
        function renderUnitVariations(unitCode) {
            const container = document.getElementById('unitVariationContainer');
            if (!container) return;
            const priceContainer = document.getElementById('variationPriceContainer');
            if (priceContainer) priceContainer.innerHTML = '';
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            
            if (Object.keys(opts).length === 0) {
                const div = document.createElement('div');
                div.className = 'alert alert-info d-flex justify-content-between align-items-center';
                const msg = document.createElement('div');
                msg.textContent = 'No variations found for this unit type.';
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-outline-primary btn-sm';
                btn.textContent = 'Manage Variations';
                btn.addEventListener('click', () => openVariationManageModal('add'));
                div.appendChild(msg);
                div.appendChild(btn);
                container.innerHTML = '';
                container.appendChild(div);
                return;
            }
            
            const wrapper = document.createElement('div');
            wrapper.className = 'shp-variations border rounded p-3';
            
            const title = document.createElement('label');
            title.className = 'form-label mb-2';
            title.textContent = 'Select Variation Options';
            wrapper.appendChild(title);
            
            // Determine display order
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
                    // Display the selected unit type name
                    const unitTypeName = UNIT_TYPE_MAP[unitCode] || '';
                    const displayUnitName = displayNameFromNormalized(unitTypeName);
                    nameEcho.textContent = displayUnitName || '—';
                    nameEcho.style.fontWeight = '500';
                    nameEcho.style.color = '#495057';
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
                        checkbox.id = `var_${attr.replace(/\s+/g,'_')}_${val.replace(/\s+/g,'_')}`;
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
                            onVariationAttrChange({target: checkbox});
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
            
            // Bind checkbox change events
            container.querySelectorAll('input[type="checkbox"][name^="variation_attrs["]').forEach(cb => {
                cb.addEventListener('change', (e) => {
                    onVariationAttrChange(e);
                });
            });
        }
        function renderUnitVariationsEdit(unitCode) {
            const container = document.getElementById('editUnitVariationContainer');
            if (!container) return;
            const priceContainer = document.getElementById('editVariationPriceContainer');
            if (priceContainer) priceContainer.innerHTML = '';
            container.innerHTML = '';
            const opts = VARIATION_OPTIONS_MAP[unitCode] || {};
            if (Object.keys(opts).length === 0) {
                const div = document.createElement('div');
                div.className = 'alert alert-info d-flex justify-content-between align-items-center';
                const msg = document.createElement('div');
                msg.textContent = 'No variations found for this unit type.';
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-outline-primary btn-sm';
                btn.textContent = 'Manage Variations';
                btn.addEventListener('click', () => openVariationManageModal('add'));
                div.appendChild(msg);
                div.appendChild(btn);
                container.innerHTML = '';
                container.appendChild(div);
                return;
            }
            const wrapper = document.createElement('div');
            wrapper.className = 'shp-variations border rounded p-3';
            const title = document.createElement('label');
            title.className = 'form-label mb-2';
            title.textContent = 'Select Variation Options';
            wrapper.appendChild(title);
            const originalAttrs = Object.keys(opts);
            const prioritized = [];
            if (originalAttrs.includes('Brand')) prioritized.push('Brand');
            if (originalAttrs.includes('Type')) prioritized.push('Type');
            const others = originalAttrs.filter(a => !prioritized.includes(a));
            const displayAttrs = ['Name', ...prioritized, ...others];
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
                    nameEcho.id = 'editShpProductNameEcho';
                    // Display the selected unit type name
                    const unitTypeName = UNIT_TYPE_MAP[unitCode] || '';
                    const displayUnitName = displayNameFromNormalized(unitTypeName);
                    nameEcho.textContent = displayUnitName || '—';
                    nameEcho.style.fontWeight = '500';
                    nameEcho.style.color = '#495057';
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
                    dropdownButton.id = `edit_var_dropdown_${attr.replace(/\s+/g,'_')}`;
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
                        checkbox.id = `edit_var_${attr.replace(/\s+/g,'_')}_${val.replace(/\s+/g,'_')}`;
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
                            onVariationAttrChangeEdit({target: checkbox});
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
            container.querySelectorAll('input[type="checkbox"][name^="variation_attrs["]').forEach(cb => {
                cb.addEventListener('change', (e) => {
                    onVariationAttrChangeEdit(e);
                });
            });
        }
        
        // Handle variation attribute changes - show/hide price and stock inputs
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
                // Check if price/stock input already exists
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) { 
                    existing.disabled = false; 
                    existing.closest('.col-md-6')?.classList.remove('d-none');
                    const stockInput = existing.closest('.col-md-6')?.querySelector(`input.var-stock[data-key="${CSS.escape(key)}"]`);
                    if (stockInput) stockInput.disabled = false;
                    const lab = document.querySelector(`label[for="${cb.id}"]`);
                    if (lab) {
                        let badge = lab.querySelector('.price-badge');
                        if (!badge) { badge = document.createElement('span'); badge.className = 'badge bg-primary ms-1 price-badge'; lab.appendChild(badge); }
                        const pv = parseFloat(existing.value || '0');
                        badge.textContent = `₱${isNaN(pv) ? '0.00' : pv.toFixed(2)}`;
                        existing.addEventListener('input', () => {
                            const nv = parseFloat(existing.value || '0');
                            badge.textContent = `₱${isNaN(nv) ? '0.00' : nv.toFixed(2)}`;
                        });
                    }
                    return; 
                }
                // Fetch HTML from server for price and stock inputs
                fetch('', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: `action=get_price_input&key=${encodeURIComponent(key)}&csrf_token=${CSRF_TOKEN}`
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success && data.html) {
                        const tempDiv = document.createElement('div');
                        tempDiv.innerHTML = data.html;
                        container.appendChild(tempDiv.firstElementChild);
                        const p = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                        const lab = document.querySelector(`label[for="${cb.id}"]`);
                        if (lab) {
                            let badge = lab.querySelector('.price-badge');
                            if (!badge) { badge = document.createElement('span'); badge.className = 'badge bg-primary ms-1 price-badge'; lab.appendChild(badge); }
                            const pv = parseFloat(p?.value || '0');
                            badge.textContent = `₱${isNaN(pv) ? '0.00' : pv.toFixed(2)}`;
                            if (p) {
                                p.addEventListener('input', () => {
                                    const nv = parseFloat(p.value || '0');
                                    badge.textContent = `₱${isNaN(nv) ? '0.00' : nv.toFixed(2)}`;
                                });
                            }
                        }
                    }
                })
                .catch(err => console.error('Failed to get price/stock input:', err));
            } else {
                // Hide price and stock inputs
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) {
                    const col = existing.closest('.col-md-6');
                    if (col) {
                        existing.value = '';
                        const stockInput = col.querySelector(`input.var-stock[data-key="${CSS.escape(key)}"]`);
                        if (stockInput) stockInput.value = '0';
                        col.classList.add('d-none');
                    }
                }
                const lab = document.querySelector(`label[for="${cb.id}"]`);
                if (lab) { const badge = lab.querySelector('.price-badge'); if (badge) badge.remove(); }
            }
        }
        function onVariationAttrChangeEdit(evt) {
            const cb = evt.target;
            if (!cb || cb.type !== 'checkbox') return;
            const container = document.getElementById('editVariationPriceContainer');
            if (!container) return;
            const name = cb.getAttribute('name') || '';
            const m = name.match(/^variation_attrs\[(.+)\]\[\]$/);
            if (!m) return;
            const attr = m[1];
            const val = cb.value;
            const key = `${attr}:${val}`;
            if (cb.checked) {
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) {
                    existing.disabled = false;
                    existing.closest('.col-md-6')?.classList.remove('d-none');
                    const stockInput = existing.closest('.col-md-6')?.querySelector(`input.var-stock[data-key="${CSS.escape(key)}"]`);
                    if (stockInput) stockInput.disabled = false;
                    if (window.__editPMap && window.__editPMap[key] !== undefined) existing.value = window.__editPMap[key];
                    if (stockInput && window.__editSMap && window.__editSMap[key] !== undefined) stockInput.value = window.__editSMap[key];
                    const lab = document.querySelector(`label[for="${cb.id}"]`);
                    if (lab) {
                        let badge = lab.querySelector('.price-badge');
                        if (!badge) { badge = document.createElement('span'); badge.className = 'badge bg-primary ms-1 price-badge'; lab.appendChild(badge); }
                        const pv = parseFloat(existing.value || '0');
                        badge.textContent = `₱${isNaN(pv) ? '0.00' : pv.toFixed(2)}`;
                        existing.addEventListener('input', () => {
                            const nv = parseFloat(existing.value || '0');
                            badge.textContent = `₱${isNaN(nv) ? '0.00' : nv.toFixed(2)}`;
                        });
                    }
                    return;
                }
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: `action=get_price_input&key=${encodeURIComponent(key)}&csrf_token=${CSRF_TOKEN}`
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success && data.html) {
                        const tempDiv = document.createElement('div');
                        tempDiv.innerHTML = data.html;
                        const el = tempDiv.firstElementChild;
                        container.appendChild(el);
                        const p = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                        const s = container.querySelector(`input.var-stock[data-key="${CSS.escape(key)}"]`);
                        if (p && window.__editPMap && window.__editPMap[key] !== undefined) p.value = window.__editPMap[key];
                        if (s && window.__editSMap && window.__editSMap[key] !== undefined) s.value = window.__editSMap[key];
                        const lab = document.querySelector(`label[for="${cb.id}"]`);
                        if (lab) {
                            let badge = lab.querySelector('.price-badge');
                            if (!badge) { badge = document.createElement('span'); badge.className = 'badge bg-primary ms-1 price-badge'; lab.appendChild(badge); }
                            const pv = parseFloat(p?.value || '0');
                            badge.textContent = `₱${isNaN(pv) ? '0.00' : pv.toFixed(2)}`;
                            if (p) {
                                p.addEventListener('input', () => {
                                    const nv = parseFloat(p.value || '0');
                                    badge.textContent = `₱${isNaN(nv) ? '0.00' : nv.toFixed(2)}`;
                                });
                            }
                        }
                    }
                });
            } else {
                const existing = container.querySelector(`input.var-price[data-key="${CSS.escape(key)}"]`);
                if (existing) {
                    const col = existing.closest('.col-md-6');
                    if (col) {
                        existing.value = '';
                        const stockInput = col.querySelector(`input.var-stock[data-key="${CSS.escape(key)}"]`);
                        if (stockInput) stockInput.value = '0';
                        col.classList.add('d-none');
                    }
                }
                const lab = document.querySelector(`label[for="${cb.id}"]`);
                if (lab) { const badge = lab.querySelector('.price-badge'); if (badge) badge.remove(); }
            }
        }
        
        // Unit type management functions
        function normalizedFromName(name) {
            return 'per ' + (name || '').trim().toLowerCase();
        }
        
        function setUnitManageMode(mode) {
            const modal = document.getElementById('unitTypeManageModal');
            if (!modal) return;
            const addSec = modal.querySelector('#unitManageAddSection');
            const editSec = modal.querySelector('#unitManageEditSection');
            const delSec = modal.querySelector('#unitManageDeleteSection');
            if (addSec) addSec.classList.toggle('d-none', mode !== 'add');
            if (editSec) editSec.classList.toggle('d-none', mode !== 'edit');
            if (delSec) delSec.classList.toggle('d-none', mode !== 'delete');
            const title = modal.querySelector('#unitTypeManageLabel');
            if (title) {
                if (mode === 'add') title.textContent = 'Add Unit Type';
                else if (mode === 'edit') title.textContent = 'Edit Unit Type';
                else if (mode === 'delete') title.textContent = 'Delete Unit Type';
            }
            const saveBtn = modal.querySelector('#unitManageSaveBtn');
            const delBtn = modal.querySelector('#unitManageDeleteBtn');
            if (saveBtn) saveBtn.classList.toggle('d-none', mode === 'delete');
            if (delBtn) delBtn.classList.toggle('d-none', mode !== 'delete');
            const saveText = modal.querySelector('#unitManageSaveText');
            if (saveText) saveText.textContent = (mode === 'add') ? 'Add' : 'Save';
        }

        function toggleManageLoading(show) {
            const modal = document.getElementById('unitTypeManageModal');
            if (!modal) return;
            const spinnerSave = modal.querySelector('#unitManageLoading');
            const spinnerDel = modal.querySelector('#unitManageDeleteLoading');
            const body = modal.querySelector('.modal-body');
            if (spinnerSave) spinnerSave.classList.toggle('d-none', !show);
            if (spinnerDel) spinnerDel.classList.toggle('d-none', !show);
            if (body) body.classList.toggle('opacity-50', !!show);
            const saveBtn = modal.querySelector('#unitManageSaveBtn');
            const delBtn = modal.querySelector('#unitManageDeleteBtn');
            if (saveBtn) saveBtn.disabled = !!show;
            if (delBtn) delBtn.disabled = !!show;
        }

        async function openUnitManageModal(mode) {
            const modalEl = document.getElementById('unitTypeManageModal');
            if (!modalEl) return;
            setUnitManageMode(mode);
            const m = new bootstrap.Modal(modalEl);
            const currentUnitCode = (() => {
                const checkedAdd = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                const checkedEdit = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                const el = checkedEdit || checkedAdd;
                return el ? el.value : '';
            })();
            const unitName = UNIT_TYPE_MAP[currentUnitCode] || '';
            const selectedBadge = modalEl.querySelector('#selectedUnitBadge');
            if (selectedBadge) selectedBadge.textContent = `Selected: ${currentUnitCode || '—'}`;
            m.show();

            const saveBtn = modalEl.querySelector('#unitManageSaveBtn');
            const deleteBtn = modalEl.querySelector('#unitManageDeleteBtn');
            const inputAddCode = modalEl.querySelector('#unitAddCode');
            const inputAddName = modalEl.querySelector('#unitAddName');
            const inputEditName = modalEl.querySelector('#unitEditName');

            const resolveUnitByCode = async (code) => {
                const resp = await fetch('../api/unit_types.php');
                const data = await resp.json();
                if (!Array.isArray(data)) return null;
                return data.find(u => (u.code || '') === code) || null;
            };

            const resetHandlers = () => {
                if (saveBtn) saveBtn.onclick = null;
                if (deleteBtn) deleteBtn.onclick = null;
            };
            resetHandlers();

            if (mode === 'add' && saveBtn) {
                saveBtn.onclick = async () => {
                    const code = (inputAddCode?.value || '').trim();
                    const name = (inputAddName?.value || '').trim();
                    if (!code || !name) return;
                    toggleManageLoading(true);
                    try {
                        const resp = await fetch('../api/unit_types.php', {
                            method: 'POST', headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ code, name })
                        });
                        const ok = resp.status >= 200 && resp.status < 300;
                        if (ok) {
                            const listResp = await fetch('../api/unit_types.php');
                            const list = await listResp.json();
                            const map = {};
                            list.forEach(u => { map[u.code] = normalizedFromName(u.name); });
                            Object.assign(UNIT_TYPE_MAP, map);
                            renderUnitTypesInto('unitTypeRadios', false);
                            renderUnitTypesInto('editUnitTypeRadios', true);
                            m.hide();
                        }
                    } finally { toggleManageLoading(false); }
                };
            }
            if (mode === 'edit' && saveBtn) {
                if (inputEditName && unitName) inputEditName.value = displayNameFromNormalized(unitName);
                saveBtn.onclick = async () => {
                    const target = await resolveUnitByCode(currentUnitCode);
                    const name = (inputEditName?.value || '').trim();
                    if (!target || !name) return;
                    toggleManageLoading(true);
                    try {
                        await fetch(`../api/unit_types.php?id=${encodeURIComponent(target.id)}`, {
                            method: 'PUT', headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ name })
                        });
                        const listResp = await fetch('../api/unit_types.php');
                        const list = await listResp.json();
                        const map = {};
                        list.forEach(u => { map[u.code] = normalizedFromName(u.name); });
                        Object.assign(UNIT_TYPE_MAP, map);
                        renderUnitTypesInto('unitTypeRadios', false);
                        renderUnitTypesInto('editUnitTypeRadios', true);
                        m.hide();
                    } finally { toggleManageLoading(false); }
                };
            }
            if (mode === 'delete' && deleteBtn) {
                deleteBtn.onclick = async () => {
                    const target = await resolveUnitByCode(currentUnitCode);
                    if (!target) return;
                    toggleManageLoading(true);
                    try {
                        await fetch(`../api/unit_types.php?id=${encodeURIComponent(target.id)}`, { method: 'DELETE' });
                        const listResp = await fetch('../api/unit_types.php');
                        const list = await listResp.json();
                        const map = {};
                        list.forEach(u => { map[u.code] = normalizedFromName(u.name); });
                        Object.assign(UNIT_TYPE_MAP, map);
                        renderUnitTypesInto('unitTypeRadios', false);
                        renderUnitTypesInto('editUnitTypeRadios', true);
                        m.hide();
                    } finally { toggleManageLoading(false); }
                };
            }
        }

        async function openVariationManageModal(mode) {
            const modalEl = document.getElementById('variationManageModal');
            if (!modalEl) return;
            const m = new bootstrap.Modal(modalEl);
            const currentUnitCode = (() => {
                const a = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                const e = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                const el = e || a;
                return el ? el.value : '';
            })();
            
            // Validate that a unit type is selected
            if (!currentUnitCode) {
                alert('Please select a unit type first before managing variations.');
                return;
            }
            
            const badge = modalEl.querySelector('#variationSelectedUnitBadge');
            const unitName = UNIT_TYPE_MAP[currentUnitCode] || '';
            const displayName = displayNameFromNormalized(unitName);
            if (badge) { badge.textContent = `Unit: ${displayName} (${currentUnitCode})`; }
            const addSec = modalEl.querySelector('#variationManageAddSection');
            const editSec = modalEl.querySelector('#variationManageEditSection');
            const delSec = modalEl.querySelector('#variationManageDeleteSection');
            const saveBtn = modalEl.querySelector('#variationManageSaveBtn');
            const delBtn = modalEl.querySelector('#variationManageDeleteBtn');
            const modeAdd = modalEl.querySelector('#vmAdd');
            const modeEdit = modalEl.querySelector('#vmEdit');
            const modeDelete = modalEl.querySelector('#vmDelete');
            const setMode = (mde) => {
                if (addSec) addSec.classList.toggle('d-none', mde !== 'add');
                if (editSec) editSec.classList.toggle('d-none', mde !== 'edit');
                if (delSec) delSec.classList.toggle('d-none', mde !== 'delete');
                if (saveBtn) saveBtn.classList.toggle('d-none', mde === 'delete');
                if (delBtn) delBtn.classList.toggle('d-none', mde !== 'delete');
                if (modeAdd) modeAdd.checked = (mde === 'add');
                if (modeEdit) modeEdit.checked = (mde === 'edit');
                if (modeDelete) modeDelete.checked = (mde === 'delete');
                
                // Clear status messages when switching modes
                const statusEl = modalEl.querySelector('#variationManageStatus');
                if (statusEl) {
                    statusEl.classList.add('visually-hidden');
                    statusEl.textContent = '';
                }
            };
            setMode(mode);
            
            // Store current mode for reference (accessible in all handlers)
            window.__currentVariationMode = mode;
            
            // Clear any previous status messages
            const statusEl = modalEl.querySelector('#variationManageStatus');
            if (statusEl) {
                statusEl.classList.add('visually-hidden');
                statusEl.textContent = '';
                statusEl.className = 'visually-hidden';
            }
            
            m.show();
            const postJson = async (params) => {
                const body = new URLSearchParams();
                Object.keys(params).forEach(k => body.set(k, params[k]));
                body.set('csrf_token', CSRF_TOKEN);
                const res = await fetch('', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body });
                return res.json();
            };
            const loadAttrs = async () => {
                const data = await postJson({ action: 'attributes_for_unit', unit_type_code: currentUnitCode });
                return Array.isArray(data?.attributes) ? data.attributes : [];
            };
            const loadOpts = async (attr) => {
                const data = await postJson({ action: 'options_for_unit_attribute', unit_type_code: currentUnitCode, attribute: attr });
                return Array.isArray(data?.options) ? data.options : [];
            };
            if (modeAdd) {
                modeAdd.onchange = () => {
                    window.__currentVariationMode = 'add';
                    setMode('add');
                    // Switch save handler to add mode
                    if (saveBtn && window.__addModeSaveHandler) {
                        saveBtn.onclick = window.__addModeSaveHandler;
                    }
                };
            }
            if (modeEdit) {
                modeEdit.onchange = () => {
                    window.__currentVariationMode = 'edit';
                    setMode('edit');
                    // Switch save handler to edit mode
                    if (saveBtn && window.__editModeSaveHandler) {
                        saveBtn.onclick = window.__editModeSaveHandler;
                    }
                };
            }
            if (modeDelete) {
                modeDelete.onchange = () => {
                    window.__currentVariationMode = 'delete';
                    setMode('delete');
                };
            }
            if (addSec) {
                const attrSelect = addSec.querySelector('#variationExistingAttrSelect');
                const refreshBtn = addSec.querySelector('#variationAttrRefreshBtn');
                const addAttrBtn = addSec.querySelector('#variationAddAttrBtn');
                const addAttrInput = addSec.querySelector('#variationAddAttrName');
                const optSection = addSec.querySelector('#optionManagementSection');
                const selectedAttrName = addSec.querySelector('#selectedAttributeName');
                const optionsList = addSec.querySelector('#optionsList');
                const addOptionBtn = addSec.querySelector('#addOptionBtn');
                const clearOptionsBtn = addSec.querySelector('#clearOptionsBtn');
                const previewBox = addSec.querySelector('#optionsPreview');
                const previewContent = addSec.querySelector('#previewContent');
                const treeContainer = addSec.querySelector('#variationAddTreeContainer');
                
                // Reset form state when modal opens
                if (optionsList) optionsList.innerHTML = '';
                if (addAttrInput) addAttrInput.value = '';
                if (attrSelect) attrSelect.value = '';
                if (optSection) optSection.style.display = 'none';
                if (selectedAttrName) selectedAttrName.textContent = '';
                if (previewBox) {
                    previewBox.style.display = 'none';
                    if (previewContent) previewContent.textContent = 'No options added yet';
                }
                const renderAttrs = async () => {
                    const loadingEl = addSec.querySelector('#variationAttrLoading');
                    if (loadingEl) loadingEl.textContent = 'Loading attributes…';
                    const attrs = await loadAttrs();
                    if (loadingEl) loadingEl.textContent = attrs.length > 0 ? `${attrs.length} attribute(s) found` : 'No attributes found';
                    
                    if (attrSelect) {
                        attrSelect.innerHTML = '<option value="">-- Select an attribute --</option>';
                        attrs.forEach(a => { 
                            const o = document.createElement('option'); 
                            o.value = a; 
                            o.textContent = a; 
                            attrSelect.appendChild(o); 
                        });
                    }
                    
                    treeContainer.innerHTML = '';
                    if (attrs.length === 0) {
                        const emptyMsg = document.createElement('div');
                        emptyMsg.className = 'list-group-item text-muted text-center';
                        emptyMsg.textContent = 'No attributes found. Add a new attribute below.';
                        treeContainer.appendChild(emptyMsg);
                    } else {
                        for (const a of attrs) {
                            const grp = document.createElement('div');
                            grp.className = 'list-group-item';
                            const title = document.createElement('div');
                            title.className = 'fw-bold mb-1';
                            title.textContent = a;
                            grp.appendChild(title);
                            const opts = await loadOpts(a);
                            const wrap = document.createElement('div');
                            wrap.className = 'mt-1';
                            if (opts.length === 0) {
                                const noOpts = document.createElement('span');
                                noOpts.className = 'text-muted small';
                                noOpts.textContent = 'No options yet';
                                wrap.appendChild(noOpts);
                            } else {
                                opts.forEach(v => { 
                                    const span = document.createElement('span'); 
                                    span.className = 'badge bg-light text-dark me-1 mb-1'; 
                                    span.textContent = v; 
                                    wrap.appendChild(span); 
                                });
                            }
                            grp.appendChild(wrap);
                            treeContainer.appendChild(grp);
                        }
                    }
                };
                
                // Initialize - render existing attributes
                await renderAttrs();
                
                // Store renderAttrs function for refresh after save
                window.__renderAttrsForModal = renderAttrs;
                
                if (refreshBtn) {
                    refreshBtn.onclick = async () => {
                        refreshBtn.disabled = true;
                        await renderAttrs();
                        refreshBtn.disabled = false;
                    };
                }
                
                let currentAttr = '';
                
                if (attrSelect) {
                    attrSelect.onchange = () => { 
                        currentAttr = attrSelect.value; 
                        optSection.style.display = currentAttr ? 'block' : 'none'; 
                        selectedAttrName.textContent = currentAttr || ''; 
                        optionsList.innerHTML = ''; 
                        if (previewBox) previewBox.style.display = 'none';
                        // Clear the new attribute input when selecting existing
                        if (addAttrInput) addAttrInput.value = '';
                    };
                }
                
                if (addAttrBtn) {
                    addAttrBtn.onclick = () => { 
                        const n = (addAttrInput?.value || '').trim(); 
                        if (!n) {
                            alert('Please enter an attribute name.');
                            return;
                        }
                        if (!/^[A-Za-z0-9 _\-\.\/"']+$/.test(n)) {
                            alert('Invalid characters in attribute name. Only letters, numbers, spaces, and basic punctuation are allowed.');
                            return;
                        }
                        if (n.length > 64) {
                            alert('Attribute name is too long (max 64 characters).');
                            return;
                        }
                        currentAttr = n; 
                        optSection.style.display = 'block'; 
                        selectedAttrName.textContent = n; 
                        optionsList.innerHTML = ''; 
                        if (previewBox) previewBox.style.display = 'none';
                        // Clear the existing attribute select
                        if (attrSelect) attrSelect.value = '';
                    };
                }
                
                const addOptionHandler = () => {
                    if (!currentAttr) {
                        alert('Please select or create an attribute first.');
                        return;
                    }
                    const input = addSec.querySelector('#variationNewOptionValue'); 
                    const v = (input?.value || '').trim(); 
                    if (!v) { 
                        alert('Please enter a value.'); 
                        return; 
                    } 
                    if (!/^[A-Za-z0-9 _\-\.\/"']+$/.test(v)) { 
                        alert('Invalid characters in value. Only letters, numbers, spaces, and basic punctuation are allowed.'); 
                        return; 
                    }
                    if (v.length > 128) {
                        alert('Value is too long (max 128 characters).');
                        return;
                    }
                    // Check for duplicates
                    const existing = Array.from(optionsList.querySelectorAll('span')).map(s => s.dataset.value);
                    if (existing.includes(v)) {
                        alert('This option value already exists.');
                        return;
                    }
                    const item = document.createElement('span'); 
                    item.className = 'badge bg-secondary me-1 mb-1'; 
                    item.textContent = v; 
                    item.dataset.value = v;
                    // Add remove button
                    const removeBtn = document.createElement('button');
                    removeBtn.type = 'button';
                    removeBtn.className = 'btn-close btn-close-white ms-1';
                    removeBtn.style.fontSize = '0.65rem';
                    removeBtn.setAttribute('aria-label', 'Remove');
                    removeBtn.onclick = () => {
                        item.remove();
                        if (previewBox && optionsList.querySelectorAll('span').length === 0) {
                            previewBox.style.display = 'none';
                            previewContent.textContent = 'No options added yet';
                        } else if (previewBox) {
                            previewContent.textContent = Array.from(optionsList.querySelectorAll('span')).map(s => s.dataset.value).join(', ');
                        }
                    };
                    item.appendChild(removeBtn);
                    optionsList.appendChild(item); 
                    input.value = ''; 
                    input.focus(); // Keep focus for quick entry
                    if (previewBox) { 
                        previewBox.style.display = 'block'; 
                        previewContent.textContent = Array.from(optionsList.querySelectorAll('span')).map(s => s.dataset.value).join(', '); 
                    }
                };
                
                if (addOptionBtn) {
                    addOptionBtn.onclick = addOptionHandler;
                }
                
                // Allow Enter key to add option
                const optionInput = addSec.querySelector('#variationNewOptionValue');
                if (optionInput) {
                    optionInput.addEventListener('keypress', (e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            addOptionHandler();
                        }
                    });
                }
                
                if (clearOptionsBtn) {
                    clearOptionsBtn.onclick = () => { 
                        optionsList.innerHTML = ''; 
                        if (previewBox) { 
                            previewBox.style.display = 'none'; 
                            previewContent.textContent = 'No options added yet'; 
                        }
                    };
                }
                
                // Store add mode handler for later use
                let addModeSaveHandler = null;
                
                if (saveBtn) {
                    // Create add mode handler
                    addModeSaveHandler = async () => {
                        const opts = Array.from(optionsList.querySelectorAll('span')).map(s => s.dataset.value);
                        if (!currentAttr) {
                            alert('Please select an existing attribute from the dropdown OR create a new attribute first.');
                            return;
                        }
                        if (opts.length === 0) {
                            alert('Please add at least one option value for the attribute. Enter values and click "Add" or press Enter.');
                            return;
                        }
                        
                        saveBtn.disabled = true;
                        const saveText = saveBtn.querySelector('#variationManageSaveText');
                        const loadingSpinner = saveBtn.querySelector('#variationManageLoading');
                        if (saveText) saveText.textContent = 'Saving…';
                        if (loadingSpinner) loadingSpinner.classList.remove('d-none');
                        
                        // Show status message
                        const statusEl = modalEl.querySelector('#variationManageStatus');
                        if (statusEl) {
                            statusEl.className = 'alert alert-info';
                            statusEl.textContent = 'Saving options...';
                            statusEl.classList.remove('visually-hidden');
                        }
                        
                        try {
                            let successCount = 0;
                            let errorCount = 0;
                            const errors = [];
                            
                            for (const ov of opts) { 
                                const result = await postJson({ 
                                    action: 'add_attribute_option', 
                                    unit_type_code: currentUnitCode, 
                                    attribute: currentAttr, 
                                    value: ov 
                                });
                                if (result && result.success) {
                                    successCount++;
                                } else {
                                    errorCount++;
                                    if (result && result.message) {
                                        errors.push(`${ov}: ${result.message}`);
                                    }
                                }
                            }
                            
                            if (errorCount > 0 && successCount === 0) {
                                if (statusEl) {
                                    statusEl.className = 'alert alert-danger';
                                    statusEl.textContent = `Failed to add options. ${errors.length > 0 ? errors.join('; ') : 'Please try again.'}`;
                                } else {
                                    alert(`Failed to add options. ${errors.length > 0 ? errors.join('; ') : 'Please try again.'}`);
                                }
                            } else if (errorCount > 0) {
                                if (statusEl) {
                                    statusEl.className = 'alert alert-warning';
                                    statusEl.textContent = `Added ${successCount} option(s) successfully. ${errorCount} option(s) failed (may already exist).`;
                                } else {
                                    alert(`Added ${successCount} option(s) successfully. ${errorCount} option(s) failed (may already exist).`);
                                }
                                // Still refresh even if some failed
                                await hydrateUnitVariations(currentUnitCode, true);
                                
                                // Refresh modal's attribute tree
                                const loadingEl = addSec.querySelector('#variationAttrLoading');
                                if (loadingEl) loadingEl.textContent = 'Refreshing...';
                                await renderAttrs();
                                
                                // Refresh main form
                                renderUnitVariations(currentUnitCode);
                                renderUnitVariationsEdit(currentUnitCode);
                            } else {
                                // Complete success
                                if (statusEl) {
                                    statusEl.className = 'alert alert-success';
                                    statusEl.textContent = `Successfully added ${successCount} option(s) for "${currentAttr}"!`;
                                }
                                
                                // Refresh everything
                                await hydrateUnitVariations(currentUnitCode, true);
                                
                                // Refresh modal's attribute tree to show new options immediately
                                const loadingEl = addSec.querySelector('#variationAttrLoading');
                                if (loadingEl) loadingEl.textContent = 'Refreshing...';
                                await renderAttrs();
                                
                                // Refresh main form variations display
                                renderUnitVariations(currentUnitCode);
                                renderUnitVariationsEdit(currentUnitCode);
                                
                                // Clear the form
                                optionsList.innerHTML = '';
                                if (addAttrInput) addAttrInput.value = '';
                                if (attrSelect) attrSelect.value = '';
                                if (optSection) optSection.style.display = 'none';
                                if (selectedAttrName) selectedAttrName.textContent = '';
                                if (previewBox) {
                                    previewBox.style.display = 'none';
                                    if (previewContent) previewContent.textContent = 'No options added yet';
                                }
                                
                                // Auto-close after a short delay to show success message
                                setTimeout(() => {
                                    m.hide();
                                    if (statusEl) {
                                        statusEl.classList.add('visually-hidden');
                                        statusEl.textContent = '';
                                    }
                                }, 1500);
                                return; // Exit early on success
                            }
                        } catch (err) {
                            console.error('Error saving options:', err);
                            const statusEl = modalEl.querySelector('#variationManageStatus');
                            if (statusEl) {
                                statusEl.className = 'alert alert-danger';
                                statusEl.textContent = 'An error occurred while saving. Please try again.';
                            } else {
                                alert('An error occurred while saving. Please try again.');
                            }
                        } finally {
                            saveBtn.disabled = false;
                            if (saveText) saveText.textContent = 'Save';
                            if (loadingSpinner) loadingSpinner.classList.add('d-none');
                        }
                    };
                    
                    // Store handler globally
                    window.__addModeSaveHandler = addModeSaveHandler;
                    
                    // Create unified handler that checks mode at runtime
                    if (!saveBtn.onclick || (mode === 'add')) {
                        saveBtn.onclick = async () => {
                            const activeMode = window.__currentVariationMode || mode;
                            if (activeMode === 'add' && window.__addModeSaveHandler) {
                                return window.__addModeSaveHandler();
                            } else if (activeMode === 'edit' && window.__editModeSaveHandler) {
                                return window.__editModeSaveHandler();
                            }
                        };
                    }
                }
            }
            if (editSec) {
                const tree = editSec.querySelector('#variationEditTreeContainer');
                const selCount = editSec.querySelector('#variationEditSelectedCount');
                const btnAll = editSec.querySelector('#variationEditSelectAll');
                const btnClear = editSec.querySelector('#variationEditClear');
                const attrs = await loadAttrs();
                tree.innerHTML = '';
                const items = [];
                for (const a of attrs) {
                    const aRow = document.createElement('div');
                    aRow.className = 'list-group-item';
                    const cb = document.createElement('input'); cb.type = 'checkbox'; cb.className = 'form-check-input me-2';
                    const inp = document.createElement('input'); inp.type = 'text'; inp.className = 'form-control form-control-sm d-inline-block'; inp.style.width = '50%'; inp.value = a;
                    aRow.appendChild(cb); aRow.appendChild(inp);
                    tree.appendChild(aRow);
                    items.push({ kind: 'attribute', attr: a, input: inp, checkbox: cb });
                    const opts = await loadOpts(a);
                    opts.forEach(v => {
                        const oRow = document.createElement('div'); oRow.className = 'list-group-item ps-4';
                        const ocb = document.createElement('input'); ocb.type = 'checkbox'; ocb.className = 'form-check-input me-2';
                        const oinp = document.createElement('input'); oinp.type = 'text'; oinp.className = 'form-control form-control-sm d-inline-block'; oinp.style.width = '50%'; oinp.value = v;
                        oRow.appendChild(ocb); oRow.appendChild(oinp);
                        tree.appendChild(oRow);
                        items.push({ kind: 'option', attr: a, current: v, input: oinp, checkbox: ocb });
                    });
                }
                const updateSel = () => { const c = items.filter(it => it.checkbox.checked).length; if (selCount) selCount.textContent = String(c); };
                items.forEach(it => it.checkbox.addEventListener('change', updateSel));
                updateSel();
                if (btnAll) btnAll.onclick = () => { items.forEach(it => it.checkbox.checked = true); updateSel(); };
                if (btnClear) btnClear.onclick = () => { items.forEach(it => { it.checkbox.checked = false; it.input.value = it.kind === 'attribute' ? it.attr : it.current; }); updateSel(); };
                if (saveBtn) {
                    // Create edit mode handler
                    const editModeSaveHandler = async () => {
                        const checkedItems = items.filter(it => it.checkbox.checked);
                        if (checkedItems.length === 0) {
                            alert('Please select at least one item to edit. Check the boxes next to the attributes or options you want to rename.');
                            return;
                        }
                        
                        saveBtn.disabled = true;
                        const saveText = saveBtn.querySelector('#variationManageSaveText');
                        const loadingSpinner = saveBtn.querySelector('#variationManageLoading');
                        if (saveText) saveText.textContent = 'Saving…';
                        if (loadingSpinner) loadingSpinner.classList.remove('d-none');
                        
                        const statusEl = modalEl.querySelector('#variationManageStatus');
                        if (statusEl) {
                            statusEl.className = 'alert alert-info';
                            statusEl.textContent = 'Saving changes...';
                            statusEl.classList.remove('visually-hidden');
                        }
                        
                        try {
                            let successCount = 0;
                            for (const it of checkedItems) {
                                const nv = (it.input.value || '').trim();
                                if (it.kind === 'attribute') {
                                    if (nv && nv !== it.attr) { 
                                        const result = await postJson({ action: 'rename_attribute', unit_type_code: currentUnitCode, current: it.attr, new: nv });
                                        if (result && result.success) successCount++;
                                    }
                                } else {
                                    if (nv && nv !== it.current) { 
                                        const result = await postJson({ action: 'rename_option', unit_type_code: currentUnitCode, attribute: it.attr, current: it.current, new: nv });
                                        if (result && result.success) successCount++;
                                    }
                                }
                            }
                            
                            if (statusEl) {
                                statusEl.className = 'alert alert-success';
                                statusEl.textContent = `Successfully updated ${successCount} item(s)!`;
                            }
                            
                            // Refresh everything
                            await hydrateUnitVariations(currentUnitCode, true);
                            renderUnitVariations(currentUnitCode);
                            renderUnitVariationsEdit(currentUnitCode);
                            
                            // Auto-close after showing success
                            setTimeout(() => {
                                m.hide();
                                if (statusEl) {
                                    statusEl.classList.add('visually-hidden');
                                    statusEl.textContent = '';
                                }
                            }, 1500);
                        } catch (err) {
                            console.error('Error saving changes:', err);
                            if (statusEl) {
                                statusEl.className = 'alert alert-danger';
                                statusEl.textContent = 'An error occurred while saving. Please try again.';
                            } else {
                                alert('An error occurred while saving. Please try again.');
                            }
                        } finally {
                            saveBtn.disabled = false;
                            if (saveText) saveText.textContent = 'Save';
                            if (loadingSpinner) loadingSpinner.classList.add('d-none');
                        }
                    };
                    
                    // Store handler globally
                    window.__editModeSaveHandler = editModeSaveHandler;
                    
                    // Update unified handler to include edit mode
                    if (saveBtn && (!saveBtn.onclick || mode === 'edit')) {
                        saveBtn.onclick = async () => {
                            const activeMode = window.__currentVariationMode || mode;
                            if (activeMode === 'add' && window.__addModeSaveHandler) {
                                return window.__addModeSaveHandler();
                            } else if (activeMode === 'edit' && window.__editModeSaveHandler) {
                                return window.__editModeSaveHandler();
                            }
                        };
                    }
                }
            }
            if (delSec) {
                const tree = delSec.querySelector('#variationDeleteTreeContainer');
                const selCount = delSec.querySelector('#variationDeleteSelectedCount');
                const btnAll = delSec.querySelector('#variationDeleteSelectAll');
                const btnClear = delSec.querySelector('#variationDeleteClear');
                const attrs = await loadAttrs();
                tree.innerHTML = '';
                const nodes = [];
                for (const a of attrs) {
                    const aRow = document.createElement('div'); aRow.className = 'list-group-item';
                    const acb = document.createElement('input'); acb.type = 'checkbox'; acb.className = 'form-check-input me-2';
                    const lbl = document.createElement('span'); lbl.textContent = a; lbl.className = 'fw-bold';
                    aRow.appendChild(acb); aRow.appendChild(lbl);
                    tree.appendChild(aRow);
                    nodes.push({ kind: 'attribute', attr: a, checkbox: acb });
                    const opts = await loadOpts(a);
                    opts.forEach(v => {
                        const oRow = document.createElement('div'); oRow.className = 'list-group-item ps-4';
                        const ocb = document.createElement('input'); ocb.type = 'checkbox'; ocb.className = 'form-check-input me-2';
                        const olbl = document.createElement('span'); olbl.textContent = v;
                        oRow.appendChild(ocb); oRow.appendChild(olbl);
                        tree.appendChild(oRow);
                        nodes.push({ kind: 'option', attr: a, value: v, checkbox: ocb });
                    });
                }
                const updateSel = () => { const c = nodes.filter(n => n.checkbox.checked).length; if (selCount) selCount.textContent = String(c); };
                nodes.forEach(n => n.checkbox.addEventListener('change', updateSel));
                updateSel();
                if (btnAll) btnAll.onclick = () => { nodes.forEach(n => n.checkbox.checked = true); updateSel(); };
                if (btnClear) btnClear.onclick = () => { nodes.forEach(n => n.checkbox.checked = false); updateSel(); };
                if (delBtn) {
                    delBtn.onclick = async () => {
                        const checkedNodes = nodes.filter(n => n.checkbox.checked);
                        if (checkedNodes.length === 0) {
                            alert('Please select at least one item to delete.');
                            return;
                        }
                        
                        if (!confirm(`Are you sure you want to delete ${checkedNodes.length} selected item(s)? This action cannot be undone.`)) {
                            return;
                        }
                        
                        delBtn.disabled = true;
                        const delText = delBtn.querySelector('#variationManageDeleteText');
                        const loadingSpinner = delBtn.querySelector('#variationManageDeleteLoading');
                        if (delText) delText.textContent = 'Deleting…';
                        if (loadingSpinner) loadingSpinner.classList.remove('d-none');
                        
                        const statusEl = modalEl.querySelector('#variationManageStatus');
                        if (statusEl) {
                            statusEl.className = 'alert alert-info';
                            statusEl.textContent = 'Deleting items...';
                            statusEl.classList.remove('visually-hidden');
                        }
                        
                        try {
                            let successCount = 0;
                            for (const n of checkedNodes) {
                                if (n.kind === 'attribute') {
                                    const opts = await loadOpts(n.attr);
                                    for (const v of opts) { 
                                        const result = await postJson({ action: 'delete_attribute_option', unit_type_code: currentUnitCode, attribute: n.attr, value: v });
                                        if (result && result.success) successCount++;
                                    }
                                } else {
                                    const result = await postJson({ action: 'delete_attribute_option', unit_type_code: currentUnitCode, attribute: n.attr, value: n.value });
                                    if (result && result.success) successCount++;
                                }
                            }
                            
                            if (statusEl) {
                                statusEl.className = 'alert alert-success';
                                statusEl.textContent = `Successfully deleted ${successCount} item(s)!`;
                            }
                            
                            // Refresh everything
                            await hydrateUnitVariations(currentUnitCode, true);
                            renderUnitVariations(currentUnitCode);
                            renderUnitVariationsEdit(currentUnitCode);
                            
                            // Auto-close after showing success
                            setTimeout(() => {
                                m.hide();
                                if (statusEl) {
                                    statusEl.classList.add('visually-hidden');
                                    statusEl.textContent = '';
                                }
                            }, 1500);
                        } catch (err) {
                            console.error('Error deleting items:', err);
                            if (statusEl) {
                                statusEl.className = 'alert alert-danger';
                                statusEl.textContent = 'An error occurred while deleting. Please try again.';
                            } else {
                                alert('An error occurred while deleting. Please try again.');
                            }
                        } finally {
                            delBtn.disabled = false;
                            if (delText) delText.textContent = 'Delete Selected';
                            if (loadingSpinner) loadingSpinner.classList.add('d-none');
                        }
                    };
                }
            }
        }
        // Hydrate variations for a unit type
        async function hydrateUnitVariations(unitCode, forceRefresh = false) {
            try {
                if (!unitCode) return;
                if (!forceRefresh && hydratedUnitCodes.has(unitCode)) return;
                const body = new URLSearchParams();
                body.set('action','attribute_options_by_unit');
                body.set('unit_type_code', unitCode);
                body.set('csrf_token', CSRF_TOKEN);
                const resp = await fetch('', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body });
                const data = await resp.json();
                if (data && data.success && data.attribute_options) {
                    VARIATION_OPTIONS_MAP[unitCode] = data.attribute_options;
                    hydratedUnitCodes.add(unitCode);
                } else {
                    VARIATION_OPTIONS_MAP[unitCode] = {};
                }
            } catch (err) {}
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
            
            // Bind change listeners for variation rendering
            document.querySelectorAll(`#${containerId} input[type="radio"]`).forEach(r => {
                r.addEventListener('change', async () => {
                    if (!r.checked) return;
                    const code = r.value;
                    hydratedUnitCodes.delete(code);
                    if (containerId === 'unitTypeRadios') {
                        await hydrateUnitVariations(code, true);
                        renderUnitVariations(code);
                    } else if (containerId === 'editUnitTypeRadios') {
                        await hydrateUnitVariations(code, true);
                        renderUnitVariationsEdit(code);
                    }
                });
            });
        }
        
        // Note: Full unit type and variation management functions are available in admin/inventory.php
        // For now, basic functionality is implemented. Full CRUD management can be added by copying
        // the openUnitManageModal, openVariationManageModal, and related functions from admin/inventory.php
        
        // Initialize on page load
            $(document).ready(function() {
            // Initialize DataTable - ensure table exists and has correct structure
            if ($.fn.DataTable && $('#productsTable').length) {
                // Destroy existing instance if any
                if ($.fn.dataTable.isDataTable('#productsTable')) {
                    $('#productsTable').DataTable().destroy();
                }
                
                // Initialize DataTable
                try {
                    $('#productsTable').DataTable({
                        // Column 0 = checkbox, 1 = SKU, last = Actions
                        order: [[1, 'asc']],
                        pageLength: 25,
                        responsive: true,
                        columnDefs: [
                            { orderable: false, targets: [0, -1] } // Disable sorting on Select + Actions columns
                        ],
                        language: {
                            search: "Search products:",
                            lengthMenu: "Show _MENU_ products per page",
                            info: "Showing _START_ to _END_ of _TOTAL_ products",
                            infoEmpty: "No products found. Click 'Add New Product' to get started.",
                            infoFiltered: "(filtered from _MAX_ total products)",
                            emptyTable: "<div class='text-center py-5'><i class='bi bi-inbox' style='font-size: 3rem;'></i><p class='mt-3 mb-0 fs-5'>No products available</p><p class='text-muted'>Click 'Add New Product' to get started</p></div>"
                        },
                        drawCallback: function(settings) {
                            // Hide default empty message and show custom if needed
                            if (this.api().data().length === 0) {
                                $('.dataTables_empty').html("<div class='text-center py-5'><i class='bi bi-inbox' style='font-size: 3rem;'></i><p class='mt-3 mb-0 fs-5'>No products available</p><p class='text-muted'>Click 'Add New Product' to get started</p></div>");
                            }
                        }
                    });
                } catch (e) {
                    console.error('DataTable initialization error:', e);
                }
            }
            
            renderUnitTypesInto('unitTypeRadios', false);
            
            // Hydrate variations for initially selected unit code, if any
            const initAddSel = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
            (async () => {
                const addCode = initAddSel ? initAddSel.value : null;
                if (addCode) { 
                    await hydrateUnitVariations(addCode, true);
                    renderUnitVariations(addCode); 
                }
            })();
            
            document.querySelectorAll('#unitTypeRadios input[type="radio"]').forEach(r => {
                r.addEventListener('change', async function() {
                    if (r.checked) {
                        await hydrateUnitVariations(r.value, true);
                        renderUnitVariations(r.value);
                    }
                });
            });
            
            const btnAdd = document.getElementById('btnUnitTypeAdd');
            const btnEdit = document.getElementById('btnUnitTypeEdit');
            const btnDel = document.getElementById('btnUnitTypeDelete');
            if (btnAdd) btnAdd.addEventListener('click', () => openUnitManageModal('add'));
            if (btnEdit) btnEdit.addEventListener('click', () => openUnitManageModal('edit'));
            if (btnDel) btnDel.addEventListener('click', () => openUnitManageModal('delete'));
            const eBtnAdd = document.getElementById('editBtnUnitTypeAdd');
            const eBtnEdit = document.getElementById('editBtnUnitTypeEdit');
            const eBtnDel = document.getElementById('editBtnUnitTypeDelete');
            if (eBtnAdd) eBtnAdd.addEventListener('click', () => openUnitManageModal('add'));
            if (eBtnEdit) eBtnEdit.addEventListener('click', () => openUnitManageModal('edit'));
            if (eBtnDel) eBtnDel.addEventListener('click', () => openUnitManageModal('delete'));
            
            const btnVariationAdd = document.getElementById('btnVariationAdd');
            const btnVariationEdit = document.getElementById('btnVariationEdit');
            const btnVariationDelete = document.getElementById('btnVariationDelete');
            if (btnVariationAdd) {
                btnVariationAdd.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('add');
                });
            }
            if (btnVariationEdit) {
                btnVariationEdit.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('edit');
                });
            }
            if (btnVariationDelete) {
                btnVariationDelete.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('delete');
                });
            }
            const eVarAdd = document.getElementById('editBtnVariationAdd');
            const eVarEdit = document.getElementById('editBtnVariationEdit');
            const eVarDelete = document.getElementById('editBtnVariationDelete');
            if (eVarAdd) {
                eVarAdd.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('add');
                });
            }
            if (eVarEdit) {
                eVarEdit.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('edit');
                });
            }
            if (eVarDelete) {
                eVarDelete.addEventListener('click', () => {
                    const unitSelected = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type first before managing variations.');
                        return;
                    }
                    openVariationManageModal('delete');
                });
            }
            // Bulk delete (multi-select) for products table
            const selectAllProducts = document.getElementById('selectAllProducts');
            const bulkDeleteBtn = document.getElementById('bulkDeleteProductsBtn');
            if (selectAllProducts) {
                selectAllProducts.addEventListener('change', function () {
                    const checked = this.checked;
                    document.querySelectorAll('.product-select').forEach(cb => {
                        cb.checked = checked;
                    });
                });
            }
            if (bulkDeleteBtn) {
                bulkDeleteBtn.addEventListener('click', function () {
                    const selected = Array.from(document.querySelectorAll('.product-select:checked'))
                        .map(cb => cb.value)
                        .filter(v => v && v !== '0');
                    if (selected.length === 0) {
                        alert('Please select at least one product to delete.');
                        return;
                    }
                    if (!confirm('Delete ' + selected.length + ' selected product(s)?')) {
                        return;
                    }
                    // Create and submit a hidden form for bulk_delete
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.style.display = 'none';
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'bulk_delete';
                    form.appendChild(actionInput);
                    const csrfInput = document.createElement('input');
                    csrfInput.type = 'hidden';
                    csrfInput.name = 'csrf_token';
                    csrfInput.value = CSRF_TOKEN;
                    form.appendChild(csrfInput);
                    selected.forEach(id => {
                        const hid = document.createElement('input');
                        hid.type = 'hidden';
                        hid.name = 'product_ids[]';
                        hid.value = id;
                        form.appendChild(hid);
                    });
                    document.body.appendChild(form);
                    form.submit();
                });
            }

            // Re-attach listeners when modal opens
            const addModal = document.getElementById('addProductModal');
            if (addModal) {
                addModal.addEventListener('shown.bs.modal', function() {
                    renderUnitTypesInto('unitTypeRadios', false);
                    // Auto-select first unit type if none selected
                    setTimeout(() => {
                        const firstRadio = document.querySelector('#unitTypeRadios input[type="radio"]');
                        if (firstRadio && !document.querySelector('#unitTypeRadios input[type="radio"]:checked')) {
                            firstRadio.checked = true;
                            firstRadio.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }, 100);
                });
            }
            const editModal = document.getElementById('editProductModal');
            if (editModal) {
                // Prevent re-render on modal shown to avoid losing state
                editModal.addEventListener('shown.bs.modal', function(){});
            }
            
            // Form submission handler
            const addInventoryForm = document.querySelector('#addProductForm');
            const addUploadBtn = document.getElementById('addUploadBtn');
            const addImageFile = document.getElementById('addImageFile');
            const addUploadStatus = document.getElementById('addUploadStatus');
            const editUploadBtn = document.getElementById('editUploadBtn');
            const editImageFile = document.getElementById('editImageFile');
            const editUploadStatus = document.getElementById('editUploadStatus');
            async function uploadImage(productId, file, statusEl) {
                if (!file || !productId) return;
                statusEl.textContent = 'Uploading…';
                const fd = new FormData();
                fd.append('action','upload_image');
                fd.append('csrf_token','<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>');
                fd.append('product_id', String(productId));
                fd.append('image_file', file);
                const resp = await fetch('', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await resp.json();
                if (data && data.success) { statusEl.textContent = 'Uploaded'; }
                else { statusEl.textContent = (data && data.message) ? data.message : 'Upload failed'; }
            }
            if (addUploadBtn && addImageFile) {
                addUploadBtn.addEventListener('click', async () => {
                    const file = addImageFile.files && addImageFile.files[0];
                    // Upload requires product_id; for Add modal, upload after product created. Use last created product cache if available.
                    const pid = document.getElementById('editProductId')?.value || '';
                    if (!pid) { addUploadStatus.textContent = 'Save product first, then upload.'; return; }
                    await uploadImage(parseInt(pid,10), file, addUploadStatus);
                });
            }
            if (editUploadBtn && editImageFile) {
                editUploadBtn.addEventListener('click', async () => {
                    const file = editImageFile.files && editImageFile.files[0];
                    const pid = document.getElementById('editProductId')?.value || '';
                    if (!pid) { editUploadStatus.textContent = 'Missing product ID.'; return; }
                    await uploadImage(parseInt(pid,10), file, editUploadStatus);
                });
            }
            const ADD_STATE_KEY = 'supplier_add_product_state';
            const EDIT_STATE_KEY = 'supplier_edit_product_state';
            function persistAddState() {
                try {
                    const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                    const code = unitSelected ? unitSelected.value : '';
                    const checked = Array.from(document.querySelectorAll('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]:checked'))
                        .map(cb => {
                            const name = cb.getAttribute('name') || ''; const m = name.match(/^variation_attrs\[(.+)\]\[\]$/); const attr = m ? m[1] : ''; return { key: `${attr}:${cb.value}` };
                        });
                    const prices = {}; const stocks = {};
                    document.querySelectorAll('#variationPriceContainer input.var-price').forEach(p => { prices[p.dataset.key] = p.value; });
                    document.querySelectorAll('#variationPriceContainer input.var-stock').forEach(s => { stocks[s.dataset.key] = s.value; });
                    const state = { unit_code: code, selected: checked.map(x => x.key), prices, stocks };
                    localStorage.setItem(ADD_STATE_KEY, JSON.stringify(state));
                } catch (e) {}
            }
            function restoreAddState() {
                try {
                    const raw = localStorage.getItem(ADD_STATE_KEY);
                    if (!raw) return;
                    const state = JSON.parse(raw);
                    if (!state || typeof state !== 'object') return;
                    const code = state.unit_code || '';
                    if (code) {
                        const r = document.getElementById('unitCode_' + CSS.escape(code));
                        if (r) { r.checked = true; }
                    }
                    const doRender = async () => {
                        const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                        const uc = unitSelected ? unitSelected.value : '';
                        if (!uc) return;
                        await hydrateUnitVariations(uc, true);
                        renderUnitVariations(uc);
                        const selectedSet = new Set(state.selected || []);
                        document.querySelectorAll('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]').forEach(async cb => {
                            const name = cb.getAttribute('name') || ''; const m = name.match(/^variation_attrs\[(.+)\]\[\]$/); const attr = m ? m[1] : ''; const key = `${attr}:${cb.value}`;
                            if (selectedSet.has(key)) {
                                cb.checked = true;
                                cb.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        });
                        // Apply prices/stocks after inputs exist
                        setTimeout(() => {
                            const prices = state.prices || {}; const stocks = state.stocks || {};
                            Object.keys(prices).forEach(k => { const p = document.querySelector(`#variationPriceContainer input.var-price[data-key="${CSS.escape(k)}"]`); if (p) { p.value = prices[k]; p.dispatchEvent(new Event('input', { bubbles: true })); } });
                            Object.keys(stocks).forEach(k => { const s = document.querySelector(`#variationPriceContainer input.var-stock[data-key="${CSS.escape(k)}"]`); if (s) { s.value = stocks[k]; } });
                        }, 150);
                    };
                    doRender();
                } catch (e) {}
            }
            if (addInventoryForm) {
                // Auto-select the first unit type and hydrate variations
                const firstRadio = document.querySelector('#unitTypeRadios input[type="radio"]');
                if (firstRadio && !document.querySelector('#unitTypeRadios input[type="radio"]:checked')) {
                    firstRadio.checked = true;
                    hydrateUnitVariations(firstRadio.value, true).then(() => { renderUnitVariations(firstRadio.value); });
                }
                // Restore persisted state if present
                restoreAddState();
                // Persist on changes
                document.querySelectorAll('#unitTypeRadios input[type="radio"]').forEach(r => r.addEventListener('change', persistAddState));
                document.addEventListener('change', function(e){ const t = e.target; if (t && t.matches('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]')) { persistAddState(); } });
                document.addEventListener('input', function(e){ const t = e.target; if (t && (t.matches('#variationPriceContainer input.var-price') || t.matches('#variationPriceContainer input.var-stock'))) { persistAddState(); } });
                addInventoryForm.addEventListener('submit', function(e) {
                    if (this.dataset.clientValidated === '1') { 
                        this.dataset.clientValidated = ''; 
                        return; 
                    }
                    e.preventDefault();
                    
                    // Ensure a unit type is selected
                    const unitSelected = document.querySelector('#unitTypeRadios input[type="radio"]:checked');
                    if (!unitSelected) {
                        alert('Please select a unit type.');
                        return;
                    }
                    
                    // Append normalized unit_type for backend compatibility
                    const normalized = UNIT_TYPE_MAP[unitSelected.value] || 'per piece';
                    let hidden = this.querySelector('input[name="unit_type"]');
                    if (!hidden) {
                        hidden = document.createElement('input');
                        hidden.type = 'hidden';
                        hidden.name = 'unit_type';
                        this.appendChild(hidden);
                    }
                    hidden.value = normalized;
                    
                    // Collect selected variations into variations[] array
                    this.querySelectorAll('input[type="hidden"][name="variations[]"]').forEach(n => n.remove());
                    const checked = document.querySelectorAll('#unitVariationContainer input[type="checkbox"][name^="variation_attrs["]:checked');
                    checked.forEach(cb => {
                        const name = cb.getAttribute('name') || '';
                        const m = name.match(/^variation_attrs\[(.+)\]\[\]$/);
                        if (!m) return;
                        const attr = m[1];
                        const val = cb.value;
                        const key = `${attr}:${val}`;
                        const vHidden = document.createElement('input');
                        vHidden.type = 'hidden';
                        vHidden.name = 'variations[]';
                        vHidden.value = key;
                        this.appendChild(vHidden);
                    });
                    
                    // Auto-set track_variations if any selection made
                    let trackHidden = this.querySelector('input[name="track_variations"]');
                    if (checked.length > 0) {
                        if (!trackHidden) {
                            trackHidden = document.createElement('input');
                            trackHidden.type = 'hidden';
                            trackHidden.name = 'track_variations';
                            this.appendChild(trackHidden);
                        }
                        trackHidden.value = '1';
                    } else {
                        if (trackHidden) trackHidden.remove();
                    }
                    
                    // Validate price and stock for selected variations
                    let invalid = false;
                    document.querySelectorAll('#variationPriceContainer .col-md-6').forEach(col => {
                        if (col.classList.contains('d-none')) return;
                        const p = col.querySelector('input.var-price');
                        const s = col.querySelector('input.var-stock');
                        const pv = p ? parseFloat(p.value || '0') : 0;
                        const sv = s ? parseInt(s.value || '0', 10) : 0;
                        if ((p && (isNaN(pv) || pv < 0)) || (s && (isNaN(sv) || sv < 0))) { invalid = true; }
                    });
                    if (invalid) {
                        const status = document.getElementById('addFormStatus');
                        if (status) { status.className = 'alert alert-danger'; status.textContent = 'Please provide valid price (>= 0) and stock (>= 0) for selected variations.'; }
                        return;
                    }
                    this.dataset.clientValidated = '1';
                    this.submit();
                });
            }

            $(document).on('click', '.edit-btn', async function() {
                var $btn = $(this);
                var pid = parseInt($btn.data('id') || 0);
                $('#editProductId').val(pid);
                $('#editFormStatus').addClass('visually-hidden').removeClass('alert alert-danger alert-info alert-success').text('');
                $('#editLoading').removeClass('d-none');
                $('#editName').val('');
                $('#editCategory').val('');
                $('#editLocation').val('');
                $('#editDescription').val('');
                document.getElementById('editVariationPriceContainer').innerHTML = '';
                document.getElementById('editUnitVariationContainer').innerHTML = '';
                await reloadUnitTypesFromDB();
                renderUnitTypesInto('editUnitTypeRadios', true);
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'action=get_product&product_id=' + encodeURIComponent(pid) + '&csrf_token=' + encodeURIComponent(CSRF_TOKEN)
                })
                .then(async function(res){
                    const ct = res.headers.get('content-type') || '';
                    if (ct.indexOf('application/json') !== -1) { return res.json(); }
                    const txt = await res.text();
                    throw new Error('Invalid server response: ' + txt.slice(0, 200));
                })
                .then(async function(data){
                    if (!data || !data.success || !data.product) {
                        $('#editFormStatus').removeClass('visually-hidden').addClass('alert alert-danger').text((data && data.message) ? data.message : 'Failed to load product details.');
                        return;
                    }
                    var prod = data.product;
                    $('#editName').val((prod.name || '').toString());
                    $('#editSku').val((prod.sku || '').toString());
                    $('#editCategory').val((prod.category || '').toString());
                    $('#editLocation').val((prod.location || '').toString());
                    $('#editDescription').val((prod.description || '').toString());
                    var normalized = (prod.unit_type || 'per piece').toString().toLowerCase();
                    var selectedCode = null;
                    Object.keys(UNIT_TYPE_MAP).forEach(function(code){ if ((UNIT_TYPE_MAP[code] || '').toLowerCase() === normalized) { selectedCode = code; } });
                    if (selectedCode) {
                        var r = document.getElementById('editUnitCode_' + selectedCode);
                        if (r) { r.checked = true; }
                        await hydrateUnitVariations(selectedCode, true);
                        renderUnitVariationsEdit(selectedCode);
                    }
                    var pmap = {}; var smap = {}; var keys = [];
                    if (Array.isArray(data.variations)) {
                        data.variations.forEach(function(v){
                            var k = (v.variation || '').toString();
                            if (k) { keys.push(k); }
                            if (v.unit_price !== undefined && v.unit_price !== null) { pmap[k] = v.unit_price; }
                            if (v.stock !== undefined && v.stock !== null) { smap[k] = v.stock; }
                        });
                    }
                    window.__editPMap = pmap;
                    window.__editSMap = smap;
                    keys.forEach(function(k){
                        var parts = k.split(':');
                        if (parts.length === 2) {
                            var attr = parts[0];
                            var val = parts[1];
                            var sel = '#editUnitVariationContainer input[type="checkbox"][name="variation_attrs['+CSS.escape(attr)+'][]"][value="'+CSS.escape(val)+'"]';
                            var cb = document.querySelector(sel);
                            if (cb) { cb.checked = true; cb.dispatchEvent(new Event('change', { bubbles: true })); }
                        }
                    });
                })
                .catch(function(err){
                    $('#editFormStatus').removeClass('visually-hidden').addClass('alert alert-danger').text('Error loading product: ' + (err && err.message ? err.message : 'Unknown error'));
                })
                .finally(function(){
                    $('#editLoading').addClass('d-none');
                });
            });

            $('#editProductForm').on('submit', function(e){
                var unitSelected = document.querySelector('#editUnitTypeRadios input[type="radio"]:checked');
                if (!unitSelected) { e.preventDefault(); $('#editFormStatus').removeClass('visually-hidden').addClass('alert alert-danger').text('Please select a unit type.'); return; }
                var normalized = UNIT_TYPE_MAP[unitSelected.value] || 'per piece';
                var hidden = this.querySelector('input[name="unit_type"]');
                if (!hidden) { hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'unit_type'; this.appendChild(hidden); }
                hidden.value = normalized;
                this.querySelectorAll('input[type="hidden"][name="variations[]"]').forEach(function(n){ n.remove(); });
                var checked = document.querySelectorAll('#editUnitVariationContainer input[type="checkbox"][name^="variation_attrs["]:checked');
                checked.forEach(function(cb){
                    var name = cb.getAttribute('name') || '';
                    var m = name.match(/^variation_attrs\[(.+)\]\[\]$/);
                    if (!m) return;
                    var attr = m[1];
                    var val = cb.value;
                    var key = attr + ':' + val;
                    var vHidden = document.createElement('input');
                    vHidden.type = 'hidden';
                    vHidden.name = 'variations[]';
                    vHidden.value = key;
                    document.getElementById('editProductForm').appendChild(vHidden);
                });
                var trackHidden = this.querySelector('input[name="track_variations"]');
                if (checked.length > 0) { if (!trackHidden) { trackHidden = document.createElement('input'); trackHidden.type = 'hidden'; trackHidden.name = 'track_variations'; this.appendChild(trackHidden); } trackHidden.value = '1'; } else { if (trackHidden) trackHidden.remove(); }
                var invalid = false;
                document.querySelectorAll('#editVariationPriceContainer .col-md-6').forEach(function(col){
                    if (col.classList.contains('d-none')) return;
                    var p = col.querySelector('input.var-price');
                    var s = col.querySelector('input.var-stock');
                    var pv = p ? parseFloat(p.value || '0') : 0;
                    var sv = s ? parseInt(s.value || '0', 10) : 0;
                    if (isNaN(pv) || pv < 0 || isNaN(sv) || sv < 0) { invalid = true; }
                });
                if (invalid) { e.preventDefault(); $('#editFormStatus').removeClass('visually-hidden').addClass('alert alert-danger').text('Please provide valid price (>= 0) and stock (>= 0) for selected variations.'); return; }
                var $submitBtn = $(this).find('button[type="submit"]');
                if ($submitBtn.length) { $submitBtn.prop('disabled', true).prepend('<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>'); }
            });
        });
    </script>
</body>
</html>


