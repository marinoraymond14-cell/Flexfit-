<?php
declare(strict_types=1);

// Purpose: Shared utility helpers (escaping, redirects, flash, formatting, type helpers).

function e(?string $value): string
{
    // Escape dynamic values before output to prevent XSS.
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function sanitize_input(string $value): string
{
    // Trim leading/trailing whitespace from user input.
    return trim($value);
}

function url(string $path = ''): string
{
    $base = rtrim(BASE_URL, '/');
    $path = ltrim($path, '/');

    return $path === '' ? $base : $base . '/' . $path;
}

function redirect(string $path): void
{
    // Send HTTP redirect and stop script execution immediately.
    header('Location: ' . url($path));
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function set_flash(string $type, string $message): void
{
    // Queue a one-time feedback message in session.
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

function get_flashes(): array
{
    // Read all current flash messages.
    $flashes = $_SESSION['flashes'] ?? [];

    // Remove them so they are shown only once.
    unset($_SESSION['flashes']);
    return $flashes;
}

function old(string $key, string $default = ''): string
{
    if (!isset($_SESSION['old']) || !is_array($_SESSION['old'])) {
        return e($default);
    }

    return e((string) ($_SESSION['old'][$key] ?? $default));
}

function set_old(array $data): void
{
    $_SESSION['old'] = $data;
}

function clear_old(): void
{
    unset($_SESSION['old']);
}

function to_int(mixed $value, int $default = 0): int
{
    if (!is_numeric($value)) {
        return $default;
    }

    return (int) $value;
}

function money(float $amount): string
{
    // Format values using Philippine peso sign and 2 decimals.
    return "\u{20B1}" . number_format($amount, 2);
}

function has_account_approval_status(PDO $pdo): bool
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM accounts LIKE 'approval_status'");
        return (bool) $stmt->fetch();
    } catch (PDOException $e) {
        return false;
    }
}

function has_product_images_table(PDO $pdo): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'product_images'");
        return (bool) $stmt->fetch();
    } catch (PDOException $e) {
        return false;
    }
}

function product_image_url(string $path): string
{
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '') {
        return url('assets/images/no-image.svg');
    }

    // Normalize any accidental BASE_URL prefix stored in DB.
    $basePath = trim(BASE_URL, '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    if (str_starts_with($path, 'assets/')) {
        $relativePath = ltrim($path, '/');
    } elseif (str_starts_with($path, 'uploads/')) {
        // Backward compatibility for previously generated /uploads/* URLs.
        $relativePath = 'assets/' . ltrim($path, '/');
    } else {
        $relativePath = 'assets/uploads/' . ltrim($path, '/');
    }

    $absolutePath = __DIR__ . '/../' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_file($absolutePath)) {
        return url('assets/images/no-image.svg');
    }

    return url($relativePath);
}

function upload_product_image(array $file): ?string
{
    $parseIniBytes = static function (string $value): int {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return 0;
        }

        $unit = strtolower(substr($trimmed, -1));
        $number = (float) $trimmed;
        $multiplier = match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return (int) round($number * $multiplier);
    };

    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($error !== UPLOAD_ERR_OK) {
        $serverLimit = ini_get('upload_max_filesize') ?: 'server limit';
        $errorMessage = match ($error) {
            UPLOAD_ERR_INI_SIZE => 'Image exceeds server upload limit (' . $serverLimit . ').',
            UPLOAD_ERR_FORM_SIZE => 'Image exceeds the allowed upload size for this form.',
            UPLOAD_ERR_PARTIAL => 'Image upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'Image upload is unavailable (temporary folder missing).',
            UPLOAD_ERR_CANT_WRITE => 'Image upload failed (cannot write file to disk).',
            UPLOAD_ERR_EXTENSION => 'Image upload was blocked by a server extension.',
            default => 'Image upload failed. Please try again.',
        };
        throw new RuntimeException($errorMessage);
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmpName === '' || $size <= 0) {
        throw new RuntimeException('Uploaded image is invalid.');
    }

    $appMaxBytes = 8 * 1024 * 1024;
    if ($size > $appMaxBytes) {
        throw new RuntimeException('Image must be 8MB or smaller.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpName);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Only JPG, PNG, or WEBP images are allowed.');
    }

    $uploadDir = __DIR__ . '/../assets/uploads/products';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Unable to prepare image upload directory.');
    }
    if (!is_writable($uploadDir)) {
        throw new RuntimeException('Image upload directory is not writable.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destination = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    $moved = move_uploaded_file($tmpName, $destination);
    if (!$moved && is_file($tmpName)) {
        $moved = @rename($tmpName, $destination) || @copy($tmpName, $destination);
    }
    if (!$moved) {
        throw new RuntimeException('Unable to save uploaded image.');
    }

    $iniLimitBytes = $parseIniBytes((string) ini_get('upload_max_filesize'));
    if ($iniLimitBytes > 0 && $size > $iniLimitBytes) {
        @unlink($destination);
        throw new RuntimeException('Image exceeds server upload limit (' . (ini_get('upload_max_filesize') ?: 'configured value') . ').');
    }

    return 'assets/uploads/products/' . $filename;
}

function delete_product_image_file(string $path): void
{
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '') {
        return;
    }

    $basePath = trim(BASE_URL, '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    if (str_starts_with($path, 'assets/')) {
        $relativePath = ltrim($path, '/');
    } elseif (str_starts_with($path, 'uploads/')) {
        $relativePath = 'assets/' . ltrim($path, '/');
    } else {
        $relativePath = 'assets/uploads/' . ltrim($path, '/');
    }

    $absolutePath = __DIR__ . '/../' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_file($absolutePath)) {
        return;
    }

    $uploadsRoot = realpath(__DIR__ . '/../assets/uploads');
    $realPath = realpath($absolutePath);
    if ($uploadsRoot === false || $realPath === false) {
        return;
    }

    if (!str_starts_with($realPath, $uploadsRoot . DIRECTORY_SEPARATOR) && $realPath !== $uploadsRoot) {
        return;
    }

    @unlink($realPath);
}

function csrf_token(): string
{
    // Generate a random CSRF token per session for form protection.
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    // Render a hidden input with the current CSRF token for embedding in forms.
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    // Validate CSRF token on POST requests to prevent cross-site request forgery.
    $token = (string) ($_POST['csrf_token'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        set_flash('error', 'Invalid or expired form submission. Please try again.');
        header('HTTP/1.1 403 Forbidden');
        exit;
    }
}
