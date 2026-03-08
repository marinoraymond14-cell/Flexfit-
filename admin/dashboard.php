<?php
declare(strict_types=1);

// Purpose: Admin dashboard metrics, low-stock alerts, and recent transaction list.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Restrict dashboard access to admin role only.
require_admin();
$imagesEnabled = has_product_images_table($pdo);
$rangeKey = strtolower(sanitize_input($_GET['range'] ?? 'today'));
$rangeOptions = [
    'today' => ['label' => 'Today', 'days' => 1],
    '7d' => ['label' => 'Last 7 Days', 'days' => 7],
    '30d' => ['label' => 'Last 30 Days', 'days' => 30],
];
if (!isset($rangeOptions[$rangeKey])) {
    $rangeKey = 'today';
}

$rangeDays = (int) $rangeOptions[$rangeKey]['days'];
$rangeLabel = (string) $rangeOptions[$rangeKey]['label'];
$rangeStartDate = date('Y-m-d', strtotime('-' . ($rangeDays - 1) . ' days'));
$rangeEndDate = date('Y-m-d');
$previousEndDate = date('Y-m-d', strtotime($rangeStartDate . ' -1 day'));
$previousStartDate = date('Y-m-d', strtotime($previousEndDate . ' -' . ($rangeDays - 1) . ' days'));
$trendDays = $rangeDays === 1 ? 14 : $rangeDays;
$trendStartDate = date('Y-m-d', strtotime('-' . ($trendDays - 1) . ' days'));
$trendLabel = 'Last ' . $trendDays . ' Days';
$rangeUrl = static fn(string $key): string => url('admin/dashboard.php?range=' . rawurlencode($key));
$reportsUrl = url('admin/reports.php?' . http_build_query([
    'from' => $rangeStartDate,
    'to' => $rangeEndDate,
]));
$exportTopProductsUrl = url('admin/reports_export.php?' . http_build_query([
    'type' => 'top_products',
    'from' => $rangeStartDate,
    'to' => $rangeEndDate,
]));
$exportTransactionsUrl = url('admin/reports_export.php?' . http_build_query([
    'type' => 'transactions',
    'from' => $rangeStartDate,
    'to' => $rangeEndDate,
]));

// Collect headline dashboard metrics.
$totalProductsStmt = $pdo->prepare('SELECT COUNT(*) FROM products');
$totalProductsStmt->execute();
$totalProducts = (int) $totalProductsStmt->fetchColumn();

$salesCurrentStmt = $pdo->prepare(
    'SELECT COUNT(*) AS sales_count, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE DATE(created_at) BETWEEN :range_start AND :range_end'
);
$salesCurrentStmt->execute([
    'range_start' => $rangeStartDate,
    'range_end' => $rangeEndDate,
]);
$currentData = $salesCurrentStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];
$salesCurrent = (int) ($currentData['sales_count'] ?? 0);
$revenueCurrent = (float) ($currentData['revenue'] ?? 0);

$salesPreviousStmt = $pdo->prepare(
    'SELECT COUNT(*) AS sales_count, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE DATE(created_at) BETWEEN :prev_start AND :prev_end'
);
$salesPreviousStmt->execute([
    'prev_start' => $previousStartDate,
    'prev_end' => $previousEndDate,
]);
$previousData = $salesPreviousStmt->fetch() ?: ['sales_count' => 0, 'revenue' => 0];
$salesPrevious = (int) ($previousData['sales_count'] ?? 0);
$revenuePrevious = (float) ($previousData['revenue'] ?? 0);

$totalRevenueStmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) FROM sales');
$totalRevenueStmt->execute();
$totalRevenue = (float) ($totalRevenueStmt->fetchColumn() ?: 0);

// Load products at/below threshold for low-stock alerts.
$lowStockStmt = $pdo->prepare('SELECT id, name, stock FROM products WHERE stock <= :threshold ORDER BY stock ASC, name ASC');
$lowStockStmt->execute(['threshold' => LOW_STOCK_THRESHOLD]);
$lowStockProducts = $lowStockStmt->fetchAll();
$lowStockCount = count($lowStockProducts);

// Get total product count.
$productsStmt = $pdo->prepare('SELECT COUNT(*) FROM products');
$productsStmt->execute();
$productsCount = (int) $productsStmt->fetchColumn();

