<?php
class Payment {
    private $conn;
    private $table_name = "payments";

    private static $schemaEnsured = false;

    public $id;
    public $order_id;
    public $payment_method;
    public $amount;
    public $payment_status;
    public $payment_date;
    public $transaction_reference;
    public $po_number;
    public $po_date;
    public $invoice_number;
    public $invoice_date;
    public $payment_terms;
    public $billing_status;
    public $billing_notes;
    public $cheque_number;
    public $cheque_bank;
    public $cheque_issue_date;
    public $cheque_due_date;
    public $cheque_cleared_date;
    public $cheque_status;

    public function __construct($db) {
        $this->conn = $db;
        $this->ensureSchema();
    }

    private function ensureSchema() {
        if (self::$schemaEnsured) {
            return;
        }

        try {
            $missingColumns = [];
            $requiredColumns = [
                'po_number' => "ALTER TABLE {$this->table_name} ADD COLUMN po_number VARCHAR(50) NULL AFTER transaction_reference",
                'po_date' => "ALTER TABLE {$this->table_name} ADD COLUMN po_date DATE NULL AFTER po_number",
                'invoice_number' => "ALTER TABLE {$this->table_name} ADD COLUMN invoice_number VARCHAR(50) NULL AFTER po_date",
                'invoice_date' => "ALTER TABLE {$this->table_name} ADD COLUMN invoice_date DATE NULL AFTER invoice_number",
                'payment_terms' => "ALTER TABLE {$this->table_name} ADD COLUMN payment_terms VARCHAR(50) NULL AFTER invoice_date",
                'billing_status' => "ALTER TABLE {$this->table_name} ADD COLUMN billing_status VARCHAR(50) NULL AFTER payment_terms",
                'billing_notes' => "ALTER TABLE {$this->table_name} ADD COLUMN billing_notes TEXT NULL AFTER billing_status",
                'cheque_number' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_number VARCHAR(50) NULL AFTER billing_notes",
                'cheque_bank' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_bank VARCHAR(100) NULL AFTER cheque_number",
                'cheque_issue_date' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_issue_date DATE NULL AFTER cheque_bank",
                'cheque_due_date' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_due_date DATE NULL AFTER cheque_issue_date",
                'cheque_cleared_date' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_cleared_date DATE NULL AFTER cheque_due_date",
                'cheque_status' => "ALTER TABLE {$this->table_name} ADD COLUMN cheque_status ENUM('na','issued','mailed','clearing','cleared','void') DEFAULT 'na' AFTER cheque_cleared_date",
            ];

            $placeholders = implode(',', array_fill(0, count($requiredColumns), '?'));
            $colStmt = $this->conn->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name IN ($placeholders)");
            $params = array_merge([$this->table_name], array_keys($requiredColumns));
            $colStmt->execute($params);
            $existing = $colStmt->fetchAll(PDO::FETCH_COLUMN);
            $existing = array_map('strtolower', $existing ?: []);

            foreach ($requiredColumns as $column => $ddl) {
                if (!in_array(strtolower($column), $existing, true)) {
                    $missingColumns[$column] = $ddl;
                }
            }

            foreach ($missingColumns as $ddl) {
                $this->conn->exec($ddl);
            }

            // Ensure payment_method enum allows cheque to prevent inserts from failing
            $typeStmt = $this->conn->query("SHOW COLUMNS FROM {$this->table_name} LIKE 'payment_method'");
            $paymentMethodInfo = $typeStmt ? $typeStmt->fetch(PDO::FETCH_ASSOC) : null;
            if ($paymentMethodInfo && isset($paymentMethodInfo['Type'])) {
                $type = strtolower($paymentMethodInfo['Type']);
                if (strpos($type, 'cheque') === false) {
                    $this->conn->exec("ALTER TABLE {$this->table_name} MODIFY COLUMN payment_method ENUM('cash','gcash','cheque') DEFAULT 'cash'");
                }
            }
        } catch (Throwable $e) {
            error_log('Payment schema ensure failed: ' . $e->getMessage());
        }

        self::$schemaEnsured = true;
    }

