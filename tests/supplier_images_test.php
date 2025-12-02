<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: text/plain; charset=utf-8');
function out($m){ echo $m . "\n"; }
try {
    $db = (new Database())->getConnection();
    $sid = 1; // adjust as needed
    $cid = 1; // adjust as needed
    // Ensure table exists
    $db->exec("CREATE TABLE IF NOT EXISTS supplier_catalog_images (
        id INT AUTO_INCREMENT PRIMARY KEY,
        supplier_id INT NOT NULL,
        catalog_id INT NOT NULL,
        filename VARCHAR(255) NOT NULL,
        path VARCHAR(255) NOT NULL,
        uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Insert a sample metadata row
    $fn = 'test.jpg';
    $p = 'uploads/suppliers/' . $sid . '/catalog_' . $cid . '/' . $fn;
    $stmt = $db->prepare('INSERT INTO supplier_catalog_images (supplier_id, catalog_id, filename, path) VALUES (:sid, :cid, :fn, :p)');
    $ok = $stmt->execute([':sid' => $sid, ':cid' => $cid, ':fn' => $fn, ':p' => $p]);
    if (!$ok) { out('ERR: insert'); exit(1); }
    out('insert_ok');
    // Paginate query
    $size = 2; $page = 1; $off = ($page-1)*$size;
    $q = $db->prepare('SELECT * FROM supplier_catalog_images WHERE supplier_id = :sid ORDER BY uploaded_at DESC, id DESC LIMIT :lim OFFSET :off');
    $q->bindValue(':sid', $sid, PDO::PARAM_INT);
    $q->bindValue(':lim', $size, PDO::PARAM_INT);
    $q->bindValue(':off', $off, PDO::PARAM_INT);
    $q->execute();
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (empty($rows)) { out('ERR: select'); exit(1); }
    out('select_ok');
    out('ALL_OK');
    exit(0);
} catch (Throwable $e) {
    out('ERR: ' . $e->getMessage());
    exit(1);
}