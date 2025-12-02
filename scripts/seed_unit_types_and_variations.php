<?php
// Seed unit_types and unit_type_variations based on lib/unit_variations.php
// Run from project root:
//   php scripts/seed_unit_types_and_variations.php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/unit_type.php';
require_once __DIR__ . '/../models/unit_type_variation.php';
require_once __DIR__ . '/../lib/unit_variations.php';

echo "Seeding unit types and variations...\n";

try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $unitTypeModel = new UnitType($db);
    $variationModel = new UnitTypeVariation($db);

    // 1) Seed unit_types from UNIT_TYPE_CODE_MAP
    // Map of code => human name (strip leading 'per ')
    global $UNIT_TYPE_CODE_MAP, $UNIT_VARIATION_OPTIONS;

    $codeToId = [];

    foreach ($UNIT_TYPE_CODE_MAP as $code => $label) {
        $name = $label;
        if (stripos($name, 'per ') === 0) {
            $name = trim(substr($name, 4));
        }

        // Create unit type if not exists (by code)
        $existing = $unitTypeModel->getByCode($code);
        if ($existing && (int)$existing['is_deleted'] === 0) {
            $codeToId[$code] = (int)$existing['id'];
            echo "unit_types: keeping existing code '{$code}' (id={$existing['id']})\n";
            continue;
        }

        if ($existing && (int)$existing['is_deleted'] === 1) {
            // Hard delete soft-deleted row to avoid unique conflicts, then recreate
            $unitTypeModel->deleteHard((int)$existing['id']);
        }

        $id = $unitTypeModel->create($code, $name, null, null);
        if ($id === false) {
            echo "unit_types: FAILED to create code '{$code}'\n";
            continue;
        }
        $newId = is_int($id) ? $id : (int)$db->lastInsertId();
        if ($newId <= 0 && $existing) {
            $newId = (int)$existing['id'];
        }

        $codeToId[$code] = $newId;
        echo "unit_types: created code '{$code}' (id={$newId}, name='{$name}')\n";
    }

    // 2) Seed unit_type_variations from UNIT_VARIATION_OPTIONS
    foreach ($UNIT_VARIATION_OPTIONS as $code => $attrs) {
        if (!isset($codeToId[$code])) {
            echo "unit_type_variations: skipping '{$code}' (no unit_type id)\n";
            continue;
        }
        $unitTypeId = $codeToId[$code];

        foreach ($attrs as $attrName => $values) {
            foreach ($values as $val) {
                $attrName = trim((string)$attrName);
                $val = trim((string)$val);
                if ($attrName === '' || $val === '') {
                    continue;
                }

                // Skip if already exists (by unique combo)
                $existing = $variationModel->getByUnique($unitTypeId, $attrName, $val);
                if ($existing && (int)$existing['is_deleted'] === 0) {
                    echo "unit_type_variations: exists for code '{$code}' ({$attrName}: {$val})\n";
                    continue;
                }
                if ($existing && (int)$existing['is_deleted'] === 1) {
                    $variationModel->deleteHard((int)$existing['id']);
                }

                $createdId = $variationModel->create($unitTypeId, $attrName, $val, null, null);
                if ($createdId === false) {
                    echo "unit_type_variations: FAILED for code '{$code}' ({$attrName}: {$val})\n";
                    continue;
                }
                echo "unit_type_variations: added for code '{$code}' ({$attrName}: {$val})\n";
            }
        }
    }

    echo "Done seeding unit types and variations.\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}


