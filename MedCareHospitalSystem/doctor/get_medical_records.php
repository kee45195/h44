<?php
require_once '../config/config.php';

// Check if doctor is logged in
if (!isset($_SESSION['doctor_id'])) {
    http_response_code(403);
    echo '<div class="alert alert-danger"><i class="fas fa-lock me-2"></i>Access denied. Please log in.</div>';
    exit();
}

$doctor_id = $_SESSION['doctor_id'];
$patient_id = (int)($_GET['patient_id'] ?? 0);

if ($patient_id <= 0) {
    echo '<div class="alert alert-danger"><i class="fas fa-exclamation-triangle me-2"></i>Invalid patient ID.</div>';
    exit();
}

try {
    // Get patient info
    $stmt = $pdo->prepare("SELECT name FROM patients WHERE id = ?");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch();
    
    if (!$patient) {
        echo '<div class="alert alert-danger"><i class="fas fa-user-times me-2"></i>Patient not found.</div>';
        exit();
    }
   
    // Get medical records for this patient by this doctor
    $stmt = $pdo->prepare("
        SELECT mh.*, d.name as doctor_name,
               a.appointment_date AS linked_appointment_date,
               a.appointment_time AS linked_appointment_time
        FROM medical_history mh
        LEFT JOIN doctors d ON mh.doctor_id = d.id
        LEFT JOIN appointments a ON mh.appointment_id = a.id
        WHERE mh.patient_id = ? AND mh.doctor_id = ?
        ORDER BY mh.consultation_date DESC, mh.created_at DESC
    ");
    $stmt->execute([$patient_id, $doctor_id]);
    $records = $stmt->fetchAll();
    
    if (empty($records)) {
        echo '<div class="alert alert-info text-center py-4">';
        echo '<i class="fas fa-file-medical" style="font-size: 3rem; color: #ccc;"></i>';
        echo '<h5 class="mt-3 text-muted">No Medical Records</h5>';
        echo '<p class="text-muted">No medical records found for this patient. Add the first record to get started.</p>';
        echo '</div>';
    } else {
        foreach ($records as $record) {
            
            echo '<div class="card mb-4 shadow-sm border-0" style="border-left: 5px solid var(--primary-color) !important;">';
            echo '<div class="card-header bg-light d-flex justify-content-between align-items-center">';
            echo '<div>';
            echo '<strong class="text-primary"><i class="fas fa-calendar-alt me-2"></i>' . formatDate($record['consultation_date']) . '</strong>';
            if ($record['updated_at'] && $record['updated_at'] != $record['created_at']) {
                echo ' <small class="text-muted ms-2">(Updated: ' . formatDateTime($record['updated_at']) . ')</small>';
            }
            echo '</div>';
            
            // Check if editing is allowed (passed from patients.php)
            $can_edit = isset($_GET['can_edit']) && $_GET['can_edit'] == '1';
            
            if ($can_edit) {
            
                echo '<button type="button" class="btn btn-sm text-white" ';
                echo 'style="background-color: #5C6BC0; border-color: #5C6BC0;" ';
                echo 'onmouseover="this.style.backgroundColor=\'#3949AB\'; this.style.borderColor=\'#3949AB\';" ';
                echo 'onmouseout="this.style.backgroundColor=\'#5C6BC0\'; this.style.borderColor=\'#5C6BC0\';" ';
                echo 'onclick="showEditModal(' . $record['id'] . ', \'' . addslashes($record['diagnosis']) . '\', \'' . addslashes($record['prescription']) . '\', \'' . addslashes($record['treatment_notes']) . '\')">'; 
                echo '<i class="fas fa-edit me-1"></i>Edit';
                echo '</button>';
            }
            echo '</div>'; // End card-header
            
            echo '<div class="card-body">';
            
            // Diagnosis Section
            echo '<div class="mb-3">';
            echo '<h6 class="fw-bold text-dark border-bottom pb-2">Diagnosis</h6>';
            echo '<p class="card-text text-secondary">' . nl2br(htmlspecialchars($record['diagnosis'])) . '</p>';
            echo '</div>';

            // Prescription Section
            if (!empty($record['prescription'])) {
                echo '<div class="mb-3">';
                echo '<h6 class="fw-bold text-dark border-bottom pb-2">Prescription</h6>';
                echo '<p class="card-text text-secondary">' . nl2br(htmlspecialchars($record['prescription'])) . '</p>';
                echo '</div>';
            }
            
            // Notes Section
            if (!empty($record['treatment_notes'])) {
                echo '<div class="mb-3">';
                echo '<h6 class="fw-bold text-dark border-bottom pb-2">Notes</h6>';
                echo '<p class="card-text text-secondary">' . nl2br(htmlspecialchars($record['treatment_notes'])) . '</p>';
                echo '</div>';
            }

            // Footer Info (Doctor & Appointment)
            echo '<div class="mt-3 pt-2 border-top d-flex justify-content-between text-muted small">';
            echo '<span><i class="fas fa-user-md me-1"></i> Dr. ' . htmlspecialchars($record['doctor_name']) . '</span>';
            
            if (!empty($record['appointment_id'])) {
                echo '<span>';
                echo '<i class="fas fa-hashtag me-1"></i>Appt #' . (int)$record['appointment_id'];
                echo '</span>';
            }
            echo '</div>';
            
            echo '</div>'; // End card-body
            echo '</div>'; // End card
        }
    }
    
} catch (PDOException $e) {
    echo '<div class="alert alert-danger"><i class="fas fa-exclamation-triangle me-2"></i>Database error occurred while loading records.</div>';
}
?>