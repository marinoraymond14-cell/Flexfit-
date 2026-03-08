<?php
declare(strict_types=1);

// Purpose: CSV exports for transactions/top-selling products with optional date filters.

require_once __DIR__ . '/../includes/init.php';

// Reports export is admin-only.
require_admin();

$fromDate = sanitize_input($_GET['from'] ?? '');
$toDate = sanitize_input($_GET['to'] ?? '');
$type = sanitize_input($_GET['type'] ?? 'transactions');

$isValidDate = static function (string $value): bool {
    if ($value === '') {
        return true;
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date instanceof DateTime && $date->format('Y-m-d') === $value;
};

if (!$isValidDate($fromDate) || !$isValidDate($toDate)) {
    set_flash('error', 'Invalid export date filter.');
    redirect('admin/reports.php');
}

if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    set_flash('error', 'Invalid export date range.');
    redirect('admin/reports.php');
}

if (!in_array($type, ['transactions', 'top_products'], true)) {
    set_flash('error', 'Invalid export type.');
    redirect('admin/reports.php');
}

$conditions = [];
$params = [];

if ($fromDate !== '') {
    $conditions[] = 'DATE(s.created_at) >= :from_date';
    $params['from_date'] = $fromDate;
}

if ($toDate !== '') {
    $conditions[] = 'DATE(s.created_at) <= :to_date';
    $params['to_date'] = $toDate;
}

$whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
$filenameSuffix = ($fromDate !== '' || $toDate !== '') ? '_' . ($fromDate !== '' ? $fromDate : 'start') . '_to_' . ($toDate !== '' ? $toDate : 'today') : '_all_time';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $type . $filenameSuffix . '.csv"');

$out = fopen('php://output', 'wb');
if ($out === false) {
    exit;
}

if ($type === 'transactions') {
    fputcsv($out, ['Sale ID', 'Cashier', 'Items', 'Item Names', 'Total Amount', 'Date']);

    $stmt = $pdo->prepare(
        "SELECT s.id, a.username,
                (SELECT SUM(quantity) FROM sales_items si WHERE si.sale_id = s.id) AS total_items,
                (SELECT GROUP_CONCAT(si.product_name ORDER BY si.id SEPARATOR ', ')
                 FROM sales_items si
                 WHERE si.sale_id = s.id) AS sold_items,
                s.total_amount, s.created_at
         FROM sales s
         INNER JOIN accounts a ON a.id = s.cashier_id
         {$whereSql}
         ORDER BY s.created_at DESC"
    );
    $stmt->execute($params);

    foreach ($stmt->fetchAll() as $row) {
        fputcsv($out, [
            (string) $row['id'],
            (string) $row['username'],
            (string) ($row['total_items'] ?? 0),
            (string) ($row['sold_items'] ?? ''),
            number_format((float) $row['total_amount'], 2, '.', ''),
            (string) $row['created_at'],
        ]);
    }
} else {
    fputcsv($out, ['Product ID', 'Product Name', 'Units Sold', 'Gross Sales']);

    $stmt = $pdo->prepare(
        "SELECT si.product_id, si.product_name,
                SUM(si.quantity) AS units_sold,
                COALESCE(SUM(si.line_total), 0) AS gross_sales
         FROM sales_items si
         INNER JOIN sales s ON s.id = si.sale_id
         {$whereSql}
         GROUP BY si.product_id, si.product_name
         ORDER BY units_sold DESC, gross_sales DESC"
    );
    $stmt->execute($params);

    foreach ($stmt->fetchAll() as $row) {
        fputcsv($out, [
            (string) $row['product_id'],
            (string) $row['product_name'],
            (string) $row['units_sold'],
            number_format((float) $row['gross_sales'], 2, '.', ''),
        ]);
    }
}

fclose($out);
exit;
