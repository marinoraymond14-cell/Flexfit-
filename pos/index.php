<?php
declare(strict_types=1);

// Purpose: POS workflow (product browsing/search, cart actions, and checkout transaction).

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Allow only cashier/user role into POS.
require_role('user');
$user = current_user();
$imagesEnabled = has_product_images_table($pdo);
$searchTerm = sanitize_input($_GET['q'] ?? '');
$requestedCategory = strtolower(sanitize_input($_GET['category'] ?? ''));
$categoryKeywords = [
    't-shirt' => ['t-shirt', 'shirt', 'tee'],
    'hoodie' => ['hoodie'],
    'pants' => ['pants', 'pant', 'trouser', 'jeans'],
    'shorts' => ['shorts', 'short'],
];
$categoryFilter = isset($categoryKeywords[$requestedCategory]) ? $requestedCategory : '';

// Ensure cart session structure exists.
if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// Handle POS actions posted from forms.
if (is_post()) {
    verify_csrf();

    $action = sanitize_input($_POST['action'] ?? '');

    if ($action === 'add') {
        // Add selected product and quantity to cart after stock validation.
        $productId = to_int($_POST['product_id'] ?? 0);
        $quantity = max(1, to_int($_POST['quantity'] ?? 1, 1));

        $stmt = $pdo->prepare('SELECT id, name, stock FROM products WHERE id = :id AND archived_at IS NULL LIMIT 1');
        $stmt->execute(['id' => $productId]);
        $product = $stmt->fetch();

        if (!$product) {
            set_flash('error', 'Product not found.');
            redirect('pos/index.php');
        }

        $currentQty = (int) ($_SESSION['cart'][$productId] ?? 0);
        $newQty = $currentQty + $quantity;

        if ($newQty > (int) $product['stock']) {
            set_flash('error', 'Cannot add more than available stock for ' . (string) $product['name'] . '.');
            redirect('pos/index.php');
        }

        if (!empty($_POST['buy_now'])) {
            $_SESSION['direct_checkout'] = [$productId => $newQty];
            redirect('pos/index.php?checkout=direct');
        }
        
        $_SESSION['cart'][$productId] = $newQty;
        set_flash('success', 'Item added to cart.');
        redirect('pos/index.php?added=1');
    }

    if ($action === 'update') {
        // Update cart quantities or remove items.
        if (isset($_POST['remove_id'])) {
            $removeId = to_int($_POST['remove_id'] ?? 0);
            unset($_SESSION['cart'][$removeId]);
            set_flash('success', 'Item removed from cart.');
            redirect('pos/index.php');
        }

        $quantities = $_POST['quantities'] ?? [];
        if (!is_array($quantities)) {
            set_flash('error', 'Invalid cart update payload.');
            redirect('pos/index.php');
        }

        foreach ($quantities as $productIdRaw => $quantityRaw) {
            $productId = to_int($productIdRaw);
            $quantity = to_int($quantityRaw);

            if ($productId <= 0) {
                continue;
            }

            if ($quantity <= 0) {
                unset($_SESSION['cart'][$productId]);
                continue;
            }

            $stockStmt = $pdo->prepare('SELECT stock FROM products WHERE id = :id LIMIT 1');
            $stockStmt->execute(['id' => $productId]);
            $product = $stockStmt->fetch();

            if (!$product) {
                unset($_SESSION['cart'][$productId]);
                continue;
            }

            if ($quantity > (int) $product['stock']) {
                set_flash('error', 'Requested quantity exceeds stock for product ID ' . (string) $productId . '.');
                redirect('pos/index.php');
            }

            $_SESSION['cart'][$productId] = $quantity;
        }

        set_flash('success', 'Cart updated.');
        redirect('pos/index.php');
    }

    if ($action === 'checkout') {
        // Finalize checkout using a DB transaction.
        $isDirect = sanitize_input($_POST['checkout_type'] ?? '') === 'direct';
        $cart = $isDirect ? ($_SESSION['direct_checkout'] ?? []) : $_SESSION['cart'];
        if (!$cart) {
            set_flash('error', 'Cart is empty.');
            redirect('pos/index.php');
        }

        $paymentMethod = sanitize_input($_POST['payment_method'] ?? 'Cash');
        $allowedMethods = ['Cash', 'GCash', 'Credit/Debit Card'];
        if (!in_array($paymentMethod, $allowedMethods, true)) {
            $paymentMethod = 'Cash';
        }

        try {
            $pdo->beginTransaction();

            // Build validated line items and compute total while rows are locked.
            $items = [];
            $totalAmount = 0.0;

            $productStmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id LIMIT 1 FOR UPDATE');

            foreach ($cart as $productId => $qty) {
                $productId = (int) $productId;
                $qty = (int) $qty;

                if ($qty <= 0) {
                    continue;
                }

                $productStmt->execute(['id' => $productId]);
                $product = $productStmt->fetch();

                if (!$product) {
                    throw new RuntimeException('A product in your cart no longer exists.');
                }

                if ((int) $product['stock'] < $qty) {
                    throw new RuntimeException('Insufficient stock for ' . (string) $product['name'] . '.');
                }

                $price = (float) $product['price'];
                $lineTotal = $price * $qty;
                $totalAmount += $lineTotal;

                $items[] = [
                    'id' => (int) $product['id'],
                    'name' => (string) $product['name'],
                    'price' => $price,
                    'qty' => $qty,
                    'line_total' => $lineTotal,
                ];
            }

            if (!$items) {
                throw new RuntimeException('Cart has no valid items.');
            }

            // Create sale header with payment method.
            $saleStmt = $pdo->prepare('INSERT INTO sales (cashier_id, total_amount, payment_method) VALUES (:cashier_id, :total_amount, :payment_method)');
            $saleStmt->execute([
                'cashier_id' => (int) $user['id'],
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod,
            ]);

            $saleId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                'INSERT INTO sales_items (sale_id, product_id, product_name, quantity, unit_price, line_total)
                 VALUES (:sale_id, :product_id, :product_name, :quantity, :unit_price, :line_total)'
            );
            $stockUpdateStmt = $pdo->prepare('UPDATE products SET stock = stock - :qty WHERE id = :id');

            // Insert each sale item and decrement product stock.
            foreach ($items as $item) {
                $itemStmt->execute([
                    'sale_id' => $saleId,
                    'product_id' => $item['id'],
                    'product_name' => $item['name'],
                    'quantity' => $item['qty'],
                    'unit_price' => $item['price'],
                    'line_total' => $item['line_total'],
                ]);

                $stockUpdateStmt->execute([
                    'qty' => $item['qty'],
                    'id' => $item['id'],
                ]);
            }

            // Commit transaction and clear cart on success.
            $pdo->commit();
            
            if ($isDirect) {
                unset($_SESSION['direct_checkout']);
            } else {
                $_SESSION['cart'] = [];
            }

            // Also clear saved cart from DB.
            try {
                $clearCartStmt = $pdo->prepare('DELETE FROM saved_carts WHERE user_id = :uid');
                $clearCartStmt->execute(['uid' => (int) $user['id']]);
            } catch (Throwable) {}

            set_flash('success', 'Checkout complete. Sale #' . (string) $saleId . ' recorded.');
            
            // Redirect to receipt page instead of reloading POS
            redirect('pos/receipt.php?id=' . $saleId);
        } catch (Throwable $exception) {
            // Roll back all DB changes if any step fails.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'An error occurred during checkout. Please try again.');
            error_log('Checkout error: ' . $exception->getMessage());
            redirect('pos/index.php');
        }
    }
}

