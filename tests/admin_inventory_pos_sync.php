<?php
require_once __DIR__ . '/../config/database.php';

$db = (new Database())->getConnection();
$db->query('SELECT 1');

function getAnyInventory(PDO $db){
    $stmt = $db->query("SELECT id, name, category FROM inventory WHERE COALESCE(is_deleted,0)=0 ORDER BY last_updated DESC, id DESC LIMIT 1");
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function getOrdersCounts(PDO $db){
    $orders = (int)$db->query("SELECT COUNT(*) FROM orders")->fetchColumn();
    $adminOrders = (int)$db->query("SELECT COUNT(*) FROM admin_orders")->fetchColumn();
    return [$orders, $adminOrders];
}

$item = getAnyInventory($db);
if(!$item){
    echo json_encode(['status'=>'skip','reason'=>'no inventory rows']);
    exit(0);
}

$id = (int)$item['id'];
$origName = (string)$item['name'];
$origCat = (string)$item['category'];
$newName = $origName . ' [upd-' . substr(sha1((string)microtime(true)),0,6) . ']';
$newCat = $origCat !== '' ? ($origCat . '-upd') : 'updated-cat';

list($ordersBefore, $adminOrdersBefore) = getOrdersCounts($db);

// Update inventory directly (mimic admin edit)
$upd = $db->prepare("UPDATE inventory SET name = :n, category = :c, last_updated = NOW() WHERE id = :id");
$upd->execute([':n'=>$newName, ':c'=>$newCat, ':id'=>$id]);

$start = microtime(true);
$chk = $db->prepare('SELECT name, category FROM inventory WHERE id = :id');
$chk->execute([':id'=>$id]);
$rowNow = $chk->fetch(PDO::FETCH_ASSOC) ?: [];
$elapsedMs = (int)round((microtime(true)-$start)*1000);

$okRealtime = $elapsedMs <= 1000;
$okName = ($rowNow['name'] ?? '') === $newName;
$okCat = ($rowNow['category'] ?? '') === $newCat;

list($ordersAfter, $adminOrdersAfter) = getOrdersCounts($db);
$ordersUnchanged = ($ordersBefore === $ordersAfter) && ($adminOrdersBefore === $adminOrdersAfter);

// Revert to original
$db->prepare("UPDATE inventory SET name = :n, category = :c WHERE id = :id")
   ->execute([':n'=>$origName, ':c'=>$origCat, ':id'=>$id]);

$result = [
    'status' => ($okRealtime && $okName && $okCat && $ordersUnchanged) ? 'ok' : 'fail',
    'elapsed_ms' => $elapsedMs,
    'name_ok' => $okName,
    'category_ok' => $okCat,
    'orders_unchanged' => $ordersUnchanged
];

echo json_encode($result);