<?php
// ---------------- ENABLE DEBUG ----------------
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Disable caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// ---------------- DOMPDF AUTOLOAD ----------------
require_once 'vendor/autoload.php';
use Dompdf\Dompdf;
use Dompdf\Options;

// ---------------- DB CONNECTION ----------------
$host = "localhost";
$db   = "hotelpavieshpark_flamingo";
$user = "hotelpavieshpark_datas";
$pass = "Developer@2025";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Exception $e) {
    die("DB Error: " . $e->getMessage());
}

// ---------------- DATA TRANSFER FUNCTION ----------------
function transferDataToItemsTable($pdo) {
    $checkTable = $pdo->query("SHOW TABLES LIKE 'items'");
    if ($checkTable->rowCount() == 0) {
        $createTable = "
            CREATE TABLE items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_number VARCHAR(100) NOT NULL,
                product_id VARCHAR(100),
                variant_id VARCHAR(100),
                product_name TEXT,
                product_quantity INT,
                product_price DECIMAL(10,2),
                total_price DECIMAL(10,2),
                shipping_price DECIMAL(10,2),
                billing_address JSON,
                shipping_address JSON,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_order_number (order_number)
            )
        ";
        $pdo->exec($createTable);
    }
    
    $checkExisting = $pdo->query("SELECT COUNT(*) as count FROM items");
    $existingCount = $checkExisting->fetch(PDO::FETCH_ASSOC)['count'];
    
    if ($existingCount == 0) {
        $transferQuery = "
            INSERT INTO items (
                order_number, product_id, variant_id, product_name, 
                product_quantity, product_price, total_price, shipping_price,
                billing_address, shipping_address, created_at
            )
            SELECT 
                order_number, product_id, variant_id, product_name,
                product_quantity, product_price, total_price, shipping_price,
                billing_address, shipping_address, created_at
            FROM custom_orders
        ";
        $pdo->exec($transferQuery);
    }
}

// ---------------- CHECK FOR PDF DOWNLOAD ----------------
if (isset($_GET['download']) && $_GET['download'] === 'pdf') {
    handlePdfDownload($pdo);
    exit;
}

// ---------------- MAIN LOGIC ----------------
if (isset($_GET['orders'])) {
    transferDataToItemsTable($pdo);
    $orderNumbers = explode(',', $_GET['orders']);
    
    $placeholders = str_repeat('?,', count($orderNumbers) - 1) . '?';
    $stmt = $pdo->prepare("SELECT * FROM items WHERE order_number IN ($placeholders) ORDER BY created_at DESC");
    $stmt->execute($orderNumbers);
    $allOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $groupedOrders = [];
    foreach ($allOrders as $order) {
        $orderNumber = $order['order_number'];
        if (!isset($groupedOrders[$orderNumber])) {
            $groupedOrders[$orderNumber] = [];
        }
        $groupedOrders[$orderNumber][] = $order;
    }
    
    generateBulkSlips($groupedOrders);
    
} else {
    transferDataToItemsTable($pdo);
    $orderId = $_GET['id'] ?? $_GET['order_id'] ?? $_GET['order_number'] ?? null;

    if (!$orderId) {
        $stmt = $pdo->query("SELECT id, order_number FROM items ORDER BY created_at DESC LIMIT 1");
        $latestOrder = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($latestOrder) {
            $orderId = $latestOrder['order_number'];
        } else {
            die("No orders found in database!");
        }
    }

    $stmt = $pdo->prepare("
        SELECT * FROM items 
        WHERE id = ? OR order_number = ? OR order_number LIKE ?
    ");
    $stmt->execute([$orderId, $orderId, "%$orderId%"]);

    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$orders) {
        die("Order not found for ID/Order Number: " . htmlspecialchars($orderId));
    }

    $orderNumber = $orders[0]['order_number'];
    $groupedOrders = [$orderNumber => $orders];
    
    generateBulkSlips($groupedOrders);
}

