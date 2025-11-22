<?php
// Common functions for Hospital Management System

// Sanitize input data
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    // Use ENT_QUOTES and specify encoding for safety
    return htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
}

// Validate email format
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}
// Validate national ID (exactly 10 digits)
function isValidNationalId(string $nationalId): bool {
    return preg_match('/^\d{10}$/', $nationalId) === 1;
}
// Hash password
function hashPassword($password) {
    return password_hash($password, PASSWORD_DEFAULT);
}

// Verify password
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

// Format date for display
function formatDate($date, $format = 'M d, Y') {
    return date($format, strtotime($date));
}

// Format time for display
function formatTime($time, $format = 'g:i A') {
    return date($format, strtotime($time));
}

// Format datetime for display
function formatDateTime($datetime, $format = 'M d, Y g:i A') {
    return date($format, strtotime($datetime));
}

// Automatically mark confirmed appointments that are already in the past as completed
function autoCompletePastAppointments(PDO $pdo): int {
    $stmt = $pdo->prepare("
        UPDATE appointments
           SET status = 'Completed',
               updated_at = NOW()
         WHERE LOWER(status) = 'confirmed'
           AND TIMESTAMP(appointment_date, appointment_time) <= NOW()
    ");
    $stmt->execute();
    return (int)$stmt->rowCount();
}
// Check whether a national ID already exists for another patient
function patientNationalIdExists(PDO $pdo, string $nationalId, ?int $excludePatientId = null): bool
{
    $normalizedId = trim($nationalId);
    if ($normalizedId === '') {
        return false;
    }

    $sql = 'SELECT 1 FROM patients WHERE national_id = ?';
    $params = [$normalizedId];

    if ($excludePatientId !== null) {
        $sql .= ' AND id != ?';
        $params[] = $excludePatientId;
    }

    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);

    return (bool)$stmt->fetchColumn();
}
// Check if a doctor has at least one completed appointment with a patient
function doctorHasCompletedAppointment(PDO $pdo, $doctor_id, $patient_id) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
          FROM appointments
         WHERE doctor_id = ?
           AND patient_id = ?
           AND status = 'Completed'
           AND LOWER(status) = 'completed'
    ");
    $stmt->execute([$doctor_id, $patient_id]);
    return (int)$stmt->fetchColumn() > 0;
}
function getLatestCompletedAppointmentId(PDO $pdo, $doctor_id, $patient_id) {
    $stmt = $pdo->prepare("
        SELECT id
          FROM appointments
         WHERE doctor_id = ?
           AND patient_id = ?
           AND LOWER(status) = 'completed'
         ORDER BY appointment_date DESC, appointment_time DESC, id DESC
         LIMIT 1
    ");
    $stmt->execute([$doctor_id, $patient_id]);
    $appointmentId = $stmt->fetchColumn();
    return $appointmentId !== false ? (int)$appointmentId : null;
}

function getSiteContactDetails(array $cms): array {
    $details = [
        'address'   => '',
        'phone'     => '',
        'email'     => '',
        'emergency' => '',
    ];

    $contactRaw = strip_tags($cms['contact_info'] ?? '');
    if ($contactRaw !== '') {
        if (preg_match('/Address\s*:\s*(.+?)(?:Phone|Email|Emergency|$)/is', $contactRaw, $match)) {
            $details['address'] = trim($match[1]);
        }
        if (preg_match('/Phone\s*:\s*([^\n\r]+)/i', $contactRaw, $match)) {
            $details['phone'] = trim($match[1]);
        }
        if (preg_match('/Email\s*:\s*([^\n\r]+)/i', $contactRaw, $match)) {
            $details['email'] = trim($match[1]);
        }
        if (preg_match('/Emergency\s*:\s*([^\n\r]+)/i', $contactRaw, $match)) {
            $details['emergency'] = trim($match[1]);
        }
    }

    if ($details['address'] === '') {
        $details['address'] = '1234 Medical Center Dr, Healthcare City, HC';
    }
    if ($details['phone'] === '') {
        $details['phone'] = '(555) 123-4567';
    }
    if ($details['email'] === '') {
        $details['email'] = 'info@hospital.com';
    }
    if ($details['emergency'] === '') {
        $details['emergency'] = '(555) 911-HELP';
    }

    return $details;
}
// Get age from date of birth
function calculateAge($birthdate) {
    $today = new DateTime();
    $birth = new DateTime($birthdate);
    return $today->diff($birth)->y;
}

// Generate random appointment time slots
function generateTimeSlots($start_time = '09:00', $end_time = '17:00', $interval = 30) {
    $slots = [];
    $start = new DateTime($start_time);
    $end = new DateTime($end_time);
    $interval = new DateInterval('PT' . (int)$interval . 'M');

    while ($start < $end) {
        $slots[] = $start->format('H:i');
        $start->add($interval);
    }
    return $slots;
}

// Check if appointment slot is available
function isSlotAvailable(PDO $pdo, $doctor_id, $date, $time) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM appointments 
        WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ? 
          AND status != 'Cancelled'
    ");
    $stmt->execute([$doctor_id, $date, $time]);
    return $stmt->fetchColumn() == 0;
}

