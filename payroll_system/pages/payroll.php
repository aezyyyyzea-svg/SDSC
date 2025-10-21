<?php 
include '../config/db.php';
include '../includes/holidays.php';
session_start();

// Security checks
if (!isset($_SESSION['user_id'])) { 
    header("Location: login.php"); 
    exit; 
}

// Generate CSRF token if not exists
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Fetch departments
$departments = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if (!$departments) {
    error_log("Error fetching departments: " . $conn->error);
}

// Initialize the employee array
$employeesByDept = array();

error_log("Starting employee data collection...");

// Get employees with their department and position info
$query = "
    SELECT 
        e.id,
        e.emp_name,
        e.department,
        d.name as department_name,
        p.name as position_name,
        p.salary
    FROM employees e
    INNER JOIN departments d ON d.id = e.department
    INNER JOIN positions p ON p.id = e.position
    WHERE e.department IS NOT NULL 
    AND e.deleted_at IS NULL
    ORDER BY d.name ASC, e.emp_name ASC
";

try {
    $result = $conn->query($query);
    if (!$result) {
        throw new Exception($conn->error);
    }

    error_log("Found " . $result->num_rows . " employees");

    // Process employees
    while ($row = $result->fetch_assoc()) {
        $dept_id = $row['department'];
        
        // Skip deleted employees
        if ($row['deleted_at'] !== null) {
            continue;
        }
        
        // Initialize department array if needed
        if (!isset($employeesByDept[$dept_id])) {
            $employeesByDept[$dept_id] = array();
        }
        
        // Add employee to department array
        $employeesByDept[$dept_id][] = array(
            'id' => $row['id'],
            'name' => $row['emp_name'],
            'position' => $row['position_name'],
            'salary' => $row['salary']
        );
        
        error_log("Added employee: {$row['emp_name']} to department {$dept_id}");
    }
    
    error_log("Processed departments: " . implode(", ", array_keys($employeesByDept)));
    error_log("Total employees by department: " . print_r($employeesByDept, true));
    
} catch (Exception $e) {
    error_log("Error processing employees: " . $e->getMessage());
    $employeesByDept = array();
}

// --- HELPER FUNCTIONS ---
function sanitize_numeric($value, $min = 0, $default = 0) {
    $value = filter_var($value, FILTER_VALIDATE_FLOAT);
    return ($value !== false && $value >= $min) ? $value : $default;
}

function get_working_days($month, $year) {
    $working_days = 0;
    $holidays = get_holidays($month, $year);
    $num_days = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    
    for ($day = 1; $day <= $num_days; $day++) {
        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
        $weekday = date('N', strtotime($date));
        
        // Check if it's a weekday (1-5 represents Monday-Friday)
        if ($weekday <= 5 && !in_array($date, array_column($holidays, 'date'))) {
            $working_days++;
        }
    }
    
    return $working_days;
}

function get_holiday_pay($basic_pay, $holidays) {
    $daily_rate = $basic_pay / 22; // Standard monthly days
    $holiday_pay = 0;
    
    foreach ($holidays as $holiday) {
        switch ($holiday['type']) {
            case 'regular':
                $holiday_pay += $daily_rate * 2; // 200% of daily rate
                break;
            case 'special':
                $holiday_pay += $daily_rate * 1.3; // 130% of daily rate
                break;
        }
    }
    
    return round($holiday_pay, 2);
}

// --- PAYROLL COMPUTATION FUNCTIONS ---

// Constants for payroll calculations
const WORKING_DAYS_PER_MONTH = 26;  // Standard working days per month
const HOURS_PER_DAY = 8;            // Standard hours per day
const MINUTES_PER_HOUR = 60;        // Minutes in an hour
const OVERTIME_RATE = 1.25;         // 25% additional for overtime
const SSS_RATE = 0.045;             // 4.5% SSS
const PHILHEALTH_RATE = 0.025;      // 2.5% PhilHealth
const PAGIBIG_RATE = 0.02;          // 2% Pag-IBIG
const PAGIBIG_MAX = 100;            // Maximum Pag-IBIG contribution
const TAX_THRESHOLD = 20000;        // Monthly salary threshold for tax
const TAX_RATE = 0.10;              // 10% tax for salaries above threshold

// Helper function to calculate hourly rate
function calculate_hourly_rate($monthly_salary) {
    return $monthly_salary / (WORKING_DAYS_PER_MONTH * HOURS_PER_DAY);
}

// Helper function to calculate days from hours
function calculate_working_days($hours) {
    return round($hours / HOURS_PER_DAY, 2);
}

// Main computation function with improved validation and calculations
function compute_payroll($monthly_salary, $hours_worked, $absent_hours = 0, $late_minutes = 0, $overtime_hours = 0) {
    // Sanitize and validate all inputs
    $monthly_salary = sanitize_numeric($monthly_salary, 0.01);
    $hours_worked = sanitize_numeric($hours_worked);
    $absent_hours = sanitize_numeric($absent_hours);
    $late_minutes = sanitize_numeric($late_minutes);
    $overtime_hours = sanitize_numeric($overtime_hours);

    // Return error if basic validation fails
    if ($monthly_salary <= 0 || $hours_worked < 0) {
        return [
            'status' => 'error',
            'message' => 'Invalid salary or work hours',
            'gross' => 0,
            'work_days' => 0,
            'deductions' => 0,
            'net_pay' => 0
        ];
    }

    // Calculate rates using new formulas
    $daily_rate = $monthly_salary / WORKING_DAYS_PER_MONTH;
    $hourly_rate = $daily_rate / HOURS_PER_DAY;
    $minute_rate = $hourly_rate / MINUTES_PER_HOUR;
    
    // 1. Calculate Working Days
    $work_days = $hours_worked / HOURS_PER_DAY;
    
    // 2. Regular Hours Pay Calculation
    $regular_hours = $hours_worked;
    $regular_pay = round($regular_hours * $hourly_rate, 2);
    
    // 3. Overtime Pay Calculation
    $overtime_pay = 0;
    if ($overtime_hours > 0) {
        $overtime_rate = $hourly_rate * OVERTIME_RATE;
        $overtime_pay = round($overtime_hours * $overtime_rate, 2);
    }
    
    // 4. Calculate Gross Pay (regular + overtime)
    $gross_pay = $regular_pay + $overtime_pay;
    
    // 5. Calculate Attendance Deductions using new formulas
    // Initialize deduction variables
    $late_deduction = 0;
    $absent_deduction = 0;
    $attendance_deductions = 0;

    // Calculate late minutes deduction if any
    if ($late_minutes > 0) {
        // Late deduction = (Monthly Salary/26/8/60) * late_minutes
        $per_minute = ($monthly_salary / WORKING_DAYS_PER_MONTH / HOURS_PER_DAY / MINUTES_PER_HOUR);
        $late_deduction = $per_minute * $late_minutes;
        $late_deduction = round($late_deduction, 2);
        error_log("Late calculation: Rate per minute: $per_minute, Minutes: $late_minutes, Deduction: $late_deduction");
    }

    // Calculate absent hours deduction if any
    if ($absent_hours > 0) {
        // Absent deduction = (Monthly Salary/26/8) * absent_hours
        $per_hour = ($monthly_salary / WORKING_DAYS_PER_MONTH / HOURS_PER_DAY);
        $absent_deduction = $per_hour * $absent_hours;
        $absent_deduction = round($absent_deduction, 2);
        error_log("Absent calculation: Rate per hour: $per_hour, Hours: $absent_hours, Deduction: $absent_deduction");
    }

    // Sum up attendance deductions
    $attendance_deductions = $late_deduction + $absent_deduction;
    error_log("Total Attendance Deductions: Late($late_deduction) + Absent($absent_deduction) = $attendance_deductions");

    // 6. Calculate Mandatory Deductions
    // First determine tax based on monthly base salary
    $tax = 0;
    $tax_status = "EXEMPT (₱0-₱20,000)";
    
    // Check monthly base salary (not gross pay) for tax calculation
    if ($monthly_salary <= 20000) {
        $tax = 0;
        $tax_status = "EXEMPT (₱0-₱20,000)";
    } else {
        $tax = round($monthly_salary * TAX_RATE, 2);
        $tax_status = "TAXABLE (Above ₱20,000)";
    }
    
    error_log("Tax Calculation:");
    error_log("Monthly Base Salary: ₱" . number_format($monthly_salary, 2));
    error_log("Tax Status: $tax_status");
    error_log("Tax Amount: ₱" . number_format($tax, 2));    // SSS (4.5%)
    $sss = round($gross_pay * SSS_RATE, 2);
    
    // PhilHealth (2.5%)
    $philhealth = round($gross_pay * PHILHEALTH_RATE, 2);
    
    // Pag-IBIG (2% with 100 peso maximum)
    $pagibig = round($gross_pay * PAGIBIG_RATE, 2);
    $pagibig = min($pagibig, PAGIBIG_MAX);
    
    // 7. Calculate Total Deductions
    // Sum up government deductions
    $statutory_deductions = $tax + $sss + $philhealth + $pagibig;
    
    // Calculate final total deductions (government + attendance)
    $total_deductions = $statutory_deductions + $attendance_deductions;
    $total_deductions = round($total_deductions, 2);
    
    error_log("\nDETAILED DEDUCTIONS BREAKDOWN:");
    error_log("----------------------------------------");
    error_log("1. Government Deductions:");
    error_log("   - Tax: ₱" . number_format($tax, 2) . " ($tax_status)");
    error_log("   - SSS (4.5%): ₱" . number_format($sss, 2));
    error_log("   - PhilHealth (2.5%): ₱" . number_format($philhealth, 2));
    error_log("   - Pag-IBIG (2%): ₱" . number_format($pagibig, 2));
    error_log("   Subtotal (Government): ₱" . number_format($statutory_deductions, 2));
    error_log("----------------------------------------");
    error_log("2. Attendance Deductions:");
    error_log("   - Late ($late_minutes mins): ₱" . number_format($late_deduction, 2));
    error_log("   - Absent ($absent_hours hrs): ₱" . number_format($absent_deduction, 2));
    error_log("   Subtotal (Attendance): ₱" . number_format($attendance_deductions, 2));
    error_log("----------------------------------------");
    error_log("TOTAL DEDUCTIONS: ₱" . number_format($total_deductions, 2));
    
    // 8. Calculate Net Pay
    $net_pay = round($gross_pay - $total_deductions, 2);

    return [
        'status' => 'success',
        'salary_info' => [
            'monthly_salary' => $monthly_salary,
            'daily_rate' => $daily_rate,
            'hourly_rate' => $hourly_rate,
            'minute_rate' => $minute_rate
        ],
        'work_info' => [
            'work_days' => $work_days,
            'hours_worked' => $hours_worked,
            'overtime_hours' => $overtime_hours,
            'absent_hours' => $absent_hours,
            'late_minutes' => $late_minutes
        ],
        'earnings' => [
            'regular_pay' => $regular_pay,
            'overtime_pay' => $overtime_pay,
            'gross_pay' => $gross_pay
        ],
        'deductions' => [
            'attendance' => [
                'late_deduction' => $late_deduction,
                'absent_deduction' => $absent_deduction,
                'total_attendance_deductions' => $attendance_deductions
            ],
            'government' => [
                'tax' => $tax,
                'tax_status' => $tax_status,
                'sss' => $sss,
                'philhealth' => $philhealth,
                'pagibig' => $pagibig,
                'total_statutory_deductions' => $statutory_deductions
            ],
            'total_deductions' => $total_deductions
        ],
        'net_pay' => $net_pay
    ];
}