// ---------------- PDF HANDLER ----------------
function handlePdfDownload($pdo) {
    transferDataToItemsTable($pdo);
    
    if (isset($_GET['orders'])) {
        $orderNumbers = explode(',', $_GET['orders']);
        $placeholders = str_repeat('?,', count($orderNumbers) - 1) . '?';
        $stmt = $pdo->prepare("SELECT * FROM items WHERE order_number IN ($placeholders) ORDER BY created_at DESC");
        $stmt->execute($orderNumbers);
        $allOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $groupedOrders = [];
        foreach ($allOrders as $order) {
            $orderNumber = $order['order_number'];
            if (!isset($groupedOrders[$orderNumber])) {
                $groupedOrders[$orderNumber] = [];
            }
            $groupedOrders[$orderNumber][] = $order;
        }
        
        generateBulkPdf($groupedOrders);
    } else {
        $orderId = $_GET['id'] ?? $_GET['order_id'] ?? $_GET['order_number'] ?? null;
        
        if (!$orderId) {
            die("Order ID required for PDF download");
        }

        $stmt = $pdo->prepare("
            SELECT * FROM items 
            WHERE id = ? OR order_number = ? OR order_number LIKE ?
        ");
        $stmt->execute([$orderId, $orderId, "%$orderId%"]);

        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$orders) {
            die("Order not found for PDF download");
        }

        $orderNumber = $orders[0]['order_number'];
        $groupedOrders = [$orderNumber => $orders];
        
        generatePdf($groupedOrders);
    }
}

function generatePdf($groupedOrders) {
    ob_start();
    generateBulkSlips($groupedOrders, true);
    $html = ob_get_clean();
    
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    
    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    
    $orderNumber = key($groupedOrders);
    $filename = "packing-slip-" . preg_replace('/[^a-zA-Z0-9_-]/', '_', $orderNumber) . ".pdf";
    
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $dompdf->output();
    exit;
}

function generateBulkPdf($groupedOrders) {
    ob_start();
    generateBulkSlips($groupedOrders, true);
    $html = ob_get_clean();
    
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    
    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    
    $filename = "bulk-packing-slips-" . date('Y-m-d-H-i-s') . ".pdf";
    
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $dompdf->output();
    exit;
}

// ---------------- SLIP GENERATION ----------------
function generateBulkSlips($groupedOrders, $forPdf = false) {
    $isBulk = count($groupedOrders) > 1;
    $logoUrl = 'https://res.cloudinary.com/dueqir5hb/image/upload/v1763177600/fli-removebg-preview_mhceya.png';
    ?>
    <!DOCTYPE html>
    <html>
    <head>
    <meta charset="utf-8">
    <title><?= $isBulk ? 'Bulk Packing Slips' : 'Packing Slip' ?> - Flamingo Gifts</title>
    <style>
* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #f5f5f5;
    padding: 0;
    margin: 0;
}

.slip-wrapper {
    width: 300px;
    margin: 20px auto;
    background: white;
    padding: 0;
}

.slip {
    border: 2px solid #000;
    border-radius: 10px;
    padding: 0;
    overflow: hidden;
    page-break-after: avoid;
    background: white;
}

.slip:last-child {
    page-break-after: auto;
}

.header {
    border-bottom: 1px solid #000;
    padding: 10px 12px 8px 12px;
}

.logo-img {
    max-width: 95px;
    height: auto;
    margin-bottom: 2px;
    display: block;
}

.website {
    font-size: 7.5px;
    font-weight: normal;
}

.ship-section {
    border-bottom: 1px solid #000;
    padding: 10px 12px;
}

.ship-header {
    display: table;
    width: 100%;
    margin-bottom: 6px;
}

.ship-to-label {
    display: table-cell;
    font-size: 11px;
    font-weight: normal;
    width: 50%;
}

