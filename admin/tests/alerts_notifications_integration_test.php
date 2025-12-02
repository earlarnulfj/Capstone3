<?php
include_once '../../config/session.php';
require_once '../../config/database.php';
require_once '../../models/notification.php';
require_once '../../models/alert_log.php';
require_once '../../models/inventory.php';
function ensureAlertNotificationsTest(PDO $db, Notification $notification, array $activeAlerts): array {
    $created = 0; $errors = [];
    foreach ($activeAlerts as $row) {
        if (($row['alert_type'] ?? '') !== 'out_of_stock') { continue; }
        $invId = (int)($row['inventory_id'] ?? 0);
        if ($invId <= 0) { continue; }
        $variationKey = $row['variation'] ?? null;
        $aid = 0;
        try {
            if ($variationKey) {
                $s = $db->prepare("SELECT id FROM alert_logs WHERE inventory_id = :inv AND alert_type = 'out_of_stock' AND is_resolved = 0 AND (variation = :var OR (variation IS NULL AND :var IS NULL)) ORDER BY alert_date DESC LIMIT 1");
                $s->execute([':inv' => $invId, ':var' => $variationKey]);
            } else {
                $s = $db->prepare("SELECT id FROM alert_logs WHERE inventory_id = :inv AND alert_type = 'out_of_stock' AND is_resolved = 0 ORDER BY alert_date DESC LIMIT 1");
                $s->execute([':inv' => $invId]);
            }
            $aid = (int)($s->fetchColumn() ?: 0);
        } catch (Throwable $e) { $aid = 0; }
        if ($aid <= 0) { continue; }
        try {
            $chk = $db->prepare("SELECT 1 FROM notifications WHERE recipient_type = 'management' AND recipient_id = 1 AND alert_id = :aid AND type IN ('out_of_stock','out_of_stock_alert') LIMIT 1");
            $chk->execute([':aid' => $aid]);
            $exists = (bool)$chk->fetchColumn();
            if ($exists) { continue; }
        } catch (Throwable $e) {}
        $itemName = $row['item_name'] ?? 'Item';
        $variationDisplay = $variationKey ? $variationKey : 'Base Stock';
        $notification->type = 'out_of_stock';
        $notification->channel = 'web';
        $notification->recipient_type = 'management';
        $notification->recipient_id = 1;
        $notification->order_id = null;
        $notification->alert_id = $aid;
        $notification->message = "Out of stock: {$itemName} ({$variationDisplay})";
        $notification->status = 'unread';
        try { $nid = $notification->create(); if ($nid) { $created++; } } catch (Throwable $e) { $errors[] = $e->getMessage(); }
    }
    return ['created' => $created, 'errors' => $errors];
}

if (empty($_SESSION['admin']['user_id'])) {
    echo 'Unauthorized';
    exit();
}
if (($_SESSION['admin']['role'] ?? null) !== 'management') {
    echo 'Forbidden';
    exit();
}

$db = (new Database())->getConnection();
$notification = new Notification($db);
$alertLog = new AlertLog($db);
$inventory = new Inventory($db);

$results = [];

function assertTrue($cond, $label, &$results) { $results[] = [$label, $cond ? 'PASS' : 'FAIL']; }
function cleanupTestData(PDO $db) {
    try {
        $db->exec("DELETE FROM notifications WHERE message LIKE 'Out of stock:%' OR message LIKE 'Low stock:%'");
        $db->exec("DELETE FROM alert_logs WHERE notes LIKE 'TEST_INTEGRATION' OR (variation IS NULL AND is_resolved = 0 AND alert_type IN ('out_of_stock','low_stock'))");
        $db->exec("DELETE FROM inventory WHERE name LIKE 'TEST ITEM INTEGRATION%'");
    } catch (Throwable $e) {}
}

cleanupTestData($db);

try {
    $stmt = $db->prepare("INSERT INTO inventory (name, quantity, reorder_threshold, is_deleted) VALUES (:name, :qty, :thr, 0)");
    $stmt->execute([':name' => 'TEST ITEM INTEGRATION', ':qty' => 0, ':thr' => 5]);
    $invId = (int)$db->lastInsertId();

$aid = $alertLog->createSpecific($invId, 'out_of_stock', null);
    assertTrue($aid > 0, 'Create out_of_stock alert', $results);

    $activeAlerts = [[
        'inventory_id' => $invId,
        'item_name' => 'TEST ITEM INTEGRATION',
        'variation' => null,
        'alert_type' => 'out_of_stock'
    ]];

    $sync = ensureAlertNotificationsTest($db, $notification, $activeAlerts);
    assertTrue(($sync['created'] ?? 0) > 0, 'Sync emits notification from Active Stock Alerts', $results);

    $check = $db->prepare("SELECT COUNT(*) FROM notifications WHERE alert_id = :aid AND type IN ('out_of_stock','out_of_stock_alert')");
    $check->execute([':aid' => $aid]);
    $count = (int)$check->fetchColumn();
    assertTrue($count > 0, 'Notification created for out_of_stock alert', $results);

    $alertLog->updateStatus($aid, 1);
    $upd = $db->prepare("SELECT COUNT(*) FROM notifications WHERE alert_id = :aid AND status = 'read'");
    $upd->execute([':aid' => $aid]);
    $readCount = (int)$upd->fetchColumn();
    assertTrue($readCount > 0, 'Resolving alert marks notifications read', $results);

    $stmt = $db->prepare("UPDATE inventory SET quantity = 2 WHERE id = :id");
    $stmt->execute([':id' => $invId]);
    $aid2 = $alertLog->createSpecific($invId, 'low_stock', null);
    $activeAlerts2 = [[
        'inventory_id' => $invId,
        'item_name' => 'TEST ITEM INTEGRATION',
        'variation' => null,
        'alert_type' => 'low_stock'
    ]];
    $sync2 = ensureAlertNotificationsTest($db, $notification, $activeAlerts2);
    assertTrue(($sync2['created'] ?? 0) === 0, 'No notification emitted for low_stock', $results);

} catch (Throwable $e) {
    $results[] = ['Unexpected error', 'FAIL: ' . $e->getMessage()];
}

header('Content-Type: text/plain');
foreach ($results as $r) { echo $r[0] . ': ' . $r[1] . "\n"; }