// --- ADD PAYROLL ---
if (isset($_POST['add_payroll']) && isset($_POST['csrf_token']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    // Sanitize inputs
    $emp_id = filter_var($_POST['emp_id'], FILTER_VALIDATE_INT);
    $pay_date = htmlspecialchars($_POST['pay_date'], ENT_QUOTES, 'UTF-8');
    $basic_pay = sanitize_numeric($_POST['basic_pay'], 0.01);
    $hours_worked = sanitize_numeric($_POST['work_hours'], 0);
    $absent_hours = sanitize_numeric($_POST['absent_hours'] ?? 0);
    $late_minutes = sanitize_numeric($_POST['late_minutes'] ?? 0);
    $overtime_hours = sanitize_numeric($_POST['overtime_hours'] ?? 0);

    if ($emp_id && $pay_date && strtotime($pay_date)) {
        try {
            // Begin transaction
            $conn->begin_transaction();

            // Compute payroll
            $calc = compute_payroll($basic_pay, $hours_worked, $absent_hours, $late_minutes, $overtime_hours);
            
            if ($calc['status'] === 'error') {
                throw new Exception($calc['message']);
            }

            // Prepare and execute insert statement
            $stmt = $conn->prepare("INSERT INTO payrolls 
                (emp_id, pay_date, basic_pay, hours_worked, absent_hours, late_minutes, overtime_hours,
                 overtime_pay, late_deduction, absent_deduction, gross_pay, tax, sss, philhealth, 
                 pagibig, deductions, net_pay, working_days)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            if (!$stmt) {
                throw new Exception("Prepare failed: " . $conn->error);
            }

            $stmt->bind_param("isdddddddddddddddd",
                $emp_id, $pay_date, $basic_pay, $hours_worked, $absent_hours, $late_minutes, $overtime_hours,
                $calc['earnings']['overtime_pay'], 
                $calc['deductions']['attendance']['late_deduction'], 
                $calc['deductions']['attendance']['absent_deduction'], 
                $calc['earnings']['gross_pay'],
                $calc['deductions']['government']['tax'], 
                $calc['deductions']['government']['sss'], 
                $calc['deductions']['government']['philhealth'], 
                $calc['deductions']['government']['pagibig'],
                $calc['deductions']['total_deductions'], 
                $calc['net_pay'], 
                $calc['work_info']['work_days']
            );

            if (!$stmt->execute()) {
                throw new Exception("Execute failed: " . $stmt->error);
            }

            $stmt->close();
            $conn->commit();

            $_SESSION['success_msg'] = "Payroll record added successfully.";
            header("Location: payroll.php");
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['error_msg'] = "Error: " . $e->getMessage();
            header("Location: payroll.php");
            exit;
        }
    } else {
        $_SESSION['error_msg'] = "Invalid input data provided.";
        header("Location: payroll.php");
        exit;
    }
}

// --- UPDATE PAYROLL ---
if (isset($_POST['update_payroll']) && isset($_POST['csrf_token']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    // Sanitize inputs
    $id = filter_var($_POST['id'], FILTER_VALIDATE_INT);
    $emp_id = filter_var($_POST['emp_id'], FILTER_VALIDATE_INT);
    $pay_date = filter_var($_POST['pay_date'], FILTER_SANITIZE_STRING);
    $basic_pay = sanitize_numeric($_POST['basic_pay'], 0.01);
    $hours_worked = sanitize_numeric($_POST['work_hours'], 0);
    $absent_hours = sanitize_numeric($_POST['absent_hours'] ?? 0);
    $late_minutes = sanitize_numeric($_POST['late_minutes'] ?? 0);
    $overtime_hours = sanitize_numeric($_POST['overtime_hours'] ?? 0);

    if ($id && $emp_id && $pay_date && strtotime($pay_date)) {
        try {
            // Begin transaction
            $conn->begin_transaction();

            // Compute payroll
            $calc = compute_payroll($basic_pay, $hours_worked, $absent_hours, $late_minutes, $overtime_hours);
            
            if ($calc['status'] === 'error') {
                throw new Exception($calc['message']);
            }

            // Prepare and execute update statement
            $stmt = $conn->prepare("UPDATE payrolls 
                SET emp_id=?, pay_date=?, basic_pay=?, hours_worked=?, absent_hours=?, 
                    late_minutes=?, overtime_hours=?, overtime_pay=?, late_deduction=?, 
                    absent_deduction=?, gross_pay=?, tax=?, sss=?, philhealth=?, pagibig=?, 
                    deductions=?, net_pay=?, working_days=?
                WHERE id=?");
            
            if (!$stmt) {
                throw new Exception("Prepare failed: " . $conn->error);
            }

            $stmt->bind_param("isdddddddddddddddddi",
                $emp_id, $pay_date, $basic_pay, $hours_worked, $absent_hours, $late_minutes, 
                $overtime_hours, 
                $calc['earnings']['overtime_pay'], 
                $calc['deductions']['attendance']['late_deduction'], 
                $calc['deductions']['attendance']['absent_deduction'], 
                $calc['earnings']['gross_pay'],
                $calc['deductions']['government']['tax'], 
                $calc['deductions']['government']['sss'], 
                $calc['deductions']['government']['philhealth'], 
                $calc['deductions']['government']['pagibig'],
                $calc['deductions']['total_deductions'], 
                $calc['net_pay'], 
                $calc['work_info']['work_days'], 
                $id
            );

            if (!$stmt->execute()) {
                throw new Exception("Execute failed: " . $stmt->error);
            }

            $stmt->close();
            $conn->commit();

            $_SESSION['success_msg'] = "Payroll record updated successfully.";
            header("Location: payroll.php");
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['error_msg'] = "Error: " . $e->getMessage();
            header("Location: payroll.php");
            exit;
        }
    } else {
        $_SESSION['error_msg'] = "Invalid input data provided.";
        header("Location: payroll.php");
        exit;
    }
}

// --- DELETE PAYROLL ---
if (isset($_GET['delete']) && isset($_GET['csrf_token']) && $_GET['csrf_token'] === $_SESSION['csrf_token']) {
    $id = filter_var($_GET['delete'], FILTER_VALIDATE_INT);
    
    if ($id) {
        try {
            $conn->begin_transaction();
            
            // Use prepared statement for delete
            $stmt = $conn->prepare("DELETE FROM payrolls WHERE id = ?");
            if (!$stmt) {
                throw new Exception("Prepare failed: " . $conn->error);
            }
            
            $stmt->bind_param("i", $id);
            
            if (!$stmt->execute()) {
                throw new Exception("Execute failed: " . $stmt->error);
            }
            
            $stmt->close();
            $conn->commit();
            
            $_SESSION['success_msg'] = "Payroll record deleted successfully.";
            
        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['error_msg'] = "Error deleting record: " . $e->getMessage();
        }
    } else {
        $_SESSION['error_msg'] = "Invalid payroll record ID.";
    }
    
    header("Location: payroll.php");
    exit;
}

// --- EDIT PAYROLL ---
$edit = null;
if (isset($_GET['edit'])) {
    $id = intval($_GET['edit']);
    if ($id) $edit = $conn->query("SELECT * FROM payrolls WHERE id=$id")->fetch_assoc();
}

// --- FETCH DATA ---
$payrolls = $conn->query("
    SELECT p.*, e.emp_name, d.name as department 
    FROM payrolls p 
    JOIN employees e ON e.id = p.emp_id
    JOIN departments d ON d.id = e.department 
    ORDER BY p.id DESC
");

// Get employees with their department and position information
$query = "
    SELECT 
        e.id,
        e.emp_name,
        e.department,
        e.position as position_name,
        e.salary
    FROM employees e
    WHERE e.deleted_at IS NULL
    ORDER BY e.department ASC, e.emp_name ASC
";

error_log("Executing employee query: " . $query);
$employees = $conn->query($query);

if (!$employees) {
    error_log("Error fetching employees: " . $conn->error);
}

// Debug: Print the first employee's data
if ($firstEmployee = $employees->fetch_assoc()) {
    error_log("First employee data: " . print_r($firstEmployee, true));
    // Reset the pointer back to the beginning
    $employees->data_seek(0);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Payroll - SDSC</title>
<link rel="stylesheet" href="../style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
:root {
  --primary: #1e8f4a;
  --primary-dark: #166c36;
  --secondary: #6c757d;
  --secondary-dark: #545b62;
  --light: #f8f9fa;
  --border: #dee2e6;
  --danger: #dc3545;
  --danger-dark: #c82333;
  --info: #17a2b8;
  --info-dark: #138496;
  --warning: #ffc107;
  --warning-dark: #e0a800;
  --success: #28a745;
  --success-dark: #218838;
  --card-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
}

body { 
  font-family: "Poppins", sans-serif; 
  background: var(--light); 
  margin: 0; 
  min-height: 100vh;
}

.content-card { 
  background: #fff;
  border-radius: 0.5rem;
  padding: 1.5rem;
  box-shadow: var(--card-shadow);
  margin-bottom: 1.5rem;
  transition: box-shadow 0.3s ease;
}

.content-card:hover {
  box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
}

.section-card {
  padding: 1.25rem;
  margin-bottom: 1.25rem;
}

.section-title {
  font-size: 1.1rem;
  color: #333;
  margin: 0 0 1rem 0;
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding-bottom: 0.75rem;
  border-bottom: 1px solid #ddd;
  font-weight: 500;
}

.section-title i {
  font-size: 1.1rem;
  color: #333;
}

.form-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 1.25rem;
  margin-bottom: 1rem;
}

.form-row:last-child {
  margin-bottom: 0;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.form-grid input, 
.form-grid select { 
  padding: 0.75rem 1rem;
  border-radius: 0.375rem;
  border: 1px solid var(--border);
  transition: all 0.2s ease-in-out;
  font-size: 0.875rem;
  width: 100%;
}

.form-grid input:focus,
.form-grid select:focus {
  outline: none;
  border-color: var(--primary);
  box-shadow: 0 0 0 0.2rem rgba(30, 143, 74, 0.25);
}

.form-grid label {
  font-size: 0.9rem;
  color: #2e7d32;
  font-weight: 500;
  display: flex;
  align-items: center;
  gap: 8px;
}

.form-grid label i {
  font-size: 1rem;
}

.input-help {
  font-size: 0.75rem;
  color: var(--secondary);
  margin-top: 0.25rem;
}

.form-grid input:disabled,
.form-grid select:disabled {
  background-color: var(--light);
  cursor: not-allowed;
  opacity: 0.7;
}

    .content-card { 
      background: #fff;
      border-radius: 0.5rem;
      padding: 1.5rem;
      box-shadow: var(--card-shadow);
      margin-bottom: 1.5rem;
      transition: box-shadow 0.3s ease;
    }

    .content-card:hover {
      box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
    }

    .form-grid { 
      display: grid; 
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); 
      gap: 1rem; 
      margin-top: 1rem;
    }

    .form-group {
      display: flex;
      flex-direction: column;
      gap: 0.5rem;
      position: relative;
    }

    .form-row {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 1rem;
      margin-bottom: 1rem;
    }

    @media (max-width: 1200px) {
      .form-row {
        grid-template-columns: repeat(2, 1fr);
      }
    }

    @media (max-width: 768px) {
      .form-row {
        grid-template-columns: 1fr;
      }
    }

    #employee_group {
      transition: all 0.3s ease;
    }

    .form-group select:disabled {
      background-color: #f5f5f5;
      cursor: not-allowed;
      opacity: 0.5;
    }

    .form-group select {
      height: 42px;
      padding: 0 1rem;
      border: 1px solid var(--border);
      border-radius: 0.375rem;
      background-color: white;
      cursor: pointer;
      font-size: 0.9rem;
      transition: all 0.2s ease;
    }

    .form-group select:not(:disabled):hover {
      border-color: var(--primary);
    }

    .form-group select:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(46,125,50,0.1);
    }

    .form-group label {
      font-size: 0.9rem;
      color: #333;
      font-weight: 500;
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 0.5rem;
    }

    .form-group label i {
      font-size: 0.9rem;
      color: #333;
    }

    .form-group:hover label i {
      color: #666;
    }

    .form-group input,
    .form-group select {
      width: 100%;
      padding: 8px 12px;
      border: 1px solid #ddd;
      border-radius: 4px;
      font-size: 0.95rem;
      transition: border-color 0.2s;
      background: white;
      color: #333;
      height: 40px;
    }

    .form-group input:hover,
    .form-group select:hover {
      border-color: #999;
    }

    .form-group input:focus,
    .form-group select:focus {
      border-color: #666;
      outline: none;
    }

    .form-group select {
      appearance: none;
      background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%232e7d32' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e");
      background-repeat: no-repeat;
      background-position: right 15px center;
      background-size: 15px;
      padding-right: 45px;
    }

    .form-group select:disabled {
      background-color: #f5f5f5;
      cursor: not-allowed;
      opacity: 0.7;
    }

    #employee_group {
      opacity: 0;
      transform: translateY(-10px);
      transition: all 0.3s ease;
    }

    #employee_group.visible {
      opacity: 1;
      transform: translateY(0);
    }

    .input-help {
      color: #666;
      font-size: 0.8rem;
      margin-top: 4px;
    }

    /* Deductions Section Styles */
    .deductions-section {
      margin-top: 2rem;
      background: #fff;
      border-radius: 0.5rem;
      padding: 1.5rem;
    }

    .deduction-box {
      background: #f8f9fa;
      border: 1px solid #e9ecef;
      border-radius: 0.5rem;
      padding: 1.25rem;
      margin-bottom: 1.25rem;
    }

    .deduction-box h4 {
      color: #2e7d32;
      font-size: 1rem;
      margin: 0 0 1rem 0;
      display: flex;
      align-items: center;
      gap: 0.5rem;
    }

    .deduction-box h4 i {
      background: #e8f5e9;
      padding: 0.5rem;
      border-radius: 0.375rem;
      font-size: 0.9rem;
    }

    .input-group {
      display: flex;
      align-items: center;
      gap: 0.5rem;
    }

    .deduction-display {
      background: #e8f5e9;
      color: #2e7d32;
      padding: 0.5rem 0.75rem;
      border-radius: 0.375rem;
      font-weight: 500;
      min-width: 100px;
      text-align: right;
    }

    .deductions-summary {
      background: #e8f5e9;
      border-radius: 0.5rem;
      padding: 1.25rem;
      margin-top: 1.25rem;
    }

    .summary-item {
      display: flex;
      justify-content: space-between;
      padding: 0.5rem 0;
      color: #2e7d32;
    }

    .summary-item + .summary-item {
      border-top: 1px dashed #b7dfb9;
    }

    .summary-item.total {
      border-top: 2px solid #2e7d32;
      font-weight: 600;
      font-size: 1.1rem;
      margin-top: 0.5rem;
      padding-top: 0.75rem;
    }

    .info-box {
      background: #e8f5e9;
      padding: 12px;
      border-radius: 8px;
      color: #2e7d32;
      font-size: 0.9rem;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .info-box i {
      font-size: 1.1rem;
    }

    input[readonly], input:disabled {
      background-color: #f8f9fa;
      cursor: not-allowed;
      border-color: #dee2e6 !important;
      opacity: 0.7;
    }

    input:disabled + .input-help {
      color: #6c757d;
      font-style: italic;
    }

    .form-group.disabled label {
      color: #6c757d;
    }

    .form-group.disabled label i {
      background: #f8f9fa;
      color: #6c757d;
    }

    /* Pay Breakdown Styling */
    .pay-breakdown {
      background: #f8f9fa;
      border: 1px solid #e9ecef;
      border-radius: 6px;
      padding: 8px 12px;
      margin: 8px 0;
      font-size: 0.9rem;
    }

    .breakdown-item {
      display: flex;
      justify-content: space-between;
      padding: 4px 0;
      color: #2e7d32;
    }

    .breakdown-item + .breakdown-item {
      border-top: 1px dashed #e9ecef;
      margin-top: 4px;
      padding-top: 8px;
    }

    .breakdown-item span:last-child {
      font-weight: 500;
    }

    .form-actions {
      display: flex;
      gap: 10px;
      margin-top: 10px;
    }

    .btn { 
  background: var(--primary);
  color: #fff;
  border: none;
  padding: 0.75rem 1.25rem;
  border-radius: 0.375rem;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  transition: all 0.2s ease-in-out;
  font-size: 0.875rem;
  font-weight: 500;
  text-decoration: none;
  box-shadow: 0 1px 3px rgba(0,0,0,0.12);
}

.btn:hover { 
  background: var(--primary-dark);
  transform: translateY(-1px);
  box-shadow: 0 4px 6px rgba(0,0,0,0.12);
}

.btn:active {
  transform: translateY(0);
  box-shadow: 0 1px 3px rgba(0,0,0,0.12);
}

.btn i {
  font-size: 0.9rem;
}

.btn.ghost { 
  background: transparent; 
  border: 1px solid var(--primary); 
  color: var(--primary);
  box-shadow: none;
}

.btn.ghost:hover { 
  background: var(--primary); 
  color: white;
}

    .table-container {
      overflow-x: auto;
      margin-top: 20px;
    }

    .table {
      width: 100%;
      border-collapse: separate;
      border-spacing: 0;
      background: white;
      border-radius: 12px;
      overflow: hidden;
    }

    .table th,
    .table td {
      padding: 14px 16px;
      text-align: left;
      border-bottom: 1px solid #e8f5e9;
    }

    .table th {
      background: linear-gradient(135deg, #2e7d32, #1b5e20);
      color: white;
      font-weight: 600;
      font-size: 0.9rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      position: sticky;
      top: 0;
      z-index: 10;
    }

    .table th i {
      margin-left: 4px;
      opacity: 0.8;
    }

    .table tbody tr {
      transition: all 0.2s ease;
    }

    .table tbody tr:hover {
      background: #f1f8e9;
      transform: scale(1.002);
    }

    .table td {
      font-size: 0.95rem;
      color: #333;
    }

    .table td b {
      color: #2e7d32;
      font-weight: 600;
    }

    .table td:first-child {
      font-weight: 500;
      color: #1b5e20;
    }

    .table td .actions {
      display: flex;
      gap: 8px;
      opacity: 0;
      transition: opacity 0.2s ease;
    }

    .table tr:hover .actions {
      opacity: 1;
    }

    .table td .actions a {
      padding: 6px;
      border-radius: 8px;
      color: white;
      text-decoration: none;
      font-size: 1rem;
      display: flex;
      align-items: center;
      justify-content: center;
      width: 32px;
      height: 32px;
      transition: all 0.2s ease;
    }

    .table td .actions .edit {
      background: #1976d2;
    }

    .table td .actions .delete {
      background: #d32f2f;
    }

    .table td .actions a:hover {
      transform: translateY(-2px);
      box-shadow: 0 4px 8px rgba(0,0,0,0.1);
    }

    .table td .actions {
      display: flex;
      gap: 8px;
    }

    .table td .actions a {
      padding: 6px 10px;
      border-radius: 4px;
      color: white;
      text-decoration: none;
      font-size: 0.9rem;
      transition: all 0.2s;
    }

    .table td .actions a:hover {
      transform: translateY(-1px);
    }

    .table td .actions .edit {
      background: var(--blue);
    }

    .table td .actions .delete {
      background: var(--red);
    }

    /* Modal Popup Styles */
    .modal-overlay {
      display: none;
      position: fixed;
      top: 0;
      left: 0;
      width: 100%;
      height: 100%;
      background: rgba(0, 0, 0, 0.5);
      z-index: 1000;
      justify-content: center;
      align-items: center;
      backdrop-filter: blur(4px);
    }

    .modal {
      background: #ffffff;
      border-radius: 12px;
      padding: 2rem;
      width: 90%;
      max-width: 900px;
      max-height: 90vh;
      overflow-y: auto;
      position: relative;
      box-shadow: 0 10px 25px rgba(0,0,0,0.2);
      animation: modalFadeIn 0.3s ease;
    }

    .modal .close-modal {
      position: absolute;
      top: 1rem;
      right: 1rem;
      background: none;
      border: none;
      font-size: 1.5rem;
      color: #666;
      cursor: pointer;
      padding: 0.5rem;
      border-radius: 4px;
      transition: all 0.2s;
    }

    .modal .close-modal:hover {
      background: #f8f9fa;
      color: #333;
    }

    #modalOverlay {
      opacity: 0;
      visibility: hidden;
      transition: all 0.3s ease;
    }

    #modalOverlay.active {
      opacity: 1;
      visibility: visible;
    }

    .records-modal {
      max-width: 1100px !important;
    }

    #recordsModalOverlay {
      z-index: 1100;
    }

    .records-modal .table {
      margin-bottom: 0;
      background: white;
      border-radius: 8px;
      overflow: hidden;
    }

    .records-modal .table th {
      background: #f8f9fa;
      color: #2e7d32;
      font-weight: 600;
      padding: 1rem;
      border-bottom: 2px solid #e9ecef;
    }

    .records-modal .table td {
      padding: 0.75rem 1rem;
      vertical-align: middle;
    }

    .records-modal .table tbody tr:hover {
      background-color: rgba(46, 125, 50, 0.05);
    }

    .records-modal .actions {
      display: flex;
      gap: 0.5rem;
      justify-content: flex-end;
    }

    .records-modal .btn-sm {
      padding: 0.25rem 0.75rem;
      font-size: 0.875rem;
      display: inline-flex;
      align-items: center;
      gap: 0.5rem;
      border-radius: 4px;
      transition: all 0.2s ease;
    }

    .records-modal .btn-primary {
      background-color: #1976d2;
      color: white;
    }

    .records-modal .btn-danger {
      background-color: #dc3545;
      color: white;
    }

    .records-modal .btn-sm:hover {
      transform: translateY(-1px);
      box-shadow: 0 4px 8px rgba(0,0,0,0.1);
    }

    .records-modal {
      width: 95%;
      max-width: 1200px;
    }

    .modal h3 {
      margin: 0 0 1.5rem;
      color: #1b5e20;
      font-size: 1.5rem;
      font-weight: 600;
      display: flex;
      align-items: center;
      gap: 0.75rem;
    }

    .modal h3 i {
      background: #e8f5e9;
      color: #2e7d32;
      padding: 0.75rem;
      border-radius: 8px;
      font-size: 1.1rem;
    }

    @keyframes modalFadeIn {
      from {
        opacity: 0;
        transform: translateY(-20px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .computation-section {
      background: white;
      border-radius: 12px;
      padding: 20px;
      margin: 15px 0;
      box-shadow: 0 2px 8px rgba(0,0,0,0.05);
    }

    .computation-section h4 {
      margin: 0 0 15px;
      color: #2e7d32;
      font-size: 1.1rem;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .computation-section h4 i {
      background: #e8f5e9;
      padding: 8px;
      border-radius: 8px;
      font-size: 1rem;
    }

    .summary-table {
      width: 100%;
      border-collapse: collapse;
    }

    .summary-table th,
    .summary-table td {
      padding: 10px;
      border-bottom: 1px solid #e8f5e9;
    }

    .summary-table th {
      text-align: left;
      color: #666;
      font-weight: 500;
      width: 60%;
    }

    .summary-table td {
      text-align: right;
      font-weight: 600;
      color: #2e7d32;
    }

    .total-row th,
    .total-row td {
      font-size: 1.2rem;
      color: #1b5e20;
      border-top: 2px solid #2e7d32;
    }

    @keyframes popup {
      from { transform: scale(0.9); opacity: 0; }
      to { transform: scale(1); opacity: 1; }
    }

    .modal h3 {
      margin: 0 0 20px;
      font-size: 24px;
      color: #1b5e20;
      font-weight: 700;
      text-align: center;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
    }

    .modal h3 i {
      font-size: 1.2rem;
      background: #e8f5e9;
      color: #2e7d32;
      padding: 10px;
      border-radius: 12px;
    }

    .modal table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 20px;
      background: white;
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 2px 12px rgba(0,0,0,0.05);
    }

    .modal tr {
      transition: all 0.2s ease;
    }

    .modal tr:hover {
      background: #f1f8e9;
    }

    .modal th, .modal td {
      text-align: left;
      padding: 12px 16px;
      font-size: 15px;
      border-bottom: 1px solid #e8f5e9;
    }

    .modal th { 
      width: 60%; 
      color: #2e7d32;
      font-weight: 600;
    }

    .modal td {
      font-weight: 500;
      color: #333;
    }

    .modal tr:last-child {
      background: #e8f5e9;
      font-weight: 700;
    }

    .modal tr:last-child th,
    .modal tr:last-child td {
      color: #1b5e20;
      font-size: 1.1rem;
    }

    .modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 12px;
      margin-top: 20px;
    }
  </style>
</head>
<body>
<?php include '../includes/sidebar.php'; ?>
<div class="main-area">
  <?php include '../includes/header.php'; ?>

  <section class="content">
    <div class="content-card">
      <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 20px;">
        <div style="background: #e8f5e9; width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center;">
          <i class="fas fa-file-invoice-dollar" style="font-size: 1.2rem; color: #2e7d32;"></i>
        </div>
        <h2 style="margin: 0; color: #1b5e20;"><?= $edit ? 'Edit Payroll Record' : 'Create New Payroll' ?></h2>
      </div>
      <form method="POST" id="payrollForm">
        <input type="hidden" name="id" value="<?= $edit['id'] ?? '' ?>">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        
        <!-- Employee Selection Section -->
        <div class="section-card">
          <h3 class="section-title">
            <i class="fas fa-user-tie"></i> Employee Information
          </h3>
          <div class="form-row">
            <!-- Department Selection -->
            <div class="form-group">
              <label for="dept_select">
                <i class="fas fa-building"></i> Department
              </label>
              <select name="department_id" id="dept_select" required>
                <option value="">Select Department</option>
                <?php
                mysqli_data_seek($departments, 0);
                while($d = $departments->fetch_assoc()): 
                  $selected = ($edit && $edit['department_id'] == $d['id']) ? 'selected' : '';
                ?>
                  <option value="<?= $d['id'] ?>" <?= $selected ?>><?= htmlspecialchars($d['name']) ?></option>
                <?php endwhile; ?>
              </select>
              <small class="input-help">Select a department first</small>
            </div>

            <!-- Employee Selection -->
            <div class="form-group" id="employee_group">
              <label for="emp_select">
                <i class="fas fa-user"></i> Employee
              </label>
              <select name="emp_id" id="emp_select" required disabled>
                <option value="">Select Employee</option>
              </select>
              <small class="input-help">Choose from department employees</small>
            </div>
          </div>

          <script>
          // Get employees data from PHP with error handling
// Employee selection handling
document.addEventListener('DOMContentLoaded', function() {
    const deptSelect = document.getElementById('dept_select');
    const empSelect = document.getElementById('emp_select');
    const employeeGroup = document.getElementById('employee_group');
    const employeeDetails = document.getElementById('employee_details');
    const positionInput = document.getElementById('emp_position');
    const salaryInput = document.getElementById('basic_pay');

    // Function to fetch and update employee dropdown
    function updateEmployeeDropdown(departmentId) {
        if (!departmentId) {
            empSelect.innerHTML = '<option value="">Select Department First</option>';
            empSelect.disabled = true;
            employeeGroup.style.opacity = '0.5';
            employeeDetails.style.display = 'none';
            return;
        }

        // Show loading state
        empSelect.innerHTML = '<option value="">Loading...</option>';
        empSelect.disabled = true;
        employeeGroup.style.opacity = '0.5';

        // Fetch employees from server
        fetch(`get_dept_pos_new.php?department_id=${departmentId}`)
            .then(response => response.json())
            .then(data => {
                console.log('Received employees:', data);
                
                empSelect.innerHTML = '<option value="">Select Employee</option>';
                
                if (data && data.length > 0) {
                    data.forEach(emp => {
                        const option = document.createElement('option');
                        option.value = emp.id;
                        option.textContent = emp.name;
                        option.dataset.position = emp.position;
                        option.dataset.salary = emp.salary;
                        empSelect.appendChild(option);
                    });
                    
                    empSelect.disabled = false;
                    employeeGroup.style.opacity = '1';
                } else {
                    empSelect.innerHTML = '<option value="">No employees found</option>';
                }
            })
            .catch(error => {
                console.error('Error fetching employees:', error);
                empSelect.innerHTML = '<option value="">Error loading employees</option>';
            });
    }

    // Handle department selection
    deptSelect.addEventListener('change', function() {
        const departmentId = this.value;
        updateEmployeeDropdown(departmentId);
        employeeDetails.style.display = 'none';
    });

    // Handle employee selection
    empSelect.addEventListener('change', function() {
        const selected = this.options[this.selectedIndex];
        
        if (selected && selected.value) {
            positionInput.value = selected.dataset.position || '';
            salaryInput.value = selected.dataset.salary || '';
            employeeDetails.style.display = 'grid';
        } else {
            employeeDetails.style.display = 'none';
            positionInput.value = '';
            salaryInput.value = '';
        }
    });

    // Initial load if department is pre-selected
    if (deptSelect.value) {
        updateEmployeeDropdown(deptSelect.value);
    }
});

// Function to update employee select based on department
function updateEmployeeSelect(deptId) {
    const empSelect = document.getElementById('emp_select');
    const employeeGroup = document.getElementById('employee_group');
    const employeeDetails = document.getElementById('employee_details');
    
    // Reset the employee select
    empSelect.innerHTML = '<option value="">Select Employee</option>';
    empSelect.disabled = true;
    employeeGroup.style.opacity = '0.5';
    employeeDetails.style.display = 'none';
    
    if (!deptId) {
        return;
    }
    
    const employees = employeesByDept[deptId] || [];
    console.log(`Found ${employees.length} employees for department ${deptId}`);
    
    if (employees.length > 0) {
        employees.forEach(emp => {
            const option = document.createElement('option');
            option.value = emp.id;
            option.textContent = emp.name;
            option.dataset.position = emp.position;
            option.dataset.salary = emp.salary;
            empSelect.appendChild(option);
        });
        
        empSelect.disabled = false;
        employeeGroup.style.opacity = '1';
    } else {
        const option = document.createElement('option');
        option.value = '';
        option.textContent = 'No employees in this department';
        empSelect.appendChild(option);
    }
}          // When page loads
          document.addEventListener('DOMContentLoaded', function() {
              const deptSelect = document.getElementById('dept_select');
              const empSelect = document.getElementById('emp_select');
              
              // When department is selected
              deptSelect.addEventListener('change', function() {
                  const deptId = this.value;
                  
                  // Clear employee select
                  empSelect.innerHTML = '<option value="">Select Employee</option>';
                  empSelect.disabled = true;
                  
                  if (!deptId) return;
                  
                  // Get employees for selected department
                  const employees = employeesByDept[deptId] || [];
                  
                  if (employees.length > 0) {
                      // Add employee options
                      employees.forEach(function(emp) {
                          const option = new Option(emp.name, emp.id);
                          option.dataset.position = emp.position;
                          option.dataset.salary = emp.salary;
                          empSelect.add(option);
                      });
                      empSelect.disabled = false;
                  }
              });
              
              // When employee is selected
              empSelect.addEventListener('change', function() {
                  const selected = this.options[this.selectedIndex];
                  const details = document.getElementById('employee_details');
                  const position = document.getElementById('emp_position');
                  const salary = document.getElementById('basic_pay');
                  
                  if (selected && selected.value) {
                      position.value = selected.dataset.position || '';
                      salary.value = selected.dataset.salary || '';
                      details.style.display = 'block';
                  } else {
                      details.style.display = 'none';
                  }
              });
          });
          document.addEventListener('DOMContentLoaded', function() {
              const employeeGroup = document.getElementById('employee_group');
              const empSelect = document.getElementById('emp_select');

              // Add transition class for smooth opacity changes
              employeeGroup.style.transition = 'opacity 0.3s ease';
              
              // Function to enable/disable employee select
              function toggleEmployeeSelect(enabled) {
                  empSelect.disabled = !enabled;
                  employeeGroup.style.opacity = enabled ? '1' : '0.5';
              }

              // Initialize the state
              toggleEmployeeSelect(false);

              // Handle department changes
              document.getElementById('dept_select').addEventListener('change', function() {
                  toggleEmployeeSelect(this.value !== '');
              });
          });
          </script>

          <!-- Employee Details Section -->
          <div id="employee_details" style="display: none;" class="details-row">
            <div class="form-row">
              <div class="form-group">
                <label>
                  <i class="fas fa-briefcase"></i> Position
                </label>
                <input type="text" id="emp_position" readonly>
                <small class="input-help">Employee's current position</small>
              </div>
              <div class="form-group">
                <label>
                  <i class="fas fa-money-bill"></i> Monthly Base Salary
                </label>
                <input type="number" step="0.01" name="basic_pay" id="basic_pay" readonly>
                <small class="input-help">Base monthly salary from position</small>
              </div>
            </div>

          <style>
          /* Selection containers alignment */
          .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
            margin-bottom: 1.5rem;
          }

          .form-group {
            display: flex;
            flex-direction: column;
            min-height: 90px;
          }

          .form-group select {
            width: 100%;
            height: 45px;
            padding: 0 1rem;
            border: 1px solid #ced4da;
            border-radius: 0.375rem;
            font-size: 0.9rem;
            transition: all 0.2s;
            background-color: white;
          }

          .form-group label {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 0.5rem;
            color: #2e7d32;
            font-weight: 500;
            height: 32px;
          }

          .form-group label i {
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #e8f5e9;
            border-radius: 8px;
            font-size: 0.9rem;
            transition: all 0.2s;
          }

          .form-group:hover label i {
            background: #2e7d32;
            color: white;
            transform: scale(1.05);
          }

          .form-group select:hover:not(:disabled) {
            border-color: #2e7d32;
          }

          .form-group select:focus {
            border-color: #2e7d32;
            box-shadow: 0 0 0 0.2rem rgba(46,125,50,0.25);
            outline: none;
          }

          .form-group select:disabled {
            background-color: #f8f9fa;
            cursor: not-allowed;
            opacity: 0.75;
          }

          .form-group select:not(:disabled) {
            background-color: #ffffff;
            cursor: pointer;
            border-color: #2e7d32;
            animation: enableSelect 0.3s ease;
          }

          @keyframes enableSelect {
            from { opacity: 0.75; transform: translateY(-2px); }
            to { opacity: 1; transform: translateY(0); }
          }

          .input-help {
            font-size: 0.8rem;
            color: #6c757d;
            margin-top: 0.25rem;
            line-height: 1.2;
          }

          /* Details row styling */
          .details-row {
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px dashed #dee2e6;
            animation: fadeIn 0.3s ease;
          }

          .details-row input[readonly] {
            background-color: #f8f9fa;
            border: 1px solid #e9ecef;
            color: #495057;
            cursor: not-allowed;
          }

          @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
          }