// Load product list with optional search term (exclude archived).
$productsSql = $imagesEnabled
    ? 'SELECT p.id, p.name, p.size, p.price, p.stock, pi.image_path
       FROM products p
       LEFT JOIN product_images pi ON pi.product_id = p.id'
    : 'SELECT p.id, p.name, p.size, p.price, p.stock, "" AS image_path
       FROM products p';
$productsParams = [];
$productsConditions = ['p.archived_at IS NULL'];
if ($searchTerm !== '') {
    $productsConditions[] = 'p.name LIKE :keyword';
    $productsParams['keyword'] = '%' . $searchTerm . '%';
}
if ($categoryFilter !== '') {
    $catClauses = [];
    foreach ($categoryKeywords[$categoryFilter] as $index => $keyword) {
        $paramName = 'cat_' . $index;
        $catClauses[] = 'p.name LIKE :' . $paramName;
        $productsParams[$paramName] = '%' . $keyword . '%';
    }
    if ($catClauses) {
        $productsConditions[] = '(' . implode(' OR ', $catClauses) . ')';
    }
}
$productsSql .= ' WHERE ' . implode(' AND ', $productsConditions);
$productsSql .= ' ORDER BY p.name ASC';

$productsStmt = $pdo->prepare($productsSql);
$productsStmt->execute($productsParams);
$products = $productsStmt->fetchAll();

