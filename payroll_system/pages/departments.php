<?php
include '../config/db.php';
session_start();

if (!isset($_SESSION['user_id'])) {
  header("Location: login.php");
  exit;
}

// --- Variables ---
$edit_dept = null;
$edit_pos = null;

// --- DEPARTMENT CRUD ---
if (isset($_POST['add_dept'])) {
  $name = trim($_POST['dept_name']);
  if ($name) $conn->query("INSERT INTO departments (name) VALUES ('$name')");
}
if (isset($_POST['update_dept'])) {
  $id = intval($_POST['dept_id']);
  $name = trim($_POST['dept_name']);
  if ($id && $name) $conn->query("UPDATE departments SET name='$name' WHERE id=$id");
}
if (isset($_GET['delete_dept'])) {
  $id = intval($_GET['delete_dept']);
  $conn->query("DELETE FROM departments WHERE id=$id");
}
if (isset($_GET['edit_dept'])) {
  $edit_id = intval($_GET['edit_dept']);
  $edit_dept = $conn->query("SELECT * FROM departments WHERE id=$edit_id")->fetch_assoc();
}

// --- POSITION CRUD ---
if (isset($_POST['add_pos'])) {
  $dept_id = intval($_POST['department_id']);
  $name = trim($_POST['pos_name']);
  $salary = floatval($_POST['salary']);
  if ($dept_id && $name) $conn->query("INSERT INTO positions (department_id, name, salary) VALUES ($dept_id, '$name', $salary)");
}
if (isset($_POST['update_pos'])) {
  $id = intval($_POST['pos_id']);
  $name = trim($_POST['pos_name']);
  $dept_id = intval($_POST['department_id']);
  $salary = floatval($_POST['salary']);
  if ($id && $dept_id && $name)
    $conn->query("UPDATE positions SET name='$name', department_id=$dept_id, salary=$salary WHERE id=$id");
}
if (isset($_GET['delete_pos'])) {
  $id = intval($_GET['delete_pos']);
  $conn->query("DELETE FROM positions WHERE id=$id");
}
if (isset($_GET['edit_pos'])) {
  $edit_id = intval($_GET['edit_pos']);
  $edit_pos = $conn->query("
    SELECT positions.*, departments.name AS dept_name
    FROM positions
    JOIN departments ON positions.department_id = departments.id
    WHERE positions.id=$edit_id
  ")->fetch_assoc();
}

// --- FETCH ---
$departments = $conn->query("SELECT * FROM departments ORDER BY name ASC");
$positions = $conn->query("
  SELECT positions.*, departments.name AS dept_name
  FROM positions
  JOIN departments ON positions.department_id = departments.id
  ORDER BY departments.name, positions.name
");
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Departments & Positions - SDSC Payroll</title>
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
  background: white;
  padding: 1.5rem;
  border-radius: 0.5rem;
  box-shadow: var(--card-shadow);
  margin-bottom: 1rem;
  transition: box-shadow 0.3s ease;
}

.content-card:hover {
  box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
}

.toolbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 1rem;
  flex-wrap: wrap;
  gap: 1rem;
  background: var(--light);
  padding: 1rem;
  border-radius: 0.5rem;
}

.search-box {
  display: flex;
  gap: 10px;
  align-items: center;
}

.search-input {
  padding: 0.5rem 1rem;
  border: 1px solid var(--border);
  border-radius: 0.375rem;
  width: 250px;
  transition: all 0.2s ease-in-out;
  font-size: 0.875rem;
}

.search-input:focus {
  outline: none;
  border-color: var(--primary);
  box-shadow: 0 0 0 0.2rem rgba(30, 143, 74, 0.25);
}

.bulk-actions {
  display: flex;
  gap: 10px;
  align-items: center;
}

.checkbox-cell {
  width: 30px;
  text-align: center;
}