#employee_group {
  opacity: 0.5;
  transition: all 0.3s ease;
}

#employee_group.active {
  opacity: 1;
}

<script>
document.addEventListener('DOMContentLoaded', function() {
    const deptSelect = document.getElementById('dept_select');
    const empSelect = document.getElementById('emp_select');
    const employeeGroup = document.getElementById('employee_group');
    const employeeDetails = document.getElementById('employee_details');
    const positionInput = document.getElementById('emp_position');
    const salaryInput = document.getElementById('basic_pay');

    // Function to fetch employees for a department
    function fetchEmployees(departmentId) {
        if (!departmentId) {
            empSelect.innerHTML = '<option value="">Select Employee</option>';
            empSelect.disabled = true;
            employeeGroup.style.opacity = '0.5';
            return;
        }

        // Show loading state
        empSelect.innerHTML = '<option value="">Loading...</option>';
        empSelect.disabled = true;

        // Fetch employees using AJAX
        fetch(`get_dept_pos.php?department_id=${departmentId}`)
            .then(response => response.json())
            .then(employees => {
                empSelect.innerHTML = '<option value="">Select Employee</option>';
                
                if (employees.length > 0) {
                    employees.forEach(emp => {
                        const option = document.createElement('option');
                        option.value = emp.id;
                        option.textContent = emp.emp_name;
                        option.dataset.position = emp.position_name;
                        option.dataset.salary = emp.base_salary;
                        empSelect.appendChild(option);
                    });
                    empSelect.disabled = false;
                    employeeGroup.style.opacity = '1';
                } else {
                    empSelect.innerHTML = '<option value="">No employees found</option>';
                }
                
                console.log('Loaded employees:', employees);
            })
            .catch(error => {
                console.error('Error fetching employees:', error);
                empSelect.innerHTML = '<option value="">Error loading employees</option>';
            });
    }

    // Department change handler
    deptSelect.addEventListener('change', function() {
        const departmentId = this.value;
        employeeDetails.style.display = 'none';
        fetchEmployees(departmentId);
    });

    // Employee change handler
    empSelect.addEventListener('change', function() {
        const selected = this.options[this.selectedIndex];
        
        if (selected && selected.value) {
            positionInput.value = selected.dataset.position || '';
            salaryInput.value = selected.dataset.salary || '';
            employeeDetails.style.display = 'grid';
            
            // Update calculations if the function exists
            if (typeof calculateDeductionsAndNetPay === 'function') {
                calculateDeductionsAndNetPay();
            }
        } else {
            employeeDetails.style.display = 'none';
            positionInput.value = '';
            salaryInput.value = '';
        }
    });

    // Initialize if department is pre-selected
    if (deptSelect.value) {
        fetchEmployees(deptSelect.value);
    }
});</script>          .form-row {
            display: flex;
            gap: 1.5rem;
            margin-bottom: 1rem;
          }

          .form-group {
            flex: 1;
          }

          .form-group select {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #ced4da;
            border-radius: 0.375rem;
            font-size: 0.9rem;
            transition: all 0.2s;
          }

          .form-group select:disabled {
            background-color: #e9ecef;
            cursor: not-allowed;
          }

          .form-group label {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 0.5rem;
            color: #2e7d32;
            font-weight: 500;
          }

          .form-group label i {
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #e8f5e9;
            border-radius: 6px;
            font-size: 0.8rem;
            transition: all 0.2s;
          }

          .form-group:hover label i {
            background: #2e7d32;
            color: white;
          }

          .input-help {
            font-size: 0.8rem;
            color: #6c757d;
            margin-top: 0.25rem;
          }
          </style>

          <script>
          document.addEventListener('DOMContentLoaded', function() {
              // Get DOM elements
              const deptSelect = document.getElementById('dept_select');
              const empSelect = document.getElementById('emp_select');
              const employeeGroup = document.getElementById('employee_group');
              const employeeDetails = document.getElementById('employee_details');
              const empPosition = document.getElementById('emp_position');
              const basicPay = document.getElementById('basic_pay');
              
              // Get employees data
              const employeesByDept = <?= json_encode($employeesByDept, JSON_PRETTY_PRINT) ?>;
              
              // Debug log the data
              console.log('Loaded employees by department:', employeesByDept);
              
              // Validate elements
              if (!deptSelect) console.error('Department select not found!');
              if (!empSelect) console.error('Employee select not found!');
              if (!employeeGroup) console.error('Employee group not found!');
              if (!employeeDetails) console.error('Employee details not found!');
              if (!empPosition) console.error('Employee position input not found!');
              if (!basicPay) console.error('Basic pay input not found!');
              
              // Debug the initial state
              console.group('Initial State');
              console.log('Department Select Options:', Array.from(deptSelect.options).map(opt => ({
                  value: opt.value,
                  text: opt.text
              })));
              console.log('Employees By Department:', employeesByDept);
              console.log('Department IDs:', Object.keys(employeesByDept));
              
              // Log each department's employees
              Object.entries(employeesByDept).forEach(([deptId, employees]) => {
                  console.log(`Department ${deptId} has ${employees.length} employees:`, 
                      employees.map(e => `${e.name} (${e.position})`));
              });
              console.groupEnd();

              // Remove any existing event listeners (if page reloaded)
              deptSelect.removeEventListener('change', handleDepartmentChange);
              empSelect.removeEventListener('change', handleEmployeeChange);

              // Department change handler
              function handleDepartmentChange(event) {
                  const selectedDeptId = this.value;
                  
                  console.group('Department Change Event');
                  console.log('Selected Department ID:', selectedDeptId);
                  
                  // Reset the employee section
                  empSelect.innerHTML = '<option value="">Select employee</option>';
                  employeeDetails.style.display = 'none';
                  basicPay.value = '';
                  empPosition.value = '';
                  
                  // Handle no department selected
                  if (!selectedDeptId) {
                      empSelect.disabled = true;
                      employeeGroup.classList.remove('active');
                      employeeGroup.style.opacity = '0.5';
                      console.log('No department selected - disabled employee selection');
                      console.groupEnd();
                      return;
                  }
                  
                  // Get employees for this department
                  const employees = employeesByDept[selectedDeptId] || [];
                  console.log(`Found ${employees.length} employees for department ${selectedDeptId}:`, employees);
                  
                  // Enable and show employee selection
                  empSelect.disabled = false;
                  employeeGroup.classList.add('active');
                  employeeGroup.style.opacity = '1';
                  
                  // Add employees to dropdown
                  if (employees.length > 0) {
                      employees.forEach(emp => {
                          const option = document.createElement('option');
                          option.value = emp.id;
                          option.textContent = emp.name;
                          option.dataset.position = emp.position;
                          option.dataset.salary = emp.salary;
                          empSelect.appendChild(option);
                          
                          console.log('Added employee option:', {
                              id: emp.id,
                              name: emp.name,
                              position: emp.position,
                              salary: emp.salary
                          });
                      });
                      
                      // Update the UI
                      empSelect.style.opacity = '1';
                      empSelect.focus();
                  } else {
                      const option = document.createElement('option');
                      option.value = '';
                      option.textContent = 'No employees in this department';
                      empSelect.appendChild(option);
                      empSelect.disabled = true;
                  }
                  
                  console.log('Final employee select state:', {
                      disabled: empSelect.disabled,
                      optionCount: empSelect.options.length,
                      isVisible: empSelect.offsetParent !== null
                  });
                  console.groupEnd();
              }
              }

              // Employee change handler
              function handleEmployeeChange() {
                  const selectedOption = this.options[this.selectedIndex];
                  
                  console.group('Employee Change');
                  console.log('Selected Employee:', selectedOption ? {
                      value: selectedOption.value,
                      text: selectedOption.text,
                      position: selectedOption.dataset.position,
                      salary: selectedOption.dataset.salary
                  } : 'none');
                  
                  if (selectedOption && selectedOption.value) {
                      // Update employee details
                      empPosition.value = selectedOption.dataset.position || '';
                      basicPay.value = selectedOption.dataset.salary || '0';
                      
                      // Show employee details with animation
                      employeeDetails.style.display = 'grid';
                      employeeDetails.style.opacity = '0';
                      setTimeout(() => {
                          employeeDetails.style.opacity = '1';
                      }, 10);
                      
                      // Calculate salary if the function exists
                      if (typeof calculateDeductionsAndNetPay === 'function') {
                          calculateDeductionsAndNetPay();
                      }
                  } else {
                      // Hide employee details
                      employeeDetails.style.display = 'none';
                      basicPay.value = '0';
                      empPosition.value = '';
                  }
                  console.groupEnd();
              }

              // Add event listeners
              deptSelect.addEventListener('change', handleDepartmentChange);
              empSelect.addEventListener('change', handleEmployeeChange);

              // Initial setup if department is preselected (edit mode)
              if (deptSelect.value) {
                  handleDepartmentChange.call(deptSelect);
              }
              });

              // Handle employee selection to update position and salary
              empSelect.addEventListener('change', function() {
                  const selectedOption = this.options[this.selectedIndex];
                  const positionDisplay = document.getElementById('emp_position');
                  const basicPayInput = document.getElementById('basic_pay');
                  
                  if (selectedOption && selectedOption.value) {
                      positionDisplay.value = selectedOption.dataset.position;
                      basicPayInput.value = selectedOption.dataset.salary;
                      document.getElementById('employee_details').style.display = 'grid';
                      // Trigger salary calculations
                      calculateDeductionsAndNetPay();
                  } else {
                      document.getElementById('employee_details').style.display = 'none';
                      basicPayInput.value = '0';
                  }
              });

              // If department is preselected (edit mode)
              if (deptSelect.value) {
                  deptSelect.dispatchEvent(new Event('change'));
              }
          });
          </script>

          <style>
            .selection-container {
              display: flex;
              gap: 1.5rem;
              margin-bottom: 1rem;
            }

            .selection-box {
              flex: 1;
              display: flex;
              align-items: flex-start;
              gap: 1rem;
              min-width: 0;
            }

            .selection-box .icon-wrapper {
              flex-shrink: 0;
              width: 40px;
              height: 40px;
              display: flex;
              align-items: center;
              justify-content: center;
            }

            .selection-box:hover .icon-wrapper {
              background: #2e7d32;
            }

            .selection-box:hover .icon-wrapper i {
              color: white;
            }

            .selection-box .icon-wrapper i {
              font-size: 1.1rem;
              color: #2e7d32;
              transition: all 0.2s ease;
            }

            .selection-content {
              flex: 1;
              min-width: 0;
            }

            .selection-content label {
              display: block;
              font-size: 0.85rem;
              font-weight: 500;
              color: #2e7d32;
              margin-bottom: 0.35rem;
            }

            .selection-content select {
              width: 100%;
              padding: 0.5rem;
              border: 1px solid #ced4da;
              border-radius: 0.375rem;
              font-size: 0.9rem;
              transition: all 0.2s;
            }

            .selection-content select:hover {
              border-color: #2e7d32;
            }

            .selection-content select:focus {
              border-color: #2e7d32;
              box-shadow: 0 0 0 0.2rem rgba(46,125,50,0.25);
              outline: none;
            }
          </style>

          <!-- Employee Details (Position and ID) -->
          <div class="form-row" id="employee_details" style="display: none;">
            <div class="form-group">
              <label>
                <div class="icon-wrapper">
                  <i class="fas fa-briefcase"></i>
                </div>
                Position
              </label>
              <input type="text" id="emp_position" readonly>
            </div>
            <div class="form-group">
              <label>
                <div class="icon-wrapper">
                  <i class="fas fa-hashtag"></i>
                </div>
                Employee ID
              </label>
              <input type="text" id="emp_id_display" readonly>
            </div>
          </div>
        </div>

        <style>
        .icon-wrapper {
          width: 32px;
          height: 32px;
          background: #e8f5e9;
          border-radius: 8px;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          margin-right: 8px;
          transition: all 0.2s ease;
        }

        .icon-wrapper i {
          color: #2e7d32;
          font-size: 1rem;
        }

        .form-group:hover .icon-wrapper {
          background: #2e7d32;
        }

        .form-group:hover .icon-wrapper i {
          color: white;
        }

        .input-with-icon {
          position: relative;
        }

        .input-with-icon select {
          width: 100%;
          padding-right: 40px;
        }

        #employee_details {
          margin-top: 1rem;
          padding-top: 1rem;
          border-top: 1px dashed #e0e0e0;
          animation: fadeIn 0.3s ease;
        }

        @keyframes fadeIn {
          from { opacity: 0; transform: translateY(-10px); }
          to { opacity: 1; transform: translateY(0); }
        }
        </style>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const empSelect = document.getElementById('emp_select');
            const empDetails = document.getElementById('employee_details');
            const empPosition = document.getElementById('emp_position');
            const empIdDisplay = document.getElementById('emp_id_display');

            empSelect.addEventListener('change', function() {
                const selectedOption = this.options[this.selectedIndex];
                if (selectedOption && selectedOption.value) {
                    empPosition.value = selectedOption.getAttribute('data-position');
                    empIdDisplay.value = selectedOption.value;
                    empDetails.style.display = 'grid';
                } else {
                    empDetails.style.display = 'none';
                }
            });

            // Show details if employee is already selected (edit mode)
            if (empSelect.value) {
                empSelect.dispatchEvent(new Event('change'));
            }
        });
        </script>

          <!-- Work Period Section -->
        <div class="section-card">
          <h3 class="section-title"><i class="fas fa-calendar-alt"></i> Work Period Details</h3>
          <div class="form-row">
            <!-- Pay Period -->
            <div class="form-group">
              <label for="pay_date">
                <i class="fas fa-calendar"></i> Pay Period Start
              </label>
              <input type="date" id="pay_date" name="pay_date" 
                     value="<?= htmlspecialchars($edit['pay_date'] ?? date('Y-m-d')) ?>" required>
            </div>

            <!-- Total Work Days -->
            <div class="form-group">
              <label for="work_days">
                <i class="fas fa-calendar-check"></i> Working Days
              </label>
              <input type="text" id="work_days" name="work_days" readonly
                     value="0.00"
                     style="background-color: #f8f9fa;"
                     title="Automatically calculated from work hours">
              <small class="input-help">Auto-calculated: 8h = 1 day, 4h = 0.5 day, 2h = 0.25 day, 1h = 0.125 day</small>
            </div>
          </div>

          <div class="form-row">
            <!-- Work Hours -->
            <div class="form-group">
              <label for="work_hours">
                <i class="fas fa-clock"></i> Total Hours of Work
              </label>
              <input type="number" id="work_hours" name="work_hours" step="1" min="0" max="744"
                     value="<?= htmlspecialchars($edit['work_hours'] ?? '0') ?>" required
                     onchange="calculateWorkingDays(this.value)"
                     oninput="calculateWorkingDays(this.value)"
                     title="Enter total hours worked">
              <small class="input-help">Enter total hours worked (8 hours = 1 working day)</small>
            </div>

            <script>
            function calculateWorkingDays(hours) {
                const workDaysInput = document.getElementById('work_days');
                if (workDaysInput) {
                    const hoursNum = parseFloat(hours) || 0;
                    const days = hoursNum / 8;
                    workDaysInput.value = days.toFixed(2);
                }
            }
            
            // Calculate initial value
            document.addEventListener('DOMContentLoaded', function() {
                const workHours = document.getElementById('work_hours');
                if (workHours) {
                    calculateWorkingDays(workHours.value);
                }
            });
            </script>            <!-- Overtime Hours -->
            <div class="form-group">
              <label for="overtime_hours">
                <i class="fas fa-business-time"></i> Overtime Hours
              </label>
              <input type="number" id="overtime_hours" name="overtime_hours" step="0.5" min="0" 
                     value="<?= htmlspecialchars($edit['overtime_hours'] ?? '0') ?>"
                     onchange="handleOvertimeChange()"
                     oninput="handleOvertimeChange()"
                     title="Cannot input overtime when there are late minutes or absences">
              <small class="input-help">Additional hours (disabled if late/absent)</small>
            </div>

            <script>
            function handleOvertimeChange() {
                const overtimeHours = parseFloat(document.getElementById('overtime_hours').value) || 0;
                const lateMinutesInput = document.getElementById('late_minutes');
                const absentHoursInput = document.getElementById('absent_hours');

                // If there's overtime, disable and clear tardiness inputs
                if (overtimeHours > 0) {
                    lateMinutesInput.value = '0';
                    absentHoursInput.value = '0';
                    lateMinutesInput.disabled = true;
                    absentHoursInput.disabled = true;
                } else {
                    lateMinutesInput.disabled = false;
                    absentHoursInput.disabled = false;
                }
            }

            // Initialize on page load
            document.addEventListener('DOMContentLoaded', function() {
                handleOvertimeChange();
            });
            </script>
          </div>
        </div>

          <!-- Attendance Section -->
        <div class="section-card">
          <h3 class="section-title"><i class="fas fa-user-clock"></i> Tardiness</h3>
          <div class="form-row">
            <!-- Late Minutes -->
            <div class="form-group">
              <label for="late_minutes">
                <i class="fas fa-hourglass-half"></i> Late Minutes
              </label>
              <input type="number" id="late_minutes" name="late_minutes" min="0" 
                     value="<?= htmlspecialchars($edit['late_minutes'] ?? '0') ?>"
                     onchange="handleTardinessChange()"
                     oninput="handleTardinessChange()"
                     title="Cannot input late minutes when overtime is recorded">
              <small class="input-help">Total minutes of tardiness (disabled if overtime exists)</small>
            </div>

            <!-- Absent Hours -->
            <div class="form-group">
              <label for="absent_hours">
                <i class="fas fa-user-clock"></i> Absent Hours
              </label>
              <input type="number" id="absent_hours" name="absent_hours" step="0.5" min="0" 
                     value="<?= htmlspecialchars($edit['absent_hours'] ?? '0') ?>"
                     onchange="handleTardinessChange()"
                     oninput="handleTardinessChange()"
                     title="Cannot input absent hours when overtime is recorded">
              <small class="input-help">Total hours of absence (disabled if overtime exists)</small>
            </div>
          </div>

          <script>
          function handleTardinessChange() {
              const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
              const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;
              const overtimeInput = document.getElementById('overtime_hours');

              // If there's any tardiness, disable overtime
              if (lateMinutes > 0 || absentHours > 0) {
                  overtimeInput.value = '0';
                  overtimeInput.disabled = true;
              } else {
                  overtimeInput.disabled = false;
              }
          }
          
          // Initialize on page load
          document.addEventListener('DOMContentLoaded', function() {
              handleTardinessChange();
          });
          </script>
        </div>

        <!-- Deductions Box Section -->
        <div class="section-card">
          <h3 class="section-title"><i class="fas fa-calculator"></i> Total Deductions</h3>
          <div class="deductions-grid">
            <div class="deduction-box">
              <div class="deduction-label">
                <i class="fas fa-file-invoice-dollar"></i>
                <span>SSS (4.5%)</span>
              </div>
              <input type="text" id="sss_deduction" readonly>
            </div>
            <div class="deduction-box">
              <div class="deduction-label">
                <i class="fas fa-hospital"></i>
                <span>PhilHealth (3%)</span>
              </div>
              <input type="text" id="philhealth_deduction" readonly>
            </div>
            <div class="deduction-box">
              <div class="deduction-label">
                <i class="fas fa-home"></i>
                <span>Pag-IBIG</span>
              </div>
              <input type="text" id="pagibig_deduction" readonly value="₱100.00">
            </div>
            <div class="deduction-box">
              <div class="deduction-label">
                <i class="fas fa-receipt"></i>
                <span>Tax</span>
                <div class="tax-controls">
                  <label class="switch" title="Toggle tax status">
                    <input type="checkbox" id="tax_status" name="tax_status" checked>
                    <span class="slider round"></span>
                  </label>
                  <input type="number" id="tax_rate" name="tax_rate" value="10" min="0" max="100" step="0.1" class="tax-rate-input" title="Tax rate percentage">
                  <span class="tax-rate-symbol">%</span>
                </div>
              </div>
              <input type="text" id="tax_deduction" readonly>
            </div>
            <div class="deduction-box">
              <div class="deduction-label">
                <i class="fas fa-user-clock"></i>
                <span>Absent Deduction</span>
              </div>
              <input type="text" id="absent_deduction_total" readonly>
            </div>
          </div>
          <div class="total-deductions">
            <span>Total Deductions:</span>
            <input type="text" id="total_deductions" readonly>
          </div>
        </div>

        <!-- Salary Computation -->
        <div class="section-card">
          <h3 class="section-title"><i class="fas fa-money-bill-wave"></i> Salary Computation</h3>
          
          <!-- Gross Pay Calculation with Detailed Breakdown -->
          <div class="form-row">
            <div class="form-group">
              <label for="gross_pay">
                <i class="fas fa-money-bill"></i> Gross Pay
              </label>
              <input type="number" step="0.01" id="gross_pay" readonly>
              <div class="pay-breakdown">
                <div class="breakdown-item">
                  <span>Regular Hours: </span>
                  <span id="regular_hours_text">0 hrs × ₱0.00</span>
                </div>
                <div class="breakdown-item">
                  <span>Overtime Hours: </span>
                  <span id="overtime_hours_text">0 hrs × ₱0.00</span>
                </div>
              </div>
              <small class="input-help">Total of regular work hours + overtime pay</small>
            </div>

            <script>
            function calculateGrossPay() {
                // Get input elements
                const basicPay = parseFloat(document.getElementById('basic_pay').value) || 0;
                const workHours = parseFloat(document.getElementById('work_hours').value) || 0;
                const overtimeHours = parseFloat(document.getElementById('overtime_hours').value) || 0;
                
                // Calculate rates
                const STANDARD_MONTHLY_HOURS = 176; // 22 days * 8 hours
                const hourlyRate = basicPay / STANDARD_MONTHLY_HOURS;
                const overtimeRate = hourlyRate * 1.25; // 25% overtime premium
                
                // Calculate regular pay
                const regularPay = workHours * hourlyRate;
                
                // Calculate overtime pay
                const overtimePay = overtimeHours * overtimeRate;
                
                // Calculate total gross pay
                const grossPay = regularPay + overtimePay;
                
                // Update displays
                document.getElementById('gross_pay').value = grossPay.toFixed(2);
                document.getElementById('regular_hours_text').textContent = 
                    `${workHours} hrs × ₱${hourlyRate.toFixed(2)} = ₱${regularPay.toFixed(2)}`;
                document.getElementById('overtime_hours_text').textContent = 
                    overtimeHours > 0 
                        ? `${overtimeHours} hrs × ₱${overtimeRate.toFixed(2)} = ₱${overtimePay.toFixed(2)}`
                        : 'No overtime';

                // Return gross pay for other calculations
                return grossPay;
            }

            // Add event listeners to trigger calculation
            document.addEventListener('DOMContentLoaded', function() {
                const inputs = ['work_hours', 'overtime_hours', 'basic_pay'];
                inputs.forEach(id => {
                    const input = document.getElementById(id);
                    if (input) {
                        input.addEventListener('input', calculateGrossPay);
                        input.addEventListener('change', calculateGrossPay);
                    }
                });
                
                // Initial calculation
                calculateGrossPay();
            });
            </script>
            <div class="form-group">
              <label for="net_pay">
                <i class="fas fa-money-bill-wave"></i> Net Pay
              </label>
              <input type="number" step="0.01" id="net_pay" name="net_pay" readonly>
              <small class="input-help">Final take-home pay after all deductions</small>
            </div>
          </div>



          <script>
          function calculateDeductionsAndNetPay() {
              // Get all input values
              const grossPay = calculateGrossPay();
              const basicPay = parseFloat(document.getElementById('basic_pay').value) || 0;
              const workHours = parseFloat(document.getElementById('work_hours').value) || 0;
              const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
              const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;
              
              // Calculate hourly rate based on standard monthly hours (22 days * 8 hours)
              const STANDARD_MONTHLY_HOURS = 176;
              const hourlyRate = basicPay / STANDARD_MONTHLY_HOURS;
              const minuteRate = hourlyRate / 60;
              
              // Calculate government mandated deductions
              const tax = grossPay * 0.10;          // 10% tax
              const sss = grossPay * 0.045;         // 4.5% SSS
              const philHealth = grossPay * 0.03;   // 3% PhilHealth
              const pagibig = 100;                  // Fixed ₱100
              
              // Calculate attendance-related deductions
              const lateDeduction = (lateMinutes * minuteRate); // Convert minutes to monetary value
              const absentDeduction = (absentHours * hourlyRate); // Convert hours to monetary value
              const totalAttendanceDeduction = lateDeduction + absentDeduction;
              
              // Log attendance calculations for debugging
              console.log('Attendance Deductions:', {
                  lateMinutes,
                  absentHours,
                  hourlyRate: hourlyRate.toFixed(2),
                  minuteRate: minuteRate.toFixed(2),
                  lateDeduction: lateDeduction.toFixed(2),
                  absentDeduction: absentDeduction.toFixed(2),
                  totalAttendanceDeduction: totalAttendanceDeduction.toFixed(2)
              });
              
              // Update absent deduction box with detailed breakdown on hover
              const absentDeductionElement = document.getElementById('absent_deduction_total');
              absentDeductionElement.value = '₱' + totalAttendanceDeduction.toFixed(2);
              absentDeductionElement.title = `Late Minutes (${lateMinutes} mins × ₱${minuteRate.toFixed(2)}/min) = ₱${lateDeduction.toFixed(2)}\nAbsent Hours (${absentHours} hrs × ₱${hourlyRate.toFixed(2)}/hr) = ₱${absentDeduction.toFixed(2)}`;
              
              // Calculate total deductions
              const mandatoryDeductions = tax + sss + philHealth + pagibig;
              const totalDeductions = mandatoryDeductions + totalAttendanceDeduction;
              
              // Calculate net pay
              const netPay = grossPay - totalDeductions;
              
              // Update deduction box displays with proper formatting and hover details
              const sssElement = document.getElementById('sss_deduction');
              sssElement.value = '₱' + sss.toFixed(2);
              sssElement.title = `4.5% of Gross Pay (₱${grossPay.toFixed(2)})`;
              
              const philhealthElement = document.getElementById('philhealth_deduction');
              philhealthElement.value = '₱' + philHealth.toFixed(2);
              philhealthElement.title = `3% of Gross Pay (₱${grossPay.toFixed(2)})`;
              
              const pagibigElement = document.getElementById('pagibig_deduction');
              pagibigElement.value = '₱' + pagibig.toFixed(2);
              pagibigElement.title = 'Fixed Pag-IBIG contribution';
              
              const taxElement = document.getElementById('tax_deduction');
              taxElement.value = '₱' + tax.toFixed(2);
              taxElement.title = `10% of Gross Pay (₱${grossPay.toFixed(2)})`;
              
              // Total deductions box with complete breakdown on hover
              const totalDeductionsElement = document.getElementById('total_deductions');
              totalDeductionsElement.value = '₱' + totalDeductions.toFixed(2);
              totalDeductionsElement.title = 
                  `SSS: ₱${sss.toFixed(2)}\n` +
                  `PhilHealth: ₱${philHealth.toFixed(2)}\n` +
                  `Pag-IBIG: ₱${pagibig.toFixed(2)}\n` +
                  `Tax: ₱${tax.toFixed(2)}\n` +
                  `Late Deduction: ₱${lateDeduction.toFixed(2)}\n` +
                  `Absent Deduction: ₱${absentDeduction.toFixed(2)}`;
              
              document.getElementById('net_pay').value = netPay.toFixed(2);
              
              // Comprehensive debugging log
              console.log('Payroll Calculation Details:', {
                  input: {
                      basicPay: basicPay.toFixed(2),
                      workHours,
                      lateMinutes,
                      absentHours,
                      grossPay: grossPay.toFixed(2)
                  },
                  rates: {
                      hourlyRate: hourlyRate.toFixed(2),
                      minuteRate: minuteRate.toFixed(2)
                  },
                  deductions: {
                      government: {
                          sss: sss.toFixed(2),
                          philHealth: philHealth.toFixed(2),
                          pagibig: pagibig.toFixed(2),
                          tax: tax.toFixed(2),
                          total: mandatoryDeductions.toFixed(2)
                      },
                      attendance: {
                          late: lateDeduction.toFixed(2),
                          absent: absentDeduction.toFixed(2),
                          total: totalAttendanceDeduction.toFixed(2)
                      },
                      total: totalDeductions.toFixed(2)
                  },
                  final: {
                      grossPay: grossPay.toFixed(2),
                      totalDeductions: totalDeductions.toFixed(2),
                      netPay: netPay.toFixed(2)
                  }
              });
          }

          // Add event listeners to trigger calculations
          document.addEventListener('DOMContentLoaded', function() {
              const inputs = ['work_hours', 'overtime_hours', 'basic_pay'];
              inputs.forEach(id => {
                  const input = document.getElementById(id);
                  if (input) {
                      input.addEventListener('input', calculateDeductionsAndNetPay);
                      input.addEventListener('change', calculateDeductionsAndNetPay);
                  }
              });
              
              // Initial calculation
              calculateDeductionsAndNetPay();
          });
          </script>


        </div>
        
          <!-- Summary and Action Buttons -->
        <div class="action-section">
          <!-- Payroll Summary -->
          <div class="computation-preview" id="summaryBox" style="display: none;">
            <div class="summary-row">
              <span>Gross Pay:</span>
              <strong id="summary_gross">₱0.00</strong>
            </div>
            <div class="summary-row">
              <span>Total Deductions:</span>
              <strong id="summary_deductions">₱0.00</strong>
            </div>
            <div class="summary-row total">
              <span>Net Pay:</span>
              <strong id="summary_net">₱0.00</strong>
            </div>
          </div>

          <!-- Action Buttons -->
          <div class="button-group">
            <div class="action-buttons">
              <button type="button" class="btn primary" id="submitBtn" onclick="submitPayroll()">
                <i class="fas fa-paper-plane"></i> Submit Payroll
              </button>
              <button type="button" class="btn" id="viewRecordsBtn">
                <i class="fas fa-history"></i> View Records
              </button>
            </div>
          </div>

          <script>
          function submitPayroll() {
              // Get all the form values
              const formData = {
                  emp_id: document.getElementById('emp_select').value,
                  pay_date: document.getElementById('pay_date').value,
                  basic_pay: document.getElementById('basic_pay').value,
                  work_hours: document.getElementById('work_hours').value,
                  overtime_hours: document.getElementById('overtime_hours').value,
                  late_minutes: document.getElementById('late_minutes').value,
                  absent_hours: document.getElementById('absent_hours').value,
                  gross_pay: document.getElementById('gross_pay').value,
                  total_deductions: document.getElementById('total_deductions').value,
                  net_pay: document.getElementById('net_pay').value
              };

              // Validate required fields
              if (!formData.emp_id || !formData.pay_date || !formData.work_hours) {
                  alert('Please fill in all required fields');
                  return;
              }

              // Submit the form
              fetch('save_payroll.php', {
                  method: 'POST',
                  headers: {
                      'Content-Type': 'application/json',
                  },
                  body: JSON.stringify(formData)
              })
              .then(response => response.json())
              .then(data => {
                  if (data.success) {
                      alert('Payroll submitted successfully!');
                      window.location.href = 'reports.php';
                  } else {
                      alert('Error: ' + data.message);
                  }
              })
              .catch(error => {
                  console.error('Error:', error);
                  alert('Error submitting payroll');
              });
          }
          </script>
          </div>
        </div>

        <script>
            // Store employees data for filtering
            const employeesByDept = <?= json_encode($employeesByDept) ?>;

            // Wait for the document to be ready
            document.addEventListener('DOMContentLoaded', function() {
                // Get the input elements
                const workHoursInput = document.getElementById('work_hours');
                const workDaysInput = document.getElementById('work_days');

                // Simple function to calculate and update working days
                function calculateDays() {
                    // Get hours value and convert to number
                    let hours = workHoursInput.value;
                    hours = parseFloat(hours) || 0;
                    
                    // Calculate days (8 hours = 1 day)
                    let days = hours / 8;
                    
                    // Update the working days input with 2 decimal places
                    workDaysInput.value = days.toFixed(2);
                }

                // Add the event listener to work hours input
                if (workHoursInput) {
                    workHoursInput.addEventListener('input', calculateDays);
                    
                    // Calculate initial value if exists
                    calculateDays();
                } else {
                    console.error('Work hours input not found!');
                }
            });

            // Calculation functions and event handlers
            document.addEventListener('DOMContentLoaded', function() {
                // Main input elements
                const basicPayInput = document.getElementById('basic_pay');
                const workHoursInput = document.getElementById('work_hours');
                const workDaysInput = document.getElementById('work_days');
                const dailyRateInput = document.getElementById('daily_rate');
                const hourlyRateInput = document.getElementById('hourly_rate');
                const overtimeInput = document.getElementById('overtime_hours');
                const lateInput = document.getElementById('late_minutes');
                const absentInput = document.getElementById('absent_hours');

                // Handle conflicts between overtime and tardiness
                overtimeInput.addEventListener('input', function() {
                    const overtimeValue = parseFloat(this.value) || 0;
                    // Can't have overtime if there are late minutes or absences
                    if (overtimeValue > 0) {
                        lateInput.value = '0';
                        absentInput.value = '0';
                        lateInput.disabled = true;
                        absentInput.disabled = true;
                    } else {
                        lateInput.disabled = false;
                        absentInput.disabled = false;
                    }
                    calculateSalary();
                });

                lateInput.addEventListener('input', function() {
                    const lateValue = parseFloat(this.value) || 0;
                    if (lateValue > 0) {
                        // Disable and reset overtime
                        overtimeInput.value = '0';
                        overtimeInput.disabled = true;
                        // Keep absent hours enabled
                        absentInput.disabled = false;
                    } else if (parseFloat(absentInput.value || 0) === 0) {
                        // Enable overtime only if both late and absent are zero
                        overtimeInput.disabled = false;
                    }
                    calculateSalary();
                });

                absentInput.addEventListener('input', function() {
                    const absentValue = parseFloat(this.value) || 0;
                    if (absentValue > 0) {
                        // Disable and reset overtime
                        overtimeInput.value = '0';
                        overtimeInput.disabled = true;
                        // Keep late minutes enabled
                        lateInput.disabled = false;
                    } else if (parseFloat(lateInput.value || 0) === 0) {
                        // Enable overtime only if both late and absent are zero
                        overtimeInput.disabled = false;
                    }
                    calculateSalary();
                });

                // Add event listener for work hours input
                workHoursInput.addEventListener('input', function() {
                    updateWorkingDays();
                    calculateSalary();
                });

                // Calculate rates whenever basic pay changes
                basicPayInput.addEventListener('input', calculateRates);
                
                // Add input handler for work hours that triggers salary calculation
                workHoursInput.addEventListener('input', function() {
                    calculateSalary();
                });

                // Initial calculation if value exists
                if (workHoursInput.value) {
                    workHoursInput.dispatchEvent(new Event('input'));
                }

                // Function to format currency
                function formatCurrency(amount) {
                    return '₱' + parseFloat(amount).toFixed(2);
                }

                // Function to handle overtime and attendance conflicts
                function handleAttendanceConflicts() {
                    const overtimeInput = document.getElementById('overtime_hours');
                    const lateInput = document.getElementById('late_minutes');
                    const absentInput = document.getElementById('absent_hours');

                    // Function to reset input value
                    function resetInput(input) {
                        input.value = '0';
                        input.disabled = true;
                    }

                    // Function to enable input
                    function enableInput(input) {
                        input.disabled = false;
                    }

                    // When overtime is entered
                    overtimeInput.addEventListener('input', function() {
                        if (parseFloat(this.value) > 0) {
                            // If overtime has value, disable and reset both late and absent
                            resetInput(lateInput);
                            resetInput(absentInput);
                        } else {
                            // If overtime is empty/zero, enable both
                            enableInput(lateInput);
                            enableInput(absentInput);
                        }
                        calculateSalary();
                    });

                    // When late minutes are entered
                    lateInput.addEventListener('input', function() {
                        if (parseFloat(this.value) > 0) {
                            // If late minutes has value, disable overtime but keep absent enabled
                            resetInput(overtimeInput);
                            enableInput(absentInput);
                        } else if (parseFloat(absentInput.value) === 0) {
                            // Only enable overtime if both late and absent are zero
                            enableInput(overtimeInput);
                        }
                        calculateSalary();
                    });

                    // When absent hours are entered
                    absentInput.addEventListener('input', function() {
                        if (parseFloat(this.value) > 0) {
                            // If absent hours has value, disable overtime but keep late enabled
                            resetInput(overtimeInput);
                            enableInput(lateInput);
                        } else if (parseFloat(lateInput.value) === 0) {
                            // Only enable overtime if both late and absent are zero
                            enableInput(overtimeInput);
                        }
                        calculateSalary();
                    });
                }

          // Function to calculate all salary components
          function calculateSalary() {
            // Constants
            const HOURS_PER_DAY = 8;
            const STANDARD_MONTHLY_HOURS = 176; // 22 days * 8 hours
            const OVERTIME_RATE = 1.25; // 25% additional for overtime
            const PAGIBIG_FIXED = 100;
            
            // Get all input values
            const monthlySalary = parseFloat(basicPayInput.value) || 0;
            const workHours = parseFloat(workHoursInput.value) || 0;
            const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;
            const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
            const overtimeHours = parseFloat(document.getElementById('overtime_hours').value) || 0;
            
            // Calculate rates
            const hourlyRate = monthlySalary / STANDARD_MONTHLY_HOURS;
            const minuteRate = hourlyRate / 60; // For late minutes calculation
            const minuteRate = hourlyRate / 60; // Rate per minute for late calculations                    // Calculate hourly rate from monthly salary
                    const hourlyRate = monthlySalary / STANDARD_MONTHLY_HOURS;
                    const minuteRate = hourlyRate / 60;
                    
                    // Get work hours for calculation
                    const totalWorkHours = parseFloat(workHoursInput.value) || 0;
                    
                    // Log for debugging
                    console.log('Work Hours:', totalWorkHours, 'Days:', calculatedWorkDays.toFixed(2));
                    
                    // Calculate regular hours pay
                    const regularPay = hourlyRate * workHours;
                    
                    // Calculate overtime pay (only if no tardiness)
                    let overtimePay = 0;
                    // Update gross pay display after calculation
                    document.getElementById('gross_pay').value = grossPay.toFixed(2);
                    
                    // Update breakdown display
                    document.getElementById('regular_hours_text').textContent = 
                        `${workHours} hrs × ₱${hourlyRate.toFixed(2)} = ₱${regularHoursPay.toFixed(2)}`;
                    
                    document.getElementById('overtime_hours_text').textContent = 
                        overtimeHours > 0 
                            ? `${overtimeHours} hrs × ₱${(hourlyRate * 1.25).toFixed(2)} = ₱${overtimePay.toFixed(2)}`
                            : 'No overtime';

              // Calculate statutory deductions
              const tax = grossPay * 0.10;
              const sss = grossPay * 0.045;
              const philHealth = grossPay * 0.03;
              
              // Calculate absence and late deductions
              const lateDeduction = lateMinutes * minuteRate; // Convert minutes to monetary value
              const absentDeduction = absentHours * hourlyRate; // Convert hours to monetary value
              const totalAbsentDeduction = lateDeduction + absentDeduction;
              
              // Calculate total deductions including absences
              const totalDeductions = tax + sss + philHealth + PAGIBIG_FIXED + totalAbsentDeduction;
              
              // Update absent deduction display with breakdown
              const absentBreakdown = `Late (${lateMinutes} mins): ₱${lateDeduction.toFixed(2)}\nAbsent (${absentHours} hrs): ₱${absentDeduction.toFixed(2)}`;
              const absentDisplay = document.getElementById('absent_deduction_total');
              absentDisplay.value = `₱${totalAbsentDeduction.toFixed(2)}`;
              absentDisplay.title = absentBreakdown; // Show breakdown on hover                    // Calculate net pay
                    const netPay = grossPay - totalDeductions;

                    // Update all display fields with proper formatting
                    document.getElementById('gross_pay').value = grossPay.toFixed(2);
                    document.getElementById('total_deductions').value = totalDeductions.toFixed(2);
                    document.getElementById('net_pay').value = netPay.toFixed(2);
                    
                    // Update working days display
                    const workDays = workHours / HOURS_PER_DAY;
                    workDaysInput.value = workDays.toFixed(2);
                    
                    // Update breakdown display
                    document.getElementById('regular_hours_text').textContent = 
                        `${workHours} hrs × ₱${hourlyRate.toFixed(2)} = ₱${regularPay.toFixed(2)}`;
                    
                    document.getElementById('overtime_hours_text').textContent = 
                        overtimeHours > 0 
                            ? `${overtimeHours} hrs × ₱${(hourlyRate * OVERTIME_RATE).toFixed(2)} = ₱${overtimePay.toFixed(2)}`
                            : 'No overtime';

                    // Update computation preview if elements exist
                    const previewElements = {
                        'p_workdays': workDays.toFixed(2) + ' days',
                        'p_std_hours': workHours.toFixed(2) + ' hours',
                        'p_absent_hours': absentHours.toFixed(2) + ' hours',
                        'p_late_mins': lateMinutes + ' mins',
                        'p_actual_hours': (workHours - absentHours).toFixed(2) + ' hours',
                        'p_hourly_rate': formatCurrency(hourlyRateBasic),
                        'p_gross': formatCurrency(grossPay),
                        'p_tax': formatCurrency(tax),
                        'p_sss': formatCurrency(sss),
                        'p_ph': formatCurrency(philHealth),
                        'p_pagibig': formatCurrency(PAGIBIG_FIXED),
                        'p_deduct': formatCurrency(totalDeductions),
                        'p_net': formatCurrency(netPay)
                    };

                    // Update each preview element if it exists
                    Object.entries(previewElements).forEach(([id, value]) => {
                        const element = document.getElementById(id);
                        if (element) {
                            element.textContent = value;
                        }
                    });

                    // Enable/disable submit button based on required fields
                    const submitBtn = document.getElementById('submitBtn');
                    if(submitBtn) {
                        submitBtn.disabled = !(basicPay > 0 && workHours > 0);
                    }
                }

                // Initialize attendance conflict handling
                handleAttendanceConflicts();

                // Attach event listeners for real-time calculation
                const inputFields = ['work_hours', 'basic_pay'];
                inputFields.forEach(fieldId => {
                    const element = document.getElementById(fieldId);
                    if(element) {
                        element.addEventListener('input', calculateSalary);
                    }
                });

                // Calculate on employee selection change
                document.getElementById('emp_select').addEventListener('change', calculateSalary);

                // Initial calculation
                calculateSalary();

                // Show/hide records table
                document.getElementById('viewRecordsBtn').addEventListener('click', function() {
                    document.querySelector('.table-container').style.display = 'block';
                    document.querySelector('.table-container').scrollIntoView({ behavior: 'smooth' });
                });
            });
        </script>

        <style>
        .action-buttons {
            display: flex;
            gap: 0.75rem;
            margin-left: auto;
        }

        #viewRecordsBtn {
            background: #1976d2;
        }

        #viewRecordsBtn:hover {
            background: #1565c0;
        }

        .modal-footer {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            margin-top: 1.5rem;
            padding-top: 1rem;
            border-top: 1px solid #e9ecef;
        }

        .btn.primary {
            background: #2e7d32;
        }

        .btn.primary:hover {
            background: #1b5e20;
        }

        .computation-preview {
            background: #f8f9fa;
            padding: 1rem;
            border-radius: 0.375rem;
            border: 1px solid var(--border);
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.25rem 0;
            font-size: 0.875rem;
        }

        .summary-row.total {
            border-top: 1px solid var(--border);
            margin-top: 0.5rem;
            padding-top: 0.5rem;
            font-size: 1rem;
            font-weight: 500;
        }

        .summary-row strong {
            color: var(--primary);
        }

        .summary-row.total strong {
            font-size: 1.1rem;
        }

        /* Deductions Grid Styles */
        .deductions-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 1rem;
            margin-bottom: 1rem;
        }
        
        .deduction-box:last-child {
            grid-column: 1 / -1;
            background-color: #fff3e0;
        }
        
        .deduction-label small {
            font-size: 0.75rem;
            color: #666;
            margin-left: 0.25rem;
        }

        .deduction-box {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 0.375rem;
            padding: 1rem;
            transition: all 0.2s ease;
        }

        .deduction-box:hover {
            border-color: #2e7d32;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .deduction-label {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 0.5rem;
            color: #2e7d32;
            font-weight: 500;
        }

        .deduction-label i {
            font-size: 1rem;
        }

        .deduction-box input {
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #ced4da;
            border-radius: 0.25rem;
            background-color: #fff;
            text-align: right;
            font-family: monospace;
            font-size: 1rem;
            color: #2e7d32;
        }

        /* Tax Controls Styles */
        .tax-controls {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-left: 1rem;
        }

        .deduction-label {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 0.5rem;
            color: #2e7d32;
            font-weight: 500;
            position: relative;
        }

        .switch {
            position: relative;
            display: inline-block;
            width: 46px;
            height: 22px;
            margin: 0 4px;
        }

        .switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }

        .slider {
            position: absolute;
            cursor: pointer;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: #ccc;
            transition: .3s;
        }

        .slider:before {
            position: absolute;
            content: "";
            height: 16px;
            width: 16px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: .3s;
        }

        .slider.round {
            border-radius: 22px;
        }

        .slider.round:before {
            border-radius: 50%;
        }

        input:checked + .slider {
            background-color: #2e7d32;
        }

        input:checked + .slider:before {
            transform: translateX(24px);
        }

        .tax-rate-input {
            width: 50px !important;
            padding: 0.25rem !important;
            text-align: center !important;
            border: 1px solid #ced4da;
            border-radius: 0.25rem;
            font-size: 0.9rem;
            margin: 0 2px;
        }

        .tax-rate-input:disabled {
            background-color: #e9ecef;
            cursor: not-allowed;
            border-color: #ced4da;
        }

        .tax-label {
            position: absolute;
            left: 54px;
            white-space: nowrap;
            font-size: 0.75rem;
            color: #666;
            transform: translateY(1px);
        }

        .tax-rate-symbol {
            font-size: 0.85rem;
            color: #666;
            margin-left: 1px;
        }

        .total-deductions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px solid #dee2e6;
        }

        .total-deductions span {
            font-weight: 600;
            color: #2e7d32;
        }

        .total-deductions input {
            width: 200px;
            padding: 0.5rem;
            border: 1px solid #ced4da;
            border-radius: 0.25rem;
            background-color: #f8f9fa;
            text-align: right;
            font-family: monospace;
            font-size: 1.1rem;
            font-weight: 600;
            color: #2e7d32;
        }
        </style>


      </form>
    </div>

    <div class="table-container content-card" style="display: none;">
      <div class="table-responsive">
        <table class="table" id="payrollTable">
          <thead>
            <tr>
              <th onclick="sortTable(0)">Employee <i class="fas fa-sort"></i></th>
              <th onclick="sortTable(1)">Department <i class="fas fa-sort"></i></th>
              <th onclick="sortTable(2)">Date <i class="fas fa-sort"></i></th>
              <th>Rate Type</th>
              <th>Days</th>
              <th>Hours</th>
              <th onclick="sortTable(6)">Gross <i class="fas fa-sort"></i></th>
              <th>Tax</th>
              <th>SSS</th>
              <th>PhilHealth</th>
              <th>Pag-IBIG</th>
              <th onclick="sortTable(11)">Deductions <i class="fas fa-sort"></i></th>
              <th onclick="sortTable(12)">Net Pay <i class="fas fa-sort"></i></th>
              <th>Action</th>
            </tr>
          </thead>
        <tbody>
          <?php 
          $total_gross = $total_deductions = $total_net = 0;
          if($payrolls->num_rows): 
            while($r=$payrolls->fetch_assoc()):
              $total_gross += $r['basic_pay'];
              $total_deductions += $r['deductions'];
              $total_net += $r['net_pay'];
          ?>
            <tr>
              <td><?= htmlspecialchars($r['emp_name']) ?></td>
              <td><?= htmlspecialchars($r['department']) ?></td>
              <td><?= htmlspecialchars($r['pay_date']) ?></td>
              <td><?= htmlspecialchars(ucfirst($r['rate_type'])) ?></td>
              <td><?= htmlspecialchars($r['days_worked']) ?></td>
              <td><?= htmlspecialchars($r['hours_worked']) ?></td>
              <td>₱<?= number_format($r['basic_pay'],2) ?></td>
              <td>₱<?= number_format($r['tax'],2) ?></td>
              <td>₱<?= number_format($r['sss'],2) ?></td>
              <td>₱<?= number_format($r['philhealth'],2) ?></td>
              <td>₱<?= number_format($r['pagibig'],2) ?></td>
              <td>₱<?= number_format($r['deductions'],2) ?></td>
              <td><b>₱<?= number_format($r['net_pay'],2) ?></b></td>
              <td>
                <a href="payroll.php?edit=<?= $r['id'] ?>">✏️</a>
                <a href="payroll.php?delete=<?= $r['id'] ?>" onclick="return confirm('Delete this payroll?')">🗑️</a>
              </td>
            </tr>
          <?php endwhile; else: ?>
            <tr><td colspan="14">No payroll records found.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- Payroll Records Modal -->