// --- Feature: Dummy Email Alerting for Low Stock ---
// In a real environment, this would be wrapped in a queue/cron job, preventing spam on every page load.
if ($lowStockCount > 0) {
    $to = 'admin@flexfit.local';
    $subject = 'FlexFit Apparel: Low Stock Alert';
    $message = "You have {$lowStockCount} item(s) running low on stock (<= " . LOW_STOCK_THRESHOLD . "). Please restock soon.";
    $headers = 'From: noreply@flexfit.local' . "\r\n" . 'X-Mailer: PHP/' . phpversion();
    // mail($to, $subject, $message, $headers); // Uncomment when SMTP is configured
}

// Load latest transactions for quick dashboard visibility.
$recentStmt = $pdo->prepare(
    "SELECT s.id, s.total_amount, s.created_at, a.username,
            (SELECT si.product_name
             FROM sales_items si
             WHERE si.sale_id = s.id
             ORDER BY si.id ASC
             LIMIT 1) AS first_item
     FROM sales s
     INNER JOIN accounts a ON a.id = s.cashier_id
     WHERE DATE(s.created_at) BETWEEN :range_start AND :range_end
     ORDER BY s.created_at DESC
     LIMIT 5"
);
$recentStmt->execute([
    'range_start' => $rangeStartDate,
    'range_end' => $rangeEndDate,
]);
$recentSales = $recentStmt->fetchAll();

// Build range-aligned revenue trend points.
$trendStmt = $pdo->prepare(
    'SELECT DATE(created_at) AS sale_date, COALESCE(SUM(total_amount), 0) AS revenue
     FROM sales
     WHERE DATE(created_at) BETWEEN :trend_start AND :trend_end
     GROUP BY DATE(created_at)
     ORDER BY sale_date ASC'
);
$trendStmt->execute([
    'trend_start' => $trendStartDate,
    'trend_end' => $rangeEndDate,
]);
$trendRows = $trendStmt->fetchAll();
$trendMap = [];
foreach ($trendRows as $trendRow) {
    $trendMap[(string) $trendRow['sale_date']] = (float) ($trendRow['revenue'] ?? 0);
}

$trendDates = [];
$trendValues = [];
for ($i = $trendDays - 1; $i >= 0; $i--) {
    $dateKey = date('Y-m-d', strtotime("-{$i} days"));
    $trendDates[] = $dateKey;
    $trendValues[] = $trendMap[$dateKey] ?? 0.0;
}

$trendMax = max($trendValues ?: [1.0]);
if ($trendMax <= 0) {
    $trendMax = 1.0;
}
$trendAxisMax = max(40000.0, round($trendMax / 10000) * 10000);
if ($trendAxisMax <= 0) {
    $trendAxisMax = 40000.0;
}

$trendCount = count($trendValues);
$chartBaseline = 44.0;
$chartTop = 8.0;
$chartRange = $chartBaseline - $chartTop;
$trendLinePoints = [];
$trendXValues = [];
$trendYValues = [];

for ($i = 0; $i < $trendCount; $i++) {
    $x = $trendCount > 1 ? round(($i / ($trendCount - 1)) * 100, 2) : 0.0;
    $ratio = $trendAxisMax > 0 ? min(1.0, ($trendValues[$i] / $trendAxisMax)) : 0.0;
    $y = round($chartBaseline - ($ratio * $chartRange), 2);
    $trendLinePoints[] = $x . ',' . $y;
    $trendXValues[] = $x;
    $trendYValues[] = $y;
}

$trendLinePolyline = implode(' ', $trendLinePoints);
$trendAreaPath = 'M0,' . $chartBaseline . ' L' . implode(' L', $trendLinePoints) . ' L100,' . $chartBaseline . ' Z';
$trendGuideY = [
    round($chartTop, 2),
    round($chartTop + ($chartRange / 2), 2),
    round($chartBaseline, 2),
];

