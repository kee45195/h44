<?php
// Cleaned + Structured Doctor Profile Page
// Note: Same logic preserved, redundant checks removed, formatting improved

require_once '../config/config.php';

// Redirect if not logged in
if (!isset($_SESSION['doctor_id'])) {
    header('Location: login.php');
    exit();
}

$doctor_id       = $_SESSION['doctor_id'];
$success_message = '';
$error_message   = '';
$doctorProfileSnapshot = [];
/* -----------------------------------------------------
   Initialize default variables
------------------------------------------------------ */
$display_phone          = '';
$specialization_display = '';
$working_days_array     = [];
$working_hours_schedule = [];
$general_working_hours  = '';
$doctor_photo_url       = null;
$defaultDoctorPhotoPath = 'uploads/profiles/default-profile.png';
$defaultDoctorPhotoUrl  = null;
if (function_exists('getUploadedAssetUrl')) {
    $defaultDoctorPhotoUrl = getUploadedAssetUrl($defaultDoctorPhotoPath, true);
    if (empty($defaultDoctorPhotoUrl)) {
        $defaultDoctorPhotoUrl = getUploadedAssetUrl($defaultDoctorPhotoPath, false);
    }
}
if (empty($defaultDoctorPhotoUrl)) {
    $defaultDoctorPhotoUrl = $defaultDoctorPhotoPath;
}
/* -----------------------------------------------------
   Handle Form Submissions (Profile + Password Update)
------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error_message = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            $snapshotStmt = $pdo->prepare("SELECT name, email, phone, contact, bio FROM doctors WHERE id = ?");
            $snapshotStmt->execute([$doctor_id]);
            $doctorProfileSnapshot = $snapshotStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            $doctorProfileSnapshot = [];
        }
        try {
            /* ------------------------- Update Profile ------------------------- */
            if ($action === 'update_profile') {
                $name  = trim($_POST['name'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $bio   = trim($_POST['bio'] ?? '');

                if (empty($name) || empty($email)) {
                    $error_message = 'Name and email are required.';
                } elseif (!isValidEmail($email)) {
                    $error_message = 'Please enter a valid email address.';
                } else {
                    // Check if email is used by another doctor
                    $stmt = $pdo->prepare("SELECT id FROM doctors WHERE email = ? AND id != ?");
                    $stmt->execute([$email, $doctor_id]);

                    if ($stmt->fetch()) {
                        $error_message = 'This email is already registered with another doctor.';
                    } else {
                        // Update doctor profile
                        $stmt = $pdo->prepare("
                            UPDATE doctors
                               SET name = ?, email = ?, phone = ?, contact = ?, bio = ?, updated_at = NOW()
                             WHERE id = ?
                        ");
                        $stmt->execute([$name, $email, $phone, $phone, $bio, $doctor_id]);

                        // Update session
                        $_SESSION['doctor_name']  = $name;
                        $_SESSION['doctor_email'] = $email;
                        $changed_fields = [];
                        if (!empty($doctorProfileSnapshot)) {
                            if (($doctorProfileSnapshot['name'] ?? '') !== $name) {
                                $changed_fields[] = 'name';
                            }
                            if (($doctorProfileSnapshot['email'] ?? '') !== $email) {
                                $changed_fields[] = 'email';
                            }
                            $previousPhone = $doctorProfileSnapshot['phone'] ?? ($doctorProfileSnapshot['contact'] ?? '');
                            if ($previousPhone !== $phone) {
                                $changed_fields[] = 'contact';
                            }
                            if (($doctorProfileSnapshot['bio'] ?? '') !== $bio) {
                                $changed_fields[] = 'bio';
                            }
                        } else {
                            $changed_fields = ['name', 'email', 'contact', 'bio'];
                        }

                        if (!empty($changed_fields)) {
                            logUserModification(
                                $pdo,
                                'Doctor',
                                (int)$doctor_id,
                                $changed_fields,
                                 ['name' => $name, 'email' => $email]
                            );
                        }
                        $success_message = 'Profile updated successfully.';
                    }
                }

            /* ---------------------------- Change Password ---------------------------- */
            } elseif ($action === 'change_password') {

                $current_password = $_POST['current_password'] ?? '';
                $new_password     = $_POST['new_password'] ?? '';
                $confirm_password = $_POST['confirm_password'] ?? '';

                if (!$current_password || !$new_password || !$confirm_password) {
                    $error_message = 'All password fields are required.';
                } elseif ($new_password !== $confirm_password) {
                    $error_message = 'New passwords do not match.';
                } elseif (strlen($new_password) < 6) {
                    $error_message = 'New password must be at least 6 characters long.';
                } else {
                    // Verify current password
                    $stmt = $pdo->prepare("SELECT password FROM doctors WHERE id = ?");
                    $stmt->execute([$doctor_id]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$row || !verifyPassword($current_password, $row['password'])) {
                        $error_message = 'Current password is incorrect.';
                    } else {
                        // Update password
                        $hashedPw = hashPassword($new_password);
                        $stmt     = $pdo->prepare("UPDATE doctors SET password = ?, updated_at = NOW() WHERE id = ?");
                        $stmt->execute([$hashedPw, $doctor_id]);
                        logUserModification(
                            $pdo,
                            'Doctor',
                            (int)$doctor_id,
                            ['password'],
                            [
                                'name'  => $_SESSION['doctor_name'] ?? ($doctorProfileSnapshot['name'] ?? ''),
                                'email' => $_SESSION['doctor_email'] ?? ($doctorProfileSnapshot['email'] ?? ''),
                              ]
                        );
                        $success_message = 'Password changed successfully.';
                    }
                }
            }
        } catch (PDOException $e) {
            $error_message = 'Database error occurred. Please try again.';
        }
    }
}


