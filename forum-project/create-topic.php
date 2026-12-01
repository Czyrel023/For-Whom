<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];
$category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$error = '';

$title = '';
$content = '';
$cat_id = $category_id;

$stmt = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC");
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
$validCategoryIds = array_map(static fn($c) => (int)$c['id'], $categories);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $cat_id = (int)($_POST['category_id'] ?? 0);
    $imagePath = null;

    if (!in_array($cat_id, $validCategoryIds, true)) {
        $error = "Please select a valid category.";
    } elseif ($title === '' || $content === '') {
        $error = "Title and content fields are required.";
    }

    // Handle Image Upload (5 MB limit)
    if (empty($error) && isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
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
                $uploadFileDir = __DIR__ . '/assets/uploads/';
                if (!is_dir($uploadFileDir)) {
                    mkdir($uploadFileDir, 0775, true);
                }

                $newFileName = md5(time() . $fileName) . '.' . $fileExtension;
                $dest_path = $uploadFileDir . $newFileName;

                if (move_uploaded_file($fileTmpPath, $dest_path)) {
                    $imagePath = $newFileName;
                } else {
                    $error = "Error moving the uploaded file.";
                }
            } else {
                $error = "Invalid file type. Only JPG, PNG, GIF, and WEBP are allowed.";
            }
        } else {
            $error = "Image upload failed (error code {$_FILES['image']['error']}).";
        }
    }

    if (empty($error)) {
        $stmt = $pdo->prepare("INSERT INTO topics (category_id, user_id, title, content, image) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$cat_id, $currentUserId, $title, $content, $imagePath]);
        $topic_id = (int)$pdo->lastInsertId();

        header("Location: topic.php?id=" . $topic_id);
        exit;
    }
}

require_once 'includes/header.php';
?>

<div class="card" style="max-width: 720px; margin: 24px auto;">
    <h1 style="margin-bottom: 1.25rem;">Create New Topic</h1>

    <?php if ($error): ?>
        <p class="error"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <label for="category_id">Category</label>
        <select name="category_id" id="category_id" required>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= (int)$cat['id'] ?>" <?= ((int)$cat['id'] === $cat_id) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cat['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="title">Topic Title</label>
        <input type="text" name="title" id="title" value="<?= htmlspecialchars($title) ?>" required>

        <label for="content">Initial Message</label>
        <textarea name="content" id="content" rows="8" required><?= htmlspecialchars($content) ?></textarea>

        <div class="composer-footer">
            <div class="composer-attachment-picker">
                <label class="image-upload-btn" title="Attach image" aria-label="Attach image">
                    <input type="file" name="image" id="image" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-file-input" onchange="handleAttachmentChange(this)">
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

            <button type="submit" class="btn-primary">Publish Topic</button>
        </div>
    </form>
</div>

<script>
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

function clearAttachment(btn) {
    const picker = btn.closest('.composer-attachment-picker');
    if (!picker) return;
    const input = picker.querySelector('input[type="file"]');
    const nameEl = picker.querySelector('.attachment-filename');

    if (input) input.value = '';
    if (nameEl) nameEl.textContent = '';
    btn.style.display = 'none';
}
</script>

<?php require_once 'includes/footer.php'; ?>