// Build display-ready cart data and grand total.
$cart = $_SESSION['cart'];
$cartItems = [];
$grandTotal = 0.0;
$totalQty = 0;

if ($cart) {
    $ids = array_keys($cart);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $cartSql = $imagesEnabled
        ? "SELECT p.id, p.name, p.size, p.price, p.stock, pi.image_path
           FROM products p
           LEFT JOIN product_images pi ON pi.product_id = p.id
           WHERE p.id IN ({$placeholders})"
        : "SELECT p.id, p.name, p.size, p.price, p.stock, '' AS image_path
           FROM products p
           WHERE p.id IN ({$placeholders})";

    $cartStmt = $pdo->prepare($cartSql);
    $cartStmt->execute(array_map('intval', $ids));
    $productMap = [];

    foreach ($cartStmt->fetchAll() as $product) {
        $productMap[(int) $product['id']] = $product;
    }

    foreach ($cart as $id => $qty) {
        $id = (int) $id;
        $qty = (int) $qty;

        if (!isset($productMap[$id])) {
            continue;
        }

        $product = $productMap[$id];
        $lineTotal = (float) $product['price'] * $qty;
        $grandTotal += $lineTotal;
        $totalQty += $qty;

        $cartItems[] = [
            'id' => $id,
            'name' => (string) $product['name'],
            'size' => (string) ($product['size'] ?? 'M'),
            'price' => (float) $product['price'],
            'stock' => (int) $product['stock'],
            'image_path' => (string) ($product['image_path'] ?? ''),
            'qty' => $qty,
            'line_total' => $lineTotal,
        ];
    }
}

// Build checkout summary if direct checkout requested
$checkoutItems = $cartItems;
$checkoutTotalQty = $totalQty;
$checkoutGrandTotal = $grandTotal;

