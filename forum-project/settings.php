<?php
require_once 'includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: auth/login.php");
    exit;
}

$userId = (int)$_SESSION['user_id'];
$activeTab = ($_GET['tab'] ?? 'account') === 'profile' ? 'profile' : 'account';

$errors = [];
$success = '';
$openPanel = '';

/**
 * Helper to validate and store uploaded images (avatars or banners).
 */
function handleImageUpload(string $fieldName, string $targetSubdir, int $maxBytes, array &$errors): ?string
{
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        $errors[] = "Upload failed for {$fieldName} (error code {$_FILES[$fieldName]['error']}).";
        return null;
    }

    if ($_FILES[$fieldName]['size'] > $maxBytes) {
        $maxMb = round($maxBytes / (1024 * 1024), 1);
        $errors[] = ucfirst($fieldName) . " must be {$maxMb} MB or smaller.";
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES[$fieldName]['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    if (!isset($allowedMimes[$mime])) {
        $errors[] = ucfirst($fieldName) . " must be a JPG, PNG, GIF, or WEBP image.";
        return null;
    }

    $uploadDir = __DIR__ . '/assets/uploads/' . $targetSubdir . '/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $filename = $targetSubdir . '_' . bin2hex(random_bytes(8)) . '.' . $allowedMimes[$mime];
    $destination = $uploadDir . $filename;

    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $destination)) {
        $errors[] = "Could not save uploaded {$fieldName}.";
        return null;
    }

    return 'assets/uploads/' . $targetSubdir . '/' . $filename;
}

/**
 * Removes a local upload file if it resides safely inside assets/uploads/.
 */
function deleteManagedUpload(?string $storedPath): void
{
    if (empty($storedPath)) {
        return;
    }

    $normalized = ltrim(str_replace('\\', '/', $storedPath), '/');
    if (!str_starts_with($normalized, 'assets/uploads/')) {
        return;
    }

    $fullPath = realpath(__DIR__ . '/' . $normalized);
    $uploadsRoot = realpath(__DIR__ . '/assets/uploads');

    if ($fullPath && $uploadsRoot && str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
        @unlink($fullPath);
    }
}

// Fetch current user record
$stmt = $pdo->prepare("SELECT id, username, email, password, gender, dob, display_name, bio, avatar, banner FROM users WHERE id = ?");
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    session_destroy();
    header("Location: auth/login.php");
    exit;
}

// Handle POST submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_email') {
        $activeTab = 'account';
        $email = trim($_POST['email'] ?? '');

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = "Please enter a valid email address.";
            $openPanel = 'row-email';
        } else {
            $upd = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
            $upd->execute([$email, $userId]);
            $success = "Email address updated.";
        }
    } elseif ($action === 'update_gender') {
        $activeTab = 'account';
        $genderInput = trim($_POST['gender'] ?? '');
        $allowedGenders = ['Male', 'Female', 'Other'];
        $gender = in_array($genderInput, $allowedGenders, true) ? $genderInput : null;

        $upd = $pdo->prepare("UPDATE users SET gender = ? WHERE id = ?");
        $upd->execute([$gender, $userId]);
        $success = "Gender updated.";
    } elseif ($action === 'update_dob') {
        $activeTab = 'account';
        $dobInput = trim($_POST['dob'] ?? '');
        $dob = null;

        if ($dobInput !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $dobInput);
            if ($d && $d->format('Y-m-d') === $dobInput) {
                $dob = $dobInput;
            } else {
                $errors[] = "Please enter a valid Date of Birth.";
                $openPanel = 'row-dob';
            }
        }

        if (empty($errors)) {
            $upd = $pdo->prepare("UPDATE users SET dob = ? WHERE id = ?");
            $upd->execute([$dob, $userId]);
            $success = "Date of Birth updated.";
        }
    } elseif ($action === 'update_password') {
        $activeTab = 'account';
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $storedHash = $user['password'] ?? '';

        if ($currentPassword === '' || !password_verify($currentPassword, $storedHash)) {
            $errors[] = "Current password is incorrect.";
        }
        if ($newPassword === '' || strlen($newPassword) < 6) {
            $errors[] = "New password must be at least 6 characters.";
        } elseif ($newPassword !== $confirmPassword) {
            $errors[] = "New password and confirmation do not match.";
        }

        if (!empty($errors)) {
            $openPanel = 'row-password';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $upd->execute([$newHash, $userId]);
            $success = "Password updated.";
        }
    } elseif ($action === 'update_display_name') {
        $activeTab = 'profile';
        $displayName = trim($_POST['display_name'] ?? '');

        if (mb_strlen($displayName) > 100) {
            $errors[] = "Display name must be 100 characters or fewer.";
            $openPanel = 'row-display-name';
        } else {
            $upd = $pdo->prepare("UPDATE users SET display_name = ? WHERE id = ?");
            $upd->execute([$displayName !== '' ? $displayName : null, $userId]);
            $success = "Display name updated.";
        }
    } elseif ($action === 'update_bio') {
        $activeTab = 'profile';
        $bio = trim($_POST['bio'] ?? '');

        if (mb_strlen($bio) > 500) {
            $errors[] = "Bio must be 500 characters or fewer.";
            $openPanel = 'row-bio';
        } else {
            $upd = $pdo->prepare("UPDATE users SET bio = ? WHERE id = ?");
            $upd->execute([$bio !== '' ? $bio : null, $userId]);
            $success = "Bio updated.";
        }
    } elseif ($action === 'update_avatar') {
        $activeTab = 'profile';
        $removeAvatar = isset($_POST['remove_avatar']);
        $uploadedAvatar = handleImageUpload('avatar', 'avatars', 2 * 1024 * 1024, $errors);

        if (!empty($errors)) {
            $openPanel = 'row-avatar';
        } else {
            $oldAvatar = $user['avatar'] ?? null;
            $avatarPath = $oldAvatar;

            if ($removeAvatar) {
                $avatarPath = null;
                deleteManagedUpload($oldAvatar);
            } elseif ($uploadedAvatar !== null) {
                $avatarPath = $uploadedAvatar;
                deleteManagedUpload($oldAvatar);
            }

            $upd = $pdo->prepare("UPDATE users SET avatar = ? WHERE id = ?");
            $upd->execute([$avatarPath, $userId]);
            $success = "Avatar updated.";
        }
    } elseif ($action === 'update_banner') {
        $activeTab = 'profile';
        $removeBanner = isset($_POST['remove_banner']);
        $uploadedBanner = handleImageUpload('banner', 'banners', 4 * 1024 * 1024, $errors);

        if (!empty($errors)) {
            $openPanel = 'row-banner';
        } else {
            $oldBanner = $user['banner'] ?? null;
            $bannerPath = $oldBanner;

            if ($removeBanner) {
                $bannerPath = null;
                deleteManagedUpload($oldBanner);
            } elseif ($uploadedBanner !== null) {
                $bannerPath = $uploadedBanner;
                deleteManagedUpload($oldBanner);
            }

            $upd = $pdo->prepare("UPDATE users SET banner = ? WHERE id = ?");
            $upd->execute([$bannerPath, $userId]);
            $success = "Banner updated.";
        }
    }

    // Refresh user data after save
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
}

