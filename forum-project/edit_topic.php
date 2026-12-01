<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Make sure user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];
$topic_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($topic_id <= 0) {
    header("Location: index.php");
    exit;
}

// Detect whether `content` and `image` columns exist on `topics`
$topicColumns = [];
$colStmt = $pdo->query("SHOW COLUMNS FROM topics");
foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
    $topicColumns[$col['Field']] = true;
}
$hasContentCol = isset($topicColumns['content']);
$hasImageCol = isset($topicColumns['image']);

// Fetch the topic
$stmt = $pdo->prepare("SELECT * FROM topics WHERE id = ?");
$stmt->execute([$topic_id]);
$topic = $stmt->fetch(PDO::FETCH_ASSOC);

// Security check to make sure topic exists AND the logged-in user is the owner
if (!$topic || (int)$topic['user_id'] !== $currentUserId) {
    header("Location: index.php");
    exit;
}

$title = (string)($topic['title'] ?? '');
$initialMessage = $hasContentCol ? (string)($topic['content'] ?? '') : '';
$currentImage = $hasImageCol ? (string)($topic['image'] ?? '') : '';

/**
 * Deletes an unreferenced image file inside assets/uploads/ safely.
 */
function deleteOrphanTopicUpload(PDO $pdo, string $filename, int $topicId, bool $hasImageCol): void
{
    $cleanName = basename(str_replace('\\', '/', $filename));
    if ($cleanName === '') {
        return;
    }

    $inPosts = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE image = ?");
    $inPosts->execute([$cleanName]);
    if ((int)$inPosts->fetchColumn() > 0) {
        return;
    }

    if ($hasImageCol) {
        $inTopics = $pdo->prepare("SELECT COUNT(*) FROM topics WHERE image = ? AND id != ?");
        $inTopics->execute([$cleanName, $topicId]);
        if ((int)$inTopics->fetchColumn() > 0) {
            return;
        }
    }

    $uploadsRoot = realpath(__DIR__ . '/assets/uploads');
    $filePath = realpath(__DIR__ . '/assets/uploads/' . $cleanName);
    if ($uploadsRoot && $filePath && str_starts_with($filePath, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($filePath)) {
        @unlink($filePath);
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    if ($hasContentCol) {
        $initialMessage = trim($_POST['content'] ?? '');
    }

    $newImageName = $currentImage !== '' ? $currentImage : null;
    $removeImage = $hasImageCol && isset($_POST['remove_image']);

    if (empty($title)) {
        $error = "Topic title cannot be empty.";
    }

    // Handle optional image replacement/upload (max 5 MB, matching create/reply upload rules)
    if (empty($error) && $hasImageCol && isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $maxFileSize = 5 * 1024 * 1024; // 5 MB

        if (
            $_FILES['image']['error'] === UPLOAD_ERR_INI_SIZE ||
            $_FILES['image']['error'] === UPLOAD_ERR_FORM_SIZE ||
            $_FILES['image']['size'] > $maxFileSize
        ) {
            $error = "Image must be smaller than 5 MB.";
        } elseif ($_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['image']['tmp_name'];
            $fileName = $_FILES['image']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

            if (in_array($fileExtension, $allowedExtensions, true)) {
                $uploadDir = __DIR__ . '/assets/uploads/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }

                $generatedName = md5(time() . $fileName) . '.' . $fileExtension;
                $destPath = $uploadDir . $generatedName;

                if (move_uploaded_file($fileTmpPath, $destPath)) {
                    $newImageName = $generatedName;
                    $removeImage = false;
                } else {
                    $error = "Could not save uploaded image.";
                }
            } else {
                $error = "Invalid image format. Allowed: JPG, PNG, GIF, WEBP.";
            }
        } else {
            $error = "Image upload failed (error code {$_FILES['image']['error']}).";
        }
    } elseif ($removeImage) {
        $newImageName = null;
    }

    if (empty($error)) {
        if ($hasContentCol && $hasImageCol) {
            $upd = $pdo->prepare("UPDATE topics SET title = ?, content = ?, image = ? WHERE id = ? AND user_id = ?");
            $upd->execute([
                $title,
                $initialMessage !== '' ? $initialMessage : null,
                $newImageName,
                $topic_id,
                $currentUserId,
            ]);
        } elseif ($hasContentCol) {
            $upd = $pdo->prepare("UPDATE topics SET title = ?, content = ? WHERE id = ? AND user_id = ?");
            $upd->execute([
                $title,
                $initialMessage !== '' ? $initialMessage : null,
                $topic_id,
                $currentUserId,
            ]);
        } elseif ($hasImageCol) {
            $upd = $pdo->prepare("UPDATE topics SET title = ?, image = ? WHERE id = ? AND user_id = ?");
            $upd->execute([
                $title,
                $newImageName,
                $topic_id,
                $currentUserId,
            ]);
        } else {
            $upd = $pdo->prepare("UPDATE topics SET title = ? WHERE id = ? AND user_id = ?");
            $upd->execute([$title, $topic_id, $currentUserId]);
        }

        if ($hasImageCol && $currentImage !== '' && $currentImage !== (string)$newImageName) {
            deleteOrphanTopicUpload($pdo, $currentImage, $topic_id, true);
        }

        header("Location: topic.php?id=" . $topic_id);
        exit;
    }
}

require_once 'includes/header.php';
?>

<div class="card" style="max-width: 720px; margin: 24px auto;">
    <h1 style="margin-bottom: 1.25rem;">Edit Topic</h1>

    <?php if ($error): ?>
        <p class="error"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <label for="title">Topic Title</label>
        <input type="text" name="title" id="title" value="<?= htmlspecialchars($title) ?>" required>

        <?php if ($hasContentCol): ?>
            <label for="content">Initial Message</label>
            <textarea name="content" id="content" rows="6" placeholder="Write your topic post..."><?= htmlspecialchars($initialMessage) ?></textarea>
        <?php endif; ?>

        <?php if ($hasImageCol): ?>
            <?php if ($currentImage !== '' && is_file(__DIR__ . '/assets/uploads/' . basename($currentImage))): ?>
                <div class="post-attachment-wrap" style="margin-bottom: 0.75rem;">
                    <img src="assets/uploads/<?= htmlspecialchars(basename($currentImage)) ?>" alt="Current Topic Image" class="post-attachment-img">
                </div>
                <label class="inline-check">
                    <input type="checkbox" name="remove_image" value="1"> Remove current image
                </label>
            <?php endif; ?>

            <label for="image">Attach Image</label>
            <input type="file" name="image" id="image" accept="image/jpeg,image/png,image/gif,image/webp">
        <?php endif; ?>

        <div style="display: flex; gap: 10px; align-items: center;">
            <button type="submit" class="btn-primary">Save Changes</button>
            <a href="topic.php?id=<?= (int)$topic['id'] ?>" class="btn-secondary-ghost" style="text-decoration: none;">Cancel</a>
        </div>
    </form>
</div>

<?php require_once 'includes/footer.php'; ?>