$peakTrendValue = max($trendValues ?: [0.0]);
$tooltipIndex = (int) floor(max(0, $trendCount - 1) / 2);
if ($peakTrendValue > 0) {
    foreach ($trendValues as $index => $value) {
        if ((float) $value === (float) $peakTrendValue) {
            $tooltipIndex = (int) $index;
            break;
        }
    }
}
$tooltipX = (float) ($trendXValues[$tooltipIndex] ?? 50.0);
$tooltipY = (float) ($trendYValues[$tooltipIndex] ?? $chartBaseline);
$tooltipDate = date('l, M d', strtotime($trendDates[$tooltipIndex] ?? date('Y-m-d')));
$tooltipValue = (float) ($trendValues[$tooltipIndex] ?? 0.0);
$tooltipLeft = min(84.0, max(16.0, $tooltipX));

$trendTickIndexes = [];
$trendTickTarget = min(7, max(1, $trendCount));
if ($trendCount <= 1) {
    $trendTickIndexes[] = 0;
} else {
    for ($i = 0; $i < $trendTickTarget; $i++) {
        $computedIndex = (int) round(($i / max(1, ($trendTickTarget - 1))) * ($trendCount - 1));
        $trendTickIndexes[$computedIndex] = $computedIndex;
    }
}

$trendTickLabels = [];
foreach (array_values($trendTickIndexes) as $tickIndex) {
    if (isset($trendDates[$tickIndex])) {
        $trendTickLabels[] = date('M j', strtotime($trendDates[$tickIndex]));
    }
}

// Last 7 days order counts (Sun-Sat) for "Most Active Day" panel.
$weekActivityStmt = $pdo->prepare(
    'SELECT DAYOFWEEK(created_at) AS dow, COUNT(*) AS sales_count
     FROM sales
     WHERE DATE(created_at) BETWEEN :range_start AND :range_end
     GROUP BY DAYOFWEEK(created_at)'
);
$weekActivityStmt->execute([
    'range_start' => $rangeStartDate,
    'range_end' => $rangeEndDate,
]);
$weekRows = $weekActivityStmt->fetchAll();
$weekMap = [
    1 => 0, // Sun
    2 => 0, // Mon
    3 => 0, // Tue
    4 => 0, // Wed
    5 => 0, // Thu
    6 => 0, // Fri
    7 => 0, // Sat
];
foreach ($weekRows as $weekRow) {
    $dow = (int) ($weekRow['dow'] ?? 0);
    if (isset($weekMap[$dow])) {
        $weekMap[$dow] = (int) ($weekRow['sales_count'] ?? 0);
    }
}
$weekMax = max($weekMap ?: [1]);
if ($weekMax <= 0) {
    $weekMax = 1;
}

$weekLabels = [
    1 => 'Sun',
    2 => 'Mon',
    3 => 'Tue',
    4 => 'Wed',
    5 => 'Thu',
    6 => 'Fri',
    7 => 'Sat',
];
$mostActiveCount = max($weekMap);
$mostActiveDay = 'N/A';
foreach ($weekMap as $dow => $count) {
    if ($count === $mostActiveCount && $mostActiveCount > 0) {
        $mostActiveDay = $weekLabels[$dow];
        break;
    }
}

// Top products for bottom table panel.
$topProductsSql = $imagesEnabled
    ? 'SELECT si.product_id, si.product_name, SUM(si.quantity) AS units_sold,
              COALESCE(SUM(si.line_total), 0) AS gross_sales,
              COALESCE(MAX(p.stock), 0) AS current_stock,
              COALESCE(MAX(pi.image_path), "") AS image_path
       FROM sales_items si
       INNER JOIN sales s ON s.id = si.sale_id
       LEFT JOIN products p ON p.id = si.product_id
       LEFT JOIN product_images pi ON pi.product_id = p.id
       WHERE DATE(s.created_at) BETWEEN :range_start AND :range_end
       GROUP BY si.product_id, si.product_name
       ORDER BY units_sold DESC, gross_sales DESC
       LIMIT 5'
    : 'SELECT si.product_id, si.product_name, SUM(si.quantity) AS units_sold,
              COALESCE(SUM(si.line_total), 0) AS gross_sales,
              COALESCE(MAX(p.stock), 0) AS current_stock,
              "" AS image_path
       FROM sales_items si
       INNER JOIN sales s ON s.id = si.sale_id
       LEFT JOIN products p ON p.id = si.product_id
       WHERE DATE(s.created_at) BETWEEN :range_start AND :range_end
       GROUP BY si.product_id, si.product_name
       ORDER BY units_sold DESC, gross_sales DESC
       LIMIT 5';

