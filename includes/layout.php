<?php
declare(strict_types=1);

// Purpose: Shared HTML layout (sidebar/topbar/footer), flashes, and sidebar toggle behavior.

function sidebar_icon(string $href): string
{
    return match ($href) {
        'admin/dashboard.php' => '<svg viewBox="0 0 24 24" focusable="false"><rect x="3" y="3" width="8" height="8" rx="2"></rect><rect x="13" y="3" width="8" height="5" rx="2"></rect><rect x="13" y="10" width="8" height="11" rx="2"></rect><rect x="3" y="13" width="8" height="8" rx="2"></rect></svg>',
        'admin/products.php' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M3 7.5 12 3l9 4.5-9 4.5L3 7.5Z"></path><path d="M3 7.5V16.5L12 21l9-4.5V7.5"></path><path d="M12 12v9"></path></svg>',
        'admin/product_archive.php' => '<svg viewBox="0 0 24 24" focusable="false"><rect x="2" y="3" width="20" height="5" rx="1"></rect><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"></path><path d="M10 12h4"></path></svg>',
        'admin/users.php' => '<svg viewBox="0 0 24 24" focusable="false"><circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="9" r="2.5"></circle><path d="M3.5 19c1.2-2.8 3.1-4.2 5.5-4.2s4.3 1.4 5.5 4.2"></path><path d="M14 19c.8-1.9 2.1-2.9 3.8-2.9 1.7 0 2.9 1 3.7 2.9"></path></svg>',
        'admin/reports.php' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M4 19h16"></path><path d="M7 15V9"></path><path d="M12 15V5"></path><path d="M17 15v-3"></path></svg>',
        'pos/index.php' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M3 10.5 12 3l9 7.5"></path><path d="M5.5 9.5V21h13V9.5"></path><path d="M10 21v-6h4v6"></path></svg>',
        default => '<svg viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="8"></circle></svg>',
    };
}

function sidebar_category_icon(string $category): string
{
    return match ($category) {
        't-shirt' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M7 5 12 3l5 2 3 3-2 3-3-2v12H9V9L6 11 4 8Z"></path></svg>',
        'hoodie' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M8 8c0-2.2 1.8-4 4-4s4 1.8 4 4"></path><path d="M6 10h12l-1.5 11h-9Z"></path><path d="M10 14h4"></path></svg>',
        'pants' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M8 3h8l1 9-3 9-2-5-2 5-3-9Z"></path></svg>',
        'shorts' => '<svg viewBox="0 0 24 24" focusable="false"><path d="M8 3h8l1 7-4 3-1-2-1 2-4-3Z"></path><path d="M8 10v8h4"></path><path d="M16 10v8h-4"></path></svg>',
        default => '<svg viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="8"></circle></svg>',
    };
}

function sidebar_link(string $href, string $label, string $active): string
{
    // Mark matching route as active for sidebar highlighting.
    $isActive = $active === $href ? 'active' : '';
    $fullUrl = url($href);
    $icon = sidebar_icon($href);
    return "<a class=\"sidebar-link {$isActive}\" href=\"{$fullUrl}\" title=\"" . e($label) . "\">"
        . "<span class=\"sidebar-link-icon\" aria-hidden=\"true\">{$icon}</span>"
        . "<span class=\"sidebar-link-text\">" . e($label) . '</span>'
        . '</a>';
}

function sidebar_category_link(string $category, string $label, string $active, string $currentCategory): string
{
    $isActive = $active === 'pos/index.php' && $currentCategory === $category ? 'active' : '';
    $fullUrl = url('pos/index.php?category=' . rawurlencode($category));
    $icon = sidebar_category_icon($category);

    return "<a class=\"sidebar-link sidebar-category-link {$isActive}\" href=\"{$fullUrl}\" title=\"" . e($label) . "\">"
        . "<span class=\"sidebar-link-icon\" aria-hidden=\"true\">{$icon}</span>"
        . "<span class=\"sidebar-link-text\">" . e($label) . '</span>'
        . '</a>';
}

