<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/activity.php';

if (!function_exists('markNotificationsRead')) {
    function markNotificationsRead(PDO $pdo, int $userId, ?int $notificationId = null): void
    {
        if ($userId <= 0) {
            return;
        }

        if ($notificationId !== null && $notificationId > 0) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            $stmt->execute([$notificationId, $userId]);
        } else {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
            $stmt->execute([$userId]);
        }
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $currentUserId > 0) {
    $rawNotifId = $_POST['notification_id'] ?? null;
    $notifId = ($rawNotifId !== null && $rawNotifId !== '' && ctype_digit((string)$rawNotifId))
        ? (int)$rawNotifId
        : null;

    markNotificationsRead($pdo, $currentUserId, $notifId);

    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
        strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if ($isAjax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true]);
        exit;
    }

    $rawRedirect = trim((string)($_POST['redirect'] ?? ''));
    if (
        $rawRedirect !== '' &&
        !str_starts_with($rawRedirect, 'http://') &&
        !str_starts_with($rawRedirect, 'https://') &&
        !str_starts_with($rawRedirect, '//')
    ) {
        header("Location: " . ltrim($rawRedirect, '/'));
        exit;
    }
}

$referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
$safeReferer = 'index.php';

if ($referer !== '') {
    $parsedHost = parse_url($referer, PHP_URL_HOST);
    $currentHost = $_SERVER['HTTP_HOST'] ?? '';
    if ($parsedHost === null || ($currentHost !== '' && strcasecmp((string)$parsedHost, explode(':', $currentHost)[0]) === 0)) {
        $safeReferer = $referer;
    }
}

header("Location: " . $safeReferer);
exit;