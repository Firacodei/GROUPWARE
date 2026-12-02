<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../includes/auth.php";
require_once __DIR__ . "/../includes/assessment_helper.php";

requireAuth('student', '../login.php');
ensureGroupwareSchema($conn);

$studentId = (int) $_SESSION["user_id"];
$studentName = $_SESSION["full_name"];

// Find team
$teamQuery = $conn->prepare("
    SELECT t.id, t.team_name
    FROM teams t
    JOIN team_members tm ON t.id = tm.team_id
    WHERE tm.user_id = ?
    LIMIT 1
");
$teamQuery->execute([$studentId]);
$team = $teamQuery->fetch(PDO::FETCH_ASSOC);

$leaderboard = [];
$config = ['title' => 'Group Project Assessment', 'max_score' => 50.0];
$totalPoints = 0;

if ($team) {
    $teamId = (int) $team['id'];
    $data = calculateTeamLeaderboard($conn, $teamId);
    $leaderboard = $data['leaderboard'];
    $config = $data['config'];
    $totalPoints = $data['total_points'];
}

$pageTitle = "Live Team Leaderboard";
$pageTitleHeader = "My Team";
$activeNav = "team";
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
                    <h1 class="page-title">Live Team Portal &amp; Leaderboard</h1>
                    <p class="page-subtitle">
                        <?php echo $team ? 'Real-time contribution standings for <strong>' . htmlspecialchars($team['team_name']) . '</strong> &bull; ' . htmlspecialchars($config['title']) . ' (' . htmlspecialchars((string) $config['max_score']) . ' marks)' : 'No team assigned yet.'; ?>
                    </p>
                </div>
                <?php if ($team): ?>
                    <div class="page-actions">
                        <button type="button" class="btn btn-secondary" id="refresh-leaderboard-btn">
                            Refresh Standings
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($leaderboard)): ?>
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Contribution Leaderboard</h3>
                            <p class="card-subtitle" id="team-leaderboard-meta">
                                Ranked highest to lowest by audited participation &bull; Total Team Points: <strong><?php echo $totalPoints; ?></strong>
                            </p>
                        </div>
                        <span class="badge-role" id="team-sync-badge">Live</span>
                    </div>
                    <div class="table-container" style="border: none;">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Rank</th>
                                    <th>Team Member</th>
                                    <th>Completed Tasks</th>
                                    <th>Proposals / Votes</th>
                                    <th>Points</th>
                                    <th>Contribution %</th>
                                    <th>Estimated Mark</th>
                                </tr>
                            </thead>
                            <tbody id="team-leaderboard-body">
                                <?php foreach ($leaderboard as $m): ?>
                                    <tr>
                                        <td>
                                            <strong style="font-size: 0.95rem; color: <?php echo $m['rank'] === 1 ? 'var(--warning)' : 'var(--text-secondary)'; ?>;">
                                                #<?php echo (int) $m['rank']; ?>
                                            </strong>
                                        </td>
                                        <td>
                                            <div style="display: flex; align-items: center; gap: 10px;">
                                                <div class="user-avatar-circle" style="width: 32px; height: 32px;">
                                                    <?php echo strtoupper(substr($m['full_name'], 0, 1)); ?>
                                                </div>
                                                <div>
                                                    <strong style="color: var(--text-primary); font-size: 0.88rem;"><?php echo htmlspecialchars($m['full_name']); ?></strong>
                                                    <?php if ((int) $m['user_id'] === $studentId): ?>
                                                        <span style="font-size: 0.68rem; padding: 1px 6px; background: var(--primary-subtle); color: var(--primary); border-radius: 4px; margin-left: 4px;">You</span>
                                                    <?php endif; ?>
                                                    <div style="font-size: 0.72rem; color: var(--text-muted);"><?php echo htmlspecialchars($m['email']); ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span style="font-weight: 700; color: var(--success);"><?php echo (int) $m['completed_tasks']; ?></span>
                                        </td>
                                        <td>
                                            <span style="font-size: 0.82rem; color: var(--text-secondary);">
                                                <?php echo (int) $m['proposals_created']; ?> proposals &bull; <?php echo (int) $m['votes_cast']; ?> votes
                                            </span>
                                        </td>
                                        <td>
                                            <strong><?php echo (int) $m['points']; ?></strong>
                                        </td>
                                        <td style="min-width: 120px;">
                                            <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 4px;">
                                                <?php echo number_format((float) $m['percentage'], 1); ?>%
                                            </div>
                                            <div class="progress-bar-wrap" style="height: 6px;">
                                                <div class="progress-bar-fill blue" style="width: <?php echo min(100, (float) $m['percentage']); ?>%;"></div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="status-badge status-approved" style="font-weight: 700;">
                                                <?php echo number_format((float) $m['mark'], 2); ?> / <?php echo htmlspecialchars((string) $config['max_score']); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="empty-state">
                        <div class="empty-state-icon">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                            </svg>
                        </div>
                        <h3 class="empty-state-title">No team workspace configured</h3>
                        <p class="empty-state-text">You are not currently assigned to an active project group.</p>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<?php if ($team): ?>
