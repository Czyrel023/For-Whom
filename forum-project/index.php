<?php
require_once 'includes/db.php';
require_once 'includes/activity.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_recent_posts'])) {
    clearRecentVisits($pdo, $currentUserId);
    header("Location: index.php");
    exit;
}

// Fetch categories with description, topic count, and reply count
$categoriesStmt = $pdo->query("
    SELECT
        c.id,
        c.name,
        c.description,
        COUNT(DISTINCT t.id) AS topic_count,
        COUNT(p.id) AS reply_count
    FROM categories c
    LEFT JOIN topics t ON t.category_id = c.id
    LEFT JOIN posts p ON p.topic_id = t.id
    GROUP BY c.id, c.name, c.description
    ORDER BY c.name ASC
");
$categories = $categoriesStmt->fetchAll(PDO::FETCH_ASSOC);

$recentPosts = getRecentVisitedTopics($pdo, $currentUserId, 5);

require_once 'includes/header.php';
?>

<div class="forum-index-layout">
    <section class="forum-feed-column">
        <?php if (empty($categories)): ?>
            <div class="topic-header">
                <h1 class="topic-title">Categories</h1>
            </div>
            <div class="card">
                <p class="feed-empty-text">No categories available yet.</p>
            </div>
        <?php else: ?>
            <!-- Pinned Categories Section (appears above Categories when at least one is pinned) -->
            <div id="pinnedCategoriesBlock" class="pinned-categories-block" aria-label="Pinned categories">
                <div class="category-section-heading-row">
                    <h2 class="topic-title" style="font-size: 2rem;">Pinned Categories</h2>
                    <span id="pinnedCategoriesCount" class="pinned-count-pill">0</span>
                </div>
                <div id="pinnedCategoriesList" class="category-grid-list"></div>
            </div>

            <!-- Main Categories Section -->
            <div id="allCategoriesBlock">
                <div class="topic-header">
                    <h1 class="topic-title">Categories</h1>
                </div>

                <div id="allCategoriesList" class="category-grid-list">
                    <?php foreach ($categories as $cat): ?>
                        <?php
                            $cid = (int)$cat['id'];
                            $catNameRaw = (string)$cat['name'];
                            $catName = htmlspecialchars($catNameRaw, ENT_QUOTES, 'UTF-8');
                            $catDesc = trim((string)($cat['description'] ?? ''));
                            $tCount = (int)($cat['topic_count'] ?? 0);
                            $rCount = (int)($cat['reply_count'] ?? 0);
                        ?>
                        <div class="card category-item-card" data-category-id="<?= $cid ?>">
                            <div class="category-card-header-row">
                                <h2 class="category-card-title">
                                    <a href="category.php?id=<?= $cid ?>"><?= $catName ?></a>
                                </h2>
                                <button type="button"
                                        class="pin-category-btn"
                                        data-pin-btn="<?= $cid ?>"
                                        aria-pressed="false"
                                        aria-label="Pin <?= $catName ?> to top"
                                        title="Pin to top"
                                        onclick="togglePinCategory(<?= $cid ?>)">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M12 17v5"></path>
                                        <path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"></path>
                                    </svg>
                                </button>
                            </div>

                            <?php if ($catDesc !== ''): ?>
                                <p class="category-card-desc">
                                    <?= htmlspecialchars($catDesc, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>

                            <div class="topic-meta-line category-card-stats">
                                <span><?= $tCount ?> <?= $tCount === 1 ? 'topic' : 'topics' ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <aside class="recent-posts-sidebar" aria-label="Recent posts visited">
        <div class="recent-posts-card">
            <div class="recent-posts-header">
                <h2 class="recent-posts-title">RECENT POSTS</h2>
                <?php if (!empty($recentPosts)): ?>
                    <form method="POST" style="margin: 0;">
                        <button type="submit" name="clear_recent_posts" class="recent-posts-clear">
                            Clear
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (empty($recentPosts)): ?>
                <p class="recent-posts-empty">Posts you open will appear here.</p>
            <?php else: ?>
                <div class="recent-posts-list">
                    <?php foreach ($recentPosts as $rp): ?>
                        <?php
                            $rpId = (int)$rp['id'];
                            $rpCat = trim((string)($rp['category_name'] ?? 'General')) ?: 'General';
                            $rpTitle = (string)($rp['title'] ?? '');
                            $rpReplies = (int)($rp['reply_count'] ?? 0);
                        ?>
                        <a href="topic.php?id=<?= $rpId ?>" class="recent-post-item">
                            <div class="recent-post-meta">
                                <span class="recent-post-cat"><?= htmlspecialchars($rpCat, ENT_QUOTES, 'UTF-8') ?></span>
                                <span>&bull;</span>
                                <span><?= htmlspecialchars((string)($rp['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="recent-post-heading">
                                <?= htmlspecialchars($rpTitle, ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="recent-post-stats">
                                <?= $rpReplies ?> <?= $rpReplies === 1 ? 'reply' : 'replies' ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </aside>
</div>

<script>
(function () {
    const STORAGE_KEY = 'for_whom_pinned_categories_user_<?= $currentUserId ?>';

    function loadPinnedIds() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            const list = raw ? JSON.parse(raw) : [];
            return Array.isArray(list)
                ? list.map(Number).filter(id => Number.isInteger(id) && id > 0)
                : [];
        } catch (err) {
            return [];
        }
    }

    function savePinnedIds(ids) {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(ids));
        } catch (err) {}
    }

    function applyPinButtonState(card, isPinned) {
        const btn = card.querySelector('[data-pin-btn]');
        if (!btn) return;

        const link = card.querySelector('.category-card-title a');
        const label = link ? link.textContent.trim() : 'category';

        btn.classList.toggle('is-pinned', isPinned);
        btn.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
        btn.setAttribute('aria-label', isPinned ? `Unpin ${label}` : `Pin ${label} to top`);
        btn.setAttribute('title', isPinned ? 'Unpin category' : 'Pin to top');
    }

    function renderPinnedAndCategories() {
        const pinnedBlock = document.getElementById('pinnedCategoriesBlock');
        const pinnedList = document.getElementById('pinnedCategoriesList');
        const allList = document.getElementById('allCategoriesList');
        const countEl = document.getElementById('pinnedCategoriesCount');

        if (!pinnedBlock || !pinnedList || !allList) return;

        const cards = Array.from(document.querySelectorAll('#allCategoriesList .category-item-card, #pinnedCategoriesList .category-item-card'));
        cards.forEach((card, idx) => {
            if (!card.dataset.sortOrder) {
                card.dataset.sortOrder = String(idx);
            }
        });

        const pinnedIds = loadPinnedIds();
        const pinnedSet = new Set(pinnedIds);

        const pinnedCards = pinnedIds
            .map(id => cards.find(c => Number(c.dataset.categoryId) === id))
            .filter(Boolean);

        const remainingCards = cards
            .filter(c => !pinnedSet.has(Number(c.dataset.categoryId)))
            .sort((a, b) => Number(a.dataset.sortOrder) - Number(b.dataset.sortOrder));

        pinnedList.innerHTML = '';
        allList.innerHTML = '';

        pinnedCards.forEach(card => {
            applyPinButtonState(card, true);
            pinnedList.appendChild(card);
        });

        remainingCards.forEach(card => {
            applyPinButtonState(card, false);
            allList.appendChild(card);
        });

        if (countEl) {
            countEl.textContent = String(pinnedCards.length);
        }

        pinnedBlock.classList.toggle('has-pinned', pinnedCards.length > 0);
    }

    window.togglePinCategory = function (categoryId) {
        const id = Number(categoryId);
        if (!Number.isInteger(id) || id <= 0) return;

        const ids = loadPinnedIds();
        const existingIndex = ids.indexOf(id);

        if (existingIndex !== -1) {
            ids.splice(existingIndex, 1);
        } else {
            ids.push(id);
        }

        savePinnedIds(ids);
        renderPinnedAndCategories();
    };

    renderPinnedAndCategories();
})();
</script>

<?php require_once 'includes/footer.php'; ?>