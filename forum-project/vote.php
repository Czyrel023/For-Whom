<?php
require_once __DIR__ . '/includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=UTF-8');

if (!isset($_SESSION['user_id']) || (int)$_SESSION['user_id'] <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];

$rawType = $_POST['type'] ?? $_POST['vote_type'] ?? $_GET['type'] ?? $_GET['vote_type'] ?? null;
$vote_type = (is_scalar($rawType) && preg_match('/^-?[1]$/', trim((string)$rawType)))
    ? (int)trim((string)$rawType)
    : 0;

if ($vote_type !== 1 && $vote_type !== -1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
    exit;
}

$rawTarget = strtolower(trim((string)($_POST['target'] ?? $_POST['target_type'] ?? $_GET['target'] ?? $_GET['target_type'] ?? '')));

$rawTopicId = $_POST['topic_id'] ?? $_GET['topic_id'] ?? null;
$rawPostId = $_POST['post_id'] ?? $_GET['post_id'] ?? null;
$rawItemId = $_POST['target_id'] ?? $_POST['id'] ?? $_GET['target_id'] ?? $_GET['id'] ?? null;

$hasValidTopicId = is_scalar($rawTopicId) && ctype_digit(trim((string)$rawTopicId)) && (int)trim((string)$rawTopicId) > 0;
$hasValidPostId = is_scalar($rawPostId) && ctype_digit(trim((string)$rawPostId)) && (int)trim((string)$rawPostId) > 0;
$hasValidItemId = is_scalar($rawItemId) && ctype_digit(trim((string)$rawItemId)) && (int)trim((string)$rawItemId) > 0;

if ($rawTarget === 'topic') {
    $target = 'topic';
    $item_id = $hasValidTopicId ? (int)trim((string)$rawTopicId) : ($hasValidItemId ? (int)trim((string)$rawItemId) : 0);
} elseif ($rawTarget === 'post') {
    $target = 'post';
    $item_id = $hasValidPostId ? (int)trim((string)$rawPostId) : ($hasValidItemId ? (int)trim((string)$rawItemId) : 0);
} elseif ($hasValidTopicId) {
    $target = 'topic';
    $item_id = (int)trim((string)$rawTopicId);
} elseif ($hasValidPostId) {
    $target = 'post';
    $item_id = (int)trim((string)$rawPostId);
} elseif ($hasValidItemId) {
    $target = 'post';
    $item_id = (int)trim((string)$rawItemId);
} else {
    $target = '';
    $item_id = 0;
}

if (($target !== 'topic' && $target !== 'post') || $item_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
    exit;
}

if ($target === 'topic') {
    $table = 'topic_votes';
    $column = 'topic_id';
    $existsStmt = $pdo->prepare("SELECT id FROM topics WHERE id = ?");
} else {
    $table = 'post_votes';
    $column = 'post_id';
    $existsStmt = $pdo->prepare("SELECT id FROM posts WHERE id = ?");
}

$existsStmt->execute([$item_id]);
if (!$existsStmt->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => ucfirst($target) . ' not found']);
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT vote_type FROM {$table} WHERE {$column} = ? AND user_id = ? FOR UPDATE");
    $stmt->execute([$item_id, $user_id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        if ((int)$existing['vote_type'] === $vote_type) {
            $delStmt = $pdo->prepare("DELETE FROM {$table} WHERE {$column} = ? AND user_id = ?");
            $delStmt->execute([$item_id, $user_id]);
        } else {
            $updStmt = $pdo->prepare("UPDATE {$table} SET vote_type = ? WHERE {$column} = ? AND user_id = ?");
            $updStmt->execute([$vote_type, $item_id, $user_id]);
        }
    } else {
        $insStmt = $pdo->prepare("INSERT INTO {$table} ({$column}, user_id, vote_type) VALUES (?, ?, ?)");
        $insStmt->execute([$item_id, $user_id, $vote_type]);
    }

    $summaryStmt = $pdo->prepare("
        SELECT
            (SELECT COALESCE(SUM(vote_type), 0) FROM {$table} WHERE {$column} = ?) AS score,
            (SELECT vote_type FROM {$table} WHERE {$column} = ? AND user_id = ?) AS user_vote
    ");
    $summaryStmt->execute([$item_id, $item_id, $user_id]);
    $result = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'target' => $target,
        'id' => $item_id,
        'score' => (int)($result['score'] ?? 0),
        'user_vote' => isset($result['user_vote']) && $result['user_vote'] !== null ? (int)$result['user_vote'] : 0,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to record vote']);
}