// Get appointment status badge class
function getStatusBadgeClass($status) {
    switch (strtolower($status)) {
        case 'pending':
            return 'badge-warning';
        case 'confirmed':
            return 'badge-success';
        case 'completed':
            return 'badge-info';
        case 'cancelled':
            return 'badge-danger';
        default:
            return 'badge-secondary';
    }
}

// Validate phone number (basic validation)
function isValidPhone($phone) {
    return preg_match('/^[\+]?[1-9][\d]{0,15}$/', $phone);
}

// Generate unique filename for uploads
function generateUniqueFilename($original_filename) {
    $extension = pathinfo($original_filename, PATHINFO_EXTENSION);
    return uniqid('', true) . '_' . time() . '.' . $extension;
}

// Get file extension
function getFileExtension($filename) {
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

// Check if file is image
function isImageFile($filename) {
    $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    return in_array(getFileExtension($filename), $allowed_extensions, true);
}

// Truncate text
function truncateText($text, $length = 100, $suffix = '...') {
    if (strlen($text) <= $length) return $text;
    return substr($text, 0, $length) . $suffix;
}

// Get days of week array
function getDaysOfWeek() {
    return [
        'Monday', 'Tuesday', 'Wednesday', 'Thursday',
        'Friday', 'Saturday', 'Sunday'
    ];
}

// --- Working-days parsing utilities ---

function normalizeDayToken($token) {
    $token = strtolower(trim((string)$token));
    $token = rtrim($token, '.');
    if ($token === '') return null;

    $map = [
        'mon' => 'Monday', 'monday' => 'Monday',
        'tue' => 'Tuesday', 'tues' => 'Tuesday', 'tuesday' => 'Tuesday',
        'wed' => 'Wednesday', 'weds' => 'Wednesday', 'wednesday' => 'Wednesday',
        'thu' => 'Thursday', 'thur' => 'Thursday', 'thurs' => 'Thursday', 'thursday' => 'Thursday',
        'fri' => 'Friday', 'friday' => 'Friday',
        'sat' => 'Saturday', 'saturday' => 'Saturday',
        'sun' => 'Sunday', 'sunday' => 'Sunday',
    ];

    if (isset($map[$token])) return $map[$token];

    foreach (getDaysOfWeek() as $day) {
        if ($token === strtolower($day)) return $day;
    }
    return null;
}

function expandDayRange($startDay, $endDay) {
    $days = getDaysOfWeek();
    $startIndex = array_search($startDay, $days, true);
    $endIndex   = array_search($endDay, $days, true);

    if ($startIndex === false || $endIndex === false) return [];

    if ($startIndex <= $endIndex) {
        return array_slice($days, $startIndex, $endIndex - $startIndex + 1);
    }
    // Support wrapped ranges like "Friday-Monday"
    return array_merge(
        array_slice($days, $startIndex),
        array_slice($days, 0, $endIndex + 1)
    );
}

/**
 * Parse working days strings.
 * Supports examples:
 *   - "Monday-Friday", "Mon-Fri", "Fri-Mon" (wrap)
 *   - "Monday,Wednesday,Friday"
 *   - "weekdays", "weekends"
 *   - "Mon, Wed; Fri"
 */
function parseWorkingDays($working_days) {
    $working_days = trim((string)$working_days);
    if ($working_days === '') return [];

    $normalized_days = [];
    $segments = preg_split('/[,;]+/', $working_days);
    foreach ($segments as $segment) {
        $segment = trim($segment);
        if ($segment === '') continue;

        $segment_lower = strtolower($segment);

        // "weekdays"
        if (in_array($segment_lower, ['weekday', 'weekdays'], true)) {
            foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
                if (!in_array($day, $normalized_days, true)) $normalized_days[] = $day;
            }
            continue;
        }

        // "weekends"
        if (in_array($segment_lower, ['weekend', 'weekends'], true)) {
            foreach (['Saturday', 'Sunday'] as $day) {
                if (!in_array($day, $normalized_days, true)) $normalized_days[] = $day;
            }
            continue;
        }

        // Ranges like "Mon-Fri"
        if (strpos($segment, '-') !== false) {
            [$startRaw, $endRaw] = array_pad(explode('-', $segment, 2), 2, '');
            $startDay = normalizeDayToken($startRaw);
            $endDay   = normalizeDayToken($endRaw);
            if ($startDay && $endDay) {
                foreach (expandDayRange($startDay, $endDay) as $day) {
                    if (!in_array($day, $normalized_days, true)) $normalized_days[] = $day;
                }
                continue;
            }
        }

        // Single token like "Tue"
        $day = normalizeDayToken($segment);
        if ($day && !in_array($day, $normalized_days, true)) {
            $normalized_days[] = $day;
        }
    }

    return $normalized_days;
}