if (isset($_GET['checkout']) && $_GET['checkout'] === 'direct' && !empty($_SESSION['direct_checkout'])) {
    $checkoutItems = [];
    $checkoutGrandTotal = 0.0;
    $checkoutTotalQty = 0;
    
    $directIds = array_keys($_SESSION['direct_checkout']);
    $directPlaceholders = implode(',', array_fill(0, count($directIds), '?'));
    
    $directSql = $imagesEnabled
        ? "SELECT p.id, p.name, p.size, p.price, p.stock, pi.image_path
           FROM products p
           LEFT JOIN product_images pi ON pi.product_id = p.id
           WHERE p.id IN ({$directPlaceholders})"
        : "SELECT p.id, p.name, p.size, p.price, p.stock, '' AS image_path
           FROM products p
           WHERE p.id IN ({$directPlaceholders})";

    $directStmt = $pdo->prepare($directSql);
    $directStmt->execute(array_map('intval', $directIds));
    $directMap = [];

    foreach ($directStmt->fetchAll() as $product) {
        $directMap[(int) $product['id']] = $product;
    }

    foreach ($_SESSION['direct_checkout'] as $id => $qty) {
        $id = (int) $id;
        $qty = (int) $qty;

        if (!isset($directMap[$id])) {
            continue;
        }

        $product = $directMap[$id];
        $lineTotal = (float) $product['price'] * $qty;
        $checkoutGrandTotal += $lineTotal;
        $checkoutTotalQty += $qty;

        $checkoutItems[] = [
            'id' => $id,
            'name' => (string) $product['name'],
            'size' => (string) ($product['size'] ?? 'M'),
            'price' => (float) $product['price'],
            'stock' => (int) $product['stock'],
            'image_path' => (string) ($product['image_path'] ?? ''),
            'qty' => $qty,
            'line_total' => $lineTotal,
        ];
    }
}
?>


<?php
// Render POS page.
render_header('Clothing POS', 'pos/index.php');
?>
<div class="user-pos-layout pos-layout-full">
    <section class="user-pos-menu card">
        <div class="user-pos-menu-head">
            <h3>Clothing Menu</h3>
            <p>
                <?= e(count($products) . ' items available') ?>
                <?php if ($categoryFilter !== ''): ?>
                    | <?= e(strtoupper($categoryFilter)) ?>
                <?php endif; ?>
            </p>
        </div>

        <?php if ($searchTerm !== ''): ?>
            <p class="muted">Search results for: <strong><?= e($searchTerm) ?></strong></p>
        <?php endif; ?>

        <!-- Cart toggle button (floating) -->
        <?php if ($cartItems): ?>
            <button type="button" class="cart-fab" id="cart-fab" onclick="openCartDrawer()">
                🛒 <span class="cart-fab-count"><?= e((string) $totalQty) ?></span>
            </button>
        <?php endif; ?>

        <!-- Quick-access category pills -->
        <div class="pos-category-pills">
            <a href="<?= e(url('pos/index.php')) ?>" class="pill <?= $categoryFilter === '' ? 'active' : '' ?>">All Items</a>
            <a href="<?= e(url('pos/index.php?category=t-shirt')) ?>" class="pill <?= $categoryFilter === 't-shirt' ? 'active' : '' ?>">T-Shirts</a>
            <a href="<?= e(url('pos/index.php?category=hoodie')) ?>" class="pill <?= $categoryFilter === 'hoodie' ? 'active' : '' ?>">Hoodies</a>
            <a href="<?= e(url('pos/index.php?category=pants')) ?>" class="pill <?= $categoryFilter === 'pants' ? 'active' : '' ?>">Pants</a>
            <a href="<?= e(url('pos/index.php?category=shorts')) ?>" class="pill <?= $categoryFilter === 'shorts' ? 'active' : '' ?>">Shorts</a>
        </div>

        <div class="clothing-grid">
            <?php if (!$products): ?>
                <p class="muted">No clothing items found<?= $searchTerm !== '' ? ' for "' . e($searchTerm) . '"' : '' ?>.</p>
            <?php endif; ?>
            <?php foreach ($products as $product): ?>
                <article class="clothing-card <?= (int) $product['stock'] <= LOW_STOCK_THRESHOLD ? 'row-alert' : '' ?>"
                    <?php if ((int) $product['stock'] > 0): ?>
                        onclick="openProductModal(<?= e((string) $product['id']) ?>, '<?= e(addslashes($product['name'])) ?>', <?= e((string) $product['price']) ?>, <?= e((string) $product['stock']) ?>, '<?= e(addslashes(product_image_url((string) ($product['image_path'] ?? '')))) ?>')"
                        style="cursor:pointer"
                    <?php endif; ?>
                >
                    <img src="<?= e(product_image_url((string) ($product['image_path'] ?? ''))) ?>" alt="<?= e($product['name']) ?>">
                    <div class="clothing-card-body">
                        <div class="clothing-card-top">
                            <h4><?= e($product['name']) ?></h4>
                            <span>STK: <?= e((string) $product['stock']) ?></span>
                        </div>
                        <div class="clothing-card-bottom">
                            <strong><?= e(money((float) $product['price'])) ?></strong>
                            <?php if ((int) $product['stock'] <= 0): ?>
                                <span class="role-badge role-user">Out of stock</span>
                            <?php else: ?>
                                <form method="post" action="<?= e(url('pos/index.php')) ?>" onclick="event.stopPropagation();" class="buy-now-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="add">
                                    <input type="hidden" name="product_id" value="<?= e((string) $product['id']) ?>">
                                    <input type="hidden" name="quantity" value="1">
                                    <input type="hidden" name="buy_now" value="1">
                                    <button type="submit" class="btn btn-buy-now">Buy Now</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<!-- ========== PRODUCT SELECTION MODAL ========== -->
