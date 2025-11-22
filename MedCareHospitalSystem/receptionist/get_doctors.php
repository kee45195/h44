<?php
require_once '../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['receptionist_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$specialization_id = isset($_GET['specialization_id']) ? (int)$_GET['specialization_id'] : 0;

try {
    $sql = "SELECT id, name FROM doctors";
    $params = [];

    if ($specialization_id > 0) {
        $sql .= " WHERE specialization_id = ?";
        $params[] = $specialization_id;
    }
    
    $sql .= " ORDER BY name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($doctors);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
}