// Check if doctor is available on specific day
function isDoctorAvailableOnDay($working_days, $day) {
    $available_days = parseWorkingDays($working_days);
    return in_array($day, $available_days, true);
}

// Get next available dates for a doctor
function getNextAvailableDates($working_days, $days_ahead = 30) {
    $available_dates = [];
    $available_days = parseWorkingDays($working_days);

    for ($i = 1; $i <= $days_ahead; $i++) {
        $date = date('Y-m-d', strtotime("+$i days"));
        $day_name = date('l', strtotime($date));
        if (in_array($day_name, $available_days, true)) {
            $available_dates[] = $date;
        }
    }
    return $available_dates;
}
if (!function_exists('appointmentHasColumn')) {
    /**
     * Lightweight column detector for the appointments table.
     * Uses SHOW COLUMNS once per request and caches the result.
     */
    function appointmentHasColumn(PDO $pdo, string $column): bool {
        static $columns = null;

        if ($columns === null) {
            $columns = [];
            try {
                $stmt = $pdo->query('SHOW COLUMNS FROM appointments');
                while ($col = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    if (!empty($col['Field'])) {
                        $columns[strtolower($col['Field'])] = true;
                    }
                }
            } catch (Throwable $e) {
                $columns = [];
            }
        }

        $key = strtolower($column);
        if (isset($columns[$key])) {
            return true;
        }

        if (function_exists('columnExists')) {
            try {
                return columnExists($pdo, 'appointments', $column);
            } catch (Throwable $e) {
                return false;
            }
        }

        return false;
    }
}

