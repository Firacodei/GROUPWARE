<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../config/activity_logger.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('instructor', '../login.php');
ensureGroupwareSchema($conn);

$instructorId = (int) $_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$successMessage = $_SESSION['project_flash'] ?? '';
unset($_SESSION['project_flash']);
$errors = [];

$allowedStatuses = ['planning', 'active', 'completed', 'on_hold'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Session validation failed. Please refresh and try again.';
    } elseif ($action === 'create_project' || $action === 'update_project') {
        $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT);
        $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $status = (string) ($_POST['status'] ?? 'active');
        $deadline = trim((string) ($_POST['deadline'] ?? ''));

        if (!$teamId || $teamId < 1) {
            $errors[] = 'Please select a team workspace.';
        }
        if ($name === '' || strlen($name) > 150) {
            $errors[] = 'Project name is required (150 characters or fewer).';
        }
        if ($description === '') {
            $errors[] = 'Please provide a project description.';
        }
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'active';
        }
        if ($deadline !== '') {
            $dObj = DateTime::createFromFormat('!Y-m-d', $deadline);
            if (!$dObj || $dObj->format('Y-m-d') !== $deadline) {
                $errors[] = 'Please enter a valid deadline date.';
            }
        } else {
            $deadline = null;
        }

        if (!$errors) {
            try {
                if ($action === 'create_project') {
                    $stmt = $conn->prepare("
                        INSERT INTO projects (team_id, name, description, status, deadline, created_by)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$teamId, $name, $description, $status, $deadline, $instructorId]);
                    $newId = (int) $conn->lastInsertId();

                    logActivity($conn, $instructorId, $teamId, 'project_created', "Created project: \"$name\"", 'project', $newId);
                    $_SESSION['project_flash'] = "Project \"$name\" created successfully.";
                } else {
                    if (!$projectId || $projectId < 1) {
                        $errors[] = 'Invalid project ID.';
                    } else {
                        $stmt = $conn->prepare("
                            UPDATE projects
                            SET team_id = ?, name = ?, description = ?, status = ?, deadline = ?
                            WHERE id = ?
                        ");
                        $stmt->execute([$teamId, $name, $description, $status, $deadline, $projectId]);

                        logActivity($conn, $instructorId, $teamId, 'project_updated', "Updated project: \"$name\"", 'project', $projectId);
                        $_SESSION['project_flash'] = "Project \"$name\" updated successfully.";
                    }
                }

                if (!$errors) {
                    header('Location: projects.php');
                    exit;
                }
            } catch (PDOException $e) {
                error_log("Project save error: " . $e->getMessage());
                $errors[] = 'Could not save project details. Please try again.';
            }
        }
    } elseif ($action === 'delete_project') {
        $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT);
        if (!$projectId || $projectId < 1) {
            $errors[] = 'Invalid project selected.';
        } else {
            try {
                $lookup = $conn->prepare("SELECT id, name, team_id FROM projects WHERE id = ?");
                $lookup->execute([$projectId]);
                $proj = $lookup->fetch(PDO::FETCH_ASSOC);

                if ($proj) {
                    $conn->beginTransaction();
                    $conn->prepare("UPDATE tasks SET project_id = NULL WHERE project_id = ?")->execute([$projectId]);
                    $conn->prepare("DELETE FROM projects WHERE id = ?")->execute([$projectId]);
                    $conn->commit();

                    logActivity($conn, $instructorId, (int) $proj['team_id'], 'project_deleted', "Deleted project: \"{$proj['name']}\"", 'project', $projectId);
                    $_SESSION['project_flash'] = "Project \"{$proj['name']}\" deleted.";
                    header('Location: projects.php');
                    exit;
                }
            } catch (PDOException $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log("Project delete error: " . $e->getMessage());
                $errors[] = 'Could not delete project.';
            }
        }
    }
}

$filterTeam = isset($_GET['team_id']) ? (int) $_GET['team_id'] : 0;
$filterStatus = (string) ($_GET['status'] ?? 'all');
if (!in_array($filterStatus, array_merge(['all'], $allowedStatuses), true)) {
    $filterStatus = 'all';
}

$teams = [];
$projects = [];
$stats = ['total' => 0, 'active' => 0, 'completed' => 0, 'planning' => 0];

