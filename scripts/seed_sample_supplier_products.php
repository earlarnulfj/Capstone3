<?php
// Seed ~100 sample hardware store products for a supplier so they appear in supplier/products.php
// Run from project root:
//   php scripts/seed_sample_supplier_products.php
//
// You can change $SUPPLIER_ID below if needed.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/supplier_catalog.php';
require_once __DIR__ . '/../models/supplier_product_variation.php';
require_once __DIR__ . '/../models/supplier.php';
require_once __DIR__ . '/../lib/unit_variations.php';

echo "Seeding sample supplier products...\n";

// Change this if you want to seed for a different supplier
$SUPPLIER_ID = 1;

try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Verify supplier exists (or pick the first active one)
    $stmt = $db->prepare("SELECT id FROM suppliers WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $SUPPLIER_ID]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $alt = $db->query("SELECT id FROM suppliers WHERE status = 'active' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$alt) {
            throw new RuntimeException("No supplier found (id={$SUPPLIER_ID}). Please create a supplier first.");
        }
        $SUPPLIER_ID = (int)$alt['id'];
        echo "Supplier id {$SUPPLIER_ID} selected (first active supplier).\n";
    } else {
        echo "Using supplier id {$SUPPLIER_ID}.\n";
    }

    $catalogModel = new SupplierCatalog($db);
    $varModel     = new SupplierProductVariation($db);

    // Load available unit types from DB (codes must match what we seeded earlier)
    $unitStmt = $db->query("SELECT code, name FROM unit_types WHERE COALESCE(is_deleted,0)=0 ORDER BY code");
    $unitTypes = $unitStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($unitTypes)) {
        throw new RuntimeException("No unit types found. Run scripts/seed_unit_types_and_variations.php first.");
    }

    $unitCodes = array_column($unitTypes, 'code');

    // Sample product templates (will be reused and slightly varied to reach 100 products)
    $templates = [
        ['name' => 'Hammer',                'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Screwdriver Set',       'category' => 'Tools',        'unit_code' => 'set'],
        ['name' => 'Nails',                 'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Concrete Nails',        'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Umbrella Nails',        'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Common Wire Nails',     'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Roofing Screws',        'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Wood Screws',           'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Metal Screws',          'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Expansion Bolts',       'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Anchor Bolts',          'category' => 'Fasteners',    'unit_code' => 'kg'],
        ['name' => 'Steel Bar',             'category' => 'Construction', 'unit_code' => 'm'],
        ['name' => 'GI Wire',               'category' => 'Construction', 'unit_code' => 'kg'],
        ['name' => 'Tie Wire',              'category' => 'Construction', 'unit_code' => 'kg'],
        ['name' => 'Cement',                'category' => 'Construction', 'unit_code' => 'sack'],
        ['name' => 'Sand',                  'category' => 'Construction', 'unit_code' => 'sack'],
        ['name' => 'Gravel',                'category' => 'Construction', 'unit_code' => 'sack'],
        ['name' => 'Hollow Blocks',         'category' => 'Construction', 'unit_code' => 'pc'],
        ['name' => 'Plywood',               'category' => 'Construction', 'unit_code' => 'sheet'],
        ['name' => 'Marine Plywood',        'category' => 'Construction', 'unit_code' => 'sheet'],
        ['name' => 'Coco Lumber',           'category' => 'Construction', 'unit_code' => 'm'],
        ['name' => 'Hardiflex Board',       'category' => 'Construction', 'unit_code' => 'sheet'],
        ['name' => 'PVC Pipe',              'category' => 'Plumbing',     'unit_code' => 'm'],
        ['name' => 'GI Pipe',               'category' => 'Plumbing',     'unit_code' => 'm'],
        ['name' => 'Elbow Fitting',         'category' => 'Plumbing',     'unit_code' => 'pc'],
        ['name' => 'Tee Fitting',           'category' => 'Plumbing',     'unit_code' => 'pc'],
        ['name' => 'Gate Valve',            'category' => 'Plumbing',     'unit_code' => 'pc'],
        ['name' => 'Ball Valve',            'category' => 'Plumbing',     'unit_code' => 'pc'],
        ['name' => 'Paint (Interior)',      'category' => 'Paints',       'unit_code' => 'gal'],
        ['name' => 'Paint (Exterior)',      'category' => 'Paints',       'unit_code' => 'gal'],
        ['name' => 'Primer',                'category' => 'Paints',       'unit_code' => 'gal'],
        ['name' => 'Enamel Paint',          'category' => 'Paints',       'unit_code' => 'L'],
        ['name' => 'Roof Paint',            'category' => 'Paints',       'unit_code' => 'gal'],
        ['name' => 'Paint Thinner',         'category' => 'Paints',       'unit_code' => 'L'],
        ['name' => 'Paint Roller',          'category' => 'Paints',       'unit_code' => 'pc'],
        ['name' => 'Paint Brush',           'category' => 'Paints',       'unit_code' => 'pc'],
        ['name' => 'Electrical Tape',       'category' => 'Electrical',   'unit_code' => 'pc'],
        ['name' => 'Electrical Wire',       'category' => 'Electrical',   'unit_code' => 'm'],
        ['name' => 'Outlet',                'category' => 'Electrical',   'unit_code' => 'pc'],
        ['name' => 'Switch',                'category' => 'Electrical',   'unit_code' => 'pc'],
        ['name' => 'Breaker',               'category' => 'Electrical',   'unit_code' => 'pc'],
        ['name' => 'LED Bulb',              'category' => 'Electrical',   'unit_code' => 'doz'],
        ['name' => 'Door Lockset',          'category' => 'Hardware',     'unit_code' => 'set'],
        ['name' => 'Door Hinge',            'category' => 'Hardware',     'unit_code' => 'pair'],
        ['name' => 'Padlock',               'category' => 'Hardware',     'unit_code' => 'pc'],
        ['name' => 'Door Knob',             'category' => 'Hardware',     'unit_code' => 'set'],
        ['name' => 'Sliding Window Rollers','category' => 'Hardware',     'unit_code' => 'set'],
        ['name' => 'Caulking Gun',          'category' => 'Hardware',     'unit_code' => 'pc'],
        ['name' => 'Sealant',               'category' => 'Hardware',     'unit_code' => 'tube'],
        ['name' => 'Silicone Sealant',      'category' => 'Hardware',     'unit_code' => 'tube'],
        ['name' => 'Glass Cutter',          'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Measuring Tape',        'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Wrench Set',            'category' => 'Tools',        'unit_code' => 'set'],
        ['name' => 'Pliers',                'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Adjustable Wrench',     'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Angle Grinder',         'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Electric Drill',        'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Cutting Disk',          'category' => 'Tools',        'unit_code' => 'pc'],
        ['name' => 'Safety Gloves',         'category' => 'Safety',       'unit_code' => 'pair'],
        ['name' => 'Safety Goggles',        'category' => 'Safety',       'unit_code' => 'pc'],
        ['name' => 'Hard Hat',              'category' => 'Safety',       'unit_code' => 'pc'],
        ['name' => 'Safety Shoes',          'category' => 'Safety',       'unit_code' => 'pair'],
    ];

    // Ensure template unit codes exist in DB; fall back to any available code
    foreach ($templates as &$tpl) {
        if (!in_array($tpl['unit_code'], $unitCodes, true)) {
            // fallback to first available unit code
            $tpl['unit_code'] = $unitCodes[0];
        }
    }
    unset($tpl);

    $TOTAL_PRODUCTS = 100;
    $createdCount = 0;

    for ($i = 0; $i < $TOTAL_PRODUCTS; $i++) {
        $tpl = $templates[$i % count($templates)];
        $index = intdiv($i, count($templates)) + 1;

        $nameBase = $tpl['name'];
        $name = $index > 1 ? "{$nameBase} ({$index})" : $nameBase;
        $category = $tpl['category'];
        $unitCode = $tpl['unit_code'];

        // Build a reasonably unique SKU per supplier
        $baseSku = strtoupper(preg_replace('/[^A-Z0-9]/', '', substr($nameBase, 0, 8))) ?: 'ITEM';
        $baseSku .= '-' . sprintf('%03d', $i + 1);
        $sku = $catalogModel->generateUniqueSkuForSupplier($baseSku, $SUPPLIER_ID);

        // Normalize unit_type string from code (e.g., "per kilo")
        $unitTypeLabel = normalize_unit_type_from_code($db, $unitCode) ?? ($GLOBALS['UNIT_TYPE_CODE_MAP'][$unitCode] ?? 'per piece');

        // Simple description and location
        $description = $nameBase . ' for hardware/construction use.';
        $location = 'Aisle ' . chr(ord('A') + ($i % 5)) . ', Shelf ' . (1 + ($i % 4));

        // Basic pricing/stock
        $basePrice = 50 + ($i % 20) * 5; // 50, 55, 60, ...
        if (in_array($category, ['Paints', 'Electrical'], true)) {
            $basePrice += 50;
        }
        if (in_array($category, ['Construction'], true)) {
            $basePrice += 30;
        }
        $stock = 10 + ($i % 15); // 10–24
        $reorder = 5 + ($i % 6); // 5–10

        $db->beginTransaction();
        try {
            // Create catalog row
            $catalogModel->sku                = $sku;
            $catalogModel->name               = $name;
            $catalogModel->description        = $description;
            $catalogModel->category           = $category;
            $catalogModel->unit_price         = $basePrice;
            $catalogModel->unit_type          = $unitTypeLabel;
            $catalogModel->supplier_quantity  = $stock;
            $catalogModel->reorder_threshold  = $reorder;
            $catalogModel->location           = $location;
            $catalogModel->image_path         = null;
            $catalogModel->image_url          = null;

            if (!$catalogModel->createForSupplier($SUPPLIER_ID)) {
                $db->rollBack();
                echo "Skip product (duplicate SKU): {$sku}\n";
                continue;
            }

            $productId = (int)$db->lastInsertId();
            if ($productId <= 0) {
                $productId = (int)$db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
            }

            // Create one or two sample variations using available attributes
            $optsMap = get_db_unit_variation_options($db, $unitCode);
            if (empty($optsMap)) {
                $optsMap = get_unit_variation_options($unitCode);
            }

            $totalVarStock = 0;
            $minVarPrice = null;

            if (!empty($optsMap)) {
                $attrs = array_keys($optsMap);
                // Build up to 2 variations per product
                $varCount = min(2, count($attrs));
                for ($v = 0; $v < $varCount; $v++) {
                    $attr = $attrs[$v];
                    $values = $optsMap[$attr] ?? [];
                    if (empty($values)) { continue; }
                    $val = $values[$i % count($values)];
                    $key = $attr . ':' . $val;
                    $vStock = $stock - $v * 2;
                    if ($vStock < 1) { $vStock = 1; }
                    $vPrice = $basePrice + $v * 5;
                    $varModel->createVariant($productId, $key, $unitTypeLabel, $vStock, $vPrice);
                    $totalVarStock += $vStock;
                    if ($minVarPrice === null || $vPrice < $minVarPrice) {
                        $minVarPrice = $vPrice;
                    }
                }
            }

            // Update supplier_quantity and base unit_price based on variations
            if ($totalVarStock > 0) {
                $up = $db->prepare("UPDATE supplier_catalog SET supplier_quantity = :q, unit_price = :p WHERE id = :id");
                $up->execute([
                    ':q' => $totalVarStock,
                    ':p' => $minVarPrice ?? $basePrice,
                    ':id'=> $productId
                ]);
            }

            $db->commit();
            $createdCount++;
            echo "Created product #{$createdCount}: [{$sku}] {$name} ({$category}, {$unitTypeLabel})\n";
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            echo "Error creating product {$name}: " . $e->getMessage() . "\n";
        }
    }

    echo "Done. Created {$createdCount} sample products for supplier id {$SUPPLIER_ID}.\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}


