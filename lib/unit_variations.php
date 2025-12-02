<?php
// Shared unit type codes and variation attribute/value mappings

$UNIT_TYPE_CODE_MAP = [
    // base hardware units
    'pc'   => 'per piece',
    'set'  => 'per set',
    'box'  => 'per box',
    'pack' => 'per pack',
    'bag'  => 'per bag',
    'roll' => 'per roll',
    'bar'  => 'per bar',
    'sheet'=> 'per sheet',

    // length / area / volume
    'm'    => 'per meter',
    'cm'   => 'per centimeter',
    'mm'   => 'per millimeter',
    'sqm'  => 'per square meter',
    'L'    => 'per liter',
    'ml'   => 'per milliliter',
    'gal'  => 'per gallon',

    // weight
    'kg'   => 'per kilo',
    'g'    => 'per gram',

    // packaging / containers
    'tube' => 'per tube',
    'btl'  => 'per bottle',
    'can'  => 'per can',
    'sack' => 'per sack',
    'pail' => 'per pail',
    'drum' => 'per drum',

    // piece-count based
    'doz'  => 'per dozen',
    'pair' => 'per pair',
];

// Attribute groups and sample options per unit type
$UNIT_VARIATION_OPTIONS = [
    'pc' => [
        'Size' => ['Small','Medium','Large'],
        'Type' => ['Claw Hammer','Sledge Hammer'],
        'Brand' => ['Generic','ProTools']
    ],
    'set' => [
        'Size' => ['Small','Medium','Large'],
        'Type' => ['Wrench Set','Screwdriver Set'],
        'Brand' => ['Generic','ProTools']
    ],
    'box' => [
        'Quantity' => ['10','20','50'],
        'Size' => ['Small','Medium','Large']
    ],
    'pack' => [
        'Quantity' => ['5','10','20'],
        'Size' => ['Small','Medium','Large']
    ],
    'bag' => [
        'Brand' => ['Generic','Premium'],
        'Type' => ['Sand','Cement']
    ],
    'roll' => [
        'Length' => ['5m','10m','20m'],
        'Thickness' => ['1mm','2mm','3mm']
    ],
    'bar' => [
        'Size' => ['10mm','12mm','16mm']
    ],
    'sheet' => [
        'Thickness' => ['0.5mm','1mm','2mm'],
        'Size' => ['2x4','4x8'],
        'Type' => ['Plywood','Metal']
    ],
    'm' => [
        'Length' => ['1m','2m','3m','6m'],
        'Diameter' => ['10mm','12mm','16mm','20mm','25mm']
    ],
    'cm' => [
        'Length' => ['10cm','20cm','30cm','60cm'],
    ],
    'mm' => [
        'Thickness' => ['0.5mm','1mm','1.2mm','1.5mm','2mm'],
    ],
    'sqm' => [
        'Area' => ['1sqm','2sqm','4sqm'],
        'Thickness' => ['1mm','2mm','3mm'],
    ],
    'L' => [
        'Color' => ['White','Red','Blue'],
        'Brand' => ['Acme Paint','ProCoat'],
        'Finish' => ['Matte','Gloss']
    ],
    'ml' => [
        'Size' => ['250ml','500ml','750ml','1000ml'],
        'Type' => ['Glue','Solvent','Chemical'],
    ],
    'gal' => [
        'Color' => ['White','Red','Blue'],
        'Brand' => ['Acme Paint','ProCoat'],
        'Finish' => ['Matte','Gloss']
    ],
    'kg' => [
        'Type' => ['Nails','Screws','Bolts'],
        'Grade' => ['A','B','C'],
    ],
    'g' => [
        'Type' => ['Adhesive','Sealant'],
    ],
    'tube' => [
        'Size' => ['1/2"','1"','2"'],
        'Material' => ['PVC','Steel']
    ],
    'btl' => [
        'Size' => ['500ml','1L','2L'],
        'Type' => ['Water','Chemical']
    ],
    'can' => [
        'Size' => ['Small','Medium','Large'],
        'Color' => ['Silver','Black'],
        'Brand' => ['Generic','BrandX']
    ],
    'sack' => [
        'Type' => ['Sand','Cement'],
        'Material' => ['Jute','Plastic']
    ],
    'pail' => [
        'Size' => ['1L','4L','16L'],
        'Type' => ['Paint','Primer','Chemical'],
    ],
    'drum' => [
        'Size' => ['20L','200L'],
        'Type' => ['Oil','Chemical'],
    ],
    'doz' => [
        'Item' => ['Bulb','Hook','Screw','Nail'],
    ],
    'pair' => [
        'Size' => ['Small','Medium','Large'],
        'Type' => ['Gloves','Hinges','Locks'],
    ],
];

