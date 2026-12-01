<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$sessionUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$profileId = isset($_GET['id']) && (int)$_GET['id'] > 0
    ? (int)$_GET['id']
    : $sessionUserId;

if ($profileId <= 0) {
    header("Location: index.php");
    exit;
}

$activeFilter = $_GET['tab'] ?? 'overview';
if (!in_array($activeFilter, ['overview', 'posts', 'replies'], true)) {
    $activeFilter = 'overview';
}

// Fetch visited profile user details
$uStmt = $pdo->prepare("
    SELECT id, username, display_name, bio, avatar, banner, role, created_at
    FROM users
    WHERE id = ?
    LIMIT 1
");
$uStmt->execute([$profileId]);
$profileUser = $uStmt->fetch(PDO::FETCH_ASSOC);

if (!$profileUser) {
    http_response_code(404);
    require_once 'includes/header.php';
    echo '<div class="card"><h2>User not found</h2><p><a href="index.php">Return home</a></p></div>';
    require_once 'includes/footer.php';
    exit;
}

$rawDisplayName = trim((string)($profileUser['display_name'] ?? ''));
$profileUsername = trim((string)($profileUser['username'] ?? ''));
$profileDisplayName = $rawDisplayName !== '' ? $rawDisplayName : $profileUsername;
$profileHandle = $profileUsername !== '' ? '@' . $profileUsername : '';
$isOwnProfile = $sessionUserId > 0 && $sessionUserId === (int)$profileUser['id'];

// Fetch topics started by this profile user
$tStmt = $pdo->prepare("
    SELECT t.id, t.category_id, t.title, t.created_at,
           c.name AS category_name,
           u.username, u.display_name, u.avatar
    FROM topics t
    LEFT JOIN categories c ON t.category_id = c.id
    JOIN users u ON t.user_id = u.id
    WHERE t.user_id = ?
    ORDER BY t.created_at DESC
");
$tStmt->execute([$profileId]);
$userTopics = $tStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch replies/posts made by this profile user
$rStmt = $pdo->prepare("
    SELECT p.id, p.topic_id, p.parent_id, p.content, p.image, p.created_at,
           t.title AS topic_title,
           u.username, u.display_name, u.avatar
    FROM posts p
    JOIN topics t ON p.topic_id = t.id
    JOIN users u ON p.user_id = u.id
    WHERE p.user_id = ?
    ORDER BY p.created_at DESC
");
$rStmt->execute([$profileId]);
$userReplies = $rStmt->fetchAll(PDO::FETCH_ASSOC);

// Build combined activity feed for Overview
$activityItems = [];
foreach ($userTopics as $topic) {
    $activityItems[] = [
        'type'          => 'topic',
        'created_at'    => $topic['created_at'],
        'topic_id'      => (int)$topic['id'],
        'topic_title'   => $topic['title'],
        'category_name' => $topic['category_name'] ?? '',
        'username'      => $topic['username'],
        'display_name'  => $topic['display_name'],
        'avatar'        => $topic['avatar'],
    ];
}
foreach ($userReplies as $reply) {
    $activityItems[] = [
        'type'         => 'reply',
        'reply_id'     => (int)$reply['id'],
        'parent_id'    => $reply['parent_id'] !== null ? (int)$reply['parent_id'] : null,
        'created_at'   => $reply['created_at'],
        'topic_id'     => (int)$reply['topic_id'],
        'topic_title'  => $reply['topic_title'],
        'content'      => $reply['content'] ?? '',
        'image'        => $reply['image'] ?? '',
        'username'     => $reply['username'],
        'display_name' => $reply['display_name'],
        'avatar'       => $reply['avatar'],
    ];
}

usort($activityItems, function ($a, $b) {
    return strtotime($b['created_at']) <=> strtotime($a['created_at']);
});

$joinedDate = !empty($profileUser['created_at'])
    ? date('M j, Y', strtotime($profileUser['created_at']))
    : 'Unknown';

require_once 'includes/header.php';
?>

<div class="profile-layout">
    <div>
        <!-- Top Identity Header -->
        <div class="profile-top-identity">
            <div class="profile-main-avatar">
                <?php if (!empty($profileUser['avatar'])): ?>
                    <img src="<?= htmlspecialchars(ltrim((string)$profileUser['avatar'], '/'), ENT_QUOTES, 'UTF-8') ?>"
                         alt="<?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?>"
                         class="profile-avatar-img">
                <?php else: ?>
                    <?= htmlspecialchars(strtoupper(mb_substr($profileDisplayName, 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </div>
            <div class="profile-top-names">
                <h1><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></h1>
                <?php if ($profileHandle !== ''): ?>
                    <div class="handle"><?= htmlspecialchars($profileHandle, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Filter Pills -->
        <div class="profile-pill-tabs">
            <a href="profile.php?id=<?= $profileId ?>&amp;tab=overview" class="profile-pill-tab <?= $activeFilter === 'overview' ? 'active' : '' ?>">Overview</a>
            <a href="profile.php?id=<?= $profileId ?>&amp;tab=posts" class="profile-pill-tab <?= $activeFilter === 'posts' ? 'active' : '' ?>">Posts (<?= count($userTopics) ?>)</a>
            <a href="profile.php?id=<?= $profileId ?>&amp;tab=replies" class="profile-pill-tab <?= $activeFilter === 'replies' ? 'active' : '' ?>">Replies (<?= count($userReplies) ?>)</a>
        </div>

        <?php if ($activeFilter === 'posts'): ?>
            <?php if (empty($userTopics)): ?>
                <div class="feed-item-card">
                    <p class="feed-empty-text">No topics started yet.</p>
                </div>
            <?php else: ?>
                <?php foreach ($userTopics as $topic): ?>
                    <div class="feed-item-card">
                        <div class="feed-item-meta">
                            <strong><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                            <?php if (!empty($topic['category_name'])): ?>
                                <span>&bull;</span>
                                <span>in <?= htmlspecialchars((string)$topic['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                            <span>&bull;</span>
                            <span>Started a topic</span>
                            <span>&bull;</span>
                            <span><?= htmlspecialchars((string)$topic['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="feed-item-title">
                            <a href="topic.php?id=<?= (int)$topic['id'] ?>"><?= htmlspecialchars((string)$topic['title'], ENT_QUOTES, 'UTF-8') ?></a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

        <?php elseif ($activeFilter === 'replies'): ?>
            <?php if (empty($userReplies)): ?>
                <div class="feed-item-card">
                    <p class="feed-empty-text">No replies posted yet.</p>
                </div>
            <?php else: ?>
                <?php foreach ($userReplies as $reply): ?>
                    <div class="feed-item-card" id="reply-<?= (int)$reply['id'] ?>">
                        <div class="feed-item-meta">
                            <strong><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                            <span>replied on</span>
                            <a href="topic.php?id=<?= (int)$reply['topic_id'] ?>#reply-<?= (int)$reply['id'] ?>"><?= htmlspecialchars((string)$reply['topic_title'], ENT_QUOTES, 'UTF-8') ?></a>
                            <span>&bull;</span>
                            <span><?= htmlspecialchars((string)$reply['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="feed-item-body">
                            <?= htmlspecialchars((string)($reply['content'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

        <?php else: ?>
            <?php if (empty($activityItems)): ?>
                <div class="feed-item-card">
                    <p class="feed-empty-text">No activity yet.</p>
                </div>
            <?php else: ?>
                <?php foreach ($activityItems as $item): ?>
                    <div class="feed-item-card">
                        <?php if ($item['type'] === 'topic'): ?>
                            <div class="feed-item-meta">
                                <strong><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                                <?php if (!empty($item['category_name'])): ?>
                                    <span>&bull;</span>
                                    <span>in <?= htmlspecialchars((string)$item['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endif; ?>
                                <span>&bull;</span>
                                <span>Started a topic</span>
                                <span>&bull;</span>
                                <span><?= htmlspecialchars((string)$item['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="feed-item-title">
                                <a href="topic.php?id=<?= (int)$item['topic_id'] ?>"><?= htmlspecialchars((string)$item['topic_title'], ENT_QUOTES, 'UTF-8') ?></a>
                            </div>
                        <?php else: ?>
                            <div class="feed-item-meta">
                                <strong><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                                <span>replied on</span>
                                <a href="topic.php?id=<?= (int)$item['topic_id'] ?>#reply-<?= (int)$item['reply_id'] ?>"><?= htmlspecialchars((string)$item['topic_title'], ENT_QUOTES, 'UTF-8') ?></a>
                                <span>&bull;</span>
                                <span><?= htmlspecialchars((string)$item['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="feed-item-body">
                                <?= htmlspecialchars((string)($item['content'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Right Sidebar Card -->
    <aside class="profile-sidebar-card">
        <div class="profile-sidebar-banner">
            <?php if (!empty($profileUser['banner'])): ?>
                <img src="<?= htmlspecialchars(ltrim((string)$profileUser['banner'], '/'), ENT_QUOTES, 'UTF-8') ?>"
                     alt="<?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?> Banner">
            <?php endif; ?>
        </div>
        <div class="profile-sidebar-body">
            <div class="profile-sidebar-name"><?= htmlspecialchars($profileDisplayName, ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($profileHandle !== ''): ?>
                <div class="profile-sidebar-handle"><?= htmlspecialchars($profileHandle, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <div class="profile-sidebar-bio">
                <?= trim((string)($profileUser['bio'] ?? '')) !== ''
                    ? htmlspecialchars((string)$profileUser['bio'], ENT_QUOTES, 'UTF-8')
                    : 'No bio added yet.' ?>
            </div>

            <?php if ($isOwnProfile): ?>
                <div class="profile-edit-wrap">
                    <a href="settings.php?tab=profile" class="btn-primary profile-edit-btn">Edit Profile</a>
                </div>
            <?php endif; ?>

            <div class="profile-stats-grid">
                <div>
                    <div class="profile-stat-value"><?= count($userTopics) ?></div>
                    <div class="profile-stat-label">Topics</div>
                </div>
                <div>
                    <div class="profile-stat-value"><?= count($userReplies) ?></div>
                    <div class="profile-stat-label">Replies</div>
                </div>
                <div>
                    <div class="profile-stat-value"><?= htmlspecialchars(ucfirst((string)($profileUser['role'] ?? 'user')), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="profile-stat-label">Role</div>
                </div>
                <div>
                    <div class="profile-stat-value"><?= htmlspecialchars($joinedDate, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="profile-stat-label">Joined</div>
                </div>
            </div>
        </div>
    </aside>
</div>

<?php require_once 'includes/footer.php'; ?>