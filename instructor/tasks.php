<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_helper.php';
require_once __DIR__ . '/../config/activity_logger.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/export_helper.php';

requireAuth('instructor', '../login.php');
ensureGroupwareSchema($conn);

$instructorId = (int) $_SESSION['user_id'];
$instructorName = $_SESSION['full_name'] ?? 'Project Lead';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$errors = [];
$successMessage = $_SESSION['task_flash'] ?? '';
unset($_SESSION['task_flash']);
$pageError = '';
$teams = [];
$projects = [];
$tasks = [];
$stats = ['total' => 0, 'pending' => 0, 'in_progress' => 0, 'completed' => 0];
$allowedPriorities = ['low', 'medium', 'high'];
$allowedTaskStatuses = ['pending', 'in_progress', 'completed'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Session validation token failed. Please refresh the page and try again.';
    } elseif ($action === 'create_task') {
        $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
        $studentId = filter_input(INPUT_POST, 'assigned_to', FILTER_VALIDATE_INT);
        $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT) ?: null;
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $referenceUrl = validateReferenceUrl($_POST['reference_url'] ?? '');
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        $priority = (string) ($_POST['priority'] ?? 'medium');
        if (!in_array($priority, $allowedPriorities, true)) {
            $priority = 'medium';
        }

        if (!$teamId || $teamId < 1) {
            $errors[] = 'Please select a team workspace.';
        }
        if (!$studentId || $studentId < 1) {
            $errors[] = 'Please select a team member to assign this task to.';
        }
        if ($title === '') {
            $errors[] = 'Task title is required.';
        } elseif ((function_exists('mb_strlen') ? mb_strlen($title) : strlen($title)) > 150) {
            $errors[] = 'Task title must be 150 characters or fewer.';
        }
        if ($description === '') {
            $errors[] = 'Please provide a task description and acceptance criteria.';
        }
        if ($referenceUrl === false) {
            $errors[] = 'Please enter a valid http:// or https:// reference URL.';
        }

        $dateObject = DateTime::createFromFormat('!Y-m-d', $dueDate);
        if (!$dateObject || $dateObject->format('Y-m-d') !== $dueDate) {
            $errors[] = 'Please choose a valid deadline date.';
        } elseif ($dueDate < date('Y-m-d')) {
            $errors[] = 'Due date cannot be set in the past.';
        }

        if (!$errors) {
            try {
                $memberCheck = $conn->prepare("
                    SELECT COUNT(*)
                    FROM team_members tm
                    INNER JOIN users u ON u.id = tm.user_id
                    WHERE tm.team_id = :team_id
                      AND tm.user_id = :student_id
                      AND u.role = 'student'
                ");
                $memberCheck->execute([':team_id' => $teamId, ':student_id' => $studentId]);

                if ((int) $memberCheck->fetchColumn() !== 1) {
                    $errors[] = 'The selected member does not belong to this team workspace.';
                } else {
                    if ($projectId) {
                        $pCheck = $conn->prepare("SELECT COUNT(*) FROM projects WHERE id = ? AND team_id = ?");
                        $pCheck->execute([$projectId, $teamId]);
                        if ((int) $pCheck->fetchColumn() !== 1) {
                            $projectId = null;
                        }
                    }

                    $insertTask = $conn->prepare("
                        INSERT INTO tasks
                            (team_id, project_id, title, description, reference_url, assigned_to, created_by, due_date, status, priority)
                        VALUES
                            (:team_id, :project_id, :title, :description, :reference_url, :assigned_to, :created_by, :due_date, 'pending', :priority)
                    ");
                    $insertTask->execute([
                        ':team_id' => $teamId,
                        ':project_id' => $projectId,
                        ':title' => $title,
                        ':description' => $description,
                        ':reference_url' => $referenceUrl,
                        ':assigned_to' => $studentId,
                        ':created_by' => $instructorId,
                        ':due_date' => $dueDate,
                        ':priority' => $priority,
                    ]);

                    $newTaskId = (int) $conn->lastInsertId();

                    logActivity(
                        $conn,
                        $instructorId,
                        (int) $teamId,
                        'task_assigned',
                        "Assigned $priority-priority task: \"$title\"",
                        'task',
                        $newTaskId
                    );

                    $_SESSION['task_flash'] = 'Task successfully created and assigned to team member.';
                    header('Location: tasks.php');
                    exit;
                }
            } catch (PDOException $e) {
                error_log('GROUPWARE task creation error: ' . $e->getMessage());
                $errors[] = 'The task could not be saved. Please try again.';
            }
        }
    } elseif ($action === 'edit_task') {
        $taskId = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
        $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT) ?: null;
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        $priority = (string) ($_POST['priority'] ?? 'medium');
        $status = (string) ($_POST['status'] ?? 'pending');

        if (!$taskId || $taskId < 1) {
            $errors[] = 'Invalid task selected.';
        }
        if ($title === '' || strlen($title) > 150) {
            $errors[] = 'Task title is required (150 chars max).';
        }
        if ($description === '') {
            $errors[] = 'Task description is required.';
        }
        if (!in_array($priority, $allowedPriorities, true)) {
            $priority = 'medium';
        }
        if (!in_array($status, $allowedTaskStatuses, true)) {
            $status = 'pending';
        }
        $dateObject = DateTime::createFromFormat('!Y-m-d', $dueDate);
        if (!$dateObject || $dateObject->format('Y-m-d') !== $dueDate) {
            $errors[] = 'Please provide a valid due date.';
        }

        if (!$errors) {
            try {
                $existing = $conn->prepare("SELECT id, team_id FROM tasks WHERE id = ?");
                $existing->execute([$taskId]);
                $taskRow = $existing->fetch(PDO::FETCH_ASSOC);

                if (!$taskRow) {
                    $errors[] = 'Task not found.';
                } else {
                    if ($projectId) {
                        $pCheck = $conn->prepare("SELECT COUNT(*) FROM projects WHERE id = ? AND team_id = ?");
                        $pCheck->execute([$projectId, (int) $taskRow['team_id']]);
                        if ((int) $pCheck->fetchColumn() !== 1) {
                            $projectId = null;
                        }
                    }

                    $upd = $conn->prepare("
                        UPDATE tasks
                        SET title = ?, description = ?, due_date = ?, priority = ?, status = ?, project_id = ?
                        WHERE id = ?
                    ");
                    $upd->execute([$title, $description, $dueDate, $priority, $status, $projectId, $taskId]);

                    logActivity($conn, $instructorId, (int) $taskRow['team_id'], 'task_updated', "Updated task: \"$title\"", 'task', $taskId);
                    $_SESSION['task_flash'] = "Task \"$title\" updated successfully.";
                    header('Location: tasks.php');
                    exit;
                }
            } catch (PDOException $e) {
                error_log('GROUPWARE task edit error: ' . $e->getMessage());
                $errors[] = 'Could not update task.';
            }
        }
    } elseif ($action === 'delete_task') {
        $taskId = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
        if ($taskId && $taskId > 0) {
            try {
                $lookup = $conn->prepare("SELECT id, team_id, title FROM tasks WHERE id = ?");
                $lookup->execute([$taskId]);
                $taskRow = $lookup->fetch(PDO::FETCH_ASSOC);

                if ($taskRow) {
                    $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$taskId]);
                    logActivity($conn, $instructorId, (int) $taskRow['team_id'], 'task_deleted', "Deleted task: \"{$taskRow['title']}\"", 'task', $taskId);
                    $_SESSION['task_flash'] = "Task \"{$taskRow['title']}\" deleted.";
                    header('Location: tasks.php');
                    exit;
                }
            } catch (PDOException $e) {
                error_log('GROUPWARE task delete error: ' . $e->getMessage());
                $errors[] = 'Could not delete task.';
            }
        }
    }
}

