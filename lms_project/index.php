<?php
session_start();
require_once __DIR__ . '/includes/auth_check.php';

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    redirect_by_role($_SESSION['role']);
}

header('Location: ' . BASE_URL . '/auth/login.php');
exit;