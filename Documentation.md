# Business POS Documentation


## 1) Status Snapshot

 

- Implemented:
  - Authentication (login/register/logout/profile) with rate-limiting
  - CSRF protection on state-changing forms
  - Admin dashboard and reporting
  - Account approval workflow (`pending` -> `approved`)
  - Product CRUD with image upload and soft deletion
  - POS checkout with transaction safety, stock locking, and saved carts
  - CSV exports for reports
  - Responsive layout and role-based navigation
- Remaining / improvement backlog:
  - Automated tests (feature/integration coverage)
  - Additional hardening and operational logging

## 2) High-Level App Flow

1. User opens `index.php`.
2. If not authenticated, redirect to `auth/login.php`.
3. After login:
   - `admin` -> `admin/dashboard.php`
   - `user` -> `pos/index.php`
4. Protected pages include `includes/init.php`, which bootstraps config, session, and DB access.

## 3) Core Bootstrap and Shared Modules

### `index.php`
- Application entry point.
- Routes authenticated users by role; otherwise routes to login.

### `config/config.php`
- Global constants:
  - app name and base URL
  - DB credentials
  - low-stock threshold (`LOW_STOCK_THRESHOLD`)

### `config/database.php`
- Defines `get_pdo()` singleton.
- PDO defaults:
  - exceptions enabled
  - associative fetch mode
  - emulate prepares disabled

### `includes/init.php`
- Loads config, DB, helpers, and auth guards.
- Starts session with hardened cookie settings (`httponly`, `samesite=Lax`, strict mode).
- Exposes `$pdo` for page scripts.
- Performs best-effort schema bootstrapping:
  - creates `product_images` table if missing
  - adds `accounts.approval_status` column if missing

### `includes/functions.php`
- Shared utility functions:
  - output and input helpers: `e()`, `sanitize_input()`
  - routing and request helpers: `url()`, `redirect()`, `is_post()`
  - flash and old-input helpers: `set_flash()`, `get_flashes()`, `set_old()`, `old()`, `clear_old()`
  - conversions/formatting: `to_int()`, `money()`
  - feature checks: `has_account_approval_status()`, `has_product_images_table()`
  - product image helpers: `product_image_url()`, `upload_product_image()`, `delete_product_image_file()`

### `includes/auth.php`
- Session and authorization logic:
  - `login_user()`, `logout_user()`, `current_user()`, `is_logged_in()`
  - `redirect_by_role()`
  - guards: `require_login()`, `require_role()`, `require_admin()`

### `includes/layout.php`
- Shared UI renderer:
  - themeable header containing site logo (`flexfitlogo.png`) and brand name ("FlexFit Apparel")
  - light/dark mode toggle button
  - role-based sidebar with fixed-position hamburger menu
  - admin notification badge (low stock count)
  - user category shortcuts (`t-shirt`, `hoodie`, `pants`, `shorts`)
  - topbar search for dashboard/products/POS
  - profile dropdown and flash messages
- Includes JS for:
  - mobile sidebar open/close
  - desktop sidebar collapse
  - profile dropdown interactions
  - light/dark mode theme switching via `localStorage`

## 4) Authentication Module (`auth/`)

### `auth/login.php`
- Displays `flexfitlogo.png` above the authentication forms.
- Validates credentials and authenticates with `password_verify()`.
- Implements rate-limiting (blocks after 5 failed attempts in 15 minutes).
- If approval is enabled, blocks non-approved users with flash error.
- On success, stores session, restores any saved pos cart from the database, and redirects by role.

### `auth/register.php`
- Validates username/email/password/confirmation.
- Prevents duplicate username/email.
- Stores hashed password (`password_hash()`).
- If approval column exists, new users are created as `approval_status = 'pending'`; otherwise immediately active.

### `auth/logout.php`
- Destroys authenticated session safely.
- Starts fresh session to carry logout flash message.

### `auth/profile.php`
- Requires login.
- Allows:
  - profile update (username/email) with duplicate checks
  - password change with current-password verification
- Updates session username after profile change.

## 5) Admin Module (`admin/`)

### `admin/dashboard.php`
- Admin-only analytics dashboard.
- Supports quick range filters: `today`, `7d`, `30d`.
- Shows KPI cards (Revenue, Sales, Inventory Alerts), trend chart with SVG plotting natively, most active day, repeat-rate gauge, top products table, and recent transactions.
- Provides links to reports and CSV export endpoints for selected date range.