.tabs {
  display: flex;
  gap: 0.5rem;
  margin-bottom: 1.5rem;
  background: var(--light);
  padding: 0.5rem;
  border-radius: 0.5rem;
}
.tab {
  background: white;
  color: var(--primary);
  padding: 0.75rem 1.5rem;
  border-radius: 0.375rem;
  cursor: pointer;
  font-weight: 500;
  transition: all 0.2s ease-in-out;
  border: 1px solid var(--border);
}
.tab:hover {
  background: var(--light);
  transform: translateY(-1px);
}
.tab.active { 
  background: var(--primary);
  color: white;
  border-color: var(--primary);
}

.table-container { display: none; }
.table-container.active { display: block; }

input, select {
  padding: 8px;
  border: 1px solid var(--border);
  border-radius: 6px;
}

button, .btn {
  background: var(--primary);
  color: white;
  border: none;
  border-radius: 0.375rem;
  padding: 0.5rem 1rem;
  font-size: 0.875rem;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  transition: all 0.2s ease-in-out;
  text-decoration: none;
  font-weight: 500;
  box-shadow: 0 1px 3px rgba(0,0,0,0.12);
}

button:hover, .btn:hover { 
  background: var(--primary-dark); 
  transform: translateY(-1px);
  box-shadow: 0 4px 6px rgba(0,0,0,0.12);
}

button:active, .btn:active { 
  transform: translateY(0);
  box-shadow: 0 1px 3px rgba(0,0,0,0.12);
}

.btn-danger { 
  background: var(--danger);
}
.btn-danger:hover { 
  background: var(--danger-dark);
}

.btn-info { 
  background: var(--info);
}
.btn-info:hover { 
  background: var(--info-dark);
}

.btn-warning { 
  background: var(--warning); 
  color: #212529;
}
.btn-warning:hover { 
  background: var(--warning-dark);
}

.btn-secondary {
  background: var(--secondary);
}
.btn-secondary:hover {
  background: var(--secondary-dark);
}

a.action {
  text-decoration: none;
  color: white;
  padding: 0.375rem 0.75rem;
  border-radius: 0.375rem;
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  transition: all 0.2s ease-in-out;
  font-size: 0.875rem;
  font-weight: 500;
  box-shadow: 0 1px 3px rgba(0,0,0,0.12);
}

a.edit { 
  background: var(--info);
}
a.edit:hover { 
  background: var(--info-dark);
  transform: translateY(-1px);
  box-shadow: 0 4px 6px rgba(0,0,0,0.12);
}

a.delete { 
  background: var(--danger);
}
a.delete:hover { 
  background: var(--danger-dark);
  transform: translateY(-1px);
  box-shadow: 0 4px 6px rgba(0,0,0,0.12);
}

.table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  margin-top: 10px;
}

.table th, .table td {
  border: 1px solid #ddd;
  padding: 12px;
  text-align: left;
}

.table th {
  background: var(--primary);
  color: white;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
  transition: all 0.2s ease-in-out;
  padding: 0.75rem 1rem;
}

.table th:hover {
  background: var(--primary-dark);
}

.table th:first-child {
  border-top-left-radius: 0.375rem;
}

.table th:last-child {
  border-top-right-radius: 0.375rem;
}

