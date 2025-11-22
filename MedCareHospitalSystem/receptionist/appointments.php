<?php
require_once '../config/config.php';

// Check if user is logged in as receptionist
if (!isset($_SESSION['receptionist_id']) || ($_SESSION['user_type'] ?? '') !== 'receptionist') {
    $redirectParam = urlencode($_SERVER['REQUEST_URI'] ?? 'appointments.php');
    header('Location: login.php?redirect=' . $redirectParam);
    exit();
}
$receptionist_id = (int)$_SESSION['receptionist_id'];
$receptionist_name = $_SESSION['receptionist_name'] ?? 'Receptionist';
$success_message = '';
$errors = [];

function parseDateInput(?string $date): ?string {
    if ($date === null) {
        return null;
    }
    $date = trim($date);
    if ($date === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    return ($dt && $dt->format('Y-m-d') === $date) ? $date : null;
}

function buildTimeSlots(string $start, string $end, int $stepMinutes = 30): array {
    $slots = [];
    $startDt = DateTime::createFromFormat('H:i', $start);
    $endDt = DateTime::createFromFormat('H:i', $end);
    if (!$startDt || !$endDt) {
        return $slots;
    }
    $cursor = clone $startDt;
    while ($cursor <= $endDt) {
        $slots[] = $cursor->format('H:i');
        $cursor->modify('+' . (int)$stepMinutes . ' minutes');
    }
    return $slots;
}

function timeToHi(string $value): string {
    $value = trim($value);
    if ($value === '') {
        return $value;
    }
    $dt = DateTime::createFromFormat('H:i:s', $value);
    if ($dt) {
        return $dt->format('H:i');
    }
    $dt = DateTime::createFromFormat('H:i', $value);
    return $dt ? $dt->format('H:i') : $value;
}
$availableDayLookup = [];
$availableDayNames = [];
try {
    $dayStmt = $pdo->query("SELECT id, day_name FROM availableday ORDER BY sort_order");
    while ($row = $dayStmt->fetch(PDO::FETCH_ASSOC)) {
        $dayName = trim((string)($row['day_name'] ?? ''));
        if ($dayName === '') {
            continue;
        }
        $availableDayNames[] = $dayName;
        $availableDayLookup[strtolower($dayName)] = (int)$row['id'];
    }
} catch (PDOException $e) {
    $availableDayLookup = [];
    $availableDayNames = [];
}

if (empty($availableDayNames)) {
    $fallbackDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
    foreach ($fallbackDays as $index => $dayName) {
        $availableDayNames[] = $dayName;
        $availableDayLookup[strtolower($dayName)] = $index + 1;
    }
}

function resolveAvailableDayId(array $lookup, string $dayName): ?int {
    $key = strtolower(trim($dayName));
    return $lookup[$key] ?? null;
}
/* ---------------------------------------
   Actions: Confirm / Reject appointment
---------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $appointment_id = (int)($_POST['appointment_id'] ?? 0);

        if (in_array($action, ['confirm', 'reject'], true)) {
            if ($appointment_id > 0) {
                try {
                     try {
                        $result = processReceptionistAppointmentAction($pdo, $appointment_id, $receptionist_id, $action);
                        if ($result['success']) {
                            $success_message = $result['status'] === 'Confirmed'
                                ? 'Appointment confirmed.'
                                : 'Appointment rejected.';
                        } else {
                            $errors[] = $result['message'] ?? 'Unable to update the appointment. Please try again.';
                        }
                    } catch (InvalidArgumentException $e) {
                        $errors[] = $e->getMessage();
                    }
                } catch (PDOException $e) {
                    $errors[] = 'Database error occurred. Please try again.';
                }
            } else {
                $errors[] = 'Invalid appointment ID.';
            }
        } else {
            $errors[] = 'Invalid action.';
        }
    }
}

/* ---------------------------------------
   Load Appointments (all, newest first)
---------------------------------------- */
try {
    $stmt = $pdo->prepare("
        SELECT 
            a.id, a.appointment_date, a.appointment_time, a.status, a.created_at, a.notes,
            a.handled_at, r.name AS handled_by_name,
            p.name AS patient_name, p.email AS patient_email, p.phone AS patient_phone,
             d.id AS doctor_id, d.name AS doctor_name,
            dept.id AS department_id, COALESCE(dept.name, 'Not specified') AS department_name,
            COALESCE(spec.name, 'Not specified') AS specialization
        FROM appointments a
        JOIN patients  p ON a.patient_id = p.id
        JOIN doctors   d ON a.doctor_id  = d.id
        LEFT JOIN departments dept ON d.department_id = dept.id
        LEFT JOIN specializations spec ON d.specialization_id = spec.id
        LEFT JOIN receptionists r ON a.handled_by_receptionist_id = r.id
        ORDER BY a.created_at DESC
    ");
    $stmt->execute();
    $all_appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $all_appointments = [];
    $errors[] = 'Failed to load appointments.';
}

/* ---------------------------------------
   Today’s Confirmed Appointments
---------------------------------------- */
try {
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("
        SELECT 
            a.id, a.appointment_date, a.appointment_time,
            p.name AS patient_name,
             d.name AS doctor_name,
            COALESCE(spec.name, 'Not specified') AS specialization
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN doctors  d ON a.doctor_id  = d.id
        LEFT JOIN specializations spec ON d.specialization_id = spec.id
        WHERE a.status = 'Confirmed' AND a.appointment_date = ?
        ORDER BY a.appointment_time ASC
    ");
    $stmt->execute([$today]);
    $today_appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $today_appointments = [];
}

/* ---------------------------------------
   Read-only Doctor Availability Directory
   + Departments list for filtering
---------------------------------------- */
try {
    $dps = $pdo->query("SELECT id, name FROM departments ORDER BY name ASC");
    $departments = $dps->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $departments = [];
}

try {
    $stmt = $pdo->prepare("SELECT
            d.id AS doctor_id,
            d.name AS doctor_name,
            d.department_id,
            dept.name AS department_name,
           COALESCE(spec.name, 'Not specified') AS specialization,
            ad.day_name AS day,
            da.start_time,
            da.end_time
        FROM doctors d
        LEFT JOIN departments dept ON d.department_id = dept.id
        LEFT JOIN specializations spec ON d.specialization_id = spec.id
        LEFT JOIN doctor_availability da
               ON d.id = da.doctor_id AND da.is_active = 1
                LEFT JOIN availableday ad ON da.available_day_id = ad.id
        ORDER BY d.name,
                 ad.sort_order,
                 da.start_time
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $doctors_dir = [];
    foreach ($rows as $row) {
        $did = (int)$row['doctor_id'];
        if (!isset($doctors_dir[$did])) {
            $doctors_dir[$did] = [
                'id' => $did,
                'name' => $row['doctor_name'],
                'specialization' => $row['specialization'],
                'department_id' => $row['department_id'],
                'department_name' => $row['department_name'],
                'slots' => []
            ];
        }
        if (!empty($row['day'])) {
            $doctors_dir[$did]['slots'][] = [
                'day'  => $row['day'],
                'from' => $row['start_time'],
                'to'   => $row['end_time']
            ];
        }
    }
} catch (PDOException $e) {
    $doctors_dir = [];
}
$doctor_options = [];
try {
    $stmt = $pdo->query("SELECT id, name FROM doctors ORDER BY name ASC");
    $doctor_options = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $doctor_options = [];
}

$slot_date = parseDateInput($_GET['slot_date'] ?? '') ?? date('Y-m-d');
$slot_doctor_id = (int)($_GET['slot_doctor_id'] ?? 0);
if ($slot_doctor_id <= 0 && !empty($doctor_options)) {
    $slot_doctor_id = (int)$doctor_options[0]['id'];
}

$slot_summary = [
    'doctor_id' => $slot_doctor_id,
    'doctor_name' => '',
    'date' => $slot_date,
    'day_name' => date('l', strtotime($slot_date)),
    'rows' => [],
    'has_window' => false
];

if ($slot_doctor_id > 0) {
    $doctorName = null;
    foreach ($doctor_options as $opt) {
        if ((int)$opt['id'] === $slot_doctor_id) {
            $doctorName = $opt['name'];
            break;
        }
    }
    if ($doctorName === null) {
        try {
            $stmt = $pdo->prepare("SELECT name FROM doctors WHERE id = ?");
            $stmt->execute([$slot_doctor_id]);
            $doctorName = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $doctorName = null;
        }
    }
    $slot_summary['doctor_name'] = $doctorName ? $doctorName : 'Doctor #' . $slot_doctor_id;

    $availabilityWindow = null;
     $dayIdForWindow = resolveAvailableDayId($availableDayLookup, $slot_summary['day_name']);
    if ($dayIdForWindow !== null) {
        try {
            $stmt = $pdo->prepare("SELECT start_time, end_time FROM doctor_availability WHERE doctor_id = ? AND available_day_id = ?");
            $stmt->execute([$slot_doctor_id, $dayIdForWindow]);
            $availabilityWindow = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $availabilityWindow = null;
        }
    }

    $appointmentsMap = [];
    try {
        $stmt = $pdo->prepare("
            SELECT a.appointment_time, a.status, a.notes, p.name AS patient_name
              FROM appointments a
              JOIN patients p ON p.id = a.patient_id
             WHERE a.doctor_id = ? AND a.appointment_date = ?
             AND LOWER(a.status) IN ('pending','confirmed','completed')
          ORDER BY a.appointment_time ASC
        ");
        $stmt->execute([$slot_doctor_id, $slot_date]);
        $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($appointments as $appt) {
            $hm = date('H:i', strtotime($appt['appointment_time']));
            $appointmentsMap[$hm] = $appt;
        }
    } catch (PDOException $e) {
        $appointmentsMap = [];
    }

    $overridesMap = [];
    try {
        $stmt = $pdo->prepare("SELECT slot_time, is_available, note FROM doctor_slot_overrides WHERE doctor_id = ? AND slot_date = ?");
        $stmt->execute([$slot_doctor_id, $slot_date]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $overridesMap[date('H:i', strtotime($row['slot_time']))] = $row;
        }
    } catch (PDOException $e) {
        $overridesMap = [];
    }

    $slotTimes = [];
    if ($availabilityWindow) {
        $slot_summary['has_window'] = true;
        $slotTimes = buildTimeSlots(timeToHi($availabilityWindow['start_time']), timeToHi($availabilityWindow['end_time']));
    }

    $timeSet = [];
    foreach ($slotTimes as $hm) {
        $timeSet[$hm] = true;
    }
    foreach (array_keys($appointmentsMap) as $hm) {
        $timeSet[$hm] = true;
    }
    foreach (array_keys($overridesMap) as $hm) {
        $timeSet[$hm] = true;
    }

    if (!empty($timeSet)) {
        $slotTimes = array_keys($timeSet);
        sort($slotTimes);
    }

    foreach ($slotTimes as $hm) {
        $label = date('g:i A', strtotime($hm));
        $state = 'available';
        $statusLabel = 'Available';
        $patient = '';
        $note = 'Available';

        $appt = $appointmentsMap[$hm] ?? null;
        $override = $overridesMap[$hm] ?? null;

        if ($appt) {
            $status = strtolower($appt['status'] ?? '');
            $patient = $appt['patient_name'] ?? '';
           
            if ($status === 'pending') {
               if ($override && !(bool)$override['is_available']) {
                    $state = 'closed';
                    $statusLabel = 'Closed';
                    $note = trim((string)($override['note'] ?? 'Closed by doctor'));
                } else {
                    $state = 'pending';
                    $statusLabel = 'Pending';
                    $note = 'Pending confirmation';
                }
            } elseif ($status === 'confirmed' || $status === 'completed') {
                $state = 'booked';
                $statusLabel = ucfirst($status);
                $note = $status === 'confirmed' ? 'Confirmed appointment' : 'Completed appointment';
            } else {
                $state = 'other';
                $statusLabel = ucfirst($status);
            }
        } elseif ($override) {
            if (!(bool)$override['is_available']) {
                $state = 'closed';
                $statusLabel = 'Closed';
                $note = trim((string)($override['note'] ?? 'Closed by doctor'));
            } else {
                $state = 'available';
                $statusLabel = 'Available';
                $note = trim((string)($override['note'] ?? 'Available'));
            }
        }

        $slot_summary['rows'][] = [
            'time' => $hm,
            'label' => $label,
            'state' => $state,
            'status_label' => $statusLabel,
            'patient' => $patient,
            'note' => $note
        ];
    }
}

$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Appointments - <?php echo APP_NAME; ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
<style>
html{scroll-behavior:smooth;}
:root {--primary:#42A5F5;--primary-dark:#1976D2;--secondary:#81C784;--accent:#FFB74D;--bg:#E5E7EB;--text:#212121;--muted:#6b7280;--card-shadow:0 6px 24px rgba(0,0,0,.06);
}
body{background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,'Helvetica Neue',Arial}
.navbar{background:linear-gradient(135deg,#42A5F5,#1976D2)!important;box-shadow:0 2px 10px rgba(0,0,0,.1)}
.navbar-brand{font-weight:700;font-size:1.5rem;color:#fff!important}
.navbar-nav .nav-link{color:#fff!important;font-weight:500;margin:0 10px;transition:.3s}
.navbar-nav .nav-link:hover{color:#81C784!important} 10px;transition:.3s}
.navbar-nav .nav-link:hover{color:var(--secondary-color)!important}
.page-title{font-weight:800;color:var(--primary);margin:1rem 0 1.25rem}
.card{border:none;border-radius:16px;box-shadow:0 6px 24px rgba(0,0,0,.06)}
.card-header{border-radius:16px 16px 0 0 !important;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff}
.sticky-sub{position:sticky;top:0;z-index:2;background:#fff;border-bottom:1px solid #f1f5f9}
.status-badge{padding:.35rem .6rem;border-radius:999px;font-size:.8rem;font-weight:700;display:inline-flex;align-items:center;gap:.35rem}
.status-pending{background:#fff3cd;color:#7a5d00}
.status-confirmed{background:#e8f5e9;color:#1b5e20}
.status-rejected{background:#fdecec;color:#b91c1c}
.btn-action{display:inline-flex;align-items:center;gap:.4rem;border-radius:999px;font-weight:600;padding:.45rem 1.15rem;border:none;
  box-shadow:0 8px 18px rgba(15,23,42,.12);transition:transform .18s ease,box-shadow .18s ease,filter .18s ease;color:#fff}
.btn-action i{font-size:.9rem}
.btn-action:focus-visible{outline:3px solid rgba(66,165,245,.35);outline-offset:3px}
.btn-action.btn-sm{padding:.4rem 1rem;font-size:.9rem}
.btn-confirm{background:linear-gradient(135deg,#2e7d32,#43a047);color:#fff}
.btn-confirm:hover{transform:translateY(-1px);box-shadow:0 12px 22px rgba(46,125,50,.25);filter:brightness(1.02)}
.btn-confirm:active{transform:translateY(0);box-shadow:0 6px 12px rgba(46,125,50,.2)}
.btn-reject{background:linear-gradient(135deg,#d32f2f,#ef5350);color:#fff}
.btn-reject:hover{transform:translateY(-1px);box-shadow:0 12px 22px rgba(211,47,47,.25);filter:brightness(1.02)}
.btn-reject:active{transform:translateY(0);box-shadow:0 6px 12px rgba(211,47,47,.2)}
.btn-view {
  background-color: green;
  color: white;
}
.btn-view:hover {
  color: black;
}
.table-scroll{max-height:520px;overflow-y:auto}
.table-scroll table{margin-bottom:0}
.table-scroll thead th{position:sticky;top:0;background:#fff;z-index:1}
.table thead th{font-weight:700;border-bottom:1px solid #eef2f7}
.table tbody td{vertical-align:middle}
.small-muted{color:var(--muted);font-size:.85rem}
.slot-table{width:100%;table-layout:fixed}
.slot-table th:nth-child(1),.slot-table td:nth-child(1){width:22%}
.slot-table th:nth-child(2),.slot-table td:nth-child(2){width:18%}
.slot-table th:nth-child(3),.slot-table td:nth-child(3){width:25%}
.slot-table th:nth-child(4),.slot-table td:nth-child(4){width:35%;white-space:normal}
.slot-chip{display:inline-block;background:var(--chip);border-radius:12px;padding:.35rem .6rem;margin:.15rem 0;font-size:.82rem}
.day-badge{display:inline-block;background:#eef2ff;color:#3730a3;border-radius:999px;padding:.25rem .55rem;margin-right:.35rem;font-weight:700;font-size:.75rem}
.search-wrap{display:flex;gap:.75rem;flex-wrap:wrap}
.search-wrap .form-control,.search-wrap .form-select{border-radius:999px;padding:.6rem 1rem}
.doctor-card{border:1px solid #eef2f7;border-radius:14px;padding:1rem 1.2rem;margin-bottom:1rem;transition:.2s}
.doctor-card:hover{box-shadow:0 8px 24px rgba(0,0,0,.06);transform:translateY(-1px)}
.doctor-name{font-weight:700;color:#0f172a}
.specialization{color:var(--green);font-weight:600}
.dept-pill{display:inline-block;background:#e0f2f1;color:#00695c;border-radius:999px;padding:.2rem .6rem;font-size:.72rem;font-weight:700;margin-left:.4rem}

/* highlight animation when jumping to section */
@keyframes flashBorder {
  0% { box-shadow:0 0 0 0 rgba(66,165,245,.9); }
  100% { box-shadow:0 0 0 12px rgba(66,165,245,0); }
}
.anchor-flash { animation: flashBorder 1.2s ease-out 2; }
</style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="dashboard.php"><i class="fas fa-hospital-alt me-2"></i><?php echo APP_NAME; ?></a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <ul class="navbar-nav me-auto">
        <li class="nav-item"><a class="nav-link active" href="dashboard.php"><i class="fas fa-tachometer-alt me-1"></i>Dashboard</a></li>
        <li class="nav-item"><a class="nav-link" href="appointments.php"><i class="fas fa-calendar-check me-1"></i>Appointments</a></li>
        <li class="nav-item"><a class="nav-link" href="patients.php"><i class="fas fa-users me-1"></i>Patients</a></li>
        <li class="nav-item"><a class="nav-link" href="profile.php"><i class="fas fa-user me-1"></i>Profile</a></li>
      </ul>
      <ul class="navbar-nav">
        <li class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown">
            <i class="fas fa-user-circle me-1"></i><?php echo htmlspecialchars($receptionist_name); ?>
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

<div class="container mt-3">
  <h1 class="page-title"><i class="fas fa-calendar-check me-2"></i>Appointment Management</h1>

  <?php if ($success_message): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle me-2"></i><?php echo $success_message; ?></div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
      <i class="fas fa-exclamation-triangle me-2"></i>
      <ul class="mb-0"><?php foreach ($errors as $e) echo '<li>'.htmlspecialchars($e).'</li>'; ?></ul>
    </div>
  <?php endif; ?>

  <div class="row">
    <!-- Appointment Requests -->
    <div class="col-lg-8 mb-4">
      <div class="card">
        <div class="card-header">
          <h5 class="mb-0"><i class="fas fa-inbox me-2"></i>Appointment Requests (<?php echo count($all_appointments); ?>)</h5>
        </div>

        <div class="sticky-sub p-3">
          <div class="row g-2 align-items-center">
            <div class="col-md-6">
              <select id="apptDeptFilter" class="form-select">
                <option value="">All departments</option>
                <?php foreach ($departments as $dep): ?>
                  <option value="<?php echo (int)$dep['id']; ?>"><?php echo htmlspecialchars($dep['name']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
           <div class="col-md-6">
              <select id="statusFilter" class="form-select">
                <option value="">All statuses</option>
                <option value="pending">Pending</option>
                <option value="confirmed">Confirmed</option>
                <option value="rejected">Rejected</option>
              </select>
            </div>
           </div>
          <div class="small-muted mt-2 d-flex align-items-center gap-2">
            <i class="fa-regular fa-lightbulb"></i>
             <span>Filter by department or status to narrow down appointment requests.</span>
          </div>
        </div>

        <div class="card-body">
          <?php if (empty($all_appointments)): ?>
            <div class="text-center py-5 small-muted">
              <i class="fas fa-calendar-check fa-3x mb-3 opacity-50"></i>
              <div>No appointment requests found.</div>
            </div>
          <?php else: ?>
            <div class="table-responsive table-scroll">
              <table class="table" id="appointmentsTable">
                <thead>
                  <tr>
                    <th>Patient</th>
                    <th>Doctor</th>
                    <th>Date &amp; Time</th>
                    <th>Reason</th>
                    <th>Requested</th>
                    <th>Status / Actions</th>
                  </tr>
                </thead>
                <tbody>
                <?php foreach ($all_appointments as $a): ?>
                   <tr data-status="<?php echo strtolower($a['status']); ?>"
                
                      data-dept-id="<?php echo (int)$a['department_id']; ?>">
                    <td>
                      <strong><?php echo htmlspecialchars($a['patient_name']); ?></strong><br>
                      <span class="small-muted"><i class="fas fa-envelope me-1"></i><?php echo htmlspecialchars($a['patient_email']); ?> · <i class="fas fa-phone me-1"></i><?php echo htmlspecialchars($a['patient_phone']); ?></span>
                    </td>
                    <td>
                      <strong><?php echo htmlspecialchars($a['doctor_name']); ?></strong><br>
                      <span class="small-muted">
                        <?php echo htmlspecialchars($a['specialization']); ?>
                        <?php if (!empty($a['department_name'])): ?>
                          · <?php echo htmlspecialchars($a['department_name']); ?>
                        <?php endif; ?>
                      </span>
                    </td>
                    <td>
                      <strong><?php echo date('M d, Y', strtotime($a['appointment_date'])); ?></strong><br>
                      <span class="small-muted"><?php echo date('h:i A', strtotime($a['appointment_time'])); ?></span>
                    </td>
                    <?php
                        $patientReason = trim((string)($a['notes'] ?? ''));
                        if ($patientReason !== '') {
                            $parts = array_filter(array_map('trim', explode('|', $patientReason)), 'strlen');
                            if (!empty($parts)) {
                                $patientReason = reset($parts);
                            }
                        }
                      ?>
                      <td><?php echo $patientReason !== '' ? '<span class="small-muted">'.htmlspecialchars($patientReason).'</span>' : '<span class="small-muted">—</span>'; ?></td>
                    <td class="small-muted"><?php echo date('M d, h:i A', strtotime($a['created_at'])); ?></td>
                    <td>
                      <?php $st = strtolower($a['status']); ?>
                      <?php if ($st === 'pending'): ?>
                        <div class="d-flex gap-2">
                          <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="appointment_id" value="<?php echo $a['id']; ?>">
                            <input type="hidden" name="action" value="confirm">
                            <button class="btn btn-confirm btn-sm" onclick="return confirm('Confirm this appointment?')"><i class="fas fa-check me-1"></i>Confirm</button>
                          </form>
                          <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="appointment_id" value="<?php echo $a['id']; ?>">
                            <input type="hidden" name="action" value="reject">
                            <button class="btn btn-reject btn-sm" onclick="return confirm('Reject this appointment?')"><i class="fas fa-times me-1"></i>Reject</button>
                          </form>
                        </div>
                      <?php elseif ($st === 'confirmed'): ?>
                        <span class="status-badge status-confirmed"><i class="fa-solid fa-circle-check"></i> Confirmed</span>
                      <?php elseif ($st === 'rejected'): ?>
                        <span class="status-badge status-rejected"><i class="fa-solid fa-circle-xmark"></i> Rejected</span>
                      <?php else: ?>
                        <span class="status-badge" style="background:#f1f5f9;color:#111827"><?php echo htmlspecialchars($a['status']); ?></span>
                      <?php endif; ?>
                      <?php if (in_array($st, ['confirmed', 'rejected'], true) && !empty($a['handled_by_name']) && !empty($a['handled_at'])): ?>
                        <div class="small-muted mt-1">
                          <i class="fas fa-user-check me-1"></i><?php echo htmlspecialchars($a['handled_by_name']); ?>
                          <span class="ms-1">on <?php echo date('M d, Y h:i A', strtotime($a['handled_at'])); ?></span>
                        </div>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Today's Confirmed -->
    <div class="col-lg-4 mb-4">
      <div class="card">
        <div class="card-header"><h5 class="mb-0"><i class="fas fa-calendar-day me-2"></i>Today’s Appointments</h5></div>
        <div class="card-body">
          <?php if (empty($today_appointments)): ?>
            <div class="text-center py-4 small-muted">
              <i class="fas fa-calendar-day fa-2x mb-2 opacity-50"></i>
              <div>No confirmed appointments for today.</div>
            </div>
          <?php else: ?>
            <?php foreach ($today_appointments as $t): ?>
              <div class="d-flex justify-content-between align-items-center mb-3 p-2 bg-light rounded">
                <div>
                  <strong class="d-block"><?php echo htmlspecialchars($t['patient_name']); ?></strong>
                  <span class="small-muted"><?php echo htmlspecialchars($t['doctor_name']); ?> · <?php echo date('h:i A', strtotime($t['appointment_time'])); ?></span>
                </div>
                <span class="status-badge status-confirmed">Confirmed</span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Doctor Availability (anchor target) -->
 <div class="card mb-5" id="doctor-slot-view">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <h5 class="mb-0"><i class="fas fa-clock me-2"></i>Daily Slot Status</h5>
      <form method="get" class="d-flex flex-wrap align-items-end gap-2">
        <div>
          <label class="form-label small text-uppercase text-white mb-1">Doctor</label>
          <select class="form-select form-select-sm" name="slot_doctor_id">
            <?php foreach ($doctor_options as $opt): ?>
              <option value="<?php echo (int)$opt['id']; ?>" <?php echo ((int)$opt['id'] === $slot_summary['doctor_id']) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($opt['name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label small text-uppercase text-white mb-1">Date</label>
          <input type="date" class="form-control form-control-sm" name="slot_date" value="<?php echo htmlspecialchars($slot_summary['date']); ?>">
        </div>
        <div>
          <button type="submit" class="btn btn-outline-light btn-sm btn-view">View</button>
        </div>
      </form>
    </div>
    <div class="card-body">
      <?php if ($slot_summary['doctor_id'] <= 0): ?>
        <p class="small-muted mb-0">Select a doctor to view slot information.</p>
      <?php else: ?>
        <div class="d-flex justify-content-between flex-wrap align-items-center mb-3">
          <div>
            <h6 class="mb-1">Doctor: <?php echo htmlspecialchars($slot_summary['doctor_name']); ?></h6>
            <div class="small-muted">Schedule for <?php echo htmlspecialchars($slot_summary['day_name']); ?>, <?php echo htmlspecialchars(date('F j, Y', strtotime($slot_summary['date']))); ?></div>
          </div>
          <?php if ($slot_summary['has_window']): ?>
            <span class="badge bg-success-subtle text-success">Working day</span>
          <?php else: ?>
            <span class="badge bg-secondary">No regular hours</span>
          <?php endif; ?>
        </div>

        <?php if (empty($slot_summary['rows'])): ?>
          <div class="text-center py-4 small-muted">
            <i class="fas fa-calendar-day fa-2x mb-2 opacity-50"></i>
            <div>No slot information found for the selected date.</div>
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-sm align-middle slot-table">
              <thead>
                <tr>
                  <th>Time</th>
                  <th>Status</th>
                  <th>Patient</th>
                  <th>Notes</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($slot_summary['rows'] as $row):
                    $badgeClass = match($row['state']) {
                      'booked' => 'bg-danger',
                      'pending' => 'bg-warning text-dark',
                      'closed' => 'bg-secondary',
                      default => 'bg-success'
                    };
                  $note = trim((string)($row['note'] ?? ''));
                  if ($note === '') {
                      $note = match($row['state']) {
                          'closed'   => 'Closed by doctor',
                          'pending'  => 'Pending confirmation',
                          'booked'   => 'Confirmed appointment',
                          default    => 'Available',
                        };
                  }
                  ?>
                  <tr>
                    <td><strong><?php echo htmlspecialchars($row['label']); ?></strong></td>
                    <td><span class="badge <?php echo $badgeClass; ?>"><?php echo htmlspecialchars($row['status_label']); ?></span></td>
                    <td><?php echo $row['patient'] ? htmlspecialchars($row['patient']) : '<span class="text-muted">-</span>'; ?></td>
                  <td><?php echo $note !== '' ? htmlspecialchars($note) : '<span class="text-muted">&mdash;</span>'; ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <div class="card mb-5" id="doctor-availability">
    <div class="card-header">
      <h5 class="mb-0"><i class="fas fa-user-md me-2"></i>Doctor Availability Directory</h5>
    </div>
    <div class="p-3 sticky-sub">
      <div class="search-wrap">
        
        <select id="deptFilter" class="form-select">
          <option value="">All departments</option>
          <?php foreach ($departments as $dep): ?>
            <option value="<?php echo (int)$dep['id']; ?>"><?php echo htmlspecialchars($dep['name']); ?></option>
          <?php endforeach; ?>
        </select>
        <select id="dayFilter" class="form-select">
          <option value="">Any day</option>
          <option>Monday</option><option>Tuesday</option><option>Wednesday</option>
          <option>Thursday</option><option>Friday</option><option>Saturday</option><option>Sunday</option>
        </select>
      </div>
    </div>
    <div class="card-body" id="doctorsList">
      <?php if (empty($doctors_dir)): ?>
        <div class="text-center py-5 small-muted">
          <i class="fas fa-user-md fa-3x mb-3 opacity-50"></i>
          <div>No doctor availability found.</div>
        </div>
      <?php else: ?>
        <div class="row" id="doctorCards">
          <?php foreach ($doctors_dir as $doc): ?>
            <div class="col-md-6 col-lg-4 doc-item"
                 data-name="<?php echo strtolower($doc['name']); ?>"
                 data-spec="<?php echo strtolower($doc['specialization']); ?>"
                 data-dept-id="<?php echo (int)$doc['department_id']; ?>"
                 data-dept-name="<?php echo strtolower((string)$doc['department_name']); ?>">
              <div class="doctor-card">
                <div class="d-flex justify-content-between align-items-start">
                  <div>
                    <div class="doctor-name"><?php echo htmlspecialchars($doc['name']); ?></div>
                    <div class="specialization">
                      <i class="fas fa-stethoscope me-1"></i><?php echo htmlspecialchars($doc['specialization']); ?>
                      <?php if (!empty($doc['department_name'])): ?>
                        <span class="dept-pill"><i class="fas fa-building me-1"></i><?php echo htmlspecialchars($doc['department_name']); ?></span>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                <div class="mt-2">
                  <?php if (empty($doc['slots'])): ?>
                    <span class="small-muted">No active availability set.</span>
                  <?php else: ?>
                    <?php 
                      $byDay = [];
                      foreach ($doc['slots'] as $s) { $byDay[$s['day']][] = $s; }
                      foreach ($byDay as $day => $slots) {
                        echo '<div class="mb-1 day-block" data-day="'.htmlspecialchars($day).'">';
                        echo '<span class="day-badge">'.htmlspecialchars($day).'</span> ';
                        $chips = [];
                        foreach ($slots as $s) {
                          $chips[] = '<span class="slot-chip">'.date('g:i A', strtotime($s["from"])) .' - '. date('g:i A', strtotime($s["to"])) .'</span>';
                        }
                        echo implode(' ', $chips);
                        echo '</div>';
                      }
                    ?>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
/* Appointments table filters */
(function(){
  const deptSel = document.getElementById('apptDeptFilter');
  const statusSel = document.getElementById('statusFilter');
  const rows = Array.from(document.querySelectorAll('#appointmentsTable tbody tr'));
  function apply(){
    const deptId = deptSel ? deptSel.value : '';
    
    const status = (statusSel && statusSel.value) ? statusSel.value.toLowerCase() : '';
    rows.forEach(tr=>{
      const rowDept = tr.getAttribute('data-dept-id') || '';
      const rowStatus = (tr.getAttribute('data-status') || '').toLowerCase();

      const okDept = !deptId || rowDept === deptId;
    
      const okStatus = !status || rowStatus === status;

      tr.style.display = (okDept && okStatus) ? '' : 'none';
    });
  }
  [deptSel, statusSel].forEach(el => {
    if (el) el.addEventListener('change', apply);
  });

  apply();
})();

/* Doctor directory filters */
(function(){
  const daySel = document.getElementById('dayFilter');
  const deptSel = document.getElementById('deptFilter');
  const cards = Array.from(document.querySelectorAll('#doctorCards .doc-item'));

  function matchesDay(card, wantedDay){
    if(!wantedDay) return true;
    const blocks = card.querySelectorAll('.day-block');
    for(const b of blocks){ if(b.dataset.day === wantedDay) return true; }
    return false;
  }
  function matchesDept(card, deptId){
    if(!deptId) return true;
    return (card.dataset.deptId || '') === String(deptId);
  }
  function apply(){
   const wantedDay  = daySel ? daySel.value : '';
    const wantedDept = deptSel ? deptSel.value : '';
    cards.forEach(c=>{
      const okDay  = matchesDay(c, wantedDay);
      const okDept = matchesDept(c, wantedDept);
      c.style.display = (okDay && okDept) ? '' : 'none';
    });
  }

  if(daySel) daySel.addEventListener('change', apply);
  if(deptSel) deptSel.addEventListener('change', apply);
  apply();
})();

/* If the page was opened with #doctor-availability, flash/highlight that section */
(function(){
  const id = 'doctor-availability';
  if (location.hash === '#'+id) {
    const el = document.getElementById(id);
    if (el) {
      // slight delay so browser scrolls first
      setTimeout(()=>{ el.classList.add('anchor-flash'); }, 120);
      // remove the effect after a bit
      setTimeout(()=>{ el.classList.remove('anchor-flash'); }, 2500);
    }
  }
})();
</script>
</body>
</html>
