<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Make sure user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$topic_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($topic_id <= 0) {
    header("Location: index.php");
    exit;
}

// Fetch the topic
$stmt = $pdo->prepare("SELECT * FROM topics WHERE id = ?");
$stmt->execute([$topic_id]);
$topic = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$topic) {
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

$isOwner = ((int)$topic['user_id'] === $currentUserId);
$isAdmin = ($currentRole === 'admin');

if ($isOwner || $isAdmin) {
    $category_id = (int)$topic['category_id'];

    // Check if `topics` has an `image` column
    $hasTopicImageCol = false;
    $colStmt = $pdo->query("SHOW COLUMNS FROM topics");
    foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if (($col['Field'] ?? '') === 'image') {
            $hasTopicImageCol = true;
            break;
        }
    }

    // Collect candidate image filenames from posts in this topic (and the topic itself if present)
    $candidateImages = [];

    $imgStmt = $pdo->prepare("SELECT image FROM posts WHERE topic_id = ? AND image IS NOT NULL AND image != ''");
    $imgStmt->execute([$topic_id]);
    foreach ($imgStmt->fetchAll(PDO::FETCH_COLUMN) as $imgFile) {
        $safeName = basename(str_replace('\\', '/', (string)$imgFile));
        if ($safeName !== '') {
            $candidateImages[$safeName] = true;
        }
    }

    if ($hasTopicImageCol && !empty($topic['image'])) {
        $safeTopicImg = basename(str_replace('\\', '/', (string)$topic['image']));
        if ($safeTopicImg !== '') {
            $candidateImages[$safeTopicImg] = true;
        }
    }

    $pdo->beginTransaction();
    try {
        // Delete votes tied to posts in this topic from `post_votes`
        $delVotes = $pdo->prepare("
            DELETE pv FROM post_votes pv
            INNER JOIN posts p ON pv.post_id = p.id
            WHERE p.topic_id = ?
        ");
        $delVotes->execute([$topic_id]);

        // Delete related posts first to avoid orphaned data
        $delPosts = $pdo->prepare("DELETE FROM posts WHERE topic_id = ?");
        $delPosts->execute([$topic_id]);

        // Delete the topic itself
        $delTopic = $pdo->prepare("DELETE FROM topics WHERE id = ?");
        $delTopic->execute([$topic_id]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Delete image files in assets/uploads/ only if no remaining post or topic references them
    $uploadsRoot = realpath(__DIR__ . '/assets/uploads');
    if ($uploadsRoot) {
        $checkPostImg = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE image = ?");
        $checkTopicImg = $hasTopicImageCol ? $pdo->prepare("SELECT COUNT(*) FROM topics WHERE image = ?") : null;

        foreach (array_keys($candidateImages) as $safeName) {
            $checkPostImg->execute([$safeName]);
            if ((int)$checkPostImg->fetchColumn() > 0) {
                continue;
            }

            if ($checkTopicImg !== null) {
                $checkTopicImg->execute([$safeName]);
                if ((int)$checkTopicImg->fetchColumn() > 0) {
                    continue;
                }
            }

            $fullPath = realpath(__DIR__ . '/assets/uploads/' . $safeName);
            if ($fullPath && str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
                @unlink($fullPath);
            }
        }
    }

    header("Location: category.php?id=" . $category_id);
    exit;
} else {
    header("Location: index.php");
    exit;
}