<?php
declare(strict_types=1);

use App\Security;

require_once __DIR__ . '/../app/bootstrap.php';

Security::boot();
Security::logout();

header('Location: login.php', true, 302);
exit;