<div class="modal-overlay" id="recordsModalOverlay">
  <div class="modal records-modal">
    <h3><i class="fas fa-history"></i> Payroll Records</h3>
    <div class="table-responsive">
      <table class="table">
        <thead>
          <tr>
            <th>Employee</th>
            <th>Department</th>
            <th>Date</th>
            <th>Net Pay</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody id="modalPayrollRecords">
          <!-- Records will be populated dynamically -->
        </tbody>
      </table>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-secondary close-records-modal">
        <i class="fas fa-times"></i> Close
      </button>
    </div>
  </div>
</div>

<!-- Computation Preview Modal -->
<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <h3><i class="fas fa-file-invoice-dollar"></i> Payroll Computation Preview</h3>
    
    <div class="computation-section">
      <h4><i class="fas fa-clock"></i> Attendance Summary</h4>
      <table class="summary-table">
        <tr><th>Total Working Days:</th><td id="p_workdays">0 days</td></tr>
        <tr><th>Standard Hours:</th><td id="p_std_hours">0 hours</td></tr>
        <tr><th>Absent Hours:</th><td id="p_absent_hours">0 hours</td></tr>
        <tr><th>Late Minutes:</th><td id="p_late_mins">0 mins</td></tr>
        <tr><th>Actual Hours Worked:</th><td id="p_actual_hours">0 hours</td></tr>
        <tr><th>Hourly Rate:</th><td id="p_hourly_rate">₱0.00</td></tr>
      </table>
    </div>

    <div class="computation-section">
      <h4><i class="fas fa-calculator"></i> Salary Computation</h4>
      <table class="summary-table">
        <tr><th>Gross Pay:</th><td id="p_gross">₱0.00</td></tr>
        <tr><th>Tax (10%):</th><td id="p_tax">₱0.00</td></tr>
        <tr><th>SSS (4.5%):</th><td id="p_sss">₱0.00</td></tr>
        <tr><th>PhilHealth (3%):</th><td id="p_ph">₱0.00</td></tr>
        <tr><th>Pag-IBIG:</th><td id="p_pagibig">₱100.00</td></tr>
        <tr><th>Total Deductions:</th><td id="p_deduct">₱0.00</td></tr>
        <tr class="total-row"><th>Net Pay:</th><td id="p_net">₱0.00</td></tr>
      </table>
    </div>
    <div class="modal-footer">
      <button class="btn ghost" id="closeModal">Exit</button>
      <button class="btn" id="savePayroll">Save</button>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/xlsx/dist/xlsx.full.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Get all input elements
    const workHoursInput = document.getElementById('work_hours');
    const workDaysInput = document.getElementById('work_days');
    const overtimeInput = document.getElementById('overtime_hours');
    const lateMinutesInput = document.getElementById('late_minutes');
    const absentHoursInput = document.getElementById('absent_hours');
    
    // Function to calculate working days
    function calculateWorkingDays() {
        const hours = parseFloat(workHoursInput.value) || 0;
        const days = hours / 8; // 8 hours = 1 day
        workDaysInput.value = days.toFixed(2);
        console.log('Calculating working days:', hours, 'hours =', days.toFixed(2), 'days');
    }
    
    // Function to handle overtime restrictions
    function handleOvertime() {
        const overtimeHours = parseFloat(overtimeInput.value) || 0;
        
        if (overtimeHours > 0) {
            // Disable and clear late/absent inputs
            lateMinutesInput.value = '0';
            absentHoursInput.value = '0';
            lateMinutesInput.disabled = true;
            absentHoursInput.disabled = true;
        } else {
            // Enable late/absent inputs
            lateMinutesInput.disabled = false;
            absentHoursInput.disabled = false;
        }
    }
    
    // Function to handle late minutes restrictions
    function handleLateMinutes() {
        const lateMinutes = parseFloat(lateMinutesInput.value) || 0;
        
        if (lateMinutes > 0) {
            // Disable and clear overtime
            overtimeInput.value = '0';
            overtimeInput.disabled = true;
        } else if (parseFloat(absentHoursInput.value || 0) === 0) {
            // Enable overtime only if no absences
            overtimeInput.disabled = false;
        }
    }
    
    // Function to handle absent hours restrictions
    function handleAbsentHours() {
        const absentHours = parseFloat(absentHoursInput.value) || 0;
        
        if (absentHours > 0) {
            // Disable and clear overtime
            overtimeInput.value = '0';
            overtimeInput.disabled = true;
        } else if (parseFloat(lateMinutesInput.value || 0) === 0) {
            // Enable overtime only if no late minutes
            overtimeInput.disabled = false;
        }
    }
    
    // Main update function that triggers everything
    function updateAll() {
        calculateWorkingDays();
        handleOvertime();
        handleLateMinutes();
        handleAbsentHours();
        
        // Trigger payroll computation if it exists
        if (typeof computePayroll === 'function') {
            computePayroll();
        }
    }
    
    // Add event listeners to all inputs
    workHoursInput.addEventListener('input', updateAll);
    overtimeInput.addEventListener('input', updateAll);
    lateMinutesInput.addEventListener('input', updateAll);
    absentHoursInput.addEventListener('input', updateAll);
    
    // Initial calculation
    updateAll();
});
    const workHoursInput = document.getElementById('work_hours');
    const workDaysInput = document.getElementById('work_days');

    // Function to calculate working days from hours
    function updateWorkingDays() {
        const hours = parseFloat(workHoursInput.value) || 0;
        const workDays = hours / 8; // 8 hours = 1 day
        workDaysInput.value = workDays.toFixed(2);
        console.log('Hours:', hours, 'Days:', workDays.toFixed(2));
        calculateSalary(); // Update salary calculations
    }

    // Add event listeners for work hours input
    workHoursInput.addEventListener('input', updateWorkingDays);
    workHoursInput.addEventListener('change', updateWorkingDays);
    
    // Initial calculation if there's a value
    if (workHoursInput.value) {
        updateWorkingDays();
    }
}

