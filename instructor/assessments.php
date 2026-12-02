<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/schema_helper.php";
require_once __DIR__ . "/../config/activity_logger.php";
require_once __DIR__ . "/../includes/auth.php";
require_once __DIR__ . "/../includes/export_helper.php";
require_once __DIR__ . "/../includes/assessment_helper.php";

requireAuth('instructor', '../login.php');
ensureGroupwareSchema($conn);

$instructorId = (int) $_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$successMessage = $_SESSION['assessment_flash'] ?? '';
unset($_SESSION['assessment_flash']);
$errorMessage = '';

$teams = [];
try {
    $teams = $conn->query("SELECT id, team_name FROM teams ORDER BY team_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $errorMessage = 'Could not load teams.';
}

$selectedTeamId = isset($_GET['team_id']) ? (int) $_GET['team_id'] : (isset($_POST['team_id']) ? (int) $_POST['team_id'] : 0);
if ($selectedTeamId <= 0 && !empty($teams)) {
    $selectedTeamId = (int) $teams[0]['id'];
}

// Save assessment configuration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_assessment') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Session check failed. Please refresh and try again.';
    } elseif ($selectedTeamId < 1) {
        $errorMessage = 'Please select a valid team.';
    } else {
        $title = trim((string) ($_POST['title'] ?? 'Group Project Assessment'));
        if ($title === '') {
            $title = 'Group Project Assessment';
        }
        $maxScore = max(1.0, min(1000.0, (float) ($_POST['max_score'] ?? 50)));
        $wTask = max(0, min(100, (int) ($_POST['weight_task'] ?? 3)));
        $wProp = max(0, min(100, (int) ($_POST['weight_proposal'] ?? 2)));
        $wAppr = max(0, min(100, (int) ($_POST['weight_approved'] ?? 3)));
        $wVote = max(0, min(100, (int) ($_POST['weight_vote'] ?? 1)));
        $wComm = max(0, min(100, (int) ($_POST['weight_comment'] ?? 1)));

        try {
            $stmt = $conn->prepare("
                INSERT INTO team_assessments
                    (team_id, title, max_score, weight_task, weight_proposal, weight_approved, weight_vote, weight_comment, updated_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    max_score = VALUES(max_score),
                    weight_task = VALUES(weight_task),
                    weight_proposal = VALUES(weight_proposal),
                    weight_approved = VALUES(weight_approved),
                    weight_vote = VALUES(weight_vote),
                    weight_comment = VALUES(weight_comment),
                    updated_by = VALUES(updated_by)
            ");
            $stmt->execute([$selectedTeamId, $title, $maxScore, $wTask, $wProp, $wAppr, $wVote, $wComm, $instructorId]);

            logActivity(
                $conn,
                $instructorId,
                $selectedTeamId,
                'assessment_updated',
                "Updated assessment rubric \"$title\" (Max Score: $maxScore marks)",
                'team',
                $selectedTeamId
            );

            $_SESSION['assessment_flash'] = "Assessment weights and max score ($maxScore marks) saved.";
            header("Location: assessments.php?team_id=" . $selectedTeamId);
            exit;
        } catch (PDOException $e) {
            error_log('Save assessment error: ' . $e->getMessage());
            $errorMessage = 'Could not save assessment settings.';
        }
    }
}

$assessmentData = ['config' => getTeamAssessmentConfig($conn, $selectedTeamId), 'total_points' => 0, 'leaderboard' => []];
if ($selectedTeamId > 0) {
    $assessmentData = calculateTeamLeaderboard($conn, $selectedTeamId);
}

$config = $assessmentData['config'];
$leaderboard = $assessmentData['leaderboard'];
$totalPoints = $assessmentData['total_points'];

// Export CSV
if (($_GET['export'] ?? '') === 'csv' && $selectedTeamId > 0) {
    $rows = array_map(fn($r) => [
        $r['rank'],
        $r['full_name'],
        $r['email'],
        $r['completed_tasks'],
        $r['proposals_created'],
        $r['proposals_approved'],
        $r['votes_cast'],
        $r['comments_posted'],
        $r['points'],
        $r['percentage'] . '%',
        $r['mark'] . ' / ' . $config['max_score'],
    ], $leaderboard);

    outputCsvDownload(
        'team_' . $selectedTeamId . '_assessment_marks.csv',
        ['Rank', 'Student Name', 'Email', 'Completed Tasks', 'Proposals Created', 'Approved Proposals', 'Votes Cast', 'Comments', 'Total Points', 'Contribution %', 'Final Mark'],
        $rows
    );
}

$pageTitle = "Assessments & Marks";
$pageTitleHeader = "Assessments";
$activeNav = "assessments";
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
                    <h1 class="page-title">Automated Individual Assessment Engine</h1>
                    <p class="page-subtitle">Distribute variable assignment marks automatically based on audited participation and weighted team contributions.</p>
                </div>
                <div class="page-actions">
                    <?php if ($selectedTeamId > 0): ?>
                        <a href="assessments.php?team_id=<?php echo $selectedTeamId; ?>&export=csv" class="btn btn-secondary">Export Marks CSV</a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary" onclick="window.print();">Print Marks</button>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" role="alert">
                    <span><?php echo htmlspecialchars($successMessage); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger" role="alert">
                    <span><?php echo htmlspecialchars($errorMessage); ?></span>
                </div>
            <?php endif; ?>

            <!-- Team Selector -->
            <div class="card no-print" style="margin-bottom: 22px;">
                <div class="card-body" style="padding: 16px 20px;">
                    <form method="GET" action="assessments.php" style="display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 240px;">
                            <label for="team_id_select" class="form-label">Select Team to Evaluate</label>
                            <select name="team_id" id="team_id_select" class="form-select" onchange="this.form.submit()">
                                <?php foreach ($teams as $t): ?>
                                    <option value="<?php echo (int) $t['id']; ?>" <?php echo $selectedTeamId === (int) $t['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($t['team_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </form>
                </div>
            </div>

            <div class="grid-1-2">
                <!-- Left: Assessment Rubric & Variable Max Score -->
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Assessment Rubric &amp; Weights</h3>
                            <p class="card-subtitle">Changes preview live; save to apply for students</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="assessments.php?team_id=<?php echo $selectedTeamId; ?>" id="assessment-config-form">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                            <input type="hidden" name="action" value="save_assessment">
                            <input type="hidden" name="team_id" id="cfg-team-id" value="<?php echo $selectedTeamId; ?>">

                            <div class="form-group">
                                <label for="cfg-title" class="form-label">Assessment Title</label>
                                <input type="text" id="cfg-title" name="title" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($config['title']); ?>" required>
                            </div>

                            <div class="form-group">
                                <label for="cfg-max-score" class="form-label">Maximum Assignment Score (Marks)</label>
                                <input type="number" step="0.5" min="1" max="1000" id="cfg-max-score" name="max_score" class="form-control live-recalc-input" value="<?php echo htmlspecialchars((string) $config['max_score']); ?>" required>
                                <span class="form-hint">Example: 50 marks (40% participation = 20 marks).</span>
                            </div>

                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                                <div class="form-group">
                                    <label for="cfg-w-task" class="form-label">Completed Task (pts)</label>
                                    <input type="number" min="0" max="100" id="cfg-w-task" name="weight_task" class="form-control live-recalc-input" value="<?php echo (int) $config['weight_task']; ?>">
                                </div>
                                <div class="form-group">
                                    <label for="cfg-w-approved" class="form-label">Approved Proposal (pts)</label>
                                    <input type="number" min="0" max="100" id="cfg-w-approved" name="weight_approved" class="form-control live-recalc-input" value="<?php echo (int) $config['weight_approved']; ?>">
                                </div>
                                <div class="form-group">
                                    <label for="cfg-w-proposal" class="form-label">Proposal Created (pts)</label>
                                    <input type="number" min="0" max="100" id="cfg-w-proposal" name="weight_proposal" class="form-control live-recalc-input" value="<?php echo (int) $config['weight_proposal']; ?>">
                                </div>
                                <div class="form-group">
                                    <label for="cfg-w-vote" class="form-label">Peer Vote Cast (pts)</label>
                                    <input type="number" min="0" max="100" id="cfg-w-vote" name="weight_vote" class="form-control live-recalc-input" value="<?php echo (int) $config['weight_vote']; ?>">
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="cfg-w-comment" class="form-label">Discussion Comment (pts)</label>
                                <input type="number" min="0" max="100" id="cfg-w-comment" name="weight_comment" class="form-control live-recalc-input" value="<?php echo (int) $config['weight_comment']; ?>">
                            </div>

                            <button type="submit" class="btn btn-primary btn-lg" style="width: 100%; margin-top: 6px;">
                                Save Rubric &amp; Marks
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Right: Live Calculated Marks & Leaderboard -->
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">Live Contribution Standings &amp; Marks</h3>
                            <p class="card-subtitle" id="assessment-summary-subtitle">
                                Total Team Points: <strong><?php echo $totalPoints; ?></strong> &bull;
                                Max Score: <strong><?php echo htmlspecialchars((string) $config['max_score']); ?></strong> marks
                            </p>
                        </div>
                        <span class="badge-role" id="live-sync-status">Live</span>
                    </div>
                    <div class="card-body" style="padding: 0;">
                        <?php if (!empty($leaderboard)): ?>
                            <div class="table-container" style="border: none; border-radius: 0;">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Rank</th>
                                            <th>Student</th>
                                            <th>Activity Breakdown</th>
                                            <th>Points</th>
                                            <th>Share %</th>
                                            <th>Final Mark</th>
                                        </tr>
                                    </thead>
                                    <tbody id="assessment-leaderboard-body">
                                        <?php foreach ($leaderboard as $row): ?>
                                            <tr>
                                                <td>
                                                    <strong style="color: <?php echo $row['rank'] === 1 ? 'var(--warning)' : 'var(--text-secondary)'; ?>;">
                                                        #<?php echo (int) $row['rank']; ?>
                                                    </strong>
                                                </td>
                                                <td>
                                                    <div style="font-weight: 600; color: var(--text-primary);">
                                                        <?php echo htmlspecialchars($row['full_name']); ?>
                                                    </div>
                                                    <div style="font-size: 0.72rem; color: var(--text-muted);">
                                                        <?php echo htmlspecialchars($row['email']); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="font-size: 0.76rem; color: var(--text-secondary);">
                                                        <?php echo (int) $row['completed_tasks']; ?> tasks &bull;
                                                        <?php echo (int) $row['proposals_created']; ?> proposals (<?php echo (int) $row['proposals_approved']; ?> approved) &bull;
                                                        <?php echo (int) $row['votes_cast']; ?> votes &bull;
                                                        <?php echo (int) $row['comments_posted']; ?> comments
                                                    </div>
                                                </td>
                                                <td>
                                                    <strong><?php echo (int) $row['points']; ?></strong>
                                                </td>
                                                <td style="min-width: 110px;">
                                                    <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 4px;">
                                                        <?php echo number_format((float) $row['percentage'], 1); ?>%
                                                    </div>
                                                    <div class="progress-bar-wrap" style="height: 6px;">
                                                        <div class="progress-bar-fill blue" style="width: <?php echo min(100, (float) $row['percentage']); ?>%;"></div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="status-badge status-approved" style="font-weight: 700;">
                                                        <?php echo number_format((float) $row['mark'], 2); ?> / <?php echo htmlspecialchars((string) $config['max_score']); ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <h4 class="empty-state-title">No students in this team</h4>
                                <p class="empty-state-text">Assign student members to this team to compute marks and standings.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<script>
(() => {
    const inputs = document.querySelectorAll('.live-recalc-input');
    const tbody = document.getElementById('assessment-leaderboard-body');
    const summaryEl = document.getElementById('assessment-summary-subtitle');
    const statusBadge = document.getElementById('live-sync-status');
    const teamId = document.getElementById('cfg-team-id')?.value;

    if (!inputs.length || !tbody || !teamId) return;

    let debounceTimer = null;

    async function recalculateLive() {
        const params = new URLSearchParams({
            team_id: teamId,
            max_score: document.getElementById('cfg-max-score').value || 50,
            weight_task: document.getElementById('cfg-w-task').value || 0,
            weight_approved: document.getElementById('cfg-w-approved').value || 0,
            weight_proposal: document.getElementById('cfg-w-proposal').value || 0,
            weight_vote: document.getElementById('cfg-w-vote').value || 0,
            weight_comment: document.getElementById('cfg-w-comment').value || 0,
        });

        if (statusBadge) statusBadge.textContent = 'Calculating...';

        try {
            const res = await fetch('../api/leaderboard.php?' + params.toString());
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const maxScore = data.config.max_score;
            if (summaryEl) {
                summaryEl.innerHTML = `Total Team Points: <strong>${data.total_points}</strong> &bull; Max Score: <strong>${maxScore}</strong> marks`;
            }

            tbody.innerHTML = data.leaderboard.map((row) => `
                <tr>
                    <td><strong style="color: ${row.rank === 1 ? 'var(--warning)' : 'var(--text-secondary)'};">#${row.rank}</strong></td>
                    <td>
                        <div style="font-weight: 600; color: var(--text-primary);">${escapeHtml(row.full_name)}</div>
                        <div style="font-size: 0.72rem; color: var(--text-muted);">${escapeHtml(row.email)}</div>
                    </td>
                    <td>
                        <div style="font-size: 0.76rem; color: var(--text-secondary);">
                            ${row.completed_tasks} tasks &bull;
                            ${row.proposals_created} proposals (${row.proposals_approved} approved) &bull;
                            ${row.votes_cast} votes &bull;
                            ${row.comments_posted} comments
                        </div>
                    </td>
                    <td><strong>${row.points}</strong></td>
                    <td style="min-width: 110px;">
                        <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 4px;">${Number(row.percentage).toFixed(1)}%</div>
                        <div class="progress-bar-wrap" style="height: 6px;">
                            <div class="progress-bar-fill blue" style="width: ${Math.min(100, row.percentage)}%;"></div>
                        </div>
                    </td>
                    <td>
                        <span class="status-badge status-approved" style="font-weight: 700;">
                            ${Number(row.mark).toFixed(2)} / ${maxScore}
                        </span>
                    </td>
                </tr>
            `).join('');

            if (statusBadge) statusBadge.textContent = 'Live Preview';
        } catch (e) {
            if (statusBadge) statusBadge.textContent = 'Offline';
        }
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    inputs.forEach((input) => {
        input.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(recalculateLive, 220);
        });
    });
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