<div class="modal-backdrop" id="product-modal-backdrop" onclick="closeProductModal()"></div>
<div class="modal-panel product-modal" id="product-modal">
    <button type="button" class="modal-close" onclick="closeProductModal()">✕</button>
    <div class="product-modal-content">
        <img id="pm-image" src="" alt="">
        <div class="product-modal-details">
            <h2 id="pm-name"></h2>
            <p class="product-modal-price" id="pm-price"></p>
            <p class="product-modal-stock muted" id="pm-stock"></p>

            <label class="modal-label">Select Size</label>
            <div class="size-picker" id="pm-sizes">
                <?php foreach (PRODUCT_SIZES as $s): ?>
                    <button type="button" class="size-option" data-size="<?= e($s) ?>" onclick="selectSize(this)"><?= e($s) ?></button>
                <?php endforeach; ?>
            </div>

            <label class="modal-label">Quantity</label>
            <div class="qty-picker">
                <button type="button" class="qty-btn" onclick="changeModalQty(-1)">−</button>
                <input type="number" id="pm-qty" value="1" min="1" max="999">
                <button type="button" class="qty-btn" onclick="changeModalQty(1)">+</button>
            </div>

            <form method="post" action="<?= e(url('pos/index.php')) ?>" id="pm-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" id="pm-product-id" value="">
                <input type="hidden" name="quantity" id="pm-quantity-hidden" value="1">
                <button type="submit" class="btn btn-primary product-modal-add">Add to Cart</button>
            </form>
        </div>
    </div>
</div>

<!-- ========== CART SLIDE-OVER DRAWER ========== -->
<div class="slideover-backdrop" id="cart-backdrop" onclick="closeCartDrawer()"></div>
<aside class="slideover-drawer" id="cart-drawer">
    <div class="slideover-header">
        <h3>Your Cart</h3>
        <button type="button" class="modal-close" onclick="closeCartDrawer()">✕</button>
    </div>

    <form method="post" action="<?= e(url('pos/index.php')) ?>" id="cart-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update">
        <div class="order-items">
            <?php if (!$cartItems): ?>
                <p class="muted" style="padding:20px 0">No items yet.</p>
            <?php endif; ?>
            <?php foreach ($cartItems as $item): ?>
                <div class="order-item">
                    <img src="<?= e(product_image_url((string) ($item['image_path'] ?? ''))) ?>" alt="<?= e($item['name']) ?>">
                    <div class="order-item-info">
                        <strong><?= e($item['name']) ?></strong>
                        <span><?= e(money($item['price'])) ?> · <?= e($item['size']) ?></span>
                    </div>
                    <input class="cart-qty" type="number" name="quantities[<?= e((string) $item['id']) ?>]" value="<?= e((string) $item['qty']) ?>" min="0" max="<?= e((string) $item['stock']) ?>" data-price="<?= e((string) $item['price']) ?>">
                    <span class="line-total"><?= e(money($item['line_total'])) ?></span>
                    <button type="submit" class="btn btn-danger btn-sm" name="remove_id" value="<?= e((string) $item['id']) ?>">✕</button>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="order-panel-actions">
            <button type="submit" class="btn btn-secondary">Update Cart</button>
            <div class="grand-total">
                <span class="cart-total-qty" id="cart-total-qty"><?= e((string) $totalQty) ?> item<?= $totalQty !== 1 ? 's' : '' ?></span>
                <strong id="grand-total-text"><?= e(money($grandTotal)) ?></strong>
            </div>
        </div>
    </form>

    <?php if ($cartItems): ?>
        <button type="button" class="btn btn-primary order-submit" onclick="openCheckoutModal()">Place Order</button>
    <?php else: ?>
        <button type="button" class="btn btn-primary order-submit" disabled>Place Order</button>
    <?php endif; ?>