// Initialize everything when the document is ready
document.addEventListener('DOMContentLoaded', function() {
    // Initialize tax controls
    const taxStatusCheckbox = document.getElementById('tax_status');
    const taxRateInput = document.getElementById('tax_rate');
    
    // Function to update tax rate input state
    function updateTaxControls() {
        const isTaxable = taxStatusCheckbox.checked;
        taxRateInput.disabled = !isTaxable;
        if (!isTaxable) {
            taxRateInput.value = "0";
        } else if (taxRateInput.value === "0") {
            taxRateInput.value = "10";
        }
        // Update tax label
        const taxLabel = taxStatusCheckbox.parentElement.querySelector('.tax-label');
        taxLabel.textContent = isTaxable ? 'Taxable' : 'Exempt';
        // Recalculate payroll
        calculateSalary();
    }
    
    // Add event listeners for tax controls
    taxStatusCheckbox.addEventListener('change', updateTaxControls);
    taxRateInput.addEventListener('input', calculateSalary);
    
    // Initial setup
    updateTaxControls();
    initializePayrollCalculations();
    
    // Test the working days calculation
    const workHoursInput = document.getElementById('work_hours');
    workHoursInput.value = "8";
    workHoursInput.dispatchEvent(new Event('input'));
});

function calculateSalary() {
    const workHours = parseFloat(document.getElementById('work_hours').value) || 0;
    const workDays = workHours / 8;
    document.getElementById('work_days').value = workDays.toFixed(2);
    computePayroll();
}

