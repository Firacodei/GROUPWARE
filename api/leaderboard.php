<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_helper.php';
require_once __DIR__ . '/../includes/assessment_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit;
}

ensureGroupwareSchema($conn);

$userId = (int) $_SESSION['user_id'];
$role = (string) $_SESSION['role'];
$teamId = filter_input(INPUT_GET, 'team_id', FILTER_VALIDATE_INT);

if ($role === 'student') {
    $tStmt = $conn->prepare("SELECT team_id FROM team_members WHERE user_id = ? LIMIT 1");
    $tStmt->execute([$userId]);
    $studentTeamId = (int) ($tStmt->fetchColumn() ?: 0);

    if (!$studentTeamId) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'You are not assigned to a team.']);
        exit;
    }
    $teamId = $studentTeamId;
} elseif (!$teamId || $teamId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid team_id is required.']);
    exit;
}

// Optional live preview overrides for instructors/admins
$overrideConfig = null;
if (in_array($role, ['instructor', 'admin'], true) && isset($_GET['max_score'])) {
    $base = getTeamAssessmentConfig($conn, $teamId);
    $overrideConfig = [
        'team_id' => $teamId,
        'title' => $base['title'],
        'max_score' => max(1.0, (float) $_GET['max_score']),
        'weight_task' => isset($_GET['weight_task']) ? max(0, (int) $_GET['weight_task']) : $base['weight_task'],
        'weight_proposal' => isset($_GET['weight_proposal']) ? max(0, (int) $_GET['weight_proposal']) : $base['weight_proposal'],
        'weight_approved' => isset($_GET['weight_approved']) ? max(0, (int) $_GET['weight_approved']) : $base['weight_approved'],
        'weight_vote' => isset($_GET['weight_vote']) ? max(0, (int) $_GET['weight_vote']) : $base['weight_vote'],
        'weight_comment' => isset($_GET['weight_comment']) ? max(0, (int) $_GET['weight_comment']) : $base['weight_comment'],
    ];
}

try {
    $result = calculateTeamLeaderboard($conn, $teamId, $overrideConfig);

    // Pending proposals count for live badge refresh
    $pStmt = $conn->prepare("SELECT COUNT(*) FROM proposals WHERE team_id = ? AND status = 'pending'");
    $pStmt->execute([$teamId]);
    $pendingProposals = (int) $pStmt->fetchColumn();

    echo json_encode([
        'success' => true,
        'team_id' => $teamId,
        'pending_proposals' => $pendingProposals,
        'config' => $result['config'],
        'total_points' => $result['total_points'],
        'leaderboard' => $result['leaderboard'],
        'updated_at' => date('g:i:s A'),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (PDOException $e) {
    error_log('Leaderboard API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not calculate leaderboard.']);
}
