<?php

function logModerationAction(
    PDO $pdo,
    int $adminId,
    string $actionType,
    string $targetType,
    ?int $targetId,
    string $details
): void {
    if ($adminId <= 0) {
        return;
    }

    $trimmedDetails = mb_substr(trim($details), 0, 500);
    if ($trimmedDetails === '') {
        $trimmedDetails = $actionType . ' on ' . $targetType;
    }

    $stmt = $pdo->prepare("
        INSERT INTO moderation_logs (admin_id, action_type, target_type, target_id, details)
        VALUES (:admin_id, :action_type, :target_type, :target_id, :details)
    ");
    $stmt->execute([
        ':admin_id' => $adminId,
        ':action_type' => $actionType,
        ':target_type' => $targetType,
        ':target_id' => $targetId,
        ':details' => $trimmedDetails,
    ]);
}