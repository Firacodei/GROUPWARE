<?php
session_start();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/activity_logger.php";
require_once __DIR__ . "/../includes/auth.php";

requireAuth('admin', '../login.php');

$adminId = (int) $_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$successMessage = $_SESSION['admin_teams_flash'] ?? '';
unset($_SESSION['admin_teams_flash']);
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Session validation failed. Please refresh and try again.';
    } elseif ($action === 'create_team') {
        $teamName = trim((string) ($_POST['team_name'] ?? ''));

        if ($teamName === '') {
            $errorMessage = 'Team workspace name is required.';
        } elseif (strlen($teamName) > 100) {
            $errorMessage = 'Team name must be 100 characters or fewer.';
        } else {
            try {
                $check = $conn->prepare("SELECT id FROM teams WHERE team_name = ?");
                $check->execute([$teamName]);
                if ($check->fetch()) {
                    $errorMessage = 'A team workspace with that name already exists.';
                } else {
                    $stmt = $conn->prepare("INSERT INTO teams (team_name) VALUES (?)");
                    $stmt->execute([$teamName]);
                    $newTeamId = (int) $conn->lastInsertId();

                    logActivity(
                        $conn,
                        $adminId,
                        $newTeamId,
                        'team_created',
                        "Created new team workspace: \"$teamName\"",
                        'team',
                        $newTeamId
                    );

                    $_SESSION['admin_teams_flash'] = "Workspace \"$teamName\" created successfully.";
                    header("Location: teams.php");
                    exit;
                }
            } catch (PDOException $e) {
                error_log('Create team error: ' . $e->getMessage());
                $errorMessage = 'Could not create team workspace.';
            }
        }
    } elseif ($action === 'assign_member') {
        $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

        if (!$teamId || $teamId < 1 || !$userId || $userId < 1) {
            $errorMessage = 'Please select both a team and a user.';
        } else {
            try {
                $exists = $conn->prepare("SELECT COUNT(*) FROM team_members WHERE team_id = ? AND user_id = ?");
                $exists->execute([$teamId, $userId]);

                if ((int) $exists->fetchColumn() > 0) {
                    $errorMessage = 'That user is already a member of the selected team.';
                } else {
                    $ins = $conn->prepare("INSERT INTO team_members (team_id, user_id) VALUES (?, ?)");
                    $ins->execute([$teamId, $userId]);

                    $uName = $conn->prepare("SELECT full_name FROM users WHERE id = ?");
                    $uName->execute([$userId]);
                    $memberName = $uName->fetchColumn() ?: 'User';

                    $tName = $conn->prepare("SELECT team_name FROM teams WHERE id = ?");
                    $tName->execute([$teamId]);
                    $teamName = $tName->fetchColumn() ?: 'Workspace';

                    logActivity(
                        $conn,
                        $adminId,
                        $teamId,
                        'member_assigned',
                        "Added $memberName to $teamName",
                        'team',
                        $teamId
                    );

                    $_SESSION['admin_teams_flash'] = "$memberName added to \"$teamName\".";
                    header("Location: teams.php");
                    exit;
                }
            } catch (PDOException $e) {
                error_log('Assign member error: ' . $e->getMessage());
                $errorMessage = 'Could not assign member to team.';
            }
        }
    } elseif ($action === 'remove_member') {
        $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

        if (!$teamId || $teamId < 1 || !$userId || $userId < 1) {
            $errorMessage = 'Invalid team or member selection.';
        } else {
            try {
                $del = $conn->prepare("DELETE FROM team_members WHERE team_id = ? AND user_id = ?");
                $del->execute([$teamId, $userId]);

                logActivity(
                    $conn,
                    $adminId,
                    $teamId,
                    'member_removed',
                    "Removed user #$userId from team #$teamId",
                    'team',
                    $teamId
                );

                $_SESSION['admin_teams_flash'] = "Member removed from workspace.";
                header("Location: teams.php");
                exit;
            } catch (PDOException $e) {
                error_log('Remove member error: ' . $e->getMessage());
                $errorMessage = 'Could not remove member from team.';
            }
        }
    }
}

// Fetch teams, their members, and all users for assignment
$teams = [];
$teamMembersMap = [];
$allUsers = [];

