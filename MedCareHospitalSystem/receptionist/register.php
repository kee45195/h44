<?php
require_once '../config/config.php';

// Ensure the user is an authenticated receptionist
if (!isset($_SESSION['receptionist_id']) || ($_SESSION['user_type'] ?? null) !== 'receptionist') {
    $redirectParam = urlencode($_SERVER['REQUEST_URI'] ?? 'register.php');
    header('Location: login.php?redirect=' . $redirectParam);
    exit();
}

$receptionist_id = (int) $_SESSION['receptionist_id'];

$errors = [];
$success_message = '';
$credential_hint = '';

// Initialize form fields
$name = '';
$email = '';
$password = '';
$confirm_password = '';
$gender = '';
$national_id = '';
$dob_raw = '';
$phone = '';
$address = '';
$allergy = '';

// Appointment fields
$appt_department_id = '';
$appt_doctor_id = '';
$appt_date = '';
$appt_time = ''; // HH:MM
$appt_reason = '';

$has_registered_by_column = false;
$used_placeholder_email = false;
$generated_password = null;

// Fetch Departments for Dropdown
try {
    $dept_stmt = $pdo->query("SELECT id, name FROM departments ORDER BY name ASC");
    $departments = $dept_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $departments = [];
}

/**
 * Generate a unique placeholder email for offline patients who do not provide one.
 */
function generatePlaceholderEmail(PDO $pdo): string
{
    do {
        $placeholder = 'offline+' . bin2hex(random_bytes(4)) . '@example.local';
        $stmt = $pdo->prepare('SELECT 1 FROM patients WHERE email = ? LIMIT 1');
        $stmt->execute([$placeholder]);
    } while ($stmt->fetchColumn());

    return $placeholder;
}