.table tr:nth-child(even) { background-color: #f8f9fa; }
.table tr:hover { background-color: #f2f2f2; }

.table th:first-child,
.table td:first-child {
  border-left: 1px solid #ddd;
}

.table th:last-child,
.table td:last-child {
  border-right: 1px solid #ddd;
}

.table tr:first-child th {
  border-top: 1px solid #ddd;
}

.table tr:last-child td {
  border-bottom: 1px solid #ddd;
}

.sort-icon {
  margin-left: 5px;
  opacity: 0.5;
}

th.active-sort .sort-icon {
  opacity: 1;
}

.no-data {
  text-align: center;
  color: #777;
  padding: 20px;
  background: #f8f9fa;
  border-radius: 6px;
  margin: 10px 0;
}

.highlight {
  background-color: #fff3cd !important;
}

.toast {
  position: fixed;
  top: 1.25rem;
  right: 1.25rem;
  padding: 1rem 1.5rem;
  border-radius: 0.375rem;
  background: white;
  color: #212529;
  display: none;
  z-index: 1000;
  animation: slideIn 0.3s ease;
  box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
  border-left: 4px solid var(--primary);
  font-size: 0.875rem;
  max-width: 350px;
}

.toast.success {
  border-left-color: var(--success);
}

.toast.error {
  border-left-color: var(--danger);
}

.toast.warning {
  border-left-color: var(--warning);
}

@keyframes slideIn {
  from { 
    transform: translateX(100%); 
    opacity: 0; 
  }
  to { 
    transform: translateX(0); 
    opacity: 1; 
  }
}

@keyframes fadeOut {
  from { 
    transform: translateX(0); 
    opacity: 1; 
  }
  to { 
    transform: translateX(100%); 
    opacity: 0; 
  }
}
</style>
</head>
<body>
<?php include '../includes/sidebar.php'; ?>
<div class="main-area">
  <?php include '../includes/header.php'; ?>

  <section class="content">
    <div class="content-card">
      <h2>Manage Departments & Positions</h2>

      <div class="tabs">
        <div class="tab active" data-target="departments">Departments</div>
        <div class="tab" data-target="positions">Positions</div>
      </div>

      <!-- Departments -->
      <div id="departments" class="table-container active">
        <div class="toolbar">
          <div class="search-box">
            <input type="text" id="deptSearch" class="search-input" placeholder="Search departments...">
            <button class="btn btn-warning" onclick="resetDeptSearch()">
              <i class="fas fa-sync-alt"></i> Reset
            </button>
          </div>
          <div class="bulk-actions">
            <button id="selectAllDepts" class="btn btn-secondary">
              <i class="fas fa-check-square"></i> Select All
            </button>
            <button id="deleteSelectedDepts" class="btn btn-danger" disabled>
              <i class="fas fa-trash-alt"></i> Delete Selected
            </button>
          </div>
        </div>

        <?php if ($edit_dept): ?>
        <form method="POST" style="display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; align-items: center;">
          <input type="hidden" name="dept_id" value="<?= $edit_dept['id'] ?>">
          <input type="text" name="dept_name" value="<?= htmlspecialchars($edit_dept['name']) ?>" required
                 class="search-input" style="width:auto;" placeholder="Department name">
          <button type="submit" name="update_dept" class="btn">
            <i class="fas fa-save"></i> Update
          </button>
          <a href="departments.php" class="btn" style="background:#6c757d;">
            <i class="fas fa-times"></i> Cancel
          </a>
        </form>
        <?php else: ?>
        <form method="POST" style="display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; align-items: center;">
          <input type="text" name="dept_name" placeholder="Enter department name" required
                 class="search-input" style="width:auto;">
          <button type="submit" name="add_dept" class="btn">
            <i class="fas fa-plus"></i> Add Department
          </button>
        </form>
        <?php endif; ?>

        <table class="table" id="departmentsTable">
          <thead>
            <tr>
              <th class="checkbox-cell">
                <input type="checkbox" id="selectAllDeptCheckbox">
              </th>
              <th data-sort="id">ID <i class="fas fa-sort sort-icon"></i></th>
              <th data-sort="name">Department Name <i class="fas fa-sort sort-icon"></i></th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
          <?php if ($departments->num_rows > 0): ?>
            <?php while ($d = $departments->fetch_assoc()): ?>
              <tr>
                <td class="checkbox-cell">
                  <input type="checkbox" class="dept-checkbox" value="<?= $d['id'] ?>">
                </td>
                <td><?= $d['id'] ?></td>
                <td><?= htmlspecialchars($d['name']) ?></td>
                <td>
                  <a href="?edit_dept=<?= $d['id'] ?>" class="action edit">
                    <i class="fas fa-edit"></i> Edit
                  </a>
                  <a href="?delete_dept=<?= $d['id'] ?>" class="action delete" 
                     onclick="return confirm('Are you sure you want to delete this department?')">
                    <i class="fas fa-trash-alt"></i> Delete
                  </a>
                </td>
              </tr>
            <?php endwhile; ?>
          <?php else: ?>
            <tr><td colspan="4" class="no-data">
              <i class="fas fa-folder-open"></i> No departments found.
            </td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

      <!-- Positions -->
      <div id="positions" class="table-container">
        <div class="toolbar">
          <div class="search-box">
            <input type="text" id="posSearch" class="search-input" placeholder="Search positions...">
            <button class="btn btn-warning" onclick="resetPosSearch()">
              <i class="fas fa-sync-alt"></i> Reset
            </button>
          </div>
          <div class="bulk-actions">
            <button id="selectAllPos" class="btn btn-secondary">
              <i class="fas fa-check-square"></i> Select All
            </button>
            <button id="deleteSelectedPos" class="btn btn-danger" disabled>
              <i class="fas fa-trash-alt"></i> Delete Selected
            </button>
          </div>
        </div>

        <?php if ($edit_pos): ?>
        <form method="POST" style="display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; align-items: center;">
          <input type="hidden" name="pos_id" value="<?= $edit_pos['id'] ?>">
          <select name="department_id" required class="search-input" style="width:auto;">
            <option value="">Select Department</option>
            <?php
            $deptList = $conn->query("SELECT * FROM departments ORDER BY name ASC");
            while ($d = $deptList->fetch_assoc()):
              $sel = ($d['id'] == $edit_pos['department_id']) ? 'selected' : '';
              echo "<option value='{$d['id']}' $sel>".htmlspecialchars($d['name'])."</option>";
            endwhile;
            ?>
          </select>
          <input type="text" name="pos_name" value="<?= htmlspecialchars($edit_pos['name']) ?>" 
                 class="search-input" style="width:auto;" placeholder="Position name" required>
          <input type="number" name="salary" value="<?= $edit_pos['salary'] ?>" step="0.01" required
                 class="search-input" style="width:auto;" placeholder="Salary">
          <button type="submit" name="update_pos" class="btn">
            <i class="fas fa-save"></i> Update
          </button>
          <a href="departments.php" class="btn" style="background:#6c757d;">
            <i class="fas fa-times"></i> Cancel
          </a>
        </form>
        <?php else: ?>
        <form method="POST" style="display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; align-items: center;">
          <select name="department_id" required class="search-input" style="width:auto;">
            <option value="">Select Department</option>
            <?php
            $deptList = $conn->query("SELECT * FROM departments ORDER BY name ASC");
            while ($d = $deptList->fetch_assoc()):
              echo "<option value='{$d['id']}'>".htmlspecialchars($d['name'])."</option>";
            endwhile;
            ?>
          </select>
          <input type="text" name="pos_name" placeholder="Enter position name" required
                 class="search-input" style="width:auto;">
          <input type="number" name="salary" placeholder="Salary (₱)" step="0.01" required
                 class="search-input" style="width:auto;">
          <button type="submit" name="add_pos" class="btn">
            <i class="fas fa-plus"></i> Add Position
          </button>
        </form>
        <?php endif; ?>

        <table class="table" id="positionsTable">
          <thead>
            <tr>
              <th class="checkbox-cell">
                <input type="checkbox" id="selectAllPosCheckbox">
              </th>
              <th data-sort="id">ID <i class="fas fa-sort sort-icon"></i></th>
              <th data-sort="department">Department <i class="fas fa-sort sort-icon"></i></th>
              <th data-sort="position">Position <i class="fas fa-sort sort-icon"></i></th>
              <th data-sort="salary">Salary <i class="fas fa-sort sort-icon"></i></th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
          <?php if ($positions->num_rows > 0): ?>
            <?php while ($p = $positions->fetch_assoc()): ?>
              <tr>
                <td class="checkbox-cell">
                  <input type="checkbox" class="pos-checkbox" value="<?= $p['id'] ?>">
                </td>
                <td><?= $p['id'] ?></td>
                <td><?= htmlspecialchars($p['dept_name']) ?></td>
                <td><?= htmlspecialchars($p['name']) ?></td>
                <td>₱<?= number_format($p['salary'], 2) ?></td>
                <td>
                  <a href="?edit_pos=<?= $p['id'] ?>" class="action edit">
                    <i class="fas fa-edit"></i> Edit
                  </a>
                  <a href="?delete_pos=<?= $p['id'] ?>" class="action delete" 
                     onclick="return confirm('Are you sure you want to delete this position?')">
                    <i class="fas fa-trash-alt"></i> Delete
                  </a>
                </td>
              </tr>
            <?php endwhile; ?>
          <?php else: ?>
            <tr><td colspan="6" class="no-data">
              <i class="fas fa-folder-open"></i> No positions found.
            </td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<div id="toast" class="toast"></div>

<script>
// Tab switching
document.querySelectorAll('.tab').forEach(tab => {
  tab.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.table-container').forEach(c => c.classList.remove('active'));
    tab.classList.add('active');
    document.getElementById(tab.dataset.target).classList.add('active');
  });
});