function render_header(string $title, string $active = ''): void
{
    // Gather user/session values needed by shared layout.
    global $pdo;
    $user = current_user();
    $flashes = get_flashes();
    $role = $user['role'] ?? null;
    $isGuest = $user === null;
    $isUserPos = !$isGuest && $role === 'user' && $active === 'pos/index.php';
    $requestedCategory = strtolower(sanitize_input($_GET['category'] ?? ''));
    $currentCategory = '';
    $allowedCategories = ['t-shirt', 'hoodie', 'pants', 'shorts'];
    if ($role === 'user' && in_array($requestedCategory, $allowedCategories, true)) {
        $currentCategory = $requestedCategory;
    }
    $adminAlertsCount = 0;
    if (!$isGuest && $role === 'admin' && isset($pdo) && $pdo instanceof PDO) {
        try {
            $alertStmt = $pdo->prepare('SELECT COUNT(*) FROM products WHERE stock <= :threshold AND archived_at IS NULL');
            $alertStmt->execute(['threshold' => LOW_STOCK_THRESHOLD]);
            $adminAlertsCount = (int) $alertStmt->fetchColumn();
        } catch (Throwable) {
            $adminAlertsCount = 0;
        }
    }
    $showSearch = in_array($active, ['admin/dashboard.php', 'admin/products.php', 'admin/users.php', 'admin/reports.php', 'pos/index.php'], true);
    $cssFile = __DIR__ . '/../assets/css/styles.css';
    $cssVersion = file_exists($cssFile) ? (string) filemtime($cssFile) : '1';
    $bodyClasses = [];
    if ($isUserPos) {
        $bodyClasses[] = 'user-pos-page';
    }
    if (!$isGuest && $role === 'admin') {
        $bodyClasses[] = 'admin-ui';
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <script>try{if(localStorage.getItem('theme')==='dark' && <?= $isGuest ? 'false' : 'true' ?>)document.documentElement.classList.add('dark')}catch(e){}</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/styles.css') . '?v=' . $cssVersion) ?>">
    <style>
        .password-wrapper { position: relative; display: flex; align-items: center; width: 100%; }
        .password-wrapper input[type="password"], .password-wrapper input[type="text"] { width: 100%; padding-right: 44px !important; }
        .toggle-password { position: absolute; right: 0; top: 0; bottom: 0; width: 44px; height: 100%; z-index: 10; background: transparent; border: none; padding: 0; margin: 0; cursor: pointer; display: none; align-items: center; justify-content: center; }
        .toggle-password.show { display: flex; }
        .toggle-password img { width: 22px; height: 22px; object-fit: contain; mix-blend-mode: multiply; opacity: 0.6; transition: opacity 0.2s ease; }
        .toggle-password:hover img { opacity: 1; }
        html.dark .toggle-password img { filter: invert(1) brightness(0.8); mix-blend-mode: screen; }
        html.dark .toggle-password:hover img { filter: invert(1) brightness(1); }
        input[type="password"]::-ms-reveal, input[type="password"]::-ms-clear { display: none; }
    </style>
</head>
<body class="<?= e(implode(' ', $bodyClasses)) ?>">
<div class="app-shell">
    <?php if ($user): ?>
        <?php // Render role-based sidebar only for authenticated users. ?>
        <aside class="sidebar" id="app-sidebar">
            <div class="sidebar-head">
                <button class="sidebar-toggle sidebar-toggle-inside" type="button" aria-label="Toggle sidebar" aria-controls="app-sidebar" aria-expanded="true">
                    <span></span>
                </button>
            </div>
            <div class="sidebar-menu">
                <?php if ($role === 'admin'): ?>
                    <?= sidebar_link('admin/dashboard.php', 'Dashboard', $active) ?>
                    <?= sidebar_link('admin/products.php', 'Clothing', $active) ?>
                    <?= sidebar_link('admin/product_archive.php', 'Archive', $active) ?>
                    <?= sidebar_link('admin/users.php', 'Users', $active) ?>
                    <?= sidebar_link('admin/reports.php', 'Reports', $active) ?>
                <?php else: ?>
                    <?= sidebar_link('pos/index.php', 'Home', $currentCategory === '' ? $active : '') ?>
                    <div class="sidebar-subtitle">Categories</div>
                    <div class="sidebar-categories">
                        <?= sidebar_category_link('t-shirt', 'T-Shirt', $active, $currentCategory) ?>
                        <?= sidebar_category_link('hoodie', 'Hoodie', $active, $currentCategory) ?>
                        <?= sidebar_category_link('pants', 'Pants', $active, $currentCategory) ?>
                        <?= sidebar_category_link('shorts', 'Shorts', $active, $currentCategory) ?>
                    </div>
                <?php endif; ?>
            </div>
        </aside>
        <div class="sidebar-backdrop" aria-hidden="true"></div>
    <?php endif; ?>

    <div class="main-shell">
        <?php if (!$isGuest): ?>
            <?php
            // Configure topbar search target based on current role and page.
            $searchValue = sanitize_input($_GET['q'] ?? '');
            
            if ($active === 'admin/users.php') {
                $searchTarget = 'admin/users.php';
                $searchPlaceholder = 'Search users...';
            } elseif ($active === 'admin/reports.php') {
                $searchTarget = 'admin/reports.php';
                $searchPlaceholder = 'Search order ID or cashier...';
            } else {
                $searchTarget = $role === 'admin' ? 'admin/products.php' : 'pos/index.php';
                $searchPlaceholder = $role === 'admin' ? 'Search clothing items...' : 'Search clothing...';
            }
            ?>
            <header class="topbar">
                <button class="sidebar-toggle sidebar-toggle-topbar" type="button" aria-label="Toggle sidebar" aria-controls="app-sidebar" aria-expanded="false">
                    <span></span>
                </button>
                <div class="topbar-brand">
                    <span class="topbar-brand-name">FlexFit Apparel</span>
                </div>
                <?php if ($showSearch): ?>
                    <form class="topbar-search" method="get" action="<?= e(url($searchTarget)) ?>">
                        <input type="search" name="q" value="<?= e($searchValue) ?>" placeholder="<?= e($searchPlaceholder) ?>" aria-label="Search clothing items">
                    </form>
                <?php else: ?>
                    <div class="topbar-spacer" aria-hidden="true"></div>
                <?php endif; ?>
                <div class="topbar-actions">
                    <button class="topbar-icon-btn theme-toggle-btn" type="button" aria-label="Toggle dark mode" id="theme-toggle">
                        <svg class="theme-icon-sun" viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
                        <svg class="theme-icon-moon" viewBox="0 0 24 24" focusable="false"><path d="M21 12.79A9 9 0 0 1 11.21 3 7 7 0 1 0 21 12.79z"></path></svg>
                    </button>
                    <?php if ($role === 'admin'): ?>
                        <a class="topbar-icon-btn topbar-notify-btn" href="<?= e(url('admin/reports.php')) ?>" aria-label="Open reports notifications">
                            <svg viewBox="0 0 24 24" focusable="false">
                                <path d="M12 4a5 5 0 0 0-5 5v2.9c0 1-.4 1.9-1.1 2.6L4.8 15.6a1 1 0 0 0 .7 1.7h13a1 1 0 0 0 .7-1.7l-1.1-1.1A3.7 3.7 0 0 1 17 11.9V9a5 5 0 0 0-5-5Z"></path>
                                <path d="M10 18a2 2 0 0 0 4 0"></path>
                            </svg>
                            <?php if ($adminAlertsCount > 0): ?>
                                <span class="topbar-notify-badge"><?= e((string) min(99, $adminAlertsCount)) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endif; ?>
                    <div class="profile-menu">
                        <button class="profile-trigger" type="button" aria-label="Open profile menu" aria-haspopup="true" aria-expanded="false" aria-controls="profile-dropdown">
                            <span class="profile-name"><?= e($user['username']) ?></span>
                            <span class="topbar-profile-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" focusable="false">
                                    <circle cx="12" cy="8" r="4"></circle>
                                    <path d="M4 20c1.7-3.6 4.6-5.4 8-5.4s6.3 1.8 8 5.4"></path>
                                </svg>
                            </span>
                        </button>
                        <div class="profile-dropdown" id="profile-dropdown" hidden>
                            <div class="profile-dropdown-head">
                                <strong><?= e($user['username']) ?></strong>
                                <span><?= e(strtoupper((string) $user['role'])) ?></span>
                            </div>
                            <a href="<?= e(url('auth/profile.php')) ?>">My Profile</a>
                            <form method="post" action="<?= e(url('auth/logout.php')) ?>" style="display:block; border-top: 1px solid #ececf2;">
                                <?= csrf_field() ?>
                                <button type="submit" class="profile-logout" style="background:none;border:none;cursor:pointer;font-weight:600;font-size:0.9rem;font-family:inherit;width:100%;text-align:left;padding:10px 12px;display:block;">Logout</button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>
        <?php endif; ?>

        <main class="content <?= $isGuest ? 'auth-content' : '' ?>">
            <?php // Print one-time flash messages. ?>
            <?php foreach ($flashes as $flash): ?>
                <div class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
            <?php endforeach; ?>
            <?php if (!$isGuest): ?>
                <h1 class="content-page-title"><?= e($title) ?></h1>
            <?php endif; ?>
    <?php
}

function render_footer(): void
{
    // Clear stored old form values after page render.
    clear_old();
    ?>
        </main>
        <footer class="app-footer">
            &copy; <?= e((string) date('Y')) ?> FlexFit Apparel
        </footer>
    </div>
</div>
<script>
(function () {
    // Handle sidebar toggles for desktop collapse and mobile slide-in.
    const topbarToggle = document.querySelector('.sidebar-toggle-topbar');
    const insideToggle = document.querySelector('.sidebar-toggle-inside');
    const sidebar = document.getElementById('app-sidebar');
    const backdrop = document.querySelector('.sidebar-backdrop');

    if (!sidebar) {
        return;
    }

    function isMobile() {
        return window.matchMedia('(max-width: 860px)').matches;
    }

    function setSidebarOpen(isOpen) {
        document.body.classList.toggle('sidebar-open', isOpen);
        if (topbarToggle) {
            topbarToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }
    }

    function setSidebarCollapsed(isCollapsed) {
        document.body.classList.toggle('sidebar-menu-collapsed', isCollapsed);
        if (insideToggle) {
            insideToggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
        }
    }

    if (topbarToggle) {
        topbarToggle.addEventListener('click', function () {
            const isOpen = document.body.classList.contains('sidebar-open');
            setSidebarOpen(!isOpen);
        });
    }

    if (insideToggle) {
        insideToggle.addEventListener('click', function () {
            if (isMobile()) {
                const isOpen = document.body.classList.contains('sidebar-open');
                setSidebarOpen(!isOpen);
                return;
            }

            const isCollapsed = document.body.classList.contains('sidebar-menu-collapsed');
            setSidebarCollapsed(!isCollapsed);
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', function () {
            setSidebarOpen(false);
        });
    }

    sidebar.querySelectorAll('a').forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.matchMedia('(max-width: 860px)').matches) {
                setSidebarOpen(false);
            }
        });
    });

    window.addEventListener('resize', function () {
        if (!isMobile()) {
            setSidebarOpen(false);
        }
    });
})();

