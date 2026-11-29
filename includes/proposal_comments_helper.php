<?php
/**
 * GROUPWARE - Proposal Discussion & Comments Helper
 * Shared backend & rendering helpers for proposal comments across roles.
 */

/**
 * Process a proposal comment submission with CSRF and permission checks.
 */
function handleProposalCommentPost(PDO $conn, int $userId, string $userRole, ?int $userTeamId = null): ?array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'add_comment') {
        return null;
    }

    $postedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($postedToken) || !is_string($sessionToken) || !hash_equals($sessionToken, $postedToken)) {
        return ['success' => false, 'message' => 'Session check failed. Please refresh and try again.'];
    }

    $proposalId = filter_input(INPUT_POST, 'proposal_id', FILTER_VALIDATE_INT);
    $commentText = trim((string) ($_POST['comment'] ?? ''));

    if (!$proposalId || $proposalId < 1) {
        return ['success' => false, 'message' => 'Invalid proposal selected.'];
    }
    if ($commentText === '') {
        return ['success' => false, 'message' => 'Comment cannot be empty.'];
    }
    if (strlen($commentText) > 2000) {
        return ['success' => false, 'message' => 'Comment must be 2000 characters or fewer.'];
    }

    try {
        $propStmt = $conn->prepare("SELECT id, team_id, title FROM proposals WHERE id = ?");
        $propStmt->execute([$proposalId]);
        $proposal = $propStmt->fetch(PDO::FETCH_ASSOC);

        if (!$proposal) {
            return ['success' => false, 'message' => 'Proposal not found.'];
        }

        if ($userRole === 'student' && $userTeamId !== null && (int) $proposal['team_id'] !== $userTeamId) {
            return ['success' => false, 'message' => 'You can only comment on proposals in your own team.'];
        }

        $ins = $conn->prepare("
            INSERT INTO proposal_comments (proposal_id, user_id, comment)
            VALUES (?, ?, ?)
        ");
        $ins->execute([$proposalId, $userId, $commentText]);

        if (function_exists('logActivity')) {
            logActivity(
                $conn,
                $userId,
                (int) $proposal['team_id'],
                'proposal_commented',
                "Commented on proposal: \"{$proposal['title']}\"",
                'proposal',
                $proposalId
            );
        }

        return ['success' => true, 'message' => 'Comment posted.', 'proposal_id' => $proposalId];
    } catch (PDOException $e) {
        error_log("Proposal comment error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Could not post comment. Please try again.'];
    }
}

/**
 * Fetch all comments grouped by proposal_id for an array of proposal IDs.
 */
function getProposalCommentsMap(PDO $conn, array $proposalIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $proposalIds), fn($id) => $id > 0)));
    if (empty($ids)) {
        return [];
    }

    $map = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("
            SELECT pc.id, pc.proposal_id, pc.comment, pc.created_at,
                   u.full_name, u.role
            FROM proposal_comments pc
            LEFT JOIN users u ON pc.user_id = u.id
            WHERE pc.proposal_id IN ($placeholders)
            ORDER BY pc.created_at ASC
        ");
        $stmt->execute($ids);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['proposal_id']][] = $row;
        }
    } catch (PDOException $e) {
        error_log("Fetch proposal comments error: " . $e->getMessage());
    }

    return $map;
}

/**
 * Render the discussion thread and inline comment composer for a proposal card.
 */
function renderProposalDiscussionBlock(int $proposalId, array $comments, string $csrfToken, string $actionUrl): void {
    $count = count($comments);
    ?>
    <div class="comment-thread">
        <div class="comment-thread-header">
            <span style="display: inline-flex; align-items: center; gap: 6px; font-size: 0.8rem; font-weight: 600; color: var(--text-secondary);">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
                </svg>
                Discussion (<?php echo $count; ?>)
            </span>
        </div>

        <?php if ($count > 0): ?>
            <div class="comment-list">
                <?php foreach ($comments as $c): ?>
                    <div class="comment-item">
                        <div class="user-avatar-circle" style="width: 26px; height: 26px; font-size: 0.7rem; flex-shrink: 0;">
                            <?php echo strtoupper(substr($c['full_name'] ?? 'U', 0, 1)); ?>
                        </div>
                        <div class="comment-bubble">
                            <div class="comment-meta">
                                <strong><?php echo htmlspecialchars($c['full_name'] ?? 'Team Member'); ?></strong>
                                <span class="badge-role" style="font-size: 0.65rem; padding: 1px 6px;">
                                    <?php echo htmlspecialchars(function_exists('getRoleLabel') ? getRoleLabel($c['role'] ?? 'student') : ucfirst($c['role'] ?? 'member')); ?>
                                </span>
                                <span class="comment-time"><?php echo date('M j &bull; g:i A', strtotime($c['created_at'])); ?></span>
                            </div>
                            <p class="comment-text"><?php echo nl2br(htmlspecialchars($c['comment'])); ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?php echo htmlspecialchars($actionUrl); ?>" class="comment-form">
            <input type="hidden" name="action" value="add_comment">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="proposal_id" value="<?php echo $proposalId; ?>">
            <input
                type="text"
                name="comment"
                class="form-control"
                placeholder="Add a comment or question about this proposal..."
                maxlength="2000"
                required
                style="padding: 8px 12px; font-size: 0.84rem;"
            >
            <button type="submit" class="btn btn-secondary btn-sm" style="height: 36px; flex-shrink: 0;">
                Post Comment
            </button>
        </form>
    </div>
    <?php
}
