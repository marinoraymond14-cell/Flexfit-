<?php
declare(strict_types=1);

// Purpose: Display and print a 58mm thermal-friendly receipt for a given sale.

require_once __DIR__ . '/../includes/init.php';

// Allow only cashier/user role or admin to view receipts.
if (!is_logged_in()) {
    redirect('auth/login.php');
}

$saleId = to_int($_GET['id'] ?? 0);

if ($saleId <= 0) {
    set_flash('error', 'Invalid receipt ID.');
    redirect('pos/index.php');
}

// Fetch sale header (including payment_method).
$saleStmt = $pdo->prepare('
    SELECT s.id, s.total_amount, s.payment_method, s.created_at, a.username AS cashier_name
    FROM sales s
    LEFT JOIN accounts a ON a.id = s.cashier_id
    WHERE s.id = :id
    LIMIT 1
');
$saleStmt->execute(['id' => $saleId]);
$sale = $saleStmt->fetch();

if (!$sale) {
    set_flash('error', 'Receipt not found.');
    redirect('pos/index.php');
}

// Fetch sale items
$itemsStmt = $pdo->prepare('
    SELECT product_name, quantity, unit_price, line_total
    FROM sales_items
    WHERE sale_id = :sale_id
    ORDER BY id ASC
');
$itemsStmt->execute(['sale_id' => $saleId]);
$items = $itemsStmt->fetchAll();

// Compute total quantity
$totalQuantity = 0;
foreach ($items as $item) {
    $totalQuantity += (int) $item['quantity'];
}

$paymentMethod = (string) ($sale['payment_method'] ?? 'Cash');

$cssVersion = file_exists(__DIR__ . '/../assets/css/styles.css') ? (string) filemtime(__DIR__ . '/../assets/css/styles.css') : '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt #<?= e((string) $sale['id']) ?> | <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/styles.css') . '?v=' . $cssVersion) ?>">
</head>
<body class="receipt-page">

<div class="receipt-wrapper">
    <!-- Non-printable action bar -->
    <div class="receipt-actions no-print">
        <a href="<?= e(url('pos/index.php')) ?>" class="btn btn-secondary">← Back to POS</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">🖨️ Print Receipt</button>
    </div>

    <!-- Printable Receipt Paper -->
    <div class="receipt-paper">
        <div class="receipt-header">
            <h2>FLEXFIT APPAREL</h2>
            <p>123 Fashion Street, Retail City</p>
            <p>VAT Reg TIN: 000-123-456-000</p>
        </div>

        <div class="receipt-meta">
            <div>
                <span>Receipt #:</span>
                <strong><?= e(str_pad((string) $sale['id'], 6, '0', STR_PAD_LEFT)) ?></strong>
            </div>
            <div>
                <span>Date:</span>
                <strong><?= e(date('M d, Y h:i A', strtotime((string) $sale['created_at']))) ?></strong>
            </div>
            <div>
                <span>Cashier:</span>
                <strong><?= e((string) $sale['cashier_name']) ?></strong>
            </div>
            <div>
                <span>Payment:</span>
                <strong><?= e($paymentMethod) ?></strong>
            </div>
        </div>

        <div class="receipt-items">
            <table>
                <thead>
                    <tr>
                        <th class="col-qty">Q</th>
                        <th class="col-desc">Item</th>
                        <th class="col-price">Amt</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td class="col-qty"><?= e((string) $item['quantity']) ?></td>
                            <td class="col-desc">
                                <?= e((string) $item['product_name']) ?>
                                <small>@ <?= e(money((float) $item['unit_price'])) ?></small>
                            </td>
                            <td class="col-price"><?= e(money((float) $item['line_total'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="receipt-subtotal">
            <span>Items: <?= e((string) $totalQuantity) ?></span>
            <span>Payment: <?= e($paymentMethod) ?></span>
        </div>

        <div class="receipt-total">
            <span>Total Due</span>
            <strong><?= e(money((float) $sale['total_amount'])) ?></strong>
        </div>

        <div class="receipt-footer">
            <p>Thank you for shopping with us!</p>
            <p>Please keep this receipt for returns or exchanges within 7 days.</p>
        </div>
    </div>
</div>

<script>
    // Auto-trigger print dialog slightly after page load so styles have time to apply
    window.onload = function() {
        setTimeout(function() {
            window.print();
        }, 500);
    };
</script>
</body>
</html>