    private function sanitizeNullable($value) {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            return htmlspecialchars(strip_tags($trimmed));
        }
        return $value;
    }

    private function bindNullable($stmt, $param, $value) {
        if ($value === null || $value === '') {
            $stmt->bindValue($param, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($param, $value);
        }
    }

    // Create new payment
    public function create() {
        $query = "INSERT INTO " . $this->table_name . " 
                  SET order_id = :order_id, 
                      payment_method = :payment_method, 
                      amount = :amount, 
                      payment_status = :payment_status, 
                      transaction_reference = :transaction_reference,
                      po_number = :po_number,
                      po_date = :po_date,
                      invoice_number = :invoice_number,
                      invoice_date = :invoice_date,
                      payment_terms = :payment_terms,
                      billing_status = :billing_status,
                      billing_notes = :billing_notes,
                      cheque_number = :cheque_number,
                      cheque_bank = :cheque_bank,
                      cheque_issue_date = :cheque_issue_date,
                      cheque_due_date = :cheque_due_date,
                      cheque_cleared_date = :cheque_cleared_date,
                      cheque_status = :cheque_status";

        $stmt = $this->conn->prepare($query);

        // Sanitize
        $this->order_id = htmlspecialchars(strip_tags($this->order_id));
        $this->payment_method = htmlspecialchars(strip_tags($this->payment_method));
        $this->amount = htmlspecialchars(strip_tags($this->amount));
        $this->payment_status = htmlspecialchars(strip_tags($this->payment_status));
        $this->transaction_reference = htmlspecialchars(strip_tags($this->transaction_reference));
        $this->po_number = $this->sanitizeNullable($this->po_number);
        $this->po_date = $this->sanitizeNullable($this->po_date);
        $this->invoice_number = $this->sanitizeNullable($this->invoice_number);
        $this->invoice_date = $this->sanitizeNullable($this->invoice_date);
        $this->payment_terms = $this->sanitizeNullable($this->payment_terms);
        $this->billing_status = $this->sanitizeNullable($this->billing_status ?: 'pending');
        $this->billing_notes = $this->sanitizeNullable($this->billing_notes);
        $this->cheque_number = $this->sanitizeNullable($this->cheque_number);
        $this->cheque_bank = $this->sanitizeNullable($this->cheque_bank);
        $this->cheque_issue_date = $this->sanitizeNullable($this->cheque_issue_date);
        $this->cheque_due_date = $this->sanitizeNullable($this->cheque_due_date);
        $this->cheque_cleared_date = $this->sanitizeNullable($this->cheque_cleared_date);
        $this->cheque_status = $this->sanitizeNullable($this->cheque_status ?: 'na');

        // Bind values
        $stmt->bindParam(":order_id", $this->order_id, PDO::PARAM_INT);
        $stmt->bindParam(":payment_method", $this->payment_method);
        $stmt->bindParam(":amount", $this->amount);
        $stmt->bindParam(":payment_status", $this->payment_status);
        $stmt->bindParam(":transaction_reference", $this->transaction_reference);
        $this->bindNullable($stmt, ":po_number", $this->po_number);
        $this->bindNullable($stmt, ":po_date", $this->po_date);
        $this->bindNullable($stmt, ":invoice_number", $this->invoice_number);
        $this->bindNullable($stmt, ":invoice_date", $this->invoice_date);
        $this->bindNullable($stmt, ":payment_terms", $this->payment_terms);
        $this->bindNullable($stmt, ":billing_status", $this->billing_status);
        $this->bindNullable($stmt, ":billing_notes", $this->billing_notes);
        $this->bindNullable($stmt, ":cheque_number", $this->cheque_number);
        $this->bindNullable($stmt, ":cheque_bank", $this->cheque_bank);
        $this->bindNullable($stmt, ":cheque_issue_date", $this->cheque_issue_date);
        $this->bindNullable($stmt, ":cheque_due_date", $this->cheque_due_date);
        $this->bindNullable($stmt, ":cheque_cleared_date", $this->cheque_cleared_date);
        $this->bindNullable($stmt, ":cheque_status", $this->cheque_status);

        // Execute query
        if ($stmt->execute()) {
            return $this->conn->lastInsertId();
        }

        return false;
    }

    // Read all payments
    public function readAll() {
        $query = "SELECT p.*, o.id as order_number 
                  FROM " . $this->table_name . " p 
                  LEFT JOIN orders o ON p.order_id = o.id 
                  ORDER BY p.payment_date DESC";

        $stmt = $this->conn->prepare($query);
        $stmt->execute();

        return $stmt;
    }

    // Read one payment
    public function readOne() {
        $query = "SELECT p.*, o.id as order_number 
                  FROM " . $this->table_name . " p 
                  LEFT JOIN orders o ON p.order_id = o.id 
                  WHERE p.id = :id 
                  LIMIT 0,1";

        $stmt = $this->conn->prepare($query);

        // Sanitize
        $this->id = htmlspecialchars(strip_tags($this->id));

        // Bind value
        $stmt->bindParam(":id", $this->id);

        // Execute query
        $stmt->execute();

        if ($stmt->rowCount() > 0) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $this->id = $row['id'];
            $this->order_id = $row['order_id'];
            $this->payment_method = $row['payment_method'];
            $this->amount = $row['amount'];
            $this->payment_status = $row['payment_status'];
            $this->payment_date = $row['payment_date'];
            $this->transaction_reference = $row['transaction_reference'];
            $this->po_number = $row['po_number'];
            $this->po_date = $row['po_date'];
            $this->invoice_number = $row['invoice_number'];
            $this->invoice_date = $row['invoice_date'];
            $this->payment_terms = $row['payment_terms'];
            $this->billing_status = $row['billing_status'];
            $this->billing_notes = $row['billing_notes'];
            $this->cheque_number = $row['cheque_number'];
            $this->cheque_bank = $row['cheque_bank'];
            $this->cheque_issue_date = $row['cheque_issue_date'];
            $this->cheque_due_date = $row['cheque_due_date'];
            $this->cheque_cleared_date = $row['cheque_cleared_date'];
            $this->cheque_status = $row['cheque_status'];
            
            return true;
        }

        return false;
    }

    // Update payment status
    public function updateStatus($id, $status) {
        $query = "UPDATE " . $this->table_name . " SET payment_status = :status WHERE id = :id";

        $stmt = $this->conn->prepare($query);

        // Sanitize
        $id = htmlspecialchars(strip_tags($id));
        $status = htmlspecialchars(strip_tags($status));

        // Bind values
        $stmt->bindParam(":status", $status);
        $stmt->bindParam(":id", $id);

        // Execute query
        if ($stmt->execute()) {
            return true;
        }

        return false;
    }

    // Get payments by order
    public function getPaymentsByOrder($order_id) {
        $query = "SELECT * FROM " . $this->table_name . " WHERE order_id = :order_id ORDER BY payment_date DESC";

        $stmt = $this->conn->prepare($query);

        // Sanitize
        $order_id = htmlspecialchars(strip_tags($order_id));

        // Bind value
        $stmt->bindParam(":order_id", $order_id);

        // Execute query
        $stmt->execute();

        return $stmt;
    }

    // Get recent payments
    public function getRecentPayments($limit = 5) {
        $query = "SELECT p.*, o.id as order_number 
                  FROM " . $this->table_name . " p 
                  LEFT JOIN orders o ON p.order_id = o.id 
                  ORDER BY p.payment_date DESC 
                  LIMIT :limit";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt;
    }

    // Process GCash payment (mock function)
    public function processGCashPayment($amount, $reference) {
        // In a real application, you would integrate with GCash API
        // For this demo, we'll just return a success response
        return [
            'success' => true,
            'transaction_id' => 'GC' . time() . rand(1000, 9999),
            'amount' => $amount,
            'reference' => $reference,
            'status' => 'completed'
        ];
    }
}
?>