function unit_code_to_type($code) {
    global $UNIT_TYPE_CODE_MAP;
    return $UNIT_TYPE_CODE_MAP[$code] ?? null;
}

function get_unit_variation_options($code) {
    global $UNIT_VARIATION_OPTIONS;
    return $UNIT_VARIATION_OPTIONS[$code] ?? [];
}

function get_unit_type_id(PDO $db, string $code) {
    try {
        $stmt = $db->prepare("SELECT id FROM unit_types WHERE code = :c AND COALESCE(is_deleted,0)=0 LIMIT 1");
        $stmt->execute([':c' => $code]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    } catch (Throwable $e) {
        return null;
    }
}

function get_db_unit_variation_options(PDO $db, string $code) {
    $id = get_unit_type_id($db, $code);
    if (!$id) { return []; }
    try {
        require_once __DIR__ . '/../models/unit_type_variation.php';
        $utv = new UnitTypeVariation($db);
        $rows = $utv->readByUnitType($id, false);
        if (!is_array($rows) || empty($rows)) { return []; }
        $map = [];
        foreach ($rows as $r) {
            $a = isset($r['attribute']) ? (string)$r['attribute'] : '';
            $v = isset($r['value']) ? (string)$r['value'] : '';
            if ($a === '' || $v === '') { continue; }
            if (!isset($map[$a])) { $map[$a] = []; }
            $map[$a][] = $v;
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

function normalize_unit_type_from_code(PDO $db, string $code) {
    try {
        $stmt = $db->prepare("SELECT name FROM unit_types WHERE code = :c AND COALESCE(is_deleted,0)=0 LIMIT 1");
        $stmt->execute([':c' => $code]);
        $name = $stmt->fetchColumn();
        if (!$name) { return unit_code_to_type($code); }
        return 'per ' . strtolower(trim((string)$name));
    } catch (Throwable $e) {
        return unit_code_to_type($code);
    }
}

function validate_variation_key(PDO $db, string $unit_type_code, string $vk, array $existingKeys = []) {
    $vk = (string)$vk;
    $parts = explode(':', $vk, 2);
    $attr = isset($parts[0]) ? trim($parts[0]) : '';
    $val = isset($parts[1]) ? trim($parts[1]) : '';
    if ($attr === '' || $val === '') { return false; }
    if (strlen($attr) > 64 || strlen($val) > 128) { return false; }
    if (!preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $attr)) { return false; }
    if (!preg_match('/^[A-Za-z0-9 _\-\.\/"\']+$/', $val)) { return false; }
    $dbOpts = get_db_unit_variation_options($db, $unit_type_code);
    $fallbackOpts = get_unit_variation_options($unit_type_code);
    $attrs = array_unique(array_merge(array_keys($dbOpts), array_keys($fallbackOpts)));
    if (!in_array($attr, $attrs, true)) { return false; }
    if (isset($dbOpts[$attr]) && in_array($val, $dbOpts[$attr], true)) { return true; }
    if (isset($fallbackOpts[$attr]) && in_array($val, $fallbackOpts[$attr], true)) { return true; }
    if (!empty($existingKeys) && in_array($vk, $existingKeys, true)) { return true; }
    return true;
}