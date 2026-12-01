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

// Fetch admin user details (username, display_name, avatar)
$userStmt = $pdo->prepare("SELECT username, display_name, avatar FROM users WHERE id = ?");
$userStmt->execute([$currentUserId]);
$adminUser = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$username = $adminUser['username'] ?? ($_SESSION['username'] ?? 'Admin');
$displayName = trim((string)($adminUser['display_name'] ?? '')) ?: $username;

// Normalize avatar path for pages inside /admin/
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

// Fetch quick counts for dashboard cards & open reports badge
$totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$totalCategories = (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
$totalTopics = (int)$pdo->query("SELECT COUNT(*) FROM topics")->fetchColumn();
$totalPosts = (int)$pdo->query("SELECT COUNT(*) FROM posts")->fetchColumn();
$openReportsCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'open'")->fetchColumn();

// Fetch per-category topic and reply counts for left chart
$categoryStats = [];
$categoryStatsStmt = $pdo->query("
    SELECT
        c.id,
        c.name,
        COUNT(DISTINCT t.id) AS topic_count,
        COUNT(p.id) AS reply_count
    FROM categories c
    LEFT JOIN topics t ON t.category_id = c.id
    LEFT JOIN posts p ON p.topic_id = t.id
    GROUP BY c.id, c.name
    ORDER BY (COUNT(DISTINCT t.id) + COUNT(p.id)) DESC, c.id ASC
");
if ($categoryStatsStmt) {
    $categoryStats = $categoryStatsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// Fetch all topic & post timestamps once for Daily / Weekly / Monthly / Yearly / All Time filters
$allActivityRows = [];
$allActivityStmt = $pdo->query("
    SELECT created_at, 'topic' AS item_type FROM topics
    UNION ALL
    SELECT created_at, 'post' AS item_type FROM posts
    ORDER BY created_at ASC
");
if ($allActivityStmt) {
    $allActivityRows = $allActivityStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$now = new DateTimeImmutable('now');

// --- 1. DAILY (Today vs Yesterday in 3-hour buckets) ---
$todayStart = $now->setTime(0, 0, 0);
$tomorrowStart = $todayStart->modify('+1 day');
$yesterdayStart = $todayStart->modify('-1 day');

$dailyBuckets = ['00h', '03h', '06h', '09h', '12h', '15h', '18h', '21h'];
$dailyCurrent = array_fill(0, 8, 0);
$dailyPrevious = array_fill(0, 8, 0);

// --- 2. WEEKLY (This Week Mon-Sun vs Last Week Mon-Sun) ---
$daysSinceMonday = (int)$now->format('N') - 1;
$thisWeekStart = $now->modify("-{$daysSinceMonday} days")->setTime(0, 0, 0);
$nextWeekStart = $thisWeekStart->modify('+7 days');
$lastWeekStart = $thisWeekStart->modify('-7 days');

$weeklyLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$weeklyCurrent = array_fill(0, 7, 0);
$weeklyPrevious = array_fill(0, 7, 0);

// --- 3. MONTHLY (This Month vs Last Month in 6 intervals) ---
$thisMonthStart = $now->modify('first day of this month')->setTime(0, 0, 0);
$nextMonthStart = $thisMonthStart->modify('+1 month');
$lastMonthStart = $thisMonthStart->modify('-1 month');

$monthlyLabels = ['1–5', '6–10', '11–15', '16–20', '21–25', '26+'];
$monthlyCurrent = array_fill(0, 6, 0);
$monthlyPrevious = array_fill(0, 6, 0);

// --- 4. YEARLY (This Year Jan-Dec vs Last Year Jan-Dec) ---
$thisYearStart = $now->setDate((int)$now->format('Y'), 1, 1)->setTime(0, 0, 0);
$nextYearStart = $thisYearStart->modify('+1 year');
$lastYearStart = $thisYearStart->modify('-1 year');

$yearlyLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$yearlyCurrent = array_fill(0, 12, 0);
$yearlyPrevious = array_fill(0, 12, 0);

// --- 5. ALL TIME (Monthly buckets across history) ---
$allTimeMonthlyMap = [];

foreach ($allActivityRows as $row) {
    $tsStr = (string)($row['created_at'] ?? '');
    if ($tsStr === '') {
        continue;
    }

    try {
        $dt = new DateTimeImmutable($tsStr);
    } catch (Exception $e) {
        continue;
    }

    $ymKey = $dt->format('Y-m');
    if (!isset($allTimeMonthlyMap[$ymKey])) {
        $allTimeMonthlyMap[$ymKey] = [
            'label' => $dt->format('M \'y'),
            'total' => 0,
            'topics' => 0,
        ];
    }
    $allTimeMonthlyMap[$ymKey]['total']++;
    if (($row['item_type'] ?? '') === 'topic') {
        $allTimeMonthlyMap[$ymKey]['topics']++;
    }

    if ($dt >= $todayStart && $dt < $tomorrowStart) {
        $slot = min(7, intdiv((int)$dt->format('G'), 3));
        $dailyCurrent[$slot]++;
    } elseif ($dt >= $yesterdayStart && $dt < $todayStart) {
        $slot = min(7, intdiv((int)$dt->format('G'), 3));
        $dailyPrevious[$slot]++;
    }

    if ($dt >= $thisWeekStart && $dt < $nextWeekStart) {
        $dayIdx = (int)$dt->format('N') - 1;
        if (isset($weeklyCurrent[$dayIdx])) {
            $weeklyCurrent[$dayIdx]++;
        }
    } elseif ($dt >= $lastWeekStart && $dt < $thisWeekStart) {
        $dayIdx = (int)$dt->format('N') - 1;
        if (isset($weeklyPrevious[$dayIdx])) {
            $weeklyPrevious[$dayIdx]++;
        }
    }

    if ($dt >= $thisMonthStart && $dt < $nextMonthStart) {
        $dayNum = (int)$dt->format('j');
        $mIdx = min(5, intdiv($dayNum - 1, 5));
        $monthlyCurrent[$mIdx]++;
    } elseif ($dt >= $lastMonthStart && $dt < $thisMonthStart) {
        $dayNum = (int)$dt->format('j');
        $mIdx = min(5, intdiv($dayNum - 1, 5));
        $monthlyPrevious[$mIdx]++;
    }

    if ($dt >= $thisYearStart && $dt < $nextYearStart) {
        $yIdx = (int)$dt->format('n') - 1;
        if (isset($yearlyCurrent[$yIdx])) {
            $yearlyCurrent[$yIdx]++;
        }
    } elseif ($dt >= $lastYearStart && $dt < $thisYearStart) {
        $yIdx = (int)$dt->format('n') - 1;
        if (isset($yearlyPrevious[$yIdx])) {
            $yearlyPrevious[$yIdx]++;
        }
    }
}

if (empty($allTimeMonthlyMap)) {
    $currentYm = $now->format('Y-m');
    $allTimeMonthlyMap[$currentYm] = [
        'label' => $now->format('M \'y'),
        'total' => 0,
        'topics' => 0,
    ];
}

$allTimeSeries = [];
foreach ($allTimeMonthlyMap as $entry) {
    $allTimeSeries[] = [
        'day' => $entry['label'],
        'thisWeek' => $entry['total'],
        'lastWeek' => $entry['topics'],
    ];
}

$activityByRange = [
    'daily' => [
        'subtitle' => 'Topics & replies today vs yesterday',
        'currentLabel' => 'Today',
        'previousLabel' => 'Yesterday',
        'series' => array_map(fn($lbl, $cur, $prev) => [
            'day' => $lbl, 'thisWeek' => $cur, 'lastWeek' => $prev
        ], $dailyBuckets, $dailyCurrent, $dailyPrevious),
    ],
    'weekly' => [
        'subtitle' => 'Topics & replies by day of week',
        'currentLabel' => 'This Week',
        'previousLabel' => 'Last Week',
        'series' => array_map(fn($lbl, $cur, $prev) => [
            'day' => $lbl, 'thisWeek' => $cur, 'lastWeek' => $prev
        ], $weeklyLabels, $weeklyCurrent, $weeklyPrevious),
    ],
    'monthly' => [
        'subtitle' => 'Topics & replies this month vs last month',
        'currentLabel' => 'This Month',
        'previousLabel' => 'Last Month',
        'series' => array_map(fn($lbl, $cur, $prev) => [
            'day' => $lbl, 'thisWeek' => $cur, 'lastWeek' => $prev
        ], $monthlyLabels, $monthlyCurrent, $monthlyPrevious),
    ],
    'yearly' => [
        'subtitle' => 'Topics & replies this year vs last year',
        'currentLabel' => 'This Year',
        'previousLabel' => 'Last Year',
        'series' => array_map(fn($lbl, $cur, $prev) => [
            'day' => $lbl, 'thisWeek' => $cur, 'lastWeek' => $prev
        ], $yearlyLabels, $yearlyCurrent, $yearlyPrevious),
    ],
    'all_time' => [
        'subtitle' => 'All-time activity & new topics per month',
        'currentLabel' => 'Total Activity',
        'previousLabel' => 'New Topics',
        'series' => $allTimeSeries,
    ],
];

$avatarInitial = htmlspecialchars(strtoupper(mb_substr($displayName, 0, 1)), ENT_QUOTES, 'UTF-8');
$escapedDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
$escapedUsername = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - For-Whom</title>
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
                <a href="dashboard.php" class="admin-drawer-link active">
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
            <h1 style="margin-bottom: 1.5rem;">Admin Dashboard</h1>

            <div class="admin-stats-grid">
                <div class="admin-stat-card">
                    <div class="admin-stat-header">
                        <p class="admin-stat-label">Total Users</p>
                        <span class="admin-stat-icon icon-users" aria-hidden="true">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                        </span>
                    </div>
                    <h2 class="admin-stat-value"><?= $totalUsers ?></h2>
                </div>

                <div class="admin-stat-card">
                    <div class="admin-stat-header">
                        <p class="admin-stat-label">Categories</p>
                        <span class="admin-stat-icon icon-categories" aria-hidden="true">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
                            </svg>
                        </span>
                    </div>
                    <h2 class="admin-stat-value"><?= $totalCategories ?></h2>
                </div>

                <div class="admin-stat-card">
                    <div class="admin-stat-header">
                        <p class="admin-stat-label">Topics</p>
                        <span class="admin-stat-icon icon-topics" aria-hidden="true">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
                            </svg>
                        </span>
                    </div>
                    <h2 class="admin-stat-value"><?= $totalTopics ?></h2>
                </div>

                <div class="admin-stat-card">
                    <div class="admin-stat-header">
                        <p class="admin-stat-label">Posts &amp; Replies</p>
                        <span class="admin-stat-icon icon-replies" aria-hidden="true">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4c0-1.1.9-2 2-2h8a2 2 0 0 1 2 2z"></path>
                                <path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"></path>
                            </svg>
                        </span>
                    </div>
                    <h2 class="admin-stat-value"><?= $totalPosts ?></h2>
                </div>
            </div>

            <div class="admin-charts-grid">
                <section class="card admin-chart-card">
                    <div class="admin-chart-head">
                        <div>
                            <h2>Category Activity Totals</h2>
                            <p class="admin-chart-sub">Total topics and replies per category</p>
                        </div>
                    </div>
                    <div id="categoryTotalsChart" class="admin-chart-canvas"></div>
                </section>

                <section class="card admin-chart-card">
                    <div class="admin-chart-head" style="flex-wrap: wrap; gap: 0.75rem;">
                        <div>
                            <h2>User Activity</h2>
                            <p class="admin-chart-sub" id="userActivitySubtitle">Topics &amp; replies by day of week</p>
                        </div>
                        <div class="admin-chart-legend" id="userActivityLegend" aria-hidden="true">
                            <span><i class="legend-dot dot-this-week"></i><span id="legendCurrentText">This Week</span></span>
                            <span><i class="legend-dot dot-last-week"></i><span id="legendPreviousText">Last Week</span></span>
                        </div>
                    </div>

                    <div class="activity-range-filters" role="group" aria-label="User activity timeframe">
                        <button type="button" class="activity-filter-btn" data-range="daily" onclick="setActivityRange('daily')">Daily</button>
                        <button type="button" class="activity-filter-btn active" data-range="weekly" onclick="setActivityRange('weekly')">Weekly</button>
                        <button type="button" class="activity-filter-btn" data-range="monthly" onclick="setActivityRange('monthly')">Monthly</button>
                        <button type="button" class="activity-filter-btn" data-range="yearly" onclick="setActivityRange('yearly')">Yearly</button>
                        <button type="button" class="activity-filter-btn" data-range="all_time" onclick="setActivityRange('all_time')">All Time</button>
                    </div>

                    <div id="userActivityChart" class="admin-chart-canvas"></div>
                </section>
            </div>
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
            renderCategoryTotalsChart();
            renderUserActivityChart(true);
        }

        function toggleAdminDrawer() {
            const workspace = document.getElementById('adminWorkspace');
            const toggleBtn = document.getElementById('adminDrawerToggle');
            if (!workspace) return;
            const isOpen = workspace.classList.toggle('drawer-open');
            if (toggleBtn) toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }

        function toggleModerationGroup(btn) {
            if (!btn) return;
            const expanded = btn.getAttribute('aria-expanded') === 'true';
            btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            const submenu = btn.nextElementSibling;
            if (submenu) {
                submenu.style.display = expanded ? 'none' : '';
            }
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
                if (btn) btn.setAttribute('aria-expanded', 'false');
            }
        });

        const CATEGORY_DATA = <?= json_encode($categoryStats ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const ACTIVITY_RANGES = <?= json_encode($activityByRange ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const BAR_PALETTE = ['#38bdf8', '#34d399', '#fbbf24', '#a78bfa', '#f472b6', '#fb923c'];

        let currentActivityRange = 'weekly';
        let USER_ACTIVITY_DATA = (ACTIVITY_RANGES.weekly && ACTIVITY_RANGES.weekly.series) || [];
        let activeActivityIndex = Math.max(0, USER_ACTIVITY_DATA.length - (USER_ACTIVITY_DATA.length > 1 ? 2 : 1));
        let activityAnimFrameId = null;
        let activityChartState = null;

        function easeOutCubic(t) {
            return 1 - Math.pow(1 - t, 3);
        }

        function prefersReducedMotion() {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        }

        function animateChart(durationMs, onFrame, onComplete) {
            if (prefersReducedMotion() || durationMs <= 0) {
                onFrame(1);
                if (typeof onComplete === 'function') onComplete();
                return null;
            }

            const startTime = performance.now();
            let frameId = null;

            function step(now) {
                const rawProgress = Math.min(1, Math.max(0, (now - startTime) / durationMs));
                const easedProgress = easeOutCubic(rawProgress);
                onFrame(easedProgress);

                if (rawProgress < 1) {
                    frameId = requestAnimationFrame(step);
                } else if (typeof onComplete === 'function') {
                    onComplete();
                }
            }

            frameId = requestAnimationFrame(step);
            return frameId;
        }

        function createSvgEl(tag, attrs = {}) {
            const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
            Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, String(v)));
            return el;
        }

        function getChartPalette() {
            const isDark = document.documentElement.classList.contains('dark-mode');
            return {
                isDark,
                text: isDark ? '#cbd5e1' : '#475569',
                muted: isDark ? '#94a3b8' : '#64748b',
                grid: isDark ? '#334155' : '#e2e8f0',
                thisWeekLine: isDark ? '#38bdf8' : '#0284c7',
                thisWeekFill: isDark ? 'rgba(56, 189, 248, 0.16)' : 'rgba(2, 132, 199, 0.14)',
                lastWeekLine: isDark ? '#34d399' : '#16a34a',
                lastWeekFill: isDark ? 'rgba(52, 211, 153, 0.12)' : 'rgba(22, 163, 74, 0.10)',
                guideLine: isDark ? '#64748b' : '#94a3b8',
            };
        }

        function renderCategoryTotalsChart() {
            const container = document.getElementById('categoryTotalsChart');
            if (!container) return;
            container.innerHTML = '';

            const palette = getChartPalette();

            if (!Array.isArray(CATEGORY_DATA) || CATEGORY_DATA.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'admin-chart-empty';
                empty.textContent = 'No categories yet.';
                container.appendChild(empty);
                return;
            }

            const width = 460;
            const height = 240;
            const padLeft = 36;
            const padRight = 16;
            const padTop = 22;
            const padBottom = 46;
            const plotW = width - padLeft - padRight;
            const plotH = height - padTop - padBottom;
            const baseY = padTop + plotH;

            const totals = CATEGORY_DATA.map(c => ({
                name: String(c.name || ''),
                total: (Number(c.topic_count) || 0) + (Number(c.reply_count) || 0),
            }));

            const maxVal = Math.max(1, ...totals.map(d => d.total));
            const svg = createSvgEl('svg', {
                viewBox: `0 0 ${width} ${height}`,
                class: 'admin-svg-chart',
                role: 'img',
                'aria-label': 'Total activity per category bar chart'
            });

            const steps = 4;
            for (let i = 0; i <= steps; i++) {
                const ratio = i / steps;
                const y = padTop + plotH * (1 - ratio);
                const tickVal = Math.round(maxVal * ratio);

                svg.appendChild(createSvgEl('line', {
                    x1: padLeft, y1: y, x2: width - padRight, y2: y,
                    stroke: palette.grid, 'stroke-width': 1, 'stroke-dasharray': i === 0 ? 'none' : '3 3'
                }));

                const lbl = createSvgEl('text', {
                    x: padLeft - 8, y: y + 4,
                    'text-anchor': 'end', fill: palette.muted, 'font-size': 10
                });
                lbl.textContent = tickVal;
                svg.appendChild(lbl);
            }

            const slotW = plotW / totals.length;
            const barW = Math.min(44, slotW * 0.55);

            const animatedBars = totals.map((item, idx) => {
                const targetBarH = Math.max(2, (item.total / maxVal) * plotH);
                const x = padLeft + idx * slotW + (slotW - barW) / 2;
                const color = BAR_PALETTE[idx % BAR_PALETTE.length];

                const rect = createSvgEl('rect', {
                    x,
                    y: baseY - 2,
                    width: barW,
                    height: 2,
                    rx: 6,
                    fill: color
                });
                svg.appendChild(rect);

                const valText = createSvgEl('text', {
                    x: x + barW / 2,
                    y: baseY - 8,
                    'text-anchor': 'middle',
                    fill: palette.text,
                    'font-size': 11,
                    'font-weight': 'bold',
                    opacity: 0
                });
                valText.textContent = item.total;
                svg.appendChild(valText);

                const maxChars = totals.length > 5 ? 8 : 11;
                const shortName = item.name.length > maxChars
                    ? item.name.slice(0, maxChars - 1) + '…'
                    : item.name;

                const xLabel = createSvgEl('text', {
                    x: x + barW / 2, y: height - 12,
                    'text-anchor': 'middle', fill: palette.muted, 'font-size': 10
                });
                xLabel.textContent = shortName;
                svg.appendChild(xLabel);

                return { rect, valText, targetBarH };
            });

            container.appendChild(svg);

            const stagger = Math.min(70, 320 / Math.max(1, animatedBars.length));
            const baseDuration = 520;

            animateChart(baseDuration + stagger * animatedBars.length, (overallEased) => {
                const totalSpan = baseDuration + stagger * animatedBars.length;
                const elapsed = overallEased * totalSpan;

                animatedBars.forEach((bar, i) => {
                    const localRaw = Math.min(1, Math.max(0, (elapsed - i * stagger) / baseDuration));
                    const localEased = easeOutCubic(localRaw);
                    const currentH = Math.max(2, bar.targetBarH * localEased);
                    const currentY = baseY - currentH;

                    bar.rect.setAttribute('y', currentY);
                    bar.rect.setAttribute('height', currentH);
                    bar.valText.setAttribute('y', currentY - 6);
                    bar.valText.setAttribute('opacity', Math.min(1, localEased * 1.25));
                });
            });
        }

        function buildSmoothPath(points) {
            if (points.length === 0) return '';
            if (points.length === 1) return `M ${points[0].x} ${points[0].y}`;
            let d = `M ${points[0].x} ${points[0].y}`;
            for (let i = 0; i < points.length - 1; i++) {
                const p0 = points[i === 0 ? i : i - 1];
                const p1 = points[i];
                const p2 = points[i + 1];
                const p3 = points[i + 2 < points.length ? i + 2 : i + 1];

                const cp1x = p1.x + (p2.x - p0.x) / 6;
                const cp1y = p1.y + (p2.y - p0.y) / 6;
                const cp2x = p2.x - (p3.x - p1.x) / 6;
                const cp2y = p2.y - (p3.y - p1.y) / 6;

                d += ` C ${cp1x} ${cp1y}, ${cp2x} ${cp2y}, ${p2.x} ${p2.y}`;
            }
            return d;
        }

        function updateActivityFocus(idx, instant = false) {
            if (!activityChartState) return;
            const {
                thisWeekPts,
                lastWeekPts,
                guideLine,
                dotCurrent,
                dotPrevious,
                badgeGroup,
                badgeRect,
                t1,
                t2,
                currentLabel,
                previousLabel,
                width,
                padLeft,
                padRight,
                badgeW,
                badgeH,
            } = activityChartState;

            if (!Array.isArray(thisWeekPts) || thisWeekPts.length === 0) return;

            const focusIdx = Math.max(0, Math.min(idx, thisWeekPts.length - 1));
            activeActivityIndex = focusIdx;

            const curPt = thisWeekPts[focusIdx];
            const prevPt = lastWeekPts[focusIdx];

            guideLine.setAttribute('x1', curPt.x);
            guideLine.setAttribute('x2', curPt.x);
            guideLine.setAttribute('opacity', '0.75');

            dotCurrent.setAttribute('cx', curPt.x);
            dotCurrent.setAttribute('cy', curPt.y);
            dotCurrent.setAttribute('opacity', '1');

            dotPrevious.setAttribute('cx', prevPt.x);
            dotPrevious.setAttribute('cy', prevPt.y);
            dotPrevious.setAttribute('opacity', '1');

            const nextBadgeX = Math.max(padLeft, Math.min(width - padRight - badgeW, curPt.x - badgeW / 2));
            const nextBadgeY = Math.max(4, Math.min(curPt.y, prevPt.y) - badgeH - 8);

            if (badgeRect) {
                badgeRect.setAttribute('x', nextBadgeX);
                badgeRect.setAttribute('y', nextBadgeY);
            }
            t1.setAttribute('x', nextBadgeX + 8);
            t1.setAttribute('y', nextBadgeY + 12);
            t1.textContent = `${currentLabel} (${curPt.label}): ${curPt.val}`;

            t2.setAttribute('x', nextBadgeX + 8);
            t2.setAttribute('y', nextBadgeY + 24);
            t2.textContent = `${previousLabel}: ${prevPt.val}`;

            if (instant) {
                badgeGroup.setAttribute('opacity', '1');
            }
        }

        function renderUserActivityChart(shouldAnimate = true) {
            const container = document.getElementById('userActivityChart');
            if (!container) return;
            container.innerHTML = '';
            activityChartState = null;

            if (activityAnimFrameId !== null) {
                cancelAnimationFrame(activityAnimFrameId);
                activityAnimFrameId = null;
            }

            const palette = getChartPalette();
            const rangeMeta = ACTIVITY_RANGES[currentActivityRange] || {};
            const currentLabel = rangeMeta.currentLabel || 'Current';
            const previousLabel = rangeMeta.previousLabel || 'Previous';

            if (!Array.isArray(USER_ACTIVITY_DATA) || USER_ACTIVITY_DATA.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'admin-chart-empty';
                empty.textContent = 'No activity recorded yet.';
                container.appendChild(empty);
                return;
            }

            if (activeActivityIndex >= USER_ACTIVITY_DATA.length) {
                activeActivityIndex = USER_ACTIVITY_DATA.length - 1;
            }

            const width = 460;
            const height = 220;
            const padLeft = 36;
            const padRight = 16;
            const padTop = 24;
            const padBottom = 34;
            const plotW = width - padLeft - padRight;
            const plotH = height - padTop - padBottom;
            const baseY = padTop + plotH;

            const maxVal = Math.max(
                1,
                ...USER_ACTIVITY_DATA.map(d => Math.max(Number(d.thisWeek) || 0, Number(d.lastWeek) || 0))
            );

            const stepX = USER_ACTIVITY_DATA.length > 1 ? plotW / (USER_ACTIVITY_DATA.length - 1) : 0;

            const thisWeekPts = USER_ACTIVITY_DATA.map((d, i) => ({
                x: USER_ACTIVITY_DATA.length > 1 ? padLeft + i * stepX : padLeft + plotW / 2,
                y: baseY - ((Number(d.thisWeek) || 0) / maxVal) * plotH,
                val: Number(d.thisWeek) || 0,
                label: String(d.day || ''),
            }));

            const lastWeekPts = USER_ACTIVITY_DATA.map((d, i) => ({
                x: USER_ACTIVITY_DATA.length > 1 ? padLeft + i * stepX : padLeft + plotW / 2,
                y: baseY - ((Number(d.lastWeek) || 0) / maxVal) * plotH,
                val: Number(d.lastWeek) || 0,
                label: String(d.day || ''),
            }));

            const svg = createSvgEl('svg', {
                viewBox: `0 0 ${width} ${height}`,
                class: 'admin-svg-chart',
                role: 'img',
                'aria-label': 'User activity comparison chart'
            });

            const steps = 4;
            for (let i = 0; i <= steps; i++) {
                const ratio = i / steps;
                const y = padTop + plotH * (1 - ratio);
                const tickVal = Math.round(maxVal * ratio);

                svg.appendChild(createSvgEl('line', {
                    x1: padLeft, y1: y, x2: width - padRight, y2: y,
                    stroke: palette.grid, 'stroke-width': 1, 'stroke-dasharray': i === 0 ? 'none' : '3 3'
                }));

                const lbl = createSvgEl('text', {
                    x: padLeft - 8, y: y + 4,
                    'text-anchor': 'end', fill: palette.muted, 'font-size': 10
                });
                lbl.textContent = tickVal;
                svg.appendChild(lbl);
            }

            const focusIdx = Math.max(0, Math.min(activeActivityIndex, thisWeekPts.length - 1));
            const focusPt = thisWeekPts[focusIdx];
            const focusLastPt = lastWeekPts[focusIdx];

            const guideLine = createSvgEl('line', {
                x1: focusPt.x, y1: padTop, x2: focusPt.x, y2: baseY,
                stroke: palette.guideLine, 'stroke-width': 1, 'stroke-dasharray': '4 4', opacity: 0.75,
                style: 'pointer-events: none;'
            });
            svg.appendChild(guideLine);

            const lastAreaPath = createSvgEl('path', {
                fill: palette.lastWeekFill,
                opacity: shouldAnimate ? 0 : 1,
                style: 'pointer-events: none;'
            });
            const thisAreaPath = createSvgEl('path', {
                fill: palette.thisWeekFill,
                opacity: shouldAnimate ? 0 : 1,
                style: 'pointer-events: none;'
            });
            const lastLinePath = createSvgEl('path', {
                fill: 'none', stroke: palette.lastWeekLine, 'stroke-width': 2.2,
                'stroke-linecap': 'round', 'stroke-linejoin': 'round',
                style: 'pointer-events: none;'
            });
            const thisLinePath = createSvgEl('path', {
                fill: 'none', stroke: palette.thisWeekLine, 'stroke-width': 2.5,
                'stroke-linecap': 'round', 'stroke-linejoin': 'round',
                style: 'pointer-events: none;'
            });

            svg.appendChild(lastAreaPath);
            svg.appendChild(thisAreaPath);
            svg.appendChild(lastLinePath);
            svg.appendChild(thisLinePath);

            const dotCurrent = createSvgEl('circle', {
                cx: focusPt.x, cy: focusPt.y, r: 4.5,
                fill: palette.thisWeekLine, stroke: palette.isDark ? '#0f172a' : '#ffffff', 'stroke-width': 1.5,
                style: 'pointer-events: none;'
            });
            const dotPrevious = createSvgEl('circle', {
                cx: focusLastPt.x, cy: focusLastPt.y, r: 3.5,
                fill: palette.lastWeekLine, stroke: palette.isDark ? '#0f172a' : '#ffffff', 'stroke-width': 1.5,
                style: 'pointer-events: none;'
            });
            svg.appendChild(dotCurrent);
            svg.appendChild(dotPrevious);

            const badgeW = 164;
            const badgeH = 30;
            const badgeX = Math.max(padLeft, Math.min(width - padRight - badgeW, focusPt.x - badgeW / 2));
            const badgeY = Math.max(4, Math.min(focusPt.y, focusLastPt.y) - badgeH - 8);

            const badgeGroup = createSvgEl('g', {
                opacity: shouldAnimate ? 0 : 1,
                style: 'pointer-events: none;'
            });
            const badgeRect = createSvgEl('rect', {
                x: badgeX, y: badgeY, width: badgeW, height: badgeH, rx: 6,
                fill: palette.isDark ? '#1e293b' : '#ffffff',
                stroke: palette.grid, 'stroke-width': 1
            });
            badgeGroup.appendChild(badgeRect);

            const t1 = createSvgEl('text', {
                x: badgeX + 8, y: badgeY + 12,
                fill: palette.thisWeekLine, 'font-size': 9.5, 'font-weight': 'bold'
            });
            t1.textContent = `${currentLabel} (${focusPt.label}): ${focusPt.val}`;

            const t2 = createSvgEl('text', {
                x: badgeX + 8, y: badgeY + 24,
                fill: palette.lastWeekLine, 'font-size': 9.5, 'font-weight': 'bold'
            });
            t2.textContent = `${previousLabel}: ${focusLastPt.val}`;

            badgeGroup.appendChild(t1);
            badgeGroup.appendChild(t2);
            svg.appendChild(badgeGroup);

            const labelStride = thisWeekPts.length > 8 ? 2 : 1;
            thisWeekPts.forEach((pt, idx) => {
                if (idx % labelStride === 0 || idx === thisWeekPts.length - 1) {
                    const xLbl = createSvgEl('text', {
                        x: pt.x, y: height - 10,
                        'text-anchor': 'middle', fill: palette.muted, 'font-size': 10,
                        style: 'pointer-events: none;'
                    });
                    xLbl.textContent = pt.label;
                    svg.appendChild(xLbl);
                }

                const hitW = thisWeekPts.length > 1 ? stepX : plotW;
                const hitX = thisWeekPts.length > 1 ? (pt.x - hitW / 2) : padLeft;
                const hitRect = createSvgEl('rect', {
                    x: hitX, y: 0,
                    width: Math.max(20, hitW), height: height,
                    fill: 'transparent', style: 'cursor: pointer;'
                });
                hitRect.addEventListener('mouseenter', () => {
                    updateActivityFocus(idx, true);
                });
                hitRect.addEventListener('mousemove', () => {
                    updateActivityFocus(idx, true);
                });
                hitRect.addEventListener('click', () => {
                    updateActivityFocus(idx, true);
                });
                svg.appendChild(hitRect);
            });

            container.appendChild(svg);

            activityChartState = {
                thisWeekPts,
                lastWeekPts,
                guideLine,
                dotCurrent,
                dotPrevious,
                badgeGroup,
                badgeRect,
                t1,
                t2,
                currentLabel,
                previousLabel,
                width,
                padLeft,
                padRight,
                badgeW,
                badgeH,
            };

            const applyFrame = (eased) => {
                const animThisPts = thisWeekPts.map(pt => ({
                    ...pt,
                    y: baseY - (baseY - pt.y) * eased,
                }));
                const animLastPts = lastWeekPts.map(pt => ({
                    ...pt,
                    y: baseY - (baseY - pt.y) * eased,
                }));

                const lineThisD = buildSmoothPath(animThisPts);
                const lineLastD = buildSmoothPath(animLastPts);

                thisLinePath.setAttribute('d', lineThisD);
                lastLinePath.setAttribute('d', lineLastD);

                if (animThisPts.length > 1) {
                    const firstX = animThisPts[0].x;
                    const lastX = animThisPts[animThisPts.length - 1].x;
                    thisAreaPath.setAttribute('d', `${lineThisD} L ${lastX} ${baseY} L ${firstX} ${baseY} Z`);
                    lastAreaPath.setAttribute('d', `${lineLastD} L ${lastX} ${baseY} L ${firstX} ${baseY} Z`);
                } else {
                    thisAreaPath.setAttribute('d', '');
                    lastAreaPath.setAttribute('d', '');
                }

                thisAreaPath.setAttribute('opacity', String(eased));
                lastAreaPath.setAttribute('opacity', String(eased));

                const curAnimPt = animThisPts[activeActivityIndex];
                const prevAnimPt = animLastPts[activeActivityIndex];
                dotCurrent.setAttribute('cy', curAnimPt.y);
                dotPrevious.setAttribute('cy', prevAnimPt.y);

                const nextBadgeY = Math.max(4, Math.min(curAnimPt.y, prevAnimPt.y) - badgeH - 8);
                badgeRect.setAttribute('y', nextBadgeY);
                t1.setAttribute('y', nextBadgeY + 12);
                t2.setAttribute('y', nextBadgeY + 24);
                badgeGroup.setAttribute('opacity', String(Math.min(1, eased * 1.2)));
            };

            if (shouldAnimate) {
                activityAnimFrameId = animateChart(560, applyFrame, () => {
                    activityAnimFrameId = null;
                });
            } else {
                applyFrame(1);
            }
        }

        function setActivityRange(rangeKey) {
            if (!ACTIVITY_RANGES[rangeKey]) return;
            currentActivityRange = rangeKey;
            USER_ACTIVITY_DATA = ACTIVITY_RANGES[rangeKey].series || [];
            activeActivityIndex = Math.max(0, USER_ACTIVITY_DATA.length - (USER_ACTIVITY_DATA.length > 1 ? 2 : 1));

            const subtitleEl = document.getElementById('userActivitySubtitle');
            if (subtitleEl && ACTIVITY_RANGES[rangeKey].subtitle) {
                subtitleEl.textContent = ACTIVITY_RANGES[rangeKey].subtitle;
            }

            const curLegendEl = document.getElementById('legendCurrentText');
            const prevLegendEl = document.getElementById('legendPreviousText');
            if (curLegendEl && ACTIVITY_RANGES[rangeKey].currentLabel) {
                curLegendEl.textContent = ACTIVITY_RANGES[rangeKey].currentLabel;
            }
            if (prevLegendEl && ACTIVITY_RANGES[rangeKey].previousLabel) {
                prevLegendEl.textContent = ACTIVITY_RANGES[rangeKey].previousLabel;
            }

            document.querySelectorAll('.activity-filter-btn').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-range') === rangeKey);
            });

            renderUserActivityChart(true);
        }

        updateAdminDarkModeLabel();
        renderCategoryTotalsChart();
        renderUserActivityChart(true);
    </script>
</body>
</html>