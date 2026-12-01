<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit;
}

if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$reporterId = (int)$_SESSION['user_id'];
$targetType = ($_POST['target_type'] ?? '') === 'post' ? 'post' : 'topic';
$targetId = (int)($_POST['target_id'] ?? 0);
$topicId = (int)($_POST['topic_id'] ?? ($targetType === 'topic' ? $targetId : 0));
$reason = $_POST['reason'] ?? 'other';
$details = trim((string)($_POST['details'] ?? ''));

$allowedReasons = ['spam', 'harassment', 'off_topic', 'misinformation', 'other'];
if (!in_array($reason, $allowedReasons, true)) {
    $reason = 'other';
}

$redirectUrl = $topicId > 0
    ? "topic.php?id=" . $topicId
    : "index.php";

if ($targetId <= 0) {
    header("Location: " . $redirectUrl . "?report_status=invalid");
    exit;
}

// Verify target exists in topics or posts
if ($targetType === 'topic') {
    $checkStmt = $pdo->prepare("SELECT id FROM topics WHERE id = ?");
    $checkStmt->execute([$targetId]);
    $row = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        header("Location: index.php?report_status=not_found");
        exit;
    }
    $redirectUrl = "topic.php?id=" . (int)$row['id'];
} else {
    $checkStmt = $pdo->prepare("SELECT id, topic_id FROM posts WHERE id = ?");
    $checkStmt->execute([$targetId]);
    $row = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        header("Location: " . $redirectUrl . "?report_status=not_found");
        exit;
    }
    $redirectUrl = "topic.php?id=" . (int)$row['topic_id'] . "#post-" . (int)$row['id'];
}

// Prevent duplicate open reports from the same user for the same item
$dupStmt = $pdo->prepare("
    SELECT id FROM reports
    WHERE reporter_id = ? AND target_type = ? AND target_id = ? AND status = 'open'
    LIMIT 1
");
$dupStmt->execute([$reporterId, $targetType, $targetId]);
if ($dupStmt->fetch()) {
    $sep = str_contains($redirectUrl, '?') ? '&' : '?';
    header("Location: " . $redirectUrl . $sep . "report_status=duplicate");
    exit;
}

$insertStmt = $pdo->prepare("
    INSERT INTO reports (reporter_id, target_type, target_id, reason, details, status)
    VALUES (:reporter_id, :target_type, :target_id, :reason, :details, 'open')
");
$insertStmt->execute([
    ':reporter_id' => $reporterId,
    ':target_type' => $targetType,
    ':target_id' => $targetId,
    ':reason' => $reason,
    ':details' => $details !== '' ? mb_substr($details, 0, 1000) : null,
]);

$sep = str_contains($redirectUrl, '?') ? '&' : '?';
header("Location: " . $redirectUrl . $sep . "report_status=submitted");
exit;