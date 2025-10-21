<?php
include '../config/db.php';
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit;
}

// Get JSON data from POST request
$data = json_decode(file_get_contents('php://input'), true);

try {
    // Start transaction
    $conn->begin_transaction();

    // Prepare the SQL statement
    $sql = "INSERT INTO payrolls (
        employee_id, pay_date, basic_pay, hours_worked, 
        overtime_hours, late_minutes, absent_hours,
        gross_pay, total_deductions, net_pay,
        created_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";

    $stmt = $conn->prepare($sql);
    
    // Bind parameters
    $stmt->bind_param(
        "isdddddddd",
        $data['emp_id'],
        $data['pay_date'],
        $data['basic_pay'],
        $data['work_hours'],
        $data['overtime_hours'],
        $data['late_minutes'],
        $data['absent_hours'],
        $data['gross_pay'],
        $data['total_deductions'],
        $data['net_pay']
    );

    // Execute the statement
    if ($stmt->execute()) {
        $conn->commit();
        echo json_encode([
            'success' => true,
            'message' => 'Payroll submitted successfully'
        ]);
    } else {
        throw new Exception("Error executing statement: " . $stmt->error);
    }

} catch (Exception $e) {
    $conn->rollback();
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}

$stmt->close();
$conn->close();
?>