// Record receptionist confirmation/rejection on an appointment
function processReceptionistAppointmentAction(PDO $pdo, int $appointmentId, int $receptionistId, string $action): array {
    $action = strtolower($action);
    $statusMap = [
        'confirm' => 'Confirmed',
        'reject'  => 'Rejected',
    ];
    if (!isset($statusMap[$action])) {
        throw new InvalidArgumentException('Unsupported appointment action.');
    }
$appointmentStmt = $pdo->prepare('SELECT doctor_id, appointment_date, appointment_time, status FROM appointments WHERE id = ?');
    $appointmentStmt->execute([$appointmentId]);
    $appointmentRow = $appointmentStmt->fetch(PDO::FETCH_ASSOC);

    if (!$appointmentRow) {
        return [
            'success' => false,
            'status'  => null,
            'message' => 'Appointment not found.',
        ];
    }

    $currentStatus = strtolower((string)($appointmentRow['status'] ?? ''));
    if ($currentStatus !== 'pending') {
        return [
            'success' => false,
            'status'  => $statusMap[$action],
            'message' => 'Appointment has already been processed.',
        ];
    }

    if ($action === 'confirm') {
        $overrideStmt = $pdo->prepare('SELECT is_available FROM doctor_slot_overrides WHERE doctor_id = ? AND slot_date = ? AND slot_time = ? LIMIT 1');
        $overrideStmt->execute([
            (int)$appointmentRow['doctor_id'],
            $appointmentRow['appointment_date'],
            $appointmentRow['appointment_time'],
        ]);

        $overrideAvailability = $overrideStmt->fetchColumn();
        if ($overrideAvailability !== false && (int)$overrideAvailability === 0) {
            return [
                'success' => false,
                'status'  => $statusMap[$action],
                'message' => 'Cannot confirm the appointment. The doctor has closed this time slot.',
            ];
        }
    }
    $setClauses = ['status = ?'];
    $params     = [$statusMap[$action]];

    if (appointmentHasColumn($pdo, 'handled_by_receptionist_id')) {
        // Preserve the original receptionist attribution to avoid recounting after reschedules
        $setClauses[] = 'handled_by_receptionist_id = COALESCE(handled_by_receptionist_id, ?)';
        $params[]     = $receptionistId;
    }
    if (appointmentHasColumn($pdo, 'handled_at')) {
        // Capture the first handled timestamp only; later updates (e.g., reschedules) shouldn't shift reporting windows
        $setClauses[] = 'handled_at = COALESCE(handled_at, NOW())';
    }
    if (appointmentHasColumn($pdo, 'handled_status_snapshot')) {
        // Snapshot the first decision (Confirmed/Rejected) so later status changes don't alter receptionist reports
        $setClauses[] = 'handled_status_snapshot = COALESCE(handled_status_snapshot, ?)';
        $params[]     = $statusMap[$action];
    }
    if (appointmentHasColumn($pdo, 'updated_at')) {
        $setClauses[] = 'updated_at = NOW()';
    }

    $sql = 'UPDATE appointments SET ' . implode(', ', $setClauses)
         . " WHERE id = ? AND LOWER(status) = 'pending'";
    $params[] = $appointmentId;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return [
        'success' => $stmt->rowCount() > 0,
        'status'  => $statusMap[$action],
    ];
}
if (!function_exists('resolvePublicBasePath')) {
    /**
     * Determine the publicly accessible base path for the application.
     * Falls back gracefully if BASE_URL does not match the deployed directory.
     */
    function resolvePublicBasePath(): string {
        static $cachedBasePath = null;
        if ($cachedBasePath !== null) {
            return $cachedBasePath;
        }

        $baseCandidate = '';
        if (defined('BASE_URL') && BASE_URL !== '') {
            $candidate = rtrim(BASE_URL, '/');
            if ($candidate !== '' && $candidate !== '/' && $candidate !== '.') {
                $scriptName = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', $_SERVER['SCRIPT_NAME']) : '';
                if ($scriptName === '' || strpos($scriptName, $candidate) === 0) {
                    $baseCandidate = $candidate;
                }
            }
        }

        if ($baseCandidate === '') {
            $appRoot = realpath(__DIR__ . '/..');
            $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
            if ($appRoot && $docRoot && strpos($appRoot, $docRoot) === 0) {
                $relative = trim(str_replace('\\', '/', substr($appRoot, strlen($docRoot))), '/');
                $baseCandidate = $relative === '' ? '' : '/' . $relative;
            } elseif (isset($_SERVER['SCRIPT_NAME'])) {
                $scriptDir = trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
                $baseCandidate = $scriptDir === '' ? '' : '/' . $scriptDir;
            }
        }

        $cachedBasePath = $baseCandidate;
        return $cachedBasePath;
    }
}
if (!function_exists('getUploadedAssetUrl')) {
    /**
     * Build a public-facing URL for files stored inside the application (e.g. uploads/doctors/...)
     */
    function getUploadedAssetUrl(?string $path, bool $verifyExists = false): ?string {
        if ($path === null) {
            return null;
        }
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        if (preg_match('#^(?:https?:)?//#i', $path) || stripos($path, 'data:') === 0) {
            return $path;
        }

        $normalized = str_replace('\\', '/', $path);
        $normalized = preg_replace('#^\./+#', '', $normalized);
        while (strpos($normalized, '../') === 0) {
            $normalized = substr($normalized, 3);
        }
        $normalized = ltrim($normalized, '/');
        if ($normalized === '') {
            return null;
        }

        static $appRoot = null;
        if ($appRoot === null) {
            $appRoot = realpath(__DIR__ . '/..');
        }
        if ($verifyExists && $appRoot) {
            $filesystemPath = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
            if (!is_file($filesystemPath)) {
                return null;
            }
        }

        $base = resolvePublicBasePath();
        if ($base === '/' || $base === '.') {
            $base = '';
        }

        $publicPrefix = $base !== '' ? $base : '';
        return $publicPrefix . '/' . $normalized;
    }
}
// --- Schema helpers (cached) ---