// Employee selection handling
document.addEventListener('DOMContentLoaded', function() {
    // Initialize tax controls
    const taxStatusCheckbox = document.getElementById('tax_status');
    const taxRateInput = document.getElementById('tax_rate');
    
    function updateTaxControls() {
        const isTaxable = taxStatusCheckbox.checked;
        taxRateInput.disabled = !isTaxable;
        if (!isTaxable) {
            taxRateInput.value = "0";
        } else if (taxRateInput.value === "0") {
            taxRateInput.value = "10";
        }
        const taxLabel = taxStatusCheckbox.parentElement.querySelector('.tax-label');
        if (taxLabel) taxLabel.textContent = isTaxable ? 'Taxable' : 'Exempt';
        // Recalculate payroll
        if (typeof computePayroll === 'function') {
            computePayroll();
        }
    }
    
    // Add event listeners for tax controls
    if (taxStatusCheckbox && taxRateInput) {
        taxStatusCheckbox.addEventListener('change', updateTaxControls);
        taxRateInput.addEventListener('input', computePayroll);
        // Initial setup
        updateTaxControls();
    }

    const deptSelect = document.getElementById('dept_select');
    const empSelect = document.getElementById('emp_select');
    const employeeGroup = document.getElementById('employee_group');
    const basicPayInput = document.getElementById('basic_pay');
    
    // Initially show but disable employee selection
    employeeGroup.style.opacity = '0.5';
    empSelect.disabled = true;
    
    // Department change handler
    deptSelect.addEventListener('change', function() {
        const selectedDeptId = this.value;
        empSelect.innerHTML = '<option value="">Select employee</option>';
        
        if (!selectedDeptId) {
            employeeGroup.style.opacity = '0.5';
            empSelect.disabled = true;
            basicPayInput.value = '';
            return;
        }

        // Get employees for selected department
        const employees = employeesByDept[selectedDeptId] || [];
        if (employees.length > 0) {
            employees.forEach(emp => {
                const option = document.createElement('option');
                option.value = emp.id;
                option.text = `${emp.name} - ${emp.position}`;
                option.setAttribute('data-salary', emp.salary);
                empSelect.appendChild(option);
            });
            
            // Enable and show employee selection with animation
            empSelect.disabled = false;
            employeeGroup.style.opacity = '1';
            empSelect.focus();
        }
    });
    
    // Employee change handler
    empSelect.addEventListener('change', function() {
        const selectedOption = this.options[this.selectedIndex];
        if (selectedOption && selectedOption.value) {
            const salary = selectedOption.getAttribute('data-salary');
            if (salary) {
                basicPayInput.value = parseFloat(salary).toFixed(2);
                
                // Calculate working days
                const today = new Date();
                const year = today.getFullYear();
                const month = today.getMonth() + 1;
                const daysInMonth = new Date(year, month, 0).getDate();
                let workingDays = 0;
                
                // Count Monday to Friday only
                for (let day = 1; day <= daysInMonth; day++) {
                    const date = new Date(year, month - 1, day);
                    if (date.getDay() !== 0 && date.getDay() !== 6) { // 0 = Sunday, 6 = Saturday
                        workingDays++;
                    }
                }
                
                // Update working days display
                document.getElementById('working_days_display').value = workingDays + ' days';
                
                // Calculate and display hourly rate
                const hourlyRate = salary / (workingDays * 8); // 8 hours per day
                document.getElementById('hourly_rate_display').value = '₱' + hourlyRate.toFixed(2);
                
                // Trigger computation
                computePayroll();
            }
        } else {
            basicPayInput.value = '';
        }
    });
    
    // Calculate working days in the current month
    const daysInMonth = new Date(year, month, 0).getDate();
    let workingDays = 0;
    
    for(let day = 1; day <= daysInMonth; day++) {
      const date = new Date(year, month - 1, day);
      if(date.getDay() !== 0 && date.getDay() !== 6) { // Exclude weekends
        workingDays++;
      }
    }
    
    document.getElementById('working_days_display').value = workingDays + ' days';
    computePayroll();
    
    // Calculate and display hourly rate
    const hourlyRate = salary / (workingDays * 8); // 8 hours per day
    document.getElementById('hourly_rate_display').value = '₱' + hourlyRate.toFixed(2);
  }
});

