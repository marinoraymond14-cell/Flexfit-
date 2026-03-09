<?php
declare(strict_types=1);

// Purpose: Admin sales analytics (daily/weekly/monthly) and top products.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Reports are admin-only.
require_admin();

// Read and validate optional date filters from query string.
$fromDate = sanitize_input($_GET['from'] ?? '');
$toDate = sanitize_input($_GET['to'] ?? '');
$isValidDate = static function (string $value): bool {
    if ($value === '') {
        return true;
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date instanceof DateTime && $date->format('Y-m-d') === $value;
};

if (!$isValidDate($fromDate) || !$isValidDate($toDate)) {
    set_flash('error', 'Invalid date filter. Please use a valid YYYY-MM-DD date.');
    redirect('admin/reports.php');
}

if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    set_flash('error', 'Invalid date range. "From" date cannot be later than "To" date.');
    redirect('admin/reports.php');
}

$conditions = [];
$params = [];

// Handle text search (Order ID or Cashier Username)
$searchTerm = sanitize_input($_GET['q'] ?? '');
$accountJoin = '';
if ($searchTerm !== '') {
    $accountJoin = 'INNER JOIN accounts a ON a.id = s.cashier_id';
    $conditions[] = '(a.username LIKE :q OR s.id = :q_id)';
    $params['q'] = '%' . $searchTerm . '%';
    // If search term is numeric, it might be an ID search, otherwise use 0 which won't match a valid ID easily.
    $params['q_id'] = is_numeric($searchTerm) ? (int)$searchTerm : 0;
}

// Build dynamic WHERE conditions based on supplied date filters.
if ($fromDate !== '') {
    $conditions[] = 'DATE(s.created_at) >= :from_date';
    $params['from_date'] = $fromDate;
}

if ($toDate !== '') {
    $conditions[] = 'DATE(s.created_at) <= :to_date';
    $params['to_date'] = $toDate;
}

$whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Fetch summary values for the selected date range.
$totalStmt = $pdo->prepare("SELECT COUNT(*) AS sales_count, COALESCE(SUM(s.total_amount), 0) AS revenue FROM sales s {$accountJoin} {$whereSql}");
$totalStmt->execute($params);
$summary = $totalStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];

// Always show headline metrics for current periods.
$todayStmt = $pdo->prepare(
    'SELECT COUNT(*) AS sales_count, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE DATE(created_at) = CURDATE()'
);
$todayStmt->execute();
$todaySummary = $todayStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];

$weekStmt = $pdo->prepare(
    'SELECT COUNT(*) AS sales_count, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE YEARWEEK(created_at, 1) = YEARWEEK(CURDATE(), 1)'
);
$weekStmt->execute();
$weekSummary = $weekStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];

$monthStmt = $pdo->prepare(
    'SELECT COUNT(*) AS sales_count, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())'
);
$monthStmt->execute();
$monthSummary = $monthStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];

// Daily summary table.
$dailyStmt = $pdo->prepare(
    "SELECT DATE(s.created_at) AS sale_date,
            COUNT(*) AS sales_count,
            COALESCE(SUM(s.total_amount), 0) AS revenue
     FROM sales s
     {$accountJoin}
     {$whereSql}
     GROUP BY DATE(s.created_at)
     ORDER BY sale_date DESC
     LIMIT 14"
);
$dailyStmt->execute($params);
$dailyRows = $dailyStmt->fetchAll();

// Weekly summary table.
$weeklyStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(DATE_SUB(DATE(s.created_at), INTERVAL WEEKDAY(s.created_at) DAY), '%Y-%m-%d') AS week_start,
            COUNT(*) AS sales_count,
            COALESCE(SUM(s.total_amount), 0) AS revenue
     FROM sales s
     {$accountJoin}
     {$whereSql}
     GROUP BY YEARWEEK(s.created_at, 1)
     ORDER BY week_start DESC
     LIMIT 8"
);
$weeklyStmt->execute($params);
$weeklyRows = $weeklyStmt->fetchAll();

// Monthly summary table.
$monthlyStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(s.created_at, '%Y-%m') AS sales_month,
            COUNT(*) AS sales_count,
            COALESCE(SUM(s.total_amount), 0) AS revenue
     FROM sales s
     {$accountJoin}
     {$whereSql}
     GROUP BY YEAR(s.created_at), MONTH(s.created_at)
     ORDER BY sales_month DESC
     LIMIT 12"
);
$monthlyStmt->execute($params);
$monthlyRows = $monthlyStmt->fetchAll();

// Top-selling products by quantity and revenue.
$topProductsStmt = $pdo->prepare(
    "SELECT si.product_id,
            si.product_name,
            SUM(si.quantity) AS units_sold,
            COALESCE(SUM(si.line_total), 0) AS gross_sales
     FROM sales_items si
     INNER JOIN sales s ON s.id = si.sale_id
     {$accountJoin}
     {$whereSql}
     GROUP BY si.product_id, si.product_name
     ORDER BY units_sold DESC, gross_sales DESC
     LIMIT 10"
);
$topProductsStmt->execute($params);
$topProducts = $topProductsStmt->fetchAll();

