<?php
// Include the database connection and activity helpers
require_once 'includes/db.php';
require_once 'includes/activity.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Grab the topic ID from the URL parameters, default to 0 if not provided
$topic_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($topic_id <= 0) {
    header("Location: index.php");
    exit;
}

// Resolve current user & role (fallback to DB if session role isn't set yet)
$current_user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$current_role = 'guest';

if ($current_user_id > 0) {
    $current_role = $_SESSION['role'] ?? null;
    if ($current_role === null) {
        $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $roleStmt->execute([$current_user_id]);
        $current_role = $roleStmt->fetchColumn() ?: 'user';
        $_SESSION['role'] = $current_role;
    }
}

// Prepare a secure SQL query to fetch the topic details, category, topic author info, and vote state
$stmt = $pdo->prepare("
    SELECT topics.*,
           categories.name AS cat_name,
           categories.id AS cat_id,
           users.username AS topic_username,
           users.avatar AS topic_avatar,
           (SELECT COALESCE(SUM(vote_type), 0) FROM topic_votes WHERE topic_id = topics.id) AS score,
           (SELECT vote_type FROM topic_votes WHERE topic_id = topics.id AND user_id = ?) AS user_vote
    FROM topics
    JOIN categories ON topics.category_id = categories.id
    JOIN users ON topics.user_id = users.id
    WHERE topics.id = ?
");
$stmt->execute([$current_user_id, $topic_id]);
$topic = $stmt->fetch(PDO::FETCH_ASSOC);

// If the topic doesn't exist in the database, redirect back to the homepage
if (!$topic) {
    header("Location: index.php");
    exit;
}

// Record this topic visit for recent posts tracking
recordTopicVisit($pdo, $current_user_id, $topic_id);

$is_admin = ($current_role === 'admin');
$can_edit_topic = ($current_user_id > 0 && (int)$topic['user_id'] === $current_user_id);
$can_delete_topic = ($current_user_id > 0 && ($is_admin || (int)$topic['user_id'] === $current_user_id));
$can_report = ($current_user_id > 0);

$reportFlash = '';
$reportError = '';
if (isset($_GET['report_status'])) {
    switch ($_GET['report_status']) {
        case 'submitted':
            $reportFlash = "Thank you. Your report has been submitted to the moderation queue.";
            break;
        case 'duplicate':
            $reportFlash = "You already have an open report for this item.";
            break;
        case 'not_found':
        case 'invalid':
            $reportError = "Could not submit report because the target item was not found.";
            break;
    }
}

$allowedSorts = ['newest', 'oldest', 'most_liked', 'most_disliked'];
$replySort = isset($_GET['sort']) && in_array($_GET['sort'], $allowedSorts, true)
    ? $_GET['sort']
    : 'oldest';

$error = '';
$postedParentId = 0;
$draftMainContent = '';
$draftInlineContent = '';

// Check if the form was submitted via POST and the user is logged in
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $current_user_id > 0) {
    $content = trim($_POST['content'] ?? '');
    $rawParentId = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
    $parent_id = null;
    $parentAuthorId = null;
    $imagePath = null;

    if ($rawParentId !== null && $rawParentId > 0) {
        $parentCheck = $pdo->prepare("SELECT id, user_id FROM posts WHERE id = ? AND topic_id = ?");
        $parentCheck->execute([$rawParentId, $topic_id]);
        $parentRow = $parentCheck->fetch(PDO::FETCH_ASSOC);
        if ($parentRow) {
            $parent_id = (int)$parentRow['id'];
            $parentAuthorId = (int)$parentRow['user_id'];
            $postedParentId = $parent_id;
        }
    }

    if ($postedParentId > 0) {
        $draftInlineContent = $content;
    } else {
        $draftMainContent = $content;
    }

    // Handle file upload if an image was attached (max 5 MB)
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $maxFileSize = 5 * 1024 * 1024; // 5 MB

        if (
            $_FILES['image']['error'] === UPLOAD_ERR_INI_SIZE ||
            $_FILES['image']['error'] === UPLOAD_ERR_FORM_SIZE ||
            (isset($_FILES['image']['size']) && (int)$_FILES['image']['size'] > $maxFileSize)
        ) {
            $error = "Image must be smaller than 5 MB.";
        } elseif ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $error = "Image upload failed (error code " . (int)$_FILES['image']['error'] . ").";
        } else {
            $fileTmpPath = $_FILES['image']['tmp_name'];
            $fileName = $_FILES['image']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($fileTmpPath);

            $allowedMap = [
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png'  => ['png'],
                'image/gif'  => ['gif'],
                'image/webp' => ['webp'],
            ];

            if (!isset($allowedMap[$mime]) || !in_array($fileExtension, $allowedMap[$mime], true)) {
                $error = "Invalid image format. Allowed: JPG, PNG, GIF, WEBP.";
            } else {
                $uploadDir = __DIR__ . '/assets/uploads/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }

                $newFileName = md5(time() . bin2hex(random_bytes(6)) . $fileName) . '.' . $fileExtension;
                $dest_path = $uploadDir . $newFileName;

                if (move_uploaded_file($fileTmpPath, $dest_path)) {
                    $imagePath = $newFileName;
                } else {
                    $error = "Could not save uploaded image.";
                }
            }
        }
    }

    // If text content or an image exists, insert the reply into the database
    if (empty($error)) {
        if ($content !== '' || $imagePath !== null) {
            $stmt = $pdo->prepare("INSERT INTO posts (topic_id, user_id, content, image, parent_id) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$topic_id, $current_user_id, $content, $imagePath, $parent_id]);
            $newPostId = (int)$pdo->lastInsertId();

            $actorName = (string)($_SESSION['username'] ?? 'Someone');
            $targetLink = "topic.php?id=" . $topic_id . "#post-" . $newPostId;

            if ($parent_id !== null && $parentAuthorId !== null && $parentAuthorId > 0 && $parentAuthorId !== $current_user_id) {
                $notifStmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, actor_id, type, message, link, is_read, created_at)
                    VALUES (?, ?, 'reply', ?, ?, 0, NOW())
                ");
                $notifStmt->execute([
                    $parentAuthorId,
                    $current_user_id,
                    $actorName . " replied to your comment on \"" . mb_strimwidth((string)$topic['title'], 0, 50, '…') . "\"",
                    $targetLink,
                ]);
            } elseif ((int)$topic['user_id'] > 0 && (int)$topic['user_id'] !== $current_user_id) {
                $notifStmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, actor_id, type, message, link, is_read, created_at)
                    VALUES (?, ?, 'comment', ?, ?, 0, NOW())
                ");
                $notifStmt->execute([
                    (int)$topic['user_id'],
                    $current_user_id,
                    $actorName . " commented on \"" . mb_strimwidth((string)$topic['title'], 0, 50, '…') . "\"",
                    $targetLink,
                ]);
            }

            header("Location: topic.php?id=" . $topic_id . "&sort=" . urlencode($replySort) . "#post-" . $newPostId);
            exit;
        } else {
            $error = "Reply cannot be empty.";
        }
    }
}