// Auto-compute when any relevant field changes
['rate_type', 'basic_pay', 'days_worked', 'hours_worked', 'late_minutes', 'absent_hours'].forEach(id => {
  document.getElementById(id).addEventListener('input', computePayroll);
});

function computePayroll() {
  // Validate required fields
  const requiredFields = {
    'emp_select': 'Please select an employee',
    'basic_pay': 'Please enter the basic pay',
    'work_hours': 'Please enter total work hours'
  };

  for (const [fieldId, message] of Object.entries(requiredFields)) {
    const field = document.getElementById(fieldId);
    if (!field.value) {
      alert(message);
      field.focus();
      return null;
    }
  }

  // Constants for calculations
  // Get tax settings
  const isTaxable = document.getElementById('tax_status').checked;
  const taxRatePercent = parseFloat(document.getElementById('tax_rate').value) || 0;
  const TAX_RATE = isTaxable ? (taxRatePercent / 100) : 0;  // Convert percentage to decimal or 0 if exempt
  
  const SSS_RATE = 0.045;        // 4.5% SSS
  const PHILHEALTH_RATE = 0.03;  // 3% PhilHealth
  const PAGIBIG_FIXED = 100;     // Fixed Pag-IBIG
  const HOURS_PER_DAY = 8;       // Standard hours per day
  const OVERTIME_RATE = 1.25;    // 125% of regular rate
  
  // Get input values
  const monthlySalary = parseFloat(document.getElementById('basic_pay').value) || 0;
  const workHours = parseFloat(document.getElementById('work_hours').value) || 0;
  const overtimeHours = parseFloat(document.getElementById('overtime_hours').value) || 0;
  const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
  const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;

  // Calculate standard rates
  const standardWorkingDaysPerMonth = 22; // Assuming 22 working days per month
  const totalWorkHoursPerMonth = standardWorkingDaysPerMonth * HOURS_PER_DAY;
  const hourlyRate = monthlySalary / totalWorkHoursPerMonth;
  const dailyRate = hourlyRate * HOURS_PER_DAY;
  const minuteRate = hourlyRate / 60;

  // Calculate work days from hours
  const workDays = workHours / HOURS_PER_DAY;
  document.getElementById('work_days').value = workDays.toFixed(2);
  
  // Calculate attendance deductions
  const lateDeduction = lateMinutes * minuteRate;
  const absentDeduction = absentHours * hourlyRate;
  const attendanceDeductions = lateDeduction + absentDeduction;

  // Calculate actual work hours (excluding absences)
  const actualWorkHours = workHours - absentHours;

  // Calculate pay components
  let regularPay = actualWorkHours * hourlyRate;
  let overtimePay = 0;

  // Only calculate overtime if there are no attendance issues
  if (overtimeHours > 0 && lateMinutes === 0 && absentHours === 0) {
    overtimePay = overtimeHours * hourlyRate * OVERTIME_RATE;
  }

  // Calculate gross pay
  const grossPay = regularPay + overtimePay - attendanceDeductions;

  // Calculate government deductions
  const tax = grossPay * TAX_RATE;
  const sss = grossPay * SSS_RATE;
  const philhealth = grossPay * PHILHEALTH_RATE;
  const pagibig = PAGIBIG_FIXED;
  
  // Calculate total deductions (government + attendance)
  const govDeductions = tax + sss + philhealth + pagibig;
  const totalDeductions = govDeductions + attendanceDeductions;

  // Calculate net pay
  const netPay = grossPay - govDeductions;

  // Format currency for display
  const formatter = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2
  });

  // Update computation preview
  document.getElementById('p_workdays').textContent = workDays.toFixed(2) + ' days';
  document.getElementById('p_std_hours').textContent = workHours.toFixed(2) + ' hours';
  document.getElementById('p_absent_hours').textContent = absentHours.toFixed(2) + ' hours';
  document.getElementById('p_late_mins').textContent = lateMinutes + ' mins';
  document.getElementById('p_actual_hours').textContent = actualWorkHours.toFixed(2) + ' hours';
  document.getElementById('p_hourly_rate').textContent = formatter.format(hourlyRate);
  
  document.getElementById('p_gross').textContent = formatter.format(grossPay);
  document.getElementById('p_tax').textContent = formatter.format(tax);
  document.getElementById('p_sss').textContent = formatter.format(sss);
  document.getElementById('p_ph').textContent = formatter.format(philhealth);
  document.getElementById('p_pagibig').textContent = formatter.format(pagibig);
  document.getElementById('p_deduct').textContent = formatter.format(totalDeductions);
  document.getElementById('p_net').textContent = formatter.format(netPay);

  // Update attendance deduction breakdown
  const absentBreakdown = `Late (${lateMinutes} mins): ${formatter.format(lateDeduction)}\nAbsent (${absentHours} hrs): ${formatter.format(absentDeduction)}`;
  const absentDisplay = document.getElementById('absent_deduction_total');
  if (absentDisplay) {
    absentDisplay.value = formatter.format(attendanceDeductions);
    absentDisplay.title = absentBreakdown;
  }

  // Show modal and enable save button
  document.getElementById('modalOverlay').style.display = 'flex';
  document.getElementById('savePayroll').style.display = 'inline-flex';

  return {
    gross: grossPay,
    deductions: {
      tax,
      sss,
      philhealth,
      pagibig,
      attendance: attendanceDeductions
    },
    totalDeductions: totalDeductions,
    netPay,
    rates: {
      daily: dailyRate,
      hourly: hourlyRate,
      minute: minuteRate
    }
  };

  // Update attendance summary
  document.getElementById('p_workdays').innerText = `${workDays} days`;
  document.getElementById('p_std_hours').innerText = `${standardHours} hours`;
  document.getElementById('p_absent_hours').innerText = `${absentHours} hours`;
  document.getElementById('p_late_mins').innerText = `${lateMinutes} mins`;
  document.getElementById('p_actual_hours').innerText = `${actualWorkHours} hours`;
  document.getElementById('p_hourly_rate').innerText = formatter.format(hourlyRate);
  
  // Update salary computation details
  document.getElementById('p_gross').innerText = formatter.format(grossPay);
  document.getElementById('p_tax').innerText = formatter.format(tax);
  document.getElementById('p_sss').innerText = formatter.format(sss);
  document.getElementById('p_ph').innerText = formatter.format(philhealth);
  document.getElementById('p_pagibig').innerText = formatter.format(pagibig);
  document.getElementById('p_deduct').innerText = formatter.format(totalDeductions);
  document.getElementById('p_net').innerText = formatter.format(netPay);

  // Show preview panels
  document.getElementById('modalOverlay').style.display = 'flex';
  document.getElementById('summaryBox').style.display = 'block';
  document.getElementById('submitBtn').style.display = 'inline-flex';
}