// Toast notification
function showToast(message, type = 'success', duration = 3000) {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = 'toast ' + type;
  toast.style.display = 'block';
  toast.style.animation = 'slideIn 0.3s ease forwards';
  
  setTimeout(() => {
    toast.style.animation = 'fadeOut 0.3s ease forwards';
    setTimeout(() => {
      toast.style.display = 'none';
    }, 300);
  }, duration);
}

// Department functions
const deptSearch = document.getElementById('deptSearch');
const deptTable = document.getElementById('departmentsTable');
const selectAllDepts = document.getElementById('selectAllDepts');
const deleteSelectedDepts = document.getElementById('deleteSelectedDepts');
const selectAllDeptCheckbox = document.getElementById('selectAllDeptCheckbox');

function resetDeptSearch() {
  deptSearch.value = '';
  Array.from(deptTable.getElementsByTagName('tr')).forEach(row => {
    if (row.parentNode.tagName === 'TBODY') {
      row.style.display = '';
    }
  });
}

deptSearch.addEventListener('input', e => {
  const searchText = e.target.value.toLowerCase();
  Array.from(deptTable.getElementsByTagName('tr')).forEach(row => {
    if (row.parentNode.tagName === 'TBODY') {
      const text = row.textContent.toLowerCase();
      row.style.display = text.includes(searchText) ? '' : 'none';
    }
  });
});

