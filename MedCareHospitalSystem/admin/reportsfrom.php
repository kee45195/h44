<?php
require_once '../config/config.php';

// Require admin login
if (!isset($_SESSION['admin_id']) || $_SESSION['user_type'] !== 'admin') {
    header('Location: ../login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
    exit();
}

$admin_id   = $_SESSION['admin_id'];
$report_type = $_GET['type'] ?? 'overview';
$raw_date_from = isset($_GET['date_from']) ? trim((string)$_GET['date_from']) : null;
$raw_date_to   = isset($_GET['date_to'])   ? trim((string)$_GET['date_to'])   : null;
if ($raw_date_from === '') {
    $raw_date_from = null;
}
if ($raw_date_to === '') {
    $raw_date_to = null;
}
$date_from   = $raw_date_from ?? date('Y-m-01');
$date_to     = $raw_date_to   ?? date('Y-m-d');
$explicit_date_filter = ($raw_date_from !== null || $raw_date_to !== null);
$department_filter = null;
if (isset($_GET['department_id']) && $_GET['department_id'] !== '' && ctype_digit((string)$_GET['department_id'])) {
    $department_filter = (int)$_GET['department_id'];
}
if (!function_exists('normalizeDepartmentKey')) {
    function normalizeDepartmentKey(?string $department_name): string {
        $clean = trim((string)($department_name ?? ''));
        if ($clean === '') {
            $clean = 'Unassigned';
        }
        return strtolower(preg_replace('/\s+/', ' ', $clean));
    }
}
$total_patients = $total_doctors = $total_appointments = $active_users = $inactive_users = 0;
$appointments_by_status = $appointments_by_doctor = $daily_appointments = $recent_feedback = [];
$feedback_stats = ['avg_rating'=>0,'total_feedback'=>0];
$daily_start = date('Y-m-d', strtotime('-6 days'));
$daily_end   = date('Y-m-d');
$appointment_outcome = [
    'requested'           => 0,
    'confirmed'           => 0,
    'cancelled_patient'   => 0,
    'cancelled_staff'     => 0,
    'cancelled_doctor'    => 0,
    'completed'           => 0,
    'rescheduled_patient' => 0,
    'rescheduled_doctor'  => 0,
];
$receptionist_totals = [];
$receptionist_daily  = [];
$receptionist_weekly = [];
$receptionist_registration_totals = [];
$receptionist_registration_daily  = [];
$offline_patients_by_receptionist = [];
$doctor_change_stats = [];
$user_modifications  = [];
$feedback_by_doctor   = [];
$feedback_by_department = [];
$feedback_detail_by_doctor = [];
$feedback_doctor_dataset = [];
$feedback_department_dataset = [];
$feedback_department_filter_options = [];
$department_list = [];
// Determine appointment column support to avoid SQL errors on older schemas
$appointment_column_map = [];
try {
    $columns_stmt = $pdo->query('SHOW COLUMNS FROM appointments');
    while ($column = $columns_stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($column['Field'])) {
            $appointment_column_map[strtolower($column['Field'])] = true;
        }
    }
} catch (PDOException $e) {
    $appointment_column_map = [];
}
try {
    $dept_stmt = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC');
    $department_list = $dept_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $department_list = [];
}


$has_created_at           = isset($appointment_column_map['created_at']);
$has_updated_at           = isset($appointment_column_map['updated_at']);
$has_rescheduled_role     = isset($appointment_column_map['rescheduled_by_role']);
$has_rescheduled_at       = isset($appointment_column_map['rescheduled_at']);
$has_rescheduled_id       = isset($appointment_column_map['rescheduled_by_id']);
$has_cancelled_role       = isset($appointment_column_map['cancelled_by_role']);
$has_cancelled_at         = isset($appointment_column_map['cancelled_at']);
$has_cancelled_id         = isset($appointment_column_map['cancelled_by_id']);
$has_handled_receptionist = isset($appointment_column_map['handled_by_receptionist_id']);
$has_handled_receptionist      = isset($appointment_column_map['handled_by_receptionist_id']);
$has_handled_status_snapshot   = isset($appointment_column_map['handled_status_snapshot']);
$requested_case_sql            = 'COUNT(*)';
$rescheduled_patient_case_sql  = 'SUM(0)';
$rescheduled_doctor_case_sql   = 'SUM(0)';
$reschedule_patient_conditions = [];
$reschedule_doctor_conditions  = [];



if ($has_rescheduled_role) {
    $reschedule_patient_conditions[] = "LOWER(rescheduled_by_role) = 'patient'";
    $reschedule_doctor_conditions[]  = "LOWER(rescheduled_by_role) = 'doctor'";

    if ($has_rescheduled_at) {
        $reschedule_patient_conditions[] = 'rescheduled_at IS NOT NULL';
        $reschedule_doctor_conditions[]  = 'rescheduled_at IS NOT NULL';
    }

    if ($has_rescheduled_id) {
    $reschedule_patient_conditions[] = 'rescheduled_by_id IS NOT NULL';
        $reschedule_doctor_conditions[]  = 'rescheduled_by_id IS NOT NULL';
    }
} elseif ($has_rescheduled_at) {
    $reschedule_patient_conditions[] = 'rescheduled_at IS NOT NULL';
} elseif ($has_updated_at && $has_created_at) {
    
    $reschedule_patient_conditions[] = 'updated_at > created_at';
}

if (!empty($reschedule_patient_conditions)) {
    $rescheduled_patient_case_sql = 'SUM(CASE WHEN ' . implode(' AND ', $reschedule_patient_conditions) . ' THEN 1 ELSE 0 END)';
}
if (!empty($reschedule_doctor_conditions)) {
    $rescheduled_doctor_case_sql = 'SUM(CASE WHEN ' . implode(' AND ', $reschedule_doctor_conditions) . ' THEN 1 ELSE 0 END)';
}
$cancelled_patient_case_sql = "SUM(CASE WHEN LOWER(status)='cancelled'";
if ($has_handled_receptionist) {
    $cancelled_patient_case_sql .= " AND handled_by_receptionist_id IS NULL";
}
$cancelled_patient_case_sql .= ' THEN 1 ELSE 0 END)';
$staffCancellationConditions = [];
$cancelled_doctor_case_sql = 'SUM(0)';
$handled_status_case_sql   = $has_handled_status_snapshot
    ? "LOWER(COALESCE(a.handled_status_snapshot, a.status))"
    : "LOWER(a.status)";

if ($has_cancelled_role) {
    $patientConditions = [
        "LOWER(status)='cancelled'",
        "LOWER(cancelled_by_role) = 'patient'",
    ];
    $staffConditions = [
        "LOWER(status)='cancelled'",
        "LOWER(cancelled_by_role) = 'receptionist'",
    ];
    $doctorConditions = [
        "LOWER(status)='cancelled'",
        "LOWER(cancelled_by_role) = 'doctor'",
    ];
    if ($has_cancelled_at) {
        $patientConditions[] = 'cancelled_at IS NOT NULL';
        $staffConditions[]   = 'cancelled_at IS NOT NULL';
        $doctorConditions[]  = 'cancelled_at IS NOT NULL';
    }
    if ($has_cancelled_id) {
        $patientConditions[] = 'cancelled_by_id IS NOT NULL';
        $staffConditions[]   = 'cancelled_by_id IS NOT NULL';
        $doctorConditions[]  = 'cancelled_by_id IS NOT NULL';
    }
    $cancelled_patient_case_sql = 'SUM(CASE WHEN ' . implode(' AND ', $patientConditions) . ' THEN 1 ELSE 0 END)';
    $staffCancellationConditions[] = '(' . implode(' AND ', $staffConditions) . ')';
    $cancelled_doctor_case_sql  = 'SUM(CASE WHEN ' . implode(' AND ', $doctorConditions)  . ' THEN 1 ELSE 0 END)';
} elseif ($has_cancelled_at) {
    $cancelled_patient_case_sql = "SUM(CASE WHEN LOWER(status)='cancelled' AND cancelled_at IS NOT NULL THEN 1 ELSE 0 END)";
}

if (!$has_cancelled_role && $has_handled_receptionist) {
     $staffCancellationConditions[] = "(LOWER(status)='cancelled' AND handled_by_receptionist_id IS NOT NULL)";
}
$receptionistRejection = ["LOWER(status)='rejected'"];
if ($has_handled_receptionist) {
    $receptionistRejection[] = 'handled_by_receptionist_id IS NOT NULL';
}
if ($has_handled_status_snapshot) {
    $receptionistRejection[] = "LOWER(COALESCE(handled_status_snapshot, status))='rejected'";
}
$staffCancellationConditions[] = '(' . implode(' AND ', $receptionistRejection) . ')';

