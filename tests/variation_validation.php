<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/unit_variations.php';

$db = (new Database())->getConnection();
$code = 'pc';
$failures = [];

function assertTrue($cond, $name, &$failures) { if (!$cond) { $failures[] = $name; } }
function assertFalse($cond, $name, &$failures) { if ($cond) { $failures[] = $name; } }

$existing = [];

assertTrue(validate_variation_key($db, $code, 'Type:Standard', $existing), 'pc Type:Standard valid', $failures);
assertTrue(validate_variation_key($db, $code, 'Size:Large', $existing), 'pc Size:Large valid', $failures);
assertTrue(validate_variation_key($db, $code, 'Brand:ProTools', $existing), 'pc Brand:ProTools valid', $failures);

assertFalse(validate_variation_key($db, $code, 'Type:', $existing), 'pc Type empty invalid', $failures);
assertFalse(validate_variation_key($db, $code, ':Standard', $existing), 'pc attr empty invalid', $failures);
assertFalse(validate_variation_key($db, $code, 'Unknown:Value', $existing), 'pc unknown attr invalid', $failures);

if (!empty($failures)) {
    echo json_encode(['status' => 'fail', 'failures' => $failures]);
    exit(1);
}
echo json_encode(['status' => 'ok']);