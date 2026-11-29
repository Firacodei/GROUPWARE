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

$successMessage = $_SESSION['admin_users_flash'] ?? '';
unset($_SESSION['admin_users_flash']);
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $targetUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Session validation failed. Please refresh and try again.';
    } elseif (!$targetUserId || $targetUserId < 1) {
        $errorMessage = 'Invalid user selected.';
    } else {
        try {
            $userLookup = $conn->prepare("SELECT id, full_name, email, role FROM users WHERE id = ?");
            $userLookup->execute([$targetUserId]);
            $targetUser = $userLookup->fetch(PDO::FETCH_ASSOC);

            if (!$targetUser) {
                $errorMessage = 'User account not found.';
            } elseif ($action === 'update_role') {
                $newRole = $_POST['role'] ?? '';
                $allowedRoles = ['student', 'instructor', 'admin'];

                if (!in_array($newRole, $allowedRoles, true)) {
                    $errorMessage = 'Invalid role selected.';
                } elseif ($targetUserId === $adminId && $newRole !== 'admin') {
                    $errorMessage = 'You cannot remove your own administrator role while signed in.';
                } else {
                    $stmt = $conn->prepare("UPDATE users SET role = ? WHERE id = ?");
                    $stmt->execute([$newRole, $targetUserId]);

                    logActivity(
                        $conn,
                        $adminId,
                        1,
                        'user_role_updated',
                        "Changed {$targetUser['full_name']}'s role from {$targetUser['role']} to $newRole",
                        'user',
                        $targetUserId
                    );

                    $_SESSION['admin_users_flash'] = "Updated {$targetUser['full_name']}'s role to " . getRoleLabel($newRole) . ".";
                    header("Location: users.php");
                    exit;
                }
            } elseif ($action === 'reset_password') {
                $newPassword = $_POST['new_password'] ?? '';
                $confirmPassword = $_POST['confirm_password'] ?? '';

                if (strlen($newPassword) < 8) {
                    $errorMessage = 'New password must be at least 8 characters long.';
                } elseif ($newPassword !== $confirmPassword) {
                    $errorMessage = 'Passwords do not match.';
                } else {
                    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $stmt->execute([$hash, $targetUserId]);

                    logActivity(
                        $conn,
                        $adminId,
                        1,
                        'password_reset',
                        "Reset password for {$targetUser['full_name']} ({$targetUser['email']})",
                        'user',
                        $targetUserId
                    );

                    $_SESSION['admin_users_flash'] = "Password reset successfully for {$targetUser['full_name']}.";
                    header("Location: users.php");
                    exit;
                }
            }
        } catch (PDOException $e) {
            error_log('Admin users action error: ' . $e->getMessage());
            $errorMessage = 'Database error while processing request.';
        }
    }
}

// Filters
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$roleFilter = (string) ($_GET['role'] ?? 'all');
if (!in_array($roleFilter, ['all', 'student', 'instructor', 'admin'], true)) {
    $roleFilter = 'all';
}

$users = [];
try {
    $sql = "
        SELECT u.id, u.full_name, u.email, u.role,
               GROUP_CONCAT(t.team_name ORDER BY t.team_name SEPARATOR ', ') AS team_names
        FROM users u
        LEFT JOIN team_members tm ON tm.user_id = u.id
        LEFT JOIN teams t ON t.id = tm.team_id
        WHERE 1 = 1
    ";
    $params = [];

    if ($searchQuery !== '') {
        $sql .= " AND (u.full_name LIKE :q OR u.email LIKE :q)";
        $params[':q'] = '%' . $searchQuery . '%';
    }
    if ($roleFilter !== 'all') {
        $sql .= " AND u.role = :role";
        $params[':role'] = $roleFilter;
    }

    $sql .= " GROUP BY u.id, u.full_name, u.email, u.role ORDER BY u.id DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Admin users list error: ' . $e->getMessage());
    $errorMessage = 'Could not load user accounts.';
}

