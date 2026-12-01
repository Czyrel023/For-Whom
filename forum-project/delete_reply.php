<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Ensure user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$reply_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($reply_id <= 0) {
    header("Location: index.php");
    exit;
}

// Fetch the post to verify ownership/role and grab topic_id for redirection
$stmt = $pdo->prepare("SELECT * FROM posts WHERE id = ?");
$stmt->execute([$reply_id]);
$reply = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$reply) {
    header("Location: index.php");
    exit;
}

// Determine if current user is admin (check session first, fallback to DB)
$currentUserId = (int)$_SESSION['user_id'];
$currentRole = $_SESSION['role'] ?? null;

if ($currentRole === null) {
    $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $roleStmt->execute([$currentUserId]);
    $currentRole = $roleStmt->fetchColumn() ?: 'user';
    $_SESSION['role'] = $currentRole;
}

$isOwner = ((int)$reply['user_id'] === $currentUserId);
$isAdmin = ($currentRole === 'admin');

if ($isOwner || $isAdmin) {
    $topic_id = (int)$reply['topic_id'];

    // Delete associated image file from uploads folder if it exists
    if (!empty($reply['image'])) {
        $safeImage = basename($reply['image']);
        $uploadPath = __DIR__ . '/assets/uploads/' . $safeImage;
        if (is_file($uploadPath)) {
            @unlink($uploadPath);
        }
    }

    $pdo->beginTransaction();
    try {
        // Delete votes associated with this post first
        $delVotes = $pdo->prepare("DELETE FROM post_votes WHERE post_id = ?");
        $delVotes->execute([$reply_id]);

        // Detach nested replies pointing to this parent_id so thread doesn't break
        $detachChildren = $pdo->prepare("UPDATE posts SET parent_id = NULL WHERE parent_id = ?");
        $detachChildren->execute([$reply_id]);

        // Delete the reply itself
        $delReply = $pdo->prepare("DELETE FROM posts WHERE id = ?");
        $delReply->execute([$reply_id]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    header("Location: topic.php?id=" . $topic_id);
    exit;
} else {
    // Unauthorized
    header("Location: index.php");
    exit;
}