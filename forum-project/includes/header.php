<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/activity.php';

$assetPrefix = isset($assetPrefix) ? (string)$assetPrefix : '';
$escapedAssetPrefix = htmlspecialchars($assetPrefix, ENT_QUOTES, 'UTF-8');

$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$currentRole = (string)($_SESSION['role'] ?? 'user');
$username = (string)($_SESSION['username'] ?? 'User');
$displayName = $username;
$avatarSrc = null;

if ($currentUserId > 0 && isset($pdo)) {
    $uStmt = $pdo->prepare("SELECT username, display_name, avatar, role FROM users WHERE id = ?");
    $uStmt->execute([$currentUserId]);
    if ($uRow = $uStmt->fetch(PDO::FETCH_ASSOC)) {
        $username = (string)($uRow['username'] ?? $username);
        $displayName = trim((string)($uRow['display_name'] ?? '')) ?: $username;
        $currentRole = (string)($uRow['role'] ?? $currentRole);

        $rawAvatar = trim((string)($uRow['avatar'] ?? ''));
        if ($rawAvatar !== '') {
            $normalizedAvatar = ltrim(str_replace('\\', '/', $rawAvatar), '/');
            $relPath = str_starts_with($normalizedAvatar, 'assets/uploads/avatars/')
                ? $normalizedAvatar
                : 'assets/uploads/avatars/' . $normalizedAvatar;

            if (is_file(dirname(__DIR__) . '/' . $relPath)) {
                $avatarSrc = $assetPrefix . $relPath;
            }
        }
    }
}

$notifData = ['unread_count' => 0, 'items' => []];
if ($currentUserId > 0 && isset($pdo)) {
    $notifData = getUnreadNotifications($pdo, $currentUserId, 8);
}
$unreadNotifCount = (int)$notifData['unread_count'];
$notifItems = $notifData['items'];

