<?php
/**
 * GROUPWARE - Automated Individual Assessment & Leaderboard Engine
 * Computes real participation scores, contribution percentages, and distributed marks.
 */

/**
 * Fetch saved assessment configuration for a team, or return sensible defaults.
 */
function getTeamAssessmentConfig(PDO $conn, int $teamId): array {
    $defaults = [
        'team_id' => $teamId,
        'title' => 'Group Project Assessment',
        'max_score' => 50.0,
        'weight_task' => 3,
        'weight_proposal' => 2,
        'weight_approved' => 3,
        'weight_vote' => 1,
        'weight_comment' => 1,
    ];

    try {
        $stmt = $conn->prepare("SELECT * FROM team_assessments WHERE team_id = ? LIMIT 1");
        $stmt->execute([$teamId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'team_id' => (int) $row['team_id'],
                'title' => (string) $row['title'],
                'max_score' => (float) $row['max_score'],
                'weight_task' => (int) $row['weight_task'],
                'weight_proposal' => (int) $row['weight_proposal'],
                'weight_approved' => (int) $row['weight_approved'],
                'weight_vote' => (int) $row['weight_vote'],
                'weight_comment' => (int) $row['weight_comment'],
            ];
        }
    } catch (PDOException $e) {
        // Return defaults if table not ready
    }

    return $defaults;
}

/**
 * Calculate live leaderboard, contribution percentages, and distributed marks for a team.
 */
function calculateTeamLeaderboard(PDO $conn, int $teamId, ?array $overrideConfig = null): array {
    $config = $overrideConfig ?? getTeamAssessmentConfig($conn, $teamId);

    $maxScore = max(1.0, (float) ($config['max_score'] ?? 50.0));
    $wTask = max(0, (int) ($config['weight_task'] ?? 3));
    $wProp = max(0, (int) ($config['weight_proposal'] ?? 2));
    $wAppr = max(0, (int) ($config['weight_approved'] ?? 3));
    $wVote = max(0, (int) ($config['weight_vote'] ?? 1));
    $wComm = max(0, (int) ($config['weight_comment'] ?? 1));

    $membersStmt = $conn->prepare("
        SELECT u.id, u.full_name, u.email
        FROM team_members tm
        JOIN users u ON tm.user_id = u.id
        WHERE tm.team_id = ? AND u.role = 'student'
        ORDER BY u.full_name ASC
    ");
    $membersStmt->execute([$teamId]);
    $members = $membersStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($members)) {
        return [
            'config' => $config,
            'total_points' => 0,
            'leaderboard' => [],
        ];
    }

    // Aggregate metrics per user for this team
    $tasksStmt = $conn->prepare("
        SELECT assigned_to AS uid, COUNT(*) AS cnt
        FROM tasks
        WHERE team_id = ? AND status = 'completed'
        GROUP BY assigned_to
    ");
    $tasksStmt->execute([$teamId]);
    $tasksMap = $tasksStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $propStmt = $conn->prepare("
        SELECT proposed_by AS uid,
               COUNT(*) AS total_cnt,
               SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved_cnt
        FROM proposals
        WHERE team_id = ?
        GROUP BY proposed_by
    ");
    $propStmt->execute([$teamId]);
    $propMap = [];
    foreach ($propStmt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $propMap[(int) $pr['uid']] = [
            'total' => (int) $pr['total_cnt'],
            'approved' => (int) $pr['approved_cnt'],
        ];
    }

    $voteStmt = $conn->prepare("
        SELECT pv.user_id AS uid, COUNT(*) AS cnt
        FROM proposal_votes pv
        JOIN proposals p ON p.id = pv.proposal_id
        WHERE p.team_id = ?
        GROUP BY pv.user_id
    ");
    $voteStmt->execute([$teamId]);
    $voteMap = $voteStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $commMap = [];
    try {
        $commStmt = $conn->prepare("
            SELECT pc.user_id AS uid, COUNT(*) AS cnt
            FROM proposal_comments pc
            JOIN proposals p ON p.id = pc.proposal_id
            WHERE p.team_id = ?
            GROUP BY pc.user_id
        ");
        $commStmt->execute([$teamId]);
        $commMap = $commStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        $commMap = [];
    }

    $rows = [];
    $teamTotalPoints = 0;

    foreach ($members as $m) {
        $uid = (int) $m['id'];
        $completedTasks = (int) ($tasksMap[$uid] ?? 0);
        $proposalsCreated = (int) ($propMap[$uid]['total'] ?? 0);
        $proposalsApproved = (int) ($propMap[$uid]['approved'] ?? 0);
        $votesCast = (int) ($voteMap[$uid] ?? 0);
        $commentsPosted = (int) ($commMap[$uid] ?? 0);

        $points = ($completedTasks * $wTask)
            + ($proposalsCreated * $wProp)
            + ($proposalsApproved * $wAppr)
            + ($votesCast * $wVote)
            + ($commentsPosted * $wComm);

        $teamTotalPoints += $points;

        $rows[] = [
            'user_id' => $uid,
            'full_name' => $m['full_name'],
            'email' => $m['email'],
            'completed_tasks' => $completedTasks,
            'proposals_created' => $proposalsCreated,
            'proposals_approved' => $proposalsApproved,
            'votes_cast' => $votesCast,
            'comments_posted' => $commentsPosted,
            'points' => $points,
            'percentage' => 0.0,
            'mark' => 0.0,
        ];
    }

    foreach ($rows as &$r) {
        if ($teamTotalPoints > 0) {
            $r['percentage'] = round(($r['points'] / $teamTotalPoints) * 100, 1);
            $r['mark'] = round(($r['points'] / $teamTotalPoints) * $maxScore, 2);
        }
    }
    unset($r);

    // Sort highest to lowest by points, then completed tasks, then name
    usort($rows, static function (array $a, array $b): int {
        if ($a['points'] !== $b['points']) {
            return $b['points'] <=> $a['points'];
        }
        if ($a['completed_tasks'] !== $b['completed_tasks']) {
            return $b['completed_tasks'] <=> $a['completed_tasks'];
        }
        return strcmp($a['full_name'], $b['full_name']);
    });

    // Assign rank
    foreach ($rows as $idx => &$r) {
        $r['rank'] = $idx + 1;
    }
    unset($r);

    return [
        'config' => $config,
        'total_points' => $teamTotalPoints,
        'leaderboard' => $rows,
    ];
}
