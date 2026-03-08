<?php
declare(strict_types=1);

// Purpose: Entry point. Redirect users to login or their role-specific page.

require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect_by_role();
}

redirect('auth/login.php');

