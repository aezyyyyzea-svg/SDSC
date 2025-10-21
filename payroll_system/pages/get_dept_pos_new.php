<?php
include '../config/db.php';
header('Content-Type: application/json');

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Get department_id from request
$department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;

if (!$department_id) {
    echo json_encode(['error' => 'No department ID provided']);
    exit;
}

try {
    // First get the department name
    $dept_query = "SELECT name FROM departments WHERE id = ?";
    $dept_stmt = $conn->prepare($dept_query);
    if (!$dept_stmt) {
        throw new Exception("Failed to prepare department query: " . $conn->error);
    }
    
    $dept_stmt->bind_param('i', $department_id);
    $dept_stmt->execute();
    $dept_result = $dept_stmt->get_result();
    $department = $dept_result->fetch_assoc();
    
    if (!$department) {
        throw new Exception("Department not found with ID: " . $department_id);
    }
    
    $dept_name = $department['name'];
    error_log("Found department: " . $dept_name);
    
    // Now get all employees for this department
    $query = "
        SELECT 
            e.id,
            e.emp_name,
            e.position as position_name,
            e.salary as base_salary
        FROM employees e
        WHERE (
            TRIM(e.department) = ? 
            OR e.department LIKE CONCAT('%', ?, '%')
        )
        AND e.deleted_at IS NULL
        ORDER BY e.emp_name ASC
    ";
    
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        throw new Exception("Failed to prepare employee query: " . $conn->error);
    }
    
    $stmt->bind_param('ss', $dept_name, $dept_name);
    
    if (!$stmt->execute()) {
        throw new Exception("Failed to execute query: " . $stmt->error);
    }
    
    $result = $stmt->get_result();
    error_log("Found " . $result->num_rows . " employees for department: " . $dept_name);
    
    $employees = array();
    while ($row = $result->fetch_assoc()) {
        $employees[] = array(
            'id' => $row['id'],
            'name' => $row['emp_name'],
            'position' => $row['position_name'],
            'salary' => $row['base_salary']
        );
        error_log("Added employee: " . $row['emp_name']);
    }
    
    // Debug output
    error_log("Returning " . count($employees) . " employees");
    error_log("Response: " . json_encode($employees));
    
    echo json_encode($employees);

} catch (Exception $e) {
    error_log("Error in get_dept_pos.php: " . $e->getMessage());
    echo json_encode(['error' => $e->getMessage()]);
}
?>