require_once 'includes/header.php';
?>

<div class="card settings-page">
    <h1 class="settings-title">Settings</h1>

    <div class="settings-tabs">
        <a href="settings.php?tab=account" class="settings-tab <?= $activeTab === 'account' ? 'active' : '' ?>">Account</a>
        <a href="settings.php?tab=profile" class="settings-tab <?= $activeTab === 'profile' ? 'active' : '' ?>">Profile</a>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="error">
            <?php foreach ($errors as $err): ?>
                <div><?= htmlspecialchars($err) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="settings-success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <?php if ($activeTab === 'account'): ?>
        <div class="settings-section">
            <h2 class="settings-section-heading">General</h2>

            <!-- Email Address -->
            <div class="settings-row <?= $openPanel === 'row-email' ? 'open' : '' ?>" id="row-email">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-email')">
                    <span class="settings-row-label">Email address</span>
                    <span class="settings-row-right">
                        <span><?= htmlspecialchars($user['email'] ?: 'Not set') ?></span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=account">
                        <input type="hidden" name="action" value="update_email">
                        <label for="email">Email address</label>
                        <input type="email" id="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required>
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-email')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Password -->
            <div class="settings-row <?= $openPanel === 'row-password' ? 'open' : '' ?>" id="row-password">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-password')">
                    <span class="settings-row-label">Password</span>
                    <span class="settings-row-right">
                        <span>Change password</span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=account">
                        <input type="hidden" name="action" value="update_password">
                        <label for="current_password">Current password</label>
                        <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>

                        <label for="new_password">New password</label>
                        <input type="password" id="new_password" name="new_password" autocomplete="new-password" required>

                        <label for="confirm_password">Confirm new password</label>
                        <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>

                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Update Password</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-password')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Gender -->
            <div class="settings-row <?= $openPanel === 'row-gender' ? 'open' : '' ?>" id="row-gender">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-gender')">
                    <span class="settings-row-label">Gender</span>
                    <span class="settings-row-right">
                        <span><?= htmlspecialchars($user['gender'] ?: 'Prefer not to say') ?></span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=account">
                        <input type="hidden" name="action" value="update_gender">
                        <label for="gender">Gender</label>
                        <select id="gender" name="gender">
                            <option value="">Prefer not to say</option>
                            <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                                <option value="<?= $g ?>" <?= (($user['gender'] ?? '') === $g) ? 'selected' : '' ?>><?= $g ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-gender')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Date of Birth -->
            <div class="settings-row <?= $openPanel === 'row-dob' ? 'open' : '' ?>" id="row-dob">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-dob')">
                    <span class="settings-row-label">Date of birth</span>
                    <span class="settings-row-right">
                        <span><?= htmlspecialchars($user['dob'] ?: 'Not set') ?></span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=account">
                        <input type="hidden" name="action" value="update_dob">
                        <label for="dob">Date of birth</label>
                        <input type="date" id="dob" name="dob" value="<?= htmlspecialchars($user['dob'] ?? '') ?>">
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-dob')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="settings-section">
            <h2 class="settings-section-heading">Public Profile</h2>

            <!-- Display Name -->
            <div class="settings-row <?= $openPanel === 'row-display-name' ? 'open' : '' ?>" id="row-display-name">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-display-name')">
                    <span class="settings-row-label">Display name</span>
                    <span class="settings-row-right">
                        <span><?= htmlspecialchars($user['display_name'] ?: $user['username']) ?></span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=profile">
                        <input type="hidden" name="action" value="update_display_name">
                        <label for="display_name">Display name</label>
                        <input type="text" id="display_name" name="display_name" maxlength="100"
                               value="<?= htmlspecialchars($user['display_name'] ?? '') ?>"
                               placeholder="<?= htmlspecialchars($user['username']) ?>">
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-display-name')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Bio -->
            <div class="settings-row <?= $openPanel === 'row-bio' ? 'open' : '' ?>" id="row-bio">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-bio')">
                    <span class="settings-row-label">About (bio)</span>
                    <span class="settings-row-right">
                        <span><?= htmlspecialchars(!empty($user['bio']) ? mb_strimwidth($user['bio'], 0, 36, '...') : 'Add a bio') ?></span>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=profile">
                        <input type="hidden" name="action" value="update_bio">
                        <label for="bio">About (bio)</label>
                        <textarea id="bio" name="bio" rows="4" maxlength="500" placeholder="Write a short bio about yourself..."><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-bio')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="settings-section">
            <h2 class="settings-section-heading">Images</h2>

            <!-- Avatar -->
            <div class="settings-row <?= $openPanel === 'row-avatar' ? 'open' : '' ?>" id="row-avatar">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-avatar')">
                    <span class="settings-row-label">Avatar</span>
                    <span class="settings-row-right">
                        <?php if (!empty($user['avatar'])): ?>
                            <img src="<?= htmlspecialchars($user['avatar']) ?>" alt="Avatar" class="settings-mini-avatar">
                        <?php else: ?>
                            <span>Default</span>
                        <?php endif; ?>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=profile" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="update_avatar">
                        <?php if (!empty($user['avatar'])): ?>
                            <div>
                                <img src="<?= htmlspecialchars($user['avatar']) ?>" alt="Current Avatar" class="preview-avatar">
                            </div>
                            <label class="inline-check">
                                <input type="checkbox" name="remove_avatar" value="1"> Remove current avatar
                            </label>
                        <?php endif; ?>
                        <label for="avatar">Upload avatar (JPG, PNG, GIF, WEBP &bull; max 2 MB)</label>
                        <input type="file" id="avatar" name="avatar" accept="image/jpeg,image/png,image/gif,image/webp">
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save Avatar</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-avatar')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Banner -->
            <div class="settings-row <?= $openPanel === 'row-banner' ? 'open' : '' ?>" id="row-banner">
                <button type="button" class="settings-row-trigger" onclick="toggleSettingsRow('row-banner')">
                    <span class="settings-row-label">Banner</span>
                    <span class="settings-row-right">
                        <?php if (!empty($user['banner'])): ?>
                            <img src="<?= htmlspecialchars($user['banner']) ?>" alt="Banner" class="settings-mini-banner">
                        <?php else: ?>
                            <span>Default</span>
                        <?php endif; ?>
                        <span class="settings-row-chevron">&rsaquo;</span>
                    </span>
                </button>
                <div class="settings-row-panel">
                    <form method="POST" action="settings.php?tab=profile" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="update_banner">
                        <?php if (!empty($user['banner'])): ?>
                            <div>
                                <img src="<?= htmlspecialchars($user['banner']) ?>" alt="Current Banner" class="preview-banner">
                            </div>
                            <label class="inline-check">
                                <input type="checkbox" name="remove_banner" value="1"> Remove current banner
                            </label>
                        <?php endif; ?>
                        <label for="banner">Upload banner (JPG, PNG, GIF, WEBP &bull; max 4 MB)</label>
                        <input type="file" id="banner" name="banner" accept="image/jpeg,image/png,image/gif,image/webp">
                        <div class="settings-inline-actions">
                            <button type="submit" class="btn-primary">Save Banner</button>
                            <button type="button" class="btn-secondary-ghost" onclick="toggleSettingsRow('row-banner')">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
    function toggleSettingsRow(rowId) {
        const row = document.getElementById(rowId);
        if (row) {
            row.classList.toggle('open');
        }
    }
</script>

<?php require_once 'includes/footer.php'; ?>