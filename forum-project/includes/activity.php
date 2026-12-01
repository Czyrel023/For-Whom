<?php

function getUnreadNotifications(PDO $pdo, int $userId, int $limit = 8): array
{
    if ($userId <= 0) {
        return ['unread_count' => 0, 'items' => []];
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $countStmt->execute([$userId]);
    $unreadCount = (int)$countStmt->fetchColumn();

    $listStmt = $pdo->prepare("
        SELECT id, type, message, link, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY is_read ASC, created_at DESC, id DESC
        LIMIT ?
    ");
    $listStmt->bindValue(1, $userId, PDO::PARAM_INT);
    $listStmt->bindValue(2, $limit, PDO::PARAM_INT);
    $listStmt->execute();

    return [
        'unread_count' => $unreadCount,
        'items' => $listStmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

function recordTopicVisit(PDO $pdo, int $userId, int $topicId): void
{
    if ($topicId <= 0) {
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if ($userId > 0) {
        $stmt = $pdo->prepare("
            INSERT INTO recent_visits (user_id, topic_id, visited_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE visited_at = NOW()
        ");
        $stmt->execute([$userId, $topicId]);
    }

    $sessionList = $_SESSION['recent_topic_ids'] ?? [];
    $sessionList = array_values(array_filter(
        array_map('intval', is_array($sessionList) ? $sessionList : []),
        fn(int $id) => $id > 0 && $id !== $topicId
    ));
    array_unshift($sessionList, $topicId);
    $_SESSION['recent_topic_ids'] = array_slice($sessionList, 0, 8);
}

function clearRecentVisits(PDO $pdo, int $userId): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if ($userId > 0) {
        $stmt = $pdo->prepare("DELETE FROM recent_visits WHERE user_id = ?");
        $stmt->execute([$userId]);
    }

    unset($_SESSION['recent_topic_ids']);
}

function getRecentVisitedTopics(PDO $pdo, int $userId, int $limit = 5): array
{
    $topicIds = [];

    if ($userId > 0) {
        $stmt = $pdo->prepare("
            SELECT topic_id
            FROM recent_visits
            WHERE user_id = ?
            ORDER BY visited_at DESC, id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $topicIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } elseif (!empty($_SESSION['recent_topic_ids']) && is_array($_SESSION['recent_topic_ids'])) {
        $topicIds = array_slice(array_map('intval', $_SESSION['recent_topic_ids']), 0, $limit);
    }

    if (empty($topicIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($topicIds), '?'));
    $sql = "
        SELECT
            t.id,
            t.title,
            t.created_at,
            c.name AS category_name,
            COUNT(p.id) AS reply_count
        FROM topics t
        LEFT JOIN categories c ON c.id = t.category_id
        LEFT JOIN posts p ON p.topic_id = t.id
        WHERE t.id IN ({$placeholders})
        GROUP BY t.id, t.title, t.created_at, c.name
    ";
    $qStmt = $pdo->prepare($sql);
    $qStmt->execute($topicIds);
    $rows = $qStmt->fetchAll(PDO::FETCH_ASSOC);

    $byId = [];
    foreach ($rows as $row) {
        $byId[(int)$row['id']] = $row;
    }

    $ordered = [];
    foreach ($topicIds as $id) {
        if (isset($byId[$id])) {
            $ordered[] = $byId[$id];
        }
    }

    return $ordered;
}