$pageTitle = "User Accounts";
$pageTitleHeader = "User Accounts";
$activeNav = "users";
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
                    <h1 class="page-title">User Accounts &amp; Access Control</h1>
                    <p class="page-subtitle">Manage workspace members, update role permissions, and reset account passwords.</p>
                </div>
                <div class="page-actions">
                    <a href="create_user.php" class="btn btn-primary">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="12" y1="5" x2="12" y2="19"></line>
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                        </svg>
                        <span>Add Member</span>
                    </a>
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

            <!-- Search & Role Filter -->
            <div class="card" style="margin-bottom: 22px;">
                <div class="card-body" style="padding: 16px 20px;">
                    <form method="GET" action="users.php" style="display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap;">
                        <div style="flex: 2; min-width: 220px;">
                            <label for="q" class="form-label">Search Users</label>
                            <input
                                type="text"
                                id="q"
                                name="q"
                                class="form-control"
                                placeholder="Search by name or email..."
                                value="<?php echo htmlspecialchars($searchQuery); ?>"
                            >
                        </div>

                        <div style="flex: 1; min-width: 160px;">
                            <label for="role" class="form-label">Filter by Role</label>
                            <select name="role" id="role" class="form-select">
                                <option value="all" <?php echo $roleFilter === 'all' ? 'selected' : ''; ?>>All Roles</option>
                                <option value="student" <?php echo $roleFilter === 'student' ? 'selected' : ''; ?>>Team Member</option>
                                <option value="instructor" <?php echo $roleFilter === 'instructor' ? 'selected' : ''; ?>>Project Lead</option>
                                <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Workspace Admin</option>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-secondary" style="height: 38px;">Filter</button>
                        <?php if ($searchQuery !== '' || $roleFilter !== 'all'): ?>
                            <a href="users.php" class="btn btn-ghost" style="height: 38px;">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <!-- Users Table -->
            <div class="card">
                <div class="card-header">
                    <div>
                        <h3 class="card-title">All Registered Accounts</h3>
                        <p class="card-subtitle"><?php echo count($users); ?> account(s) matched</p>
                    </div>
                </div>
                <div class="card-body" style="padding: 0;">
                    <?php if (!empty($users)): ?>
                        <div class="table-container" style="border: none; border-radius: 0;">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Member</th>
                                        <th>Email</th>
                                        <th>Team(s)</th>
                                        <th>Role</th>
                                        <th style="text-align: right;">Security</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($users as $u): ?>
                                        <tr>
                                            <td>
                                                <span style="font-family: var(--font-mono); color: var(--text-muted); font-size: 0.8rem;">#<?php echo (int) $u['id']; ?></span>
                                            </td>
                                            <td>
                                                <div style="display: flex; align-items: center; gap: 10px;">
                                                    <div class="user-avatar-circle" style="width: 30px; height: 30px; font-size: 0.75rem;">
                                                        <?php echo strtoupper(substr($u['full_name'], 0, 1)); ?>
                                                    </div>
                                                    <div>
                                                        <strong style="color: var(--text-primary); font-size: 0.88rem;"><?php echo htmlspecialchars($u['full_name']); ?></strong>
                                                        <?php if ((int) $u['id'] === $adminId): ?>
                                                            <span style="font-size: 0.68rem; padding: 1px 6px; background: var(--primary-subtle); color: var(--primary); border-radius: 4px; margin-left: 4px;">You</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <span style="color: var(--text-secondary); font-size: 0.84rem;"><?php echo htmlspecialchars($u['email']); ?></span>
                                            </td>
                                            <td>
                                                <span style="color: var(--text-muted); font-size: 0.82rem;">
                                                    <?php echo $u['team_names'] ? htmlspecialchars($u['team_names']) : 'Unassigned'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <form method="POST" action="users.php" style="display: inline-flex; align-items: center; gap: 6px;">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="update_role">
                                                    <input type="hidden" name="user_id" value="<?php echo (int) $u['id']; ?>">
                                                    <select name="role" class="form-select" style="width: auto; padding: 4px 8px; font-size: 0.78rem;" onchange="this.form.submit()" <?php echo ((int) $u['id'] === $adminId) ? 'disabled' : ''; ?>>
                                                        <option value="student" <?php echo $u['role'] === 'student' ? 'selected' : ''; ?>>Team Member</option>
                                                        <option value="instructor" <?php echo $u['role'] === 'instructor' ? 'selected' : ''; ?>>Project Lead</option>
                                                        <option value="admin" <?php echo $u['role'] === 'admin' ? 'selected' : ''; ?>>Workspace Admin</option>
                                                    </select>
                                                </form>
                                            </td>
                                            <td style="text-align: right;">
                                                <button
                                                    type="button"
                                                    class="btn btn-secondary btn-sm open-reset-modal-btn"
                                                    data-user-id="<?php echo (int) $u['id']; ?>"
                                                    data-user-name="<?php echo htmlspecialchars($u['full_name']); ?>"
                                                    data-user-email="<?php echo htmlspecialchars($u['email']); ?>"
                                                >
                                                    Reset Password
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <h4 class="empty-state-title">No users match your filter</h4>
                            <p class="empty-state-text">Try clearing your search query or changing the role filter.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<!-- Reset Password Modal -->