$cancelled_staff_case_sql = empty($staffCancellationConditions)
    ? 'SUM(0)'
    : 'SUM(CASE WHEN ' . implode(' OR ', $staffCancellationConditions) . ' THEN 1 ELSE 0 END)';
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients"); $stmt->execute(); $total_patients = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM doctors");  $stmt->execute(); $total_doctors  = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) BETWEEN ? AND ?");
    $stmt->execute([$date_from,$date_to]); $total_appointments = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status = 'active'");   $stmt->execute(); $active_users   = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status = 'inactive'"); $stmt->execute(); $inactive_users = (int)$stmt->fetchColumn();

    // status
    $stmt = $pdo->prepare("SELECT LOWER(status) status, COUNT(*) count
                           FROM appointments
                           WHERE DATE(appointment_date) BETWEEN ? AND ?
                           GROUP BY LOWER(status)");
    $stmt->execute([$date_from,$date_to]);
    $appointments_by_status = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // shared department filter for doctor-specific reports
    $department_condition = '';
    $department_params = [];
    if ($department_filter !== null) {
        $department_condition = ' AND d.department_id = ?';
        $department_params[] = $department_filter;
    }
    // by doctor
    $appt_sql = "SELECT d.id, d.name AS doctor_name,"
              . "       COALESCE(dep.name, 'Not specified') AS department_name,"
              . "       COALESCE(appt_counts.appointment_count, 0) AS appointment_count,"
              . "       COALESCE(feedback_stats.avg_rating, 0) AS avg_rating"
              . "  FROM doctors d"
              . "  LEFT JOIN departments dep ON d.department_id = dep.id"
              . "  LEFT JOIN ("
              . "        SELECT doctor_id, COUNT(*) AS appointment_count"
              . "          FROM appointments"
              . "         WHERE DATE(appointment_date) BETWEEN ? AND ?"
              . "         GROUP BY doctor_id"
              . "       ) appt_counts ON appt_counts.doctor_id = d.id"
              . "  LEFT JOIN ("
              . "        SELECT doctor_id, AVG(rating) AS avg_rating"
              . "          FROM feedback"
              . "         WHERE DATE(created_at) BETWEEN ? AND ?"
              . "         GROUP BY doctor_id"
              . "       ) feedback_stats ON feedback_stats.doctor_id = d.id"
              . " WHERE 1=1" . $department_condition
              . " ORDER BY appointment_count DESC, d.name ASC";
    $appt_params = [$date_from, $date_to, $date_from, $date_to];
    $stmt = $pdo->prepare($appt_sql);
    $stmt->execute(array_merge($appt_params, $department_params));
    $appointments_by_doctor = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // last 7 days
    $date_from_ts = strtotime($date_from) ?: strtotime(date('Y-m-01'));
    $date_to_ts   = strtotime($date_to)   ?: strtotime(date('Y-m-d'));
    if ($date_from_ts > $date_to_ts) {
        [$date_from_ts, $date_to_ts] = [$date_to_ts, $date_from_ts];
    }
    $today_ts      = strtotime(date('Y-m-d'));
    $daily_end_ts  = min($date_to_ts, $today_ts);
    $daily_start_ts = max($date_from_ts, strtotime('-6 days', $daily_end_ts));
    $daily_start   = date('Y-m-d', $daily_start_ts);
    $daily_end     = date('Y-m-d', $daily_end_ts);
    $stmt = $pdo->prepare("SELECT DATE(appointment_date) date, COUNT(*) count
                           FROM appointments
                           WHERE DATE(appointment_date) BETWEEN ? AND ?
                           GROUP BY DATE(appointment_date)
                           ORDER BY date ASC");
    $stmt->execute([$daily_start, $daily_end]);
    $daily_appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // feedback summary
    $stmt = $pdo->prepare("SELECT AVG(rating) avg_rating, COUNT(*) total_feedback
                           FROM feedback
                           WHERE DATE(created_at) BETWEEN ? AND ?");
    $stmt->execute([$date_from,$date_to]);
    $feedback_stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['avg_rating'=>0,'total_feedback'=>0];

     $stmt = $pdo->prepare("SELECT f.*, p.name patient_name, d.name doctor_name, COALESCE(dep.name, 'Not specified') AS department_name
                           FROM feedback f
                           JOIN patients p ON f.patient_id=p.id
                           JOIN doctors d  ON f.doctor_id=d.id
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           WHERE DATE(f.created_at) BETWEEN ? AND ?
                           ORDER BY f.created_at DESC
                           LIMIT 10");
    $stmt->execute([$date_from,$date_to]);
    $recent_feedback = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $outcome_sql = "SELECT
                              {$requested_case_sql} AS requested,
                              SUM(CASE WHEN LOWER(status)='confirmed' THEN 1 ELSE 0 END) AS confirmed,
                              SUM(CASE WHEN LOWER(status)='cancelled' THEN 1 ELSE 0 END) AS cancelled_total,
                              {$cancelled_patient_case_sql} AS cancelled_patient,
                              {$cancelled_staff_case_sql} AS cancelled_staff,
                              {$cancelled_doctor_case_sql} AS cancelled_doctor,
                              SUM(CASE WHEN LOWER(status)='completed' THEN 1 ELSE 0 END) AS completed,
                              {$rescheduled_patient_case_sql} AS rescheduled_patient,
                              {$rescheduled_doctor_case_sql} AS rescheduled_doctor
                         FROM appointments
                        WHERE DATE(appointment_date) BETWEEN ? AND ?";
    $stmt = $pdo->prepare($outcome_sql);
    $stmt->execute([$date_from,$date_to]);
    $outcome_row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($outcome_row) {
        foreach ($outcome_row as $key => $value) {
            if ($value !== null) {
                $appointment_outcome[$key] = (int)$value;
            }
        }
    }

    // receptionist handled activity
    $stmt = $pdo->prepare("SELECT r.id, r.name,
                                  COUNT(a.id) AS total_actions,
                                  SUM(CASE WHEN {$handled_status_case_sql}='confirmed' THEN 1 ELSE 0 END) AS confirmed_actions,
                                  SUM(CASE WHEN {$handled_status_case_sql}='rejected' THEN 1 ELSE 0 END) AS rejected_actions
                           FROM receptionists r
                           LEFT JOIN appointments a
                                  ON a.handled_by_receptionist_id = r.id
                                 AND a.handled_at IS NOT NULL
                                 AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY r.id, r.name
                           ORDER BY total_actions DESC, r.name ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT DATE(a.handled_at) AS handled_date,
                                  COUNT(*) AS total_actions,
                                  SUM(CASE WHEN {$handled_status_case_sql}='confirmed' THEN 1 ELSE 0 END) AS confirmed_actions,
                                  SUM(CASE WHEN {$handled_status_case_sql}='rejected' THEN 1 ELSE 0 END) AS rejected_actions
                           FROM appointments a
                           WHERE a.handled_at IS NOT NULL
                             AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY DATE(a.handled_at)
                           ORDER BY handled_date ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_daily = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT DATE_FORMAT(a.handled_at, '%x-W%v') AS week_key,
                                  MIN(DATE(a.handled_at)) AS week_start,
                                  MAX(DATE(a.handled_at)) AS week_end,
                                  COUNT(*) AS total_actions
                           FROM appointments a
                           WHERE a.handled_at IS NOT NULL
                             AND DATE(a.handled_at) BETWEEN ? AND ?
                           GROUP BY week_key
                           ORDER BY week_start DESC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_weekly = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT r.id, r.name, COUNT(p.id) AS registrations
                           FROM receptionists r
                           LEFT JOIN patients p
                                  ON p.registered_by_receptionist_id = r.id
                                 AND DATE(p.created_at) BETWEEN ? AND ?
                          GROUP BY r.id, r.name
                           ORDER BY registrations DESC, r.name ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_registration_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT DATE(p.created_at) AS registration_date,
                                  COUNT(*) AS registrations
                           FROM patients p
                           WHERE p.registered_by_receptionist_id IS NOT NULL
                             AND DATE(p.created_at) BETWEEN ? AND ?
                           GROUP BY DATE(p.created_at)
                           ORDER BY registration_date ASC");
    $stmt->execute([$date_from,$date_to]);
    $receptionist_registration_daily = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT p.id,
                                  p.name AS patient_name,
                                  p.email,
                                  p.phone,
                                  p.created_at,
                                  p.registered_by_receptionist_id,
                                  r.name AS receptionist_name
                             FROM patients p
                        LEFT JOIN receptionists r ON p.registered_by_receptionist_id = r.id
                            WHERE p.registered_by_receptionist_id IS NOT NULL
                              AND DATE(p.created_at) BETWEEN ? AND ?
                         ORDER BY r.name ASC, p.created_at DESC");
    $stmt->execute([$date_from,$date_to]);
    $offline_patient_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($offline_patient_rows as $patient_row) {
        $rec_id = (int)($patient_row['registered_by_receptionist_id'] ?? 0);
        if ($rec_id <= 0) {
            continue;
        }
        if (!isset($offline_patients_by_receptionist[$rec_id])) {
            $offline_patients_by_receptionist[$rec_id] = [
                'receptionist_name' => $patient_row['receptionist_name'] ?? 'Receptionist',
                'patients' => [],
            ];
        }
        $offline_patients_by_receptionist[$rec_id]['patients'][] = [
            'id' => (int)($patient_row['id'] ?? 0),
            'name' => (string)($patient_row['patient_name'] ?? ''),
            'email' => (string)($patient_row['email'] ?? ''),
            'phone' => (string)($patient_row['phone'] ?? ''),
            'created_at' => $patient_row['created_at'] ?? null,
        ];
    }
    // doctor cancellations & reschedules frequency
     $stmt = $pdo->prepare("SELECT d.id, d.name, COALESCE(dep.name, 'Not specified') AS department_name,
                                  SUM(CASE WHEN LOWER(a.status)='cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
                                  SUM(CASE WHEN LOWER(a.status)='pending' AND a.updated_at > a.created_at THEN 1 ELSE 0 END) AS rescheduled_pending,
                                  SUM(CASE WHEN LOWER(a.status)='confirmed' AND a.updated_at > a.created_at AND TIMESTAMPDIFF(MINUTE,a.created_at,a.updated_at) >= 60 THEN 1 ELSE 0 END) AS rescheduled_confirmed
                           FROM doctors d
                           LEFT JOIN appointments a
                                  ON a.doctor_id = d.id
                                 AND DATE(a.updated_at) BETWEEN ? AND ?
                           LEFT JOIN departments dep ON d.department_id = dep.id
                           GROUP BY d.id, d.name, department_name
                           ORDER BY cancelled_count DESC, rescheduled_pending DESC, rescheduled_confirmed DESC, d.name ASC");
    $stmt->execute([$date_from,$date_to]);
    $doctor_change_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // user modification log across profiles
    $mod_conditions = [];
    $mod_params = [];
    if ($explicit_date_filter) {
        if (!empty($raw_date_from) && !empty($raw_date_to)) {
            $mod_conditions[] = 'DATE(created_at) BETWEEN ? AND ?';
            $mod_params[] = $date_from;
            $mod_params[] = $date_to;
        } elseif (!empty($raw_date_from)) {
            $mod_conditions[] = 'DATE(created_at) >= ?';
            $mod_params[] = $date_from;
        } elseif (!empty($raw_date_to)) {
            $mod_conditions[] = 'DATE(created_at) <= ?';
            $mod_params[] = $date_to;
        }
    }
    $mod_sql = "SELECT role, username AS name, user_email AS email, changed_fields, changed_columns,
                       created_at
                  FROM user_modification_logs";
    if (!empty($mod_conditions)) {
        $mod_sql .= ' WHERE ' . implode(' AND ', $mod_conditions);
    }
    $mod_sql .= ' ORDER BY created_at DESC LIMIT 30';
    $stmt = $pdo->prepare($mod_sql);
   $stmt->execute($mod_params);
    $user_modifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // feedback reports grouped by doctor & department
    $feedback_department_condition = $department_filter !== null ? ' AND d.department_id = ?' : '';

   $feedback_doctor_sql = "SELECT d.id, d.name, COALESCE(dep.name, 'Not specified') AS department_name,"
                       . "       AVG(f.rating) AS avg_rating,"
                       . "       COUNT(*) AS total_feedback"
                       . "  FROM feedback f"
                       . "  JOIN doctors d ON f.doctor_id = d.id"
                       . "  LEFT JOIN departments dep ON d.department_id = dep.id"
                       . " WHERE DATE(f.created_at) BETWEEN ? AND ?"
                       . $feedback_department_condition
                       . " GROUP BY d.id, d.name, department_name"
                       . " ORDER BY total_feedback DESC, avg_rating DESC";
    $feedback_params = [$date_from,$date_to];
    if ($department_filter !== null) {
        $feedback_params[] = $department_filter;
    }
    $stmt = $pdo->prepare($feedback_doctor_sql);
    $stmt->execute($feedback_params);
    $feedback_by_doctor = $stmt->fetchAll(PDO::FETCH_ASSOC);

    
    $feedback_department_sql = "SELECT COALESCE(dep.name, 'Not specified') AS department_name,"
                             . "       AVG(f.rating) AS avg_rating,"
                             . "       COUNT(*) AS total_feedback"
                             . "  FROM feedback f"
                             . "  JOIN doctors d ON f.doctor_id = d.id"
                             . "  LEFT JOIN departments dep ON d.department_id = dep.id"
                             . " WHERE DATE(f.created_at) BETWEEN ? AND ?"
                             . $feedback_department_condition
                             . " GROUP BY department_name"
                             . " ORDER BY total_feedback DESC, department_name ASC";
    $stmt = $pdo->prepare($feedback_department_sql);
    $stmt->execute($feedback_params);
    $feedback_by_department = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $feedback_detail_sql = "SELECT f.feedback_text, f.rating, f.created_at,"
                        . "       p.name AS patient_name,"
                        . "       d.id AS doctor_id,"
                        . "       d.name AS doctor_name,"
                          . "       COALESCE(dep.name, 'Not specified') AS department_name"
                        . "  FROM feedback f"
                        . "  JOIN patients p ON f.patient_id = p.id"
                        . "  JOIN doctors d ON f.doctor_id = d.id"
                        . "  LEFT JOIN departments dep ON d.department_id = dep.id"
                        . " WHERE DATE(f.created_at) BETWEEN ? AND ?"
                        . $feedback_department_condition
                        . " ORDER BY f.created_at DESC"
                        . " LIMIT 200";
    $stmt = $pdo->prepare($feedback_detail_sql);
    $stmt->execute($feedback_params);
    $feedback_detail_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($feedback_detail_rows as $detail_row) {
        $doctor_id = (int)($detail_row['doctor_id'] ?? 0);
        if ($doctor_id <= 0) {
            continue;
        }
        if (!isset($feedback_detail_by_doctor[$doctor_id])) {
            $feedback_detail_by_doctor[$doctor_id] = [];
        }
        $feedback_detail_by_doctor[$doctor_id][] = [
            'doctor_id' => $doctor_id,
            'doctor_name' => $detail_row['doctor_name'] ?? '',
            'department_name' => $detail_row['department_name'] ?? '',
            'department_key' => normalizeDepartmentKey($detail_row['department_name'] ?? ''),
            'patient_name' => $detail_row['patient_name'] ?? 'Anonymous',
            'feedback_text' => $detail_row['feedback_text'] ?? '',
            'rating' => (float)($detail_row['rating'] ?? 0),
            'created_at' => $detail_row['created_at'] ?? null,
        ];
    }
} catch (PDOException $e) {
    $error_message = 'Error generating reports: '.$e->getMessage();
    $total_patients=$total_doctors=$total_appointments=$active_users=$inactive_users=0;
    $appointments_by_status=$appointments_by_doctor=$daily_appointments=$recent_feedback=[];
    $feedback_stats=['avg_rating'=>0,'total_feedback'=>0];
    $daily_start = date('Y-m-d', strtotime('-6 days'));
    $daily_end   = date('Y-m-d');
    $appointment_outcome = [
        'requested' => 0,
        'confirmed' => 0,
        'cancelled_patient' => 0,
        'cancelled_staff' => 0,
        'cancelled_doctor' => 0,
        'completed' => 0,
        'rescheduled_patient' => 0,
        'rescheduled_doctor' => 0,
    ];
    $receptionist_totals = $receptionist_daily = $receptionist_weekly = [];
    $receptionist_registration_totals = $receptionist_registration_daily = [];
     $offline_patients_by_receptionist = [];
    $user_modifications = [];
    $feedback_by_doctor = $feedback_by_department = [];
}

/* ---------- Chart payloads ---------- */
$fixed = ['pending'=>0,'confirmed'=>0,'cancelled'=>0,'rejected'=>0]; $others=0;
foreach ($appointments_by_status as $row) { $k=$row['status']; $c=(int)$row['count']; if(isset($fixed[$k])) $fixed[$k]=$c; else $others+=$c; }
$pie_labels = ['Pending','Confirmed','Cancelled','Rejected'];
$pie_values = array_values($fixed);
if ($others>0) { $pie_labels[]='Completed'; $pie_values[]=$others; }
$status_palette = [
    'pending'   => '#FFC107',
    'confirmed' => '#198754',
    'cancelled' => '#6C757D',
    'rejected'  => '#DC3545',
    'others'    => '#343A40'
];
$status_class = [
    'pending'   => 'warning',
    'confirmed' => 'success',
    'cancelled' => 'secondary',
    'rejected'  => 'danger',
    'others'    => 'dark'
];
$pie_colors = [];
foreach ($pie_labels as $label) {
    $pie_colors[] = $status_palette[strtolower($label)] ?? '#0D6EFD';
}

$map=[];
$daily_start_ts = strtotime($daily_start);
$daily_end_ts   = strtotime($daily_end);
if ($daily_start_ts !== false && $daily_end_ts !== false && $daily_start_ts <= $daily_end_ts) {
    for ($ts = $daily_start_ts; $ts <= $daily_end_ts; $ts += 86400) {
        $map[date('Y-m-d', $ts)] = 0;
    }
} else {
    $fallback_key = date('Y-m-d');
    $map[$fallback_key] = 0;
    $daily_start = $daily_end = $fallback_key;
}
foreach ($daily_appointments as $r){ if(isset($map[$r['date']])) $map[$r['date']]=(int)$r['count']; }
$daily_labels = array_map(function ($d) {
    return date('M j', strtotime($d));
}, array_keys($map));
$daily_values = array_values($map);
$outcome_labels = ['Requested','Completed','Cancelled by Patient','Rescheduled by Patient'];
$outcome_values = [
    (int)($appointment_outcome['requested'] ?? 0),
    (int)($appointment_outcome['completed'] ?? 0),
    (int)($appointment_outcome['cancelled_patient'] ?? 0),
    (int)($appointment_outcome['rescheduled_patient'] ?? 0),
];
$outcome_colors = ['#2563EB','#16A34A','#DC2626','#F97316'];

$receptionist_labels = [];
$receptionist_confirmed = [];
$receptionist_rejected = [];
foreach ($receptionist_totals as $row) {
    $receptionist_labels[] = $row['name'];
    $confirmed = (int)($row['confirmed_actions'] ?? 0);
    $rejected  = (int)($row['rejected_actions'] ?? 0);
    $receptionist_confirmed[] = $confirmed;
    $receptionist_rejected[]  = $rejected;
}

$receptionist_timeline = array_map(function($row) {
    return [
        'label'     => date('M j', strtotime($row['handled_date'] ?? 'now')),
        'total'     => (int)($row['total_actions'] ?? 0),
        'confirmed' => (int)($row['confirmed_actions'] ?? 0),
        'rejected'  => (int)($row['rejected_actions'] ?? 0),
    ];
}, $receptionist_daily);
$offline_registration_recent = array_slice(array_reverse($receptionist_registration_daily), 0, 3);


foreach ($feedback_by_doctor as $row) {
  $department_label = trim((string)($row['department_name'] ?? ''));
    if ($department_label === '') {
        $department_label = 'Unassigned';
    }
    $department_key = normalizeDepartmentKey($department_label);
    $total_feedback = (int)($row['total_feedback'] ?? 0);
    $avg_rating     = round((float)($row['avg_rating'] ?? 0), 2);
    $feedback_doctor_dataset[] = [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['name'] ?? ''),
        'department_name' => $department_label,
        'department_key' => $department_key,
        'avg_rating' => $avg_rating,
        'total_feedback' => $total_feedback,
        'has_feedback' => $total_feedback > 0,
    ];
    $feedback_department_filter_options[$department_key] = $department_label;
}


foreach ($feedback_by_department as $row) {
    $department_label = trim((string)($row['department_name'] ?? ''));
    if ($department_label === '') {
        $department_label = 'Unassigned';
    }
     $dept_key      = normalizeDepartmentKey($department_label);
    $total_feedback = (int)($row['total_feedback'] ?? 0);
    $avg_rating     = round((float)($row['avg_rating'] ?? 0), 2);
    $feedback_department_dataset[] = [
        'department_name' => $department_label,
        'department_key' => $dept_key,
        'avg_rating' => $avg_rating,
        'total_feedback' => $total_feedback,
        'has_feedback' => $total_feedback > 0,
    ];
}
$existingDoctorIds = [];
foreach ($feedback_doctor_dataset as $entry) {
    $docId = (int)($entry['id'] ?? 0);
    if ($docId > 0) {
        $existingDoctorIds[$docId] = true;
    }
}
if ($total_doctors > count($existingDoctorIds)) {
    try {
         $stmt = $pdo->query("SELECT d.id, d.name, COALESCE(dep.name, 'Not specified') AS department_name\n                              
         FROM doctors d\n                              
         LEFT JOIN departments dep ON d.department_id = dep.id\n                             
         ORDER BY d.name ASC");
        $allDoctors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $allDoctors = [];
    }
    foreach ($allDoctors as $doctorRow) {
        $docId = (int)($doctorRow['id'] ?? 0);
        if ($docId <= 0 || isset($existingDoctorIds[$docId])) {
            continue;
        }
        $department_label = trim((string)($doctorRow['department_name'] ?? ''));
        if ($department_label === '') {
            $department_label = 'Unassigned';
        }
        $department_key = normalizeDepartmentKey($department_label);
        $feedback_doctor_dataset[] = [
            'id' => $docId,
            'name' => (string)($doctorRow['name'] ?? ''),
            'department_name' => $department_label,
            'department_key' => $department_key,
            'avg_rating' => 0,
            'total_feedback' => 0,
            'has_feedback' => false,
        ];
        $existingDoctorIds[$docId] = true;
        if (!isset($feedback_department_filter_options[$department_key])) {
            $feedback_department_filter_options[$department_key] = $department_label;
        }
    }
}

$departmentKeysInDataset = [];
foreach ($feedback_department_dataset as $entry) {
    $deptKey = $entry['department_key'] ?? '';
    if ($deptKey !== '') {
        $departmentKeysInDataset[$deptKey] = true;
    }
}
foreach ($department_list as $department_row) {
    $deptLabel = trim((string)($department_row['name'] ?? ''));
    if ($deptLabel === '') {
        continue;
    }
    $deptKey = normalizeDepartmentKey($deptLabel);
    if (!isset($departmentKeysInDataset[$deptKey])) {
        $departmentKeysInDataset[$deptKey] = true;
        $feedback_department_dataset[] = [
            'department_name' => $deptLabel,
            'department_key' => $deptKey,
            'avg_rating' => 0,
            'total_feedback' => 0,
            'has_feedback' => false,
        ];
    }
    if (!isset($feedback_department_filter_options[$deptKey])) {
        $feedback_department_filter_options[$deptKey] = $deptLabel;
    }
}

usort($feedback_doctor_dataset, function (array $a, array $b) {
    return strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
});
usort($feedback_department_dataset, function (array $a, array $b) {
    return strcasecmp((string)($a['department_name'] ?? ''), (string)($b['department_name'] ?? ''));
});

if (!empty($feedback_department_filter_options)) {
    asort($feedback_department_filter_options);
}

$doctor_department_options = [];
foreach ($appointments_by_doctor as $department_row) {
    $dept_label = trim((string)($department_row['department_name'] ?? ''));
    if ($dept_label === '') {
        $dept_label = 'Unassigned';
    }
    $doctor_department_options[normalizeDepartmentKey($dept_label)] = $dept_label;
}
ksort($doctor_department_options);
$outcome_total = array_sum($outcome_values);
$cancelled_staff_total   = (int)($appointment_outcome['cancelled_staff'] ?? 0);
$cancelled_doctor_total  = (int)($appointment_outcome['cancelled_doctor'] ?? 0);
$completed_total         = (int)($appointment_outcome['completed'] ?? 0);
$rescheduled_patient_total = (int)($appointment_outcome['rescheduled_patient'] ?? 0);
$rescheduled_doctor_total  = (int)($appointment_outcome['rescheduled_doctor'] ?? 0);
$requested_total           = (int)($appointment_outcome['requested'] ?? 0);
$completion_rate           = $requested_total > 0
    ? round($completed_total / max(1, $requested_total) * 100, 1)
    : 0;
$receptionist_total_actions = array_sum(array_map(function ($row) {
    return (int)($row['total_actions'] ?? 0);
}, $receptionist_totals));
$receptionist_total_registrations = array_sum(array_map(function ($row) {
    return (int)($row['registrations'] ?? 0);
}, $receptionist_registration_totals));



?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports - <?php echo APP_NAME; ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
<style>
:root{--primary-color:#2563EB;--secondary-color:#334155;--accent-color:#7C3AED;--background-color:#E5E7EB;--text-color:#111827;}
body{background:var(--background-color);color:var(--text-color);font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;}

/* Sidebar */
.sidebar{
  background:var(--secondary-color);
  width:250px; min-height:100vh; position:fixed; top:0; left:0; z-index:1040;
  transition:transform .25s ease-in-out;
}
.sidebar .nav-link{color:#fff;padding:12px 20px;border-radius:0;}
.sidebar .nav-link:hover,.sidebar .nav-link.active{background:var(--primary-color);color:#fff;}
        .logo { padding: 20px; text-align: center; border-bottom: 1px solid #475569; margin-bottom: 20px; }
        .logo h4 { color: #fff; margin: 0; }
.sidebar .nav-link i{width:20px;margin-right:10px;}
/* Mobile: hidden by default, slide in when .open */
@media (max-width: 992px){
  .sidebar{transform:translateX(-100%);}
  .sidebar.open{transform:translateX(0);}
}

/* Main content */
.main-content{margin-left:250px; transition:margin-left .25s;}
@media (max-width: 992px){
  .main-content{margin-left:0;}
}

/* Top bar */
.top-navbar{background:var(--primary-color);color:#fff;padding:12px 16px;box-shadow:0 2px 4px rgba(0,0,0,.1);}
.top-navbar h3{font-size:1.1rem;}
/* hamburger only on mobile */
#sidebarToggle{display:none;}
@media (max-width: 992px){ #sidebarToggle{display:inline-flex;} }

/* Page content */
.content-area{padding:18px 16px;}
.report-card{background:#fff;border-radius:14px;padding:25px;box-shadow:0 4px 6px rgba(0,0,0,.05);border:none;margin-bottom:16px;}
/* Compact chart cards */
.report-card.compact{padding:14px 14px 16px;}
.report-card.compact h5{font-size:1rem;margin-bottom:.75rem;}

/* Charts */
.chart-wrap{width:100%;aspect-ratio:4/3;min-height:150px;max-height:220px;}
@media (max-width: 575.98px){ .chart-wrap{aspect-ratio:1/1;min-height:160px;max-height:220px;} }
.chart-wrap.tall{min-height:240px;max-height:300px;}

.metric-card{border-radius:14px;padding:14px 18px;color:#fff;display:flex;align-items:center;gap:12px;box-shadow:0 8px 20px rgba(15,23,42,.15);margin-bottom:12px;}
.metric-card .icon{width:42px;height:42px;border-radius:50%;display:grid;place-items:center;background:rgba(255,255,255,.25);font-size:1.2rem;}
.metric-card .value{font-size:1.6rem;font-weight:700;margin-bottom:2px;}
.metric-card .label{margin:0;font-size:.85rem;opacity:.9;text-transform:uppercase;letter-spacing:.5px;}
.metric-card.primary{background:linear-gradient(135deg,#2563EB,#1D4ED8);}
.metric-card.success{background:linear-gradient(135deg,#16A34A,#0F9D58);}
.metric-card.danger{background:linear-gradient(135deg,#EF4444,#DC2626);}
.metric-card.info{background:linear-gradient(135deg,#0EA5E9,#0284C7);}
.metric-card.soft{background:linear-gradient(135deg,rgba(37,99,235,.12),rgba(124,58,237,.12));color:var(--text-color);box-shadow:none;border:1px dashed rgba(37,99,235,.2);}
.metric-card.soft .icon{background:rgba(37,99,235,.12);color:var(--primary-color);}

.report-illustration{width:88px;max-width:32%;filter:drop-shadow(0 12px 24px rgba(37,99,235,.25));}

.pill-badge{display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:6px 12px;background:rgba(37,99,235,.12);color:var(--primary-color);font-weight:600;font-size:.85rem;}
.pill-badge .icon{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;background:#fff;color:var(--primary-color);box-shadow:0 4px 10px rgba(37,99,235,.12);}

.receptionist-table{max-height:260px;overflow:auto;}
.receptionist-name{font-weight:600;}
.badge-muted{background:rgba(15,23,42,.08);color:var(--secondary-color);}
.offline-summary-badges{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;}
.offline-summary-badges .badge{font-size:.85rem;padding:8px 12px;border-radius:999px;background:rgba(37,99,235,.12);color:var(--primary-color);}
.offline-summary-badges .badge span{font-weight:600;color:var(--secondary-color);}
.timeline-legend{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:8px;font-size:.85rem;}
.timeline-legend span{display:inline-flex;align-items:center;gap:6px;}
.legend-dot{width:10px;height:10px;border-radius:50%;display:inline-block;}
.feedback-summary-panel{background:#F8FAFC;border:1px solid rgba(15,23,42,.08);border-radius:12px;padding:16px;}
.feedback-summary-panel.department-panel{display:flex;flex-direction:column;gap:1rem;height:100%;}
.feedback-summary-panel.department-panel .feedback-summary-list{flex:1 1 auto;min-height:140px;}
.feedback-overall-block{border-top:1px dashed rgba(37,99,235,.25);padding-top:12px;margin-top:auto;}
.feedback-summary-list{display:flex;flex-direction:column;gap:.75rem;margin-bottom:0;}
.feedback-doctor-card{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;border:none;width:100%;text-align:left;padding:12px 16px;border-radius:12px;background:#fff;box-shadow:0 4px 12px rgba(15,23,42,.05);cursor:pointer;transition:box-shadow .2s,transform .2s;appearance:none;-webkit-appearance:none;}
.feedback-doctor-card:hover{box-shadow:0 12px 20px rgba(15,23,42,.12);transform:translateY(-1px);}
.feedback-doctor-card.active{border:1px solid var(--primary-color);box-shadow:0 14px 26px rgba(37,99,235,.18);}
.feedback-doctor-card:focus-visible{outline:2px solid var(--primary-color);outline-offset:2px;}
.feedback-doctor-card .feedback-count{font-size:1.35rem;font-weight:600;color:var(--primary-color);}
.feedback-department-card{border-radius:12px;border:1px solid rgba(15,23,42,.08);padding:12px 14px;background:#fff;}
.feedback-progress{height:6px;border-radius:999px;background:#E5E7EB;overflow:hidden;margin-top:6px;}
.feedback-progress-bar{height:100%;background:linear-gradient(90deg,#2563EB,#7C3AED);}
.feedback-filter-label{display:block;font-size:.72rem;text-transform:uppercase;color:#6B7280;letter-spacing:.04em;margin-bottom:4px;font-weight:600;}
.feedback-filter-controls .form-select{min-width:200px;}
.feedback-overview-metrics{display:flex;flex-wrap:wrap;gap:1rem;}
.feedback-overview-card{flex:1 1 180px;background:#fff;border-radius:12px;padding:16px;text-align:center;border:1px solid rgba(15,23,42,.08);box-shadow:0 6px 14px rgba(15,23,42,.06);}
.feedback-overview-value{font-size:2rem;font-weight:600;color:var(--primary-color);}
.feedback-overview-label{font-size:.85rem;text-transform:uppercase;color:#6B7280;letter-spacing:.04em;margin-bottom:4px;}
.feedback-overview-card .rating-stars{margin-top:4px;}
.doctor-feedback-detail{border:1px dashed rgba(37,99,235,.35);border-radius:12px;padding:16px;background:#F8FAFC;transition:.2s ease-in-out;}
.doctor-feedback-detail.active{background:#EEF2FF;border-color:#7C3AED;}
.doctor-feedback-detail h6{margin-bottom:4px;}
.doctor-feedback-metrics{gap:1.5rem;}
.doctor-feedback-metrics .metric-value{font-weight:600;font-size:1.35rem;}
.doctor-feedback-metrics .metric-label{font-size:.8rem;color:#6B7280;text-transform:uppercase;letter-spacing:.04em;}
.doctor-feedback-comments{padding-left:1rem;margin-bottom:0;}
.doctor-feedback-comments li{margin-bottom:10px;}
.doctor-feedback-comments li:last-child{margin-bottom:0;}
.insight-list{list-style:none;padding:0;margin:0;}
.insight-list li{display:flex;align-items:center;justify-content:space-between;padding:8px 0;border-bottom:1px dashed rgba(15,23,42,.08);}
.insight-list li:last-child{border-bottom:none;}

.table-sm td,.table-sm th{padding:.45rem .65rem;}

@media (max-width: 991.98px){
  .report-illustration{display:none;}
}

/* Stats */
.stat-card{background:#fff;border-radius:15px;padding:18px;box-shadow:0 4px 6px rgba(0,0,0,.05);text-align:center;}
.stat-number{font-size:2rem;font-weight:700;color:var(--primary-color);}
.stat-label{color:#6B7280;font-size:.8rem;text-transform:uppercase;letter-spacing:.5px;}
.stat-icon{font-size:1.6rem;color:var(--accent-color);margin-bottom:10px;}
.table th{background:var(--background-color);border-top:none;font-weight:600;}
.progress{height:8px;}
.rating-stars{color:#FCD34D;}

/* Backdrop for mobile sidebar */
#sidebarBackdrop{
  display:none; position:fixed; inset:0; background:rgba(0,0,0,.35); z-index:1035;
}
#sidebarBackdrop.show{display:block;}
</style>
</head>
<body>

<!-- Sidebar -->
<div class="sidebar" id="appSidebar">
   <div class="logo">
            <h4><i class="fas fa-hospital-alt me-2"></i><?php echo APP_NAME; ?></h4>
        </div>
  <nav class="nav flex-column">
    <a class="nav-link" href="dashboard.php"><i class="fas fa-tachometer-alt"></i>Dashboard</a>
    <a class="nav-link" href="profile.php"><i class="fas fa-user"></i>Profile</a>
    <a class="nav-link" href="users.php"><i class="fas fa-users"></i>User Accounts</a>
    <a class="nav-link active" href="reports.php"><i class="fas fa-chart-bar"></i>Reports</a>
     <a class="nav-link" href="departments.php"><i class="fas fa-building"></i>Departments</a>
     <a class="nav-link" href="specializations.php"><i class="fas fa-building"></i>Specializations</a>
    <a class="nav-link" href="content.php"><i class="fas fa-edit"></i>Content Management</a>
    <a class="nav-link" href="../admin_logout.php">
                <i class="fas fa-sign-out-alt"></i>Logout
            </a>
  </nav>
</div>
<div id="sidebarBackdrop"></div>

<!-- Main -->
<div class="main-content">
  <!-- Top bar -->
  <div class="top-navbar d-flex justify-content-between align-items-center flex-wrap">
    <div class="d-flex align-items-center gap-2">
      <button class="btn btn-light btn-sm d-inline-flex align-items-center" id="sidebarToggle">
        <i class="fas fa-bars"></i>
      </button>
      <h3 class="mb-0"><i class="fas fa-chart-bar me-2"></i>Reports & Analytics</h3>
      
    </div>
    <form method="GET" class="d-flex align-items-center mt-2 mt-md-0 flex-wrap gap-2">
      <input type="hidden" name="type" value="<?php echo htmlspecialchars($report_type); ?>">
      <div class="d-flex align-items-center gap-2">
        <label class="text-white">From:</label>
        <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" class="form-control form-control-sm" style="width:150px;">
      </div>
      <div class="d-flex align-items-center gap-2">
        <label class="text-white">To:</label>
        <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" class="form-control form-control-sm" style="width:150px;">
      </div>
      <div class="d-flex align-items-center gap-2">
        <label class="text-white">Department:</label>
        <select name="department_id" class="form-select form-select-sm" style="width:180px;">
          <option value="">All</option>
          <?php foreach ($department_list as $dept): $dept_id = (int)($dept['id'] ?? 0); ?>
            <option value="<?php echo $dept_id; ?>" <?php echo ($department_filter === $dept_id) ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($dept['name'] ?? ''); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn-light btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
    </form>
  </div>

  <div class="content-area">
    <!-- Overview -->
    <div class="row g-3 mb-2">
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-user-injured"></i></div><div class="stat-number"><?php echo $total_patients; ?></div><div class="stat-label">Total Patients</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-user-md"></i></div><div class="stat-number"><?php echo $total_doctors; ?></div><div class="stat-label">Total Doctors</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-calendar-check"></i></div><div class="stat-number"><?php echo $total_appointments; ?></div><div class="stat-label">Appointments (Period)</div></div></div>
      <div class="col-6 col-md-3"><div class="stat-card"><div class="stat-icon"><i class="fas fa-users"></i></div><div class="stat-number"><?php echo $active_users; ?></div><div class="stat-label">Active Users <small class="text-muted">(<?php echo $inactive_users; ?> inactive)</small></div></div></div>
    </div>
     <!-- Appointment Outcome Report -->
    <div class="row g-3 mb-3 align-items-stretch">
      <div class="col-xl-7">
        <div class="report-card h-100">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-chart-area me-2 text-primary"></i>Appointment Outcome Report</h5>
              <p class="text-muted small mb-0">Requested, completed, patient-cancelled, and patient-rescheduled appointments for <?php echo date('M j, Y', strtotime($date_from)); ?> to <?php echo date('M j, Y', strtotime($date_to)); ?>.</p>
            </div>
          </div>
           <div class="row align-items-start g-3">
            <div class="col-md-7">
              <div class="chart-wrap tall"><canvas id="outcomeChart"></canvas></div>
            </div>
            <div class="col-md-5">
              <div class="metric-card primary">
                <div class="icon"><i class="fas fa-envelope-open-text"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['requested'] ?? 0)); ?></p>
                  <p class="label mb-0">Requested</p>
                </div>
              </div>
              <div class="metric-card success">
                <div class="icon"><i class="fas fa-calendar-check"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['completed'] ?? 0)); ?></p>
                  <p class="label mb-0">Completed</p>
                </div>
              </div>
              <div class="metric-card danger">
                <div class="icon"><i class="fas fa-user-slash"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['cancelled_patient'] ?? 0)); ?></p>
                  <p class="label mb-0">Cancelled by patients</p>
                </div>
              </div>
              <div class="metric-card info mb-0">
                <div class="icon"><i class="fas fa-sync-alt"></i></div>
                <div>
                  <p class="value mb-0"><?php echo number_format((int)($appointment_outcome['rescheduled_patient'] ?? 0)); ?></p>
                  <p class="label mb-0">Rescheduled by patients</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-xl-5">
        <div class="report-card h-100">
          <h6 class="text-muted text-uppercase small mb-3">Operational insights</h6>
          <ul class="insight-list mb-3">
            <li><span><i class="fas fa-check-circle text-success me-2"></i>Completed consultations</span><strong><?php echo number_format($completed_total); ?></strong></li>
            <li><span><i class="fas fa-user-shield text-secondary me-2"></i>Receptionist cancellations</span><strong><?php echo number_format($cancelled_staff_total); ?></strong></li>
            <li><span><i class="fas fa-user-md text-warning me-2"></i>Doctor cancellations / reschedules</span><strong><?php echo number_format($cancelled_doctor_total); ?> / <?php echo number_format($rescheduled_doctor_total); ?></strong></li>
            <li><span><i class="fas fa-repeat text-info me-2"></i>Patient reschedules</span><strong><?php echo number_format($rescheduled_patient_total); ?></strong></li>
            <li><span><i class="fas fa-percentage text-primary me-2"></i>Completion rate</span><strong><?php echo $completion_rate; ?>%</strong></li>
          </ul>
          <div class="metric-card soft">
            <div class="icon"><i class="fas fa-info"></i></div>
            <div>
              <p class="value mb-0"><?php echo number_format($requested_total); ?></p>
              <p class="label mb-0">Patient requests</p>
            </div>
          </div>
          <p class="text-muted small mb-0"><i class="fas fa-circle-info me-1"></i>Patient cancellations and reschedules exclude receptionist-handled updates; separate rows highlight receptionist and doctor-driven changes.</p>
        </div>
      </div>
    </div>
    <!-- Compact Charts Row -->
    <div class="row g-3 mb-3">
      <div class="col-lg-6">
        <div class="report-card compact">
          <h5 class="mb-2"><i class="fas fa-chart-pie me-2"></i>Appointments by Status</h5>
          <div class="chart-wrap"><canvas id="statusChart"></canvas></div>
          <div class="mt-2">
            <?php
              $status_class=['pending'=>'warning','confirmed'=>'success','cancelled'=>'secondary','rejected'=>'danger','completed'=>'primary'];
              $display = array_combine(array_map('strtolower',$pie_labels), $pie_values);
              foreach($display as $label=>$count): ?>
              <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="badge bg-<?php echo $status_class[$label] ?? 'secondary'; ?>"><?php echo ucfirst($label); ?></span>
                <strong><?php echo (int)$count; ?></strong>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="report-card compact">
          <h5 class="mb-2"><i class="fas fa-chart-line me-2"></i>Daily Appointments (Last 7 Days)</h5>
          <small class="text-muted d-block mb-2">Showing <?php echo date('M j, Y', strtotime($daily_start)); ?><?php if ($daily_start !== $daily_end): ?> - <?php echo date('M j, Y', strtotime($daily_end)); ?><?php endif; ?></small>
          <div class="chart-wrap"><canvas id="dailyChart"></canvas></div>
          <div class="mt-2">
            <?php foreach (array_combine($daily_labels,$daily_values) as $label=>$val): ?>
              <div class="d-flex justify-content-between align-items-center mb-1">
                <span><?php echo htmlspecialchars($label); ?></span>
                <div class="d-flex align-items-center">
                  <div class="progress me-2" style="width:100px;">
                    <?php $maxDaily=max(1,max($daily_values)); $pct=min(100,($val/$maxDaily)*100); ?>
                    <div class="progress-bar bg-primary" style="width:<?php echo $pct; ?>%"></div>
                  </div>
                  <strong><?php echo (int)$val; ?></strong>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
<!-- Receptionist activity report -->
    <div class="row g-3 mb-3 align-items-stretch">
      <div class="col-xl-8">
        <div class="report-card h-100">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
            <div>
              <h5 class="mb-1"><i class="fas fa-headset me-2 text-primary"></i>Receptionist Activity</h5>
              <p class="text-muted small mb-0">Handled appointment requests and actions per receptionist.</p>
            </div>
            <div class="pill-badge"><span class="icon"><i class="fas fa-calendar-check"></i></span><?php echo number_format($receptionist_total_actions); ?> total actions</div>
          </div>
          <div class="chart-wrap tall mt-3"><canvas id="receptionistChart"></canvas></div>
          <div class="timeline-legend mt-3">
            <span><span class="legend-dot" style="background:#2563EB;"></span>Confirmed</span>
            <span><span class="legend-dot" style="background:#DC2626;"></span>Rejected</span>
          </div>
          <div class="chart-wrap" style="max-height:220px;"><canvas id="receptionistTrendChart"></canvas></div>
        </div>
      </div>
      <div class="col-xl-4">
        <div class="report-card h-100">
          <h6 class="text-muted text-uppercase small mb-3">Offline registrations</h6>
          <?php if (!empty($receptionist_registration_totals)): ?>
            <div class="offline-summary-badges">
              <?php foreach ($receptionist_registration_totals as $row): ?>
                <span class="badge">
                  <?php echo htmlspecialchars($row['name']); ?> · <span><?php echo number_format((int)($row['registrations'] ?? 0)); ?></span>
                </span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <div class="receptionist-table mb-3">
            <?php if (empty($receptionist_registration_totals)): ?>
              <p class="text-muted small mb-0">No offline registrations recorded for this range.</p>
            <?php else: ?>
              <table class="table table-sm align-middle mb-0">
                 <thead><tr><th>Receptionist</th><th class="text-end">Patients</th></tr></thead>
                <tbody>
                  <?php foreach ($receptionist_registration_totals as $row): ?>
                    <tr>
                      <td>
                        <div class="receptionist-name"><?php echo htmlspecialchars($row['name']); ?></div>
                        <div class="text-muted small">Offline patients registered</div>
                      </td>
                      <td class="text-end fw-bold"><?php echo number_format((int)($row['registrations'] ?? 0)); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
          <h6 class="text-muted text-uppercase small mb-2">Recent registration days</h6>
          <?php if (empty($offline_registration_recent)): ?>
            <p class="text-muted small mb-0">No offline registrations recorded yet.</p>
          <?php else: ?>
            <ul class="insight-list mb-2">
              <?php foreach ($offline_registration_recent as $day): ?>
                <?php $regDate = !empty($day['registration_date']) ? date('M j, Y', strtotime($day['registration_date'])) : '—'; ?>
                <li>
                  <span><?php echo htmlspecialchars($regDate); ?></span>
                  <strong><?php echo number_format((int)($day['registrations'] ?? 0)); ?></strong>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
           <p class="text-muted small mb-0"><i class="fas fa-user-plus me-1"></i><?php echo number_format($receptionist_total_registrations); ?> offline patients registered in this period.</p>
        <div class="mt-4">
            <h6 class="text-muted text-uppercase small mb-2">View by receptionist</h6>
            <div class="mb-3">
              <select id="offlineReceptionistFilter" class="form-select form-select-sm" <?php echo empty($receptionist_registration_totals) ? 'disabled' : ''; ?>>
                <option value="">Select a receptionist</option>
                <?php foreach ($receptionist_registration_totals as $row): ?>
                  <option value="<?php echo (int)($row['id'] ?? 0); ?>">
                    <?php echo htmlspecialchars($row['name']); ?> (<?php echo number_format((int)($row['registrations'] ?? 0)); ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <p id="offlinePatientsEmpty" class="text-muted small mb-2">
              <?php echo empty($receptionist_registration_totals) ? 'No receptionists available for the selected period.' : 'Select a receptionist to view their offline registrations.'; ?>
            </p>
            <div id="offlinePatientsContainer" class="table-responsive d-none">
              <table class="table table-sm align-middle mb-0">
                <thead>
                  <tr>
                    <th>Patient</th>
                    <th>Contact</th>
                    <th>Registered</th>
                  </tr>
                </thead>
                <tbody id="offlinePatientsTableBody"></tbody>
              </table>
            </div>
          </div>
          </div>
      </div>
    </div>

    
       
    <!-- Below stays the same -->
    <div class="row mb-4 g-3">
      <div class="col-12">
        <div class="report-card">
          <h5 class="mb-4"><i class="fas fa-user-md me-2"></i>Appointments by Doctor</h5>
           <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <p class="text-muted small mb-0">Compare doctor workload, average rating, and performance for the selected period.</p>
            <?php if (!empty($doctor_department_options)): ?>
              <div class="d-flex align-items-center gap-2">
                <label for="doctorDepartmentFilter" class="text-muted small mb-0">Filter by department:</label>
                <select id="doctorDepartmentFilter" class="form-select form-select-sm" style="width:220px;">
                  <option value="">All departments</option>
                  <?php foreach ($doctor_department_options as $dept_key => $dept_label): ?>
                    <option value="<?php echo htmlspecialchars($dept_key); ?>"><?php echo htmlspecialchars($dept_label); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endif; ?>
          </div>
          <div class="table-responsive">
            <table class="table table-hover">
              <thead><tr><th>Doctor Name</th><th>Department</th><th>Appointments</th><th>Avg. Rating</th><th>Performance</th></tr></thead>
              <tbody>
              <?php if (empty($appointments_by_doctor)): ?>
                <tr><td colspan="5" class="text-center py-4">
                  <i class="fas fa-user-md fa-2x text-muted mb-2"></i>
                  <p class="text-muted">No appointment data found.</p>
                </td></tr>
              <?php else:
                $max_appointments = max(array_column($appointments_by_doctor,'appointment_count'));
                foreach ($appointments_by_doctor as $doctor):
                    $department_key = normalizeDepartmentKey($doctor['department_name'] ?? ''); ?>
                  <tr data-doctor-row data-department="<?php echo htmlspecialchars($department_key); ?>">
                    <td><strong><?php echo htmlspecialchars($doctor['doctor_name']); ?></strong></td>
                     <td><?php echo htmlspecialchars($doctor['department_name'] ?? '—'); ?></td>
                    <td><?php echo (int)$doctor['appointment_count']; ?></td>
                    <td>
                      <?php $doc_rating = (float)($doctor['avg_rating'] ?? 0); ?>
                      <?php if ($doc_rating > 0): ?>
                        <div class="d-flex align-items-center gap-2">
                          <span class="fw-semibold"><?php echo number_format($doc_rating,1); ?></span>
                          <div class="rating-stars small mb-0">
                            <?php $rounded = (int)round($doc_rating); for ($i=1; $i<=5; $i++): ?>
                              <i class="fas fa-star<?php echo $i <= $rounded ? '' : '-o'; ?>"></i>
                            <?php endfor; ?>
                          </div>
                        </div>
                      <?php else: ?>
                        <span class="text-muted small">No ratings</span>
                      <?php endif; ?>
                    </td>
                    <td><div class="progress" style="width:100px;">
                      <div class="progress-bar bg-primary" style="width:<?php echo $max_appointments>0?($doctor['appointment_count']/$max_appointments)*100:0; ?>%"></div>
                    </div></td>
                  </tr>
              <?php endforeach; ?>
                <tr id="doctorFilterEmptyRow" class="d-none">
                  <td colspan="5" class="text-center py-4">
                    <i class="fas fa-filter fa-lg text-muted mb-2"></i>
                    <p class="text-muted mb-0">No doctors match the selected department.</p>
                  </td>
                </tr>
              <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
            
    </div>
  <div class="report-card mb-3">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
        <div>
          <h5 class="mb-1"><i class="fas fa-comments me-2 text-primary"></i>Patient Feedback Report</h5>
          <p class="text-muted small mb-0">Ratings and comments aggregated by doctor and department.</p>
        </div>
        <img src="https://cdn-icons-png.flaticon.com/512/4228/4228743.png" alt="Feedback" class="report-illustration">
      </div>
      <div class="feedback-filter-controls d-flex flex-wrap gap-3 mt-3">
        <div>
          <label for="feedbackDepartmentFilter" class="feedback-filter-label">Department</label>
          <select id="feedbackDepartmentFilter" class="form-select form-select-sm">
            <option value="">All departments</option>
            <?php foreach ($feedback_department_filter_options as $dept_key => $dept_label): ?>
              <option value="<?php echo htmlspecialchars($dept_key); ?>"><?php echo htmlspecialchars($dept_label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="feedbackDoctorFilter" class="feedback-filter-label">Doctor</label>
          <select id="feedbackDoctorFilter" class="form-select form-select-sm" <?php echo empty($feedback_doctor_dataset) ? 'disabled' : ''; ?>>
            <option value=""><?php echo empty($feedback_doctor_dataset) ? 'No doctors available' : 'All doctors'; ?></option>
            <?php foreach ($feedback_doctor_dataset as $doctor_option): ?>
              <option value="<?php echo (int)($doctor_option['id'] ?? 0); ?>"><?php echo htmlspecialchars($doctor_option['name'] ?? ''); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="row g-3 align-items-stretch mt-1">
        <div class="col-xl-7">
           <div class="feedback-summary-panel h-100">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <h6 class="text-uppercase small text-muted mb-0">Doctor overview</h6>
              <span class="text-muted small" id="feedbackDoctorSummaryBadge"></span>
            </div>
            <div id="feedbackDoctorList" class="feedback-summary-list"></div>
          </div>
        </div>
        <div class="col-xl-5">
          <?php
            $overall_avg_rating = (float)($feedback_stats['avg_rating'] ?? 0);
            $overall_total_feedback = (int)($feedback_stats['total_feedback'] ?? 0);
            $overall_rating_display = number_format($overall_avg_rating, 1);
            $overall_rating_rounded = (int)round($overall_avg_rating);
          ?>
          <div class="feedback-summary-panel h-100 department-panel">
            <div>
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="text-uppercase small text-muted mb-0">Department insights</h6>
              </div>
              <div id="feedbackDepartmentList" class="feedback-summary-list"></div>
            </div>
            <div class="feedback-overall-block">
              <h6 class="text-uppercase small text-muted mb-2">Overall feedback</h6>
              <div class="feedback-overview-metrics">
                <div class="feedback-overview-card">
                  <div class="feedback-overview-value"><?php echo $overall_rating_display; ?></div>
                  <div class="feedback-overview-label">Avg. Rating</div>
                  <div class="rating-stars">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                      <i class="fas fa-star<?php echo $i <= $overall_rating_rounded ? '' : '-o'; ?>"></i>
                    <?php endfor; ?>
                  </div>
                </div>
                <div class="feedback-overview-card">
                  <div class="feedback-overview-value"><?php echo $overall_total_feedback; ?></div>
                  <div class="feedback-overview-label">Total Feedback</div>
                  <p class="text-muted small mb-0">Across all doctors</p>
                </div>
              </div>
              <p class="text-muted small mb-0 mt-2">Reporting window: <?php echo date('M j, Y', strtotime($date_from)); ?> – <?php echo date('M j, Y', strtotime($date_to)); ?>.</p>
            </div>
          </div>
        </div>
      </div>
      <div class="doctor-feedback-detail mt-3" id="doctorFeedbackDetail">
        <p class="text-muted small mb-0">Use the filters above to explore patient comments by department or individual doctor.</p>
      </div>
    </div>

    <div class="report-card mb-3"> <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        
        <span class="badge <?php echo $explicit_date_filter ? 'bg-secondary-subtle text-secondary' : 'bg-info-subtle text-info'; ?>">
          <?php echo $explicit_date_filter ? 'Filtered by selected dates' : 'Showing latest 30 updates'; ?>
        </span>
      </div><h5 class="mb-3"><i class="fas fa-user-edit me-2"></i>User Modification Log</h5>
      <?php if (empty($user_modifications)): ?>
        <p class="text-muted mb-0">
          <?php echo $explicit_date_filter
              ? 'No profile updates were recorded for the selected date range.'
              : 'No profile updates have been recorded yet.'; ?>
        </p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead><tr><th>Role</th><th>Name</th><th>Email</th><th>Last Updated</th><th>Changes</th></tr></thead>
            <tbody>
              <?php foreach ($user_modifications as $log): ?>
                <tr>
                  <td><span class="badge bg-primary-subtle text-primary text-uppercase"><?php echo htmlspecialchars($log['role']); ?></span></td>
                   <td><?php echo htmlspecialchars($log['name'] ?? ''); ?></td>
                  <td><?php echo htmlspecialchars($log['email'] ?? ''); ?></td>
                  <td><?php echo $log['created_at'] ? date('M j, Y g:i A', strtotime($log['created_at'])) : '—'; ?></td>
                  <td>
                    <div><?php echo htmlspecialchars($log['changed_fields'] ?? 'Profile updated'); ?></div>
                    
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="report-card text-center">
      <h5 class="mb-4"><i class="fas fa-download me-2"></i>Export Reports</h5>
      <div class="btn-group">
        <button class="btn btn-primary" onclick="window.print()"><i class="fas fa-print me-2"></i>Print Report</button>
        <button class="btn btn-accent" onclick="alert('CSV export functionality would be implemented here')"><i class="fas fa-file-csv me-2"></i>Export CSV</button>
        <button class="btn btn-outline-primary" onclick="alert('PDF export functionality would be implemented here')"><i class="fas fa-file-pdf me-2"></i>Export PDF</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
// Sidebar toggle for mobile
const sidebar   = document.getElementById('appSidebar');
const toggleBtn = document.getElementById('sidebarToggle');
const backdrop  = document.getElementById('sidebarBackdrop');
function closeSidebar(){ sidebar.classList.remove('open'); backdrop.classList.remove('show'); }
toggleBtn.addEventListener('click', () => {
  sidebar.classList.toggle('open');
  backdrop.classList.toggle('show');
});
backdrop.addEventListener('click', closeSidebar);
window.addEventListener('resize', ()=>{ if(window.innerWidth>992) closeSidebar(); });

// Chart data
const pieLabels    = <?php echo json_encode($pie_labels); ?>;
const pieValues    = <?php echo json_encode($pie_values, JSON_NUMERIC_CHECK); ?>;
const pieColors    = <?php echo json_encode($pie_colors); ?>;
const dailyLabels  = <?php echo json_encode($daily_labels); ?>;
const dailyValues  = <?php echo json_encode($daily_values, JSON_NUMERIC_CHECK); ?>;
const outcomeLabels = <?php echo json_encode($outcome_labels); ?>;
const outcomeValues = <?php echo json_encode($outcome_values, JSON_NUMERIC_CHECK); ?>;
const outcomeColors = <?php echo json_encode($outcome_colors); ?>;

const receptionistLabels   = <?php echo json_encode($receptionist_labels); ?>;
const receptionistConfirmed = <?php echo json_encode($receptionist_confirmed, JSON_NUMERIC_CHECK); ?>;
const receptionistRejected  = <?php echo json_encode($receptionist_rejected, JSON_NUMERIC_CHECK); ?>;
const receptionistTimeline  = <?php echo json_encode($receptionist_timeline, JSON_NUMERIC_CHECK); ?>;
const offlinePatientsByReceptionist = <?php echo json_encode((object)$offline_patients_by_receptionist, JSON_UNESCAPED_UNICODE); ?>;



const feedbackDoctorDataset = <?php echo json_encode($feedback_doctor_dataset, JSON_UNESCAPED_UNICODE); ?>;
const feedbackDepartmentDataset = <?php echo json_encode($feedback_department_dataset, JSON_UNESCAPED_UNICODE); ?>;
const feedbackDoctorComments = <?php echo json_encode((object)$feedback_detail_by_doctor, JSON_UNESCAPED_UNICODE); ?>;
const feedbackDepartmentOptions = <?php echo json_encode($feedback_department_filter_options, JSON_UNESCAPED_UNICODE); ?>;

const doctorDepartmentFilter = document.getElementById('doctorDepartmentFilter');
if (doctorDepartmentFilter) {
  const doctorRows = Array.from(document.querySelectorAll('[data-doctor-row]'));
  const emptyRow = document.getElementById('doctorFilterEmptyRow');
  const updateDoctorFilter = () => {
    const selected = doctorDepartmentFilter.value;
    let visibleCount = 0;
    doctorRows.forEach(row => {
      const matches = !selected || row.dataset.department === selected;
      row.classList.toggle('d-none', !matches);
      if (matches) {
        visibleCount++;
      }
    });
    if (emptyRow) {
      emptyRow.classList.toggle('d-none', visibleCount !== 0);
    }
  };
  doctorDepartmentFilter.addEventListener('change', updateDoctorFilter);
  updateDoctorFilter();
}
// Common small chart options
const smallFont = { size: 11 };
const commonOptions = {
  responsive: true, maintainAspectRatio: false,
  devicePixelRatio: Math.min(window.devicePixelRatio || 1, 1.5),
  plugins: { legend: { labels: { font: smallFont } }, tooltip: { bodyFont: smallFont, titleFont: smallFont } }
};

// Pie
new Chart(document.getElementById('statusChart').getContext('2d'), {
  type:'pie',
  data:{ labels: pieLabels, datasets:[{ data: pieValues, backgroundColor: pieColors, borderColor: pieColors, borderWidth: 1 }] },
  options:{ ...commonOptions, plugins:{ ...commonOptions.plugins, legend:{ position:'bottom', labels:{ font: smallFont, boxWidth:10 } } } }
});

// Line
new Chart(document.getElementById('dailyChart').getContext('2d'), {
  type:'line',
  data:{ labels: dailyLabels, datasets:[{ label:'Appointments', data: dailyValues, tension:.2, borderWidth:2, pointRadius:2, pointHoverRadius:4, fill:false }] },
  options:{
    ...commonOptions, plugins:{ ...commonOptions.plugins, legend:{ display:false } },
    scales:{ x:{ ticks:{ font: smallFont, maxRotation:0 } }, y:{ beginAtZero:true, ticks:{ precision:0, stepSize:1, font: smallFont } } }
  }
});
// Appointment outcome
new Chart(document.getElementById('outcomeChart').getContext('2d'), {
  type:'bar',
  data:{ labels: outcomeLabels, datasets:[{ data: outcomeValues, backgroundColor: outcomeColors, borderRadius:8 }] },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins, legend:{ display:false } },
    scales:{
      x:{ ticks:{ font: smallFont } },
      y:{ beginAtZero:true, ticks:{ stepSize:1, font: smallFont } }
    }
  }
});

// Receptionist stacked bar
new Chart(document.getElementById('receptionistChart').getContext('2d'), {
  type:'bar',
  data:{
    labels: receptionistLabels,
    datasets:[
      { label:'Confirmed', data: receptionistConfirmed, backgroundColor:'#2563EB', stack:'stack1', borderRadius:6 },
      { label:'Rejected', data: receptionistRejected, backgroundColor:'#DC2626', stack:'stack1', borderRadius:6 }
    ]
  },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins },
    scales:{
      x:{ stacked:true, ticks:{ font: smallFont } },
      y:{ stacked:true, beginAtZero:true, ticks:{ precision:0, font: smallFont } }
    }
  }
});

// Receptionist trend line
const trendLabels = receptionistTimeline.map(row => row.label);
const trendTotal = receptionistTimeline.map(row => row.total);
const trendConfirmed = receptionistTimeline.map(row => row.confirmed);
const trendRejected = receptionistTimeline.map(row => row.rejected);
new Chart(document.getElementById('receptionistTrendChart').getContext('2d'), {
  type:'line',
  data:{
    labels: trendLabels,
    datasets:[
      { label:'Total', data: trendTotal, borderColor:'#0EA5E9', backgroundColor:'rgba(14,165,233,.15)', fill:true, tension:.25, pointRadius:2 },
      { label:'Confirmed', data: trendConfirmed, borderColor:'#2563EB', backgroundColor:'rgba(37,99,235,.1)', fill:false, tension:.2, pointRadius:2 },
      { label:'Rejected', data: trendRejected, borderColor:'#DC2626', backgroundColor:'rgba(220,38,38,.1)', fill:false, tension:.2, pointRadius:2 }
    ]
  },
  options:{
    ...commonOptions,
    plugins:{ ...commonOptions.plugins },
    scales:{
      x:{ ticks:{ font: smallFont } },
      y:{ beginAtZero:true, ticks:{ precision:0, font: smallFont } }
    }
  }
});

const feedbackDepartmentSelect = document.getElementById('feedbackDepartmentFilter');
const feedbackDoctorSelect = document.getElementById('feedbackDoctorFilter');
const doctorFeedbackDetail = document.getElementById('doctorFeedbackDetail');
const feedbackDoctorList = document.getElementById('feedbackDoctorList');
const feedbackDepartmentList = document.getElementById('feedbackDepartmentList');
const feedbackDoctorSummaryBadge = document.getElementById('feedbackDoctorSummaryBadge');
const offlineReceptionistFilter = document.getElementById('offlineReceptionistFilter');
const offlinePatientsTableBody = document.getElementById('offlinePatientsTableBody');
const offlinePatientsContainer = document.getElementById('offlinePatientsContainer');
const offlinePatientsEmptyState = document.getElementById('offlinePatientsEmpty');
const escapeHtml = (value = '') => value
  .toString()
  .replace(/&/g, '&amp;')
  .replace(/</g, '&lt;')
  .replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;')
  .replace(/'/g, '&#039;');

const formatDateLabel = (dateString) => {
  if (!dateString) return '';
  const date = new Date(dateString);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
};
const formatDateTime = (dateString) => {
  if (!dateString) {
    return '—';
  }
  const date = new Date(dateString);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }
  return date.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit'
  });
};
const doctorLookup = feedbackDoctorDataset.reduce((map, doctor) => {
  if (doctor && typeof doctor.id !== 'undefined') {
    map[String(doctor.id)] = doctor;
  }
  return map;
}, {});

const getDepartmentLabel = (deptKey) => {
  if (!deptKey) {
    return 'All departments';
  }
  if (feedbackDepartmentOptions && feedbackDepartmentOptions[deptKey]) {
    return feedbackDepartmentOptions[deptKey];
  }
  const match = feedbackDepartmentDataset.find(dept => dept.department_key === deptKey);
  return match?.department_name || 'Department';
};

const renderStarIcons = (ratingValue) => {
  const rounded = Math.round(Number(ratingValue) || 0);
  let stars = '';
  for (let i = 1; i <= 5; i += 1) {
    stars += `<i class="fas fa-star${i <= rounded ? '' : '-o'}"></i>`;
  }
  return stars;
};

const getDoctorsForDepartment = (deptKey) => {
  if (!deptKey) {
    return feedbackDoctorDataset.slice();
  }
  return feedbackDoctorDataset.filter(doc => doc.department_key === deptKey);
};

function renderDoctorSummary() {
  if (!feedbackDoctorList) return;
  const deptKey = feedbackDepartmentSelect?.value || '';
  const doctors = getDoctorsForDepartment(deptKey);
  const selectedDoctorId = feedbackDoctorSelect?.value || '';
  if (!doctors.length) {
    feedbackDoctorList.innerHTML = '<p class="text-muted small mb-0">No doctors available for the selected department.</p>';
    if (feedbackDoctorSummaryBadge) {
      const badgeText = deptKey ? `0 doctors in ${getDepartmentLabel(deptKey)}` : '0 doctors';
      feedbackDoctorSummaryBadge.textContent = badgeText;
    }
    return;
  }
  const sorted = doctors.slice().sort((a, b) => {
    const countDiff = (Number(b.total_feedback) || 0) - (Number(a.total_feedback) || 0);
    if (countDiff !== 0) return countDiff;
    return (a.name || '').localeCompare(b.name || '');
  });
  if (feedbackDoctorSummaryBadge) {
    const label = deptKey
      ? `${sorted.length} doctor${sorted.length === 1 ? '' : 's'} in ${getDepartmentLabel(deptKey)}`
      : `${sorted.length} doctor${sorted.length === 1 ? '' : 's'}`;
    feedbackDoctorSummaryBadge.textContent = label;
  }
  feedbackDoctorList.innerHTML = sorted.map(doc => {
    const isActive = selectedDoctorId && String(doc.id) === selectedDoctorId;
    const feedbackCount = Number(doc.total_feedback) || 0;
    return `
      <button type="button" class="feedback-doctor-card${isActive ? ' active' : ''}" data-doctor-id="${doc.id}">
        <div>
          <strong class="d-block mb-1">${escapeHtml(doc.name || 'Doctor')}</strong>
          <span class="text-muted small d-block mb-1">${escapeHtml(doc.department_name || 'Unassigned')}</span>
          <div class="rating-stars small">${renderStarIcons(doc.avg_rating)}</div>
        </div>
        <div class="text-end">
          <div class="feedback-count">${feedbackCount}</div>
          <span class="badge bg-primary-subtle text-primary">${(Number(doc.avg_rating) || 0).toFixed(1)} ★</span>
        </div>
      </button>
    `;
  }).join('');
}

function renderDepartmentSummary() {
  if (!feedbackDepartmentList) return;
  const deptKey = feedbackDepartmentSelect?.value || '';
  let dataset = deptKey
    ? feedbackDepartmentDataset.filter(dept => dept.department_key === deptKey)
    : feedbackDepartmentDataset.filter(dept => dept.has_feedback);
  if (!dataset.length) {
    feedbackDepartmentList.innerHTML = `<p class="text-muted small mb-0">${deptKey ? 'No feedback recorded for this department yet.' : 'No department-level feedback captured in this period.'}</p>`;
    return;
  }
  if (!deptKey) {
    dataset = dataset.slice(0, 4);
  }
  const maxCount = dataset.reduce((max, dept) => Math.max(max, Number(dept.total_feedback) || 0), 0) || 1;
  feedbackDepartmentList.innerHTML = dataset.map(dept => {
    const total = Number(dept.total_feedback) || 0;
    const percentage = Math.round((total / maxCount) * 100);
    return `
      <div class="feedback-department-card">
        <div class="d-flex justify-content-between align-items-center">
          <div>
            <strong>${escapeHtml(dept.department_name || 'Department')}</strong>
            <p class="text-muted small mb-0">${(Number(dept.avg_rating) || 0).toFixed(1)} ★ average rating</p>
          </div>
          <span class="badge bg-light text-dark">${total} feedback</span>
        </div>
        <div class="feedback-progress">
          <div class="feedback-progress-bar" style="width:${percentage}%"></div>
        </div>
      </div>
    `;
  }).join('');
}


const collectComments = (doctorIds, limit = 5) => {
  if (!Array.isArray(doctorIds) || doctorIds.length === 0) {
    return [];
  }
  const comments = [];
  doctorIds.forEach(id => {
    const entries = feedbackDoctorComments[String(id)] || [];
    entries.forEach(entry => {
      comments.push({ ...entry, doctor_id: id });
    });
  });
  comments.sort((a, b) => new Date(b.created_at || 0) - new Date(a.created_at || 0));
  return typeof limit === 'number' ? comments.slice(0, limit) : comments;
};
      const calculateFeedbackStats = (doctorIds) => {
  if (!Array.isArray(doctorIds) || doctorIds.length === 0) {
    return { totalFeedback: 0, avgRating: 0 };
  }
  let totalFeedback = 0;
  let weightedSum = 0;
  doctorIds.forEach(id => {
    const doctor = doctorLookup[String(id)];
    if (!doctor) {
      return;
    }
    const count = Number(doctor.total_feedback) || 0;
    const rating = Number(doctor.avg_rating) || 0;
    totalFeedback += count;
    weightedSum += rating * count;
  });
  const avgRating = totalFeedback > 0 ? weightedSum / totalFeedback : 0;
  return { totalFeedback, avgRating };
};

function renderFeedbackComments() {
  if (!doctorFeedbackDetail) return;
  const doctorId = feedbackDoctorSelect?.value || '';
  const deptKey = feedbackDepartmentSelect?.value || '';
  let doctorIds = [];
  if (doctorId) {
    doctorIds = [doctorId];
  } else if (deptKey) {
    doctorIds = getDoctorsForDepartment(deptKey).map(doc => String(doc.id));
  } else {
    doctorIds = Object.keys(feedbackDoctorComments);
  }
  doctorIds = doctorIds.filter(Boolean);
  const comments = doctorIds.length ? collectComments(doctorIds, doctorId ? 6 : 8) : [];
  const stats = calculateFeedbackStats(doctorIds);
  let title = 'All departments';
  let subtitle = 'Latest patient feedback across the hospital.';
  if (doctorId && doctorLookup[doctorId]) {
    title = doctorLookup[doctorId].name || 'Doctor';
    subtitle = doctorLookup[doctorId].department_name || '—';
  } else if (deptKey) {
    const deptLabel = getDepartmentLabel(deptKey);
    title = `${deptLabel} Department`;
    subtitle = doctorIds.length
      ? `Recent reviews covering ${doctorIds.length} doctor${doctorIds.length === 1 ? '' : 's'}.`
      : 'No doctors available in this department.';
  }
  let commentsMarkup = '<p class="text-muted small mb-0">No patient feedback available for the selected filters.</p>';
  if (comments.length) {
    const showDoctorLabel = !doctorId;
    commentsMarkup = '<ul class="doctor-feedback-comments list-unstyled mb-0">' + comments.map(comment => {
      const ratingBadge = `<span class=\"badge bg-primary-subtle text-primary me-2\">${(Number(comment.rating) || 0).toFixed(1)} ★</span>`;
      const patient = escapeHtml(comment.patient_name || 'Anonymous');
      const createdAt = formatDateLabel(comment.created_at);
      const doctorName = showDoctorLabel ? `<small class=\"text-muted d-block\">${escapeHtml(comment.doctor_name || doctorLookup[String(comment.doctor_id)]?.name || '')}</small>` : '';
      const message = escapeHtml(comment.feedback_text || '');
      return `<li>${ratingBadge}<strong>${patient}</strong>${createdAt ? `<small>${createdAt}</small>` : ''}${doctorName}<div>${message || '<em class=\"text-muted\">No comment left.</em>'}</div></li>`;
    }).join('') + '</ul>';
  }
  doctorFeedbackDetail.innerHTML = `
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
      <div>
        <h6 class="mb-1">${escapeHtml(title)}</h6>
      </div>
      <div class="doctor-feedback-metrics d-flex text-center flex-wrap">
        <div>
           <div class="metric-value">${stats.avgRating.toFixed(1)}</div>
          <div class="metric-label">Avg. Rating</div>
        </div>
        <div>
          <div class="metric-value">${stats.totalFeedback}</div>
          <div class="metric-label">Total Feedback</div>
        </div>
      </div>
    </div>
    <div class="mt-3">${commentsMarkup}</div>
  `;
  doctorFeedbackDetail.classList.toggle('active', comments.length > 0);
}

function populateDoctorOptions() {
  if (!feedbackDoctorSelect) return;
  const departmentKey = feedbackDepartmentSelect?.value || '';
  const relevantDoctors = feedbackDoctorDataset.filter(doc => !departmentKey || doc.department_key === departmentKey);
  const previousValue = feedbackDoctorSelect.value;
  feedbackDoctorSelect.innerHTML = '';
  const placeholder = document.createElement('option');
  placeholder.value = '';
  placeholder.textContent = relevantDoctors.length === 0
    ? 'No doctors available'
    : departmentKey ? 'All doctors in department' : 'All doctors';
  feedbackDoctorSelect.appendChild(placeholder);
  relevantDoctors.forEach(doc => {
    const option = document.createElement('option');
    option.value = String(doc.id);
    option.textContent = doc.name || 'Doctor';
    feedbackDoctorSelect.appendChild(option);
  });
  const canSelect = relevantDoctors.length > 0;
  feedbackDoctorSelect.disabled = !canSelect;
  if (canSelect && relevantDoctors.some(doc => String(doc.id) === previousValue)) {
    feedbackDoctorSelect.value = previousValue;
  } else {
    feedbackDoctorSelect.value = '';
  
  }
}

function renderFeedbackPanels() {
  renderDoctorSummary();
  renderDepartmentSummary();
  renderFeedbackComments();
}
function applyFeedbackFilters() {
  renderFeedbackPanels();
}

function resetDoctorDetail() {
  if (!doctorFeedbackDetail) return;
  doctorFeedbackDetail.innerHTML = '<p class="text-muted small mb-0">Use the filters above to explore patient comments by department or individual doctor.</p>';
  doctorFeedbackDetail.classList.remove('active');
}
if (offlineReceptionistFilter && offlinePatientsTableBody && offlinePatientsContainer && offlinePatientsEmptyState) {
  const renderOfflinePatients = (receptionistId) => {
    if (!receptionistId) {
      offlinePatientsContainer.classList.add('d-none');
      offlinePatientsEmptyState.classList.remove('d-none');
      offlinePatientsEmptyState.textContent = 'Select a receptionist to view their offline registrations.';
      return;
    }
    const dataset = offlinePatientsByReceptionist?.[receptionistId];
    const patients = Array.isArray(dataset?.patients) ? dataset.patients : [];
    if (!patients.length) {
      offlinePatientsContainer.classList.add('d-none');
      offlinePatientsEmptyState.classList.remove('d-none');
      offlinePatientsEmptyState.textContent = 'No offline patients found for the selected receptionist in this period.';
      return;
    }
    const rows = patients.map((patient) => {
      const contactParts = [];
      if (patient.email) {
        contactParts.push(escapeHtml(patient.email));
      }
      if (patient.phone) {
        contactParts.push(escapeHtml(patient.phone));
      }
      const contactHtml = contactParts.length ? contactParts.join('<br>') : '<span class="text-muted small">No contact</span>';
      return `
        <tr>
          <td><strong>${escapeHtml(patient.name || '—')}</strong></td>
          <td>${contactHtml}</td>
          <td>${escapeHtml(formatDateTime(patient.created_at))}</td>
        </tr>
      `;
    }).join('');
    offlinePatientsTableBody.innerHTML = rows;
    offlinePatientsEmptyState.classList.add('d-none');
    offlinePatientsContainer.classList.remove('d-none');
  };

  offlineReceptionistFilter.addEventListener('change', (event) => {
    renderOfflinePatients(event.target.value);
  });
}
if (feedbackDepartmentSelect) {
  feedbackDepartmentSelect.addEventListener('change', () => {
    populateDoctorOptions();
    applyFeedbackFilters();
  });
}
if (feedbackDoctorSelect) {
  feedbackDoctorSelect.addEventListener('change', () => {
    renderDoctorSummary();
    renderFeedbackComments();
  });
}
if (feedbackDoctorList) {
  feedbackDoctorList.addEventListener('click', (event) => {
    const target = event.target.closest('[data-doctor-id]');
    if (!target || !feedbackDoctorSelect || feedbackDoctorSelect.disabled) {
      return;
    }
    const doctorId = target.getAttribute('data-doctor-id');
    if (doctorId) {
      feedbackDoctorSelect.value = doctorId;
      renderDoctorSummary();
      renderFeedbackComments();
    }
  });
}

populateDoctorOptions();

resetDoctorDetail();
applyFeedbackFilters();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
