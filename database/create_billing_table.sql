-- Create billing table for cheque payment management
-- This table tracks cheque payments separately from the main payments table
-- and controls when orders appear in supplier/orders.php

CREATE TABLE IF NOT EXISTS `billing` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `payment_id` INT(11) NOT NULL,
  `order_id` INT(11) NOT NULL,
  `supplier_id` INT(11) NOT NULL,
  `cheque_number` VARCHAR(50) DEFAULT NULL,
  `cheque_bank` VARCHAR(100) DEFAULT NULL,
  `cheque_issue_date` DATE DEFAULT NULL,
  `cheque_due_date` DATE NOT NULL,
  `po_number` VARCHAR(100) DEFAULT NULL,
  `po_date` DATE DEFAULT NULL,
  `invoice_number` VARCHAR(100) DEFAULT NULL,
  `invoice_date` DATE DEFAULT NULL,
  `payment_terms` VARCHAR(50) DEFAULT NULL,
  `billing_notes` TEXT DEFAULT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `billing_status` ENUM('pending', 'approved', 'rejected', 'scheduled', 'paid') DEFAULT 'pending',
  `approved_by` INT(11) DEFAULT NULL COMMENT 'Supplier user ID who approved',
  `approved_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_payment_order` (`payment_id`, `order_id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_supplier_id` (`supplier_id`),
  KEY `idx_billing_status` (`billing_status`),
  KEY `idx_payment_id` (`payment_id`),
  CONSTRAINT `fk_billing_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_billing_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_billing_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;