selectAllDeptCheckbox.addEventListener('change', e => {
  const checkboxes = document.getElementsByClassName('dept-checkbox');
  Array.from(checkboxes).forEach(checkbox => {
    if (checkbox.closest('tr').style.display !== 'none') {
      checkbox.checked = e.target.checked;
    }
  });
  updateDeleteDeptButton();
});

function updateDeleteDeptButton() {
  const checkedBoxes = document.querySelectorAll('.dept-checkbox:checked').length;
  deleteSelectedDepts.disabled = checkedBoxes === 0;
}

document.querySelectorAll('.dept-checkbox').forEach(checkbox => {
  checkbox.addEventListener('change', updateDeleteDeptButton);
});

deleteSelectedDepts.addEventListener('click', () => {
  const selectedIds = Array.from(document.querySelectorAll('.dept-checkbox:checked'))
    .map(cb => cb.value);
  if (selectedIds.length && confirm(`Delete ${selectedIds.length} selected departments?`)) {
    // Implement bulk delete functionality
    showToast(`Deleted ${selectedIds.length} departments`);
  }
});

// Position functions
const posSearch = document.getElementById('posSearch');
const posTable = document.getElementById('positionsTable');
const selectAllPos = document.getElementById('selectAllPos');
const deleteSelectedPos = document.getElementById('deleteSelectedPos');
const selectAllPosCheckbox = document.getElementById('selectAllPosCheckbox');

