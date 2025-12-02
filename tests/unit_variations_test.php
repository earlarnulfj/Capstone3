<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/unit_type.php';
require_once __DIR__ . '/../models/unit_type_variation.php';
require_once __DIR__ . '/../lib/unit_variations.php';

header('Content-Type: text/plain; charset=utf-8');
function out($m){ echo $m . "\n"; }

try {
    $db = (new Database())->getConnection();
    $ut = new UnitType($db);
    $uv = new UnitTypeVariation($db);

    // Ensure test unit type exists
    $code = 'tst';
    $name = 'TestUnit';
    $row = $ut->getByCode($code);
    if (!$row) {
        $id = $ut->create($code, $name);
        if (!$id) { out('ERR: create unit type'); exit(1); }
        out('unit_create_ok');
    } else {
        out('unit_exists_ok');
    }
    $utId = (int)($ut->getByCode($code)['id'] ?? 0);
    if ($utId <= 0) { out('ERR: unit id'); exit(1); }

    // Clean previous test variations
    $db->exec("DELETE FROM unit_type_variations WHERE unit_type_id = $utId");
    out('cleanup_ok');

    // Add variations
    $ok1 = $uv->create($utId, 'Color', 'Red');
    $ok2 = $uv->create($utId, 'Color', 'Blue');
    $ok3 = $uv->create($utId, 'Size', 'Small');
    $ok4 = $uv->create($utId, 'Size', 'Medium');
    if (!$ok1 || !$ok2 || !$ok3 || !$ok4) { out('ERR: create variations'); exit(1); }
    out('create_variations_ok');

    // Retrieve via helper used by UI hydration
    $map = get_db_unit_variation_options($db, $code);
    $color = $map['Color'] ?? [];
    $size = $map['Size'] ?? [];
    if (!(in_array('Red', $color, true) && in_array('Blue', $color, true))) { out('ERR: color retrieval'); exit(1); }
    if (!(in_array('Small', $size, true) && in_array('Medium', $size, true))) { out('ERR: size retrieval'); exit(1); }
    out('retrieval_ok');

    // Duplicate prevention
    $dup = $uv->getByUnique($utId, 'Color', 'Red');
    if (!$dup) { out('ERR: getByUnique'); exit(1); }
    $dupId = (int)($dup['id'] ?? 0);
    $dupRes = $uv->create($utId, 'Color', 'Red');
    if ($dupRes) { out('ERR: duplicate allowed'); exit(1); }
    out('duplicate_prevent_ok');

    // Rename option
    $ren = $uv->renameValue($utId, 'Color', 'Red', 'Crimson');
    if (!$ren) { out('ERR: rename'); exit(1); }
    $map2 = get_db_unit_variation_options($db, $code);
    $color2 = $map2['Color'] ?? [];
    if (!in_array('Crimson', $color2, true) || in_array('Red', $color2, true)) { out('ERR: rename check'); exit(1); }
    out('rename_ok');

    out('ALL_OK');
    exit(0);
} catch (Throwable $t) {
    out('ERR: ' . $t->getMessage());
    exit(1);
}