// Handle calculation and preview
document.getElementById('computeBtn').addEventListener('click', function() {
  const result = computePayroll();
  if (!result) return;

  // Update summary display
  document.getElementById('summary_gross').textContent = formatCurrency(result.gross);
  document.getElementById('summary_deductions').textContent = formatCurrency(result.totalDeductions);
  document.getElementById('summary_net').textContent = formatCurrency(result.netPay);

  // Show summary and submit button
  document.getElementById('summaryBox').style.display = 'block';
  document.getElementById('submitBtn').style.display = 'inline-flex';
  
        // Change calculate button to "Recalculate"
        this.innerHTML = '<i class="fas fa-sync"></i> Recalculate';
      });

      // Automatically calculate working days from hours
      document.getElementById('work_hours').addEventListener('input', function() {
          const hours = parseFloat(this.value) || 0;
          const hoursPerDay = 8;
          const days = hours / hoursPerDay; // 8 hours = 1 day
          document.getElementById('work_days').value = days.toFixed(2);
          // Trigger salary calculation
          calculateSalary();
      });

      // Records Modal Functionality
      const recordsModal = document.getElementById('recordsModalOverlay');
      const viewRecordsBtn = document.getElementById('viewRecordsBtn');

      // Show records modal when clicking Payroll Records button
      viewRecordsBtn.addEventListener('click', function() {
        const tableRows = Array.from(document.querySelectorAll('#payrollTable tbody tr')).map(row => {
            const cols = row.querySelectorAll('td');
            if (cols.length === 0) return null;
            
            const editLink = cols[cols.length - 1].querySelector('a[href*="edit"]');
            const deleteLink = cols[cols.length - 1].querySelector('a[href*="delete"]');
            
            return `
                <tr>
                    <td>${cols[0].textContent}</td>
                    <td>${cols[1].textContent}</td>
                    <td>${cols[2].textContent}</td>
                    <td>${cols[12].textContent}</td>
                    <td class="actions">
                        <button onclick="window.location.href='${editLink?.href || '#'}'" class="btn btn-sm btn-primary">
                            <i class="fas fa-edit"></i> Edit
                        </button>
                        <button onclick="if(confirm('Delete this payroll record?')) window.location.href='${deleteLink?.href || '#'}'" class="btn btn-sm btn-danger">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            `;
        }).filter(row => row !== null).join('');

        // Populate the records modal and show it
        document.getElementById('modalPayrollRecords').innerHTML = tableRows;
        recordsModal.style.display = 'flex';
      });

      // Close records modal when clicking close button or outside
      document.addEventListener('click', function(e) {
        if (e.target.classList.contains('close-records-modal') || 
            (e.target === recordsModal && !e.target.closest('.records-modal'))) {
            recordsModal.style.display = 'none';
        }
      });

      function formatCurrency(amount) {
        return new Intl.NumberFormat('en-PH', {
          style: 'currency',
          currency: 'PHP'
        }).format(amount);
      }

      // Function to handle all calculations
      function updateAllCalculations() {
          const workHours = parseFloat(document.getElementById('work_hours').value) || 0;
          const workDays = workHours / 8;
          document.getElementById('work_days').value = workDays.toFixed(2);

          // Trigger salary calculation
          if (typeof computePayroll === 'function') {
              computePayroll();
          }
      }

      // Handle overtime input
      function handleOvertimeInput(value) {
          const overtimeHours = parseFloat(value) || 0;
          const lateMinutesInput = document.getElementById('late_minutes');
          const absentHoursInput = document.getElementById('absent_hours');

          if (overtimeHours > 0) {
              // If overtime exists, disable and clear late/absent inputs
              lateMinutesInput.value = '0';
              absentHoursInput.value = '0';
              lateMinutesInput.disabled = true;
              absentHoursInput.disabled = true;
          } else {
              // If no overtime, enable late/absent inputs
              lateMinutesInput.disabled = false;
              absentHoursInput.disabled = false;
          }
          updateAllCalculations();
      }

      // Handle late minutes input
      function handleLateMinutesInput(value) {
          const lateMinutes = parseFloat(value) || 0;
          const overtimeInput = document.getElementById('overtime_hours');

          if (lateMinutes > 0) {
              // If late minutes exist, disable and clear overtime
              overtimeInput.value = '0';
              overtimeInput.disabled = true;
          } else {
              // Check if absent hours also allow enabling overtime
              const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;
              if (absentHours === 0) {
                  overtimeInput.disabled = false;
              }
          }
          updateAllCalculations();
      }

      // Handle absent hours input
      function handleAbsentHoursInput(value) {
          const absentHours = parseFloat(value) || 0;
          const overtimeInput = document.getElementById('overtime_hours');

          if (absentHours > 0) {
              // If absent hours exist, disable and clear overtime
              overtimeInput.value = '0';
              overtimeInput.disabled = true;
          } else {
              // Check if late minutes also allow enabling overtime
              const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
              if (lateMinutes === 0) {
                  overtimeInput.disabled = false;
              }
          }
          updateAllCalculations();
      }

      // Initialize all calculations on page load
      document.addEventListener('DOMContentLoaded', function() {
          // Set initial states
          updateAllCalculations();
          handleOvertimeInput(document.getElementById('overtime_hours').value);
          handleLateMinutesInput(document.getElementById('late_minutes').value);
          handleAbsentHoursInput(document.getElementById('absent_hours').value);
      });

      // Modal functionality
const modalOverlay = document.getElementById('modalOverlay');
const closeModal = document.getElementById('closeModal');
const viewRecordsBtn = document.getElementById('viewRecordsBtn');

    // Show modal when clicking Payroll Records button
    viewRecordsBtn.addEventListener('click', function() {
        const tableRows = Array.from(document.querySelectorAll('#payrollTable tbody tr')).map(row => {
            const cols = row.querySelectorAll('td');
            if (cols.length === 0) return null;
            
            const editLink = cols[cols.length - 1].querySelector('a[href*="edit"]');
            const deleteLink = cols[cols.length - 1].querySelector('a[href*="delete"]');
            
            return `
                <tr>
                    <td>${cols[0].textContent}</td>
                    <td>${cols[1].textContent}</td>
                    <td>${cols[2].textContent}</td>
                    <td>${cols[12].textContent}</td>
                    <td class="actions">
                        <button onclick="window.location.href='${editLink?.href || '#'}'" class="btn btn-sm btn-primary">
                            <i class="fas fa-edit"></i> Edit
                        </button>
                        <button onclick="if(confirm('Delete this payroll record?')) window.location.href='${deleteLink?.href || '#'}'" class="btn btn-sm btn-danger">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            `;
        }).filter(row => row !== null).join('');

        modalOverlay.style.display = 'flex';
        document.querySelector('.modal').innerHTML = `
            <h3><i class="fas fa-history"></i> Payroll Records</h3>
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Department</th>
                            <th>Date</th>
                            <th>Net Pay</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${tableRows}
                    </tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary close-modal">
                    <i class="fas fa-times"></i> Close
                </button>
            </div>
        `;
    });// Close modal when clicking close button or outside
document.addEventListener('click', function(e) {
    if (e.target.classList.contains('close-modal') || 
        (e.target === modalOverlay && !e.target.closest('.modal'))) {
        modalOverlay.style.display = 'none';
    }
});

// Prevent modal from closing when clicking inside
document.querySelector('.modal').addEventListener('click', function(e) {
    e.stopPropagation();
});

      // Work hours input triggers automatic calculation of working days
      document.getElementById('work_hours').addEventListener('input', function() {
          const hours = parseFloat(this.value) || 0;
          const hoursPerDay = 8;
          const days = hours / hoursPerDay; // 8 hours = 1 day
          document.getElementById('work_days').value = days.toFixed(2);
          // Trigger salary calculation
          calculateSalary();
      });

      // Handle Calculate Preview button
      document.getElementById('computeBtn').addEventListener('click', function() {
          const monthlySalary = parseFloat(document.getElementById('basic_pay').value);
          if (!monthlySalary) {
              alert('Please select an employee first');
              return;
          }

          // Calculate daily and hourly rates
          const standardDays = 22; // Standard working days per month
          const dailyRate = monthlySalary / standardDays;
          const hourlyRate = dailyRate / 8; // 8 hours per day

          // Get attendance values
          const workDays = parseInt(document.getElementById('work_days').value) || 0;
          const workHours = workDays * 8; // Automatically calculate total work hours
          const absentHours = parseFloat(document.getElementById('absent_hours').value) || 0;
          const lateMinutes = parseFloat(document.getElementById('late_minutes').value) || 0;
          const overtimeHours = parseFloat(document.getElementById('overtime_hours').value) || 0;

          // Calculate deductions
          const lateDeductions = (lateMinutes / 60) * hourlyRate;
          const absentDeductions = absentHours * hourlyRate;
          const attendanceDeductions = lateDeductions + absentDeductions;

          // Calculate overtime pay
          const overtimePay = overtimeHours * (hourlyRate * 1.25);

          // Calculate gross pay
          const regularPay = workHours * hourlyRate;
          const grossPay = regularPay + overtimePay - attendanceDeductions;

          // Calculate government deductions
          const tax = grossPay * 0.10; // 10% tax
          const sss = grossPay * 0.045; // 4.5% SSS
          const philhealth = grossPay * 0.03; // 3% PhilHealth
          const pagibig = 100; // Fixed amount
          const totalDeductions = tax + sss + philhealth + pagibig;

          // Calculate net pay
          const netPay = grossPay - totalDeductions;

          // Update preview modal
          document.getElementById('p_workdays').textContent = workDays + ' days';
          document.getElementById('p_std_hours').textContent = workHours + ' hours';
          document.getElementById('p_absent_hours').textContent = absentHours + ' hours';
          document.getElementById('p_late_mins').textContent = lateMinutes + ' mins';
          document.getElementById('p_actual_hours').textContent = (workHours - absentHours) + ' hours';
          document.getElementById('p_hourly_rate').textContent = '₱' + hourlyRate.toFixed(2);

          document.getElementById('p_gross').textContent = '₱' + grossPay.toFixed(2);
          document.getElementById('p_tax').textContent = '₱' + tax.toFixed(2);
          document.getElementById('p_sss').textContent = '₱' + sss.toFixed(2);
          document.getElementById('p_ph').textContent = '₱' + philhealth.toFixed(2);
          document.getElementById('p_pagibig').textContent = '₱' + pagibig.toFixed(2);
          document.getElementById('p_deduct').textContent = '₱' + totalDeductions.toFixed(2);
          document.getElementById('p_net').textContent = '₱' + netPay.toFixed(2);

          // Show the modal
          document.getElementById('modalOverlay').style.display = 'flex';
          
          // Update summary box
          document.getElementById('summaryBox').style.display = 'block';
          document.getElementById('summary_gross').textContent = '₱' + grossPay.toFixed(2);
          document.getElementById('summary_deductions').textContent = '₱' + totalDeductions.toFixed(2);
          document.getElementById('summary_net').textContent = '₱' + netPay.toFixed(2);
          
          // Show submit button
          document.getElementById('submitBtn').style.display = 'inline-flex';
          
          // Change calculate button to "Recalculate"
          this.innerHTML = '<i class="fas fa-sync"></i> Recalculate';
      });

      // Search functionality
      document.getElementById('searchInput').addEventListener('input', function() {
        const searchText = this.value.toLowerCase();
        const rows = document.querySelectorAll('#payrollTable tbody tr');
        
        rows.forEach(row => {
          const text = row.textContent.toLowerCase();
          row.style.display = text.includes(searchText) ? '' : 'none';
        });
      });// Sort table
function sortTable(columnIndex) {
  const table = document.getElementById('payrollTable');
  const rows = Array.from(table.querySelectorAll('tbody tr'));
  const headers = table.querySelectorAll('th');
  const currentHeader = headers[columnIndex];
  const isAscending = !currentHeader.classList.contains('sort-asc');

  // Reset all headers
  headers.forEach(header => {
    header.classList.remove('sort-asc', 'sort-desc');
  });

  // Set new sort direction
  currentHeader.classList.add(isAscending ? 'sort-asc' : 'sort-desc');

  rows.sort((a, b) => {
    const aValue = a.cells[columnIndex].textContent.trim();
    const bValue = b.cells[columnIndex].textContent.trim();
    
    // Handle currency values
    if (aValue.startsWith('₱')) {
      const aNum = parseFloat(aValue.replace(/[₱,]/g, ''));
      const bNum = parseFloat(bValue.replace(/[₱,]/g, ''));
      return isAscending ? aNum - bNum : bNum - aNum;
    }
    
    // Handle regular text
    return isAscending ? 
      aValue.localeCompare(bValue) : 
      bValue.localeCompare(aValue);
  });

  // Reorder table rows
  const tbody = table.querySelector('tbody');
  rows.forEach(row => tbody.appendChild(row));
}

// Export to Excel
function exportToExcel() {
  const table = document.getElementById('payrollTable');
  const wb = XLSX.utils.book_new();
  const ws = XLSX.utils.table_to_sheet(table);
  
  // Style the worksheet
  ws['!cols'] = [
    {wch: 20}, // Employee
    {wch: 15}, // Department
    {wch: 12}, // Date
    {wch: 10}, // Rate Type
    {wch: 8},  // Days
    {wch: 8},  // Hours
    {wch: 12}, // Gross
    {wch: 12}, // Tax
    {wch: 12}, // SSS
    {wch: 12}, // PhilHealth
    {wch: 12}, // Pag-IBIG
    {wch: 12}, // Deductions
    {wch: 12}, // Net Pay
  ];

  XLSX.book_append_sheet(wb, ws, 'Payroll Report');
  XLSX.writeFile(wb, `Payroll_Report_${new Date().toISOString().split('T')[0]}.xlsx`);
}
</script>

<script>
// Modal handling
document.getElementById('closeModal').addEventListener('click', function() {
  document.getElementById('modalOverlay').style.display = 'none';
});

document.getElementById('savePayroll').addEventListener('click', function() {
  document.getElementById('modalOverlay').style.display = 'none';
  document.getElementById('payrollForm').submit();
});

// Close modal when clicking outside
document.getElementById('modalOverlay').addEventListener('click', function(e) {
  if (e.target === this) {
    this.style.display = 'none';
  }
});

// Handle automatic salary update when employee is selected
document.addEventListener('DOMContentLoaded', function() {
    const empSelect = document.querySelector('select[name="emp_id"]');
    const basicPayInput = document.getElementById('basic_pay');

    function updateSalary() {
        const selectedOption = empSelect.options[empSelect.selectedIndex];
        if (selectedOption && selectedOption.value) {
            // Get the salary from the data attribute
            const salary = selectedOption.getAttribute('data-salary');
            console.log('Employee selected:', selectedOption.text);
            console.log('Salary value:', salary);
            
            // Update the basic pay input
            if (salary) {
                basicPayInput.value = parseFloat(salary).toFixed(2);
                // Trigger input event to update calculations
                basicPayInput.dispatchEvent(new Event('input'));
            }
        } else {
            basicPayInput.value = '';
        }
    }

    // Add event listeners
    empSelect.addEventListener('change', updateSalary);
    
    // If there's a selected employee on page load (edit mode)
    if (empSelect.value) {
        updateSalary();
    }
});
</script>
</body>
</html>