<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('instructor', '../login.php');
ensureGroupwareSchema($conn);

$totalTeams = 0;
$totalStudents = 0;
$totalTasks = 0;
$completedTasks = 0;
$inProgressTasks = 0;
$pendingTasks = 0;
$totalProposals = 0;
$approvedProposals = 0;
$rejectedProposals = 0;
$pendingProposals = 0;
$teamBreakdown = [];

try {
    $totalTeams = (int) $conn->query("SELECT COUNT(*) FROM teams")->fetchColumn();
    $totalStudents = (int) $conn->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();

    $taskRow = $conn->query("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'completed') AS completed,
            SUM(status = 'in_progress') AS in_progress,
            SUM(status = 'pending') AS pending
        FROM tasks
    ")->fetch(PDO::FETCH_ASSOC);

    if ($taskRow) {
        $totalTasks = (int) $taskRow['total'];
        $completedTasks = (int) ($taskRow['completed'] ?? 0);
        $inProgressTasks = (int) ($taskRow['in_progress'] ?? 0);
        $pendingTasks = (int) ($taskRow['pending'] ?? 0);
    }

    $propRow = $conn->query("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'approved') AS approved,
            SUM(status = 'rejected') AS rejected,
            SUM(status = 'pending') AS pending
        FROM proposals
    ")->fetch(PDO::FETCH_ASSOC);

    if ($propRow) {
        $totalProposals = (int) $propRow['total'];
        $approvedProposals = (int) ($propRow['approved'] ?? 0);
        $rejectedProposals = (int) ($propRow['rejected'] ?? 0);
        $pendingProposals = (int) ($propRow['pending'] ?? 0);
    }

    $teamBreakdown = $conn->query("
        SELECT t.team_name,
               SUM(CASE WHEN tk.status = 'completed' THEN 1 ELSE 0 END) AS done_cnt,
               SUM(CASE WHEN tk.status IN ('pending', 'in_progress') THEN 1 ELSE 0 END) AS active_cnt
        FROM teams t
        LEFT JOIN tasks tk ON tk.team_id = t.id
        GROUP BY t.id, t.team_name
        ORDER BY t.team_name ASC
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Analytics error: " . $e->getMessage());
}

$taskCompletionRate = $totalTasks > 0 ? round(($completedTasks / $totalTasks) * 100) : 0;
$proposalApprovalRate = $totalProposals > 0 ? round(($approvedProposals / $totalProposals) * 100) : 0;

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
                    <h1 class="page-title">Project &amp; Team Analytics</h1>
                    <p class="page-subtitle">Cross-workspace velocity, deliverable completion rates, and consensus metrics.</p>
                </div>
                <div class="page-actions">
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print Report</button>
                </div>
            </div>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">Task Completion Rate</span>
                    <div class="stat-value" style="color: var(--success);"><?php echo $taskCompletionRate; ?>%</div>
                    <div class="stat-trend"><?php echo $completedTasks; ?> of <?php echo $totalTasks; ?> finished</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Proposal Approval Rate</span>
                    <div class="stat-value" style="color: var(--primary);"><?php echo $proposalApprovalRate; ?>%</div>
                    <div class="stat-trend"><?php echo $approvedProposals; ?> accepted by majority</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Collaborators Enrolled</span>
                    <div class="stat-value"><?php echo $totalStudents; ?></div>
                    <div class="stat-trend">Across <?php echo $totalTeams; ?> teams</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Pending Decisions</span>
                    <div class="stat-value" style="color: var(--warning);"><?php echo $pendingProposals; ?></div>
                    <div class="stat-trend">Open for voting</div>
                </div>
            </section>

            <div class="grid-2">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Team Delivery Breakdown</h3>
                            <p class="card-subtitle">Completed vs. active tasks per team</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="teamDeliveryChart"></canvas>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Proposal Consensus Outcomes</h3>
                            <p class="card-subtitle">Approved, pending, and rejected proposals</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="proposalOutcomeChart"></canvas>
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

    const teamCtx = document.getElementById('teamDeliveryChart');
    if (teamCtx) {
        new Chart(teamCtx, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_column($teamBreakdown, 'team_name')); ?>,
                datasets: [
                    {
                        label: 'Completed',
                        data: <?php echo json_encode(array_map('intval', array_column($teamBreakdown, 'done_cnt'))); ?>,
                        backgroundColor: '#22C55E',
                        borderRadius: 6
                    },
                    {
                        label: 'Active',
                        data: <?php echo json_encode(array_map('intval', array_column($teamBreakdown, 'active_cnt'))); ?>,
                        backgroundColor: '#3B82F6',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
            }
        });
    }

    const propCtx = document.getElementById('proposalOutcomeChart');
    if (propCtx) {
        new Chart(propCtx, {
            type: 'doughnut',
            data: {
                labels: ['Approved', 'Pending', 'Rejected'],
                datasets: [{
                    data: <?php echo json_encode([$approvedProposals, $pendingProposals, $rejectedProposals]); ?>,
                    backgroundColor: ['#22C55E', '#F59E0B', '#EF4444'],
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
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
