<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('student', '../login.php');
ensureGroupwareSchema($conn);

$studentId = (int) $_SESSION['user_id'];

$teamQuery = $conn->prepare("
    SELECT t.id, t.team_name
    FROM teams t
    JOIN team_members tm ON t.id = tm.team_id
    WHERE tm.user_id = ?
    LIMIT 1
");
$teamQuery->execute([$studentId]);
$team = $teamQuery->fetch(PDO::FETCH_ASSOC);

$projects = [];
$memberCount = 0;

if ($team) {
    $teamId = (int) $team['id'];
    try {
        $mStmt = $conn->prepare("SELECT COUNT(*) FROM team_members WHERE team_id = ?");
        $mStmt->execute([$teamId]);
        $memberCount = (int) $mStmt->fetchColumn();

        $pStmt = $conn->prepare("
            SELECT p.*, u.full_name AS creator_name,
                   (SELECT COUNT(*) FROM tasks WHERE project_id = p.id) AS total_tasks,
                   (SELECT COUNT(*) FROM tasks WHERE project_id = p.id AND status = 'completed') AS completed_tasks
            FROM projects p
            LEFT JOIN users u ON p.created_by = u.id
            WHERE p.team_id = ?
            ORDER BY
                CASE WHEN p.status = 'active' THEN 0
                     WHEN p.status = 'planning' THEN 1
                     WHEN p.status = 'on_hold' THEN 2
                     ELSE 3 END,
                p.deadline ASC,
                p.created_at DESC
        ");
        $pStmt->execute([$teamId]);
        $projects = $pStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Student projects error: " . $e->getMessage());
    }
}

$pageTitle = "My Projects";
$pageTitleHeader = "My Projects";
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
                    <h1 class="page-title">Workspace Projects</h1>
                    <p class="page-subtitle">
                        <?php echo $team ? 'Active initiatives and milestones for <strong>' . htmlspecialchars($team['team_name']) . '</strong>' : 'Projects assigned to your workspace will appear here.'; ?>
                    </p>
                </div>
                <div class="page-actions">
                    <a href="tasks.php" class="btn btn-secondary">View My Tasks</a>
                </div>
            </div>

            <?php if (!empty($projects)): ?>
                <div class="grid-2">
                    <?php foreach ($projects as $proj): ?>
                        <?php
                            $totalTasks = (int) $proj['total_tasks'];
                            $doneTasks = (int) $proj['completed_tasks'];
                            $progress = $totalTasks > 0 ? round(($doneTasks / $totalTasks) * 100) : ($proj['status'] === 'completed' ? 100 : 0);
                        ?>
                        <article class="card" style="padding: 22px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 10px;">
                                <div>
                                    <h3 style="font-size: 1.12rem; font-weight: 700; color: var(--text-primary); margin-bottom: 4px;">
                                        <?php echo htmlspecialchars($proj['name']); ?>
                                    </h3>
                                    <div style="font-size: 0.78rem; color: var(--text-muted);">
                                        Lead: <?php echo htmlspecialchars($proj['creator_name'] ?? 'Project Lead'); ?>
                                        &bull; <?php echo $memberCount; ?> collaborator(s)
                                        &bull; Deadline: <?php echo $proj['deadline'] ? date('M j, Y', strtotime($proj['deadline'])) : 'Flexible'; ?>
                                    </div>
                                </div>
                                <span class="status-badge status-<?php echo htmlspecialchars($proj['status']); ?>">
                                    <?php echo ucwords(str_replace('_', ' ', htmlspecialchars($proj['status']))); ?>
                                </span>
                            </div>

                            <p style="font-size: 0.86rem; color: var(--text-secondary); line-height: 1.55; margin-bottom: 18px;">
                                <?php echo nl2br(htmlspecialchars($proj['description'])); ?>
                            </p>

                            <div>
                                <div style="display: flex; justify-content: space-between; font-size: 0.78rem; margin-bottom: 6px;">
                                    <span style="color: var(--text-secondary);">Completion Progress (<?php echo $doneTasks; ?> / <?php echo $totalTasks; ?> tasks)</span>
                                    <strong style="color: var(--text-primary);"><?php echo $progress; ?>%</strong>
                                </div>
                                <div class="progress-bar-wrap">
                                    <div class="progress-bar-fill <?php echo $progress >= 100 ? 'green' : 'blue'; ?>" style="width: <?php echo $progress; ?>%;"></div>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="empty-state">
                        <div class="empty-state-icon">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
                            </svg>
                        </div>
                        <h3 class="empty-state-title">No active projects yet</h3>
                        <p class="empty-state-text">Projects created by your Project Lead for your team workspace will appear here.</p>
                        <a href="dashboard.php" class="btn btn-secondary btn-sm">Back to Dashboard</a>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