.order-id-section {
    display: table-cell;
    text-align: right;
    width: 50%;
    font-size: 10px;
}

.order-id-value {
    font-size: 15px;
    font-weight: bold;
    margin-left: 5px;
}

.customer-name {
    font-size: 13px;
    font-weight: bold;
    margin-bottom: 5px;
    text-transform: uppercase;
}

.address {
    font-size: 10px;
    line-height: 1.4;
    margin-bottom: 6px;
}

.phone {
    font-size: 11px;
    font-weight: normal;
}

.product-section {
    border-bottom: 1px solid #000;
}

.product-header {
    display: table;
    width: 100%;
    border-bottom: 1px solid #000;
}

.product-header-cell {
    display: table-cell;
    padding: 8px 12px;
    font-weight: bold;
    font-size: 10px;
}

.product-name-header {
    width: 65%;
    border-right: 1px solid #000;
}

.product-price-header {
    width: 35%;
    text-align: center;
}

.product-row {
    display: table;
    width: 100%;
}

.product-cell {
    display: table-cell;
    padding: 10px 12px;
    font-size: 10px;
}

.product-name-cell {
    width: 65%;
    border-right: 1px solid #000;
    text-transform: uppercase;
}

.product-price-cell {
    width: 35%;
    text-align: center;
}

.empty-space {
    height: 110px;
    border-bottom: 1px solid #000;
}

.return-section {
    border-bottom: 1px solid #000;
    display: table;
    width: 100%;
}

.return-address {
    display: table-cell;
    width: 60%;
    padding: 10px 12px;
    border-right: 1px solid #000;
    vertical-align: top;
}

.return-title {
    font-weight: bold;
    font-size: 9px;
    margin-bottom: 5px;
}

.return-text {
    font-size: 8px;
    line-height: 1.5;
}

.qr-section {
    display: table-cell;
    width: 40%;
    padding: 8px;
    text-align: center;
    vertical-align: middle;
}

.qr-label {
    font-size: 6.5px;
    font-weight: bold;
    margin-bottom: 5px;
    line-height: 1.2;
    text-transform: uppercase;
}

.qr-code {
    width: 70px;
    height: 70px;
    border: 1px solid #000;
    background: #fff;
    margin: 0 auto;
    display: block;  /* Change from 'flex' to 'block' */
    overflow: hidden;  /* Add this */
}

.footer {
    text-align: center;
    font-weight: bold;
    font-size: 8px;
    padding: 10px 12px;
    text-transform: uppercase;
}

.print-actions {
    text-align: center;
    margin: 20px 0;
}

.btn {
    display: inline-block;
    padding: 12px 30px;
    margin: 0 5px;
    color: white;
    text-decoration: none;
    border-radius: 8px;
    border: none;
    cursor: pointer;
    font-size: 15px;
    font-weight: bold;
    transition: all 0.3s;
}

.btn-download {
    background: #007bff;
}

.btn-download:hover { 
    background: #0056b3;
    transform: translateY(-2px);
}

.btn-print { 
    background: #28a745;
}

.btn-print:hover { 
    background: #1e7e34;
    transform: translateY(-2px);
}