</aside>

<!-- ========== CHECKOUT CONFIRMATION MODAL ========== -->
<div class="modal-backdrop" id="checkout-modal-backdrop" onclick="closeCheckoutModal()"></div>
<div class="modal-panel checkout-modal" id="checkout-modal">
    <button type="button" class="modal-close" onclick="closeCheckoutModal()">✕</button>
    <h2>Confirm Order</h2>
    <p class="muted">Review your order before placing it.</p>

    <div class="checkout-summary">
        <?php foreach ($checkoutItems as $item): ?>
            <div class="checkout-item">
                <span><?= e($item['name']) ?> (<?= e($item['size']) ?>)</span>
                <span>×<?= e((string) $item['qty']) ?></span>
                <strong><?= e(money($item['line_total'])) ?></strong>
            </div>
        <?php endforeach; ?>
        <div class="checkout-total">
            <span>Total (<?= e((string) $checkoutTotalQty) ?> item<?= $checkoutTotalQty !== 1 ? 's' : '' ?>)</span>
            <strong><?= e(money($checkoutGrandTotal)) ?></strong>
        </div>
    </div>

    <!-- Payment Method Selector -->
    <div class="payment-method-section">
        <label class="modal-label">Payment Method</label>
        <div class="payment-method-options" id="payment-methods">
            <label class="payment-option active">
                <input type="radio" name="payment_method_select" value="Cash" checked>
                <span class="payment-option-icon">💵</span>
                <span class="payment-option-label">Cash</span>
            </label>
            <label class="payment-option">
                <input type="radio" name="payment_method_select" value="GCash">
                <span class="payment-option-icon">📱</span>
                <span class="payment-option-label">GCash</span>
            </label>
            <label class="payment-option">
                <input type="radio" name="payment_method_select" value="Credit/Debit Card">
                <span class="payment-option-icon">💳</span>
                <span class="payment-option-label">Card</span>
            </label>
        </div>
    </div>

    <div class="checkout-actions">
        <button type="button" class="btn btn-secondary" onclick="closeCheckoutModal()">Cancel</button>
        <form method="post" action="<?= e(url('pos/index.php')) ?>" style="display:inline" id="checkout-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="checkout">
            <?php if (isset($_GET['checkout']) && $_GET['checkout'] === 'direct'): ?>
            <input type="hidden" name="checkout_type" value="direct">
            <?php endif; ?>
            <input type="hidden" name="payment_method" id="checkout-payment-method" value="Cash">
            <button type="submit" class="btn btn-primary">Confirm & Pay</button>
        </form>
    </div>
</div>

