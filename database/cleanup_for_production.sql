-- Database Cleanup Script for Production Deployment
-- This script removes test databases, test tables, and optimizes tables
-- WARNING: Review carefully before running in production
-- Date: 2025-01-27

-- ============================================
-- 1. DROP TEST DATABASES
-- ============================================
-- Drop test database if it exists
DROP DATABASE IF EXISTS `test`;

-- Drop any temporary databases with test_ or tmp_ prefix
-- Uncomment and modify as needed:
-- DROP DATABASE IF EXISTS `test_inventory_db`;
-- DROP DATABASE IF EXISTS `tmp_inventory_db`;

-- ============================================
-- 2. REMOVE TEST TABLES (if any exist)
-- ============================================
-- Check for and drop test tables in production database
-- Uncomment if test tables exist:
-- DROP TABLE IF EXISTS `test_inventory`;
-- DROP TABLE IF EXISTS `test_orders`;
-- DROP TABLE IF EXISTS `tmp_products`;

-- ============================================
-- 3. REMOVE TEST USER ACCOUNTS
-- ============================================
-- Remove test user accounts (review carefully before uncommenting)
-- Uncomment only if you have test accounts to remove:
-- DELETE FROM users WHERE username LIKE '%test%' OR email LIKE '%test%';
-- DELETE FROM users WHERE username LIKE '%demo%' OR email LIKE '%demo%';

-- ============================================
-- 4. REMOVE TEST DATA FROM PRODUCTION TABLES
-- ============================================
-- Remove test data from main tables (review carefully)
-- Uncomment only if you have test data to remove:
-- DELETE FROM inventory WHERE sku LIKE 'TEST_%';
-- DELETE FROM orders WHERE order_number LIKE 'TEST_%';
-- DELETE FROM admin_orders WHERE order_number LIKE 'TEST_%';

-- ============================================
-- 5. OPTIMIZE TABLES
-- ============================================
-- Optimize all main tables for better performance
OPTIMIZE TABLE inventory;
OPTIMIZE TABLE admin_orders;
OPTIMIZE TABLE orders;
OPTIMIZE TABLE suppliers;
OPTIMIZE TABLE users;
OPTIMIZE TABLE deliveries;
OPTIMIZE TABLE payments;
OPTIMIZE TABLE notifications;
OPTIMIZE TABLE supplier_catalog;
OPTIMIZE TABLE supplier_products;
OPTIMIZE TABLE inventory_variations;
OPTIMIZE TABLE supplier_product_variations;
OPTIMIZE TABLE unit_types;
OPTIMIZE TABLE unit_type_variations;
OPTIMIZE TABLE sales_transactions;
OPTIMIZE TABLE alert_logs;

-- ============================================
-- 6. ANALYZE TABLES FOR QUERY OPTIMIZATION
-- ============================================
-- Update table statistics for query optimizer
ANALYZE TABLE inventory;
ANALYZE TABLE admin_orders;
ANALYZE TABLE orders;
ANALYZE TABLE suppliers;
ANALYZE TABLE users;
ANALYZE TABLE deliveries;
ANALYZE TABLE payments;
ANALYZE TABLE notifications;
ANALYZE TABLE supplier_catalog;
ANALYZE TABLE supplier_products;
ANALYZE TABLE inventory_variations;
ANALYZE TABLE supplier_product_variations;
ANALYZE TABLE unit_types;
ANALYZE TABLE unit_type_variations;
ANALYZE TABLE sales_transactions;
ANALYZE TABLE alert_logs;

-- ============================================
-- 7. VERIFY DATABASE INTEGRITY
-- ============================================
-- Check table integrity (run separately using mysqlcheck)
-- mysqlcheck --check --all-databases inventory_db

-- ============================================
-- NOTES:
-- ============================================
-- 1. Review all DELETE statements before uncommenting
-- 2. Backup database before running this script
-- 3. Test in development environment first
-- 4. Run OPTIMIZE TABLE during low-traffic periods
-- 5. Monitor database performance after optimization

