<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Ensure user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];
$reply_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($reply_id <= 0) {
    header("Location: index.php");
    exit;
}

// Fetch the post and make sure the logged-in user is the actual author
$stmt = $pdo->prepare("SELECT * FROM posts WHERE id = ?");
$stmt->execute([$reply_id]);
$reply = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$reply || (int)$reply['user_id'] !== $currentUserId) {
    header("Location: index.php");
    exit;
}

$error = '';
$content = (string)$reply['content'];
$currentImage = !empty($reply['image']) ? basename(str_replace('\\', '/', (string)$reply['image'])) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $content = trim($_POST['content'] ?? '');
    $removeImage = !empty($_POST['remove_image']);
    $imagePath = $currentImage;
    $newUploadedFile = null;

    if ($removeImage && $imagePath !== null) {
        $imagePath = null;
    }

    // Handle new image upload if provided (max 5 MB)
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
                    $newUploadedFile = $newFileName;
                    $imagePath = $newFileName;
                } else {
                    $error = "Could not save uploaded image.";
                }
            }
        }
    }

    if (empty($error)) {
        if ($content !== '' || $imagePath !== null) {
            $updateStmt = $pdo->prepare("UPDATE posts SET content = ?, image = ? WHERE id = ?");
            $updateStmt->execute([$content, $imagePath, $reply_id]);

            // Remove old image file if replaced or removed, and no other row references it
            $oldCandidate = ($newUploadedFile !== null) ? $currentImage : ($removeImage ? $currentImage : null);
            if ($oldCandidate !== null && $oldCandidate !== $imagePath) {
                $refStmt = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE image = ? AND id != ?");
                $refStmt->execute([$oldCandidate, $reply_id]);
                if ((int)$refStmt->fetchColumn() === 0) {
                    $uploadsRoot = realpath(__DIR__ . '/assets/uploads');
                    $oldFullPath = $uploadsRoot ? realpath($uploadsRoot . DIRECTORY_SEPARATOR . $oldCandidate) : false;
                    if ($uploadsRoot && $oldFullPath && str_starts_with($oldFullPath, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($oldFullPath)) {
                        @unlink($oldFullPath);
                    }
                }
            }

            header("Location: topic.php?id=" . (int)$reply['topic_id'] . "#reply-" . $reply_id);
            exit;
        } else {
            $error = "Reply content cannot be empty.";
        }
    }
}

require_once 'includes/header.php';
?>

<div class="card" style="max-width: 680px; margin: 24px auto;">
    <h1 style="margin-bottom: 1.25rem; font-size: 1.45rem;">Edit Reply</h1>

    <?php if ($error): ?>
        <p class="error"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" class="composer-form">
        <label for="content">Content</label>
        <textarea name="content" id="content" rows="5" required><?= htmlspecialchars($content) ?></textarea>

        <?php if ($currentImage !== null): ?>
            <div style="margin-bottom: 1rem;">
                <p style="font-size: 0.85rem; color: #64748b; margin-bottom: 0.45rem;">Current Image:</p>
                <img src="assets/uploads/<?= htmlspecialchars($currentImage) ?>" alt="Current Attachment" class="post-attachment-img" style="max-width: 240px; max-height: 180px;">
                <label class="inline-check" style="margin-top: 0.6rem; margin-bottom: 0;">
                    <input type="checkbox" name="remove_image" value="1">
                    Remove current image
                </label>
            </div>
        <?php endif; ?>

        <div class="composer-footer" style="margin-top: 0.5rem;">
            <div class="composer-attachment-picker">
                <label class="image-upload-btn" title="Attach or replace image (max 5 MB)" aria-label="Attach image">
                    <input type="file" name="image" id="image" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-file-input" onchange="handleAttachmentChange(this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                        <circle cx="8.5" cy="8.5" r="1.5"></circle>
                        <polyline points="21 15 16 10 5 21"></polyline>
                    </svg>
                    <span class="image-upload-hint"><?= $currentImage !== null ? 'Replace Image' : 'Image' ?></span>
                </label>
                <span class="attachment-filename" aria-live="polite"></span>
                <button type="button" class="attachment-clear-btn" onclick="clearAttachment(this)" title="Remove selected image" aria-label="Remove selected image" style="display: none;">&times;</button>
            </div>

            <div class="composer-submit-group">
                <a href="topic.php?id=<?= (int)$reply['topic_id'] ?>#reply-<?= $reply_id ?>" class="btn-secondary-ghost" style="text-decoration: none; display: inline-flex; align-items: center;">Cancel</a>
                <button type="submit" class="btn-primary">Update Reply</button>
            </div>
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