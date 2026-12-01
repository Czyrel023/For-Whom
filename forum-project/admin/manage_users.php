<?php
require_once '../includes/db.php';
require_once '../includes/activity.php';
require_once '../includes/moderation.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security Check: Only allow admins
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: ../index.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$currentUserId = (int)$_SESSION['user_id'];
$projectRoot = dirname(__DIR__);

// Helper to resolve avatar path for pages inside /admin/
function resolveAdminAvatarSrc(?string $rawAvatar, string $projectRoot): ?string
{
    $trimmed = trim((string)($rawAvatar ?? ''));
    if ($trimmed === '') {
        return null;
    }

    $normalized = ltrim(str_replace('\\', '/', $trimmed), '/');
    $relPath = str_starts_with($normalized, 'assets/uploads/avatars/')
        ? $normalized
        : 'assets/uploads/avatars/' . $normalized;

    return is_file($projectRoot . '/' . $relPath) ? '../' . $relPath : null;
}

function isValidCsrfToken(?string $token, string $expected): bool
{
    return is_string($token) && $token !== '' && hash_equals($expected, $token);
}

// Fetch admin user details (username, display_name, avatar)
$userStmt = $pdo->prepare("SELECT username, display_name, avatar FROM users WHERE id = ?");
$userStmt->execute([$currentUserId]);
$adminUser = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$adminUsername = $adminUser['username'] ?? ($_SESSION['username'] ?? 'Admin');
$adminDisplayName = trim((string)($adminUser['display_name'] ?? '')) ?: $adminUsername;
$avatarSrc = resolveAdminAvatarSrc($adminUser['avatar'] ?? null, $projectRoot);

$notifData = function_exists('getUnreadNotifications')
    ? getUnreadNotifications($pdo, $currentUserId, 8)
    : ['unread_count' => 0, 'items' => []];
$unreadNotifCount = (int)($notifData['unread_count'] ?? 0);
$notifItems = is_array($notifData['items'] ?? null) ? $notifData['items'] : [];

$message = '';
$error = '';
$editUser = null;

// Load User into Edit Mode when ?edit_user=ID is requested
if (isset($_GET['edit_user'])) {
    $editId = (int)$_GET['edit_user'];
    if ($editId > 0) {
        $stmt = $pdo->prepare("SELECT id, username, email, role FROM users WHERE id = ?");
        $stmt->execute([$editId]);
        $editUser = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? null, $csrfToken)) {
        $error = "Invalid request token. Please refresh and try again.";
    } elseif (isset($_POST['update_user'])) {
        $targetId = (int)($_POST['id'] ?? 0);
        $username = trim((string)($_POST['username'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';

        // Prevent an admin from accidentally demoting themselves
        if ($targetId === $currentUserId && $role !== 'admin') {
            $error = "You cannot demote your own admin account.";
        } elseif ($targetId <= 0 || $username === '' || $email === '') {
            $error = "Username and email are required.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE users SET username = ?, email = ?, role = ? WHERE id = ?");
                $stmt->execute([$username, $email, $role, $targetId]);

                logModerationAction(
                    $pdo,
                    $currentUserId,
                    'update_user',
                    'user',
                    $targetId,
                    "Updated user #{$targetId} ('{$username}', role: {$role})."
                );

                header("Location: manage_users.php?msg=updated");
                exit;
            } catch (PDOException $e) {
                $error = "Could not update user. That username or email may already be in use.";
            }
        }

        // Keep the form populated if validation failed
        $editUser = [
            'id' => $targetId,
            'username' => $username,
            'email' => $email,
            'role' => $role,
        ];
    } elseif (isset($_POST['toggle_admin'])) {
        $target_id = (int)($_POST['target_id'] ?? 0);
        if ($target_id > 0 && $target_id !== $currentUserId) {
            $stmt = $pdo->prepare("UPDATE users SET role = IF(role = 'admin', 'user', 'admin') WHERE id = ?");
            $stmt->execute([$target_id]);

            if ($stmt->rowCount() > 0) {
                $newRoleStmt = $pdo->prepare("SELECT username, role FROM users WHERE id = ?");
                $newRoleStmt->execute([$target_id]);
                $updatedRow = $newRoleStmt->fetch(PDO::FETCH_ASSOC);
                $newRole = $updatedRow['role'] ?? 'user';
                $targetName = $updatedRow['username'] ?? "User #{$target_id}";

                logModerationAction(
                    $pdo,
                    $currentUserId,
                    'toggle_user_role',
                    'user',
                    $target_id,
                    "Changed role for '{$targetName}' (#{$target_id}) to '{$newRole}'."
                );
            }

            header("Location: manage_users.php?msg=role_updated");
            exit;
        }
        header("Location: manage_users.php");
        exit;
    } elseif (isset($_POST['delete_user'])) {
        $user_id = (int)($_POST['target_id'] ?? 0);
        if ($user_id > 0 && $user_id !== $currentUserId) {
            $nameStmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
            $nameStmt->execute([$user_id]);
            $targetName = (string)($nameStmt->fetchColumn() ?: "User #{$user_id}");

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$user_id]);

            if ($stmt->rowCount() > 0) {
                logModerationAction(
                    $pdo,
                    $currentUserId,
                    'delete_user',
                    'user',
                    $user_id,
                    "Deleted user '{$targetName}' (#{$user_id})."
                );
            }

            header("Location: manage_users.php?msg=deleted");
            exit;
        }
        header("Location: manage_users.php");
        exit;
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'updated') {
        $message = "User updated successfully.";
    } elseif ($_GET['msg'] === 'role_updated') {
        $message = "User role updated successfully.";
    } elseif ($_GET['msg'] === 'deleted') {
        $message = "User deleted successfully.";
    }
}

$openReportsCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'open'")->fetchColumn();
$users = $pdo->query("SELECT id, username, display_name, avatar, email, role, created_at FROM users ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$adminInitial = htmlspecialchars(strtoupper(mb_substr($adminDisplayName, 0, 1)), ENT_QUOTES, 'UTF-8');
$escapedAdminDisplayName = htmlspecialchars($adminDisplayName, ENT_QUOTES, 'UTF-8');
$escapedAdminUsername = htmlspecialchars($adminUsername, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - Admin</title>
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
                            title="<?= $escapedAdminDisplayName ?>">
                        <span class="user-avatar">
                            <?php if ($avatarSrc !== null): ?>
                                <img src="<?= htmlspecialchars($avatarSrc, ENT_QUOTES, 'UTF-8') ?>"
                                     alt="<?= $escapedAdminDisplayName ?>'s avatar"
                                     class="profile-avatar-img">
                            <?php else: ?>
                                <?= $adminInitial ?>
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
                                         alt="<?= $escapedAdminDisplayName ?>'s avatar"
                                         style="width: 100%; height: 100%; object-fit: cover; display: block;">
                                <?php else: ?>
                                    <?= $adminInitial ?>
                                <?php endif; ?>
                            </div>
                            <div style="display: flex; flex-direction: column; min-width: 0;">
                                <span>View Profile</span>
                                <small><?= $escapedAdminDisplayName ?> (@<?= $escapedAdminUsername ?>)</small>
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
                        <a href="manage_users.php" class="admin-drawer-link active">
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
                        <a href="admin_moderation_log.php" class="admin-drawer-link">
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
            <h1 style="margin-bottom: 1.5rem;">Manage Users</h1>

            <?php if ($message): ?>
                <div class="settings-success">
                    <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($editUser): ?>
                <div class="card" style="margin-bottom: 1.75rem;">
                    <h2 style="margin-bottom: 1rem;">Edit User #<?= (int)$editUser['id'] ?></h2>
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">

                        <label for="edit_username">Username</label>
                        <input
                            type="text"
                            id="edit_username"
                            name="username"
                            required
                            value="<?= htmlspecialchars((string)$editUser['username'], ENT_QUOTES, 'UTF-8') ?>"
                        >

                        <label for="edit_email">Email</label>
                        <input
                            type="email"
                            id="edit_email"
                            name="email"
                            required
                            value="<?= htmlspecialchars((string)$editUser['email'], ENT_QUOTES, 'UTF-8') ?>"
                        >

                        <label for="edit_role">Role</label>
                        <select id="edit_role" name="role">
                            <option value="user" <?= ($editUser['role'] ?? 'user') === 'user' ? 'selected' : '' ?>>Member (user)</option>
                            <option value="admin" <?= ($editUser['role'] ?? 'user') === 'admin' ? 'selected' : '' ?>>Admin (admin)</option>
                        </select>

                        <div style="display: flex; gap: 10px; align-items: center;">
                            <button type="submit" name="update_user" class="btn-primary">Save User</button>
                            <a href="manage_users.php" class="btn-action" style="text-decoration: none;">Cancel</a>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Joined</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php
                            $rowId = (int)$u['id'];
                            $rowUsername = (string)$u['username'];
                            $rowDisplay = trim((string)($u['display_name'] ?? '')) ?: $rowUsername;
                            $rowAvatar = resolveAdminAvatarSrc($u['avatar'] ?? null, $projectRoot);
                            $isSelf = ($rowId === $currentUserId);
                            $isTargetAdmin = (($u['role'] ?? 'user') === 'admin');
                        ?>
                        <tr>
                            <td><?= $rowId ?></td>
                            <td>
                                <div class="post-author-header" style="margin-bottom: 0;">
                                    <?php if ($rowAvatar !== null): ?>
                                        <img src="<?= htmlspecialchars($rowAvatar, ENT_QUOTES, 'UTF-8') ?>"
                                             alt="<?= htmlspecialchars($rowDisplay, ENT_QUOTES, 'UTF-8') ?>'s avatar"
                                             class="post-avatar-img">
                                    <?php else: ?>
                                        <span class="post-avatar-placeholder">
                                            <?= htmlspecialchars(strtoupper(mb_substr($rowDisplay, 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php endif; ?>
                                    <div>
                                        <a href="../profile.php?id=<?= $rowId ?>" class="post-author-name">
                                            <?= htmlspecialchars($rowDisplay, ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                        <div class="post-timestamp">@<?= htmlspecialchars($rowUsername, ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                </div>
                            </td>
                            <td><?= htmlspecialchars((string)$u['email'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><strong><?= htmlspecialchars((string)$u['role'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><?= htmlspecialchars((string)$u['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <div class="action-dropdown">
                                    <button
                                        type="button"
                                        class="action-dropdown-toggle"
                                        aria-label="User actions"
                                        title="More actions"
                                        onclick="toggleActionMenu(event, this)"
                                    >
                                        &middot;&middot;&middot;
                                    </button>
                                    <div class="action-dropdown-menu">
                                        <a href="manage_users.php?edit_user=<?= $rowId ?>" class="action-dropdown-item">
                                            Edit User
                                        </a>
                                        <?php if (!$isSelf): ?>
                                            <form method="POST" style="margin: 0;">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="target_id" value="<?= $rowId ?>">
                                                <button type="submit" name="toggle_admin" class="action-dropdown-item">
                                                    <?= $isTargetAdmin ? 'Demote to Member' : 'Promote to Admin' ?>
                                                </button>
                                            </form>
                                            <form method="POST"
                                                  style="margin: 0;"
                                                  onsubmit="return confirm('Delete user @<?= htmlspecialchars($rowUsername, ENT_QUOTES, 'UTF-8') ?>? This cannot be undone.');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="target_id" value="<?= $rowId ?>">
                                                <button type="submit" name="delete_user" class="action-dropdown-item danger">
                                                    Delete User
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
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

        function toggleActionMenu(event, button) {
            event.stopPropagation();
            const dropdown = button.closest('.action-dropdown');
            if (!dropdown) return;
            const isOpen = dropdown.classList.contains('open');

            document.querySelectorAll('.action-dropdown.open').forEach((menu) => {
                menu.classList.remove('open');
            });

            if (!isOpen) {
                dropdown.classList.add('open');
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

            if (!event.target.closest('.action-dropdown')) {
                document.querySelectorAll('.action-dropdown.open').forEach((menu) => {
                    menu.classList.remove('open');
                });
            }
        });

        updateAdminDarkModeLabel();
    </script>
</body>
</html>