$topProductsStmt = $pdo->prepare($topProductsSql);
$topProductsStmt->execute([
    'range_start' => $rangeStartDate,
    'range_end' => $rangeEndDate,
]);
$topProducts = $topProductsStmt->fetchAll();

$changePercent = static function (float|int $current, float|int $previous): float {
    $currentValue = (float) $current;
    $previousValue = (float) $previous;
    if ($previousValue <= 0) {
        if ($currentValue <= 0) {
            return 0.0;
        }
        return 100.0;
    }

    return (($currentValue - $previousValue) / $previousValue) * 100;
};

$salesChange = $changePercent($salesCurrent, $salesPrevious);
$revenueChange = $changePercent($revenueCurrent, $revenuePrevious);
$repeatRate = max(10, min(95, (int) round(($salesCurrent / max(1, $salesPrevious + $salesCurrent)) * 100)));
$salesTrendClass = $salesChange >= 0 ? 'dashboard-delta up' : 'dashboard-delta down';
$revenueTrendClass = $revenueChange >= 0 ? 'dashboard-delta up' : 'dashboard-delta down';
$salesTrendLabel = sprintf('%+.1f%%', $salesChange);
$revenueTrendLabel = sprintf('%+.1f%%', $revenueChange);
$revenueTitle = $rangeKey === 'today' ? 'Revenue Today' : 'Revenue (' . $rangeLabel . ')';
$salesTitle = $rangeKey === 'today' ? 'Total Sales' : 'Total Sales (' . $rangeLabel . ')';
$periodCompareLabel = $rangeDays === 1 ? 'vs yesterday' : 'vs previous ' . $rangeDays . '-day period';