(function () {
    // Handle profile menu dropdown open/close behavior.
    const trigger = document.querySelector('.profile-trigger');
    const dropdown = document.querySelector('.profile-dropdown');

    if (!trigger || !dropdown) {
        return;
    }

    function setOpen(isOpen) {
        trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        dropdown.hidden = !isOpen;
    }

    trigger.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        const isOpen = trigger.getAttribute('aria-expanded') === 'true';
        setOpen(!isOpen);
    });

    document.addEventListener('click', function (event) {
        if (dropdown.hidden) {
            return;
        }

        const target = event.target;
        if (!(target instanceof Node)) {
            return;
        }

        if (!dropdown.contains(target) && !trigger.contains(target)) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setOpen(false);
        }
    });

    dropdown.querySelectorAll('a').forEach(function (link) {
        link.addEventListener('click', function () {
            setOpen(false);
        });
    });
})();

(function () {
    // Dark/Light mode toggle with localStorage persistence.
    var toggle = document.getElementById('theme-toggle');
    if (!toggle) return;

    function isDark() {
        return document.documentElement.classList.contains('dark');
    }

    function updateIcon() {
        var sunIcon = toggle.querySelector('.theme-icon-sun');
        var moonIcon = toggle.querySelector('.theme-icon-moon');
        if (isDark()) {
            sunIcon.style.display = 'none';
            moonIcon.style.display = 'block';
        } else {
            sunIcon.style.display = 'block';
            moonIcon.style.display = 'none';
        }
    }

    updateIcon();

    toggle.addEventListener('click', function () {
        document.documentElement.classList.toggle('dark');
        try {
            localStorage.setItem('theme', isDark() ? 'dark' : 'light');
        } catch (e) {}
        updateIcon();
    });
})();

function togglePassword(inputId, btn) {
    var input = document.getElementById(inputId);
    if (!input) return;
    if (input.type === 'password') {
        input.type = 'text';
        btn.innerHTML = '<img src="<?= e(url('assets/uploads/icons/eye-slash.png')) ?>" alt="Hide" />';
    } else {
        input.type = 'password';
        btn.innerHTML = '<img src="<?= e(url('assets/uploads/icons/eye.png')) ?>" alt="Show" />';
    }
}

(function initPasswordToggles() {
    document.querySelectorAll('.password-wrapper').forEach(function(wrapper) {
        var input = wrapper.querySelector('input');
        var btn = wrapper.querySelector('.toggle-password');
        if (input && btn) {
            input.addEventListener('input', function() {
                if (input.value.length > 0) {
                    btn.classList.add('show');
                } else {
                    btn.classList.remove('show');
                }
            });
            // Initial check in case browser auto-filled the field
            if (input.value.length > 0) {
                btn.classList.add('show');
            }
        }
    });
})();
</script>
</body>
</html>
    <?php
}