if (!function_exists('tableExists')) {
    function tableExists(PDO $pdo, string $table): bool {
        static $cache = [];
        if (!array_key_exists($table, $cache)) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                  FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ?
            ");
            $stmt->execute([$table]);
            $cache[$table] = (bool)$stmt->fetchColumn();
        }
        return $cache[$table];
    }
}

if (!function_exists('columnExists')) {
    function columnExists(PDO $pdo, string $table, string $column): bool {
        static $cache = [];
        $key = $table . '.' . $column;

        if (!array_key_exists($key, $cache)) {
            if (!tableExists($pdo, $table)) {
                $cache[$key] = false;
            } else {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*)
                      FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND COLUMN_NAME = ?
                ");
                $stmt->execute([$table, $column]);
                $cache[$key] = (bool)$stmt->fetchColumn();
            }
        }
        return $cache[$key];
    }
}
if (!function_exists('indexExists')) {
    function indexExists(PDO $pdo, string $table, string $index): bool {
        static $cache = [];
        $key = $table . '.' . $index;

        if (!array_key_exists($key, $cache)) {
            if (!tableExists($pdo, $table)) {
                $cache[$key] = false;
            } else {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*)
                      FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND INDEX_NAME = ?
                ");
                $stmt->execute([$table, $index]);
                $cache[$key] = (bool)$stmt->fetchColumn();
            }
        }

        return $cache[$key];
    }
}

if (!function_exists('foreignKeyExists')) {
    function foreignKeyExists(PDO $pdo, string $table, string $constraint): bool {
        static $cache = [];
        $key = $table . '.' . $constraint;

        if (!array_key_exists($key, $cache)) {
            if (!tableExists($pdo, $table)) {
                $cache[$key] = false;
            } else {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*)
                      FROM information_schema.TABLE_CONSTRAINTS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND CONSTRAINT_NAME = ?
                       AND CONSTRAINT_TYPE = 'FOREIGN KEY'
                ");
                $stmt->execute([$table, $constraint]);
                $cache[$key] = (bool)$stmt->fetchColumn();
            }
        }

        return $cache[$key];
    }
}

if (!function_exists('ensureIndex')) {
    function ensureIndex(PDO $pdo, string $table, string $index, string $createSql): void {
        try {
            if (!indexExists($pdo, $table, $index)) {
                $pdo->exec($createSql);
            }
        } catch (Throwable $e) {
            // ignore index errors to avoid breaking runtime
        }
    }
}

if (!function_exists('ensureForeignKey')) {
    function ensureForeignKey(PDO $pdo, string $table, string $constraint, string $createSql): void {
        try {
            if (!foreignKeyExists($pdo, $table, $constraint)) {
                $pdo->exec($createSql);
            }
        } catch (Throwable $e) {
            // ignore FK creation errors at runtime
        }
    }
}

