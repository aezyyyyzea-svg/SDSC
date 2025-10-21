<?php
include '../config/db.php';
session_start();
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }

// Get filter values
$month = isset($_GET['month']) ? $_GET['month'] : date('m');
$year = isset($_GET['year']) ? $_GET['year'] : date('Y');
$department = isset($_GET['department']) ? $_GET['department'] : '';

// Get departments for filter
$departments = $conn->query("SELECT id, name as department FROM departments ORDER BY name");

// Calculate overall totals
$totals = $conn->query("
    SELECT 
        COUNT(DISTINCT e.id) as total_employees,
        SUM(p.net_pay) as total_payroll,
        AVG(p.net_pay) as avg_salary
    FROM employees e
    LEFT JOIN payrolls p ON e.id = p.emp_id
    WHERE MONTH(p.pay_date) = $month AND YEAR(p.pay_date) = $year
")->fetch_assoc();

// Get weekly payroll data for graph
$weekly_data = $conn->query("
    SELECT 
        WEEK(pay_date) as week_number,
        SUM(net_pay) as total_pay
    FROM payrolls
    WHERE MONTH(pay_date) = $month AND YEAR(pay_date) = $year
    GROUP BY WEEK(pay_date)
    ORDER BY week_number
")->fetch_all(MYSQLI_ASSOC);

$weeks_data = array_column($weekly_data, 'total_pay');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Reports | Payroll System</title>
    <link rel="stylesheet" href="../style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .content-wrapper {
            margin-left: 300px;
            padding: 1.5rem;s
            background: #f8f9fa;
            min-height: 200vh;
            width: calc(100% - 250px);
            box-sizing: border-box;
        }

        .page-header {
            background: white;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            margin-bottom: 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .page-title {
            font-size: 1.5rem;
            color: #2e7d32;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1.5rem;
            margin-bottom: 2rem;
            width: 100%;
        }

        .stat-card {
            background: white;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            border-left: 4px solid #2e7d32;
        }

        .stat-label {
            color: #666;
            font-size: 0.9rem;
            margin-bottom: 0.5rem;
        }

        .stat-value {
            font-size: 1.8rem;
            font-weight: bold;
            color: #2e7d32;
        }

        .filters-container {
            background: white;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            margin-bottom: 2rem;
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
        }

        .filter-group {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .filter-group label {
            color: #666;
            font-size: 0.9rem;
        }

        .filter-group select {
            padding: 0.5rem;
            border: 1px solid #ddd;
            border-radius: 5px;
            color: #333;
        }

        .chart-container {
            background: white;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            margin-bottom: 2rem;
        }

        .chart-title {
            color: #2e7d32;
            margin-bottom: 1rem;
            font-size: 1.1rem;
        }

        .reports-table {
            width: 100%;
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            overflow: hidden;
        }

        .reports-table th {
            background: #2e7d32;
            color: white;
            padding: 1rem;
            text-align: left;
        }

        .reports-table td {
            padding: 1rem;
            border-bottom: 1px solid #eee;
        }

        .reports-table tr:hover {
            background: #f5f5f5;
        }

        .table-container {
            background: white;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            margin-bottom: 2rem;
            overflow-x: auto;
            width: 100%;
            box-sizing: border-box;
        }

        .action-buttons {
            display: flex;
            gap: 1rem;
        }

        .btn {
            padding: 0.5rem 1rem;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .btn-primary {
            background: #2e7d32;
            color: white;
        }

        .btn-outline {
            background: transparent;
            border: 1px solid #2e7d32;
            color: #2e7d32;
        }

        .btn:hover {
            opacity: 0.9;
        }

        @media (max-width: 768px) {
            .content-wrapper {
                margin-left: 70px;
                padding: 1rem;
                width: calc(100% - 70px);
            }
            .stats-grid {
                grid-template-columns: 1fr;
            }
            .filters-container {
                flex-direction: column;
            }
            .filter-group {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <?php include '../includes/sidebar.php'; ?>

    <div class="content-wrapper">
        <div class="page-header">
            <h1 class="page-title">
                <i class="fas fa-chart-bar"></i>
                Payroll Reports
            </h1>
            <div class="action-buttons">
                <button class="btn btn-outline" onclick="exportReport('pdf')">
                    <i class="fas fa-file-pdf"></i> Export PDF
                </button>
                <button class="btn btn-outline" onclick="exportReport('excel')">
                    <i class="fas fa-file-excel"></i> Export Excel
                </button>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Employees</div>
                <div class="stat-value"><?= number_format($totals['total_employees']) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Payroll</div>
                <div class="stat-value">₱<?= number_format($totals['total_payroll'], 2) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Average Salary</div>
                <div class="stat-value">₱<?= number_format($totals['avg_salary'], 2) ?></div>
            </div>
        </div>

        <div class="filters-container">
            <div class="filter-group">
                <label><i class="fas fa-calendar"></i> Month:</label>
                <select id="monthFilter" onchange="applyFilters()">
                    <?php for($i=1; $i<=12; $i++): ?>
                        <option value="<?=$i?>" <?=$month==$i?'selected':''?>><?=date('F',mktime(0,0,0,$i,1))?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="filter-group">
                <label><i class="fas fa-calendar-alt"></i> Year:</label>
                <select id="yearFilter" onchange="applyFilters()">
                    <?php for($y=2020; $y<=date('Y'); $y++): ?>
                        <option value="<?=$y?>" <?=$year==$y?'selected':''?>><?=$y?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="filter-group">
                <label><i class="fas fa-building"></i> Department:</label>
                <select id="deptFilter" onchange="applyFilters()">
                    <option value="">All Departments</option>
                    <?php while($d = $departments->fetch_assoc()): ?>
                        <option value="<?=htmlspecialchars($d['id'])?>" <?=$department==$d['id']?'selected':''?>>
                            <?=htmlspecialchars($d['department'])?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
        </div>

        <div class="chart-container">
            <h2 class="chart-title">Monthly Payroll Distribution</h2>
            <canvas id="payrollChart"></canvas>
        </div>

        <div class="table-container">
            <table class="reports-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Department</th>
                        <th>Position</th>
                        <th>Basic Salary</th>
                        <th>Net Pay</th>
                        <th>Pay Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $sql = "
                        SELECT 
                            e.emp_name,
                            d.name as department,
                            pos.name as position,
                            pos.salary as basic_salary,
                            p.net_pay,
                            p.pay_date
                        FROM payrolls p
                        JOIN employees e ON p.emp_id = e.id
                        JOIN departments d ON e.department = d.id
                        JOIN positions pos ON e.position = pos.id
                        WHERE MONTH(p.pay_date) = ? AND YEAR(p.pay_date) = ?
                        " . ($department ? "AND d.id = ?" : "") . "
                        ORDER BY e.emp_name ASC";

                    $stmt = $conn->prepare($sql);
                    
                    if ($department) {
                        $stmt->bind_param("iis", $month, $year, $department);
                    } else {
                        $stmt->bind_param("ii", $month, $year);
                    }
                    
                    $stmt->execute();
                    $result = $stmt->get_result();

                    while ($row = $result->fetch_assoc()) {
                        echo "<tr>
                                <td>" . htmlspecialchars($row['emp_name']) . "</td>
                                <td>" . htmlspecialchars($row['department']) . "</td>
                                <td>" . htmlspecialchars($row['position']) . "</td>
                                <td>₱" . number_format($row['basic_salary'], 2) . "</td>
                                <td>₱" . number_format($row['net_pay'], 2) . "</td>
                                <td>" . date('M d, Y', strtotime($row['pay_date'])) . "</td>
                            </tr>";
                    }
                    $stmt->close();
                    ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        // Initialize payroll distribution chart
        const ctx = document.getElementById('payrollChart').getContext('2d');
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: ['Week 1', 'Week 2', 'Week 3', 'Week 4'],
                datasets: [{
                    label: 'Payroll Distribution',
                    data: <?= json_encode($weeks_data) ?>,
                    backgroundColor: 'rgba(46, 125, 50, 0.7)',
                    borderColor: '#2e7d32',
                    borderWidth: 1
                }]
            },
            options: {
                responsive: true,
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return '₱' + value.toLocaleString();
                            }
                        }
                    }
                },
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return '₱' + context.raw.toLocaleString();
                            }
                        }
                    }
                }
            }
        });

        // Filter application
        function applyFilters() {
            const month = document.getElementById('monthFilter').value;
            const year = document.getElementById('yearFilter').value;
            const dept = document.getElementById('deptFilter').value;
            window.location.href = `reports.php?month=${month}&year=${year}&department=${encodeURIComponent(dept)}`;
        }

        // Export functionality
        function exportReport(type) {
            // Implementation for export functionality
            alert('Exporting ' + type + ' report... (Implementation pending)');
        }
    </script>
</body>
</html>