<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../config/activity_logger.php";
require_once __DIR__ . "/../includes/auth.php";
require_once __DIR__ . "/../includes/export_helper.php";
require_once __DIR__ . "/../includes/proposal_comments_helper.php";

requireAuth('instructor', '../login.php');
ensureGroupwareSchema($conn);

$instructorId = (int) $_SESSION['user_id'];
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashSuccess = $_SESSION['prop_flash'] ?? '';
unset($_SESSION['prop_flash']);
$actionError = '';

// Handle Convert Proposal to Task
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'convert_to_task') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $proposalId = filter_input(INPUT_POST, 'proposal_id', FILTER_VALIDATE_INT);
    $assignedTo = filter_input(INPUT_POST, 'assigned_to', FILTER_VALIDATE_INT);
    $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT) ?: null;
    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $priority = (string) ($_POST['priority'] ?? 'medium');
    $dueDate = trim((string) ($_POST['due_date'] ?? ''));

    if (!in_array($priority, ['low', 'medium', 'high'], true)) {
        $priority = 'medium';
    }

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $actionError = 'Session check failed. Refresh the page and try again.';
    } elseif (!$proposalId || !$assignedTo || $title === '' || $description === '') {
        $actionError = 'Please complete all required fields to create the task.';
    } else {
        $dObj = DateTime::createFromFormat('!Y-m-d', $dueDate);
        if (!$dObj || $dObj->format('Y-m-d') !== $dueDate) {
            $actionError = 'Please choose a valid due date.';
        } else {
            try {
                $pStmt = $conn->prepare("SELECT id, team_id, status, reference_url FROM proposals WHERE id = ?");
                $pStmt->execute([$proposalId]);
                $propRow = $pStmt->fetch(PDO::FETCH_ASSOC);

                if (!$propRow || $propRow['status'] !== 'approved') {
                    $actionError = 'Only approved proposals can be converted into tasks.';
                } else {
                    $teamId = (int) $propRow['team_id'];
                    $memberCheck = $conn->prepare("
                        SELECT COUNT(*) FROM team_members tm
                        JOIN users u ON u.id = tm.user_id
                        WHERE tm.team_id = ? AND tm.user_id = ? AND u.role = 'student'
                    ");
                    $memberCheck->execute([$teamId, $assignedTo]);

                    if ((int) $memberCheck->fetchColumn() !== 1) {
                        $actionError = 'Selected member does not belong to this proposal\'s team.';
                    } else {
                        if ($projectId) {
                            $prCheck = $conn->prepare("SELECT COUNT(*) FROM projects WHERE id = ? AND team_id = ?");
                            $prCheck->execute([$projectId, $teamId]);
                            if ((int) $prCheck->fetchColumn() !== 1) {
                                $projectId = null;
                            }
                        }

                        $ins = $conn->prepare("
                            INSERT INTO tasks
                                (team_id, project_id, title, description, reference_url, assigned_to, created_by, due_date, status, priority)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
                        ");
                        $ins->execute([
                            $teamId,
                            $projectId,
                            $title,
                            $description,
                            $propRow['reference_url'] ?? null,
                            $assignedTo,
                            $instructorId,
                            $dueDate,
                            $priority
                        ]);
                        $newTaskId = (int) $conn->lastInsertId();

                        logActivity(
                            $conn,
                            $instructorId,
                            $teamId,
                            'task_assigned',
                            "Converted approved proposal #$proposalId into task: \"$title\"",
                            'task',
                            $newTaskId
                        );

                        $_SESSION['prop_flash'] = "Approved proposal converted into task \"$title\".";
                        header('Location: proposals.php');
                        exit;
                    }
                }
            } catch (PDOException $e) {
                error_log('Convert proposal to task error: ' . $e->getMessage());
                $actionError = 'Could not convert proposal to task.';
            }
        }
    }
}

$commentResult = handleProposalCommentPost($conn, $instructorId, 'instructor');

$statusFilter = $_GET['status'] ?? 'all';
$validStatuses = ['all', 'pending', 'approved', 'rejected'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = 'all';
}

$teamFilter = isset($_GET['team_id']) ? (int) $_GET['team_id'] : 0;

$teams = [];
$projects = [];
$proposals = [];

try {
    $teams = $conn->query("SELECT id, team_name FROM teams ORDER BY team_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $projects = $conn->query("SELECT id, team_id, name FROM projects ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $sql = "
        SELECT p.id, p.team_id, p.title, p.description, p.reference_url, p.status, p.created_at,
               t.team_name, u.full_name AS proposer,
               (SELECT COUNT(*) FROM proposal_votes WHERE proposal_id = p.id AND vote = 'approve') AS approvals,
               (SELECT COUNT(*) FROM proposal_votes WHERE proposal_id = p.id AND vote = 'reject') AS rejections
        FROM proposals p
        LEFT JOIN teams t ON p.team_id = t.id
        LEFT JOIN users u ON p.proposed_by = u.id
        WHERE 1 = 1
    ";
    $params = [];

    if ($statusFilter !== 'all') {
        $sql .= " AND p.status = :status";
        $params[':status'] = $statusFilter;
    }
    if ($teamFilter > 0) {
        $sql .= " AND p.team_id = :team_id";
        $params[':team_id'] = $teamFilter;
    }

    $sql .= " ORDER BY p.created_at DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $proposals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Instructor proposals error: " . $e->getMessage());
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = array_map(fn($p) => [
        $p['id'],
        $p['title'],
        $p['team_name'] ?? 'General',
        $p['proposer'] ?? 'Member',
        $p['status'],
        (int) $p['approvals'],
        (int) $p['rejections'],
        $p['reference_url'] ?? '',
        $p['created_at'],
    ], $proposals);
    outputCsvDownload('proposals_report.csv', ['ID', 'Title', 'Team', 'Proposer', 'Status', 'Approvals', 'Rejections', 'Reference Link', 'Submitted At'], $rows);
}

$commentsMap = getProposalCommentsMap($conn, array_column($proposals, 'id'));
$today = date('Y-m-d');

$pageTitle = "Proposals Monitor";
$pageTitleHeader = "Proposals";
$activeNav = "proposals";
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
                    <h1 class="page-title">Proposals Monitoring &amp; Decision Audit</h1>
                    <p class="page-subtitle">Supervise cross-team proposals, convert approved proposals into tasks, and export reports.</p>
                </div>
                <div class="page-actions">
                    <a href="proposals.php?team_id=<?php echo $teamFilter; ?>&status=<?php echo urlencode($statusFilter); ?>&export=csv" class="btn btn-secondary">Export CSV</a>
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print</button>
                </div>
            </div>

            <?php if ($flashSuccess): ?>
                <div class="alert alert-success" role="alert">
                    <span><?php echo htmlspecialchars($flashSuccess); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($actionError): ?>
                <div class="alert alert-danger" role="alert">
                    <span><?php echo htmlspecialchars($actionError); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($commentResult !== null): ?>
                <div class="alert <?php echo $commentResult['success'] ? 'alert-success' : 'alert-danger'; ?>" role="alert">
                    <span><?php echo htmlspecialchars($commentResult['message']); ?></span>
                </div>
            <?php endif; ?>

            <!-- Filters -->
            <form method="GET" action="proposals.php" class="no-print" style="display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 22px;">
                <div style="flex: 1; min-width: 160px;">
                    <label for="team_id" class="form-label">Team Workspace</label>
                    <select name="team_id" id="team_id" class="form-select">
                        <option value="0">All Workspaces</option>
                        <?php foreach ($teams as $t): ?>
                            <option value="<?php echo (int) $t['id']; ?>" <?php echo $teamFilter === (int) $t['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($t['team_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="flex: 1; min-width: 140px;">
                    <label for="status" class="form-label">Proposal Status</label>
                    <select name="status" id="status" class="form-select">
                        <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                        <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending Vote</option>
                        <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-secondary btn-sm" style="height: 38px;">Apply Filters</button>
                <a href="proposals.php" class="btn btn-ghost btn-sm" style="height: 38px;">Reset</a>
            </form>

            <!-- Proposals List -->
            <?php if (!empty($proposals)): ?>
                <div style="display: flex; flex-direction: column; gap: 16px;">
                    <?php foreach ($proposals as $prop): ?>
                        <article class="card" style="padding: 22px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-bottom: 12px; flex-wrap: wrap;">
                                <div>
                                    <h2 style="font-size: 1.15rem; font-weight: 700; color: var(--text-primary); margin-bottom: 4px;">
                                        <?php echo htmlspecialchars($prop['title']); ?>
                                    </h2>
                                    <div style="font-size: 0.8rem; color: var(--text-muted); display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                        <span>Proposer: <strong><?php echo htmlspecialchars($prop['proposer'] ?? 'Member'); ?></strong></span>
                                        <span>&bull;</span>
                                        <span>Team: <strong><?php echo htmlspecialchars($prop['team_name'] ?? 'General'); ?></strong></span>
                                        <span>&bull;</span>
                                        <span>Submitted <?php echo date("M d, Y &bull; g:i A", strtotime($prop['created_at'])); ?></span>
                                    </div>
                                </div>

                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <?php if ($prop['status'] === 'approved'): ?>
                                        <button
                                            type="button"
                                            class="btn btn-primary btn-sm convert-task-btn"
                                            data-id="<?php echo (int) $prop['id']; ?>"
                                            data-team-id="<?php echo (int) $prop['team_id']; ?>"
                                            data-title="<?php echo htmlspecialchars($prop['title']); ?>"
                                            data-description="<?php echo htmlspecialchars($prop['description']); ?>"
                                        >
                                            Convert to Task
                                        </button>
                                    <?php endif; ?>
                                    <span class="status-badge status-<?php echo htmlspecialchars($prop['status']); ?>">
                                        <?php echo ucfirst(htmlspecialchars($prop['status'])); ?>
                                    </span>
                                </div>
                            </div>

                            <div style="margin-bottom: 14px; background: var(--bg-secondary); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 14px;">
                                <p style="font-size: 0.88rem; color: var(--text-secondary); line-height: 1.6; white-space: pre-wrap; margin: 0;"><?php echo htmlspecialchars($prop['description']); ?></p>
                                <?php if (!empty($prop['reference_url'])): ?>
                                    <div style="margin-top: 10px;">
                                        <a href="<?php echo htmlspecialchars($prop['reference_url']); ?>" target="_blank" rel="noopener noreferrer" class="reference-link-chip">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
                                            <span><?php echo htmlspecialchars($prop['reference_url']); ?></span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div style="display: flex; gap: 14px; align-items: center; font-size: 0.8rem;">
                                <div style="display: flex; align-items: center; gap: 6px; color: var(--success); font-weight: 600;">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                    <span>Approvals: <?php echo (int) $prop['approvals']; ?></span>
                                </div>
                                <div style="display: flex; align-items: center; gap: 6px; color: var(--danger); font-weight: 600;">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                    <span>Rejections: <?php echo (int) $prop['rejections']; ?></span>
                                </div>
                            </div>

                            <?php
                                $actionUrl = 'proposals.php' . ($teamFilter || $statusFilter !== 'all' ? ('?team_id=' . $teamFilter . '&status=' . urlencode($statusFilter)) : '');
                                renderProposalDiscussionBlock((int) $prop['id'], $commentsMap[(int) $prop['id']] ?? [], $csrfToken, $actionUrl);
                            ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="empty-state">
                        <div class="empty-state-icon">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle></svg>
                        </div>
                        <h3 class="empty-state-title">No proposals found</h3>
                        <p class="empty-state-text">No change proposals match your current filter parameters.</p>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<!-- Convert Approved Proposal to Task Modal -->
<div class="modal-backdrop" id="convert-task-modal" role="dialog" aria-modal="true">
    <div class="modal-dialog" style="max-width: 520px;">
        <div class="modal-header">
            <h3 class="modal-title">Convert Approved Proposal to Task</h3>
            <button type="button" class="modal-close-btn" id="close-convert-modal">&times;</button>
        </div>
        <form method="POST" action="proposals.php">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="convert_to_task">
            <input type="hidden" name="proposal_id" id="convert-proposal-id">

            <div class="modal-body">
                <div class="form-group">
                    <label for="convert-assignee" class="form-label">Assign To</label>
                    <select name="assigned_to" id="convert-assignee" class="form-select" required>
                        <option value="">Loading team members...</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="convert-project" class="form-label">Link to Project (Optional)</label>
                    <select name="project_id" id="convert-project" class="form-select">
                        <option value="">No specific project</option>
                        <?php foreach ($projects as $proj): ?>
                            <option value="<?php echo (int) $proj['id']; ?>" data-team="<?php echo (int) $proj['team_id']; ?>">
                                <?php echo htmlspecialchars($proj['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="convert-title" class="form-label">Task Title</label>
                    <input type="text" name="title" id="convert-title" class="form-control" maxlength="150" required>
                </div>

                <div class="form-group">
                    <label for="convert-desc" class="form-label">Task Description</label>
                    <textarea name="description" id="convert-desc" class="form-textarea" required></textarea>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="convert-priority" class="form-label">Priority</label>
                        <select name="priority" id="convert-priority" class="form-select">
                            <option value="low">Low</option>
                            <option value="medium" selected>Medium</option>
                            <option value="high">High</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="convert-due" class="form-label">Due Date</label>
                        <input type="date" name="due_date" id="convert-due" class="form-control" min="<?php echo htmlspecialchars($today); ?>" required>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancel-convert-modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create Task</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('convert-task-modal');
    if (!modal) return;
    const assigneeSelect = document.getElementById('convert-assignee');
    const projectSelect = document.getElementById('convert-project');
    const close = () => modal.classList.remove('show');

    document.querySelectorAll('.convert-task-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const teamId = btn.getAttribute('data-team-id');
            document.getElementById('convert-proposal-id').value = btn.getAttribute('data-id');
            document.getElementById('convert-title').value = btn.getAttribute('data-title');
            document.getElementById('convert-desc').value = btn.getAttribute('data-description');
            document.getElementById('convert-due').value = '<?php echo date('Y-m-d', strtotime('+7 days')); ?>';

            Array.from(projectSelect.options).forEach((opt) => {
                const ot = opt.getAttribute('data-team');
                if (!ot) return;
                opt.hidden = ot !== String(teamId);
            });
            projectSelect.value = '';

            assigneeSelect.innerHTML = '<option value="">Loading members...</option>';
            modal.classList.add('show');

            try {
                const res = await fetch('get_team_students.php?team_id=' + encodeURIComponent(teamId));
                const data = await res.json();
                assigneeSelect.innerHTML = '';
                if (!res.ok || !data.success || !data.students.length) {
                    assigneeSelect.add(new Option('No students in this team', ''));
                    return;
                }
                assigneeSelect.add(new Option('Choose a team member...', ''));
                data.students.forEach((s) => {
                    assigneeSelect.add(new Option(s.full_name + ' (' + s.email + ')', s.id));
                });
            } catch (err) {
                assigneeSelect.innerHTML = '<option value="">Could not load members</option>';
            }
        });
    });

    document.getElementById('close-convert-modal')?.addEventListener('click', close);
    document.getElementById('cancel-convert-modal')?.addEventListener('click', close);
    modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
