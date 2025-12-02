<?php
// Create billing table for cheque payment management
require_once __DIR__ . '/../config/database.php';

function tableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t");
    $stmt->execute([':t' => $table]);
    return (int)$stmt->fetchColumn() > 0;
}

try {
    $db = (new Database())->getConnection();
    $pdo = $db;

    // Check if table already exists
    if (tableExists($pdo, 'billing')) {
        echo "Billing table already exists. Skipping creation.\n";
        exit(0);
    }

    // Execute SQL to create billing table
    $sql = file_get_contents(__DIR__ . '/create_billing_table.sql');
    if ($sql === false) {
        throw new RuntimeException('Failed to read create_billing_table.sql');
    }
    
    // Split SQL into individual statements
    $statements = array_filter(array_map('trim', explode(';', $sql)), function($s) {
        return strlen($s) > 0 && !preg_match('/^--/', $s);
    });
    
    foreach ($statements as $stmtSql) {
        try {
            $pdo->exec($stmtSql);
            echo "OK: Created billing table\n";
        } catch (Exception $e) {
            // If table already exists, that's fine
            if (strpos($e->getMessage(), 'already exists') !== false) {
                echo "Table already exists. Skipping.\n";
            } else {
                throw $e;
            }
        }
    }

    // Verify table was created
    if (tableExists($pdo, 'billing')) {
        echo "Billing table created successfully!\n";
    } else {
        throw new RuntimeException('Billing table was not created');
    }
} catch (Exception $e) {
    http_response_code(500);
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
?>