// Render dashboard UI with all collected datasets.
render_header('Dashboard', 'admin/dashboard.php');
?>
<div class="dashboard-v2 dashboard-v2-no-container">
    <section class="dashboard-v2-toolbar">
        <h2 style="display: flex; align-items: center; gap: 12px; margin: 0; font-size: 1.8rem;">
            <img src="<?= e(url('assets/uploads/products/flexfitlogo.png')) ?>" alt="FlexFit Logo" style="max-height: 40px; width: auto; border-radius: 4px;">
            Overview
        </h2>
        <div class="dashboard-v2-toolbar-actions">
            <a class="dashboard-filter-chip <?= $rangeKey === 'today' ? 'active' : '' ?>" href="<?= e($rangeUrl('today')) ?>">Today</a>
            <a class="dashboard-filter-chip <?= $rangeKey === '7d' ? 'active' : '' ?>" href="<?= e($rangeUrl('7d')) ?>">Last 7 Days</a>
            <a class="dashboard-filter-chip <?= $rangeKey === '30d' ? 'active' : '' ?>" href="<?= e($rangeUrl('30d')) ?>">Last 30 Days <span class="dashboard-caret" aria-hidden="true">&#9662;</span></a>
            <a class="dashboard-open-btn" href="<?= e($reportsUrl) ?>">Open Reports</a>
        </div>
    </section>

    <div class="dashboard-v2-metrics">
        <article class="card dashboard-kpi dashboard-kpi-revenue">
            <div class="dashboard-kpi-head">
                <h3><?= e($revenueTitle) ?></h3>
                <span class="dashboard-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" focusable="false"><path d="M4 15.5 10 10l4 4 6-6"></path><path d="M16 8h4v4"></path></svg>
                </span>
            </div>
            <p class="dashboard-kpi-value"><?= e(money($revenueCurrent)) ?></p>
            <p class="dashboard-kpi-sub"><span class="<?= e($revenueTrendClass) ?>"><?= e($revenueTrendLabel) ?></span> <?= e($periodCompareLabel) ?></p>
        </article>

        <article class="card dashboard-kpi dashboard-kpi-sales">
            <div class="dashboard-kpi-head">
                <h3><?= e($salesTitle) ?></h3>
                <span class="dashboard-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" focusable="false"><rect x="5" y="7" width="14" height="10" rx="2"></rect><path d="M8 11h8"></path></svg>
                </span>
            </div>
            <p class="dashboard-kpi-value"><?= e((string) $salesCurrent) ?></p>
            <p class="dashboard-kpi-sub">vs. <?= e((string) $salesPrevious) ?> previous period <span class="<?= e($salesTrendClass) ?>"><?= e($salesTrendLabel) ?></span></p>
        </article>

        <article class="card dashboard-kpi <?= $lowStockCount > 0 ? 'dashboard-kpi-danger' : 'dashboard-kpi-products' ?>" style="<?= $lowStockCount > 0 ? 'border: 2px solid #dc2626; background: #fef2f2;' : '' ?>">
            <div class="dashboard-kpi-head">
                <h3 style="<?= $lowStockCount > 0 ? 'color: #991b1b;' : '' ?>">Inventory Alerts</h3>
                <span class="dashboard-kpi-icon <?= $lowStockCount > 0 ? 'warn' : '' ?>" aria-hidden="true" style="<?= $lowStockCount > 0 ? 'color: #dc2626;' : '' ?>">
                    <svg viewBox="0 0 24 24" focusable="false"><path d="M12 3 2 20h20L12 3Z"></path><path d="M12 9v5"></path><circle cx="12" cy="17" r="1"></circle></svg>
                </span>
            </div>
            <p class="dashboard-kpi-value <?= $lowStockCount > 0 ? 'warn' : '' ?>" style="<?= $lowStockCount > 0 ? 'color: #dc2626;' : '' ?>">
                <?= $lowStockCount > 0 ? e((string) $lowStockCount) . ' Low Stock' : 'All Good' ?>
            </p>
            <p class="dashboard-kpi-sub" style="<?= $lowStockCount > 0 ? 'color: #991b1b;' : '' ?>">
                <?= $lowStockCount > 0 ? 'Please restock these items soon.' : e((string) $totalProducts) . ' active items in catalog' ?>
            </p>
        </article>
    </div>

    <div class="dashboard-v2-main">
        <section class="card dashboard-trend-card">
            <div class="dashboard-card-head">
                <h3>Revenue Trend <span>(<?= e($trendLabel) ?>)</span></h3>
                <span class="muted"><?= e($trendLabel) ?></span>
            </div>
            <div class="dashboard-trend-wrap">
                <div class="dashboard-trend-y">
                    <span><?= e(money($trendAxisMax)) ?></span>
                    <span><?= e(money($trendAxisMax / 2)) ?></span>
                    <span><?= e(money(0)) ?></span>
                </div>
                <div class="dashboard-trend-plot">
                    <svg class="dashboard-trend-svg" viewBox="0 0 100 52" preserveAspectRatio="none" aria-hidden="true">
                        <?php foreach ($trendGuideY as $guideY): ?>
                            <line x1="0" y1="<?= e((string) $guideY) ?>" x2="100" y2="<?= e((string) $guideY) ?>" class="trend-grid-line"></line>
                        <?php endforeach; ?>
                        <path d="<?= e($trendAreaPath) ?>" class="trend-area"></path>
                        <polyline points="<?= e($trendLinePolyline) ?>" class="trend-line"></polyline>
                        <line x1="<?= e((string) $tooltipX) ?>" y1="<?= e((string) $chartTop) ?>" x2="<?= e((string) $tooltipX) ?>" y2="<?= e((string) $chartBaseline) ?>" class="trend-guide"></line>
                        <circle cx="<?= e((string) $tooltipX) ?>" cy="<?= e((string) $tooltipY) ?>" r="1.4" class="trend-point"></circle>
                    </svg>
                    <div class="dashboard-trend-tooltip" style="left: <?= e(number_format($tooltipLeft, 2, '.', '')) ?>%;">
                        <strong><?= e($tooltipDate) ?></strong>
                        <span><?= e(money($tooltipValue)) ?></span>
                    </div>
                    <div class="dashboard-trend-axis">
                        <?php foreach ($trendTickLabels as $tickLabel): ?>
                            <span><?= e($tickLabel) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </section>

        <div class="dashboard-v2-side">
            <section class="card dashboard-active-card">
                <div class="dashboard-card-head">
                    <h3>Most Active Day</h3>
                    <span class="muted"><?= e((string) $mostActiveCount) ?> sales</span>
                </div>
                <div class="dashboard-week-strip">
                    <?php foreach ($weekMap as $dow => $count): ?>
                        <?php
                        $isPeak = $count === $mostActiveCount && $mostActiveCount > 0;
                        $barHeight = max(12, (int) round(($count / $weekMax) * 46));
                        if ($isPeak) {
                            $barHeight = max(30, $barHeight);
                        }
                        ?>
                        <div class="weekday-pill-col">
                            <div class="weekday-pill <?= $isPeak ? 'active' : '' ?>" style="--h: <?= e((string) $barHeight) ?>px"></div>
                            <span><?= e($weekLabels[$dow]) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="card dashboard-repeat-card">
                <div class="dashboard-card-head">
                    <h3>Repeat Customer Rate</h3>
                </div>
                <div class="repeat-gauge" style="--rate: <?= e((string) $repeatRate) ?>">
                    <div>
                        <strong><?= e((string) $repeatRate) ?>%</strong>
                        <span>On track to 80% target</span>
                    </div>
                </div>
                <p class="dashboard-repeat-foot">Best day: <?= e($mostActiveDay) ?></p>
            </section>
        </div>
    </div>

    <div class="dashboard-v2-bottom">
        <section class="card dashboard-bottom-card dashboard-best-card">
            <div class="dashboard-best-head">
                <h3>Best Selling Products</h3>
                <div class="dashboard-best-head-actions">
                    <a class="dashboard-action-btn" href="<?= e(url('admin/product_create.php')) ?>">+ Add Product</a>
                </div>
            </div>
            <?php if (!$topProducts): ?>
                <p class="muted">No product sales data found for <?= e(strtolower($rangeLabel)) ?>.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="dashboard-best-table">
                        <thead>
                        <tr>
                            <th>Product</th>
                            <th>Sold</th>
                            <th>Revenue</th>
                            <th>Stock</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($topProducts as $product): ?>
                            <?php
                            $productName = trim((string) ($product['product_name'] ?? 'Product'));
                            $nameText = strlen($productName) > 30 ? substr($productName, 0, 27) . '...' : $productName;
                            $unitsSold = (int) ($product['units_sold'] ?? 0);
                            $grossSales = (float) ($product['gross_sales'] ?? 0);
                            $stock = (int) ($product['current_stock'] ?? 0);
                            $isLowStock = $stock <= LOW_STOCK_THRESHOLD;
                            $imagePath = (string) ($product['image_path'] ?? '');
                            ?>
                            <tr>
                                <td class="best-name">
                                    <img class="dashboard-product-thumb" src="<?= e(product_image_url($imagePath)) ?>" alt="<?= e($nameText) ?>">
                                </td>
                                <td class="best-sold"><?= e(number_format($unitsSold)) ?></td>
                                <td class="best-revenue"><?= e(money($grossSales)) ?></td>
                                <td><span class="dashboard-stock-pill"><?= e((string) $stock) ?></span></td>
                                <td><span class="dashboard-status-pill <?= $isLowStock ? 'low' : 'good' ?>"><?= $isLowStock ? 'Low Stock' : 'In Stock' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card dashboard-bottom-card dashboard-recent-card">
            <div class="section-head">
                <h3>Recent Transactions</h3>
                <span class="muted">All time revenue: <?= e(money($totalRevenue)) ?></span>
            </div>
            <?php if (!$recentSales): ?>
                <p class="muted">No transactions found for <?= e(strtolower($rangeLabel)) ?>.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="dashboard-recent-table">
                        <thead>
                        <tr>
                            <th>Order ID</th>
                            <th>Customer</th>
                            <th>Product</th>
                            <th>Amount</th>
                            <th>Date</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recentSales as $sale): ?>
                            <?php
                            $orderCode = 'BC.' . str_pad((string) ((int) ($sale['id'] ?? 0)), 4, '0', STR_PAD_LEFT);
                            $itemName = trim((string) ($sale['first_item'] ?? '-'));
                            $itemLabel = strlen($itemName) > 22 ? substr($itemName, 0, 19) . '...' : $itemName;
                            ?>
                            <tr>
                                <td><?= e($orderCode) ?></td>
                                <td><?= e((string) ($sale['username'] ?? '-')) ?></td>
                                <td><?= e($itemLabel) ?></td>
                                <td><?= e(money((float) ($sale['total_amount'] ?? 0))) ?></td>
                                <td><?= e(date('M d', strtotime((string) ($sale['created_at'] ?? date('Y-m-d'))))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php render_footer(); ?>