// Fetch detailed transaction rows for the table.
$reportStmt = $pdo->prepare(
    "SELECT s.id, s.total_amount, s.created_at, a.username,
            (SELECT SUM(quantity) FROM sales_items si WHERE si.sale_id = s.id) AS total_items,
            (SELECT GROUP_CONCAT(si.product_name ORDER BY si.id SEPARATOR ', ')
             FROM sales_items si
             WHERE si.sale_id = s.id) AS sold_items
     FROM sales s
     INNER JOIN accounts a ON a.id = s.cashier_id
     {$whereSql}
     ORDER BY s.created_at DESC"
);
$reportStmt->execute($params);
$rows = $reportStmt->fetchAll();

// Render report filters, metrics, and transaction list.
render_header('Sales & Revenue Reports', 'admin/reports.php');
?>
<section class="card">
    <div class="section-head">
        <h3>Filter Reports</h3>
    </div>
    <form method="get" class="inline-form" action="<?= e(url('admin/reports.php')) ?>" novalidate>
        <?php if ($searchTerm !== ''): ?>
            <input type="hidden" name="q" value="<?= e($searchTerm) ?>">
        <?php endif; ?>
        <label for="from">From</label>
        <input type="date" id="from" name="from" value="<?= e($fromDate) ?>">

        <label for="to">To</label>
        <input type="date" id="to" name="to" value="<?= e($toDate) ?>">

        <button type="submit" class="btn btn-primary">Apply</button>
        <a class="btn btn-secondary" href="<?= e(url('admin/reports.php')) ?>">Reset</a>
    </form>
</section>

<?php if ($searchTerm !== ''): ?>
    <p class="muted" style="margin-top: -8px; margin-bottom: 16px;">Search results for: <strong><?= e($searchTerm) ?></strong></p>
<?php endif; ?>

<div class="metrics-grid">
    <div class="card metric-card"><h3>Filtered Sales</h3><p><?= e((string) $summary['sales_count']) ?></p></div>
    <div class="card metric-card"><h3>Filtered Revenue</h3><p><?= e(money((float) $summary['revenue'])) ?></p></div>
    <div class="card metric-card"><h3>Today Revenue</h3><p><?= e(money((float) $todaySummary['revenue'])) ?></p></div>
    <div class="card metric-card"><h3>This Month Revenue</h3><p><?= e(money((float) $monthSummary['revenue'])) ?></p></div>
</div>

<div class="dashboard-grid">
    <section class="card">
        <h3>Daily Sales</h3>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Date</th>
                    <th>Sales</th>
                    <th>Revenue</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$dailyRows): ?>
                    <tr><td colspan="3" class="muted">No daily data found.</td></tr>
                <?php endif; ?>
                <?php foreach ($dailyRows as $row): ?>
                    <tr>
                        <td><?= e((string) $row['sale_date']) ?></td>
                        <td><?= e((string) $row['sales_count']) ?></td>
                        <td><?= e(money((float) $row['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <h3>Top Selling Products</h3>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Product</th>
                    <th>Units Sold</th>
                    <th>Gross Sales</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$topProducts): ?>
                    <tr><td colspan="3" class="muted">No product sales data found.</td></tr>
                <?php endif; ?>
                <?php foreach ($topProducts as $product): ?>
                    <tr>
                        <td><?= e((string) $product['product_name']) ?></td>
                        <td><?= e((string) $product['units_sold']) ?></td>
                        <td><?= e(money((float) $product['gross_sales'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<div class="dashboard-grid">
    <section class="card">
        <h3>Weekly Revenue Summary</h3>
        <p class="muted">Current week: <?= e((string) $weekSummary['sales_count']) ?> sales, <?= e(money((float) $weekSummary['revenue'])) ?></p>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Week Start</th>
                    <th>Sales</th>
                    <th>Revenue</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$weeklyRows): ?>
                    <tr><td colspan="3" class="muted">No weekly data found.</td></tr>
                <?php endif; ?>
                <?php foreach ($weeklyRows as $week): ?>
                    <tr>
                        <td><?= e((string) $week['week_start']) ?></td>
                        <td><?= e((string) $week['sales_count']) ?></td>
                        <td><?= e(money((float) $week['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <h3>Monthly Revenue Summary</h3>
        <p class="muted">Current month: <?= e((string) $monthSummary['sales_count']) ?> sales, <?= e(money((float) $monthSummary['revenue'])) ?></p>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Month</th>
                    <th>Sales</th>
                    <th>Revenue</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$monthlyRows): ?>
                    <tr><td colspan="3" class="muted">No monthly data found.</td></tr>
                <?php endif; ?>
                <?php foreach ($monthlyRows as $month): ?>
                    <tr>
                        <td><?= e((string) $month['sales_month']) ?></td>
                        <td><?= e((string) $month['sales_count']) ?></td>
                        <td><?= e(money((float) $month['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<section class="card">
    <h3>Transactions</h3>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Sale #</th>
                <th>Cashier</th>
                <th>Items</th>
                <th>Item Names</th>
                <th>Total</th>
                <th>Date</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="6" class="muted">No sales data found.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= e((string) $row['id']) ?></td>
                    <td><?= e($row['username']) ?></td>
                    <td><?= e((string) ($row['total_items'] ?? 0)) ?></td>
                    <td><?= e((string) ($row['sold_items'] ?? '-')) ?></td>
                    <td><?= e(money((float) $row['total_amount'])) ?></td>
                    <td><?= e((string) $row['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>
