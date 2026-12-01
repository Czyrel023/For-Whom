<?php
require_once '../includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user_id'])) {
    if (($_SESSION['role'] ?? 'user') === 'admin') {
        header("Location: ../admin/dashboard.php");
    } else {
        header("Location: ../index.php");
    }
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username !== '' && $password !== '') {
        $stmt = $pdo->prepare("SELECT id, username, password, role FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, (string)$user['password'])) {
            session_regenerate_id(true);

            if (password_needs_rehash((string)$user['password'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $rehashStmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $rehashStmt->execute([$newHash, (int)$user['id']]);
            }

            $role = ($user['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['username'] = (string)$user['username'];
            $_SESSION['role'] = $role;

            if ($role === 'admin') {
                header("Location: ../admin/dashboard.php");
            } else {
                header("Location: ../index.php");
            }
            exit;
        }

        $error = "Invalid username or password.";
    } else {
        $error = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - For-Whom</title>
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
<body>

    <nav class="navbar">
        <div class="container navbar-container">
            <a href="../index.php" class="logo">For-Whom</a>

            <div class="nav-links">
                <a href="../create-topic.php" class="btn-primary">+ New Topic</a>
                <a href="login.php" class="nav-link">Login</a>
                <a href="register.php" class="btn-primary">Register</a>
            </div>
        </div>
    </nav>

    <div class="container main-content">
        <div class="card" style="max-width: 450px; margin: 40px auto;">
            <h2 style="margin-bottom: 1.5rem;">Login to Your Account</h2>

            <?php if ($error !== ''): ?>
                <div class="error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST">
                <label for="username">Username</label>
                <input type="text"
                       name="username"
                       id="username"
                       value="<?= htmlspecialchars($username) ?>"
                       autocomplete="username"
                       required>

                <label for="password">Password</label>
                <input type="password"
                       name="password"
                       id="password"
                       autocomplete="current-password"
                       required>

                <button type="submit" class="btn-primary" style="width: 100%; justify-content: center; margin-top: 0.5rem;">
                    Login
                </button>
            </form>

            <p class="feed-empty-text" style="margin-top: 1rem; text-align: center; font-size: 0.9rem;">
                Don't have an account? <a href="register.php" style="text-decoration: none; font-weight: 600;">Register here</a>
            </p>
        </div>
    </div>

    <footer class="footer">
        <div class="container">
            &copy; <?= date('Y') ?> For-Whom. Built with SQL and PHP by BH23500023.
        </div>
    </footer>

</body>
</html>