<script>
(function () {
    const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });

    // ---- Product selection modal ----
    window.openProductModal = function (id, name, price, stock, image) {
        document.getElementById('pm-image').src = image;
        document.getElementById('pm-name').textContent = name;
        document.getElementById('pm-price').textContent = currency.format(price);
        document.getElementById('pm-stock').textContent = 'In stock: ' + stock;
        document.getElementById('pm-product-id').value = id;
        document.getElementById('pm-qty').value = '1';
        document.getElementById('pm-qty').max = stock;
        document.getElementById('pm-quantity-hidden').value = '1';

        // Reset size selection
        document.querySelectorAll('.size-option').forEach(btn => btn.classList.remove('active'));
        document.querySelectorAll('.size-option')[2].classList.add('active'); // default M

        document.getElementById('product-modal').classList.add('open');
        document.getElementById('product-modal-backdrop').classList.add('open');
    };

    window.closeProductModal = function () {
        document.getElementById('product-modal').classList.remove('open');
        document.getElementById('product-modal-backdrop').classList.remove('open');
    };

    window.selectSize = function (btn) {
        document.querySelectorAll('.size-option').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
    };

    window.changeModalQty = function (delta) {
        const input = document.getElementById('pm-qty');
        const min = 1;
        const max = Number(input.max) || 999;
        const next = Math.min(max, Math.max(min, Number(input.value) + delta));
        input.value = next;
        document.getElementById('pm-quantity-hidden').value = next;
    };

    document.getElementById('pm-qty').addEventListener('input', function () {
        document.getElementById('pm-quantity-hidden').value = this.value;
    });

    // ---- Cart slide-over drawer ----
    window.openCartDrawer = function () {
        document.getElementById('cart-drawer').classList.add('open');
        document.getElementById('cart-backdrop').classList.add('open');
    };

    window.closeCartDrawer = function () {
        document.getElementById('cart-drawer').classList.remove('open');
        document.getElementById('cart-backdrop').classList.remove('open');
    };

    // Auto-open cart drawer ONLY if we just added an item
    <?php if (isset($_GET['added'])): ?>
    openCartDrawer();
    <?php endif; ?>

    // Auto-open checkout modal if Buy Now was clicked
    <?php if (isset($_GET['checkout'])): ?>
    openCheckoutModal();
    <?php endif; ?>

    // ---- Checkout confirmation modal ----
    window.openCheckoutModal = function () {
        closeCartDrawer();
        setTimeout(function () {
            document.getElementById('checkout-modal').classList.add('open');
            document.getElementById('checkout-modal-backdrop').classList.add('open');
        }, 200);
    };

    window.closeCheckoutModal = function () {
        document.getElementById('checkout-modal').classList.remove('open');
        document.getElementById('checkout-modal-backdrop').classList.remove('open');
    };

    // ---- Payment method selection ----
    var paymentRadios = document.querySelectorAll('input[name="payment_method_select"]');
    paymentRadios.forEach(function (radio) {
        radio.addEventListener('change', function () {
            document.getElementById('checkout-payment-method').value = this.value;
            // Update active class
            document.querySelectorAll('.payment-option').forEach(function (opt) {
                opt.classList.remove('active');
            });
            this.closest('.payment-option').classList.add('active');
        });
    });

    // ---- Cart recalculation ----
    const qtyInputs = document.querySelectorAll('.cart-qty');
    function recalculate() {
        let total = 0;
        let totalItems = 0;
        qtyInputs.forEach((input) => {
            const qty = Number(input.value) || 0;
            const price = Number(input.dataset.price) || 0;
            const lineTotal = qty * price;
            const lineCell = input.closest('.order-item')?.querySelector('.line-total');
            if (lineCell) lineCell.textContent = currency.format(lineTotal);
            total += lineTotal;
            totalItems += qty;
        });
        const totalEl = document.getElementById('grand-total-text');
        if (totalEl) totalEl.textContent = currency.format(total);
        const qtyEl = document.getElementById('cart-total-qty');
        if (qtyEl) qtyEl.textContent = totalItems + ' item' + (totalItems !== 1 ? 's' : '');
    }
    qtyInputs.forEach(input => input.addEventListener('input', recalculate));
})();
</script>
<?php render_footer(); ?>
