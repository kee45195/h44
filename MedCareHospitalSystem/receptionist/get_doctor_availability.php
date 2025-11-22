<?php
require_once '../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['receptionist_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$doctor_id = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;

if ($doctor_id <= 0) {
    echo json_encode(['working_days' => [], 'schedule' => [], 'overrides' => [], 'booked' => []]);
    exit();
}

// ------- Helpers (Copied/Adapted from book_appointment.php) -------
function generateSlots24(string $startHms, string $endHms, int $intervalMinutes = 30): array {
    $slots = [];
    try {
        $start = DateTime::createFromFormat('H:i:s', $startHms);
        $end   = DateTime::createFromFormat('H:i:s', $endHms);
        if (!$start || !$end) return $slots;
        $cursor = clone $start;
        while ($cursor <= $end) {
            $slots[] = $cursor->format('H:i');
            $cursor->modify("+{$intervalMinutes} minutes");
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $slots;
}

// 1. Get doctor's availability
$working_days_array = [];
$availability_schedule = [];

try {
    $stmt = $pdo->prepare("
        SELECT ad.day_name AS available_day, da.start_time, da.end_time
          FROM doctor_availability da
          JOIN availableday ad ON da.available_day_id = ad.id
         WHERE da.doctor_id = ? AND da.is_active = 1
      ORDER BY ad.sort_order
    ");
    $stmt->execute([$doctor_id]);
    $availability_data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($availability_data as $availability) {
        $day = $availability['available_day'];
        $working_days_array[] = $day;
        $availability_schedule[$day] = [
            'start_time' => $availability['start_time'],
            'end_time'   => $availability['end_time']
        ];
    }
} catch (PDOException $e) {
    // Error handling
}

// 2. Load per-date slot overrides
$slot_overrides = [];
try {
    $stmt = $pdo->prepare("SELECT slot_date, slot_time, is_available FROM doctor_slot_overrides WHERE doctor_id = ?");
    $stmt->execute([$doctor_id]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $date = $row['slot_date'];
        $hm = date('H:i', strtotime($row['slot_time']));
        if (!isset($slot_overrides[$date])) {
            $slot_overrides[$date] = [];
        }
        $slot_overrides[$date][$hm] = [
            'is_available' => (bool)$row['is_available']
        ];
    }
} catch (PDOException $e) {
    // Error handling
}

// 3. Gather booked slots
$booked_slots = [];
try {
    $stmt = $pdo->prepare("SELECT appointment_date, appointment_time, status FROM appointments WHERE doctor_id = ? AND appointment_date >= CURDATE() AND LOWER(status) IN ('pending','confirmed','completed')");
    $stmt->execute([$doctor_id]);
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
    // Error handling
}

// 4. Generate available time slots for each day
$all_time_slots = [];
foreach ($availability_schedule as $day => $schedule) {
    $all_time_slots[$day] = generateSlots24($schedule['start_time'], $schedule['end_time'], 30);
}

// 5. Build slot state map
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
            default => ucfirst($status)
        };
        $slot_state_map[$date][$hm] = [
            'state' => $stateType,
            'label' => $label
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
            'label' => 'Closed'
        ];
    }
}

echo json_encode([
    'working_days' => $working_days_array,
    'all_slots' => $all_time_slots,
    'slot_states' => $slot_state_map
]);