function resetPosSearch() {
  posSearch.value = '';
  Array.from(posTable.getElementsByTagName('tr')).forEach(row => {
    if (row.parentNode.tagName === 'TBODY') {
      row.style.display = '';
    }
  });
}

posSearch.addEventListener('input', e => {
  const searchText = e.target.value.toLowerCase();
  Array.from(posTable.getElementsByTagName('tr')).forEach(row => {
    if (row.parentNode.tagName === 'TBODY') {
      const text = row.textContent.toLowerCase();
      row.style.display = text.includes(searchText) ? '' : 'none';
    }
  });
});

selectAllPosCheckbox.addEventListener('change', e => {
  const checkboxes = document.getElementsByClassName('pos-checkbox');
  Array.from(checkboxes).forEach(checkbox => {
    if (checkbox.closest('tr').style.display !== 'none') {
      checkbox.checked = e.target.checked;
    }
  });
  updateDeletePosButton();
});

function updateDeletePosButton() {
  const checkedBoxes = document.querySelectorAll('.pos-checkbox:checked').length;
  deleteSelectedPos.disabled = checkedBoxes === 0;
}

document.querySelectorAll('.pos-checkbox').forEach(checkbox => {
  checkbox.addEventListener('change', updateDeletePosButton);
});

deleteSelectedPos.addEventListener('click', () => {
  const selectedIds = Array.from(document.querySelectorAll('.pos-checkbox:checked'))
    .map(cb => cb.value);
  if (selectedIds.length && confirm(`Delete ${selectedIds.length} selected positions?`)) {
    // Implement bulk delete functionality
    showToast(`Deleted ${selectedIds.length} positions`);
  }
});

// Sorting functionality
function sortTable(table, column, asc = true) {
  const dirModifier = asc ? 1 : -1;
  const tBody = table.tBodies[0];
  const rows = Array.from(tBody.querySelectorAll('tr'));

  // Sort rows
  const sortedRows = rows.sort((a, b) => {
    let aColText = a.querySelector(`td:nth-child(${column + 1})`).textContent.trim();
    let bColText = b.querySelector(`td:nth-child(${column + 1})`).textContent.trim();

    // Handle numeric values
    if (!isNaN(aColText) && !isNaN(bColText)) {
      return (parseFloat(aColText) - parseFloat(bColText)) * dirModifier;
    }

    // Handle currency values
    if (aColText.startsWith('₱') && bColText.startsWith('₱')) {
      aColText = parseFloat(aColText.replace('₱', '').replace(',', ''));
      bColText = parseFloat(bColText.replace('₱', '').replace(',', ''));
      return (aColText - bColText) * dirModifier;
    }

    return aColText.localeCompare(bColText) * dirModifier;
  });

  // Remove existing rows
  while (tBody.firstChild) {
    tBody.removeChild(tBody.firstChild);
  }

  // Add sorted rows
  tBody.append(...sortedRows);

  // Update sort icons
  table.querySelectorAll('th').forEach(th => th.classList.remove('active-sort'));
  table.querySelector(`th:nth-child(${column + 1})`).classList.add('active-sort');
}

document.querySelectorAll('th[data-sort]').forEach(headerCell => {
  headerCell.addEventListener('click', () => {
    const table = headerCell.closest('table');
    const columnIndex = Array.from(headerCell.parentElement.children).indexOf(headerCell);
    const currentIsAsc = headerCell.classList.contains('active-sort');
    sortTable(table, columnIndex, !currentIsAsc);
  });
});
</script>
<?php include '../includes/footer.php'; ?>
</body>
</html>