$avatarInitial = htmlspecialchars(strtoupper(mb_substr($displayName, 0, 1)), ENT_QUOTES, 'UTF-8');
$escapedDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
$escapedUsername = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>For-Whom</title>
    <script>
        (function () {
            try {
                if (localStorage.getItem('forum_theme') === 'dark') {
                    document.documentElement.classList.add('dark-mode');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="<?= $escapedAssetPrefix ?>assets/css/light.css">
    <link rel="stylesheet" href="<?= $escapedAssetPrefix ?>assets/css/dark.css">
</head>
<body>
    <nav class="navbar">
        <div class="container navbar-container">
            <a href="<?= $escapedAssetPrefix ?>index.php" class="logo">For-Whom</a>

            <div class="nav-links">
                <?php if ($currentUserId > 0): ?>
                    <a href="<?= $escapedAssetPrefix ?>create-topic.php" class="btn-primary">+ New Topic</a>

                    <!-- Notification Bell Right Next to Profile Picture -->
                    <div class="notif-dropdown" id="notifDropdown">
                        <button type="button"
                                class="notif-trigger"
                                onclick="toggleNotifDropdown(event)"
                                aria-label="Notifications"
                                aria-expanded="false"
                                aria-controls="notifDropdownMenu"
                                title="Notifications">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                            </svg>
                            <?php if ($unreadNotifCount > 0): ?>
                                <span class="notif-badge"><?= $unreadNotifCount > 99 ? '99+' : $unreadNotifCount ?></span>
                            <?php endif; ?>
                        </button>

                        <div class="notif-dropdown-menu" id="notifDropdownMenu" role="menu">
                            <div class="notif-menu-header">
                                <span>Notifications</span>
                                <?php if ($unreadNotifCount > 0): ?>
                                    <form method="POST" action="<?= $escapedAssetPrefix ?>mark_notifications_read.php" style="margin: 0;">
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
                                            $nLink = ltrim((string)($n['link'] ?? 'index.php'), '/');
                                            $nHref = $assetPrefix . $nLink;
                                            $isUnread = ((int)($n['is_read'] ?? 0) === 0);
                                        ?>
                                        <form method="POST" action="<?= $escapedAssetPrefix ?>mark_notifications_read.php" style="margin: 0;">
                                            <input type="hidden" name="notification_id" value="<?= $nid ?>">
                                            <input type="hidden" name="redirect" value="<?= htmlspecialchars($nLink, ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit"
                                                    class="notif-item <?= $isUnread ? 'unread' : '' ?>"
                                                    style="width: 100%; border: none; text-align: left; cursor: pointer; font-family: inherit;"
                                                    role="menuitem">
                                                <div class="notif-msg"><?= htmlspecialchars((string)($n['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                                <small class="notif-time"><?= htmlspecialchars((string)($n['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                            </button>
                                        </form>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- User Profile Picture & Dropdown -->
                    <div class="user-dropdown" id="userDropdown">
                        <button type="button"
                                class="pfp-trigger"
                                onclick="toggleUserDropdown(event)"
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
                            <a href="<?= $escapedAssetPrefix ?>profile.php?id=<?= $currentUserId ?>"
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

                            <?php if ($currentRole === 'admin'): ?>
                                <a href="<?= $escapedAssetPrefix ?>admin/dashboard.php" class="user-dropdown-item" role="menuitem">
                                    <span>Admin</span>
                                    <small>Moderation &amp; Dashboard</small>
                                </a>
                            <?php endif; ?>

                            <button type="button" class="user-dropdown-item" role="menuitem" onclick="toggleHeaderDarkMode()">
                                <span>Display Mode</span>
                                <small id="headerDarkModeLabel">Dark Mode: Off</small>
                            </button>

                            <a href="<?= $escapedAssetPrefix ?>settings.php?tab=account" class="user-dropdown-item" role="menuitem">
                                <span>Settings</span>
                                <small>Account &amp; Profile</small>
                            </a>

                            <div class="user-dropdown-divider"></div>

                            <a href="<?= $escapedAssetPrefix ?>auth/logout.php" class="user-dropdown-item danger" role="menuitem">
                                <span>Logout</span>
                                <small>Sign out of your account</small>
                            </a>
                        </div>
                    </div>
                <?php else: ?>
                    <a href="<?= $escapedAssetPrefix ?>auth/login.php" class="nav-link">Login</a>
                    <a href="<?= $escapedAssetPrefix ?>auth/register.php" class="btn-primary">Register</a>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <main class="container main-content">
        <script>
            function toggleNotifDropdown(event) {
                event.stopPropagation();
                const notifDropdown = document.getElementById('notifDropdown');
                const userDropdown = document.getElementById('userDropdown');
                if (userDropdown) {
                    userDropdown.classList.remove('open');
                    const userBtn = userDropdown.querySelector('.pfp-trigger');
                    if (userBtn) userBtn.setAttribute('aria-expanded', 'false');
                }
                if (!notifDropdown) return;
                const isOpen = notifDropdown.classList.toggle('open');
                const btn = notifDropdown.querySelector('.notif-trigger');
                if (btn) btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }

            function toggleUserDropdown(event) {
                event.stopPropagation();
                const notifDropdown = document.getElementById('notifDropdown');
                const userDropdown = document.getElementById('userDropdown');
                if (notifDropdown) {
                    notifDropdown.classList.remove('open');
                    const notifBtn = notifDropdown.querySelector('.notif-trigger');
                    if (notifBtn) notifBtn.setAttribute('aria-expanded', 'false');
                }
                if (!userDropdown) return;
                const isOpen = userDropdown.classList.toggle('open');
                const btn = userDropdown.querySelector('.pfp-trigger');
                if (btn) btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }

            function updateHeaderDarkModeLabel() {
                const label = document.getElementById('headerDarkModeLabel');
                if (!label) return;
                const isDark = document.documentElement.classList.contains('dark-mode');
                label.textContent = isDark ? 'Dark Mode: On' : 'Dark Mode: Off';
            }

            function toggleHeaderDarkMode() {
                const isDark = document.documentElement.classList.toggle('dark-mode');
                try {
                    localStorage.setItem('forum_theme', isDark ? 'dark' : 'light');
                } catch (e) {}
                updateHeaderDarkModeLabel();
            }

            document.addEventListener('click', function (event) {
                const notifDropdown = document.getElementById('notifDropdown');
                if (notifDropdown && !notifDropdown.contains(event.target)) {
                    notifDropdown.classList.remove('open');
                    const btn = notifDropdown.querySelector('.notif-trigger');
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }

                const userDropdown = document.getElementById('userDropdown');
                if (userDropdown && !userDropdown.contains(event.target)) {
                    userDropdown.classList.remove('open');
                    const btn = userDropdown.querySelector('.pfp-trigger');
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }
            });

            updateHeaderDarkModeLabel();
        </script>