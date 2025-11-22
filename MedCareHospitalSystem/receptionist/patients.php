<?php
require_once '../config/config.php';

if (!isset($_SESSION['receptionist_id']) || ($_SESSION['user_type'] ?? '') !== 'receptionist') {
    $redirectParam = urlencode($_SERVER['REQUEST_URI'] ?? 'patients.php');
    header('Location: login.php?redirect=' . $redirectParam);
    exit();
}

$receptionist_name = $_SESSION['receptionist_name'] ?? 'Receptionist';
$errors = [];
$patients = [];
$appointments_by_patient = [];
$has_registered_by_column = false;
$registration_success = '';
$credential_hint = '';
$appointment_feedback = '';

$form_values = [
    'name' => '',
    'email' => '',
    'gender' => '',
    'national_id' => '',
    'date_of_birth' => '',
      'phone' => '',
    'address' => '',
    'allergy' => '',
];
$appointment_values = [
    'doctor_id' => 0,
    'appointment_date' => '',
    'appointment_time' => '',
    'reason' => '',
];
$doctor_options = [];

try {
    $column_stmt = $pdo->query("SHOW COLUMNS FROM patients LIKE 'registered_by_receptionist_id'");
    $has_registered_by_column = $column_stmt !== false && $column_stmt->fetch(PDO::FETCH_ASSOC) !== false;
} catch (PDOException $e) {
    // Older database schemas might not have the optional column. We'll simply skip it.
    $has_registered_by_column = false;
}

function generatePlaceholderEmailForOfflinePatient(PDO $pdo): string
{
    do {
        $placeholder = 'offline+' . bin2hex(random_bytes(4)) . '@example.local';
        $stmt = $pdo->prepare('SELECT 1 FROM patients WHERE email = ? LIMIT 1');
        $stmt->execute([$placeholder]);
    } while ($stmt->fetchColumn());

    return $placeholder;
}

if (!function_exists('generateSlots24')) {
    function generateSlots24(string $startHms, string $endHms, int $intervalMinutes = 30): array
    {
        $slots = [];
        try {
            $start = DateTime::createFromFormat('H:i:s', $startHms);
            $end   = DateTime::createFromFormat('H:i:s', $endHms);
            if (!$start || !$end) {
                return $slots;
            }
            $cursor = clone $start;
            while ($cursor <= $end) {
                $slots[] = $cursor->format('H:i');
                $cursor->modify("+{$intervalMinutes} minutes");
            }
        } catch (Throwable $e) {
            return $slots;
        }
        return $slots;
    }
}

if (!function_exists('normalizeToHms')) {
    function normalizeToHms(string $timeStr): ?string
    {
        $ts = strtotime($timeStr);
        if ($ts === false) {
            return null;
        }
        return date('H:i:s', $ts);
    }
}

