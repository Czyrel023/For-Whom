<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    header("Location: index.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
$stmt->execute([$id]);
$category = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$category) {
    header("Location: index.php");
    exit;
}

$allowedSorts = ['newest', 'oldest', 'most_liked', 'most_disliked'];
$sort = isset($_GET['sort']) && in_array($_GET['sort'], $allowedSorts, true)
    ? $_GET['sort']
    : 'newest';

$orderBySql = match ($sort) {
    'oldest'        => 'topics.created_at ASC, topics.id ASC',
    'most_liked'    => 'score DESC, topics.created_at DESC, topics.id DESC',
    'most_disliked' => 'score ASC, topics.created_at DESC, topics.id DESC',
    default         => 'topics.created_at DESC, topics.id DESC',
};

$current_user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

$stmt = $pdo->prepare("
    SELECT topics.*,
           users.username,
           (SELECT COUNT(*) FROM posts WHERE posts.topic_id = topics.id) AS reply_count,
           (SELECT COALESCE(SUM(vote_type), 0) FROM topic_votes WHERE topic_id = topics.id) AS score,
           (SELECT vote_type FROM topic_votes WHERE topic_id = topics.id AND user_id = ?) AS user_vote
    FROM topics
    JOIN users ON topics.user_id = users.id
    WHERE category_id = ?
    ORDER BY {$orderBySql}
");
$stmt->execute([$current_user_id, $id]);
$topics = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once 'includes/header.php';
?>

<h1><?= htmlspecialchars($category['name']) ?></h1>
<p style="margin-bottom: 20px;"><?= htmlspecialchars($category['description']) ?></p>

<div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 20px;">
    <?php if ($current_user_id > 0): ?>
        <a href="create-topic.php?category_id=<?= (int)$category['id'] ?>" class="btn-primary">Start New Topic</a>
    <?php else: ?>
        <span></span>
    <?php endif; ?>

    <form method="GET" action="category.php" style="display: inline-flex; align-items: center; gap: 8px; margin: 0;">
        <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
        <label for="category-sort" style="margin: 0; font-size: 0.875rem; white-space: nowrap;">Sort by</label>
        <select name="sort" id="category-sort" onchange="this.form.submit()" style="width: auto; margin: 0; padding: 7px 12px; font-size: 0.875rem;">
            <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Sort by newest</option>
            <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Sort by oldest</option>
            <option value="most_liked" <?= $sort === 'most_liked' ? 'selected' : '' ?>>Sort by most liked</option>
            <option value="most_disliked" <?= $sort === 'most_disliked' ? 'selected' : '' ?>>Sort by most disliked</option>
        </select>
    </form>
</div>

<table>
    <thead>
        <tr>
            <th>Topic</th>
            <th>Started By</th>
            <th>Votes</th>
            <th>Replies</th>
            <th>Date</th>
        </tr>
    </thead>
    <tbody>
        <?php if (empty($topics)): ?>
            <tr><td colspan="5">No topics found in this category yet.</td></tr>
        <?php else: ?>
            <?php foreach ($topics as $t): ?>
                <?php
                $tUserVote = isset($t['user_vote']) && $t['user_vote'] !== null ? (int)$t['user_vote'] : 0;
                $tVoteClass = $tUserVote === 1 ? 'voted-up' : ($tUserVote === -1 ? 'voted-down' : '');
                $rawReplies = (int)$t['reply_count'];
                $displayReplies = $rawReplies > 0 ? $rawReplies - 1 : 0;
                ?>
                <tr>
                    <td><a href="topic.php?id=<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['title']) ?></a></td>
                    <td><?= htmlspecialchars($t['username']) ?></td>
                    <td>
                        <div class="vote-pill <?= $tVoteClass ?>" id="topic-vote-pill-<?= (int)$t['id'] ?>">
                            <button type="button" onclick="castVote(<?= (int)$t['id'] ?>, 1, 'topic')" class="vote-arrow up-arrow" title="Upvote">
                                ▲
                            </button>
                            <span class="vote-score" id="topic-score-<?= (int)$t['id'] ?>"><?= (int)($t['score'] ?? 0) ?></span>
                            <button type="button" onclick="castVote(<?= (int)$t['id'] ?>, -1, 'topic')" class="vote-arrow down-arrow" title="Downvote">
                                ▼
                            </button>
                        </div>
                    </td>
                    <td><?= $displayReplies ?></td>
                    <td><?= htmlspecialchars($t['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </tbody>
</table>

<script>
function castVote(id, type, target = 'post') {
    const isTopic = target === 'topic';
    const paramName = isTopic ? 'topic_id' : 'post_id';
    const scoreEl = document.getElementById(isTopic ? `topic-score-${id}` : `score-${id}`);
    const pillEl = document.getElementById(isTopic ? `topic-vote-pill-${id}` : `vote-pill-${id}`);

    fetch(`vote.php?${paramName}=${id}&type=${type}&target=${target}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                if (scoreEl) {
                    scoreEl.innerText = data.score;
                }

                if (pillEl) {
                    pillEl.classList.remove('voted-up', 'voted-down');

                    if (data.user_vote === 1) {
                        pillEl.classList.add('voted-up');
                    } else if (data.user_vote === -1) {
                        pillEl.classList.add('voted-down');
                    }
                }
            } else if (data.error === 'Not authenticated') {
                window.location.href = 'auth/login.php';
            }
        })
        .catch(error => console.error('Error casting vote:', error));
}
</script>

<?php require_once 'includes/footer.php'; ?>