if (!function_exists('ensureAppointmentAuditColumns')) {
    function ensureAppointmentAuditColumns(PDO $pdo): void {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;

        if (!tableExists($pdo, 'appointments')) {
            return;
        }

        $columns = [];
        try {
            $stmt = $pdo->query("
                SELECT COLUMN_NAME, COLUMN_TYPE
                  FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'appointments'
            ");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $columns[strtolower($row['COLUMN_NAME'])] = $row;
            }
        } catch (Throwable $e) {
            return; // unable to introspect
        }

        $requiredColumns = [
            'handled_by_receptionist_id' => "ADD COLUMN handled_by_receptionist_id INT NULL AFTER status",
            'handled_at'                 => "ADD COLUMN handled_at TIMESTAMP NULL DEFAULT NULL AFTER handled_by_receptionist_id",
            'rescheduled_at'             => "ADD COLUMN rescheduled_at TIMESTAMP NULL DEFAULT NULL AFTER handled_at",
            'rescheduled_by_role'        => "ADD COLUMN rescheduled_by_role ENUM('patient','doctor','receptionist','system') DEFAULT NULL AFTER rescheduled_at",
            'rescheduled_by_id'          => "ADD COLUMN rescheduled_by_id INT NULL AFTER rescheduled_by_role",
            'cancelled_at'               => "ADD COLUMN cancelled_at TIMESTAMP NULL DEFAULT NULL AFTER rescheduled_by_id",
            'cancelled_by_role'          => "ADD COLUMN cancelled_by_role ENUM('patient','doctor','receptionist','system') DEFAULT NULL AFTER cancelled_at",
            'cancelled_by_id'            => "ADD COLUMN cancelled_by_id INT NULL AFTER cancelled_by_role",
        ];

        $alterClauses = [];
        foreach ($requiredColumns as $column => $clause) {
            if (!isset($columns[$column])) {
                $alterClauses[] = $clause;
            }
        }

        if (!empty($alterClauses)) {
            try {
                $pdo->exec('ALTER TABLE appointments ' . implode(', ', $alterClauses));
            } catch (Throwable $e) {
                // if ALTER fails we bail; receptionist actions will continue to degrade gracefully
                return;
            }
        }

        // Ensure the status enum supports receptionist rejections
        $statusType = strtolower((string)($columns['status']['COLUMN_TYPE'] ?? ''));
        if ($statusType !== '' && strpos($statusType, "'rejected'") === false) {
            try {
                $pdo->exec("ALTER TABLE appointments MODIFY COLUMN status ENUM('Pending','Confirmed','Completed','Cancelled','Rejected') DEFAULT 'Pending'");
            } catch (Throwable $e) {
                // ignore
            }
        }

        // Recreate column metadata for the new columns so downstream calls see them
        if (empty($alterClauses)) {
            // nothing changed, keep the current map
        } else {
            $columns = [];
            try {
                $stmt = $pdo->query("
                    SELECT COLUMN_NAME
                      FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'appointments'
                ");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $columns[strtolower($row['COLUMN_NAME'])] = true;
                }
            } catch (Throwable $e) {
                $columns = [];
            }
        }

        // Ensure supporting foreign key and indexes exist for reporting purposes
        ensureForeignKey(
            $pdo,
            'appointments',
            'fk_appointments_receptionist',
            'ALTER TABLE appointments ADD CONSTRAINT fk_appointments_receptionist FOREIGN KEY (handled_by_receptionist_id) REFERENCES receptionists(id) ON DELETE SET NULL'
        );
        ensureIndex($pdo, 'appointments', 'idx_appointment_receptionist', 'CREATE INDEX idx_appointment_receptionist ON appointments(handled_by_receptionist_id)');
        ensureIndex($pdo, 'appointments', 'idx_appointment_rescheduled_by_role', 'CREATE INDEX idx_appointment_rescheduled_by_role ON appointments(rescheduled_by_role)');
        ensureIndex($pdo, 'appointments', 'idx_appointment_cancelled_by_role', 'CREATE INDEX idx_appointment_cancelled_by_role ON appointments(cancelled_by_role)');
    }
}
if (!function_exists('ensureUserModificationLogTable')) {
    function ensureUserModificationLogTable(PDO $pdo): void {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_modification_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                role VARCHAR(50) NOT NULL,
                useraccount_id INT NOT NULL,
                username VARCHAR(150) DEFAULT NULL,
                user_email VARCHAR(150) DEFAULT NULL,
                changed_columns VARCHAR(255) NOT NULL,
                changed_fields VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_modifications_role (role),
                INDEX idx_user_modifications_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            // fail silently; logging will be skipped if the table cannot be created
        }
    }
}
try {
            $stmt = $pdo->query("SELECT COLUMN_NAME
                                   FROM information_schema.COLUMNS
                                  WHERE TABLE_SCHEMA = DATABASE()
                                    AND TABLE_NAME = 'user_modification_logs'");
            $columns = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $columns[strtolower((string)$row['COLUMN_NAME'])] = $row['COLUMN_NAME'];
            }
        } catch (Throwable $e) {
            $columns = [];
        }

        $renames = [
            'entity_id'     => 'useraccount_id',
            'subject_name'  => 'username',
            'subject_email' => 'user_email',
        ];
        foreach ($renames as $from => $to) {
            if (isset($columns[$from]) && !isset($columns[$to])) {
                try {
                    $pdo->exec("ALTER TABLE user_modification_logs CHANGE COLUMN `{$columns[$from]}` `{$to}` "
                        . ($from === 'entity_id' ? 'INT NOT NULL' : 'VARCHAR(150) DEFAULT NULL'));
                    unset($columns[$from]);
                    $columns[$to] = $to;
                } catch (Throwable $e) {
                    // ignore rename errors
                }
            }
        }

        $additions = [
            'useraccount_id' => 'ADD COLUMN `useraccount_id` INT NOT NULL AFTER role',
            'username'       => 'ADD COLUMN `username` VARCHAR(150) DEFAULT NULL AFTER useraccount_id',
            'user_email'     => 'ADD COLUMN `user_email` VARCHAR(150) DEFAULT NULL AFTER username',
        ];
        foreach ($additions as $column => $clause) {
            if (!isset($columns[$column])) {
                try {
                    $pdo->exec('ALTER TABLE user_modification_logs ' . $clause);
                    $columns[$column] = $column;
                } catch (Throwable $e) {
                    
                }
            }
        }

        foreach (['changed_by', 'changed_by_role'] as $obsoleteColumn) {
            if (isset($columns[$obsoleteColumn])) {
                try {
                    $pdo->exec('ALTER TABLE user_modification_logs DROP COLUMN `' . $columns[$obsoleteColumn] . '`');
                    unset($columns[$obsoleteColumn]);
                } catch (Throwable $e) {
                    // ignore drop errors
                }
            }
        }
