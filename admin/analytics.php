<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('admin', '../login.php');

$totalUsers = 0;
$studentsCount = 0;
$instructorsCount = 0;
$adminsCount = 0;
$teamsCount = 0;
$totalTasks = 0;
$completedTasks = 0;
$totalProposals = 0;
$approvedProposals = 0;
$activityTrendLabels = [];
$activityTrendCounts = [];

try {
    $totalUsers = (int) $conn->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $studentsCount = (int) $conn->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();
    $instructorsCount = (int) $conn->query("SELECT COUNT(*) FROM users WHERE role = 'instructor'")->fetchColumn();
    $adminsCount = (int) $conn->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    $teamsCount = (int) $conn->query("SELECT COUNT(*) FROM teams")->fetchColumn();

    $taskRow = $conn->query("
        SELECT COUNT(*) AS total, SUM(status = 'completed') AS completed FROM tasks
    ")->fetch(PDO::FETCH_ASSOC);
    if ($taskRow) {
        $totalTasks = (int) $taskRow['total'];
        $completedTasks = (int) ($taskRow['completed'] ?? 0);
    }

    $propRow = $conn->query("
        SELECT COUNT(*) AS total, SUM(status = 'approved') AS approved FROM proposals
    ")->fetch(PDO::FETCH_ASSOC);
    if ($propRow) {
        $totalProposals = (int) $propRow['total'];
        $approvedProposals = (int) ($propRow['approved'] ?? 0);
    }

    $trendRows = $conn->query("
        SELECT DATE(created_at) AS day, COUNT(*) AS cnt
        FROM activity_logs
        WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
        GROUP BY DATE(created_at)
        ORDER BY day ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $trendMap = [];
    foreach ($trendRows as $tr) {
        $trendMap[$tr['day']] = (int) $tr['cnt'];
    }
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $activityTrendLabels[] = date('M j', strtotime($d));
        $activityTrendCounts[] = $trendMap[$d] ?? 0;
    }
} catch (PDOException $e) {}

$taskCompletionRate = $totalTasks > 0 ? round(($completedTasks / $totalTasks) * 100) : 0;
$proposalApprovalRate = $totalProposals > 0 ? round(($approvedProposals / $totalProposals) * 100) : 0;

$pageTitle = "Enterprise Analytics";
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
                    <h1 class="page-title">Enterprise System Analytics</h1>
                    <p class="page-subtitle">Platform adoption, workspace health, and 7-day activity velocity.</p>
                </div>
                <div class="page-actions">
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print Report</button>
                </div>
            </div>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">Total Platform Users</span>
                    <div class="stat-value"><?php echo $totalUsers; ?></div>
                    <div class="stat-trend"><?php echo $studentsCount; ?> collaborators &bull; <?php echo $instructorsCount; ?> leads</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">System Task Completion</span>
                    <div class="stat-value" style="color: var(--success);"><?php echo $taskCompletionRate; ?>%</div>
                    <div class="stat-trend"><?php echo $completedTasks; ?> of <?php echo $totalTasks; ?> finished</div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Proposal Consensus Rate</span>
                    <div class="stat-value" style="color: var(--primary);"><?php echo $proposalApprovalRate; ?>%</div>
                    <div class="stat-trend"><?php echo $approvedProposals; ?> approved of <?php echo $totalProposals; ?></div>
                </div>

                <div class="stat-card">
                    <span class="stat-label">Total Workspaces</span>
                    <div class="stat-value" style="color: #A855F7;"><?php echo $teamsCount; ?></div>
                    <div class="stat-trend">Configured project teams</div>
                </div>
            </section>

            <div class="grid-2">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">User Role Distribution</h3>
                            <p class="card-subtitle">Active accounts by privilege level</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="adminRoleChart"></canvas>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">7-Day Platform Activity</h3>
                            <p class="card-subtitle">Logged events per day across all teams</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-canvas-wrap">
                            <canvas id="adminActivityTrendChart"></canvas>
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

    const roleCtx = document.getElementById('adminRoleChart');
    if (roleCtx) {
        new Chart(roleCtx, {
            type: 'doughnut',
            data: {
                labels: ['Team Members', 'Project Leads', 'Administrators'],
                datasets: [{
                    data: <?php echo json_encode([$studentsCount, $instructorsCount, $adminsCount]); ?>,
                    backgroundColor: ['#3B82F6', '#F59E0B', '#A855F7'],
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

    const trendCtx = document.getElementById('adminActivityTrendChart');
    if (trendCtx) {
        new Chart(trendCtx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode($activityTrendLabels); ?>,
                datasets: [{
                    label: 'Events',
                    data: <?php echo json_encode($activityTrendCounts); ?>,
                    borderColor: '#3B82F6',
                    backgroundColor: 'rgba(59, 130, 246, 0.15)',
                    fill: true,
                    tension: 0.35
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
