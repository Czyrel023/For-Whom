<?php
require_once '../includes/db.php';
require_once '../includes/activity.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security Check: Only allow admins
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: ../index.php");
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];

$userStmt = $pdo->prepare("SELECT username, display_name, avatar FROM users WHERE id = ?");
$userStmt->execute([$currentUserId]);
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
    ? getUnreadNotifications($pdo, $currentUserId, 8)
    : ['unread_count' => 0, 'items' => []];
$unreadNotifCount = (int)($notifData['unread_count'] ?? 0);
$notifItems = is_array($notifData['items'] ?? null) ? $notifData['items'] : [];

$actionFilter = trim((string)($_GET['action_type'] ?? ''));

$actionTypesStmt = $pdo->query("SELECT DISTINCT action_type FROM moderation_logs ORDER BY action_type ASC");
$availableActions = $actionTypesStmt->fetchAll(PDO::FETCH_COLUMN);

$sql = "
    SELECT
        ml.*,
        u.username AS admin_username,
        u.display_name AS admin_display_name
    FROM moderation_logs ml
    LEFT JOIN users u ON u.id = ml.admin_id
";
$params = [];
if ($actionFilter !== '' && in_array($actionFilter, $availableActions, true)) {
    $sql .= " WHERE ml.action_type = :action_type";
    $params[':action_type'] = $actionFilter;
} else {
    $actionFilter = '';
}
$sql .= " ORDER BY ml.created_at DESC, ml.id DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$openReportsCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'open'")->fetchColumn();
$avatarInitial = htmlspecialchars(strtoupper(mb_substr($displayName, 0, 1)), ENT_QUOTES, 'UTF-8');
$escapedDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
$escapedUsername = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Moderation Log - Admin</title>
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
                            title="<?= $escapedDisplayName ?>">
                        <span class="user-avatar">
                            <?php if ($avatarSrc !== null): ?>
                                <img src="<?= htmlspecialchars($avatarSrc, ENT_QUOTES, 'UTF-8') ?>"
                                     alt="<?= $escapedDisplayName ?>'s avatar"
                                     class="profile-avatar-img">
                            <?php else: ?>
                                <?= $avatarInitial ?>
                            <?php endif; ?>
                        </span>
                    </button>

                    <div class="user-dropdown-menu" role="menu">
                        <a href="../profile.php?id=<?= $currentUserId ?>"
                           class="user-dropdown-item"
                           style="flex-direction: row; align-items: center; gap: 10px;"
                           role="menuitem">
                            <div class="user-avatar" style="width: 34px; height: 34px; font-size: 0.85rem; flex-shrink: 0; overflow: hidden; padding: 0;">
                                <?php if ($avatarSrc !== null): ?>
                                    <img src="<?= htmlspecialchars($avatarSrc, ENT_QUOTES, 'UTF-8') ?>"
                                         alt="<?= $escapedDisplayName ?>'s avatar"
                                         style="width: 100%; height: 100%; object-fit: cover; display: block;">
                                <?php else: ?>
                                    <?= $avatarInitial ?>
                                <?php endif; ?>
                            </div>
                            <div style="display: flex; flex-direction: column; min-width: 0;">
                                <span>View Profile</span>
                                <small><?= $escapedDisplayName ?> (@<?= $escapedUsername ?>)</small>
                            </div>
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

    <div class="admin-workspace" id="adminWorkspace">
        <aside class="admin-side-drawer" id="adminSideDrawer" aria-label="Moderation Navigation">
            <div class="admin-drawer-inner">
                <a href="dashboard.php" class="admin-drawer-link">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9.5V20a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9.5"></path>
                    </svg>
                    <span>Dashboard</span>
                </a>

                <div class="admin-drawer-divider"></div>

                <div class="admin-drawer-group">
                    <button type="button"
                            class="admin-drawer-group-btn"
                            onclick="toggleModerationGroup(this)"
                            aria-expanded="true">
                        <span>MODERATION ACTIONS</span>
                        <svg class="admin-drawer-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="18 15 12 9 6 15"></polyline>
                        </svg>
                    </button>

                    <div class="admin-drawer-submenu">
                        <a href="manage_categories.php" class="admin-drawer-link">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 6h16M4 12h16M4 18h10"></path>
                            </svg>
                            <span>Manage Categories</span>
                        </a>
                        <a href="manage_users.php" class="admin-drawer-link">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                            <span>Manage Users</span>
                        </a>
                        <a href="admin_reports.php" class="admin-drawer-link">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"></path>
                                <line x1="4" y1="22" x2="4" y2="15"></line>
                            </svg>
                            <span>Reports (<?= $openReportsCount ?>)</span>
                        </a>
                        <a href="admin_moderation_log.php" class="admin-drawer-link active">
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
                id="adminDrawerToggle"
                onclick="toggleAdminDrawer()"
                aria-label="Toggle navigation menu"
                aria-expanded="false"
                aria-controls="adminSideDrawer"
                title="Expand Navigation">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="4" y1="7" x2="20" y2="7"></line>
                <line x1="4" y1="12" x2="20" y2="12"></line>
                <line x1="4" y1="17" x2="20" y2="17"></line>
            </svg>
        </button>

        <main class="container main-content admin-main-content">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.5rem;">
                <h1 style="margin: 0;">Moderation Log</h1>

                <form method="GET" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                    <label for="action_type" style="margin: 0; font-size: 0.85rem;">Action:</label>
                    <select id="action_type" name="action_type" onchange="this.form.submit()" style="margin: 0; width: auto; padding: 6px 12px;">
                        <option value="">All Actions</option>
                        <?php foreach ($availableActions as $act): ?>
                            <option value="<?= htmlspecialchars((string)$act, ENT_QUOTES, 'UTF-8') ?>" <?= $actionFilter === $act ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$act, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Moderator</th>
                        <th>Action</th>
                        <th>Target</th>
                        <th>Details</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="6" class="feed-empty-text">No moderation actions recorded yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $entry): ?>
                            <?php
                                $adminId = (int)($entry['admin_id'] ?? 0);
                                $actorLabel = trim((string)($entry['admin_display_name'] ?? ''))
                                    ?: trim((string)($entry['admin_username'] ?? ''))
                                    ?: ('User #' . $adminId);
                            ?>
                            <tr>
                                <td><?= (int)$entry['id'] ?></td>
                                <td>
                                    <?php if ($adminId > 0): ?>
                                        <a href="../profile.php?id=<?= $adminId ?>" class="post-author-name">
                                            <?= htmlspecialchars($actorLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($actorLabel, ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= htmlspecialchars((string)($entry['action_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    <?= htmlspecialchars((string)($entry['target_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                    <?= ($entry['target_id'] ?? null) !== null ? '#' . (int)$entry['target_id'] : '' ?>
                                </td>
                                <td><?= htmlspecialchars((string)($entry['details'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string)($entry['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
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
            const workspace = document.getElementById('adminWorkspace');
            const toggleBtn = document.getElementById('adminDrawerToggle');
            if (!workspace) return;
            const isOpen = workspace.classList.toggle('drawer-open');
            if (toggleBtn) {
                toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                toggleBtn.setAttribute('title', isOpen ? 'Collapse Navigation' : 'Expand Navigation');
            }
        }

        function toggleModerationGroup(btn) {
            const group = btn.closest('.admin-drawer-group');
            if (!group) return;
            const isCollapsed = group.classList.toggle('collapsed');
            btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
        }

        function toggleAdminDropdown(event) {
            event.stopPropagation();
            const notifDropdown = document.getElementById('adminNotifDropdown');
            if (notifDropdown) {
                notifDropdown.classList.remove('open');
                const notifBtn = notifDropdown.querySelector('.notif-trigger');
                if (notifBtn) notifBtn.setAttribute('aria-expanded', 'false');
            }
            const dropdown = document.getElementById('adminPfpDropdown');
            if (!dropdown) return;
            const isOpen = dropdown.classList.toggle('open');
            const btn = dropdown.querySelector('.pfp-trigger');
            if (btn) {
                btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }
        }

        document.addEventListener('click', function (event) {
            const notifDropdown = document.getElementById('adminNotifDropdown');
            if (notifDropdown && !notifDropdown.contains(event.target)) {
                notifDropdown.classList.remove('open');
                const btn = notifDropdown.querySelector('.notif-trigger');
                if (btn) btn.setAttribute('aria-expanded', 'false');
            }

            const dropdown = document.getElementById('adminPfpDropdown');
            if (dropdown && !dropdown.contains(event.target)) {
                dropdown.classList.remove('open');
                const btn = dropdown.querySelector('.pfp-trigger');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                }
            }
        });

        updateAdminDarkModeLabel();
    </script>
</body>
</html>