function fetchDoctorScheduleForReceptionist(PDO $pdo, int $doctorId): array
{
    $working_days_array = [];
    $availability_schedule = [];
    $slot_overrides = [];
    $booked_slots = [];

    try {
        $stmt = $pdo->prepare("
            SELECT ad.day_name AS available_day, da.start_time, da.end_time
              FROM doctor_availability da
              JOIN availableday ad ON da.available_day_id = ad.id
             WHERE da.doctor_id = ? AND da.is_active = 1
          ORDER BY ad.sort_order
        ");
        $stmt->execute([$doctorId]);
        $availability_data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($availability_data as $availability) {
            $day = $availability['available_day'];
            $working_days_array[] = $day;
            $availability_schedule[$day] = [
                'start_time' => $availability['start_time'],
                'end_time'   => $availability['end_time'],
            ];
        }
    } catch (PDOException $e) {
        $working_days_array = [];
        $availability_schedule = [];
    }

    try {
        $stmt = $pdo->prepare('SELECT slot_date, slot_time, is_available FROM doctor_slot_overrides WHERE doctor_id = ?');
        $stmt->execute([$doctorId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $date = $row['slot_date'];
            $hm = date('H:i', strtotime($row['slot_time']));
            if (!isset($slot_overrides[$date])) {
                $slot_overrides[$date] = [];
            }
            $slot_overrides[$date][$hm] = [
                'is_available' => (bool) $row['is_available'],
            ];
        }
    } catch (PDOException $e) {
        $slot_overrides = [];
    }

    try {
        $stmt = $pdo->prepare("SELECT appointment_date, appointment_time, status FROM appointments WHERE doctor_id = ? AND appointment_date >= CURDATE() AND LOWER(status) IN ('pending','confirmed','completed')");
        $stmt->execute([$doctorId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $date = $row['appointment_date'];
            $hm = date('H:i', strtotime($row['appointment_time']));
            $status = strtolower($row['status'] ?? 'pending');
            if (!isset($booked_slots[$date])) {
                $booked_slots[$date] = [];
            }
            $booked_slots[$date][$hm] = $status;
        }
    } catch (PDOException $e) {
        $booked_slots = [];
    }

    $all_time_slots = [];
    foreach ($availability_schedule as $day => $schedule) {
        $all_time_slots[$day] = generateSlots24($schedule['start_time'], $schedule['end_time'], 30);
    }

    $slot_state_map = [];
    foreach ($booked_slots as $date => $slotsByTime) {
        foreach ($slotsByTime as $hm => $status) {
            $stateType = in_array($status, ['confirmed', 'completed'], true) ? 'booked' : ($status === 'pending' ? 'pending' : 'booked');
            if (!isset($slot_state_map[$date])) {
                $slot_state_map[$date] = [];
            }
            $statusLower = strtolower((string) $status);
            $label = match ($statusLower) {
                'confirmed', 'completed' => 'Occupied',
                'pending' => 'Unavailable',
                default => ucfirst($status),
            };
            $slot_state_map[$date][$hm] = [
                'state' => $stateType,
                'label' => $label,
            ];
        }
    }

    foreach ($slot_overrides as $date => $slotsByTime) {
        foreach ($slotsByTime as $hm => $override) {
            if ($override['is_available']) {
                continue;
            }
            if (isset($slot_state_map[$date][$hm]) && in_array($slot_state_map[$date][$hm]['state'], ['booked', 'pending'], true)) {
                continue;
            }
            if (!isset($slot_state_map[$date])) {
                $slot_state_map[$date] = [];
            }
            $slot_state_map[$date][$hm] = [
                'state' => 'closed',
                'label' => 'Closed',
            ];
        }
    }

    return [
        'working_days' => $working_days_array,
        'availability_schedule' => $availability_schedule,
        'all_time_slots' => $all_time_slots,
        'slot_state_map' => $slot_state_map,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_offline'])) {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        $form_values['name']         = sanitizeInput($_POST['name'] ?? '');
        $form_values['email']        = sanitizeInput($_POST['email'] ?? '');
        $form_values['gender']       = sanitizeInput($_POST['gender'] ?? '');
        $form_values['national_id']  = sanitizeInput($_POST['national_id'] ?? '');
        $form_values['date_of_birth'] = trim($_POST['date_of_birth'] ?? '');
        $form_values['phone']        = sanitizeInput($_POST['phone'] ?? '');
        $form_values['address']      = sanitizeInput($_POST['address'] ?? '');
        $form_values['allergy']      = sanitizeInput($_POST['allergy'] ?? '');
        $appointment_values['doctor_id'] = (int) ($_POST['doctor_id'] ?? 0);
        $appointment_values['appointment_date'] = sanitizeInput($_POST['appointment_date'] ?? '');
        $appointment_values['appointment_time'] = sanitizeInput($_POST['appointment_time'] ?? '');
        $appointment_values['reason'] = sanitizeInput($_POST['appointment_reason'] ?? '');

        $generated_password = !empty($_POST['password']) ? $_POST['password'] : bin2hex(random_bytes(6));
        $used_placeholder_email = false;
        $appointment_time_hms = null;
        $appointment_schedule = [];

        if ($form_values['name'] === '') {
            $errors[] = 'Full name is required for offline registration.';
        }

        if ($form_values['email'] === '') {
            $used_placeholder_email = true;
            $form_values['email'] = generatePlaceholderEmailForOfflinePatient($pdo);
        } elseif (!isValidEmail($form_values['email'])) {
            $errors[] = 'Please provide a valid email address or leave it blank for offline patients.';
        }

        if ($form_values['gender'] === '' || !in_array($form_values['gender'], getGenderOptions())) {
            $errors[] = 'Please select a valid gender.';
        }

        if ($form_values['national_id'] === '') {
            $errors[] = 'National ID is required.';
        } elseif (!isValidNationalId($form_values['national_id'])) {
            $errors[] = 'National ID must be exactly 10 digits.';
        }

        $date_of_birth = null;
        if ($form_values['date_of_birth'] === '') {
            $errors[] = 'Date of birth is required.';
        } else {
            $dt = DateTime::createFromFormat('Y-m-d', $form_values['date_of_birth']);
            $dt_errors = DateTime::getLastErrors();
            if (!$dt || !empty($dt_errors['warning_count']) || !empty($dt_errors['error_count'])) {
                $errors[] = 'Please enter a valid date of birth (YYYY-MM-DD).';
            } else {
                $today = new DateTime('today');
                if ($dt > $today) {
                    $errors[] = 'Date of birth cannot be in the future.';
                } elseif ((int) $dt->diff($today)->y > 120) {
                    $errors[] = 'Date of birth must result in an age between 0 and 120.';
                } else {
                    $date_of_birth = $dt->format('Y-m-d');
                }
            }
        }

        if ($form_values['phone'] === '') {
            $errors[] = 'Valid phone number is required.';
        }

        if ($form_values['address'] === '') {
            $errors[] = 'Address is required.';
        }

        if (!empty($form_values['allergy']) && mb_strlen($form_values['allergy']) > 2000) {
            $errors[] = 'Allergy notes must be 2000 characters or fewer.';
        }

        $appointment_requested = $appointment_values['doctor_id'] > 0
            || $appointment_values['appointment_date'] !== ''
            || $appointment_values['appointment_time'] !== ''
            || $appointment_values['reason'] !== '';

        if ($appointment_requested) {
            if ($appointment_values['doctor_id'] <= 0) {
                $errors[] = 'Please select a doctor for the appointment.';
            }

            $appointment_time_hms = normalizeToHms($appointment_values['appointment_time']);
            if ($appointment_values['appointment_date'] === '') {
                $errors[] = 'Please select an appointment date.';
            } elseif (strtotime($appointment_values['appointment_date']) < strtotime(date('Y-m-d'))) {
                $errors[] = 'Appointment date cannot be in the past.';
            }

            if ($appointment_values['appointment_time'] === '') {
                $errors[] = 'Please choose an appointment time.';
            } elseif (!$appointment_time_hms) {
                $errors[] = 'Invalid appointment time selected.';
            }

            if ($appointment_values['reason'] === '') {
                $errors[] = 'Provide a brief reason for the appointment.';
            }

            if ($appointment_values['doctor_id'] > 0) {
                $appointment_schedule = fetchDoctorScheduleForReceptionist($pdo, $appointment_values['doctor_id']);
                $working_days_array = $appointment_schedule['working_days'];
                $availability_schedule = $appointment_schedule['availability_schedule'];
                $slot_state_map = $appointment_schedule['slot_state_map'];

                if ($appointment_values['appointment_date'] !== '') {
                    $selected_day = date('l', strtotime($appointment_values['appointment_date']));
                    if (!in_array($selected_day, $working_days_array, true)) {
                        $errors[] = 'Doctor is not available on ' . $selected_day . 's.';
                    }
                }

                if ($appointment_values['appointment_date'] !== '' && $appointment_time_hms) {
                    $selected_day = date('l', strtotime($appointment_values['appointment_date']));
                    $slot_hm = substr($appointment_time_hms, 0, 5);

                    if (!isset($availability_schedule[$selected_day])) {
                        $errors[] = 'No working hours configured for the selected day.';
                    } else {
                        $day_schedule = $availability_schedule[$selected_day];
                        $start_hm = substr($day_schedule['start_time'], 0, 5);
                        $end_hm = substr($day_schedule['end_time'], 0, 5);

                        if ($slot_hm < $start_hm || $slot_hm > $end_hm) {
                            $errors[] = 'Selected time is outside the doctor\'s working hours.';
                        }
                    }

                    $selected_dt = strtotime($appointment_values['appointment_date'] . ' ' . $appointment_time_hms);
                    $now = time();
                    if ($selected_dt !== false) {
                        $selectedDate = date('Y-m-d', $selected_dt);
                        $today = date('Y-m-d', $now);
                        if ($selected_dt < $now) {
                            $errors[] = 'The selected time has already passed.';
                        } elseif ($selectedDate === $today && ($selected_dt - $now) < 3600) {
                            $errors[] = 'Same-day appointments must be scheduled at least 1 hour in advance.';
                        }
                    }

                    if (isset($slot_state_map[$appointment_values['appointment_date']][$slot_hm])) {
                        $state = $slot_state_map[$appointment_values['appointment_date']][$slot_hm]['state'];
                        $label = $slot_state_map[$appointment_values['appointment_date']][$slot_hm]['label'];
                        if (in_array($state, ['booked', 'pending', 'closed'], true)) {
                            $errors[] = 'The selected time slot is not available (' . $label . ').';
                        }
                    }
                }
            }
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare('SELECT id FROM patients WHERE email = ?');
                $stmt->execute([$form_values['email']]);
                if ($stmt->fetch()) {
                    $errors[] = 'Email address is already registered.';
                }
            } catch (PDOException $e) {
                $errors[] = 'Unable to verify email uniqueness at this time.';
            }
        }

       if (empty($errors) && patientNationalIdExists($pdo, $form_values['national_id'])) {
            $errors[] = 'A patient with this national ID already exists.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                $columns = ['name', 'email', 'password', 'gender', 'national_id', 'date_of_birth', 'phone', 'address', 'allergy'];
                $values = [
                    $form_values['name'],
                    $form_values['email'],
                    hashPassword($generated_password),
                    $form_values['gender'],
                    $form_values['national_id'],
                    $date_of_birth,
                    $form_values['phone'],
                    $form_values['address'],
                    $form_values['allergy'],
                ];

                if ($has_registered_by_column) {
                    $columns[] = 'registered_by_receptionist_id';
                    $values[] = (int) $_SESSION['receptionist_id'];
                }

                $placeholderSql = implode(', ', array_fill(0, count($columns), '?'));
                $sql = 'INSERT INTO patients (' . implode(', ', $columns) . ') VALUES (' . $placeholderSql . ')';

                $stmt = $pdo->prepare($sql);
                $stmt->execute($values);

                $patient_id = (int) $pdo->lastInsertId();

                if ($appointment_requested) {
                    $stmt = $pdo->prepare('INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, notes, status, created_at) VALUES (?, ?, ?, ?, ?, "Pending", NOW())');
                    $stmt->execute([
                        $patient_id,
                        $appointment_values['doctor_id'],
                        $appointment_values['appointment_date'],
                        $appointment_time_hms,
                        $appointment_values['reason'],
                    ]);
        $appointment_values['appointment_date'] = sanitizeInput($_POST['appointment_date'] ?? '');
        $appointment_values['appointment_time'] = sanitizeInput($_POST['appointment_time'] ?? '');
        $appointment_values['reason'] = sanitizeInput($_POST['appointment_reason'] ?? '');

        $generated_password = !empty($_POST['password']) ? $_POST['password'] : bin2hex(random_bytes(6));
        $used_placeholder_email = false;
        $appointment_time_hms = null;
        $appointment_schedule = [];

        if ($form_values['name'] === '') {
            $errors[] = 'Full name is required for offline registration.';
        }

        if ($form_values['email'] === '') {
            $used_placeholder_email = true;
            $form_values['email'] = generatePlaceholderEmailForOfflinePatient($pdo);
        } elseif (!isValidEmail($form_values['email'])) {
            $errors[] = 'Please provide a valid email address or leave it blank for offline patients.';
        }

        if ($form_values['gender'] === '' || !in_array($form_values['gender'], getGenderOptions())) {
            $errors[] = 'Please select a valid gender.';
        }

        if ($form_values['national_id'] === '') {
            $errors[] = 'National ID is required.';
        } elseif (!isValidNationalId($form_values['national_id'])) {
            $errors[] = 'National ID must be exactly 10 digits.';
        }

        $date_of_birth = null;
        if ($form_values['date_of_birth'] === '') {
            $errors[] = 'Date of birth is required.';
        } else {
            $dt = DateTime::createFromFormat('Y-m-d', $form_values['date_of_birth']);
            $dt_errors = DateTime::getLastErrors();
            if (!$dt || !empty($dt_errors['warning_count']) || !empty($dt_errors['error_count'])) {
                $errors[] = 'Please enter a valid date of birth (YYYY-MM-DD).';
            } else {
                $today = new DateTime('today');
                if ($dt > $today) {
                    $errors[] = 'Date of birth cannot be in the future.';
                } elseif ((int) $dt->diff($today)->y > 120) {
                    $errors[] = 'Date of birth must result in an age between 0 and 120.';
                } else {
                    $date_of_birth = $dt->format('Y-m-d');
                }
            }
        }

        if ($form_values['phone'] === '') {
            $errors[] = 'Valid phone number is required.';
        }

        if ($form_values['address'] === '') {
            $errors[] = 'Address is required.';
        }

        if (!empty($form_values['allergy']) && mb_strlen($form_values['allergy']) > 2000) {
            $errors[] = 'Allergy notes must be 2000 characters or fewer.';
        }

        $appointment_requested = $appointment_values['doctor_id'] > 0
            || $appointment_values['appointment_date'] !== ''
            || $appointment_values['appointment_time'] !== ''
            || $appointment_values['reason'] !== '';

        if ($appointment_requested) {
            if ($appointment_values['doctor_id'] <= 0) {
                $errors[] = 'Please select a doctor for the appointment.';
            }

            $appointment_time_hms = normalizeToHms($appointment_values['appointment_time']);
            if ($appointment_values['appointment_date'] === '') {
                $errors[] = 'Please select an appointment date.';
            } elseif (strtotime($appointment_values['appointment_date']) < strtotime(date('Y-m-d'))) {
                $errors[] = 'Appointment date cannot be in the past.';
            }

            if ($appointment_values['appointment_time'] === '') {
                $errors[] = 'Please choose an appointment time.';
            } elseif (!$appointment_time_hms) {
                $errors[] = 'Invalid appointment time selected.';
            }

            if ($appointment_values['reason'] === '') {
                $errors[] = 'Provide a brief reason for the appointment.';
            }

            if ($appointment_values['doctor_id'] > 0) {
                $appointment_schedule = fetchDoctorScheduleForReceptionist($pdo, $appointment_values['doctor_id']);
                $working_days_array = $appointment_schedule['working_days'];
                $availability_schedule = $appointment_schedule['availability_schedule'];
                $slot_state_map = $appointment_schedule['slot_state_map'];

                if ($appointment_values['appointment_date'] !== '') {
                    $selected_day = date('l', strtotime($appointment_values['appointment_date']));
                    if (!in_array($selected_day, $working_days_array, true)) {
                        $errors[] = 'Doctor is not available on ' . $selected_day . 's.';
                    }
                }

                if ($appointment_values['appointment_date'] !== '' && $appointment_time_hms) {
                    $selected_day = date('l', strtotime($appointment_values['appointment_date']));
                    $slot_hm = substr($appointment_time_hms, 0, 5);

                    if (!isset($availability_schedule[$selected_day])) {
                        $errors[] = 'No working hours configured for the selected day.';
                    } else {
                        $day_schedule = $availability_schedule[$selected_day];
                        $start_hm = substr($day_schedule['start_time'], 0, 5);
                        $end_hm = substr($day_schedule['end_time'], 0, 5);

                        if ($slot_hm < $start_hm || $slot_hm > $end_hm) {
                            $errors[] = 'Selected time is outside the doctor\'s working hours.';
                        }
                    }

                    $selected_dt = strtotime($appointment_values['appointment_date'] . ' ' . $appointment_time_hms);
                    $now = time();
                    if ($selected_dt !== false) {
                        $selectedDate = date('Y-m-d', $selected_dt);
                        $today = date('Y-m-d', $now);
                        if ($selected_dt < $now) {
                            $errors[] = 'The selected time has already passed.';
                        } elseif ($selectedDate === $today && ($selected_dt - $now) < 3600) {
                            $errors[] = 'Same-day appointments must be scheduled at least 1 hour in advance.';
                        }
                    }

                    if (isset($slot_state_map[$appointment_values['appointment_date']][$slot_hm])) {
                        $state = $slot_state_map[$appointment_values['appointment_date']][$slot_hm]['state'];
                        $label = $slot_state_map[$appointment_values['appointment_date']][$slot_hm]['label'];
                        if (in_array($state, ['booked', 'pending', 'closed'], true)) {
                            $errors[] = 'The selected time slot is not available (' . $label . ').';
                        }
                    }
                }
            }
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare('SELECT id FROM patients WHERE email = ?');
                $stmt->execute([$form_values['email']]);
                if ($stmt->fetch()) {
                    $errors[] = 'Email address is already registered.';
                }
            } catch (PDOException $e) {
                $errors[] = 'Unable to verify email uniqueness at this time.';
            }
        }

       if (empty($errors) && patientNationalIdExists($pdo, $form_values['national_id'])) {
            $errors[] = 'A patient with this national ID already exists.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                $columns = ['name', 'email', 'password', 'gender', 'national_id', 'date_of_birth', 'phone', 'address', 'allergy'];
                $values = [
                    $form_values['name'],
                    $form_values['email'],
                    hashPassword($generated_password),
                    $form_values['gender'],
                    $form_values['national_id'],
                    $date_of_birth,
                    $form_values['phone'],
                    $form_values['address'],
                    $form_values['allergy'],
                ];

                if ($has_registered_by_column) {
                    $columns[] = 'registered_by_receptionist_id';
                    $values[] = (int) $_SESSION['receptionist_id'];
                }

                $placeholderSql = implode(', ', array_fill(0, count($columns), '?'));
                $sql = 'INSERT INTO patients (' . implode(', ', $columns) . ') VALUES (' . $placeholderSql . ')';

                $stmt = $pdo->prepare($sql);
                $stmt->execute($values);

                $patient_id = (int) $pdo->lastInsertId();

                if ($appointment_requested) {
                    $stmt = $pdo->prepare('INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, notes, status, created_at) VALUES (?, ?, ?, ?, ?, "Pending", NOW())');
                    $stmt->execute([
                        $patient_id,
                        $appointment_values['doctor_id'],
                        $appointment_values['appointment_date'],
                        $appointment_time_hms,
                        $appointment_values['reason'],
                    ]);
                    $appointment_feedback = ' Appointment request captured for the selected doctor.';
                }

                $pdo->commit();

                $registration_success = 'Offline patient registered successfully.';
                if ($used_placeholder_email) {
                    $credential_hint = 'Placeholder account created. Login email: ' . htmlspecialchars($form_values['email']) .
                        ' | Temporary password: ' . htmlspecialchars($generated_password);
                } else {
                    if (!empty($_POST['password'])) {
                         $credential_hint = 'Account created with provided password. Share these credentials with the patient if they need portal access.';
                    } else {
                        $credential_hint = 'Temporary password generated: ' . htmlspecialchars($generated_password) .
                            '. Share these credentials with the patient if they need portal access.';
                    }
                }

                $form_values = [
                    'name' => '',
                    'email' => '',
                    'gender' => '',
                    'national_id' => '',
                    'date_of_birth' => '',
                     'phone' => '',
                    'address' => '',
                    'allergy' => '',
                ];
                $appointment_values = [
                    'doctor_id' => 0,
                    'appointment_date' => '',
                    'appointment_time' => '',
                    'reason' => '',
                ];
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Failed to register offline patient or book the appointment. Please try again.';
            }
        }
    }
}

$csrf_token = generateCSRFToken();

try {
    $stmt = $pdo->prepare('SELECT d.id, d.name, COALESCE(spec.name, "General") AS specialization FROM doctors d LEFT JOIN specializations spec ON d.specialization_id = spec.id ORDER BY d.name');
    $stmt->execute();
    $doctor_options = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $doctor_options = [];
}

try {
$registered_by_select = $has_registered_by_column
        ? ', p.registered_by_receptionist_id, reg.name AS registered_by_name'
        : ', NULL AS registered_by_receptionist_id, NULL AS registered_by_name';
    $registered_by_join = $has_registered_by_column
        ? ' LEFT JOIN receptionists reg ON p.registered_by_receptionist_id = reg.id'
        : '';

    $sql = "
        SELECT
            p.id,
            p.name,
            p.email,
            p.phone,
            p.gender,
            p.date_of_birth,
            p.address,
            p.allergy,
            p.created_at,
            COALESCE(stats.total_appointments, 0) AS total_appointments,
            COALESCE(stats.upcoming_appointments, 0) AS upcoming_appointments
            $registered_by_select
        FROM patients p
        $registered_by_join
        LEFT JOIN (
            SELECT
                patient_id,
                COUNT(*) AS total_appointments,
                SUM(CASE
                    WHEN appointment_date >= CURDATE()
                         AND status IN ('Pending', 'Confirmed') THEN 1
                    ELSE 0
                END) AS upcoming_appointments
            FROM appointments
            GROUP BY patient_id
        ) stats ON stats.patient_id = p.id
        ORDER BY p.created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $errors[] = 'Failed to load patient records.';
}

try {
    $stmt = $pdo->prepare('
        SELECT
            a.id,
            a.patient_id,
            a.appointment_date,
            a.appointment_time,
            a.status,
            a.notes,
            d.name AS doctor_name,
            COALESCE(spec.name, "Not specified") AS specialization
        FROM appointments a
        LEFT JOIN doctors d ON a.doctor_id = d.id
        LEFT JOIN specializations spec ON d.specialization_id = spec.id
        ORDER BY a.appointment_date DESC, a.appointment_time DESC
    ');
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $pid = (int) $row['patient_id'];
        if (!isset($appointments_by_patient[$pid])) {
            $appointments_by_patient[$pid] = [];
        }
        $appointments_by_patient[$pid][] = $row;
    }
} catch (PDOException $e) {
    $errors[] = 'Failed to load appointment details.';
}

$total_patients = count($patients);
$total_appointments = 0;
$total_upcoming = 0;

foreach ($patients as $index => $patient) {
    $patients[$index]['total_appointments'] = (int) ($patient['total_appointments'] ?? 0);
    $patients[$index]['upcoming_appointments'] = (int) ($patient['upcoming_appointments'] ?? 0);

    if (array_key_exists('registered_by_receptionist_id', $patient)) {
        $patients[$index]['registered_by_receptionist_id'] = $patient['registered_by_receptionist_id'] !== null
            ? (int) $patient['registered_by_receptionist_id']
            : null;
    }
    </div>
    <div class="col-md-4">
      <div class="summary-card text-center">
        <div class="summary-icon" style="color:var(--secondary);"><i class="fas fa-calendar-alt"></i></div>
        <div class="summary-value"><?php echo number_format($total_appointments); ?></div>
        <p class="summary-label">Total Appointments</p>
      </div>
    </div>
    <div class="col-md-4">
      <div class="summary-card text-center">
        <div class="summary-icon" style="color:var(--accent);"><i class="fas fa-bell"></i></div>
        <div class="summary-value"><?php echo number_format($total_upcoming); ?></div>
        <p class="summary-label">Upcoming Visits</p>
      </div>
    </div>
  </div>

  <?php if (empty($patients)): ?>
    <div class="empty-state">
      <i class="fas fa-clipboard-list fa-2x mb-3"></i>
      <h5 class="fw-bold">No patients registered yet</h5>
      <p class="mb-0">New patient registrations will appear here once patients sign up.</p>
    </div>
  <?php else: ?>
    <div class="patient-accordion accordion" id="patientsAccordion">
      <?php foreach ($patients as $idx => $patient): ?>
        <?php
          $patient_id = (int) $patient['id'];
          $patient_appointments = $appointments_by_patient[$patient_id] ?? [];
          $has_allergy = !empty($patient['allergy']);
          $age = !empty($patient['date_of_birth']) ? calculateAge($patient['date_of_birth']) : null;
        ?>
        <div class="accordion-item">
          <h2 class="accordion-header" id="heading-<?php echo $patient_id; ?>">
            <button class="accordion-button <?php echo $idx === 0 ? '' : 'collapsed'; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse-<?php echo $patient_id; ?>" aria-expanded="<?php echo $idx === 0 ? 'true' : 'false'; ?>" aria-controls="collapse-<?php echo $patient_id; ?>">
              <div class="w-100">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                  <span class="h5 mb-0"><?php echo htmlspecialchars($patient['name']); ?></span>
                          <i class="fas fa-envelope me-1"></i><?php echo htmlspecialchars($patient['email']); ?>
                  <span class="mx-2">•</span>
                  <i class="fas fa-phone me-1"></i><?php echo htmlspecialchars($patient['phone']); ?>
                  <span class="mx-2">•</span>
                  Registered <?php echo !empty($patient['created_at']) ? formatDateTime($patient['created_at'], 'M d, Y') : 'N/A'; ?>
                  <span class="mx-2">•</span>
                  <i class="fas fa-id-badge me-1"></i>
                  <?php if (!empty($patient['registered_by_name'])): ?>
                    Registered by <?php echo htmlspecialchars($patient['registered_by_name']); ?>
                  <?php elseif (!empty($patient['registered_by_receptionist_id'])): ?>
                    Registered by receptionist #<?php echo (int) $patient['registered_by_receptionist_id']; ?>
                  <?php else: ?>
                    Self-registration
                  <?php endif; ?>
                </div>
              </div>
           
          </h2>
          <div id="collapse-<?php echo $patient_id; ?>" class="accordion-collapse collapse <?php echo $idx === 0 ? 'show' : ''; ?>" aria-labelledby="heading-<?php echo $patient_id; ?>" data-bs-parent="#patientsAccordion">
            <div class="accordion-body bg-white">
              <div class="row g-3 mb-4">
                <div class="col-md-6">
                  <div class="detail-card h-100">
                    <h6><i class="fas fa-id-card me-2"></i>Personal Information</h6>
                    <ul class="detail-list">
                      <li><span class="label">Gender</span><span><?php echo htmlspecialchars($patient['gender']); ?></span></li>
                      <li><span class="label">Date of Birth</span><span><?php echo !empty($patient['date_of_birth']) ? formatDate($patient['date_of_birth']) : 'Not provided'; ?></span></li>
                      <li><span class="label">Age</span><span><?php echo $age !== null ? $age . ' years' : '—'; ?></span></li>
                      
                    </ul>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="detail-card h-100">
                    <h6><i class="fas fa-location-dot me-2"></i>Contact & Health</h6>
                    <ul class="detail-list">
                      <li><span class="label">Phone</span><span><?php echo htmlspecialchars($patient['phone']); ?></span></li>
                      <li><span class="label">Email</span><span><?php echo htmlspecialchars($patient['email']); ?></span></li>
                      <li><span class="label">Address</span><span class="value"><?php echo htmlspecialchars($patient['address']); ?></span></li>
                      <li><span class="label">Allergy</span><span class="value"><?php echo $has_allergy ? htmlspecialchars($patient['allergy']) : 'None reported'; ?></span></li>
                    </ul>
                  </div>
                </div>
              </div>

              <h5 class="section-title"><i class="fas fa-calendar-check me-2"></i>Appointment History</h5>
              <?php if (empty($patient_appointments)): ?>
                <div class="alert alert-light border"><i class="fas fa-info-circle me-2"></i>No appointments found for this patient.</div>
              <?php else: ?>
                <div class="table-responsive">
                  <table class="table align-middle">
                    <thead>
                      <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Time</th>
                        <th scope="col">Doctor</th>
                        <th scope="col">Status</th>
                        <th scope="col">Notes</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($patient_appointments as $appointment): ?>
                        <tr>
                          <td><?php echo !empty($appointment['appointment_date']) ? formatDate($appointment['appointment_date']) : '—'; ?></td>
                          <td><?php echo !empty($appointment['appointment_time']) ? formatTime($appointment['appointment_time']) : '—'; ?></td>
                          <td>
                            <?php echo htmlspecialchars($appointment['doctor_name'] ?? 'Unknown Doctor'); ?>
                            <?php if (!empty($appointment['specialization'])): ?>
                              <span class="badge rounded-pill text-bg-light ms-2"><?php echo htmlspecialchars($appointment['specialization']); ?></span>
                            <?php endif; ?>
                          </td>
                          <td>
                            <span class="<?php echo getStatusClass($appointment['status'] ?? ''); ?>">
                              <i class="fas fa-circle"></i><?php echo htmlspecialchars($appointment['status']); ?>
                            </span>
                          </td>
                          <td class="text-muted" style="max-width:220px;">
                            <?php echo !empty($appointment['notes']) ? nl2br(htmlspecialchars($appointment['notes'])) : '<span class="text-muted">—</span>'; ?>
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
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
  const doctorSelect = document.getElementById('doctor_id');
  const appointmentDate = document.getElementById('appointment_date');
  const timeSlotsWrapper = document.getElementById('timeSlots');
  const appointmentTimeInput = document.getElementById('appointment_time');
  const selectedTimeLabel = document.getElementById('selectedTimeLabel');
  const workingDaysHint = document.getElementById('workingDaysHint');

  let availability = {
    working_days: [],
    all_slots: {},
    slot_states: {},
  };

  function formatToTwelveHour(timeValue) {
    const [hour, minute] = timeValue.split(':');
    const date = new Date();
    date.setHours(parseInt(hour, 10));
    date.setMinutes(parseInt(minute, 10));
    return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  }

  function setWorkingDays(days) {
    if (!workingDaysHint) return;
    if (!days || days.length === 0) {
      workingDaysHint.textContent = 'No availability published for this doctor yet.';
      return;
    }
    workingDaysHint.textContent = `Available: ${days.join(', ')}`;
  }

  function clearSlots(message) {
    timeSlotsWrapper.innerHTML = `<p class="text-muted mb-0 text-center">${message}</p>`;
  }

  function renderSlots() {
    const doctorId = parseInt(doctorSelect.value, 10) || 0;
    const dateValue = appointmentDate.value;
    const previouslySelected = appointmentTimeInput.value;
    if (!doctorId) {
      clearSlots('Pick a doctor to view their schedule.');
      selectedTimeLabel.textContent = 'Choose a date to see time slots';
      appointmentTimeInput.value = '';
      return;
    }
    if (!dateValue) {
      clearSlots('Select a date to see available time slots.');
{
    switch (strtolower($status)) {
        case 'pending':
            return 'status-badge status-pending';
        case 'confirmed':
            return 'status-badge status-confirmed';
        case 'completed':
            return 'status-badge status-completed';
        case 'cancelled':
            return 'status-badge status-cancelled';
        case 'rejected':
            return 'status-badge status-rejected';
      <div class="summary-card text-center">
        <div class="summary-icon"><i class="fas fa-users"></i></div>
        <div class="summary-value"><?php echo number_format($total_patients); ?></div>
        <p class="summary-label">Total Registered Patients</p>
      </div>
    </div>
    <div class="col-md-4">
      <div class="summary-card text-center">
        <div class="summary-icon" style="color:var(--secondary);"><i class="fas fa-calendar-alt"></i></div>
        <div class="summary-value"><?php echo number_format($total_appointments); ?></div>
        <p class="summary-label">Total Appointments</p>
      </div>
    </div>
    <div class="col-md-4">
      <div class="summary-card text-center">
        <div class="summary-icon" style="color:var(--accent);"><i class="fas fa-bell"></i></div>
        <div class="summary-value"><?php echo number_format($total_upcoming); ?></div>
        <p class="summary-label">Upcoming Visits</p>
      </div>
    </div>
  </div>

  <?php if (empty($patients)): ?>
    <div class="empty-state">
      <i class="fas fa-clipboard-list fa-2x mb-3"></i>
      <h5 class="fw-bold">No patients registered yet</h5>
      <p class="mb-0">New patient registrations will appear here once patients sign up.</p>
    </div>
  <?php else: ?>
    <div class="patient-accordion accordion" id="patientsAccordion">
      <?php foreach ($patients as $idx => $patient): ?>
        <?php
          $patient_id = (int) $patient['id'];
          $patient_appointments = $appointments_by_patient[$patient_id] ?? [];
          $has_allergy = !empty($patient['allergy']);
          $age = !empty($patient['date_of_birth']) ? calculateAge($patient['date_of_birth']) : null;
        ?>
        <div class="accordion-item">
          <h2 class="accordion-header" id="heading-<?php echo $patient_id; ?>">
            <button class="accordion-button <?php echo $idx === 0 ? '' : 'collapsed'; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse-<?php echo $patient_id; ?>" aria-expanded="<?php echo $idx === 0 ? 'true' : 'false'; ?>" aria-controls="collapse-<?php echo $patient_id; ?>">
              <div class="w-100">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                  <span class="h5 mb-0"><?php echo htmlspecialchars($patient['name']); ?></span>
                          <i class="fas fa-envelope me-1"></i><?php echo htmlspecialchars($patient['email']); ?>
                  <span class="mx-2">•</span>
                  <i class="fas fa-phone me-1"></i><?php echo htmlspecialchars($patient['phone']); ?>
                  <span class="mx-2">•</span>
                  Registered <?php echo !empty($patient['created_at']) ? formatDateTime($patient['created_at'], 'M d, Y') : 'N/A'; ?>
                  <span class="mx-2">•</span>
                  <i class="fas fa-id-badge me-1"></i>
                  <?php if (!empty($patient['registered_by_name'])): ?>
                    Registered by <?php echo htmlspecialchars($patient['registered_by_name']); ?>
                  <?php elseif (!empty($patient['registered_by_receptionist_id'])): ?>
                    Registered by receptionist #<?php echo (int) $patient['registered_by_receptionist_id']; ?>
                  <?php else: ?>
                    Self-registration
                  <?php endif; ?>
                </div>
              </div>
           
          </h2>
          <div id="collapse-<?php echo $patient_id; ?>" class="accordion-collapse collapse <?php echo $idx === 0 ? 'show' : ''; ?>" aria-labelledby="heading-<?php echo $patient_id; ?>" data-bs-parent="#patientsAccordion">
            <div class="accordion-body bg-white">
              <div class="row g-3 mb-4">
                <div class="col-md-6">
                  <div class="detail-card h-100">
                    <h6><i class="fas fa-id-card me-2"></i>Personal Information</h6>
                    <ul class="detail-list">
                      <li><span class="label">Gender</span><span><?php echo htmlspecialchars($patient['gender']); ?></span></li>
                      <li><span class="label">Date of Birth</span><span><?php echo !empty($patient['date_of_birth']) ? formatDate($patient['date_of_birth']) : 'Not provided'; ?></span></li>
                      <li><span class="label">Age</span><span><?php echo $age !== null ? $age . ' years' : '—'; ?></span></li>
                      
                    </ul>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="detail-card h-100">
                    <h6><i class="fas fa-location-dot me-2"></i>Contact & Health</h6>
                    <ul class="detail-list">
                      <li><span class="label">Phone</span><span><?php echo htmlspecialchars($patient['phone']); ?></span></li>
                      <li><span class="label">Email</span><span><?php echo htmlspecialchars($patient['email']); ?></span></li>
                      <li><span class="label">Address</span><span class="value"><?php echo htmlspecialchars($patient['address']); ?></span></li>
                      <li><span class="label">Allergy</span><span class="value"><?php echo $has_allergy ? htmlspecialchars($patient['allergy']) : 'None reported'; ?></span></li>
                    </ul>
                  </div>
                </div>
              </div>

              <h5 class="section-title"><i class="fas fa-calendar-check me-2"></i>Appointment History</h5>
              <?php if (empty($patient_appointments)): ?>
                <div class="alert alert-light border"><i class="fas fa-info-circle me-2"></i>No appointments found for this patient.</div>
              <?php else: ?>
                <div class="table-responsive">
                  <table class="table align-middle">
                    <thead>
                      <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Time</th>
                        <th scope="col">Doctor</th>
                        <th scope="col">Status</th>
                        <th scope="col">Notes</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($patient_appointments as $appointment): ?>
                        <tr>
                          <td><?php echo !empty($appointment['appointment_date']) ? formatDate($appointment['appointment_date']) : '—'; ?></td>
                          <td><?php echo !empty($appointment['appointment_time']) ? formatTime($appointment['appointment_time']) : '—'; ?></td>
                          <td>
                            <?php echo htmlspecialchars($appointment['doctor_name'] ?? 'Unknown Doctor'); ?>
                            <?php if (!empty($appointment['specialization'])): ?>
                              <span class="badge rounded-pill text-bg-light ms-2"><?php echo htmlspecialchars($appointment['specialization']); ?></span>
                            <?php endif; ?>
                          </td>
                          <td>
                            <span class="<?php echo getStatusClass($appointment['status'] ?? ''); ?>">
                              <i class="fas fa-circle"></i><?php echo htmlspecialchars($appointment['status']); ?>
                            </span>
                          </td>
                          <td class="text-muted" style="max-width:220px;">
                            <?php echo !empty($appointment['notes']) ? nl2br(htmlspecialchars($appointment['notes'])) : '<span class="text-muted">—</span>'; ?>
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
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
  const doctorSelect = document.getElementById('doctor_id');
  const appointmentDate = document.getElementById('appointment_date');
  const timeSlotsWrapper = document.getElementById('timeSlots');
  const appointmentTimeInput = document.getElementById('appointment_time');
  const selectedTimeLabel = document.getElementById('selectedTimeLabel');
  const workingDaysHint = document.getElementById('workingDaysHint');

  let availability = {
    working_days: [],
    all_slots: {},
    slot_states: {},
  };

  function formatToTwelveHour(timeValue) {
    const [hour, minute] = timeValue.split(':');
    const date = new Date();
    date.setHours(parseInt(hour, 10));
    date.setMinutes(parseInt(minute, 10));
    return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  }

  function setWorkingDays(days) {
    if (!workingDaysHint) return;
    if (!days || days.length === 0) {
      workingDaysHint.textContent = 'No availability published for this doctor yet.';
      return;
    }
    workingDaysHint.textContent = `Available: ${days.join(', ')}`;
  }

  function clearSlots(message) {
    timeSlotsWrapper.innerHTML = `<p class="text-muted mb-0 text-center">${message}</p>`;
  }

  function renderSlots() {
    const doctorId = parseInt(doctorSelect.value, 10) || 0;
    const dateValue = appointmentDate.value;
    const previouslySelected = appointmentTimeInput.value;
    if (!doctorId) {
      clearSlots('Pick a doctor to view their schedule.');
      selectedTimeLabel.textContent = 'Choose a date to see time slots';
      appointmentTimeInput.value = '';
      return;
    }
    if (!dateValue) {
      clearSlots('Select a date to see available time slots.');
      selectedTimeLabel.textContent = 'Choose a date to see time slots';
      appointmentTimeInput.value = '';
      return;
    }

    const selectedDayName = new Date(dateValue + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'long' });
    if (!availability.working_days.includes(selectedDayName)) {
      clearSlots(`Doctor is not available on ${selectedDayName}s.`);
      selectedTimeLabel.textContent = 'Unavailable on selected day';
      appointmentTimeInput.value = '';
      return;
    }

    const slots = availability.all_slots[selectedDayName] || [];
    if (slots.length === 0) {
      clearSlots('No working hours configured for this day.');
      selectedTimeLabel.textContent = 'No slots available';
      appointmentTimeInput.value = '';
      return;
    }

    const states = availability.slot_states[dateValue] || {};
    let slotsHtml = '';

    slots.forEach((slot) => {
      const state = states[slot];
      const timeDisplay = formatToTwelveHour(slot);
      
      if (state && ['booked', 'pending', 'closed'].includes(state.state)) {
         const reasonText = state.label || (state.state === 'closed' ? 'Closed' : state.state === 'pending' ? 'Pending' : 'Booked');
         slotsHtml += `<span class="time-slot disabled-slot" title="${reasonText}">${timeDisplay}<small>${reasonText}</small></span>`;
      } else {
         slotsHtml += `<span class="time-slot" data-time="${slot}" title="${timeDisplay}">${timeDisplay}</span>`;
      }
    });

    timeSlotsWrapper.innerHTML = slotsHtml;
    
    document.querySelectorAll('#timeSlots .time-slot:not(.disabled-slot)').forEach(slotEl => {
        slotEl.addEventListener('click', function() {
            document.querySelectorAll('#timeSlots .time-slot').forEach(s => s.classList.remove('selected'));
            this.classList.add('selected');
            
            const hm24 = this.dataset.time;
            appointmentTimeInput.value = hm24;
            selectedTimeLabel.textContent = formatToTwelveHour(hm24);
        });
    });
    
    // Restore previous selection if valid
    if (previouslySelected) {
        const preBtn = document.querySelector(`#timeSlots .time-slot[data-time="${previouslySelected}"]:not(.disabled-slot)`);
        if (preBtn) {
            preBtn.classList.add('selected');
            selectedTimeLabel.textContent = formatToTwelveHour(previouslySelected);
        }
    }
  }

  function loadAvailability() {
    const doctorId = parseInt(doctorSelect.value, 10) || 0;
    availability = { working_days: [], all_slots: {}, slot_states: {} };
    appointmentTimeInput.value = '';
    selectedTimeLabel.textContent = 'Choose a date to see time slots';
    if (!doctorId) {
      setWorkingDays([]);
      clearSlots('Pick a doctor to view their schedule.');
      return;
    }

    fetch(`get_doctor_availability.php?doctor_id=${doctorId}`)
      .then((response) => response.json())
      .then((data) => {
        availability = data || { working_days: [], all_slots: {}, slot_states: {} };
        setWorkingDays(availability.working_days || []);
        renderSlots();
      })
      .catch(() => {
        clearSlots('Unable to load availability right now.');
      });
  }

  doctorSelect.addEventListener('change', loadAvailability);
  appointmentDate.addEventListener('change', renderSlots);

  // bootstrap with existing values if present
  document.addEventListener('DOMContentLoaded', () => {
    const initialDoctorId = parseInt(doctorSelect.value, 10) || 0;
    if (initialDoctorId > 0) {
      loadAvailability();
    } else {
      setWorkingDays([]);
    }
  });
</script>
</body>
</html>