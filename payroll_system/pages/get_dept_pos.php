<?php
include '../config/db.php';
header('Content-Type: application/json');

// Get department_id from request
$department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;

if (!$department_id) {
    echo json_encode(['error' => 'No department ID provided']);
    exit;
}

// Enable error logging
error_log("Fetching employees for department ID: " . $department_id);

// Get employees for the selected department
$query = "
    SELECT 
        e.id,
        e.emp_name,
        e.position as position_name,
        e.salary as base_salary,
        e.department
    FROM employees e
    JOIN departments d ON d.id = ?
    WHERE e.deleted_at IS NULL
    AND (
        TRIM(e.department) = d.name
        OR e.department LIKE CONCAT('%', d.name, '%')
        OR d.name LIKE CONCAT('%', TRIM(e.department), '%')
    )
    ORDER BY e.emp_name ASC
";

error_log("Executing query for department ID: " . $department_id);

try {
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        throw new Exception("Prepare failed: " . $conn->error);
    }

    $stmt->bind_param('i', $department_id);
    
    if (!$stmt->execute()) {
        throw new Exception("Execute failed: " . $stmt->error);
    }
    
    $result = $stmt->get_result();
    
    error_log("Query executed successfully. Found " . $result->num_rows . " employees");
} catch (Exception $e) {
    error_log("Database error: " . $e->getMessage());
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
    exit;
}

$employees = array();
while ($row = $result->fetch_assoc()) {
    $employees[] = $row;
}

echo json_encode($employees);
?>