if (!function_exists('formatChangedFieldList')) {
    function formatChangedFieldList(array $fields): string {
        $fields = array_values(array_filter(array_map('trim', $fields)));
        $count  = count($fields);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $fields[0];
        }
        $last  = array_pop($fields);
        $first = implode(', ', $fields);
        return $first . ' and ' . $last;
    }
}
if (!function_exists('resolveUserAccountId')) {
    /**
     * Resolve the unified users table primary key for a given role-specific entity ID.
     */
    function resolveUserAccountId(PDO $pdo, string $role, int $entityId): ?int
    {
        $normalizedRole = strtolower(trim($role));
        // Normalize a few legacy labels to match the values stored in users.role
        $roleMap = [
            'doctor'       => 'doctor',
            'doctors'      => 'doctor',
            'admin'        => 'admin',
            'administrator'=> 'admin',
            'receptionist' => 'receptionist',
            'reception'    => 'receptionist',
            'patient'      => 'patient',
        ];
        $normalizedRole = $roleMap[$normalizedRole] ?? $normalizedRole;

        static $cache = [];
        $cacheKey = $normalizedRole . ':' . $entityId;
        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        try {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE role = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$normalizedRole, $entityId]);
            $userId = $stmt->fetchColumn();
            if ($userId !== false) {
                return $cache[$cacheKey] = (int) $userId;
            }
        } catch (Throwable $e) {
            // Ignore lookup errors so logging never breaks updates
        }

        return $cache[$cacheKey] = null;
    }
}
if (!function_exists('logUserModification')) {
    function logUserModification(
        PDO $pdo,
        string $role,
        int $entityId,
        array $changedFields,
        array $subjectSnapshot = []
    ): void {
        $normalized = [];
        foreach ($changedFields as $field) {
            $field = strtolower(trim((string)$field));
            if ($field !== '') {
                $normalized[$field] = true;
            }
        }

        if (empty($normalized)) {
            return;
        }

        $fieldLabels = [
            'name'              => 'name',
            'email'             => 'email address',
            'phone'             => 'phone number',
            'contact'           => 'contact number',
            'address'           => 'address details',
            'department_id'     => 'department assignment',
            'specialization_id' => 'specialization',
            'qualification'     => 'qualification',
            'experience_years'  => 'experience details',
            'profile_image'     => 'profile photo',
            'bio'               => 'profile bio',
            'password'          => 'password',
        ];

        $labels = [];
        foreach (array_keys($normalized) as $key) {
            $labels[] = $fieldLabels[$key] ?? $key;
        }

        $description = 'Updated ' . formatChangedFieldList($labels);

        ensureUserModificationLogTable($pdo);
        $userAccountId = resolveUserAccountId($pdo, $role, $entityId) ?? $entityId;

        try {
            $stmt = $pdo->prepare("INSERT INTO user_modification_logs
                (role, useraccount_id, username, user_email, changed_columns, changed_fields)
                VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $role,
               $userAccountId,
                $subjectSnapshot['name'] ?? null,
                $subjectSnapshot['email'] ?? null,
                implode(',', array_keys($normalized)),
                $description,
                
            ]);
        } catch (Throwable $e) {
            // Swallow logging errors to avoid interrupting the update flow
        }
    }
}