<?php
require_once '../includes/db.php';
require_once '../includes/activity.php';
require_once '../includes/moderation.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$adminId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$role = $_SESSION['role'] ?? null;

if ($adminId <= 0) {
    header("Location: ../auth/login.php");
    exit;
}

if ($role === null) {
    $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $roleStmt->execute([$adminId]);
    $role = $roleStmt->fetchColumn() ?: 'user';
    $_SESSION['role'] = $role;
}

if ($role !== 'admin') {
    header("Location: ../index.php");
    exit;
}

$userStmt = $pdo->prepare("SELECT username, display_name, avatar FROM users WHERE id = ?");
$userStmt->execute([$adminId]);
$adminUser = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$username = $adminUser['username'] ?? ($_SESSION['username'] ?? 'Admin');
$displayName = trim((string)($adminUser['display_name'] ?? '')) ?: $username;

$rawAvatar = trim((string)($adminUser['avatar'] ?? ''));
$avatarSrc = null;
if ($rawAvatar !== '') {
    $normalizedAvatar = ltrim(str_replace('\\', '/', $rawAvatar), '/');
    $relPath = str_starts_with($normalizedAvatar, 'assets/uploads/avatars/')
        ? $normalizedAvatar
        : 'assets/uploads/avatars/' . $normalizedAvatar;

    if (is_file(dirname(__DIR__) . '/' . $relPath)) {
        $avatarSrc = '../' . $relPath;
    }
}

$notifData = function_exists('getUnreadNotifications')
    ? getUnreadNotifications($pdo, $adminId, 8)
    : ['unread_count' => 0, 'items' => []];
$unreadNotifCount = (int)($notifData['unread_count'] ?? 0);
$notifItems = is_array($notifData['items'] ?? null) ? $notifData['items'] : [];

$allowedStatuses = ['open', 'resolved', 'dismissed', 'all'];
$filterStatus = isset($_GET['status']) && in_array($_GET['status'], $allowedStatuses, true)
    ? $_GET['status']
    : 'open';