@media print {
    body { 
        background: white;
        margin: 0;
        padding: 0;
    }
    .slip-wrapper { 
        width: 300px !important;
        margin:15mm auto 0 auto !important;
        padding: 0 !important;
    }
    .print-actions { 
        display: none !important;
    }
    .slip {
        page-break-after: always;
        margin: 0 auto;
    }
    @page {
        margin: 0;
        size: 80mm auto;
    }
}
    </style>
    </head>
    <body>

    <?php
    foreach ($groupedOrders as $orderNumber => $orders):
        $order = $orders[0];
        $shipping = json_decode($order['shipping_address'] ?? "{}", true);
    ?>
    
    <div class="slip-wrapper">
        <div class="slip">
            <div class="header">
                <img src="<?= $logoUrl ?>" alt="Flamingo Gifts" class="logo-img">
                <div class="website">www.FlamingoGifts.in</div>
            </div>

            <div class="ship-section">
                <div class="ship-header">
                    <div class="ship-to-label">Ship To:</div>
                    <div class="order-id-section">
                        ORDER ID : <span class="order-id-value"><?= htmlspecialchars($orderNumber) ?></span>
                    </div>
                </div>
                
                <div class="customer-name">
                    <?= strtoupper(formatShippingName($shipping)) ?>
                </div>
                
                <div class="address">
                    <?= formatShippingAddress($shipping) ?>
                </div>
                
                <?php if (!empty($shipping['phone'])): ?>
                <div class="phone">
                    Cell : <?= htmlspecialchars($shipping['phone']) ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="product-section">
                <div class="product-header">
                    <div class="product-header-cell product-name-header">PRODUCT</div>
                    <div class="product-header-cell product-price-header">PRICE</div>
                </div>
                
                <?php foreach ($orders as $row): ?>
                <div class="product-row">
                    <div class="product-cell product-name-cell">
                        <?= strtoupper(htmlspecialchars($row['product_name'] ?? 'PRODUCT')) ?>
                    </div>
                    <div class="product-cell product-price-cell">
                        <?= number_format($row['product_price'] ?? 0, 0) ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="empty-space"></div>

            <div class="return-section">
                <div class="return-address">
                    <div class="return-title">Return Address</div>
                    <div class="return-text">
                        <strong>FLAMINGO ADS</strong><br>
                        PSR STRET, SULLURUPETA,<br>
                        TIRUPATI DIST, AP - 524 121<br><br>
                        <strong>Cell : 9683 99 6664</strong>
                    </div>
                </div>
                <div class="qr-section">
                    <div class="qr-label">FOLLOW US ON INSTAGRAM</div>
                    <div class="qr-code">
    <img src="https://res.cloudinary.com/dueqir5hb/image/upload/v1763356227/Screenshot_2025-11-17_103757-removebg-preview_ngs5az.png" 
         alt="Instagram QR" 
         style="width: 100%; height: 100%; object-fit: cover;">
</div>
                </div>
            </div>

            <div class="footer">
                THANK YOU FOR SHOPPING WITH FLAMINGO GIFTS
            </div>
        </div>
    </div>
    
    <?php endforeach; ?>

    <?php if (!$forPdf): ?>
    <div class="print-actions">
        <?php if ($isBulk): ?>
        <a href="?orders=<?= implode(',', array_keys($groupedOrders)) ?>&download=pdf" class="btn btn-download">
            📄 Download PDF
        </a>
        <?php else: ?>
        <a href="?id=<?= key($groupedOrders) ?>&download=pdf" class="btn btn-download">
            📄 Download PDF
        </a>
        <?php endif; ?>
        <button onclick="window.print()" class="btn btn-print">
            🖨️ Print
        </button>
    </div>
    <?php endif; ?>

    </body>
    </html>
    <?php
}

// ---------------- HELPER FUNCTIONS ----------------
function formatShippingName($addr) {
    if (!$addr || !is_array($addr)) return "N/A";
    
    if (!empty($addr['name'])) return $addr['name'];
    
    $name = trim(($addr['first_name'] ?? '') . ' ' . ($addr['last_name'] ?? ''));
    return $name ?: 'N/A';
}

function formatShippingAddress($addr) {
    if (!$addr || !is_array($addr)) return "N/A";
    
    $parts = [];
    
    if (!empty($addr['address1'])) $parts[] = $addr['address1'];
    if (!empty($addr['address2'])) $parts[] = $addr['address2'];
    if (!empty($addr['city'])) $parts[] = $addr['city'];
    if (!empty($addr['state'])) $parts[] = $addr['state'];
    if (!empty($addr['zip'])) $parts[] = $addr['zip'];
    
    return implode(", ", $parts);
}
?>