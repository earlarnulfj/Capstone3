<?php
/**
 * Script to insert 100 sample hardware store products into supplier catalog
 * Includes automatic variation creation for products that need them
 * 
 * Usage: Run via browser or CLI: php insert_sample_products.php
 */

require_once '../config/database.php';
require_once '../models/supplier_catalog.php';
require_once '../models/supplier_product_variation.php';

// Database connection
try {
    $db = (new Database())->getConnection();
    $catalog = new SupplierCatalog($db);
    $spVariation = new SupplierProductVariation($db);
} catch (Exception $e) {
    die("Database connection failed: " . htmlspecialchars($e->getMessage()) . "\n");
}

// Get supplier_id - use first available supplier or allow override via GET parameter
$supplier_id = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : null;

if (!$supplier_id) {
    try {
        $stmt = $db->query("SELECT id FROM suppliers WHERE id > 0 LIMIT 1");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($result) {
            $supplier_id = (int)$result['id'];
        } else {
            die("No suppliers found in database. Please create a supplier first.\n");
        }
    } catch (Exception $e) {
        die("Error finding supplier: " . htmlspecialchars($e->getMessage()) . "\n");
    }
}

echo "Using supplier_id: $supplier_id\n";
echo "Starting product insertion...\n\n";

// Sample hardware store products with variations
$products = [
    // Nails - with size variations
    ['sku' => 'NAIL-001', 'name' => 'Common Nails', 'description' => 'Heavy-duty common nails for construction', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.50, 'supplier_quantity' => 1000, 'variations' => ['Size:2"', 'Size:3"', 'Size:4"']],
    ['sku' => 'NAIL-002', 'name' => 'Finish Nails', 'description' => 'Small finish nails for trim work', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.30, 'supplier_quantity' => 2000, 'variations' => ['Size:1"', 'Size:1.5"', 'Size:2"']],
    ['sku' => 'NAIL-003', 'name' => 'Roofing Nails', 'description' => 'Galvanized roofing nails', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.75, 'supplier_quantity' => 1500, 'variations' => ['Size:1.25"', 'Size:1.5"', 'Size:2"']],
    
    // Screws - with size and type variations
    ['sku' => 'SCRW-001', 'name' => 'Wood Screws', 'description' => 'Flat head wood screws', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 1.25, 'supplier_quantity' => 800, 'variations' => ['Size:#6', 'Size:#8', 'Size:#10', 'Size:#12']],
    ['sku' => 'SCRW-002', 'name' => 'Drywall Screws', 'description' => 'Coarse thread drywall screws', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.80, 'supplier_quantity' => 1200, 'variations' => ['Size:1"', 'Size:1.25"', 'Size:1.5"', 'Size:2"']],
    ['sku' => 'SCRW-003', 'name' => 'Machine Screws', 'description' => 'Steel machine screws', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 1.50, 'supplier_quantity' => 600, 'variations' => ['Size:M4', 'Size:M5', 'Size:M6', 'Size:M8']],
    ['sku' => 'SCRW-004', 'name' => 'Deck Screws', 'description' => 'Coated deck screws for outdoor use', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 2.00, 'supplier_quantity' => 500, 'variations' => ['Size:2.5"', 'Size:3"', 'Size:3.5"']],
    
    // Bolts and Nuts
    ['sku' => 'BOLT-001', 'name' => 'Hex Bolts', 'description' => 'Grade 5 hex head bolts', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 3.50, 'supplier_quantity' => 400, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"', 'Size:1/2"']],
    ['sku' => 'BOLT-002', 'name' => 'Carriage Bolts', 'description' => 'Round head carriage bolts', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 4.00, 'supplier_quantity' => 300, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"']],
    ['sku' => 'NUT-001', 'name' => 'Hex Nuts', 'description' => 'Standard hex nuts', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.50, 'supplier_quantity' => 1000, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"', 'Size:1/2"']],
    
    // Washers
    ['sku' => 'WSHR-001', 'name' => 'Flat Washers', 'description' => 'Steel flat washers', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.25, 'supplier_quantity' => 2000, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"', 'Size:1/2"']],
    ['sku' => 'WSHR-002', 'name' => 'Lock Washers', 'description' => 'Split lock washers', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 0.30, 'supplier_quantity' => 1500, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"']],
    
    // Paint and Coatings
    ['sku' => 'PNT-001', 'name' => 'Interior Latex Paint', 'description' => 'Premium interior wall paint', 'category' => 'Paint', 'unit_type' => 'per gallon', 'unit_price' => 450.00, 'supplier_quantity' => 50, 'variations' => ['Color:White', 'Color:Beige', 'Color:Light Gray', 'Color:Blue']],
    ['sku' => 'PNT-002', 'name' => 'Exterior Paint', 'description' => 'Weather-resistant exterior paint', 'category' => 'Paint', 'unit_type' => 'per gallon', 'unit_price' => 550.00, 'supplier_quantity' => 40, 'variations' => ['Color:White', 'Color:Beige', 'Color:Brown', 'Color:Gray']],
    ['sku' => 'PNT-003', 'name' => 'Primer', 'description' => 'Multi-purpose primer', 'category' => 'Paint', 'unit_type' => 'per gallon', 'unit_price' => 380.00, 'supplier_quantity' => 30, 'variations' => []],
    ['sku' => 'PNT-004', 'name' => 'Spray Paint', 'description' => 'Aerosol spray paint', 'category' => 'Paint', 'unit_type' => 'per can', 'unit_price' => 120.00, 'supplier_quantity' => 100, 'variations' => ['Color:Black', 'Color:White', 'Color:Red', 'Color:Blue', 'Color:Silver']],
    
    // Brushes and Rollers
    ['sku' => 'BRSH-001', 'name' => 'Paint Brush Set', 'description' => 'Assorted paint brushes', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 250.00, 'supplier_quantity' => 60, 'variations' => ['Size:1"', 'Size:2"', 'Size:3"', 'Size:4"']],
    ['sku' => 'BRSH-002', 'name' => 'Paint Roller', 'description' => 'Standard paint roller', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 180.00, 'supplier_quantity' => 80, 'variations' => ['Size:9"', 'Size:12"']],
    ['sku' => 'BRSH-003', 'name' => 'Roller Cover', 'description' => 'Replaceable roller cover', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 85.00, 'supplier_quantity' => 150, 'variations' => ['Size:9"', 'Size:12"', 'Type:Smooth', 'Type:Textured']],
    
    // Lumber
    ['sku' => 'LMBR-001', 'name' => 'Plywood Sheet', 'description' => 'Standard plywood sheet', 'category' => 'Lumber', 'unit_type' => 'per sheet', 'unit_price' => 850.00, 'supplier_quantity' => 25, 'variations' => ['Thickness:1/4"', 'Thickness:1/2"', 'Thickness:3/4"']],
    ['sku' => 'LMBR-002', 'name' => '2x4 Lumber', 'description' => 'Standard 2x4 stud', 'category' => 'Lumber', 'unit_type' => 'per piece', 'unit_price' => 120.00, 'supplier_quantity' => 200, 'variations' => ['Length:8ft', 'Length:10ft', 'Length:12ft']],
    ['sku' => 'LMBR-003', 'name' => '2x6 Lumber', 'description' => 'Standard 2x6 board', 'category' => 'Lumber', 'unit_type' => 'per piece', 'unit_price' => 180.00, 'supplier_quantity' => 150, 'variations' => ['Length:8ft', 'Length:10ft', 'Length:12ft']],
    ['sku' => 'LMBR-004', 'name' => '1x4 Board', 'description' => 'Pine 1x4 board', 'category' => 'Lumber', 'unit_type' => 'per piece', 'unit_price' => 95.00, 'supplier_quantity' => 180, 'variations' => ['Length:8ft', 'Length:10ft', 'Length:12ft']],
    ['sku' => 'LMBR-005', 'name' => '1x6 Board', 'description' => 'Pine 1x6 board', 'category' => 'Lumber', 'unit_type' => 'per piece', 'unit_price' => 140.00, 'supplier_quantity' => 160, 'variations' => ['Length:8ft', 'Length:10ft', 'Length:12ft']],
    
    // Electrical
    ['sku' => 'ELEC-001', 'name' => 'Electrical Wire', 'description' => '12 AWG electrical wire', 'category' => 'Electrical', 'unit_type' => 'per meter', 'unit_price' => 45.00, 'supplier_quantity' => 500, 'variations' => ['Gauge:12 AWG', 'Gauge:14 AWG', 'Gauge:16 AWG']],
    ['sku' => 'ELEC-002', 'name' => 'Wire Nuts', 'description' => 'Twist-on wire connectors', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 2.50, 'supplier_quantity' => 1000, 'variations' => ['Size:Small', 'Size:Medium', 'Size:Large']],
    ['sku' => 'ELEC-003', 'name' => 'Electrical Outlet', 'description' => 'Standard 15A outlet', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 85.00, 'supplier_quantity' => 200, 'variations' => ['Type:Standard', 'Type:GFCI']],
    ['sku' => 'ELEC-004', 'name' => 'Light Switch', 'description' => 'Single pole light switch', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 75.00, 'supplier_quantity' => 180, 'variations' => ['Type:Single Pole', 'Type:3-Way', 'Type:Dimmer']],
    ['sku' => 'ELEC-005', 'name' => 'Electrical Box', 'description' => 'Standard electrical box', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 35.00, 'supplier_quantity' => 300, 'variations' => ['Size:Single', 'Size:Double', 'Size:4-Gang']],
    ['sku' => 'ELEC-006', 'name' => 'Circuit Breaker', 'description' => '15A circuit breaker', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 450.00, 'supplier_quantity' => 50, 'variations' => ['Amperage:15A', 'Amperage:20A', 'Amperage:30A']],
    
    // Plumbing
    ['sku' => 'PLMB-001', 'name' => 'PVC Pipe', 'description' => 'Schedule 40 PVC pipe', 'category' => 'Plumbing', 'unit_type' => 'per meter', 'unit_price' => 120.00, 'supplier_quantity' => 200, 'variations' => ['Diameter:1/2"', 'Diameter:3/4"', 'Diameter:1"', 'Diameter:1.5"']],
    ['sku' => 'PLMB-002', 'name' => 'PVC Fitting', 'description' => 'PVC elbow fitting', 'category' => 'Plumbing', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 500, 'variations' => ['Type:Elbow', 'Type:Tee', 'Type:Coupling', 'Type:Reducer']],
    ['sku' => 'PLMB-003', 'name' => 'Pipe Thread Tape', 'description' => 'PTFE thread seal tape', 'category' => 'Plumbing', 'unit_type' => 'per roll', 'unit_price' => 35.00, 'supplier_quantity' => 150, 'variations' => []],
    ['sku' => 'PLMB-004', 'name' => 'Pipe Wrench', 'description' => 'Adjustable pipe wrench', 'category' => 'Plumbing', 'unit_type' => 'per piece', 'unit_price' => 450.00, 'supplier_quantity' => 40, 'variations' => ['Size:10"', 'Size:14"', 'Size:18"']],
    ['sku' => 'PLMB-005', 'name' => 'Faucet', 'description' => 'Standard kitchen faucet', 'category' => 'Plumbing', 'unit_type' => 'per piece', 'unit_price' => 1200.00, 'supplier_quantity' => 20, 'variations' => ['Type:Single Handle', 'Type:Dual Handle', 'Color:Chrome', 'Color:Brass']],
    
    // Tools
    ['sku' => 'TOOL-001', 'name' => 'Hammer', 'description' => 'Claw hammer', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 350.00, 'supplier_quantity' => 60, 'variations' => ['Weight:16oz', 'Weight:20oz', 'Weight:24oz']],
    ['sku' => 'TOOL-002', 'name' => 'Screwdriver Set', 'description' => 'Multi-bit screwdriver set', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 280.00, 'supplier_quantity' => 80, 'variations' => ['Type:Phillips', 'Type:Flat', 'Type:Multi-Bit']],
    ['sku' => 'TOOL-003', 'name' => 'Wrench Set', 'description' => 'Combination wrench set', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 650.00, 'supplier_quantity' => 50, 'variations' => ['Size:8pc', 'Size:10pc', 'Size:14pc']],
    ['sku' => 'TOOL-004', 'name' => 'Pliers', 'description' => 'Standard pliers', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 220.00, 'supplier_quantity' => 70, 'variations' => ['Type:Standard', 'Type:Needle Nose', 'Type:Channel Lock']],
    ['sku' => 'TOOL-005', 'name' => 'Tape Measure', 'description' => '25ft tape measure', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 180.00, 'supplier_quantity' => 100, 'variations' => ['Length:16ft', 'Length:25ft', 'Length:30ft']],
    ['sku' => 'TOOL-006', 'name' => 'Level', 'description' => 'Spirit level', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 320.00, 'supplier_quantity' => 55, 'variations' => ['Length:24"', 'Length:48"', 'Length:72"']],
    ['sku' => 'TOOL-007', 'name' => 'Drill Bit Set', 'description' => 'High-speed steel drill bits', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 450.00, 'supplier_quantity' => 45, 'variations' => ['Size:15pc', 'Size:29pc', 'Size:50pc']],
    ['sku' => 'TOOL-008', 'name' => 'Saw', 'description' => 'Hand saw', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 380.00, 'supplier_quantity' => 50, 'variations' => ['Type:Crosscut', 'Type:Rip', 'Type:Backsaw']],
    
    // Hardware
    ['sku' => 'HW-001', 'name' => 'Door Hinge', 'description' => 'Standard door hinge', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 45.00, 'supplier_quantity' => 300, 'variations' => ['Size:3"', 'Size:4"', 'Size:5"']],
    ['sku' => 'HW-002', 'name' => 'Door Handle', 'description' => 'Lever door handle', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 280.00, 'supplier_quantity' => 100, 'variations' => ['Style:Modern', 'Style:Traditional', 'Color:Chrome', 'Color:Brass']],
    ['sku' => 'HW-003', 'name' => 'Door Lock', 'description' => 'Deadbolt lock', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 450.00, 'supplier_quantity' => 80, 'variations' => ['Type:Single Cylinder', 'Type:Double Cylinder']],
    ['sku' => 'HW-004', 'name' => 'Cabinet Hinge', 'description' => 'Concealed cabinet hinge', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 35.00, 'supplier_quantity' => 400, 'variations' => ['Type:Full Overlay', 'Type:Half Overlay', 'Type:Inset']],
    ['sku' => 'HW-005', 'name' => 'Drawer Slide', 'description' => 'Ball bearing drawer slide', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 180.00, 'supplier_quantity' => 150, 'variations' => ['Length:14"', 'Length:16"', 'Length:20"', 'Length:22"']],
    ['sku' => 'HW-006', 'name' => 'Cabinet Knob', 'description' => 'Decorative cabinet knob', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 500, 'variations' => ['Style:Round', 'Style:Square', 'Color:Chrome', 'Color:Brass', 'Color:Black']],
    
    // Adhesives
    ['sku' => 'ADH-001', 'name' => 'Wood Glue', 'description' => 'PVA wood glue', 'category' => 'Adhesives', 'unit_type' => 'per bottle', 'unit_price' => 120.00, 'supplier_quantity' => 100, 'variations' => ['Size:4oz', 'Size:8oz', 'Size:16oz']],
    ['sku' => 'ADH-002', 'name' => 'Super Glue', 'description' => 'Cyanoacrylate adhesive', 'category' => 'Adhesives', 'unit_type' => 'per tube', 'unit_price' => 45.00, 'supplier_quantity' => 200, 'variations' => []],
    ['sku' => 'ADH-003', 'name' => 'Epoxy', 'description' => 'Two-part epoxy adhesive', 'category' => 'Adhesives', 'unit_type' => 'per tube', 'unit_price' => 85.00, 'supplier_quantity' => 150, 'variations' => ['Type:5 Minute', 'Type:30 Minute', 'Type:24 Hour']],
    ['sku' => 'ADH-004', 'name' => 'Construction Adhesive', 'description' => 'Heavy-duty construction adhesive', 'category' => 'Adhesives', 'unit_type' => 'per tube', 'unit_price' => 180.00, 'supplier_quantity' => 120, 'variations' => []],
    
    // Sandpaper and Abrasives
    ['sku' => 'ABR-001', 'name' => 'Sandpaper', 'description' => 'Assorted grit sandpaper', 'category' => 'Abrasives', 'unit_type' => 'per sheet', 'unit_price' => 15.00, 'supplier_quantity' => 500, 'variations' => ['Grit:80', 'Grit:120', 'Grit:220', 'Grit:400']],
    ['sku' => 'ABR-002', 'name' => 'Sandpaper Roll', 'description' => 'Long roll sandpaper', 'category' => 'Abrasives', 'unit_type' => 'per roll', 'unit_price' => 280.00, 'supplier_quantity' => 80, 'variations' => ['Grit:80', 'Grit:120', 'Grit:220']],
    ['sku' => 'ABR-003', 'name' => 'Steel Wool', 'description' => 'Fine steel wool pads', 'category' => 'Abrasives', 'unit_type' => 'per pack', 'unit_price' => 45.00, 'supplier_quantity' => 200, 'variations' => ['Grade:0000', 'Grade:00', 'Grade:0']],
    
    // Safety Equipment
    ['sku' => 'SAFE-001', 'name' => 'Safety Glasses', 'description' => 'Protective safety glasses', 'category' => 'Safety', 'unit_type' => 'per piece', 'unit_price' => 85.00, 'supplier_quantity' => 150, 'variations' => ['Type:Clear', 'Type:Tinted']],
    ['sku' => 'SAFE-002', 'name' => 'Work Gloves', 'description' => 'Leather work gloves', 'category' => 'Safety', 'unit_type' => 'per pair', 'unit_price' => 120.00, 'supplier_quantity' => 200, 'variations' => ['Size:Small', 'Size:Medium', 'Size:Large', 'Size:XLarge']],
    ['sku' => 'SAFE-003', 'name' => 'Dust Mask', 'description' => 'N95 dust mask', 'category' => 'Safety', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 500, 'variations' => []],
    ['sku' => 'SAFE-004', 'name' => 'Hard Hat', 'description' => 'Construction hard hat', 'category' => 'Safety', 'unit_type' => 'per piece', 'unit_price' => 280.00, 'supplier_quantity' => 80, 'variations' => ['Color:White', 'Color:Yellow', 'Color:Blue']],
    
    // Tape and Sealants
    ['sku' => 'TAPE-001', 'name' => 'Duct Tape', 'description' => 'Heavy-duty duct tape', 'category' => 'Tape', 'unit_type' => 'per roll', 'unit_price' => 95.00, 'supplier_quantity' => 150, 'variations' => ['Width:1"', 'Width:2"']],
    ['sku' => 'TAPE-002', 'name' => 'Masking Tape', 'description' => 'Painter\'s masking tape', 'category' => 'Tape', 'unit_type' => 'per roll', 'unit_price' => 45.00, 'supplier_quantity' => 300, 'variations' => ['Width:1"', 'Width:2"']],
    ['sku' => 'TAPE-003', 'name' => 'Electrical Tape', 'description' => 'Vinyl electrical tape', 'category' => 'Tape', 'unit_type' => 'per roll', 'unit_price' => 35.00, 'supplier_quantity' => 400, 'variations' => ['Color:Black', 'Color:Red', 'Color:Blue']],
    ['sku' => 'TAPE-004', 'name' => 'Packaging Tape', 'description' => 'Clear packaging tape', 'category' => 'Tape', 'unit_type' => 'per roll', 'unit_price' => 55.00, 'supplier_quantity' => 250, 'variations' => []],
    
    // Caulk and Sealants
    ['sku' => 'SEAL-001', 'name' => 'Silicone Caulk', 'description' => 'Bathroom silicone caulk', 'category' => 'Sealants', 'unit_type' => 'per tube', 'unit_price' => 120.00, 'supplier_quantity' => 180, 'variations' => ['Color:White', 'Color:Clear', 'Color:Almond']],
    ['sku' => 'SEAL-002', 'name' => 'Acrylic Caulk', 'description' => 'Paintable acrylic caulk', 'category' => 'Sealants', 'unit_type' => 'per tube', 'unit_price' => 85.00, 'supplier_quantity' => 200, 'variations' => ['Color:White', 'Color:Clear']],
    ['sku' => 'SEAL-003', 'name' => 'Expanding Foam', 'description' => 'Gap-filling expanding foam', 'category' => 'Sealants', 'unit_type' => 'per can', 'unit_price' => 280.00, 'supplier_quantity' => 100, 'variations' => []],
    
    // Rope and Chain
    ['sku' => 'ROPE-001', 'name' => 'Nylon Rope', 'description' => 'Heavy-duty nylon rope', 'category' => 'Rope', 'unit_type' => 'per meter', 'unit_price' => 45.00, 'supplier_quantity' => 300, 'variations' => ['Diameter:1/4"', 'Diameter:3/8"', 'Diameter:1/2"']],
    ['sku' => 'ROPE-002', 'name' => 'Chain', 'description' => 'Steel chain', 'category' => 'Rope', 'unit_type' => 'per meter', 'unit_price' => 120.00, 'supplier_quantity' => 150, 'variations' => ['Size:#2', 'Size:#3', 'Size:#4']],
    ['sku' => 'ROPE-003', 'name' => 'Bungee Cord', 'description' => 'Elastic bungee cord', 'category' => 'Rope', 'unit_type' => 'per piece', 'unit_price' => 65.00, 'supplier_quantity' => 200, 'variations' => ['Length:12"', 'Length:18"', 'Length:24"']],
    
    // Hooks and Hangers
    ['sku' => 'HOOK-001', 'name' => 'Wall Hook', 'description' => 'Heavy-duty wall hook', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 400, 'variations' => ['Weight:10lb', 'Weight:25lb', 'Weight:50lb']],
    ['sku' => 'HOOK-002', 'name' => 'Picture Hanger', 'description' => 'Picture frame hanger', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 15.00, 'supplier_quantity' => 500, 'variations' => ['Weight:5lb', 'Weight:10lb', 'Weight:20lb']],
    ['sku' => 'HOOK-003', 'name' => 'Ceiling Hook', 'description' => 'Ceiling mount hook', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 35.00, 'supplier_quantity' => 300, 'variations' => []],
    
    // Anchors and Wall Plugs
    ['sku' => 'ANCH-001', 'name' => 'Wall Anchor', 'description' => 'Plastic wall anchor', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 8.00, 'supplier_quantity' => 1000, 'variations' => ['Size:#6', 'Size:#8', 'Size:#10', 'Size:#12']],
    ['sku' => 'ANCH-002', 'name' => 'Toggle Bolt', 'description' => 'Heavy-duty toggle bolt', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 400, 'variations' => ['Size:1/4"', 'Size:3/8"', 'Size:1/2"']],
    ['sku' => 'ANCH-003', 'name' => 'Molly Bolt', 'description' => 'Hollow wall anchor', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 18.00, 'supplier_quantity' => 600, 'variations' => ['Size:#8', 'Size:#10', 'Size:#12']],
    
    // Wire and Cable
    ['sku' => 'WIRE-001', 'name' => 'Steel Wire', 'description' => 'Galvanized steel wire', 'category' => 'Wire', 'unit_type' => 'per meter', 'unit_price' => 35.00, 'supplier_quantity' => 400, 'variations' => ['Gauge:16', 'Gauge:18', 'Gauge:20']],
    ['sku' => 'WIRE-002', 'name' => 'Wire Mesh', 'description' => 'Chicken wire mesh', 'category' => 'Wire', 'unit_type' => 'per meter', 'unit_price' => 85.00, 'supplier_quantity' => 200, 'variations' => ['Mesh:1"', 'Mesh:2"']],
    
    // Lubricants
    ['sku' => 'LUBE-001', 'name' => 'WD-40', 'description' => 'Multi-purpose lubricant', 'category' => 'Lubricants', 'unit_type' => 'per can', 'unit_price' => 180.00, 'supplier_quantity' => 120, 'variations' => ['Size:6oz', 'Size:11oz']],
    ['sku' => 'LUBE-002', 'name' => 'Machine Oil', 'description' => 'Light machine oil', 'category' => 'Lubricants', 'unit_type' => 'per bottle', 'unit_price' => 95.00, 'supplier_quantity' => 150, 'variations' => ['Size:4oz', 'Size:8oz']],
    
    // Cleaning Supplies
    ['sku' => 'CLN-001', 'name' => 'Degreaser', 'description' => 'Heavy-duty degreaser', 'category' => 'Cleaning', 'unit_type' => 'per bottle', 'unit_price' => 120.00, 'supplier_quantity' => 100, 'variations' => ['Size:16oz', 'Size:32oz']],
    ['sku' => 'CLN-002', 'name' => 'Rust Remover', 'description' => 'Rust dissolving solution', 'category' => 'Cleaning', 'unit_type' => 'per bottle', 'unit_price' => 150.00, 'supplier_quantity' => 80, 'variations' => []],
    
    // More Fasteners
    ['sku' => 'FAST-001', 'name' => 'Staples', 'description' => 'Heavy-duty staples', 'category' => 'Fasteners', 'unit_type' => 'per box', 'unit_price' => 45.00, 'supplier_quantity' => 300, 'variations' => ['Size:1/4"', 'Size:5/16"', 'Size:3/8"']],
    ['sku' => 'FAST-002', 'name' => 'Brads', 'description' => 'Small brad nails', 'category' => 'Fasteners', 'unit_type' => 'per box', 'unit_price' => 35.00, 'supplier_quantity' => 400, 'variations' => ['Size:5/8"', 'Size:3/4"', 'Size:1"']],
    ['sku' => 'FAST-003', 'name' => 'Rivets', 'description' => 'Aluminum rivets', 'category' => 'Fasteners', 'unit_type' => 'per piece', 'unit_price' => 2.50, 'supplier_quantity' => 800, 'variations' => ['Size:1/8"', 'Size:3/16"', 'Size:1/4"']],
    
    // More Tools
    ['sku' => 'TOOL-009', 'name' => 'Utility Knife', 'description' => 'Retractable utility knife', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 95.00, 'supplier_quantity' => 120, 'variations' => []],
    ['sku' => 'TOOL-010', 'name' => 'Chisel Set', 'description' => 'Wood chisel set', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 450.00, 'supplier_quantity' => 40, 'variations' => ['Size:4pc', 'Size:6pc']],
    ['sku' => 'TOOL-011', 'name' => 'File Set', 'description' => 'Metal file set', 'category' => 'Tools', 'unit_type' => 'per set', 'unit_price' => 280.00, 'supplier_quantity' => 60, 'variations' => []],
    ['sku' => 'TOOL-012', 'name' => 'C-Clamp', 'description' => 'Steel C-clamp', 'category' => 'Tools', 'unit_type' => 'per piece', 'unit_price' => 180.00, 'supplier_quantity' => 100, 'variations' => ['Size:2"', 'Size:4"', 'Size:6"']],
    
    // More Paint Supplies
    ['sku' => 'PNT-005', 'name' => 'Paint Thinner', 'description' => 'Mineral spirits paint thinner', 'category' => 'Paint', 'unit_type' => 'per gallon', 'unit_price' => 280.00, 'supplier_quantity' => 50, 'variations' => []],
    ['sku' => 'PNT-006', 'name' => 'Paint Brush Cleaner', 'description' => 'Brush cleaning solution', 'category' => 'Paint', 'unit_type' => 'per bottle', 'unit_price' => 95.00, 'supplier_quantity' => 100, 'variations' => []],
    
    // More Electrical
    ['sku' => 'ELEC-007', 'name' => 'Wire Stripper', 'description' => 'Automatic wire stripper', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 450.00, 'supplier_quantity' => 50, 'variations' => []],
    ['sku' => 'ELEC-008', 'name' => 'Voltage Tester', 'description' => 'Non-contact voltage tester', 'category' => 'Electrical', 'unit_type' => 'per piece', 'unit_price' => 280.00, 'supplier_quantity' => 60, 'variations' => []],
    
    // More Plumbing
    ['sku' => 'PLMB-006', 'name' => 'Pipe Clamp', 'description' => 'Adjustable pipe clamp', 'category' => 'Plumbing', 'unit_type' => 'per piece', 'unit_price' => 35.00, 'supplier_quantity' => 300, 'variations' => ['Size:1/2"', 'Size:3/4"', 'Size:1"']],
    ['sku' => 'PLMB-007', 'name' => 'Drain Cleaner', 'description' => 'Chemical drain cleaner', 'category' => 'Plumbing', 'unit_type' => 'per bottle', 'unit_price' => 120.00, 'supplier_quantity' => 150, 'variations' => ['Size:16oz', 'Size:32oz']],
    
    // More Hardware
    ['sku' => 'HW-007', 'name' => 'Door Stop', 'description' => 'Wall-mounted door stop', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 25.00, 'supplier_quantity' => 400, 'variations' => []],
    ['sku' => 'HW-008', 'name' => 'Door Closer', 'description' => 'Hydraulic door closer', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 850.00, 'supplier_quantity' => 30, 'variations' => []],
    
    // More Lumber
    ['sku' => 'LMBR-006', 'name' => 'Particle Board', 'description' => 'Standard particle board', 'category' => 'Lumber', 'unit_type' => 'per sheet', 'unit_price' => 450.00, 'supplier_quantity' => 40, 'variations' => ['Thickness:1/2"', 'Thickness:3/4"']],
    ['sku' => 'LMBR-007', 'name' => 'MDF Board', 'description' => 'Medium density fiberboard', 'category' => 'Lumber', 'unit_type' => 'per sheet', 'unit_price' => 550.00, 'supplier_quantity' => 35, 'variations' => ['Thickness:1/2"', 'Thickness:3/4"']],
    
    // Additional Hardware
    ['sku' => 'HW-009', 'name' => 'Door Knocker', 'description' => 'Decorative door knocker', 'category' => 'Hardware', 'unit_type' => 'per piece', 'unit_price' => 280.00, 'supplier_quantity' => 50, 'variations' => ['Style:Traditional', 'Style:Modern', 'Material:Brass', 'Material:Chrome']],
];

// Function to generate variation prices based on base price
function getVariationPrice($basePrice, $variationIndex, $totalVariations) {
    // Vary price by ±20% for different variations
    $variation = 1 + (($variationIndex % 3 - 1) * 0.1);
    return round($basePrice * $variation, 2);
}

// Function to generate variation stock
function getVariationStock($baseStock, $variationIndex, $totalVariations) {
    // Distribute stock across variations
    return (int)($baseStock / $totalVariations) + ($variationIndex % 2) * 10;
}

$inserted = 0;
$skipped = 0;
$errors = 0;

echo "Processing " . count($products) . " products...\n\n";

foreach ($products as $product) {
    try {
        $sku = $product['sku'];
        $name = $product['name'];
        
        // Check if product already exists
        if ($catalog->skuExistsForSupplier($sku, $supplier_id)) {
            echo "SKIP: Product with SKU '$sku' already exists\n";
            $skipped++;
            continue;
        }
        
        // Generate unique SKU if needed
        $finalSku = $catalog->generateUniqueSkuForSupplier($sku, $supplier_id);
        if ($finalSku !== $sku) {
            echo "NOTE: SKU '$sku' adjusted to '$finalSku'\n";
        }
        
        // Begin transaction
        $db->beginTransaction();
        
        // Create catalog entry
        $catalog->sku = $finalSku;
        $catalog->name = $name;
        $catalog->description = $product['description'] ?? '';
        $catalog->category = $product['category'] ?? 'General';
        $catalog->unit_price = $product['unit_price'] ?? 0;
        $catalog->unit_type = $product['unit_type'] ?? 'per piece';
        $catalog->supplier_quantity = $product['supplier_quantity'] ?? 0;
        $catalog->reorder_threshold = 10;
        $catalog->location = '';
        
        if (!$catalog->createForSupplier($supplier_id)) {
            throw new Exception("Failed to create product");
        }
        
        $product_id = (int)$db->lastInsertId();
        
        // Add variations if they exist
        $variations = $product['variations'] ?? [];
        if (!empty($variations)) {
            $variationIndex = 0;
            foreach ($variations as $variation) {
                $varPrice = getVariationPrice($product['unit_price'], $variationIndex, count($variations));
                $varStock = getVariationStock($product['supplier_quantity'], $variationIndex, count($variations));
                
                $spVariation->createVariant(
                    $product_id,
                    $variation,
                    $product['unit_type'],
                    $varStock,
                    $varPrice
                );
                $variationIndex++;
            }
            
            // Update main product quantity to sum of variations
            $totalStock = array_sum(array_map(function($idx) use ($product, $variations) {
                return getVariationStock($product['supplier_quantity'], $idx, count($variations));
            }, array_keys($variations)));
            
            $minPrice = min(array_map(function($idx) use ($product, $variations) {
                return getVariationPrice($product['unit_price'], $idx, count($variations));
            }, array_keys($variations)));
            
            $updateStmt = $db->prepare("UPDATE supplier_catalog SET supplier_quantity = :qty, unit_price = :up WHERE id = :id");
            $updateStmt->execute([':qty' => $totalStock, ':up' => $minPrice, ':id' => $product_id]);
        }
        
        $db->commit();
        
        echo "✓ Inserted: $name (SKU: $finalSku)" . (count($variations) > 0 ? " with " . count($variations) . " variations" : "") . "\n";
        $inserted++;
        
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        echo "✗ ERROR: Failed to insert '$name': " . $e->getMessage() . "\n";
        $errors++;
    }
}

echo "\n";
echo "========================================\n";
echo "Insertion Complete!\n";
echo "========================================\n";
echo "Inserted: $inserted products\n";
echo "Skipped (duplicates): $skipped products\n";
echo "Errors: $errors products\n";
echo "Total processed: " . count($products) . " products\n";
echo "\n";
echo "You can now view these products in the supplier products page.\n";
?>