$flashMessage = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reportId = (int)($_POST['report_id'] ?? 0);
    $action = $_POST['action'] ?? '';

    if ($reportId > 0) {
        $rStmt = $pdo->prepare("SELECT * FROM reports WHERE id = ?");
        $rStmt->execute([$reportId]);
        $reportRow = $rStmt->fetch(PDO::FETCH_ASSOC);

        if (!$reportRow) {
            $errorMessage = "Report #{$reportId} was not found.";
        } elseif ($action === 'resolve' || $action === 'dismiss') {
            $newStatus = $action === 'resolve' ? 'resolved' : 'dismissed';
            $upd = $pdo->prepare("
                UPDATE reports
                SET status = :status, reviewed_by = :admin_id, reviewed_at = NOW()
                WHERE id = :id
            ");
            $upd->execute([
                ':status' => $newStatus,
                ':admin_id' => $adminId,
                ':id' => $reportId,
            ]);

            logModerationAction(
                $pdo,
                $adminId,
                $action === 'resolve' ? 'resolve_report' : 'dismiss_report',
                $reportRow['target_type'],
                (int)$reportRow['target_id'],
                "Marked report #{$reportId} ({$reportRow['reason']}) as {$newStatus}."
            );

            header("Location: admin_reports.php?status=" . urlencode($filterStatus) . "&msg=" . urlencode("Report #{$reportId} marked as {$newStatus}."));
            exit;
        } elseif ($action === 'delete_target') {
            $targetId = (int)$reportRow['target_id'];

            if ($reportRow['target_type'] === 'topic') {
                $delPosts = $pdo->prepare("DELETE FROM posts WHERE topic_id = ?");
                $delPosts->execute([$targetId]);
                $delTopic = $pdo->prepare("DELETE FROM topics WHERE id = ?");
                $delTopic->execute([$targetId]);

                logModerationAction(
                    $pdo,
                    $adminId,
                    'delete_reported_topic',
                    'topic',
                    $targetId,
                    "Deleted topic #{$targetId} via report #{$reportId} ({$reportRow['reason']})."
                );
            } else {
                $delPost = $pdo->prepare("DELETE FROM posts WHERE id = ?");
                $delPost->execute([$targetId]);

                logModerationAction(
                    $pdo,
                    $adminId,
                    'delete_reported_post',
                    'post',
                    $targetId,
                    "Deleted reply #{$targetId} via report #{$reportId} ({$reportRow['reason']})."
                );
            }

            $resolveAll = $pdo->prepare("
                UPDATE reports
                SET status = 'resolved', reviewed_by = :admin_id, reviewed_at = NOW()
                WHERE target_type = :target_type AND target_id = :target_id AND status = 'open'
            ");
            $resolveAll->execute([
                ':admin_id' => $adminId,
                ':target_type' => $reportRow['target_type'],
                ':target_id' => $targetId,
            ]);

            header("Location: admin_reports.php?status=" . urlencode($filterStatus) . "&msg=" . urlencode("Reported {$reportRow['target_type']} deleted and related open reports resolved."));
            exit;
        }
    }
}

if (isset($_GET['msg']) && $_GET['msg'] !== '') {
    $flashMessage = (string)$_GET['msg'];
}

$sql = "
    SELECT r.*,
           u.username AS reporter_name,
           rev.username AS reviewer_name,
           t.title AS topic_title,
           p.content AS post_content,
           p.topic_id AS post_topic_id
    FROM reports r
    JOIN users u ON r.reporter_id = u.id
    LEFT JOIN users rev ON r.reviewed_by = rev.id
    LEFT JOIN topics t ON (r.target_type = 'topic' AND r.target_id = t.id)
    LEFT JOIN posts p ON (r.target_type = 'post' AND r.target_id = p.id)
";

$params = [];
if ($filterStatus !== 'all') {
    $sql .= " WHERE r.status = ?";
    $params[] = $filterStatus;
}
$sql .= " ORDER BY FIELD(r.status, 'open', 'resolved', 'dismissed'), r.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

$openReportsCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'open'")->fetchColumn();
$currentAdminPage = basename($_SERVER['PHP_SELF'] ?? 'admin_reports.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Admin Dashboard</title>
    <script>
        (function () {
            try {
                if (localStorage.getItem('forum_theme') === 'dark') {
                    document.documentElement.classList.add('dark-mode');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="../assets/css/light.css">
    <link rel="stylesheet" href="../assets/css/dark.css">
</head>
<body class="admin-sidebar-page">
    <nav class="navbar">
        <div class="container navbar-container">
            <a href="dashboard.php" class="logo">For-Whom</a>

            <div class="nav-links">
                <!-- Notification Bell Right Next to Profile Picture -->
                <div class="notif-dropdown" id="adminNotifDropdown">
                    <button type="button"
                            class="notif-trigger"
                            onclick="toggleAdminNotifDropdown(event)"
                            aria-label="Notifications"
                            aria-expanded="false"
                            aria-controls="adminNotifDropdownMenu"
                            title="Notifications">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                            <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                        </svg>
                        <?php if ($unreadNotifCount > 0): ?>
                            <span class="notif-badge" id="adminNotifBadge"><?= $unreadNotifCount > 99 ? '99+' : $unreadNotifCount ?></span>
                        <?php endif; ?>
                    </button>

                    <div class="notif-dropdown-menu" id="adminNotifDropdownMenu" role="menu">
                        <div class="notif-menu-header">
                            <span>Notifications</span>
                            <?php if ($unreadNotifCount > 0): ?>
                                <form method="POST" action="../mark_notifications_read.php" style="margin: 0;">
                                    <button type="submit" class="recent-posts-clear">Mark all read</button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <?php if (empty($notifItems)): ?>
                            <div class="notif-empty">No notifications yet.</div>
                        <?php else: ?>
                            <div class="notif-list">
                                <?php foreach ($notifItems as $n): ?>
                                    <?php
                                        $nid = (int)($n['id'] ?? 0);
                                        $rawLink = trim((string)($n['link'] ?? 'index.php'));
                                        if (preg_match('#^https?://#i', $rawLink)) {
                                            $nHref = $rawLink;
                                        } else {
                                            $cleanLink = ltrim(str_replace('\\', '/', $rawLink), '/');
                                            $cleanLink = preg_replace('#^forum-project/#i', '', $cleanLink);
                                            $nHref = '../' . ($cleanLink !== '' ? $cleanLink : 'index.php');
                                        }
                                        $isUnread = ((int)($n['is_read'] ?? 0) === 0);
                                    ?>
                                    <a href="<?= htmlspecialchars($nHref, ENT_QUOTES, 'UTF-8') ?>"
                                       class="notif-item <?= $isUnread ? 'unread' : '' ?>"
                                       role="menuitem"
                                       onclick="markAdminNotifRead(<?= $nid ?>, this)">
                                        <div class="notif-msg"><?= htmlspecialchars((string)($n['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                        <small class="notif-time"><?= htmlspecialchars((string)($n['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="user-dropdown" id="adminPfpDropdown">
                    <button type="button"
                            class="pfp-trigger"
                            onclick="toggleAdminDropdown(event)"
                            aria-label="Account menu"
                            aria-expanded="false"
                            title="<?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="user-avatar">
                            <?php if ($avatarSrc !== null): ?>
                                <img src="<?= htmlspecialchars($avatarSrc, ENT_QUOTES, 'UTF-8') ?>"
                                     alt="<?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?>'s avatar"
                                     class="profile-avatar-img">
                            <?php else: ?>
                                <?= htmlspecialchars(strtoupper(mb_substr($displayName, 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                            <?php endif; ?>
                        </span>
                    </button>

                    <div class="user-dropdown-menu" role="menu">
                        <a href="../profile.php?id=<?= $adminId ?>" class="user-dropdown-item" role="menuitem">
                            <span><?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?></span>
                            <small>@<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?> &bull; View Profile</small>
                        </a>
                        <a href="../index.php" class="user-dropdown-item" role="menuitem">
                            <span>Back to Forum</span>
                            <small>Return to discussions</small>
                        </a>
                        <button type="button" class="user-dropdown-item" role="menuitem" onclick="toggleAdminDarkMode()">
                            <span>Display Mode</span>
                            <small id="adminDarkModeLabel">Dark Mode: Off</small>
                        </button>
                        <a href="../settings.php?tab=account" class="user-dropdown-item" role="menuitem">
                            <span>Settings</span>
                            <small>Account &amp; Profile</small>
                        </a>
                        <div class="user-dropdown-divider"></div>
                        <a href="../auth/logout.php" class="user-dropdown-item danger" role="menuitem">
                            <span>Logout</span>
                            <small>Sign out of your account</small>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="admin-workspace drawer-open" id="admin-workspace">
        <aside class="admin-side-drawer" id="admin-side-drawer" aria-label="Moderation Navigation">
            <div class="admin-drawer-inner">
                <a href="dashboard.php" class="admin-drawer-link <?= $currentAdminPage === 'dashboard.php' ? 'active' : '' ?>">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9.5V20a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9.5"></path>
                    </svg>
                    <span>Dashboard</span>
                </a>

                <div class="admin-drawer-divider"></div>

                <div class="admin-drawer-group" id="mod-actions-group">
                    <button type="button"
                            class="admin-drawer-group-btn"
                            onclick="toggleDrawerGroup('mod-actions-group')"
                            aria-expanded="true">
                        <span>MODERATION ACTIONS</span>
                        <span class="admin-drawer-chevron">&#9650;</span>
                    </button>

                    <div class="admin-drawer-submenu">
                        <a href="manage_categories.php" class="admin-drawer-link <?= $currentAdminPage === 'manage_categories.php' ? 'active' : '' ?>">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 6h16M4 12h16M4 18h10"></path>
                            </svg>
                            <span>Manage Categories</span>
                        </a>
                        <a href="manage_users.php" class="admin-drawer-link <?= $currentAdminPage === 'manage_users.php' ? 'active' : '' ?>">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                            <span>Manage Users</span>
                        </a>
                        <a href="admin_reports.php" class="admin-drawer-link <?= $currentAdminPage === 'admin_reports.php' ? 'active' : '' ?>">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"></path>
                                <line x1="4" y1="22" x2="4" y2="15"></line>
                            </svg>
                            <span>Reports<?= $openReportsCount > 0 ? ' (' . $openReportsCount . ')' : '' ?></span>
                        </a>
                        <a href="admin_moderation_log.php" class="admin-drawer-link <?= $currentAdminPage === 'admin_moderation_log.php' ? 'active' : '' ?>">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                <polyline points="14 2 14 8 20 8"></polyline>
                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                <line x1="16" y1="17" x2="8" y2="17"></line>
                            </svg>
                            <span>Moderation Log</span>
                        </a>
                    </div>
                </div>
            </div>
        </aside>

        <button type="button"
                class="admin-drawer-toggle-btn"
                onclick="toggleAdminDrawer()"
                aria-label="Toggle admin sidebar"
                title="Toggle sidebar">
            &#9776;
        </button>

        <main class="container main-content admin-main-content">
            <h1 style="margin-bottom: 1rem;">Reports</h1>

            <div class="profile-pill-tabs">
                <?php foreach (['open' => 'Open', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed', 'all' => 'All'] as $key => $label): ?>
                    <a href="admin_reports.php?status=<?= urlencode($key) ?>"
                       class="profile-pill-tab <?= $filterStatus === $key ? 'active' : '' ?>">
                        <?= htmlspecialchars($label) ?><?= $key === 'open' ? ' (' . $openReportsCount . ')' : '' ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($flashMessage !== ''): ?>
                <div class="settings-success"><?= htmlspecialchars($flashMessage) ?></div>
            <?php endif; ?>
            <?php if ($errorMessage !== ''): ?>
                <p class="error"><?= htmlspecialchars($errorMessage) ?></p>
            <?php endif; ?>

            <?php if (empty($reports)): ?>
                <div class="card">
                    <p class="feed-empty-text">No reports found for this filter.</p>
                </div>
            <?php else: ?>
                <?php foreach ($reports as $rep): ?>
                    <?php
                    $isTopic = ($rep['target_type'] === 'topic');
                    $targetId = (int)$rep['target_id'];
                    $targetTopicId = $isTopic ? $targetId : (int)($rep['post_topic_id'] ?? 0);
                    $targetExists = $isTopic ? ($rep['topic_title'] !== null) : ($rep['post_content'] !== null);
                    $viewLink = $targetTopicId > 0
                        ? ($isTopic ? "../topic.php?id={$targetTopicId}" : "../topic.php?id={$targetTopicId}#post-{$targetId}")
                        : null;
                    $snippet = $isTopic
                        ? (string)($rep['topic_title'] ?? '[Deleted topic]')
                        : (string)($rep['post_content'] ?? '[Deleted reply]');
                    ?>
                    <article class="card">
                        <div class="feed-item-meta">
                            <strong>#<?= (int)$rep['id'] ?></strong>
                            <span>&bull;</span>
                            <span>Target: <strong><?= htmlspecialchars($rep['target_type']) ?> #<?= $targetId ?></strong></span>
                            <span>&bull;</span>
                            <span>Reason: <strong><?= htmlspecialchars(str_replace('_', ' ', $rep['reason'])) ?></strong></span>
                            <span>&bull;</span>
                            <span>Status: <strong><?= htmlspecialchars(ucfirst($rep['status'])) ?></strong></span>
                            <span>&bull;</span>
                            <span>By @<?= htmlspecialchars($rep['reporter_name']) ?> &bull; <?= htmlspecialchars($rep['created_at']) ?></span>
                        </div>

                        <p class="feed-item-body" style="margin-bottom: 0.6rem;">
                            <strong>Item:</strong> <?= htmlspecialchars(mb_strimwidth($snippet, 0, 180, '...')) ?>
                        </p>

                        <?php if (!empty($rep['details'])): ?>
                            <p class="feed-item-body" style="margin-bottom: 0.75rem;">
                                <strong>Details:</strong> <?= htmlspecialchars($rep['details']) ?>
                            </p>
                        <?php endif; ?>

                        <?php if ($rep['status'] !== 'open' && !empty($rep['reviewer_name'])): ?>
                            <p class="post-timestamp" style="margin-bottom: 0.75rem;">
                                Reviewed by @<?= htmlspecialchars($rep['reviewer_name']) ?>
                                <?= !empty($rep['reviewed_at']) ? ' on ' . htmlspecialchars($rep['reviewed_at']) : '' ?>
                            </p>
                        <?php endif; ?>

                        <div class="post-right-actions" style="justify-content: flex-start; flex-wrap: wrap;">
                            <?php if ($targetExists && $viewLink !== null): ?>
                                <a href="<?= htmlspecialchars($viewLink) ?>" class="btn-action btn-edit">View Item</a>
                            <?php endif; ?>

                            <?php if ($rep['status'] === 'open'): ?>
                                <form method="POST" style="display: inline; margin: 0;">
                                    <input type="hidden" name="report_id" value="<?= (int)$rep['id'] ?>">
                                    <input type="hidden" name="action" value="resolve">
                                    <button type="submit" class="btn-primary">Resolve</button>
                                </form>

                                <form method="POST" style="display: inline; margin: 0;">
                                    <input type="hidden" name="report_id" value="<?= (int)$rep['id'] ?>">
                                    <input type="hidden" name="action" value="dismiss">
                                    <button type="submit" class="btn-secondary-ghost">Dismiss</button>
                                </form>

                                <?php if ($targetExists): ?>
                                    <form method="POST" style="display: inline; margin: 0;" onsubmit="return confirm('Delete this <?= htmlspecialchars($rep['target_type']) ?> permanently?');">
                                        <input type="hidden" name="report_id" value="<?= (int)$rep['id'] ?>">
                                        <input type="hidden" name="action" value="delete_target">
                                        <button type="submit" class="btn-action btn-delete">Delete <?= htmlspecialchars(ucfirst($rep['target_type'])) ?></button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </main>
    </div>

    <footer class="footer">
        <div class="container">
            &copy; <?= date('Y') ?> For-Whom. Built with SQL and PHP by BH23500023.
        </div>
    </footer>

    <script>
        function toggleAdminNotifDropdown(event) {
            event.stopPropagation();
            const notifDropdown = document.getElementById('adminNotifDropdown');
            const pfpDropdown = document.getElementById('adminPfpDropdown');
            if (pfpDropdown) {
                pfpDropdown.classList.remove('open');
                const pfpBtn = pfpDropdown.querySelector('.pfp-trigger');
                if (pfpBtn) pfpBtn.setAttribute('aria-expanded', 'false');
            }
            if (!notifDropdown) return;
            const isOpen = notifDropdown.classList.toggle('open');
            const btn = notifDropdown.querySelector('.notif-trigger');
            if (btn) btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }

        function toggleAdminDropdown(event) {
            event.stopPropagation();
            const notifDropdown = document.getElementById('adminNotifDropdown');
            const pfpDropdown = document.getElementById('adminPfpDropdown');
            if (notifDropdown) {
                notifDropdown.classList.remove('open');
                const notifBtn = notifDropdown.querySelector('.notif-trigger');
                if (notifBtn) notifBtn.setAttribute('aria-expanded', 'false');
            }
            if (!pfpDropdown) return;
            const isOpen = pfpDropdown.classList.toggle('open');
            const btn = pfpDropdown.querySelector('.pfp-trigger');
            if (btn) {
                btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }
        }

        function markAdminNotifRead(notifId, linkEl) {
            if (!notifId) return;
            if (linkEl && linkEl.classList.contains('unread')) {
                linkEl.classList.remove('unread');
                const badge = document.getElementById('adminNotifBadge');
                if (badge) {
                    const current = parseInt(badge.textContent, 10);
                    if (!Number.isNaN(current) && current > 1) {
                        badge.textContent = String(current - 1);
                    } else if (!Number.isNaN(current) && current <= 1) {
                        badge.remove();
                    }
                }
            }

            const body = new URLSearchParams();
            body.append('notification_id', String(notifId));

            fetch('../mark_notifications_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body.toString(),
                keepalive: true
            }).catch(() => {});
        }

        function updateAdminDarkModeLabel() {
            const label = document.getElementById('adminDarkModeLabel');
            if (!label) return;
            const isDark = document.documentElement.classList.contains('dark-mode');
            label.textContent = isDark ? 'Dark Mode: On' : 'Dark Mode: Off';
        }

        function toggleAdminDarkMode() {
            const isDark = document.documentElement.classList.toggle('dark-mode');
            try {
                localStorage.setItem('forum_theme', isDark ? 'dark' : 'light');
            } catch (e) {}
            updateAdminDarkModeLabel();
        }

        function toggleAdminDrawer() {
            const ws = document.getElementById('admin-workspace');
            if (ws) ws.classList.toggle('drawer-open');
        }

        function toggleDrawerGroup(groupId) {
            const grp = document.getElementById(groupId);
            if (grp) grp.classList.toggle('collapsed');
        }

        document.addEventListener('click', function (event) {
            const notifDropdown = document.getElementById('adminNotifDropdown');
            if (notifDropdown && !notifDropdown.contains(event.target)) {
                notifDropdown.classList.remove('open');
                const btn = notifDropdown.querySelector('.notif-trigger');
                if (btn) btn.setAttribute('aria-expanded', 'false');
            }

            const pfpDropdown = document.getElementById('adminPfpDropdown');
            if (pfpDropdown && !pfpDropdown.contains(event.target)) {
                pfpDropdown.classList.remove('open');
                const btn = pfpDropdown.querySelector('.pfp-trigger');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                }
            }
        });

        updateAdminDarkModeLabel();
    </script>
</body>
</html>