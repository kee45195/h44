<?php
require_once '../config/config.php';

// Require doctor login
if (!isset($_SESSION['doctor_id'])) {
    header('Location: login.php');
    exit();
}

$doctor_id = $_SESSION['doctor_id'];
$doctor_name = $_SESSION['doctor_name'] ?? 'Doctor';
$success_message = '';
$error_message = '';

// Ensure the slot overrides table exists (useful for older installations)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS doctor_slot_overrides (
        id INT AUTO_INCREMENT PRIMARY KEY,
        doctor_id INT NOT NULL,
        slot_date DATE NOT NULL,
        slot_time TIME NOT NULL,
        is_available BOOLEAN NOT NULL DEFAULT FALSE,
        note VARCHAR(255) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_doc_slot_overrides_doctor FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
        UNIQUE KEY uniq_doctor_slot (doctor_id, slot_date, slot_time)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    // Fail silently; handled later when attempting to use the table
}

$doctorId = null;
if (isset($_GET['doctor_id']) && $_GET['doctor_id'] !== '') {
    $doctorId = max(1, (int)$_GET['doctor_id']);
} else {
    $doctorId = (int)$doctor_id;
}

$chosenDate = parse_date_to_ymd($_GET['date'] ?? '') ?? date('Y-m-d');
$selectedDayName = date('l', strtotime($chosenDate));
$slotStepMinutes = 30;
// Fetch canonical available days (id + display name)
$availableDays = [];
try {
    $stmt = $pdo->query("SELECT id, day_name FROM availableday ORDER BY sort_order");
    $availableDays = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // fall back to static names without ids; insert/update will fail gracefully later
    $availableDays = array_map(function ($day, $idx) {
        return ['id' => $idx + 1, 'day_name' => $day];
    }, ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'], range(0,6));
}

$availableDayIdByName = [];
$days_of_week = [];
foreach ($availableDays as $row) {
    $days_of_week[] = $row['day_name'];
    $availableDayIdByName[strtolower($row['day_name'])] = (int)$row['id'];
}
/* =========================
   Helpers
   ========================= */

/**
 * Parse a time string in flexible formats to canonical H:i:s (24h).
 * Accepts: "H:i", "H:i:s", "h:i AM/PM", "h:i:s AM/PM".
 * Returns H:i:s or null on failure.
 */
function parse_time_to_his(?string $t): ?string {
    if ($t === null) return null;
    $t = trim($t);
    if ($t === '') return null;

    // Try strict formats first
    $formats = [
        'H:i:s',
        'H:i',
        'g:i A',
        'g:i a',
        'g:i:s A',
        'g:i:s a'
    ];
    foreach ($formats as $fmt) {
        $dt = DateTime::createFromFormat('!' . $fmt, $t);
        if ($dt && $dt->getLastErrors()['error_count'] === 0 && $dt->getLastErrors()['warning_count'] === 0) {
            return $dt->format('H:i:s');
        }
    }

    // Last resort: strtotime
    $ts = strtotime($t);
    if ($ts !== false) {
        return date('H:i:s', $ts);
    }
    return null;
}

/**
 * Compare two H:i:s times in the same day.
 * Returns true if $end is strictly after $start.
 */
function is_end_after_start(string $start_his, string $end_his): bool {
    $s = DateTime::createFromFormat('!H:i:s', $start_his);
    $e = DateTime::createFromFormat('!H:i:s', $end_his);
    if (!$s || !$e) return false;
    return $e > $s; // same-day windows only (no overnight)
}

/**
 * Convert H:i(:s) to H:i for <input type="time"> values.
 */
function his_to_hi(string $his): string {
    $dt = DateTime::createFromFormat('!H:i:s', strlen($his) === 5 ? $his . ':00' : $his);
    return $dt ? $dt->format('H:i') : $his;
}
function parse_date_to_ymd(?string $date): ?string {
    if ($date === null) return null;
    $date = trim($date);
    if ($date === '') return null;
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    return $dt && $dt->format('Y-m-d') === $date ? $date : null;
}

function build_time_slots(string $start = '09:00', string $end = '17:00', int $stepMinutes = 30): array {
    $out = [];
    $startTime = DateTime::createFromFormat('H:i', $start);
    $endTime = DateTime::createFromFormat('H:i', $end);
    if (!$startTime || !$endTime) {
        return $out;
    }
    $cursor = clone $startTime;
    while ($cursor <= $endTime) {
        $out[] = $cursor->format('H:i');
        $cursor->modify('+' . (int)$stepMinutes . ' minutes');
    }
    return $out;
}
$availableDayOptions = [];
$availableDayLookup = [];
try {
    $dayStmt = $pdo->query("SELECT id, day_name FROM availableday ORDER BY sort_order");
    while ($row = $dayStmt->fetch(PDO::FETCH_ASSOC)) {
        $dayName = trim((string)($row['day_name'] ?? ''));
        if ($dayName === '') {
            continue;
        }
        $availableDayOptions[] = $dayName;
        $availableDayLookup[strtolower($dayName)] = (int)$row['id'];
    }
} catch (PDOException $e) {
    $availableDayOptions = [];
    $availableDayLookup = [];
}

if (empty($availableDayOptions)) {
    foreach ($defaultDayDefinitions as $sortOrder => $dayName) {
        $availableDayOptions[] = $dayName;
        $availableDayLookup[strtolower($dayName)] = $sortOrder;
    }
}

function resolve_available_day_id(array $lookup, string $dayName): ?int {
    $key = strtolower(trim($dayName));
    return $lookup[$key] ?? null;
}
/* =========================
   Handle POST actions
   ========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error_message = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            if ($action === 'add_availability') {
                $available_day_raw = $_POST['available_day'] ?? '';
                $start_raw = $_POST['start_time'] ?? '';
                $end_raw   = $_POST['end_time'] ?? '';

                $available_day = trim($available_day_raw);
                $available_day_id = $availableDayIdByName[strtolower($available_day)] ?? null;
                $start_his = parse_time_to_his($start_raw);
                $end_his   = parse_time_to_his($end_raw);
                $dayId = resolve_available_day_id($availableDayLookup, $available_day);
                if ($available_day === '' || !$start_his || !$end_his) {
                    $error_message = 'Please fill in all required fields (day, start, end).';
                 } elseif ($available_day_id === null) {
                    $error_message = 'Invalid day selected.';
                } elseif (!is_end_after_start($start_his, $end_his)) {
                    $error_message = 'End time must be after start time (same day). Tip: 12:00 PM = noon, 12:00 AM = midnight.';
                } else {
                    // Ensure no duplicate day entries
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM doctor_availability WHERE doctor_id = ? AND available_day_id = ?");
                    $stmt->execute([$doctor_id, $available_day_id]);
                    if ($stmt->fetchColumn() > 0) {
                        $error_message = 'Availability for this day already exists. Please edit the existing entry.';
                    } else {
                        $stmt = $pdo->prepare("
                             INSERT INTO doctor_availability (doctor_id, available_day_id, start_time, end_time, is_active)
                            VALUES (?, ?, ?, ?, 1)
                        ");
                        $stmt->execute([$doctor_id, $available_day_id, $start_his, $end_his]);
                        $success_message = 'Availability added successfully.';
                    }
                }

            } elseif ($action === 'update_availability') {
                $availability_id = (int)($_POST['availability_id'] ?? 0);
                $start_raw = $_POST['start_time'] ?? '';
                $end_raw   = $_POST['end_time'] ?? '';

                $start_his = parse_time_to_his($start_raw);
                $end_his   = parse_time_to_his($end_raw);

                if ($availability_id <= 0) {
                    $error_message = 'Invalid availability item.';
                } elseif (!$start_his || !$end_his) {
                    $error_message = 'Please provide valid times.';
                } elseif (!is_end_after_start($start_his, $end_his)) {
                    $error_message = 'End time must be after start time (same day). Tip: 12:00 PM = noon, 12:00 AM = midnight.';
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE doctor_availability
                           SET start_time = ?, end_time = ?
                         WHERE id = ? AND doctor_id = ?
                    ");
                    $stmt->execute([$start_his, $end_his, $availability_id, $doctor_id]);
                    $success_message = 'Availability updated successfully.';
                }

            } elseif ($action === 'delete_availability') {
                $availability_id = (int)($_POST['availability_id'] ?? 0);
                if ($availability_id <= 0) {
                    $error_message = 'Invalid availability item.';
                } else {
                    $stmt = $pdo->prepare("DELETE FROM doctor_availability WHERE id = ? AND doctor_id = ?");
                    $stmt->execute([$availability_id, $doctor_id]);
                    $success_message = 'Availability deleted successfully.';
                }
                } elseif ($action === 'set_slot_status') {
                $slot_date_raw = $_POST['slot_date'] ?? '';
                $slot_time_raw = $_POST['slot_time'] ?? '';
                $desired_state = $_POST['slot_status'] ?? '';
                $note_raw = trim($_POST['slot_note'] ?? '');

                $slot_date = parse_date_to_ymd($slot_date_raw);
                $slot_time = parse_time_to_his($slot_time_raw);
                $note = $note_raw !== '' ? $note_raw : null;

                if (!$slot_date || !$slot_time) {
                    $error_message = 'Please provide a valid date and time for the slot.';
                } elseif (!in_array($desired_state, ['open', 'closed'], true)) {
                    $error_message = 'Invalid slot status requested.';
                } else {
                    // Keep slot overrides consistent with appointment rules
                    $is_available = $desired_state === 'open' ? 1 : 0;

                    try {
                        $stmt = $pdo->prepare("SELECT status FROM appointments WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ? LIMIT 1");
                        $stmt->execute([$doctor_id, $slot_date, $slot_time]);
                        $existing = $stmt->fetchColumn();
                        if ($existing && strtolower($existing) === 'confirmed' && !$is_available) {
                            $error_message = 'This slot already has a confirmed appointment and cannot be closed.';
                        } else {
                            $pendingMarked = false;
                            if (!$is_available) {
                                $pendingNote = $pdo->prepare(
                                    "UPDATE appointments
                                        SET notes = TRIM(CONCAT(IFNULL(notes, ''), CASE WHEN notes IS NULL OR TRIM(notes) = '' THEN '' ELSE ' | ' END, 'Closed by doctor'))
                                      WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ? AND LOWER(status) = 'pending'"
                                );
                                $pendingNote->execute([$doctor_id, $slot_date, $slot_time]);
                                $pendingMarked = $pendingNote->rowCount() > 0;
                                if ($note === null) {
                                    $note = 'Closed by doctor';
                                }
                            }
                            $stmt = $pdo->prepare("INSERT INTO doctor_slot_overrides (doctor_id, slot_date, slot_time, is_available, note)"
                                                   . " VALUES (?, ?, ?, ?, ?)"
                                                   . " ON DUPLICATE KEY UPDATE is_available = VALUES(is_available), note = VALUES(note)");
                            $stmt->execute([$doctor_id, $slot_date, $slot_time, $is_available, $note]);
                            
                            if (!$is_available && $pendingMarked) {
                                $success_message = 'Slot closed and pending requests marked as closed by doctor.';
                            } else {
                                $success_message = $is_available ? 'Slot marked as available.' : 'Slot closed successfully.';
                            }
                        }
                    } catch (PDOException $e) {
                        $error_message = 'Unable to update slot status. Please try again later.';
                    }
                }
            }
        } catch (PDOException $e) {
            $error_message = 'Database error occurred. Please try again.';
        }
    }
}

/* =========================
   Fetch data for view
   ========================= */
$availabilities = [];
try {
    $stmt = $pdo->prepare("
        SELECT da.*, ad.day_name AS available_day
          FROM doctor_availability da
          JOIN availableday ad ON ad.id = da.available_day_id
         WHERE da.doctor_id = ?
      ORDER BY ad.sort_order
    ");
    $stmt->execute([$doctor_id]);
    $availabilities = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = $error_message ?: 'Database error occurred.';
    $availabilities = [];
}

    $targetAvailabilities = $availabilities;
if ($doctorId !== (int)$doctor_id) {
    try {
        $stmt = $pdo->prepare("
             SSELECT da.*, ad.day_name AS available_day
              FROM doctor_availability da
              JOIN availableday ad ON ad.id = da.available_day_id
             WHERE da.doctor_id = ?
          ORDER BY ad.sort_order
        ");
        $stmt->execute([$doctorId]);
        $targetAvailabilities = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $targetAvailabilities = [];
    }
}

$availabilityByDay = [];
foreach ($targetAvailabilities as $row) {
    $normalizedDay = strtolower(trim($row['available_day'] ?? ''));
    if ($normalizedDay === '') {
        continue;
    }
    $availabilityByDay[$normalizedDay] = $row;
}

$selectedWindow = $availabilityByDay[strtolower($selectedDayName)] ?? null;
$slots = [];
if ($selectedWindow) {
    $slots = build_time_slots(
        his_to_hi($selectedWindow['start_time']),
        his_to_hi($selectedWindow['end_time']),
        $slotStepMinutes
    );
}

$appointmentsList = [];
$bookedByTime = [];
try {
    $stmt = $pdo->prepare("
        SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time, a.status, a.notes,
               a.created_at, a.updated_at, p.name AS patient_name
          FROM appointments a
          JOIN patients p ON p.id = a.patient_id
         WHERE a.doctor_id = :doc AND a.appointment_date = :d
         AND LOWER(a.status) IN ('pending','confirmed','completed')
         ORDER BY a.appointment_time ASC
    ");
    $stmt->execute([':doc' => $doctorId, ':d' => $chosenDate]);
    $appointmentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($appointmentsList as $appt) {
        $hm = date('H:i', strtotime($appt['appointment_time']));
        $bookedByTime[$hm] = $appt;
    }
} catch (PDOException $e) {
    $appointmentsList = [];
    $bookedByTime = [];
}

$slotOverrides = [];
try {
    $stmt = $pdo->prepare("SELECT slot_time, is_available, note FROM doctor_slot_overrides WHERE doctor_id = ? AND slot_date = ?");
    $stmt->execute([$doctorId, $chosenDate]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $slotOverrides[date('H:i', strtotime($row['slot_time']))] = $row;
    }
} catch (PDOException $e) {
    $slotOverrides = [];
}
$timeSet = [];
foreach ($slots as $hm) {
    $timeSet[$hm] = true;
}
foreach (array_keys($bookedByTime) as $hm) {
    $timeSet[$hm] = true;
}
foreach (array_keys($slotOverrides) as $hm) {
    $timeSet[$hm] = true;
}

if (!empty($timeSet)) {
    $slots = array_keys($timeSet);
    sort($slots);
}
try {
    $stmt = $pdo->prepare("
        SELECT DAYNAME(appointment_date) AS day_name, COUNT(*) AS appointment_count
          FROM appointments
         WHERE doctor_id = ?
           AND appointment_date >= CURDATE()
           AND LOWER(status) IN ('confirmed','pending')
      GROUP BY DAYNAME(appointment_date)
    ");
    $stmt->execute([$doctor_id]);
    $appointment_counts = [];
    while ($row = $stmt->fetch()) {
        $appointment_counts[$row['day_name']] = (int)$row['appointment_count'];
    }
} catch (PDOException $e) {
   $error_message = $error_message ?: 'Database error occurred.';
    $appointment_counts = [];
}

$csrf_token = generateCSRFToken();


// Track which days already have availability configured (case-insensitive).
$configuredDayMap = [];
foreach ($availabilities as $availability) {
    $normalizedDay = strtolower(trim($availability['available_day'] ?? ''));
    if ($normalizedDay !== '') {
        $configuredDayMap[$normalizedDay] = true;
    }
}

$selectedAddDay = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_availability') {
    $selectedAddDay = trim((string)($_POST['available_day'] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Availability Management - <?php echo APP_NAME; ?></title>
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
    body { background: var(--background-color); color: var(--text-color); font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .navbar { background-color: var(--primary-color) !important; box-shadow: 0 2px 10px rgba(0,0,0,.1); }
    .navbar-brand { font-weight: 700; font-size: 1.5rem; }
    .main-content { padding: 2rem 0; }
    .page-header { background: linear-gradient(135deg, var(--primary-color) 0%, var(--accent-color) 100%); color: #fff; border-radius: 15px; padding: 2rem; margin-bottom: 2rem; }
    .content-card { background: #fff; border-radius: 15px; padding: 1.5rem; box-shadow: 0 5px 15px rgba(0,0,0,.08); margin-bottom: 2rem; }
    .btn-primary { background: var(--primary-color); border-color: var(--primary-color); }
    .btn-primary:hover { background: #006064; border-color: #006064; }
    .btn-secondary { background: var(--secondary-color); border-color: var(--secondary-color); color: var(--text-color); }
    .btn-accent { background: var(--accent-color); border-color: var(--accent-color); color: #fff; }
    .availability-card { border: 1px solid #f0e7e7ff; border-radius: 10px; padding: 1.5rem; margin-bottom: 1rem; transition: all .3s ease; background-color: #f3eeeeff;}
    .availability-card:hover { box-shadow: 0 5px 15px rgba(0,0,0,.1); transform: translateY(-2px); }
    .day-header { background: var(--primary-color); color: #fff; padding: .75rem 1rem; border-radius: 8px; font-weight: 600; margin-bottom: 1rem; }
    .appointment-count { background: var(--accent-color); color:#fff; padding:.25rem .5rem; border-radius:15px; font-size:.75rem; font-weight:600; }
    .no-availability { text-align:center; padding:3rem; color:#666; }
    .quick-add-form { background: var(--background-color); border-radius: 10px; padding: 1.5rem; }
</style>
</head>
<body>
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
                <li class="nav-item"><a class="nav-link" href="dashboard.php"><i class="fas fa-tachometer-alt me-1"></i>Dashboard</a></li>
                <li class="nav-item"><a class="nav-link" href="appointments.php"><i class="fas fa-calendar-check me-1"></i>Appointments</a></li>
                <li class="nav-item"><a class="nav-link active" href="availability.php"><i class="fas fa-clock me-1"></i>Availability</a></li>
                <li class="nav-item"><a class="nav-link" href="patients.php"><i class="fas fa-user-injured me-1"></i>Patients</a></li>
                <li class="nav-item"><a class="nav-link" href="feedback.php"><i class="fas fa-star me-1"></i>Feedback</a></li>
            </ul>
            <ul class="navbar-nav">
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown">
                        <i class="fas fa-user-md me-1"></i><?php echo htmlspecialchars($doctor_name); ?>
                    </a>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="profile.php"><i class="fas fa-user me-2"></i>Profile</a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="logout.php"><i class="fas fa-sign-out-alt me-2"></i>Logout</a></li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>

<div class="main-content">
    <div class="container">
        <!-- Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="mb-2"><i class="fas fa-clock me-3"></i>Availability Management</h1>
                    <p class="mb-0 opacity-75">Set your working hours and manage appointment time slots</p>
                </div>
                <div class="col-md-4 text-end">
                    <i class="fas fa-calendar-week" style="font-size: 4rem; opacity: .3;"></i>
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

        <!-- Add Availability -->
        <div class="content-card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3><i class="fas fa-plus me-2"></i>Add New Availability</h3>
            </div>
            <div class="quick-add-form">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <input type="hidden" name="action" value="add_availability">

                    <div class="row g-3">
                        <div class="col-md-3">
                            <label for="available_day" class="form-label">Day of Week</label>
                            <select class="form-select" id="available_day" name="available_day" required>
                                <option value="">Select Day</option>
                                <?php foreach ($days_of_week as $day): ?>
                                <?php
                                        $normalizedDay = strtolower($day);
                                        $alreadyConfigured = isset($configuredDayMap[$normalizedDay]);
                                        $isSelected = strcasecmp($selectedAddDay, $day) === 0;
                                        $label = $day;
                                        
                                    ?>
                                    <option value="<?php echo htmlspecialchars($day, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isSelected ? ' selected' : ''; ?>>
                                        <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            
                                
                        </div>
                        <div class="col-md-2">
                            <label for="start_time" class="form-label">Start Time</label>
                            <input type="time" class="form-control" id="start_time" name="start_time" required>
                        </div>
                        <div class="col-md-2">
                            <label for="end_time" class="form-label">End Time</label>
                            <input type="time" class="form-control" id="end_time" name="end_time" required>
                            <small class="text-muted">Use 12:00 PM for noon, 12:00 AM for midnight</small>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">&nbsp;</label>
                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-plus me-1"></i>Add
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Current Availability -->
        <div class="content-card">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3><i class="fas fa-calendar-week me-2"></i>Current Weekly Schedule</h3>
            </div>

            <?php if (empty($availabilities)): ?>
                <div class="no-availability">
                    <i class="fas fa-calendar-times" style="font-size: 4rem; color: #ccc;"></i>
                    <h4 class="mt-3 text-muted">No availability set</h4>
                    <p class="text-muted">Add your working hours above to start receiving appointment bookings.</p>
                </div>
            <?php else: ?>
                <div class="row ">
                    <?php foreach ($availabilities as $availability): ?>
                        <div class="col-lg-6 col-xl-4 mb-3">
                            <div class="availability-card">
                                <div class="day-header d-flex justify-content-between align-items-center">
                                    <span><i class="fas fa-calendar-day me-2"></i><?php echo htmlspecialchars($availability['available_day']); ?></span>
                                  
                                </div>
                                <div class="mb-3">
                                    <strong>Working Hours:</strong><br>
                                    <i class="fas fa-clock me-1"></i>
                                    <?php echo date('g:i A', strtotime($availability['start_time'])); ?> -
                                    <?php echo date('g:i A', strtotime($availability['end_time'])); ?>
                                </div>

                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-accent btn-sm"
                                        data-bs-toggle="modal" data-bs-target="#editModal"
                                        data-id="<?php echo (int)$availability['id']; ?>"
                                        data-day="<?php echo htmlspecialchars($availability['available_day']); ?>"
                                        data-start="<?php echo his_to_hi($availability['start_time']); ?>"
                                        data-end="<?php echo his_to_hi($availability['end_time']); ?>">
                                        <i class="fas fa-edit me-1"></i>Edit
                                    </button>

                                    <form method="POST" class="d-inline"
                                          onsubmit="return confirm('Delete this availability? This may affect future bookings.')">
                                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                        <input type="hidden" name="action" value="delete_availability">
                                        <input type="hidden" name="availability_id" value="<?php echo (int)$availability['id']; ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm">
                                            <i class="fas fa-trash me-1"></i>Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="content-card"> <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-end gap-3 mb-4">
                <h3 class="mb-0"><i class="fas fa-calendar-day me-2"></i>Daily Time Slot Grid</h3>
                <form method="get" class="row g-2 align-items-end">
                    <?php if (isset($_GET['page'])): ?>
                        <input type="hidden" name="page" value="<?php echo htmlspecialchars($_GET['page']); ?>">
                    <?php endif; ?>
                    <div class="col-md-auto">
                        <label class="form-label">Doctor ID</label>
                        <input class="form-control" type="number" name="doctor_id" value="<?php echo htmlspecialchars($doctorId ?? ''); ?>" min="1" required style="min-width: 120px;">
                    </div>
                    <div class="col-md-auto">
                        <label class="form-label">Date</label>
                        <input class="form-control" type="date" name="date" value="<?php echo htmlspecialchars($chosenDate); ?>" required>
                    </div>
                    <div class="col-md-auto">
                        <label class="form-label">&nbsp;</label>
                        <div class="d-grid">
                            <button class="btn btn-dark" type="submit">View</button>
                        </div>
                    </div>
                </form>
            </div>
           
        </form>
    </div> 
    <div class="card-body">
        <?php if (!$doctorId): ?>
            <p class="text-muted mb-0">Enter a Doctor ID above to view the time slot grid.</p>
        <?php else: ?>
            <?php if (empty($slots)): ?>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>No working hours are configured for <?php echo htmlspecialchars($selectedDayName); ?>.
                </div>
            <?php else: ?>
                <div class="table-responsive mb-3">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:150px">Time</th>
                                <th>Status</th>
                                <th>Patient</th>
                                <th style="width:180px">Actions</th>
                                <th style="width:180px">Manage</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($slots as $slot):
                                $label12h = date('g:i A', strtotime($slot));
                                $appt = $bookedByTime[$slot] ?? null;
                                $override = $slotOverrides[$slot] ?? null;
                                $rowClass = 'table-success';
                                $badge = '<span class="badge bg-success">Available</span>';
                                $notesCell = 'Available';
                                $patientCell = '-';
                                $actionsDisabled = false;
                                $actionLabel = 'Close Slot';
                                $actionState = 'closed';

                                if ($appt) {
                                    $status = strtolower($appt['status'] ?? '');
                                    $patientCell = htmlspecialchars($appt['patient_name'] ?? ('#' . $appt['patient_id']));
                                    if ($status === 'pending') {
                                        $rowClass = 'table-warning';
                                        $badge = '<span class="badge bg-warning text-dark">Pending</span>';
                                        $notesCell = 'Pending confirmation';
                                        // Allow doctors to close pending slots
                                        $actionsDisabled = false;
                                        $actionLabel = 'Close Slot';
                                        $actionState = 'closed';
                                        if ($override && !$override['is_available']) {
                                            $rowClass = 'table-secondary';
                                            $badge = '<span class="badge bg-secondary">Closed</span>';
                                            if ($notesCell === '' || $notesCell === 'Pending confirmation') {
                                                $notesCell = htmlspecialchars($override['note'] ?? 'Closed by doctor');
                                            }
                                            $actionLabel = 'Mark Available';
                                            $actionState = 'open';
                                        }
                                    } elseif ($status === 'confirmed' || $status === 'completed') {
                                        $rowClass = 'table-danger';
                                        $label = htmlspecialchars(ucfirst($status));
                                        $badge = '<span class="badge bg-danger">' . $label . '</span>';
                                          $notesCell = $status === 'confirmed' ? 'Confirmed appointment' : 'Completed appointment';
                                         $actionsDisabled = true;
                                        $actionLabel = 'Slot Locked';
                                    } else {
                                        $rowClass = 'table-light';
                                        $badge = '<span class="badge bg-secondary">' . htmlspecialchars(ucfirst($status)) . '</span>';
                                        $actionsDisabled = false;
                                    }
                                    
                                } elseif ($override && !$override['is_available']) {
                                    $rowClass = 'table-secondary';
                                    $badge = '<span class="badge bg-secondary">Closed</span>';
                                    $notesCell = htmlspecialchars($override['note'] ?? 'Closed by doctor');
                                    $actionLabel = 'Mark Available';
                                    $actionState = 'open';
                                } elseif ($override && $override['is_available']) {
                                    $badge = '<span class="badge bg-success">Available</span>';
                                    $notesCell = htmlspecialchars($override['note'] ?? 'Available');
                                    $actionLabel = 'Close Slot';
                                    $actionState = 'closed';
                                }
                            ?>
                            <tr class="<?php echo $rowClass; ?>">
                                <td><strong><?php echo htmlspecialchars($label12h); ?></strong></td>
                                <td><?php echo $badge; ?></td>
                                <td><?php echo $patientCell; ?></td>
                                <td><?php echo htmlspecialchars($notesCell, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if ($actionsDisabled): ?>
                                        <span class="text-muted">Not editable</span>
                                    <?php else: ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                            <input type="hidden" name="action" value="set_slot_status">
                                            <input type="hidden" name="slot_date" value="<?php echo htmlspecialchars($chosenDate); ?>">
                                            <input type="hidden" name="slot_time" value="<?php echo htmlspecialchars($slot); ?>">
                                            <input type="hidden" name="slot_status" value="<?php echo htmlspecialchars($actionState); ?>">
                                            <button type="submit" class="btn btn-sm <?php echo $actionState === 'closed' ? 'btn-outline-danger' : 'btn-outline-success'; ?>">
                                                <i class="fas <?php echo $actionState === 'closed' ? 'fa-ban' : 'fa-check'; ?> me-1"></i><?php echo $actionLabel; ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h6 class="mt-3">Appointments for <?php echo htmlspecialchars(date('F j, Y', strtotime($chosenDate))); ?></h6>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Time</th>
                            <th>Patient</th>
                            <th>Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($appointmentsList)): ?>
                            <tr><td colspan="5" class="text-muted">No appointments.</td></tr>
                        <?php else: foreach ($appointmentsList as $a): ?>
                            <tr>
                                <td>#<?php echo (int)$a['id']; ?></td>
                                <td><?php echo htmlspecialchars(date('g:i a', strtotime($a['appointment_time']))); ?></td>
                                <td><?php echo htmlspecialchars($a['patient_name'] ?? ('#' . $a['patient_id'])); ?></td>
                                <td><?php echo htmlspecialchars($a['status'] ?? 'confirmed'); ?></td>
                                <td><?php echo htmlspecialchars($a['notes'] ?? ''); ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div></div>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal fade" id="editModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
        <div class="modal-header">
            <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Availability</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action" value="update_availability">
                <input type="hidden" name="availability_id" id="edit_availability_id">

                <div class="mb-3">
                    <label class="form-label">Day:</label>
                    <p class="fw-bold mb-0" id="edit_day"></p>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <label for="edit_start_time" class="form-label">Start Time</label>
                        <input type="time" class="form-control" id="edit_start_time" name="start_time" required>
                    </div>
                    <div class="col-md-6">
                        <label for="edit_end_time" class="form-label">End Time</label>
                        <input type="time" class="form-control" id="edit_end_time" name="end_time" required>
                        <small class="text-muted">Use 12:00 PM for noon, 12:00 AM for midnight</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-2"></i>Update
                </button>
            </div>
        </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.getElementById('editModal').addEventListener('show.bs.modal', function (event) {
    const button = event.relatedTarget;
    document.getElementById('edit_availability_id').value = button.getAttribute('data-id');
    document.getElementById('edit_day').textContent       = button.getAttribute('data-day');
    // Pre-fill inputs with HH:MM (24h) so the browser time picker displays correctly
    document.getElementById('edit_start_time').value      = button.getAttribute('data-start'); // HH:MM
    document.getElementById('edit_end_time').value        = button.getAttribute('data-end');   // HH:MM
});
</script>





</body>
</html>