try {
    $teams = $conn->query("
        SELECT t.id, t.team_name,
               (SELECT COUNT(*) FROM tasks WHERE team_id = t.id) AS task_count,
               (SELECT COUNT(*) FROM proposals WHERE team_id = t.id) AS proposal_count
        FROM teams t
        ORDER BY t.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $membersStmt = $conn->query("
        SELECT tm.team_id, u.id AS user_id, u.full_name, u.email, u.role
        FROM team_members tm
        JOIN users u ON tm.user_id = u.id
        ORDER BY u.full_name ASC
    ");
    foreach ($membersStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $teamMembersMap[(int) $row['team_id']][] = $row;
    }

    $allUsers = $conn->query("
        SELECT id, full_name, email, role
        FROM users
        ORDER BY full_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Admin teams fetch error: ' . $e->getMessage());
    $errorMessage = 'Could not load team workspaces.';
}

$pageTitle = "Team Workspaces";
$pageTitleHeader = "Teams";
$activeNav = "teams";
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
                    <h1 class="page-title">Team Workspaces &amp; Roster</h1>
                    <p class="page-subtitle">Create new project workspaces and manage team member enrollments.</p>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span><?php echo htmlspecialchars($successMessage); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger" role="alert">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="8" x2="12" y2="12"></line>
                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                    </svg>
                    <span><?php echo htmlspecialchars($errorMessage); ?></span>
                </div>
            <?php endif; ?>

            <div class="grid-1-2">
                <!-- Left Column: Create Team & Assign Member -->
                <div style="display: flex; flex-direction: column; gap: 22px;">
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <h3 class="card-title">Create Team Workspace</h3>
                                <p class="card-subtitle">Provision a new group for projects</p>
                            </div>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="teams.php">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                <input type="hidden" name="action" value="create_team">

                                <div class="form-group">
                                    <label for="team_name" class="form-label">Workspace Name</label>
                                    <input
                                        type="text"
                                        id="team_name"
                                        name="team_name"
                                        class="form-control"
                                        maxlength="100"
                                        placeholder="e.g. Platform Engineering"
                                        required
                                    >
                                </div>

                                <button type="submit" class="btn btn-primary" style="width: 100%;">
                                    Create Workspace
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div>
                                <h3 class="card-title">Assign Member to Team</h3>
                                <p class="card-subtitle">Enroll a user into a workspace</p>
                            </div>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="teams.php">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                <input type="hidden" name="action" value="assign_member">

                                <div class="form-group">
                                    <label for="assign_team_id" class="form-label">Target Workspace</label>
                                    <select name="team_id" id="assign_team_id" class="form-select" required>
                                        <option value="">Select workspace...</option>
                                        <?php foreach ($teams as $t): ?>
                                            <option value="<?php echo (int) $t['id']; ?>">
                                                <?php echo htmlspecialchars($t['team_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="assign_user_id" class="form-label">User Account</label>
                                    <select name="user_id" id="assign_user_id" class="form-select" required>
                                        <option value="">Select user...</option>
                                        <?php foreach ($allUsers as $u): ?>
                                            <option value="<?php echo (int) $u['id']; ?>">
                                                <?php echo htmlspecialchars($u['full_name']); ?> (<?php echo getRoleLabel($u['role']); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <button type="submit" class="btn btn-secondary" style="width: 100%;">
                                    Add to Workspace
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Teams List & Rosters -->
                <div style="display: flex; flex-direction: column; gap: 18px;">
                    <?php if (!empty($teams)): ?>
                        <?php foreach ($teams as $t): ?>
                            <?php
                                $tid = (int) $t['id'];
                                $members = $teamMembersMap[$tid] ?? [];
                            ?>
                            <div class="card">
                                <div class="card-header">
                                    <div>
                                        <h3 class="card-title">
                                            <?php echo htmlspecialchars($t['team_name']); ?>
                                            <span style="font-family: var(--font-mono); font-size: 0.78rem; color: var(--text-muted); font-weight: 500; margin-left: 6px;">#<?php echo $tid; ?></span>
                                        </h3>
                                        <p class="card-subtitle">
                                            <?php echo count($members); ?> member(s) &bull;
                                            <?php echo (int) $t['task_count']; ?> task(s) &bull;
                                            <?php echo (int) $t['proposal_count']; ?> proposal(s)
                                        </p>
                                    </div>
                                    <span class="status-badge status-approved">Active</span>
                                </div>
                                <div class="card-body">
                                    <?php if (!empty($members)): ?>
                                        <div style="display: flex; flex-wrap: wrap; gap: 10px;">
                                            <?php foreach ($members as $m): ?>
                                                <div style="display: inline-flex; align-items: center; gap: 8px; padding: 6px 10px; background: var(--bg-elevated); border: 1px solid var(--border); border-radius: var(--radius-md); font-size: 0.82rem;">
                                                    <div class="user-avatar-circle" style="width: 22px; height: 22px; font-size: 0.65rem;">
                                                        <?php echo strtoupper(substr($m['full_name'], 0, 1)); ?>
                                                    </div>
                                                    <span style="font-weight: 600; color: var(--text-primary);"><?php echo htmlspecialchars($m['full_name']); ?></span>
                                                    <span style="color: var(--text-muted); font-size: 0.72rem;"><?php echo htmlspecialchars(getRoleLabel($m['role'])); ?></span>
                                                    <form method="POST" action="teams.php" style="display: inline; margin-left: 4px;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                        <input type="hidden" name="action" value="remove_member">
                                                        <input type="hidden" name="team_id" value="<?php echo $tid; ?>">
                                                        <input type="hidden" name="user_id" value="<?php echo (int) $m['user_id']; ?>">
                                                        <button
                                                            type="submit"
                                                            title="Remove from team"
                                                            style="color: var(--text-muted); padding: 2px; display: inline-flex;"
                                                            data-confirm="Remove <?php echo htmlspecialchars($m['full_name']); ?> from <?php echo htmlspecialchars($t['team_name']); ?>?"
                                                        >
                                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                                        </button>
                                                    </form>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <p style="font-size: 0.84rem; color: var(--text-muted); margin: 0;">No members assigned to this workspace yet.</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="card">
                            <div class="empty-state">
                                <h4 class="empty-state-title">No team workspaces yet</h4>
                                <p class="empty-state-text">Use the form on the left to create your first workspace.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
