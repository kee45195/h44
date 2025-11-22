<?php
require_once '../config/config.php';

if (isset($_SESSION['receptionist_id'])) {
    unset(
        $_SESSION['receptionist_id'],
        $_SESSION['receptionist_name'],
        $_SESSION['receptionist_email']
    );
    if (($_SESSION['user_type'] ?? null) === 'receptionist') {
        unset($_SESSION['user_type']);
    }
}

session_regenerate_id(true);
setFlashMessage('success', 'You have been successfully logged out.');

header('Location: login.php');
exit();