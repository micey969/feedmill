<?php
require_once __DIR__ . '/../../init.php';

session_start();

if (isset($_GET['timeout']) && $_GET['timeout'] === '1') {
    $error = 'Your session expired due to inactivity. Please log in again.';
}

if (isset($_SESSION['timeout_message'])) {
    $timeout_msg = "⏳ Session expired. Please log in again.";
    unset($_SESSION['timeout_message']);
}


if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (!csrfValidateRequest()) {
        http_response_code(403);
        $error = 'Your session expired or the form was invalid. Please try again.';
    } else {
        $username = $_POST['username'] ?? '';
        $password = md5($_POST['password'] ?? '');

        // Gets user from database
        $sql = "SELECT * FROM accounts WHERE username='$username' AND password='$password' AND active_flag = 1";
        $result = $conn->query($sql);

        if ($result && $result->num_rows == 1) {
            $user = $result->fetch_assoc();

            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            $_SESSION['user'] = $user['username'];
            $_SESSION['full_name'] = isset($user['full_name']) ? $user['full_name'] : '';
            $_SESSION['job_title'] = isset($user['job_title']) ? $user['job_title'] : '';
            $_SESSION['image_name'] = isset($user['image_name']) ? $user['image_name'] : '';
            $_SESSION['role'] = $user['role'] ?? 'user';
            $_SESSION['last_activity'] = time();
            $_SESSION['just_logged_in'] = true;
            logAction($conn, $_SESSION['user'], "LOGIN", " ");

            header("Location: " . publicUrl($_SESSION['role'] === 'technician' ? 'admin/accounts.php' : 'index.php'));
            exit;
        } else {
            $error = "Login unsuccessful. Check your username and re-enter your password.";
        }
    }
}
?>