try {
    $teams = $conn->query("SELECT id, team_name FROM teams ORDER BY team_name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $statRow = $conn->query("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'active') AS active,
            SUM(status = 'completed') AS completed,
            SUM(status = 'planning') AS planning
        FROM projects
    ")->fetch(PDO::FETCH_ASSOC);
    if ($statRow) {
        $stats['total'] = (int) $statRow['total'];
        $stats['active'] = (int) ($statRow['active'] ?? 0);
        $stats['completed'] = (int) ($statRow['completed'] ?? 0);
        $stats['planning'] = (int) ($statRow['planning'] ?? 0);
    }

    $sql = "
        SELECT p.*, t.team_name, u.full_name AS creator_name,
               (SELECT COUNT(*) FROM tasks WHERE project_id = p.id) AS total_tasks,
               (SELECT COUNT(*) FROM tasks WHERE project_id = p.id AND status = 'completed') AS completed_tasks,
               (SELECT COUNT(*) FROM team_members WHERE team_id = p.team_id) AS member_count
        FROM projects p
        LEFT JOIN teams t ON p.team_id = t.id
        LEFT JOIN users u ON p.created_by = u.id
        WHERE 1 = 1
    ";
    $params = [];

    if ($filterTeam > 0) {
        $sql .= " AND p.team_id = :team_id";
        $params[':team_id'] = $filterTeam;
    }
    if ($filterStatus !== 'all') {
        $sql .= " AND p.status = :status";
        $params[':status'] = $filterStatus;
    }

    $sql .= " ORDER BY p.created_at DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Projects load error: " . $e->getMessage());
}