try {
    $column_stmt = $pdo->query("SHOW COLUMNS FROM patients LIKE 'registered_by_receptionist_id'");
    $has_registered_by_column = $column_stmt !== false && $column_stmt->fetch(PDO::FETCH_ASSOC) !== false;
} catch (PDOException $e) {
    $has_registered_by_column = false;
};

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Validate CSRF token
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        // --- Patient Data ---
        $name               = sanitizeInput($_POST['name'] ?? '');
        $email              = sanitizeInput($_POST['email'] ?? '');
        $password           = $_POST['password'] ?? '';
        $confirm_password   = $_POST['confirm_password'] ?? '';
        $gender             = sanitizeInput($_POST['gender'] ?? '');
        $national_id        = sanitizeInput($_POST['national_id'] ?? '');
        $dob_raw            = trim($_POST['date_of_birth'] ?? '');
        $phone              = sanitizeInput($_POST['phone'] ?? '');
        $address            = sanitizeInput($_POST['address'] ?? '');
        $allergy            = sanitizeInput($_POST['allergy'] ?? '');

        // --- Appointment Data ---
        $appt_department_id = (int)($_POST['department_id'] ?? 0);
        $appt_doctor_id     = (int)($_POST['doctor_id'] ?? 0);
        $appt_date          = sanitizeInput($_POST['appointment_date'] ?? '');
        $appt_time          = sanitizeInput($_POST['appointment_time'] ?? '');
        $appt_reason        = sanitizeInput($_POST['reason'] ?? '');
        
        // --- Validation: Patient ---
        if (empty($name)) {
            $errors[] = 'Full name is required.';
        }
         if ($email === '') {
            $used_placeholder_email = true;
            $email = generatePlaceholderEmail($pdo);
        } elseif (!isValidEmail($email)) {
            $errors[] = 'Valid email address is required.';
        }
        if ($password === '' && $confirm_password === '') {
            $generated_password = bin2hex(random_bytes(6));
            $password = $generated_password;
            $confirm_password = $generated_password;
        } elseif (strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters long.';
        } elseif ($password !== $confirm_password) {
            $errors[] = 'Passwords do not match.';
        }
        if (empty($gender) || !in_array($gender, getGenderOptions())) {
            $errors[] = 'Please select a valid gender.';
        }

        if (empty($national_id)) {
            $errors[] = 'National ID is required.';
        } elseif (!isValidNationalId($national_id)) {
            $errors[] = 'National ID must be exactly 10 digits.';
        }

        // Validate DOB
        $date_of_birth = null;
        if (empty($dob_raw)) {
            $errors[] = 'Date of birth is required.';
        } else {
            $dt = DateTime::createFromFormat('Y-m-d', $dob_raw);
            $dt_errors = DateTime::getLastErrors();
            if (!$dt || !empty($dt_errors['warning_count']) || !empty($dt_errors['error_count'])) {
                $errors[] = 'Please enter a valid date of birth (YYYY-MM-DD).';
            } else {
                $today = new DateTime('today');
                if ($dt > $today) {
                    $errors[] = 'Date of birth cannot be in the future.';
                } else {
                    $ageYears = (int)$dt->diff($today)->y;
                    if ($ageYears < 0 || $ageYears > 120) {
                        $errors[] = 'Date of birth must result in an age between 0 and 120.';
                    } else {
                        $date_of_birth = $dt->format('Y-m-d');
                    }
                }
            }
        }

        if (empty($phone)) {
            $errors[] = 'Valid phone number is required.';
        }
        if (empty($address)) {
            $errors[] = 'Address is required.';
        }
        if (!empty($allergy) && mb_strlen($allergy) > 2000) {
            $errors[] = 'Allergy text is too long (max 2000 characters).';
        }

        // Check if email already exists
        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare("SELECT id FROM patients WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    $errors[] = 'Email address is already registered.';
                }
            } catch (PDOException $e) {
                $errors[] = 'Database error. Please try again.';
            }
        }

        if (empty($errors) && patientNationalIdExists($pdo, $national_id)) {
            $errors[] = 'The patient with this national ID has already been registered.';
        }

        // --- Validation: Appointment ---
        // Only validate if at least one appointment field is filled (optional booking)
        // OR enforce it if you want booking to be mandatory. Let's make it mandatory as per request "allow... to book appointment".
        // But usually registration might happen without booking. Let's check if user tried to book.
        // If doctor is selected, assume booking is intended.
        $booking_intended = $appt_doctor_id > 0;

        if ($booking_intended) {
            if (empty($appt_date)) $errors[] = 'Appointment date is required.';
            if (empty($appt_time)) $errors[] = 'Appointment time is required.';
            if (empty($appt_reason)) $errors[] = 'Appointment reason is required.';
            
            // Basic logic checks for appointment (past date, etc)
            if (!empty($appt_date) && strtotime($appt_date) < strtotime(date('Y-m-d'))) {
                $errors[] = 'Appointment date cannot be in the past.';
            }
            
            // Check if slot is already taken (Backend double-check)
            if (empty($errors)) {
                $stmt = $pdo->prepare("SELECT 1 FROM appointments WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ? AND status IN ('Pending', 'Confirmed')");
                // appt_time is HH:MM, DB might need HH:MM:00. Let's normalize.
                $appt_time_db = date('H:i:s', strtotime($appt_time));
                $stmt->execute([$appt_doctor_id, $appt_date, $appt_time_db]);
                if ($stmt->fetch()) {
                    $errors[] = 'The selected time slot is already booked.';
                }
            }
        }

        // --- Execution ---
        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // 1. Register Patient
                $hashed_password = hashPassword($password);
                $columns = ['name','email','password','gender','national_id','date_of_birth','phone','address','allergy'];
                $values = [$name,$email,$hashed_password,$gender,$national_id,$date_of_birth,$phone,$address,$allergy];

                if ($has_registered_by_column) {
                    $columns[] = 'registered_by_receptionist_id';
                    $values[] = $receptionist_id;
                }

                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $sql = 'INSERT INTO patients (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';

                $stmt = $pdo->prepare($sql);
                $stmt->execute($values);
                $new_patient_id = $pdo->lastInsertId();

                // 2. Book Appointment (if intended)
                if ($booking_intended) {
                    $appt_time_db = date('H:i:s', strtotime($appt_time));
                    $appt_sql = "INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, notes, status, created_at) 
                                 VALUES (?, ?, ?, ?, ?, 'Pending', NOW())";
                    $appt_stmt = $pdo->prepare($appt_sql);
                    $appt_stmt->execute([$new_patient_id, $appt_doctor_id, $appt_date, $appt_time_db, $appt_reason]);
                }

                $pdo->commit();

                $success_message = 'Registration ' . ($booking_intended ? 'and appointment booking ' : '') . 'successful!';
                
                if ($generated_password !== null) {
                    if ($used_placeholder_email) {
                        $credential_hint = 'A placeholder account was created. Login: ' . htmlspecialchars($email) . ' | Pass: ' . htmlspecialchars($generated_password);
                    } else {
                        $credential_hint = 'Temporary password: ' . htmlspecialchars($generated_password);
                    }
                }
                
                // Clear form
                $name = $email = $gender = $phone = $address = $allergy = $national_id = $dob_raw = '';
                $appt_department_id = $appt_doctor_id = $appt_date = $appt_time = $appt_reason = '';

            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = 'Operation failed: ' . $e->getMessage();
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
    <title>Patient Registration & Booking - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: <?php echo COLOR_PRIMARY; ?>;
            --secondary-color: <?php echo COLOR_SECONDARY; ?>;
            --accent-color: <?php echo COLOR_ACCENT; ?>;
            --background-color: <?php echo COLOR_BACKGROUND; ?>;
            --text-color: <?php echo COLOR_TEXT; ?>;}
        body {background-color: var(--background-color);color: var(--text-color);font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;}
        .hospital-card {background: white;border-radius: 15px;box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);border: none;}
        .btn-primary {background-color: var(--primary-color);border-color: var(--primary-color);border-radius: 25px;padding: 12px 30px;font-weight: 600;}
        .btn-primary:hover {background-color: #00796b;border-color: #00796b}
        .btn-secondary {background-color: var(--secondary-color);border-color: var(--secondary-color);border-radius: 25px;color: white;}
        .form-control, .form-select {border-radius: 10px;border: 2px solid #e0e0e0;padding: 12px 15px;}
        .form-control:focus, .form-select:focus {border-color: var(--primary-color);box-shadow: 0 0 0 0.2rem rgba(0, 150, 136, 0.25);}
        .form-label {font-weight: 600;color: var(--text-color);margin-bottom: 8px;}
        .hospital-header {background: linear-gradient(135deg, var(--primary-color), #00796b);color: white;padding: 2rem 0;margin-bottom: 2rem;}
        .hospital-logo {font-size: 2.5rem;margin-bottom: 0.5rem;}
        .alert {border-radius: 10px;border: none;}
        .alert-danger {background-color: #ffebee;color: #c62828;}
        .alert-success {background-color: #e8f5e8;color: #2e7d32;}
        .medical-icon {color: var(--primary-color);font-size: 1.2rem;margin-right: 10px;}
        
        /* Time Slot Styles */
        .time-slot { display:inline-block; margin:5px; padding:8px 12px; border:1px solid var(--primary-color); border-radius:20px; background:white; color:var(--primary-color); cursor:pointer; transition:all .2s ease; font-size: 0.9rem; }
        .time-slot:hover, .time-slot.selected { background: var(--primary-color); color: white; }
        .time-slot.disabled-slot { background:#e9ecef; color:#6c757d; border-color:#d0d5db; cursor:not-allowed; pointer-events:none; }
        .time-slot small { display:block; font-size:.7rem; margin-top:2px; color:inherit; }
        
        #timeSlots {
            max-height: 200px;
            overflow-y: auto;
            background: #f8f9fa;
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
        }
    </style>
</head>
<body>
    <div class="hospital-header text-center">
        <div class="container">
            <div class="hospital-logo">
                <i class="fas fa-hospital"></i>
            </div>
            <h1 class="mb-0"><?php echo APP_NAME; ?></h1>
            <p class="mb-0">Receptionist Portal</p>
        </div>
    </div>

    <div class="container mb-5">
        <div class="row justify-content-center">
            <div class="col-lg-10">
                <div class="card hospital-card">
                    <div class="card-body p-5">
                        <div class="text-center mb-4">
                            <i class="fas fa-user-plus medical-icon" style="font-size: 3rem;"></i>
                            <h2 class="card-title" style="color: var(--primary-color);">Register Patient & Book Appointment</h2>
                        </div>

                        <?php if (!empty($errors)): ?>
                            <div class="alert d-inline-flex align-items-center  alert-danger w-100">
                                <i class="fas fa-exclamation-triangle me-3"></i>
                                <ul class="mb-0 ps-3">
                                    <?php foreach ($errors as $error): ?>
                                        <li><?php echo htmlspecialchars($error); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>

                        <?php if ($success_message): ?>
                            <div class="alert alert-success">
                                <i class="fas fa-check-circle me-2"></i>
                                <?php echo htmlspecialchars($success_message); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($credential_hint): ?>
                            <div class="alert alert-info">
                                <i class="fas fa-user-shield me-2"></i>
                                <?php echo $credential_hint; ?>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="" id="regForm">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            
                            <!-- SECTION 1: PATIENT DETAILS -->
                            <h4 class="mb-3 text-secondary border-bottom pb-2"><i class="fas fa-user me-2"></i>Patient Details</h4>
                            
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="name" class="form-label">Full Name</label>
                                    <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($name); ?>" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="email" class="form-label">Email (Optional)</label>
                                    <input type="email" class="form-control" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" placeholder="Leave blank for offline patient">
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="national_id" class="form-label">National ID</label>
                                     <input type="text" class="form-control" id="national_id" name="national_id" pattern="\d{10}" maxlength="10" inputmode="numeric" value="<?php echo htmlspecialchars($national_id); ?>" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="phone" class="form-label">Phone Number</label>
                                    <input type="tel" class="form-control" id="phone" name="phone" value="<?php echo htmlspecialchars($phone); ?>" required>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="password" class="form-label">Password</label>
                                    <input type="password" class="form-control" id="password" name="password" placeholder="Auto-generated if blank">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="confirm_password" class="form-label">Confirm Password</label>
                                    <input type="password" class="form-control" id="confirm_password" name="confirm_password" placeholder="Auto-generated if blank">
                                </div>
                            </div>
                            
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="gender" class="form-label">Gender</label>
                                    <select class="form-select" id="gender" name="gender" required>
                                        <option value="">Select Gender</option>
                                        <?php foreach (getGenderOptions() as $option): ?>
                                            <option value="<?php echo $option; ?>" <?php echo ($gender === $option) ? 'selected' : ''; ?>><?php echo $option; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="date_of_birth" class="form-label">Date of Birth</label>
                                    <input type="date" class="form-control" id="date_of_birth" name="date_of_birth" value="<?php echo htmlspecialchars($dob_raw); ?>" required max="<?php echo date('Y-m-d'); ?>">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="address" class="form-label">Address</label>
                                <textarea class="form-control" id="address" name="address" rows="2" required><?php echo htmlspecialchars($address); ?></textarea>
                            </div>
                            
                            <div class="mb-4">
                                <label for="allergy" class="form-label">Allergies (Optional)</label>
                                <textarea class="form-control" id="allergy" name="allergy" rows="2" placeholder="e.g., Penicillin"><?php echo htmlspecialchars($allergy); ?></textarea>
                            </div>

                            <!-- SECTION 2: APPOINTMENT DETAILS -->
                            <h4 class="mb-3 text-secondary border-bottom pb-2"><i class="fas fa-calendar-plus me-2"></i>Book Appointment (Optional)</h4>
                            
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label">Department</label>
                                    <select class="form-select" id="department_id" name="department_id">
                                        <option value="">Select Department</option>
                                        <?php foreach ($departments as $dept): ?>
                                            <option value="<?php echo $dept['id']; ?>" <?php echo ($appt_department_id == $dept['id']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($dept['name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="doctor_id" class="form-label">Doctor</label>
                                    <select class="form-select" id="doctor_id" name="doctor_id" disabled>
                                        <option value="">Select Department First</option>
                                    </select>
                                </div>
                            </div>

                            <div class="row" id="scheduleSection" style="display:none;">
                                <div class="col-md-6 mb-3">
                                    <label for="appointment_date" class="form-label">Date</label>
                                    <input type="date" class="form-control" id="appointment_date" name="appointment_date" min="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($appt_date); ?>">
                                    <small class="text-muted" id="workingDaysHint"></small>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Available Time Slots</label>
                                    <div id="timeSlots" class="border rounded p-2">
                                        <p class="text-muted text-center mb-0 small">Select a date to see slots</p>
                                    </div>
                                    <input type="hidden" name="appointment_time" id="appointment_time" value="<?php echo htmlspecialchars($appt_time); ?>">
                                </div>
                            </div>

                            <div class="mb-4" id="reasonSection" style="display:none;">
                                <label for="reason" class="form-label">Reason for Appointment</label>
                                <textarea class="form-control" id="reason" name="reason" rows="2" placeholder="Symptoms or reason..."><?php echo htmlspecialchars($appt_reason); ?></textarea>
                            </div>
                            
                            <div class="d-grid gap-2">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-save me-2"></i>Register & Book
                                </button>
                                <a href="dashboard.php" class="btn btn-secondary btn-lg">
                                    <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // --- Booking Logic ---
        const deptSelect = document.getElementById('department_id');
        const doctorSelect = document.getElementById('doctor_id');
        const scheduleSection = document.getElementById('scheduleSection');
        const reasonSection = document.getElementById('reasonSection');
        const dateInput = document.getElementById('appointment_date');
        const timeSlotsContainer = document.getElementById('timeSlots');
        const timeInput = document.getElementById('appointment_time');
        const workingDaysHint = document.getElementById('workingDaysHint');

        let currentSchedule = {};
        let currentBookedSlots = {};
        let currentOverrides = {};
        let currentWorkingDays = [];

        // Pre-selection values (for error reloading)
        const preSelectedDoctor = "<?php echo $appt_doctor_id; ?>";
        const preSelectedDate = "<?php echo $appt_date; ?>";
        const preSelectedTime = "<?php echo $appt_time; ?>";

        deptSelect.addEventListener('change', function() {
            const deptId = this.value;
            doctorSelect.innerHTML = '<option value="">Loading...</option>';
            doctorSelect.disabled = true;
            resetSchedule();

            if (deptId) {
                fetch(`get_booking_data.php?action=get_doctors&department_id=${deptId}`)
                    .then(res => res.json())
                    .then(data => {
                        doctorSelect.innerHTML = '<option value="">Select Doctor</option>';
                        data.forEach(doc => {
                            const selected = (doc.id == preSelectedDoctor) ? 'selected' : '';
                            doctorSelect.innerHTML += `<option value="${doc.id}" ${selected}>${doc.name}</option>`;
                        });
                        doctorSelect.disabled = false;
                        if (preSelectedDoctor && doctorSelect.value == preSelectedDoctor) {
                            doctorSelect.dispatchEvent(new Event('change'));
                        }
                    })
                    .catch(err => {
                        doctorSelect.innerHTML = '<option value="">Error loading doctors</option>';
                    });
            } else {
                doctorSelect.innerHTML = '<option value="">Select Department First</option>';
            }
        });

        doctorSelect.addEventListener('change', function() {
            const docId = this.value;
            resetSchedule();

            if (docId) {
                fetch(`get_booking_data.php?action=get_availability&doctor_id=${docId}`)
                    .then(res => res.json())
                    .then(data => {
                        currentSchedule = data.schedule;
                        currentBookedSlots = data.booked_slots;
                        currentOverrides = data.overrides;
                        currentWorkingDays = data.working_days;

                        workingDaysHint.textContent = 'Available: ' + currentWorkingDays.join(', ');
                        scheduleSection.style.display = 'flex';
                        reasonSection.style.display = 'block';
                        
                        if (preSelectedDate) {
                            dateInput.value = preSelectedDate;
                            dateInput.dispatchEvent(new Event('change'));
                        }
                    });
            }
        });

        dateInput.addEventListener('change', function() {
            const selectedDate = this.value;
            timeInput.value = '';
            renderSlots(selectedDate);
        });

        function resetSchedule() {
            scheduleSection.style.display = 'none';
            reasonSection.style.display = 'none';
            dateInput.value = '';
            timeSlotsContainer.innerHTML = '<p class="text-muted text-center mb-0 small">Select a date to see slots</p>';
            timeInput.value = '';
            workingDaysHint.textContent = '';
        }

        function toWeekday(dateStr) {
            const d = new Date(dateStr + 'T00:00:00');
            return d.toLocaleDateString('en-US', { weekday: 'long' });
        }

        function generateSlots(startHms, endHms, interval = 30) {
            const slots = [];
            let current = new Date('1970-01-01T' + startHms);
            const end = new Date('1970-01-01T' + endHms);

            while (current <= end) {
                const hours = String(current.getHours()).padStart(2, '0');
                const minutes = String(current.getMinutes()).padStart(2, '0');
                slots.push(`${hours}:${minutes}`);
                current.setMinutes(current.getMinutes() + interval);
            }
            return slots;
        }

        function renderSlots(dateStr) {
            if (!dateStr) return;
            
            const dayName = toWeekday(dateStr);
            const todayStr = new Date().toISOString().slice(0,10);
            const nowHm = new Date().toLocaleTimeString('en-GB', {hour: '2-digit', minute:'2-digit'});

            if (!currentWorkingDays.includes(dayName)) {
                timeSlotsContainer.innerHTML = `<p class="text-danger text-center w-100 mb-0">Doctor not available on ${dayName}s</p>`;
                return;
            }

            const schedule = currentSchedule[dayName];
            if (!schedule) return;

            const allSlots = generateSlots(schedule.start_time, schedule.end_time);
            let html = '';

            allSlots.forEach(hm => {
                // 1. Past time check (if today)
                if (dateStr === todayStr && hm < nowHm) return;

                // 2. Booked check
                let status = 'available';
                let label = '';
                
                if (currentBookedSlots[dateStr] && currentBookedSlots[dateStr][hm]) {
                    status = 'booked';
                    label = 'Booked';
                }

                // 3. Override check
                if (currentOverrides[dateStr] && currentOverrides[dateStr][hm] !== undefined) {
                    if (currentOverrides[dateStr][hm] === false) {
                        status = 'closed';
                        label = 'Closed';
                    } else {
                        status = 'available'; // Re-opened
                    }
                }

                const isSelected = (hm === preSelectedTime) ? 'selected' : '';
                
                if (status === 'available') {
                    html += `<span class="time-slot ${isSelected}" onclick="selectSlot(this, '${hm}')">${formatTime(hm)}</span>`;
                } else {
                    html += `<span class="time-slot disabled-slot">${formatTime(hm)}<small>${label}</small></span>`;
                }
            });

            if (html === '') {
                html = '<p class="text-muted text-center w-100 mb-0">No slots available</p>';
            }
            timeSlotsContainer.innerHTML = html;
            
            // Re-select if needed
            if (preSelectedTime && document.querySelector(`.time-slot[onclick*="${preSelectedTime}"]`)) {
                 // logic handled by class addition above
            }
        }

        function formatTime(hm) {
            const [h, m] = hm.split(':');
            const hour = parseInt(h);
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const hour12 = hour % 12 || 12;
            return `${hour12}:${m} ${ampm}`;
        }

        window.selectSlot = function(el, hm) {
            document.querySelectorAll('.time-slot').forEach(s => s.classList.remove('selected'));
            el.classList.add('selected');
            timeInput.value = hm;
        };

        // Trigger initial load if department is pre-selected
        if (deptSelect.value) {
            deptSelect.dispatchEvent(new Event('change'));
        }
    </script>
</body>
</html>