// Fetch all posts/comments in chronological order so replies stay in natural order under their parents
$stmt = $pdo->prepare("
    SELECT posts.*, users.username, users.avatar,
    (SELECT COALESCE(SUM(vote_type), 0) FROM post_votes WHERE post_id = posts.id) AS score,
    (SELECT vote_type FROM post_votes WHERE post_id = posts.id AND user_id = ?) AS user_vote
    FROM posts
    JOIN users ON posts.user_id = users.id
    WHERE topic_id = ?
    ORDER BY posts.created_at ASC, posts.id ASC
");
$stmt->execute([$current_user_id, $topic_id]);
$posts = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Map posts by ID and group child replies under their parent post
$postMap = [];
$childrenByParent = [];
$topLevelPosts = [];

foreach ($posts as $p) {
    $pid = (int)$p['id'];
    $p['id'] = $pid;
    $p['parent_id'] = !empty($p['parent_id']) ? (int)$p['parent_id'] : null;
    $p['score'] = (int)($p['score'] ?? 0);
    $postMap[$pid] = $p;
}

foreach ($postMap as $pid => $p) {
    $parentId = $p['parent_id'];
    if ($parentId !== null && isset($postMap[$parentId])) {
        $childrenByParent[$parentId][] = $pid;
    } else {
        $topLevelPosts[] = $pid;
    }
}

// Sort ONLY top-level main comments according to $replySort
usort($topLevelPosts, function (int $aId, int $bId) use ($postMap, $replySort): int {
    $a = $postMap[$aId];
    $b = $postMap[$bId];

    if ($replySort === 'most_liked') {
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return strcmp($b['created_at'], $a['created_at']) ?: ($b['id'] <=> $a['id']);
    }

    if ($replySort === 'most_disliked') {
        if ($a['score'] !== $b['score']) {
            return $a['score'] <=> $b['score'];
        }
        return strcmp($b['created_at'], $a['created_at']) ?: ($b['id'] <=> $a['id']);
    }

    if ($replySort === 'newest') {
        return strcmp($b['created_at'], $a['created_at']) ?: ($b['id'] <=> $a['id']);
    }

    // Default: 'oldest'
    return strcmp($a['created_at'], $b['created_at']) ?: ($a['id'] <=> $b['id']);
});

// Helper to resolve avatar paths cleanly
function resolveAvatarSrc(?string $rawAvatar): ?string
{
    $trimmed = trim((string)($rawAvatar ?? ''));
    if ($trimmed === '') {
        return null;
    }
    $normalized = ltrim(str_replace('\\', '/', $trimmed), '/');
    $candidate = str_starts_with($normalized, 'assets/uploads/avatars/')
        ? $normalized
        : 'assets/uploads/avatars/' . $normalized;

    return is_file(__DIR__ . '/' . $candidate) ? $candidate : null;
}

// Helper to render the inline report form for a topic or post
function renderReportForm(string $targetType, int $targetId, int $topicId): string
{
    $uid = 'report-' . htmlspecialchars($targetType, ENT_QUOTES) . '-' . $targetId;
    return '
    <form method="POST" action="report.php" id="' . $uid . '" class="report-inline-form" style="display: none;">
        <input type="hidden" name="target_type" value="' . htmlspecialchars($targetType, ENT_QUOTES) . '">
        <input type="hidden" name="target_id" value="' . $targetId . '">
        <input type="hidden" name="topic_id" value="' . $topicId . '">
        <div class="report-form-row">
            <label for="' . $uid . '-reason">Reason</label>
            <select id="' . $uid . '-reason" name="reason" required>
                <option value="spam">Spam or promotion</option>
                <option value="harassment">Harassment or abuse</option>
                <option value="off_topic">Off-topic or low effort</option>
                <option value="misinformation">Misinformation</option>
                <option value="other">Other</option>
            </select>
        </div>
        <div class="report-form-row">
            <label for="' . $uid . '-details">Additional context (optional)</label>
            <textarea id="' . $uid . '-details" name="details" rows="2" maxlength="1000" placeholder="Provide brief details for moderators..."></textarea>
        </div>
        <div class="settings-inline-actions">
            <button type="submit" class="btn-primary">Submit Report</button>
            <button type="button" class="btn-secondary-ghost" onclick="toggleReportForm(\'' . $uid . '\')">Cancel</button>
        </div>
    </form>';
}

// Recursive renderer for a comment and its nested replies
function renderCommentNode(
    int $postId,
    array $postMap,
    array $childrenByParent,
    int $current_user_id,
    bool $is_admin,
    bool $isNested = false
): void {
    if (!isset($postMap[$postId])) {
        return;
    }

    $post = $postMap[$postId];
    $topicId = (int)$post['topic_id'];
    $post_owner = ((int)$post['user_id'] === $current_user_id);
    $can_edit_post = ($current_user_id > 0 && $post_owner);
    $can_delete_post = ($current_user_id > 0 && ($is_admin || $post_owner));
    $can_report_post = ($current_user_id > 0);
    $has_post_menu = ($can_edit_post || $can_delete_post || $can_report_post);
    $profileUrl = 'profile.php?id=' . (int)$post['user_id'];
    $avatarSrc = resolveAvatarSrc($post['avatar'] ?? null);
    $userVote = isset($post['user_vote']) && $post['user_vote'] !== null ? (int)$post['user_vote'] : 0;
    $voteClass = $userVote === 1 ? 'voted-up' : ($userVote === -1 ? 'voted-down' : '');
    $reportFormId = 'report-post-' . (int)$post['id'];
    ?>
    <div class="comment-item <?= $isNested ? 'is-nested' : '' ?>" id="post-<?= (int)$post['id'] ?>">

        <!-- Author Info Header with Profile Picture Avatar & Profile Hyperlink -->
        <div class="post-author-header">
            <a href="<?= htmlspecialchars($profileUrl) ?>" class="post-author-link" aria-label="View <?= htmlspecialchars($post['username']) ?>'s profile">
                <?php if ($avatarSrc !== null): ?>
                    <img src="<?= htmlspecialchars($avatarSrc) ?>" alt="Avatar" class="post-avatar-img">
                <?php else: ?>
                    <div class="post-avatar-placeholder">
                        <?= strtoupper(substr($post['username'], 0, 1)) ?>
                    </div>
                <?php endif; ?>
            </a>

            <div class="post-author-meta">
                <a href="<?= htmlspecialchars($profileUrl) ?>" class="post-author-name">
                    <?= htmlspecialchars($post['username']) ?>
                </a>
                <span class="post-timestamp"><?= htmlspecialchars($post['created_at']) ?></span>
            </div>
        </div>

        <div class="comment-content-column">
            <!-- Show a quoted snippet preview if this post is replying to a parent post -->
            <?php if (!empty($post['parent_id']) && isset($postMap[(int)$post['parent_id']])): ?>
                <?php $parentPost = $postMap[(int)$post['parent_id']]; ?>
                <div class="quoted-box">
                    <a href="profile.php?id=<?= (int)$parentPost['user_id'] ?>" class="quoted-author">
                        @<?= htmlspecialchars($parentPost['username']) ?>:
                    </a>
                    <p class="quoted-text"><?= htmlspecialchars($parentPost['content']) ?></p>
                </div>
            <?php endif; ?>

            <!-- Render the main text content of the post -->
            <?php if (!empty($post['content'])): ?>
                <div class="post-body-text"><?= htmlspecialchars($post['content']) ?></div>
            <?php endif; ?>

            <!-- Render the attached image if one exists -->
            <?php if (!empty($post['image'])): ?>
                <div class="post-attachment-wrap">
                    <img src="assets/uploads/<?= htmlspecialchars($post['image']) ?>" alt="Attached Image" class="post-attachment-img">
                </div>
            <?php endif; ?>

            <!-- Unified Vote Pill & Action Buttons Bar -->
            <div class="post-actions-bar comment-actions-bar">
                <div class="vote-pill <?= $voteClass ?>" id="vote-pill-<?= (int)$post['id'] ?>">
                    <button type="button" onclick="castVote(<?= (int)$post['id'] ?>, 1)" class="vote-arrow up-arrow" title="Upvote">
                        ▲
                    </button>
                    <span class="vote-score" id="score-<?= (int)$post['id'] ?>"><?= (int)$post['score'] ?></span>
                    <button type="button" onclick="castVote(<?= (int)$post['id'] ?>, -1)" class="vote-arrow down-arrow" title="Downvote">
                        ▼
                    </button>
                </div>

                <div class="post-right-actions">
                    <!-- Reply button opens the inline composer directly under this comment -->
                    <?php if ($current_user_id > 0): ?>
                        <button type="button" onclick="setReplyTo(<?= (int)$post['id'] ?>, '<?= htmlspecialchars($post['username'], ENT_QUOTES) ?>')" class="btn-reply-link">Reply</button>
                    <?php endif; ?>

                    <?php if ($has_post_menu): ?>
                        <div class="action-dropdown">
                            <button type="button" class="action-dropdown-toggle" onclick="toggleActionDropdown(event, this)" aria-label="Post actions" title="More actions">&middot;&middot;&middot;</button>
                            <div class="action-dropdown-menu">
                                <?php if ($can_edit_post): ?>
                                    <a href="edit_reply.php?id=<?= (int)$post['id'] ?>" class="action-dropdown-item">Edit</a>
                                <?php endif; ?>
                                <?php if ($can_delete_post): ?>
                                    <a href="delete_reply.php?id=<?= (int)$post['id'] ?>"
                                       onclick="return confirm('Are you sure you want to delete this reply?');"
                                       class="action-dropdown-item danger">Delete</a>
                                <?php endif; ?>
                                <?php if ($can_report_post): ?>
                                    <button type="button"
                                            class="action-dropdown-item"
                                            onclick="openReportFromMenu(this, '<?= htmlspecialchars($reportFormId, ENT_QUOTES) ?>')">
                                        Report
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($can_report_post): ?>
                <?= renderReportForm('post', (int)$post['id'], $topicId) ?>
            <?php endif; ?>

            <!-- Inline Reply Box Target Slot under this comment -->
            <div class="inline-reply-slot" id="reply-slot-<?= (int)$post['id'] ?>"></div>

            <!-- Nested replies stay in chronological order under this comment -->
            <?php if (!empty($childrenByParent[$postId])): ?>
                <?php foreach ($childrenByParent[$postId] as $childId): ?>
                    <?php renderCommentNode((int)$childId, $postMap, $childrenByParent, $current_user_id, $is_admin, true); ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

$topicProfileUrl = 'profile.php?id=' . (int)$topic['user_id'];
$topicAvatarSrc = resolveAvatarSrc($topic['topic_avatar'] ?? null);
$topicUserVote = isset($topic['user_vote']) && $topic['user_vote'] !== null ? (int)$topic['user_vote'] : 0;
$topicVoteClass = $topicUserVote === 1 ? 'voted-up' : ($topicUserVote === -1 ? 'voted-down' : '');
$backToCategoryLabel = 'Back to ' . $topic['cat_name'];
$has_topic_menu = ($can_edit_topic || $can_delete_topic || $can_report);

// Include the top navigation header template
require_once 'includes/header.php';
?>

<?php if ($reportFlash !== ''): ?>
    <div class="settings-success"><?= htmlspecialchars($reportFlash) ?></div>
<?php endif; ?>
<?php if ($reportError !== ''): ?>
    <p class="error"><?= htmlspecialchars($reportError) ?></p>
<?php endif; ?>

<!-- Main Topic Card (Distinct from comments below) -->
<article class="card main-topic-card">
    <div class="topic-card-topbar">
        <div class="topic-topbar-left">
            <a href="category.php?id=<?= (int)$topic['cat_id'] ?>"
               class="back-circle-btn"
               title="<?= htmlspecialchars($backToCategoryLabel) ?>"
               aria-label="<?= htmlspecialchars($backToCategoryLabel) ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
            </a>

            <div class="post-author-header" style="margin-bottom: 0;">
                <a href="<?= htmlspecialchars($topicProfileUrl) ?>" class="post-author-link" aria-label="View <?= htmlspecialchars($topic['topic_username']) ?>'s profile">
                    <?php if ($topicAvatarSrc !== null): ?>
                        <img src="<?= htmlspecialchars($topicAvatarSrc) ?>" alt="Avatar" class="post-avatar-img">
                    <?php else: ?>
                        <div class="post-avatar-placeholder">
                            <?= strtoupper(substr($topic['topic_username'], 0, 1)) ?>
                        </div>
                    <?php endif; ?>
                </a>

                <div class="topic-meta-line">
                    <a href="category.php?id=<?= (int)$topic['cat_id'] ?>" class="topic-cat-badge">
                        <?= htmlspecialchars($topic['cat_name']) ?>
                    </a>
                    <span>&bull;</span>
                    <a href="<?= htmlspecialchars($topicProfileUrl) ?>" class="post-author-name">
                        <?= htmlspecialchars($topic['topic_username']) ?>
                    </a>
                    <span>&bull;</span>
                    <span class="post-timestamp"><?= htmlspecialchars($topic['created_at']) ?></span>
                </div>
            </div>
        </div>

        <?php if ($has_topic_menu): ?>
            <div class="topic-mod-actions">
                <div class="action-dropdown">
                    <button type="button" class="action-dropdown-toggle" onclick="toggleActionDropdown(event, this)" aria-label="Topic actions" title="More actions">&middot;&middot;&middot;</button>
                    <div class="action-dropdown-menu">
                        <?php if ($can_edit_topic): ?>
                            <a href="edit_topic.php?id=<?= (int)$topic['id'] ?>" class="action-dropdown-item">Edit Topic</a>
                        <?php endif; ?>
                        <?php if ($can_delete_topic): ?>
                            <a href="delete_topic.php?id=<?= (int)$topic['id'] ?>"
                               onclick="return confirm('Are you sure you want to delete this topic? This will also delete all replies.');"
                               class="action-dropdown-item danger">Delete Topic</a>
                        <?php endif; ?>
                        <?php if ($can_report): ?>
                            <button type="button"
                                    class="action-dropdown-item"
                                    onclick="openReportFromMenu(this, 'report-topic-<?= (int)$topic['id'] ?>')">
                                Report
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <h1 class="main-topic-title"><?= htmlspecialchars($topic['title']) ?></h1>

    <?php if (!empty($topic['content'])): ?>
        <div class="post-body-text main-topic-body"><?= htmlspecialchars($topic['content']) ?></div>
    <?php endif; ?>

    <?php if (!empty($topic['image'])): ?>
        <div class="post-attachment-wrap">
            <img src="assets/uploads/<?= htmlspecialchars($topic['image']) ?>" alt="Topic Image" class="post-attachment-img main-topic-img">
        </div>
    <?php endif; ?>

    <!-- Main Topic Vote Pill -->
    <div class="post-actions-bar" style="margin-top: 1rem;">
        <div class="vote-pill <?= $topicVoteClass ?>" id="topic-vote-pill-<?= (int)$topic['id'] ?>">
            <button type="button" onclick="castVote(<?= (int)$topic['id'] ?>, 1, 'topic')" class="vote-arrow up-arrow" title="Upvote">
                ▲
            </button>
            <span class="vote-score" id="topic-score-<?= (int)$topic['id'] ?>"><?= (int)($topic['score'] ?? 0) ?></span>
            <button type="button" onclick="castVote(<?= (int)$topic['id'] ?>, -1, 'topic')" class="vote-arrow down-arrow" title="Downvote">
                ▼
            </button>
        </div>
    </div>

    <?php if ($can_report): ?>
        <?= renderReportForm('topic', (int)$topic['id'], (int)$topic['id']) ?>
    <?php endif; ?>
</article>

<!-- Permanent Reply Box Directly Under the Main Topic (Top-level comments) -->
<?php if ($current_user_id > 0): ?>
    <?php if ($error && $postedParentId === 0): ?>
        <p class="error"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <div class="card reply-form-card" id="main-topic-reply-section">
        <form method="POST" enctype="multipart/form-data" class="composer-form">
            <input type="hidden" name="parent_id" value="">
            <textarea name="content" rows="3" required placeholder="Join the conversation..."><?= htmlspecialchars($draftMainContent) ?></textarea>

            <div class="composer-footer">
                <div class="composer-attachment-picker">
                    <label class="image-upload-btn" title="Attach image (max 5 MB)" aria-label="Attach image">
                        <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-file-input" onchange="handleAttachmentChange(this)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                            <circle cx="8.5" cy="8.5" r="1.5"></circle>
                            <polyline points="21 15 16 10 5 21"></polyline>
                        </svg>
                        <span class="image-upload-hint">Image</span>
                    </label>
                    <span class="attachment-filename" aria-live="polite"></span>
                    <button type="button" class="attachment-clear-btn" onclick="clearAttachment(this)" title="Remove selected image" aria-label="Remove selected image" style="display: none;">&times;</button>
                </div>

                <button type="submit" class="btn-primary">Comment</button>
            </div>
        </form>
    </div>

    <!-- Reusable Inline Reply Box (Dock-moved beneath the comment being replied to) -->
    <div id="inline-reply-stash" style="display: none;">
        <div class="card reply-form-card is-inline-reply" id="inline-reply-box">
            <div id="replying-to-banner" class="replying-to-banner" style="display: block;">
                Replying to <span id="reply-username" class="replying-to-user"></span>
            </div>

            <?php if ($error && $postedParentId > 0): ?>
                <p class="error"><?= htmlspecialchars($error) ?></p>
            <?php endif; ?>

            <form method="POST" enctype="multipart/form-data" class="composer-form" id="inline-reply-form">
                <input type="hidden" name="parent_id" id="inline-parent-id" value="<?= $postedParentId > 0 ? $postedParentId : '' ?>">
                <textarea name="content" id="inline-reply-textarea" rows="3" required placeholder="Write a reply..."><?= htmlspecialchars($draftInlineContent) ?></textarea>

                <div class="composer-footer">
                    <div class="composer-attachment-picker">
                        <label class="image-upload-btn" title="Attach image (max 5 MB)" aria-label="Attach image">
                            <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-file-input" onchange="handleAttachmentChange(this)">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                                <circle cx="8.5" cy="8.5" r="1.5"></circle>
                                <polyline points="21 15 16 10 5 21"></polyline>
                            </svg>
                            <span class="image-upload-hint">Image</span>
                        </label>
                        <span class="attachment-filename" aria-live="polite"></span>
                        <button type="button" class="attachment-clear-btn" onclick="clearAttachment(this)" title="Remove selected image" aria-label="Remove selected image" style="display: none;">&times;</button>
                    </div>

                    <div class="composer-submit-group">
                        <button type="button" onclick="cancelReply()" class="btn-secondary-ghost">Cancel</button>
                        <button type="submit" class="btn-primary">Comment</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
<?php else: ?>
    <div class="card reply-form-card">
        <p class="login-prompt" style="margin-top: 0;"><a href="auth/login.php">Log in</a> to join the conversation.</p>
    </div>
<?php endif; ?>

<!-- Comments Stream -->
<section class="comments-section">
    <div class="comments-header" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <h2>Comments (<?= count($posts) ?>)</h2>

        <form method="GET" action="topic.php" style="display: inline-flex; align-items: center; gap: 8px; margin: 0;">
            <input type="hidden" name="id" value="<?= (int)$topic_id ?>">
            <label for="reply-sort" style="margin: 0; font-size: 0.85rem; white-space: nowrap;">Sort by</label>
            <select name="sort" id="reply-sort" onchange="this.form.submit()" style="width: auto; margin: 0; padding: 6px 10px; font-size: 0.85rem;">
                <option value="newest" <?= $replySort === 'newest' ? 'selected' : '' ?>>Sort by newest</option>
                <option value="oldest" <?= $replySort === 'oldest' ? 'selected' : '' ?>>Sort by oldest</option>
                <option value="most_liked" <?= $replySort === 'most_liked' ? 'selected' : '' ?>>Sort by most liked</option>
                <option value="most_disliked" <?= $replySort === 'most_disliked' ? 'selected' : '' ?>>Sort by most disliked</option>
            </select>
        </form>
    </div>

    <div class="posts-container">
        <?php foreach ($topLevelPosts as $rootId): ?>
            <?php renderCommentNode((int)$rootId, $postMap, $childrenByParent, $current_user_id, $is_admin, false); ?>
        <?php endforeach; ?>
    </div>
</section>

<!-- JavaScript for Inline Threaded Replies, Ellipses Menus, Image Picker, Reporting, and AJAX Voting -->
<script>
// Toggles ellipses dropdown menus and closes any other open menu
function toggleActionDropdown(event, triggerBtn) {
    event.stopPropagation();
    const dropdown = triggerBtn.closest('.action-dropdown');
    const isOpen = dropdown.classList.contains('open');

    document.querySelectorAll('.action-dropdown.open').forEach(openMenu => {
        if (openMenu !== dropdown) {
            openMenu.classList.remove('open');
        }
    });

    dropdown.classList.toggle('open', !isOpen);
}

// Closes any open ellipses dropdown when clicking outside
document.addEventListener('click', function (event) {
    if (!event.target.closest('.action-dropdown')) {
        document.querySelectorAll('.action-dropdown.open').forEach(openMenu => {
            openMenu.classList.remove('open');
        });
    }
});

// Opens the inline report form from a dropdown menu item and closes the menu
function openReportFromMenu(menuItemBtn, formId) {
    const dropdown = menuItemBtn.closest('.action-dropdown');
    if (dropdown) {
        dropdown.classList.remove('open');
    }
    toggleReportForm(formId, true);
}

// Toggles an inline report form and closes any other open report forms
function toggleReportForm(formId, forceOpen = null) {
    const target = document.getElementById(formId);
    if (!target) return;

    const isCurrentlyOpen = target.style.display === 'block';
    const nextOpen = forceOpen !== null ? Boolean(forceOpen) : !isCurrentlyOpen;

    document.querySelectorAll('.report-inline-form').forEach(form => {
        if (form !== target) {
            form.style.display = 'none';
        }
    });

    target.style.display = nextOpen ? 'block' : 'none';

    if (nextOpen) {
        const select = target.querySelector('select');
        if (select) {
            select.focus();
        }
    }
}

// Updates filename indicator when a file is chosen via the image icon button
function handleAttachmentChange(input) {
    const picker = input.closest('.composer-attachment-picker');
    if (!picker) return;
    const nameEl = picker.querySelector('.attachment-filename');
    const clearBtn = picker.querySelector('.attachment-clear-btn');

    if (input.files && input.files.length > 0) {
        if (nameEl) nameEl.textContent = input.files[0].name;
        if (clearBtn) clearBtn.style.display = 'inline-flex';
    } else {
        if (nameEl) nameEl.textContent = '';
        if (clearBtn) clearBtn.style.display = 'none';
    }
}

// Clears the selected image attachment
function clearAttachment(btn) {
    const picker = btn.closest('.composer-attachment-picker');
    if (!picker) return;
    const input = picker.querySelector('input[type="file"]');
    const nameEl = picker.querySelector('.attachment-filename');
    if (input) input.value = '';
    if (nameEl) nameEl.textContent = '';
    btn.style.display = 'none';
}

// Docks the inline reply box beneath the target comment
function setReplyTo(postId, username) {
    const stash = document.getElementById('inline-reply-stash');
    const box = document.getElementById('inline-reply-box');
    const slot = document.getElementById('reply-slot-' + postId);
    const parentInput = document.getElementById('inline-parent-id');
    const replyUserEl = document.getElementById('reply-username');
    const textarea = document.getElementById('inline-reply-textarea');

    if (!box || !slot) return;

    if (stash && box.parentNode !== slot) {
        slot.appendChild(box);
    }

    if (parentInput) parentInput.value = postId;
    if (replyUserEl) replyUserEl.textContent = '@' + username;
    box.style.display = 'block';

    if (textarea) {
        textarea.focus();
    }
}

// Hides and returns the inline reply box to the stash
function cancelReply() {
    const stash = document.getElementById('inline-reply-stash');
    const box = document.getElementById('inline-reply-box');
    const parentInput = document.getElementById('inline-parent-id');
    const replyUserEl = document.getElementById('reply-username');

    if (box) box.style.display = 'none';
    if (parentInput) parentInput.value = '';
    if (replyUserEl) replyUserEl.textContent = '';
    if (stash && box && box.parentNode !== stash) {
        stash.appendChild(box);
    }
}

<?php if ($postedParentId > 0): ?>
document.addEventListener('DOMContentLoaded', function () {
    const parentEl = document.getElementById('post-<?= $postedParentId ?>');
    const authorLink = parentEl ? parentEl.querySelector('.post-author-name') : null;
    const authorName = authorLink ? authorLink.textContent.trim() : 'user';
    setReplyTo(<?= $postedParentId ?>, authorName);
});
<?php endif; ?>

// Sends an AJAX vote request for either a post or a topic
function castVote(targetId, voteType, targetKind = 'post') {
    const payload = new URLSearchParams();
    payload.append('vote_type', String(voteType));
    if (targetKind === 'topic') {
        payload.append('topic_id', String(targetId));
    } else {
        payload.append('post_id', String(targetId));
    }

    fetch('vote.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: payload.toString()
    })
    .then(res => res.json())
    .then(data => {
        if (data && data.error) {
            alert(data.error);
            return;
        }
        const scoreEl = document.getElementById((targetKind === 'topic' ? 'topic-score-' : 'score-') + targetId);
        const pillEl = document.getElementById((targetKind === 'topic' ? 'topic-vote-pill-' : 'vote-pill-') + targetId);
        if (scoreEl && typeof data.score !== 'undefined') {
            scoreEl.textContent = data.score;
        }
        if (pillEl && typeof data.user_vote !== 'undefined') {
            pillEl.classList.remove('voted-up', 'voted-down');
            if (Number(data.user_vote) === 1) {
                pillEl.classList.add('voted-up');
            } else if (Number(data.user_vote) === -1) {
                pillEl.classList.add('voted-down');
            }
        }
    })
    .catch(() => {});
}
</script>

<?php require_once 'includes/footer.php'; ?>