// Filters
$filterTeam = isset($_GET['team_id']) ? (int) $_GET['team_id'] : 0;
$filterStatus = (string) ($_GET['status'] ?? 'all');
if (!in_array($filterStatus, array_merge(['all'], $allowedTaskStatuses), true)) {
    $filterStatus = 'all';
}
$filterPriority = (string) ($_GET['priority'] ?? 'all');
if (!in_array($filterPriority, array_merge(['all'], $allowedPriorities), true)) {
    $filterPriority = 'all';
}

try {
    $teams = $conn->query('SELECT id, team_name FROM teams ORDER BY team_name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $projects = $conn->query('SELECT id, team_id, name FROM projects ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

    $statsQuery = $conn->query("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'pending') AS pending,
            SUM(status = 'in_progress') AS in_progress,
            SUM(status = 'completed') AS completed
        FROM tasks
    ");
    $statsRow = $statsQuery->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach ($stats as $key => $value) {
        $stats[$key] = (int) ($statsRow[$key] ?? 0);
    }

    $sql = "SELECT
                t.id,
                t.team_id,
                t.project_id,
                t.title,
                t.description,
                t.reference_url,
                t.status,
                t.priority,
                t.due_date,
                t.created_at,
                tm.team_name,
                p.name AS project_name,
                assignee.full_name AS assignee_name,
                creator.full_name AS creator_name
            FROM tasks t
            INNER JOIN teams tm ON tm.id = t.team_id
            INNER JOIN users assignee ON assignee.id = t.assigned_to
            LEFT JOIN users creator ON creator.id = t.created_by
            LEFT JOIN projects p ON p.id = t.project_id
            WHERE 1 = 1";
    $params = [];

    if ($filterTeam > 0) {
        $sql .= ' AND t.team_id = :team_id';
        $params[':team_id'] = $filterTeam;
    }
    if ($filterStatus !== 'all') {
        $sql .= ' AND t.status = :status';
        $params[':status'] = $filterStatus;
    }
    if ($filterPriority !== 'all') {
        $sql .= ' AND t.priority = :priority';
        $params[':priority'] = $filterPriority;
    }

    $sql .= " ORDER BY
                CASE WHEN t.status = 'pending' THEN 0
                     WHEN t.status = 'in_progress' THEN 1
                     ELSE 2 END,
                FIELD(t.priority, 'high', 'medium', 'low'),
                t.due_date ASC,
                t.created_at DESC";

    $taskQuery = $conn->prepare($sql);
    $taskQuery->execute($params);
    $tasks = $taskQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('GROUPWARE instructor tasks page error: ' . $e->getMessage());
    $pageError = 'Failed to load task records.';
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = array_map(fn($t) => [
        $t['id'],
        $t['title'],
        $t['team_name'],
        $t['project_name'] ?? '',
        $t['assignee_name'],
        $t['priority'] ?? 'medium',
        $t['status'],
        $t['due_date'] ?? '',
        $t['reference_url'] ?? '',
    ], $tasks);
    outputCsvDownload('tasks_report.csv', ['ID', 'Title', 'Team', 'Project', 'Assignee', 'Priority', 'Status', 'Due Date', 'Reference Link'], $rows);
}

$today = date('Y-m-d');
$pageTitle = "Task Management";
$pageTitleHeader = "Tasks";
$activeNav = "tasks";
$rootUrl = "../";

include __DIR__ . "/../includes/layout_head.php";
?>

<div class="app-shell">
    <?php include __DIR__ . "/../includes/sidebar.php"; ?>

    <div class="app-main">
        <?php include __DIR__ . "/../includes/topbar.php"; ?>

        <main class="app-content">
            <div class="page-header">
                <div>
                    <h1 class="page-title">Task Management &amp; Delegation</h1>
                    <p class="page-subtitle">Assign deliverables with priority levels, link them to projects, and edit or monitor progress.</p>
                </div>
                <div class="page-actions">
                    <a href="tasks.php?team_id=<?php echo $filterTeam; ?>&status=<?php echo urlencode($filterStatus); ?>&priority=<?php echo urlencode($filterPriority); ?>&export=csv" class="btn btn-secondary">Export CSV</a>
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print</button>
                    <a href="projects.php" class="btn btn-secondary">Manage Projects</a>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <span><?php echo htmlspecialchars($successMessage); ?></span>
                </div>
            <?php endif; ?>

            <?php foreach ($errors as $error): ?>
                <div class="alert alert-danger" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endforeach; ?>

            <!-- Task Statistics Grid -->
            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">Total Assigned Tasks</span>
                    <div class="stat-value"><?php echo $stats['total']; ?></div>
                    <div class="stat-trend">Across all active workspaces</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Pending</span>
                    <div class="stat-value" style="color: var(--warning);"><?php echo $stats['pending']; ?></div>
                    <div class="stat-trend">Awaiting member kickoff</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">In Progress</span>
                    <div class="stat-value" style="color: var(--primary);"><?php echo $stats['in_progress']; ?></div>
                    <div class="stat-trend">Active development</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Completed</span>
                    <div class="stat-value" style="color: var(--success);"><?php echo $stats['completed']; ?></div>
                    <div class="stat-trend">Finished deliverables</div>
                </div>
            </section>

            <!-- Columns: Create Task Form & Task Monitoring List -->
            <div class="grid-1-2">
                <!-- Create Task Form -->
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Create &amp; Assign Task</h3>
                            <p class="card-subtitle">Select team, priority, project, and assignee</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <?php if (empty($teams)): ?>
                            <div class="empty-state">
                                <h4 class="empty-state-title">No teams available</h4>
                                <p class="empty-state-text">Create a team workspace first before assigning tasks.</p>
                            </div>
                        <?php else: ?>
                            <form method="POST" action="tasks.php" autocomplete="off">
                                <input type="hidden" name="action" value="create_task">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">

                                <div class="form-group">
                                    <label for="team_id" class="form-label">Team Workspace</label>
                                    <select name="team_id" id="team_id" class="form-select" required>
                                        <option value="">Select team workspace...</option>
                                        <?php foreach ($teams as $team): ?>
                                            <option value="<?php echo (int) $team['id']; ?>" <?php echo (isset($teamId) && (int) $teamId === (int) $team['id']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($team['team_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="project_id" class="form-label">Project (Optional)</label>
                                    <select name="project_id" id="project_id" class="form-select">
                                        <option value="">No specific project</option>
                                        <?php foreach ($projects as $proj): ?>
                                            <option value="<?php echo (int) $proj['id']; ?>" data-team="<?php echo (int) $proj['team_id']; ?>">
                                                <?php echo htmlspecialchars($proj['name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="assigned_to" class="form-label">Assignee</label>
                                    <select name="assigned_to" id="assigned_to" class="form-select" required disabled>
                                        <option value="">Select team workspace first</option>
                                    </select>
                                    <span class="form-hint" id="student-help">Only members enrolled in the selected workspace can be assigned.</span>
                                </div>

                                <div class="form-group">
                                    <label for="title" class="form-label">Task Title</label>
                                    <input
                                        type="text"
                                        id="title"
                                        name="title"
                                        class="form-control"
                                        maxlength="150"
                                        required
                                        value="<?php echo htmlspecialchars($_POST['title'] ?? ''); ?>"
                                        placeholder="e.g. Implement JWT refresh middleware"
                                    >
                                </div>

                                <div class="form-group">
                                    <label for="description" class="form-label">Description &amp; Acceptance Criteria</label>
                                    <textarea
                                        id="description"
                                        name="description"
                                        class="form-textarea"
                                        required
                                        placeholder="Specific implementation details, requirements, and deliverables..."
                                    ><?php echo htmlspecialchars($_POST['description'] ?? ''); ?></textarea>
                                </div>

                                <div class="form-group">
                                    <label for="reference_url" class="form-label">Reference Link (Optional)</label>
                                    <input
                                        type="url"
                                        id="reference_url"
                                        name="reference_url"
                                        class="form-control"
                                        maxlength="500"
                                        placeholder="https://docs.google.com/... or https://github.com/..."
                                        value="<?php echo htmlspecialchars($_POST['reference_url'] ?? ''); ?>"
                                    >
                                </div>

                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                                    <div class="form-group">
                                        <label for="priority" class="form-label">Priority</label>
                                        <select name="priority" id="priority" class="form-select">
                                            <option value="low">Low</option>
                                            <option value="medium" selected>Medium</option>
                                            <option value="high">High</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label for="due_date" class="form-label">Due Date</label>
                                        <input
                                            type="date"
                                            id="due_date"
                                            name="due_date"
                                            class="form-control"
                                            min="<?php echo htmlspecialchars($today); ?>"
                                            required
                                            value="<?php echo htmlspecialchars($_POST['due_date'] ?? ''); ?>"
                                        >
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-primary btn-lg" style="width: 100%; margin-top: 6px;">
                                    Create and Assign Task
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Task Monitoring Table & Filters -->
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Task Monitoring</h3>
                            <p class="card-subtitle">Filter, edit, and track deliverables across teams</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <!-- Filters -->
                        <form method="GET" action="tasks.php" style="display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 20px;">
                            <div style="flex: 1; min-width: 140px;">
                                <label for="filter-team" class="form-label">Team</label>
                                <select name="team_id" id="filter-team" class="form-select">
                                    <option value="0">All Workspaces</option>
                                    <?php foreach ($teams as $team): ?>
                                        <option value="<?php echo (int) $team['id']; ?>" <?php echo $filterTeam === (int) $team['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($team['team_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div style="flex: 1; min-width: 120px;">
                                <label for="filter-status" class="form-label">Status</label>
                                <select name="status" id="filter-status" class="form-select">
                                    <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                                    <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="in_progress" <?php echo $filterStatus === 'in_progress' ? 'selected' : ''; ?>>In Progress</option>
                                    <option value="completed" <?php echo $filterStatus === 'completed' ? 'selected' : ''; ?>>Completed</option>
                                </select>
                            </div>

                            <div style="flex: 1; min-width: 120px;">
                                <label for="filter-priority" class="form-label">Priority</label>
                                <select name="priority" id="filter-priority" class="form-select">
                                    <option value="all" <?php echo $filterPriority === 'all' ? 'selected' : ''; ?>>All Priorities</option>
                                    <option value="high" <?php echo $filterPriority === 'high' ? 'selected' : ''; ?>>High</option>
                                    <option value="medium" <?php echo $filterPriority === 'medium' ? 'selected' : ''; ?>>Medium</option>
                                    <option value="low" <?php echo $filterPriority === 'low' ? 'selected' : ''; ?>>Low</option>
                                </select>
                            </div>

                            <button type="submit" class="btn btn-secondary btn-sm" style="height: 38px;">Apply</button>
                            <a href="tasks.php" class="btn btn-ghost btn-sm" style="height: 38px;">Reset</a>
                        </form>

                        <!-- Tasks Table -->
                        <?php if (!empty($tasks)): ?>
                            <div class="table-container">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Task Details</th>
                                            <th>Assignee</th>
                                            <th>Priority</th>
                                            <th>Due Date</th>
                                            <th>Status</th>
                                            <th style="text-align: right;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($tasks as $task): ?>
                                            <?php
                                                $status = (string) $task['status'];
                                                $priority = (string) ($task['priority'] ?? 'medium');
                                                $due = $task['due_date'] ? date('M j, Y', strtotime($task['due_date'])) : 'Not set';
                                                $isOverdue = $task['due_date'] && $task['due_date'] < $today && $status !== 'completed';
                                            ?>
                                            <tr>
                                                <td>
                                                    <div style="font-weight: 600; color: var(--text-primary); margin-bottom: 2px;">
                                                        <?php echo htmlspecialchars($task['title']); ?>
                                                    </div>
                                                    <div style="font-size: 0.78rem; color: var(--text-muted); max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                                        <?php echo htmlspecialchars($task['description']); ?>
                                                    </div>
                                                    <?php if (!empty($task['project_name'])): ?>
                                                        <span class="badge-role" style="margin-top: 4px; font-size: 0.68rem;">
                                                            <?php echo htmlspecialchars($task['project_name']); ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div style="font-size: 0.84rem; color: var(--text-primary); font-weight: 500;">
                                                        <?php echo htmlspecialchars($task['assignee_name']); ?>
                                                    </div>
                                                    <div style="font-size: 0.72rem; color: var(--text-muted);">
                                                        <?php echo htmlspecialchars($task['team_name']); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="priority-badge priority-<?php echo htmlspecialchars($priority); ?>">
                                                        <?php echo ucfirst(htmlspecialchars($priority)); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span style="font-size: 0.82rem; color: <?php echo $isOverdue ? 'var(--danger)' : 'var(--text-secondary)'; ?>; font-weight: <?php echo $isOverdue ? '700' : '500'; ?>;">
                                                        <?php echo htmlspecialchars($due); ?>
                                                        <?php if ($isOverdue): ?><br><span style="color: var(--danger); font-size: 0.72rem;">Overdue</span><?php endif; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="status-badge status-<?php echo htmlspecialchars($status); ?>">
                                                        <?php echo ucwords(str_replace('_', ' ', htmlspecialchars($status))); ?>
                                                    </span>
                                                </td>
                                                <td style="text-align: right; white-space: nowrap;">
                                                    <button
                                                        type="button"
                                                        class="btn btn-secondary btn-sm edit-task-btn"
                                                        data-id="<?php echo (int) $task['id']; ?>"
                                                        data-team-id="<?php echo (int) $task['team_id']; ?>"
                                                        data-project-id="<?php echo (int) ($task['project_id'] ?? 0); ?>"
                                                        data-title="<?php echo htmlspecialchars($task['title']); ?>"
                                                        data-description="<?php echo htmlspecialchars($task['description']); ?>"
                                                        data-due-date="<?php echo htmlspecialchars($task['due_date']); ?>"
                                                        data-priority="<?php echo htmlspecialchars($priority); ?>"
                                                        data-status="<?php echo htmlspecialchars($status); ?>"
                                                    >
                                                        Edit
                                                    </button>
                                                    <form method="POST" action="tasks.php" style="display: inline;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                        <input type="hidden" name="action" value="delete_task">
                                                        <input type="hidden" name="task_id" value="<?php echo (int) $task['id']; ?>">
                                                        <button
                                                            type="submit"
                                                            class="btn btn-danger btn-sm"
                                                            data-confirm="Delete task &quot;<?php echo htmlspecialchars($task['title']); ?>&quot;?"
                                                        >
                                                            Delete
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <h4 class="empty-state-title">No tasks found</h4>
                                <p class="empty-state-text">No tasks match your filter criteria.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<!-- Edit Task Modal -->
<div class="modal-backdrop" id="edit-task-modal" role="dialog" aria-modal="true">
    <div class="modal-dialog" style="max-width: 520px;">
        <div class="modal-header">
            <h3 class="modal-title">Edit Task</h3>
            <button type="button" class="modal-close-btn" id="close-edit-task-modal">&times;</button>
        </div>
        <form method="POST" action="tasks.php">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="edit_task">
            <input type="hidden" name="task_id" id="edit-task-id">

            <div class="modal-body">
                <div class="form-group">
                    <label for="edit-task-title" class="form-label">Task Title</label>
                    <input type="text" name="title" id="edit-task-title" class="form-control" maxlength="150" required>
                </div>

                <div class="form-group">
                    <label for="edit-task-project" class="form-label">Project (Optional)</label>
                    <select name="project_id" id="edit-task-project" class="form-select">
                        <option value="">No specific project</option>
                        <?php foreach ($projects as $proj): ?>
                            <option value="<?php echo (int) $proj['id']; ?>" data-team="<?php echo (int) $proj['team_id']; ?>">
                                <?php echo htmlspecialchars($proj['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="edit-task-desc" class="form-label">Description</label>
                    <textarea name="description" id="edit-task-desc" class="form-textarea" required></textarea>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="edit-task-priority" class="form-label">Priority</label>
                        <select name="priority" id="edit-task-priority" class="form-select">
                            <option value="low">Low</option>
                            <option value="medium">Medium</option>
                            <option value="high">High</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="edit-task-status" class="form-label">Status</label>
                        <select name="status" id="edit-task-status" class="form-select">
                            <option value="pending">Pending</option>
                            <option value="in_progress">In Progress</option>
                            <option value="completed">Completed</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="edit-task-due" class="form-label">Due Date</label>
                        <input type="date" name="due_date" id="edit-task-due" class="form-control" required>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancel-edit-task-modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const teamSelect = document.getElementById('team_id');
    const studentSelect = document.getElementById('assigned_to');
    const projectSelect = document.getElementById('project_id');
    const helpText = document.getElementById('student-help');

    function filterProjectsByTeam(selectEl, teamId) {
        if (!selectEl) return;
        Array.from(selectEl.options).forEach((opt) => {
            const optTeam = opt.getAttribute('data-team');
            if (!optTeam) return;
            const visible = !teamId || optTeam === String(teamId);
            opt.hidden = !visible;
            if (!visible && opt.selected) selectEl.value = '';
        });
    }

    if (teamSelect && studentSelect) {
        async function loadTeamStudents() {
            const teamId = teamSelect.value;
            filterProjectsByTeam(projectSelect, teamId);
            studentSelect.innerHTML = '';
            studentSelect.disabled = true;

            if (!teamId) {
                studentSelect.add(new Option('Select team workspace first', ''));
                if (helpText) helpText.textContent = 'Only members belonging to the selected team can be assigned.';
                return;
            }

            studentSelect.add(new Option('Loading members...', ''));
            if (helpText) helpText.textContent = 'Querying workspace members...';

            try {
                const response = await fetch('get_team_students.php?team_id=' + encodeURIComponent(teamId), {
                    headers: { 'Accept': 'application/json' }
                });
                const data = await response.json();
                studentSelect.innerHTML = '';

                if (!response.ok || !data.success) {
                    throw new Error(data.message || 'Could not load team members.');
                }

                if (!data.students.length) {
                    studentSelect.add(new Option('No members in this team', ''));
                    if (helpText) helpText.textContent = 'Onboard members to this team before assigning tasks.';
                    return;
                }

                studentSelect.add(new Option('Choose a team member...', ''));
                data.students.forEach((student) => {
                    const option = new Option(student.full_name + ' (' + student.email + ')', student.id);
                    studentSelect.add(option);
                });
                studentSelect.disabled = false;
                if (helpText) helpText.textContent = data.students.length + ' collaborator(s) available for task assignment.';
            } catch (error) {
                studentSelect.innerHTML = '';
                studentSelect.add(new Option('Unable to load team members', ''));
                if (helpText) helpText.textContent = error.message;
            }
        }

        teamSelect.addEventListener('change', loadTeamStudents);
        if (teamSelect.value) loadTeamStudents();
    }

    // Edit Task Modal
    const modal = document.getElementById('edit-task-modal');
    if (modal) {
        const close = () => modal.classList.remove('show');
        const editProjectSelect = document.getElementById('edit-task-project');

        document.querySelectorAll('.edit-task-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                const teamId = btn.getAttribute('data-team-id');
                filterProjectsByTeam(editProjectSelect, teamId);
                document.getElementById('edit-task-id').value = btn.getAttribute('data-id');
                document.getElementById('edit-task-title').value = btn.getAttribute('data-title');
                document.getElementById('edit-task-desc').value = btn.getAttribute('data-description');
                document.getElementById('edit-task-due').value = btn.getAttribute('data-due-date');
                document.getElementById('edit-task-priority').value = btn.getAttribute('data-priority');
                document.getElementById('edit-task-status').value = btn.getAttribute('data-status');
                const pid = btn.getAttribute('data-project-id');
                editProjectSelect.value = pid && pid !== '0' ? pid : '';
                modal.classList.add('show');
            });
        });

        document.getElementById('close-edit-task-modal')?.addEventListener('click', close);
        document.getElementById('cancel-edit-task-modal')?.addEventListener('click', close);
        modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
    }
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