### `admin/users.php`
- Admin-only accounts list.
- Shows metrics (admins/users/pending approvals) and account table.
- Displays approval status when feature is available.

### `admin/user_edit.php`
- Admin-only account management.
- Can edit username/email/role and optional password reset.
- Can edit approval status (if feature exists).
- Prevents admin from removing own admin role or setting own account to pending.

### `admin/user_approve.php`
- Admin-only POST endpoint.
- Approves pending user accounts.
- Handles invalid ID, missing account, and already-approved states.

### `admin/user_history.php`
- Admin-only customer history page.
- Displays all past orders and lifetime spend for a specific user.
- Fetches lifetime total and order history with unique item counts.
- Provides links to view the POS receipt for full past order details.

### `admin/products.php`
- Admin-only product listing with search.
- Supports product images via `product_images` table when available.
- Shows low-stock banner and edit/delete actions.

### `admin/product_create.php`
- Admin-only create form.
- Validates name/price/stock.
- Creates product and optional image record inside transaction.
- Rolls back image file on failure.

### `admin/product_edit.php`
- Admin-only update form.
- Validates product ID and edited fields.
- Replaces image if a new one is uploaded; deletes previous file after successful commit.

### `admin/product_archive.php`
- Admin-only archive page to view and restore soft-deleted products.
- Shows products where `archived_at` is not null.
- Handles POST requests to restore a product by setting `archived_at` to NULL.

### `admin/product_delete.php`
- Admin-only POST endpoint requiring CSRF and an admin password verification.
- Soft-deletes product by updating `archived_at` timestamp.
- Handles FK-related deletion failures gracefully by avoiding hard deletes.

### `admin/reports.php`
- Admin-only reporting screen.
- Date-range filters with validation (`from`, `to`).
- Includes:
  - filtered sales/revenue summary
  - daily/weekly/monthly revenue tables
  - top-selling products
  - detailed transaction list

### `admin/reports_export.php`
- Admin-only CSV export endpoint.
- Export types:
  - `transactions`
  - `top_products`
- Applies same optional date filters and validation as reports page.

## 6) POS Module (`pos/`)

### `pos/index.php`
- **Access: `user` role only**.
- Features:
  - product search and category filters (`t-shirt`, `hoodie`, `pants`, `shorts`)
  - add/update/remove cart items via an interactive cart slide-over drawer
  - product selection modal for size selection and quantity adjustment
  - checkout confirmation modal
  - checkout with transactional consistency
- Checkout transaction flow:
  - starts DB transaction
  - locks product rows with `FOR UPDATE`
  - validates stock
  - inserts `sales` + `sales_items`
  - decrements product stock
  - redirects to receipt printing (`receipt.php`) on success
  - rolls back on error

### `pos/receipt.php`
- **Access: authenticated users only**.
- Features:
  - displays a thermal-friendly receipt format for a finalized sale.
  - automatically triggers the browser's print dialog via JavaScript.

## 7) Assets and Uploads

### `assets/css/styles.css`
- Main stylesheet for auth pages, admin dashboard, product tables, POS layout, responsive behavior, sidebar/topbar, and profile dropdown.
- Implements comprehensive light/dark mode theme variables (`[data-theme="dark"]`).
- Handles logo and brand visibility dynamically across themes (Auth pages, Admin, and User POS).
- Defines responsive sidebar adjustments and fixed hamburger menu positioning.

### `assets/uploads/products/`
- Stores uploaded product images (JPG/PNG/WEBP).
- Fallback image: `assets/images/no-image.svg`.

### `assets/.htaccess`
- Configures PHP upload limits securely via Apache directives.

### `assets/.user.ini`
- Upload settings:
  - `upload_max_filesize=10M`
  - `post_max_size=12M`
  - `max_file_uploads=20`

## 8) Security and Reliability Notes

Implemented:
- Password hashing and verification (`password_hash`, `password_verify`)
- Prepared statements across DB interactions
- Role-based route guards (`require_login`, `require_role`, `require_admin`)
- Session ID regeneration on login
- Hardened session cookies in bootstrap
- Server-side validation on auth, products, profiles, and reports filters
- Transactional checkout with row locking to prevent stock race conditions
- CSRF tokens for state-changing forms (`verify_csrf()`)
- Rate-limiting on login forms to deter brute force attacks
- Admin actions verify password before processing structural changes like deletions

Planned next hardening:
- Broader audit logging for admin actions
- Automated regression test suite