$pageTitle = "Projects";
$pageTitleHeader = "Projects";
$activeNav = "projects";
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
                    <h1 class="page-title">Projects &amp; Milestones</h1>
                    <p class="page-subtitle">Organize team initiatives, set deadlines, and monitor task-linked delivery progress.</p>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <span><?php echo htmlspecialchars($successMessage); ?></span>
                </div>
            <?php endif; ?>

            <?php foreach ($errors as $err): ?>
                <div class="alert alert-danger" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                    <span><?php echo htmlspecialchars($err); ?></span>
                </div>
            <?php endforeach; ?>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">Total Projects</span>
                    <div class="stat-value"><?php echo $stats['total']; ?></div>
                    <div class="stat-trend">Across all teams</div>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Active</span>
                    <div class="stat-value" style="color: var(--primary);"><?php echo $stats['active']; ?></div>
                    <div class="stat-trend">In execution</div>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Planning</span>
                    <div class="stat-value" style="color: #C084FC;"><?php echo $stats['planning']; ?></div>
                    <div class="stat-trend">Scoping phase</div>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Completed</span>
                    <div class="stat-value" style="color: var(--success);"><?php echo $stats['completed']; ?></div>
                    <div class="stat-trend">Delivered projects</div>
                </div>
            </section>

            <div class="grid-1-2">
                <!-- Create Project Form -->
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Create Project</h3>
                            <p class="card-subtitle">Launch a new project for a workspace team</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <?php if (empty($teams)): ?>
                            <div class="empty-state">
                                <h4 class="empty-state-title">No teams available</h4>
                                <p class="empty-state-text">Ask an admin to create a team workspace first.</p>
                            </div>
                        <?php else: ?>
                            <form method="POST" action="projects.php">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                <input type="hidden" name="action" value="create_project">

                                <div class="form-group">
                                    <label for="team_id" class="form-label">Team Workspace</label>
                                    <select name="team_id" id="team_id" class="form-select" required>
                                        <option value="">Select workspace...</option>
                                        <?php foreach ($teams as $t): ?>
                                            <option value="<?php echo (int) $t['id']; ?>"><?php echo htmlspecialchars($t['team_name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="name" class="form-label">Project Name</label>
                                    <input type="text" id="name" name="name" class="form-control" maxlength="150" placeholder="e.g. Q4 API Gateway Migration" required>
                                </div>

                                <div class="form-group">
                                    <label for="description" class="form-label">Description &amp; Goals</label>
                                    <textarea id="description" name="description" class="form-textarea" placeholder="Outline project scope, milestones, and deliverables..." required></textarea>
                                </div>

                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                                    <div class="form-group">
                                        <label for="status" class="form-label">Status</label>
                                        <select name="status" id="status" class="form-select">
                                            <option value="planning">Planning</option>
                                            <option value="active" selected>Active</option>
                                            <option value="on_hold">On Hold</option>
                                            <option value="completed">Completed</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label for="deadline" class="form-label">Target Deadline</label>
                                        <input type="date" id="deadline" name="deadline" class="form-control">
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-primary btn-lg" style="width: 100%; margin-top: 6px;">
                                    Create Project
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Projects List -->
                <div style="display: flex; flex-direction: column; gap: 18px;">
                    <div class="card">
                        <div class="card-body" style="padding: 16px 20px;">
                            <form method="GET" action="projects.php" style="display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap;">
                                <div style="flex: 1; min-width: 160px;">
                                    <label for="filter-team" class="form-label">Workspace</label>
                                    <select name="team_id" id="filter-team" class="form-select">
                                        <option value="0">All Teams</option>
                                        <?php foreach ($teams as $t): ?>
                                            <option value="<?php echo (int) $t['id']; ?>" <?php echo $filterTeam === (int) $t['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($t['team_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div style="flex: 1; min-width: 140px;">
                                    <label for="filter-status" class="form-label">Status</label>
                                    <select name="status" id="filter-status" class="form-select">
                                        <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                                        <option value="planning" <?php echo $filterStatus === 'planning' ? 'selected' : ''; ?>>Planning</option>
                                        <option value="active" <?php echo $filterStatus === 'active' ? 'selected' : ''; ?>>Active</option>
                                        <option value="on_hold" <?php echo $filterStatus === 'on_hold' ? 'selected' : ''; ?>>On Hold</option>
                                        <option value="completed" <?php echo $filterStatus === 'completed' ? 'selected' : ''; ?>>Completed</option>
                                    </select>
                                </div>
                                <button type="submit" class="btn btn-secondary btn-sm" style="height: 38px;">Apply</button>
                                <a href="projects.php" class="btn btn-ghost btn-sm" style="height: 38px;">Reset</a>
                            </form>
                        </div>
                    </div>

                    <?php if (!empty($projects)): ?>
                        <?php foreach ($projects as $proj): ?>
                            <?php
                                $totalTasks = (int) $proj['total_tasks'];
                                $doneTasks = (int) $proj['completed_tasks'];
                                $progress = $totalTasks > 0 ? round(($doneTasks / $totalTasks) * 100) : ($proj['status'] === 'completed' ? 100 : 0);
                            ?>
                            <article class="card" style="padding: 22px;">
                                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: wrap; margin-bottom: 10px;">
                                    <div>
                                        <h3 style="font-size: 1.12rem; font-weight: 700; color: var(--text-primary); margin-bottom: 4px;">
                                            <?php echo htmlspecialchars($proj['name']); ?>
                                        </h3>
                                        <div style="font-size: 0.78rem; color: var(--text-muted); display: flex; gap: 8px; flex-wrap: wrap;">
                                            <span>Team: <strong><?php echo htmlspecialchars($proj['team_name'] ?? 'Workspace'); ?></strong></span>
                                            <span>&bull;</span>
                                            <span><?php echo (int) $proj['member_count']; ?> member(s)</span>
                                            <span>&bull;</span>
                                            <span>Deadline: <?php echo $proj['deadline'] ? date('M j, Y', strtotime($proj['deadline'])) : 'Not set'; ?></span>
                                        </div>
                                    </div>
                                    <span class="status-badge status-<?php echo htmlspecialchars($proj['status']); ?>">
                                        <?php echo ucwords(str_replace('_', ' ', htmlspecialchars($proj['status']))); ?>
                                    </span>
                                </div>

                                <p style="font-size: 0.86rem; color: var(--text-secondary); line-height: 1.55; margin-bottom: 16px;">
                                    <?php echo nl2br(htmlspecialchars($proj['description'])); ?>
                                </p>

                                <div style="margin-bottom: 16px;">
                                    <div style="display: flex; justify-content: space-between; font-size: 0.78rem; margin-bottom: 6px;">
                                        <span style="color: var(--text-secondary);">Progress (<?php echo $doneTasks; ?> / <?php echo $totalTasks; ?> linked tasks)</span>
                                        <strong style="color: var(--text-primary);"><?php echo $progress; ?>%</strong>
                                    </div>
                                    <div class="progress-bar-wrap">
                                        <div class="progress-bar-fill <?php echo $progress >= 100 ? 'green' : 'blue'; ?>" style="width: <?php echo $progress; ?>%;"></div>
                                    </div>
                                </div>

                                <div style="display: flex; gap: 8px; flex-wrap: wrap; padding-top: 12px; border-top: 1px solid var(--border);">
                                    <a href="tasks.php?team_id=<?php echo (int) $proj['team_id']; ?>" class="btn btn-secondary btn-sm">View Tasks</a>
                                    <button
                                        type="button"
                                        class="btn btn-secondary btn-sm edit-project-btn"
                                        data-id="<?php echo (int) $proj['id']; ?>"
                                        data-team-id="<?php echo (int) $proj['team_id']; ?>"
                                        data-name="<?php echo htmlspecialchars($proj['name']); ?>"
                                        data-description="<?php echo htmlspecialchars($proj['description']); ?>"
                                        data-status="<?php echo htmlspecialchars($proj['status']); ?>"
                                        data-deadline="<?php echo htmlspecialchars($proj['deadline'] ?? ''); ?>"
                                    >
                                        Edit
                                    </button>
                                    <form method="POST" action="projects.php" style="display: inline; margin-left: auto;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                        <input type="hidden" name="action" value="delete_project">
                                        <input type="hidden" name="project_id" value="<?php echo (int) $proj['id']; ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" data-confirm="Delete project &quot;<?php echo htmlspecialchars($proj['name']); ?>&quot;? Linked tasks will be kept.">
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="card">
                            <div class="empty-state">
                                <h4 class="empty-state-title">No projects created yet</h4>
                                <p class="empty-state-text">Create a project on the left to organize team tasks and track milestones.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<!-- Edit Project Modal -->
<div class="modal-backdrop" id="edit-project-modal" role="dialog" aria-modal="true">
    <div class="modal-dialog" style="max-width: 520px;">
        <div class="modal-header">
            <h3 class="modal-title">Edit Project</h3>
            <button type="button" class="modal-close-btn" id="close-edit-project-modal">&times;</button>
        </div>
        <form method="POST" action="projects.php">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="update_project">
            <input type="hidden" name="project_id" id="edit-proj-id">

            <div class="modal-body">
                <div class="form-group">
                    <label for="edit-proj-team" class="form-label">Team Workspace</label>
                    <select name="team_id" id="edit-proj-team" class="form-select" required>
                        <?php foreach ($teams as $t): ?>
                            <option value="<?php echo (int) $t['id']; ?>"><?php echo htmlspecialchars($t['team_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="edit-proj-name" class="form-label">Project Name</label>
                    <input type="text" name="name" id="edit-proj-name" class="form-control" maxlength="150" required>
                </div>
                <div class="form-group">
                    <label for="edit-proj-desc" class="form-label">Description</label>
                    <textarea name="description" id="edit-proj-desc" class="form-textarea" required></textarea>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="edit-proj-status" class="form-label">Status</label>
                        <select name="status" id="edit-proj-status" class="form-select">
                            <option value="planning">Planning</option>
                            <option value="active">Active</option>
                            <option value="on_hold">On Hold</option>
                            <option value="completed">Completed</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="edit-proj-deadline" class="form-label">Deadline</label>
                        <input type="date" name="deadline" id="edit-proj-deadline" class="form-control">
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancel-edit-project-modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('edit-project-modal');
    if (!modal) return;
    const close = () => modal.classList.remove('show');

    document.querySelectorAll('.edit-project-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.getElementById('edit-proj-id').value = btn.getAttribute('data-id');
            document.getElementById('edit-proj-team').value = btn.getAttribute('data-team-id');
            document.getElementById('edit-proj-name').value = btn.getAttribute('data-name');
            document.getElementById('edit-proj-desc').value = btn.getAttribute('data-description');
            document.getElementById('edit-proj-status').value = btn.getAttribute('data-status');
            document.getElementById('edit-proj-deadline').value = btn.getAttribute('data-deadline');
            modal.classList.add('show');
        });
    });

    document.getElementById('close-edit-project-modal')?.addEventListener('click', close);
    document.getElementById('cancel-edit-project-modal')?.addEventListener('click', close);
    modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