<div class="modal-backdrop" id="reset-password-modal" role="dialog" aria-modal="true" aria-labelledby="reset-modal-title">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="reset-modal-title">Reset User Password</h3>
            <button type="button" class="modal-close-btn" id="close-reset-modal" aria-label="Close modal">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <form method="POST" action="users.php">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="user_id" id="reset-user-id" value="">

            <div class="modal-body">
                <p style="font-size: 0.86rem; color: var(--text-secondary); margin-bottom: 18px;">
                    Setting a new password for <strong id="reset-user-name" style="color: var(--text-primary);"></strong>
                    (<span id="reset-user-email" style="color: var(--text-muted);"></span>).
                </p>

                <div class="form-group">
                    <label for="modal-new-password" class="form-label">New Password</label>
                    <div class="password-input-wrapper">
                        <input
                            type="password"
                            id="modal-new-password"
                            name="new_password"
                            class="form-control"
                            placeholder="Minimum 8 characters"
                            minlength="8"
                            required
                        >
                        <button type="button" class="password-toggle-btn" data-target="modal-new-password">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label for="modal-confirm-password" class="form-label">Confirm New Password</label>
                    <div class="password-input-wrapper">
                        <input
                            type="password"
                            id="modal-confirm-password"
                            name="confirm_password"
                            class="form-control"
                            placeholder="Re-enter new password"
                            minlength="8"
                            required
                        >
                        <button type="button" class="password-toggle-btn" data-target="modal-confirm-password">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancel-reset-modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save New Password</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('reset-password-modal');
    const userIdInput = document.getElementById('reset-user-id');
    const userNameEl = document.getElementById('reset-user-name');
    const userEmailEl = document.getElementById('reset-user-email');
    const closeBtn = document.getElementById('close-reset-modal');
    const cancelBtn = document.getElementById('cancel-reset-modal');

    if (!modal) return;

    const closeModal = () => modal.classList.remove('show');

    document.querySelectorAll('.open-reset-modal-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            userIdInput.value = btn.getAttribute('data-user-id');
            userNameEl.textContent = btn.getAttribute('data-user-name');
            userEmailEl.textContent = btn.getAttribute('data-user-email');
            document.getElementById('modal-new-password').value = '';
            document.getElementById('modal-confirm-password').value = '';
            modal.classList.add('show');
            document.getElementById('modal-new-password').focus();
        });
    });

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
    });
})();
</script>

<?php include __DIR__ . "/../includes/layout_footer.php"; ?>