<script>
(() => {
    const btn = document.getElementById('refresh-leaderboard-btn');
    const tbody = document.getElementById('team-leaderboard-body');
    const metaEl = document.getElementById('team-leaderboard-meta');
    const badge = document.getElementById('team-sync-badge');
    const currentUserId = <?php echo $studentId; ?>;

    if (!tbody) return;

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    async function refreshLeaderboard(manual = false) {
        if (badge) badge.textContent = 'Syncing...';
        try {
            const res = await fetch('../api/leaderboard.php');
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const maxScore = data.config.max_score;
            if (metaEl) {
                metaEl.innerHTML = `Ranked highest to lowest by audited participation &bull; Total Team Points: <strong>${data.total_points}</strong>`;
            }

            tbody.innerHTML = data.leaderboard.map((m) => `
                <tr>
                    <td><strong style="font-size: 0.95rem; color: ${m.rank === 1 ? 'var(--warning)' : 'var(--text-secondary)'};">#${m.rank}</strong></td>
                    <td>
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <div class="user-avatar-circle" style="width: 32px; height: 32px;">${escapeHtml(m.full_name.charAt(0).toUpperCase())}</div>
                            <div>
                                <strong style="color: var(--text-primary); font-size: 0.88rem;">${escapeHtml(m.full_name)}</strong>
                                ${m.user_id === currentUserId ? '<span style="font-size: 0.68rem; padding: 1px 6px; background: var(--primary-subtle); color: var(--primary); border-radius: 4px; margin-left: 4px;">You</span>' : ''}
                                <div style="font-size: 0.72rem; color: var(--text-muted);">${escapeHtml(m.email)}</div>
                            </div>
                        </div>
                    </td>
                    <td><span style="font-weight: 700; color: var(--success);">${m.completed_tasks}</span></td>
                    <td><span style="font-size: 0.82rem; color: var(--text-secondary);">${m.proposals_created} proposals &bull; ${m.votes_cast} votes</span></td>
                    <td><strong>${m.points}</strong></td>
                    <td style="min-width: 120px;">
                        <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 4px;">${Number(m.percentage).toFixed(1)}%</div>
                        <div class="progress-bar-wrap" style="height: 6px;">
                            <div class="progress-bar-fill blue" style="width: ${Math.min(100, m.percentage)}%;"></div>
                        </div>
                    </td>
                    <td>
                        <span class="status-badge status-approved" style="font-weight: 700;">
                            ${Number(m.mark).toFixed(2)} / ${maxScore}
                        </span>
                    </td>
                </tr>
            `).join('');

            if (badge) badge.textContent = 'Synced ' + data.updated_at;
            if (manual && window.showToast) window.showToast('Leaderboard refreshed.', 'success', 2000);
        } catch (e) {
            if (badge) badge.textContent = 'Offline';
        }
    }

    if (btn) btn.addEventListener('click', () => refreshLeaderboard(true));
    setInterval(() => refreshLeaderboard(false), 30000);
})();
</script>
<?php endif; ?>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
