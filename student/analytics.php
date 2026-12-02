<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('student', '../login.php');
ensureGroupwareSchema($conn);

$studentId = (int) $_SESSION["user_id"];

// Find team
$teamQuery = $conn->prepare("SELECT team_id FROM team_members WHERE user_id = ? LIMIT 1");
$teamQuery->execute([$studentId]);
$team = $teamQuery->fetch(PDO::FETCH_ASSOC);

$totalTasks = 0;
$completedTasks = 0;
$inProgressTasks = 0;
$pendingTasks = 0;
$highPriority = 0;
$mediumPriority = 0;
$lowPriority = 0;
$myProposalsTotal = 0;
$myProposalsApproved = 0;
$myProposalsRejected = 0;
$myProposalsPending = 0;
$teamProposalsTotal = 0;

if ($team) {
    $teamId = (int) $team['team_id'];

    // Tasks stats for this user
    try {
        $taskStats = $conn->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(status = 'completed') AS completed,
                SUM(status = 'in_progress') AS in_progress,
                SUM(status = 'pending') AS pending,
                SUM(priority = 'high') AS high_p,
                SUM(priority = 'medium') AS medium_p,
                SUM(priority = 'low') AS low_p
            FROM tasks
            WHERE assigned_to = ?
        ");
        $taskStats->execute([$studentId]);
        $row = $taskStats->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $totalTasks = (int) $row['total'];
            $completedTasks = (int) ($row['completed'] ?? 0);
            $inProgressTasks = (int) ($row['in_progress'] ?? 0);
            $pendingTasks = (int) ($row['pending'] ?? 0);
            $highPriority = (int) ($row['high_p'] ?? 0);
            $mediumPriority = (int) ($row['medium_p'] ?? 0);
            $lowPriority = (int) ($row['low_p'] ?? 0);
        }
    } catch (PDOException $e) {}

    // Proposals stats for this user
    try {
        $propStats = $conn->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(status = 'approved') AS approved,
                SUM(status = 'rejected') AS rejected,
                SUM(status = 'pending') AS pending
            FROM proposals
            WHERE proposed_by = ?
        ");
        $propStats->execute([$studentId]);
        $pRow = $propStats->fetch(PDO::FETCH_ASSOC);
        if ($pRow) {
            $myProposalsTotal = (int) $pRow['total'];
            $myProposalsApproved = (int) ($pRow['approved'] ?? 0);
            $myProposalsRejected = (int) ($pRow['rejected'] ?? 0);
            $myProposalsPending = (int) ($pRow['pending'] ?? 0);
        }

        $teamPropStmt = $conn->prepare("SELECT COUNT(*) FROM proposals WHERE team_id = ?");
        $teamPropStmt->execute([$teamId]);
        $teamProposalsTotal = (int) $teamPropStmt->fetchColumn();
    } catch (PDOException $e) {}
}

$taskCompletionRate = $totalTasks > 0 ? round(($completedTasks / $totalTasks) * 100) : 0;
$proposalApprovalRate = $myProposalsTotal > 0 ? round(($myProposalsApproved / $myProposalsTotal) * 100) : 0;

$pageTitle = "Analytics";
$pageTitleHeader = "Analytics";
$activeNav = "analytics";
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
                    <h1 class="page-title">Personal Contribution Analytics</h1>
                    <p class="page-subtitle">Real-time performance metrics, task velocity, and consensus acceptance rates.</p>
                </div>
                <div class="page-actions">
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print Report</button>
                </div>
            </div>

            <!-- Stats Overview -->
            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">Task Completion Rate</span>
                    <div class="stat-value" style="color: var(--success);"><?php echo $taskCompletionRate; ?>%</div>
                    <div class="stat-trend"><?php echo $completedTasks; ?> of <?php echo $totalTasks; ?> tasks finished</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Proposal Approval Rate</span>
                    <div class="stat-value" style="color: var(--primary);"><?php echo $proposalApprovalRate; ?>%</div>
                    <div class="stat-trend"><?php echo $myProposalsApproved; ?> accepted by majority vote</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Active Tasks In Progress</span>
                    <div class="stat-value" style="color: var(--info);"><?php echo $inProgressTasks; ?></div>
                    <div class="stat-trend"><?php echo $pendingTasks; ?> pending commencement</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Total Team Proposals</span>
                    <div class="stat-value"><?php echo $teamProposalsTotal; ?></div>
                    <div class="stat-trend">Workspace collaborative initiatives</div>
                </div>
            </section>

            <!-- Interactive Charts -->
            <div class="grid-2">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Task Status Distribution</h3>
                            <p class="card-subtitle">Real breakdown of your assigned tasks</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="studentTaskStatusChart"></canvas>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Tasks by Priority &amp; Proposals</h3>
                            <p class="card-subtitle">Workload priority vs. proposal outcomes</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="studentPriorityChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script>
(() => {
    if (typeof Chart === 'undefined') return;
    Chart.defaults.color = '#94A3B8';
    Chart.defaults.borderColor = '#273449';

    const statusCtx = document.getElementById('studentTaskStatusChart');
    if (statusCtx) {
        new Chart(statusCtx, {
            type: 'doughnut',
            data: {
                labels: ['Completed', 'In Progress', 'Pending'],
                datasets: [{
                    data: <?php echo json_encode([$completedTasks, $inProgressTasks, $pendingTasks]); ?>,
                    backgroundColor: ['#22C55E', '#3B82F6', '#F59E0B'],
                    borderColor: '#151C2C',
                    borderWidth: 3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }

    const prioCtx = document.getElementById('studentPriorityChart');
    if (prioCtx) {
        new Chart(prioCtx, {
            type: 'bar',
            data: {
                labels: ['High Priority', 'Medium Priority', 'Low Priority', 'Proposals Approved', 'Proposals Rejected'],
                datasets: [{
                    label: 'Count',
                    data: <?php echo json_encode([$highPriority, $mediumPriority, $lowPriority, $myProposalsApproved, $myProposalsRejected]); ?>,
                    backgroundColor: ['#EF4444', '#F59E0B', '#64748B', '#22C55E', '#DC2626'],
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
            }
        });
    }
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