/* -----------------------------------------------------
   Fetch Doctor Profile + Stats
------------------------------------------------------ */
try {
    $stmt = $pdo->prepare("
        SELECT d.*, dept.name AS department_name, spec.name AS specialization_name,
               COUNT(DISTINCT a.id)                                           AS total_appointments,
               COUNT(DISTINCT CASE WHEN a.status = 'Completed' THEN a.id END) AS completed_appointments,
               AVG(f.rating)                                                  AS average_rating,
               COUNT(DISTINCT f.id)                                           AS total_reviews
          FROM doctors d
          LEFT JOIN departments dept      ON dept.id = d.department_id
          LEFT JOIN specializations spec  ON spec.id = d.specialization_id
          LEFT JOIN appointments a        ON d.id = a.doctor_id
          LEFT JOIN feedback f            ON d.id = f.doctor_id
         WHERE d.id = ?
      GROUP BY d.id, dept.name, spec.name
    ");
    $stmt->execute([$doctor_id]);
    $doctor = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doctor) {
        header('Location: logout.php');
        exit();
    }

    // Phone handling
    $display_phone = $doctor['phone'] ?: ($doctor['contact'] ?? '');

    // Profile image handling
  $raw_photo_path = $doctor['profile_image'] ?? null;
    if (!empty($raw_photo_path)) {
        $photoCandidates = [$raw_photo_path];
        $normalizedPath = ltrim($raw_photo_path, '/');
        if (strpos($normalizedPath, 'uploads/profiles/') !== 0) {
            $photoCandidates[] = 'uploads/profiles/' . $normalizedPath;
        }

        foreach ($photoCandidates as $candidate) {
            if (function_exists('getUploadedAssetUrl')) {
                $doctor_photo_url = getUploadedAssetUrl($candidate, true);
                if (empty($doctor_photo_url)) {
                    $doctor_photo_url = getUploadedAssetUrl($candidate, false);
                }
            } else {
                $doctor_photo_url = $candidate;
            }

            if (!empty($doctor_photo_url)) {
                break;
            }
         if (empty($doctor_photo_url)) {
        $doctor_photo_url = $defaultDoctorPhotoUrl;
    }
        }
    }
    // Specialization handling
    $specialization_display = trim((string)($doctor['specialization_name'] ?? '')) !== ''
        ? $doctor['specialization_name']
        : 'Not specified';

    /* -------------------------- Fetch working availability -------------------------- */
    $availabilityStmt = $pdo->prepare("
        SELECT ad.day_name AS available_day, da.start_time, da.end_time
          FROM doctor_availability da
          JOIN availableday ad ON da.available_day_id = ad.id
         WHERE da.doctor_id = ? AND da.is_active = 1
      ORDER BY ad.sort_order
    ");
    $availabilityStmt->execute([$doctor_id]);
    $availability = $availabilityStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($availability as $row) {
        $day = $row['available_day'];
        if (!$day) continue;

        if (!in_array($day, $working_days_array, true)) {
            $working_days_array[] = $day;
        }

        if ($row['start_time'] && $row['end_time']) {
            $start = date('g:i A', strtotime($row['start_time']));
            $end   = date('g:i A', strtotime($row['end_time']));
            $working_hours_schedule[$day] = "$start - $end";
        }
    }

    // Fallbacks
    if (empty($working_days_array) && !empty($doctor['working_days'])) {
        $working_days_array = array_filter(array_map('trim', explode(',', $doctor['working_days'])));
    }

    if (!$working_hours_schedule && !empty($doctor['working_hours'])) {
        $general_working_hours = $doctor['working_hours'];
    }

} catch (PDOException $e) {
    $error_message = 'Database error occurred.';
    $doctor = null;
}

$csrf_token = generateCSRFToken();


?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Doctor Profile - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #00838F;
            --secondary-color: #A5D6A7;
            --accent-color: #7E57C2;
            --background-color: #F4F6F8;
            --text-color: #263238;
        }
        
        body {
            background-color: var(--background-color);
            color: var(--text-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .navbar {
            background-color: var(--primary-color) !important;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
        }
        
        .navbar-brand {
            font-weight: 700;
            font-size: 1.5rem;
        }
        
        .nav-link {
            font-weight: 500;
            transition: all 0.3s ease;
        }
        
        .nav-link:hover {
            background-color: rgba(255, 255, 255, 0.1);
            border-radius: 5px;
        }
        
        .main-content {
            padding: 2rem 0;
        }
        
        .content-card {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.08);
            margin-bottom: 2rem;
        }
        
        .page-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--accent-color) 100%);
            color: white;
            border-radius: 15px;
            padding: 2rem;
            margin-bottom: 2rem;
        }
        
        .btn-primary {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
        }
        
        .btn-primary:hover {
            background-color: #006064;
            border-color: #006064;
        }
        
        .btn-secondary {
            background-color: var(--secondary-color);
            border-color: var(--secondary-color);
            color: var(--text-color);
        }
        
        .btn-accent {
            background-color: var(--accent-color);
            border-color: var(--accent-color);
            color: white;
        }
        
        .profile-avatar {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            background: var(--primary-color);
            border: 4px solid rgba(0, 0, 0, 0.05);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 3rem;
            font-weight: bold;
            margin: 0 auto 1rem;
        }
        .profile-avatar.has-photo {
            background: transparent;
            border-color: rgba(0, 131, 143, 0.2);
            padding: 0;
            overflow: hidden;
        }

        .profile-avatar img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            object-position: center;
            border-radius: 50%;
        }
        .stats-card {
            background: white;
            border-radius: 10px;
            padding: 1.5rem;
            text-align: center;
            box-shadow: 0 3px 10px rgba(0, 0, 0, 0.1);
            transition: transform 0.3s ease;
        }
        
        .stats-card:hover {
            transform: translateY(-5px);
        }
        
        .stats-number {
            font-size: 2rem;
            font-weight: 700;
            color: var(--primary-color);
        }
        
        .stats-label {
            color: #666;
            font-weight: 500;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 0.2rem rgba(0, 131, 143, 0.25);
        }
        
        .form-check-input:checked {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
        }
        
        .profile-section {
            border-bottom: 1px solid #e0e0e0;
            padding-bottom: 1.5rem;
            margin-bottom: 1.5rem;
        }
        
        .profile-section:last-child {
            border-bottom: none;
            margin-bottom: 0;
        }
        
        .working-days {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        
        .day-badge {
            background: var(--secondary-color);
            color: var(--text-color);
            padding: 0.25rem 0.75rem;
            border-radius: 15px;
            font-size: 0.85rem;
            font-weight: 500;
        }
        
        .modal-header {
            background-color: var(--primary-color);
            color: white;
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-dark">
        <div class="container">
            <a class="navbar-brand" href="dashboard.php">
                <i class="fas fa-hospital me-2"></i><?php echo APP_NAME; ?> - Doctor
            </a>
            
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">
                            <i class="fas fa-tachometer-alt me-1"></i>Dashboard
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="appointments.php">
                            <i class="fas fa-calendar-check me-1"></i>Appointments
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="availability.php">
                            <i class="fas fa-clock me-1"></i>Availability
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="patients.php">
                            <i class="fas fa-user-injured me-1"></i>Patients
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="feedback.php">
                            <i class="fas fa-star me-1"></i>Feedback
                        </a>
                    </li>
                </ul>
                
                <ul class="navbar-nav">
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle active" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown">
                            <i class="fas fa-user-md me-1"></i><?php echo htmlspecialchars($doctor['name']); ?>
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item active" href="profile.php"><i class="fas fa-user me-2"></i>Profile</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="logout.php"><i class="fas fa-sign-out-alt me-2"></i>Logout</a></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
    
    <!-- Main Content -->
    <div class="main-content">
        <div class="container">
            <!-- Page Header -->
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <h1 class="mb-2"><i class="fas fa-user-md me-3"></i>Doctor Profile</h1>
                        <p class="mb-0 opacity-75">Manage your professional information and settings</p>
                    </div>
                    <div class="col-md-4 text-end">
                        <i class="fas fa-id-card" style="font-size: 4rem; opacity: 0.3;"></i>
                    </div>
                </div>
            </div>
            
            <!-- Messages -->
            <?php if ($success_message): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if ($error_message): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <div class="row">
                <!-- Profile Overview -->
                <div class="col-lg-4">
                    <div class="content-card text-center">
                        <div class="profile-avatar <?php echo $doctor_photo_url ? 'has-photo' : ''; ?>">
                            <?php if ($doctor_photo_url): ?>
                                <img src="<?php echo htmlspecialchars($doctor_photo_url); ?>" alt="Profile photo of <?php echo htmlspecialchars($doctor['name']); ?>">
                            <?php else: ?>
                                <?php echo strtoupper(substr($doctor['name'], 0, 1)); ?>
                            <?php endif; ?>
                        </div>
                        <h4><?php echo htmlspecialchars($doctor['name']); ?></h4>
                        <p class="text-muted mb-1"><?php echo $specialization_display !== '' ? htmlspecialchars($specialization_display) : 'Specialization not set'; ?></p>
                        <?php if (!empty($doctor['department_name'])): ?>
                            <p class="text-muted"><i class="fas fa-building me-1"></i><?php echo htmlspecialchars($doctor['department_name']); ?></p>
                        <?php endif; ?>
                        
                        <?php if (!empty($doctor['bio'])): ?>
                            <div class="mb-3">
                                <small class="text-muted"><?php echo nl2br(htmlspecialchars($doctor['bio'])); ?></small>
                            </div>
                        <?php endif; ?>
                        
                       
                        
                        <div class="mb-3">
                            <strong>Working Days and Hours:</strong><br>
                            <?php if (!empty($working_hours_schedule)): ?>
                                <?php foreach ($working_hours_schedule as $day => $range): ?>
                                    <div class="text-muted"><?php echo htmlspecialchars($day . ': ' . $range); ?></div>
                                <?php endforeach; ?>
                            <?php elseif ($general_working_hours !== ''): ?>
                                <span class="text-muted"><?php echo htmlspecialchars($general_working_hours); ?></span>
                            <?php else: ?>
                                <span class="text-muted">Not set</span>
                            <?php endif; ?>
                        </div>
                        
                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#editProfileModal">
                                <i class="fas fa-edit me-2"></i>Edit Profile
                            </button>
                            <button type="button" class="btn btn-accent" data-bs-toggle="modal" data-bs-target="#changePasswordModal">
                                <i class="fas fa-key me-2"></i>Change Password
                            </button>
                        </div>
                    </div>
                </div>
                
                <!-- Statistics -->
                <div class="col-lg-8">
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3">
                            <div class="stats-card">
                                <div class="stats-number"><?php echo number_format($doctor['total_appointments']); ?></div>
                                <div class="stats-label">Total Appointments</div>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <div class="stats-card">
                                <div class="stats-number"><?php echo number_format($doctor['completed_appointments']); ?></div>
                                <div class="stats-label">Completed</div>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <div class="stats-card">
                                <div class="stats-number"><?php echo $doctor['average_rating'] ? number_format($doctor['average_rating'], 1) : 'N/A'; ?></div>
                                <div class="stats-label">Average Rating</div>
                                <?php if ($doctor['average_rating']): ?>
                                    <div class="mt-2">
                                        <?php for ($i = 1; $i <= 5; $i++): ?>
                                            <i class="fas fa-star <?php echo $i <= round($doctor['average_rating']) ? 'text-warning' : 'text-muted'; ?>"></i>
                                        <?php endfor; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <div class="stats-card">
                                <div class="stats-number"><?php echo number_format($doctor['total_reviews']); ?></div>
                                <div class="stats-label">Patient Reviews</div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Profile Details -->
                    <div class="content-card">
                        <h5 class="mb-4"><i class="fas fa-info-circle me-2"></i>Profile Information</h5>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Full Name:</strong></div>
                                <div class="col-sm-8"><?php echo htmlspecialchars($doctor['name']); ?></div>
                            </div>
                        </div>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Email:</strong></div>
                                <div class="col-sm-8"><?php echo htmlspecialchars($doctor['email']); ?></div>
                            </div>
                        </div>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Phone:</strong></div>
                                <div class="col-sm-8"><?php echo $display_phone !== '' ? htmlspecialchars($display_phone) : 'Not provided'; ?></div>
                            </div>
                        </div>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Specialization:</strong></div>
                                <div class="col-sm-8"><?php echo $specialization_display !== '' ? htmlspecialchars($specialization_display) : 'Not specified'; ?></div>
                            </div>
                        </div>

                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Department:</strong></div>
                                <div class="col-sm-8"><?php echo $doctor['department_name'] ? htmlspecialchars($doctor['department_name']) : 'Not assigned'; ?></div>
                            </div>
                        </div>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Member Since:</strong></div>
                                <div class="col-sm-8"><?php echo formatDate($doctor['created_at']); ?></div>
                            </div>
                        </div>
                        
                        <div class="profile-section">
                            <div class="row">
                                <div class="col-sm-4"><strong>Last Updated:</strong></div>
                                <div class="col-sm-8"><?php echo $doctor['updated_at'] ? formatDateTime($doctor['updated_at']) : 'Never'; ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Profile Modal (includes Department) -->
    <div class="modal fade" id="editProfileModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Profile</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <input type="hidden" name="action" value="update_profile">
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="name" class="form-label">Full Name *</label>
                                    <input type="text" class="form-control" id="name" name="name" 
                                           value="<?php echo htmlspecialchars($doctor['name']); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="email" class="form-label">Email Address *</label>
                                    <input type="email" class="form-control" id="email" name="email" 
                                           value="<?php echo htmlspecialchars($doctor['email']); ?>" required>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label for="phone" class="form-label">Phone Number</label>
                                    <input type="tel" class="form-control" id="phone" name="phone"
                                           value="<?php echo htmlspecialchars($display_phone); ?>">
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="bio" class="form-label">Professional Bio</label>
                            <textarea class="form-control" id="bio" name="bio" rows="3" 
                                      placeholder="Brief description about yourself and your practice..."><?php echo htmlspecialchars($doctor['bio']); ?></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save me-2"></i>Update Profile
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Change Password Modal -->
    <div class="modal fade" id="changePasswordModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-key me-2"></i>Change Password</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <input type="hidden" name="action" value="change_password">
                        
                        <div class="mb-3">
                            <label for="current_password" class="form-label">Current Password *</label>
                            <input type="password" class="form-control" id="current_password" name="current_password" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="new_password" class="form-label">New Password *</label>
                            <input type="password" class="form-control" id="new_password" name="new_password" 
                                   minlength="6" required>
                            <div class="form-text">Password must be at least 6 characters long.</div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="confirm_password" class="form-label">Confirm New Password *</label>
                            <input type="password" class="form-control" id="confirm_password" name="confirm_password" 
                                   minlength="6" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save me-2"></i>Change Password
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Password confirmation validation
        document.getElementById('confirm_password').addEventListener('input', function() {
            const newPassword = document.getElementById('new_password').value;
            const confirmPassword = this.value;
            
            if (newPassword !== confirmPassword) {
                this.setCustomValidity('Passwords do not match');
            } else {
                this.setCustomValidity('');
            }
        });
    </script>
</body>
</html>
