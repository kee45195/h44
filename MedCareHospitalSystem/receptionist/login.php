<?php
require_once '../config/config.php';

$normalizeRedirect = function ($value) {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
        return '';
    }
    if (stripos($value, '://') !== false || strpos($value, '//') === 0 || strpos($value, '..') !== false) {
        return '';
    }
    if ($value[0] === '/' && strpos($value, '/receptionist/') !== 0) {
        return '';
    }
    return $value;
};

$redirectTarget = $normalizeRedirect($_GET['redirect'] ?? '');
if (isset($_SESSION['receptionist_id']) && ($_SESSION['user_type'] ?? '') === 'receptionist') {
    header('Location: ' . ($redirectTarget !== '' ? $redirectTarget : 'dashboard.php'));
    exit();
}

$errors = [];
$email  = '';
$flash  = getFlashMessage();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectTarget = $normalizeRedirect($_POST['redirect'] ?? $redirectTarget);

    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $email    = strtolower(trim(sanitizeInput($_POST['email'] ?? '')));
        $password = $_POST['password'] ?? '';

        if ($email === '' || !isValidEmail($email)) {
            $errors[] = 'A valid email address is required.';
        }
        if ($password === '') {
            $errors[] = 'Password is required.';
        }

        if (empty($errors)) {
            try {
                // Block other internal roles from using the receptionist login
                $stmt = $pdo->prepare("SELECT 'admin' AS role FROM admins WHERE LOWER(email) = ? LIMIT 1");
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    $errors[] = 'Admin accounts must sign in through the Admin portal.';
                }

                if (empty($errors)) {
                    $stmt = $pdo->prepare("SELECT 'doctor' AS role FROM doctors WHERE LOWER(email) = ? LIMIT 1");
                    $stmt->execute([$email]);
                    if ($stmt->fetch()) {
                        $errors[] = 'Doctor accounts must sign in through the Doctor portal.';
                    }
                }

                if (empty($errors)) {
                    $stmt = $pdo->prepare("SELECT 'patient' AS role FROM patients WHERE LOWER(email) = ? LIMIT 1");
                    $stmt->execute([$email]);
                    if ($stmt->fetch()) {
                        $errors[] = 'Patients cannot access the internal hospital system.';
                    }
                }

                if (empty($errors)) {
                    $stmt = $pdo->prepare("SELECT id, name, email, password FROM receptionists WHERE LOWER(email) = ? LIMIT 1");
                    $stmt->execute([$email]);
                    $receptionist = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($receptionist && password_verify($password, $receptionist['password'])) {
                        session_regenerate_id(true);
                        $_SESSION['receptionist_id']    = $receptionist['id'];
                        $_SESSION['receptionist_name']  = $receptionist['name'];
                        $_SESSION['receptionist_email'] = $receptionist['email'];
                        $_SESSION['user_type']          = 'receptionist';

                        $destination = $redirectTarget !== '' ? $redirectTarget : 'dashboard.php';
                        header('Location: ' . $destination);
                        exit();
                    }

                    $errors[] = 'Invalid email or password.';
                }
            } catch (PDOException $e) {
                error_log('Receptionist login error: ' . $e->getMessage());
                $errors[] = 'Unable to process the login request at the moment. Please try again later.';
            }
        }
    }
}

$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receptionist Login - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: <?php echo COLOR_PRIMARY; ?>;
            --secondary-color: <?php echo COLOR_SECONDARY; ?>;
            --accent-color: <?php echo COLOR_ACCENT; ?>;
            --background-color: <?php echo COLOR_BACKGROUND; ?>;
            --text-color: <?php echo COLOR_TEXT; ?>;
        }
        body {
            background: linear-gradient(135deg, var(--background-color), #e8f5e8);
            color: var(--text-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
        }
        .header1{
            text-align:center;
        }
        .hospital-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1);
            border: none;
            overflow: hidden;
            max-width: 960px;
            width: 100%;
        }
        .login-header {
            background: linear-gradient(135deg, var(--primary-color), #00796b);
            color: white;
            padding: 3rem 2rem;
            text-align: center;
        }
        .hospital-logo {
            font-size: 4rem;
            margin-bottom: 1rem;
            opacity: 0.9;
        }
        .btn-primary {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
            border-radius: 25px;
            padding: 12px 30px;
            font-weight: 600;
            width: 100%;
        }
        .btn-primary:hover {
            background-color: #00796b;
            border-color: #00796b;
            transform: translateY(-2px);
            transition: all 0.3s ease;
        }
        .form-control {
            border-radius: 15px;
            border: 2px solid #e0e0e0;
            padding: 12px 15px;
        }
        .form-control:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 0.2rem rgba(0, 150, 136, 0.1);
        }
        .info-card {
            background: var(--background-color);
            border-radius: 15px;
            padding: 1.5rem;
        }
        .feature-icon {
            width: 50px;
            height: 50px;
            border-radius: 10px;
            background: rgba(0, 150, 136, 0.1);
            color: white;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            margin-right: 1rem;
        }
    </style>
</head>
<body>
    <div class="auth-wrapper">
        <div class="card hospital-card mx-auto">
            <div class="row g-0">
                <div class="col-lg-5 login-header">
                    <div class="hospital-logo"><i class="fas fa-concierge-bell"></i></div>
                    <h2 class="mb-3">Reception Desk Access</h2>
                    <p class="lead mb-4">Securely manage appointments, patients, and walk-in registrations.</p>
                    <div class="d-flex align-items-start mb-3">
                        <div class="feature-icon"><i class="fas fa-calendar-check"></i></div>
                        <div>
                            <h5 class="mb-1">Appointment Control</h5>
                            <p class="mb-0 small">Confirm, reschedule, or cancel bookings in real-time.</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-start">
                        <div class="feature-icon"><i class="fas fa-users"></i></div>
                        <div>
                            <h5 class="mb-1">Patient Management</h5>
                            <p class="mb-0 small">Register patients and keep their records up-to-date.</p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-7 p-4 p-lg-5">
                    <h3 class="mb-4 header1">Receptionist Login</h3>
                    <?php if ($flash): ?>
                        <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
                            <?php echo htmlspecialchars($flash['message']); ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-danger">
                            <ul class="mb-0">
                                <?php foreach ($errors as $error): ?>
                                    <li><?php echo htmlspecialchars($error); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <form method="post" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                        <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirectTarget); ?>">
                        <div class="mb-3">
                            <label for="email" class="form-label">Work Email</label>
                            <input type="email" class="form-control" id="email" name="email" placeholder="you@hospital.com" value="<?php echo htmlspecialchars($email); ?>" required>
                        </div>
                        <div class="mb-4">
                            <label for="password" class="form-label">Password</label>
                            <input type="password" class="form-control" id="password" name="password" placeholder="Enter your password" required>
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-sign-in-alt me-2"></i>Login
                        </button>
                    </form>
                    
                </div>
            </div>
        </div>
    </div>
</body>
</html>