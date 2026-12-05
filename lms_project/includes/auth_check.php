<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('BASE_URL', '/lms_project');

function require_login(): void {
    if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        header('Location: ' . BASE_URL . '/auth/login.php');
        exit;
    }
}

function require_role(array $allowed_roles): void {
    require_login();
    if (!in_array($_SESSION['role'], $allowed_roles, true)) {
        redirect_by_role($_SESSION['role']);
    }
}

function redirect_by_role(string $role): void {
    switch ($role) {
        case 'GM':
            header('Location: ' . BASE_URL . '/gm/dashboard.php');
            break;
        case 'CO':
            header('Location: ' . BASE_URL . '/co/dashboard.php');
            break;
        case 'CS':
            header('Location: ' . BASE_URL . '/cashier/dashboard.php');
            break;
        case 'BD':
            header('Location: ' . BASE_URL . '/bad_debt/dashboard.php');
            break;
        default:
            header('Location: ' . BASE_URL . '/auth/login.php');
            break;
    }
    exit;
}

function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}