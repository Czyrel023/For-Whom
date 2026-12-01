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
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $email === '' || $password === '') {
        $error = "Please fill in all fields.";
    } elseif (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
        $error = "Username must be 3–30 characters and contain only letters, numbers, or underscores.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif (strlen($password) < 8) {
        $error = "Password must be at least 8 characters long.";
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
        $stmt->execute([$username, $email]);

        if ($stmt->fetch()) {
            $error = "Username or email is already taken.";
        } else {
            try {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $insertStmt = $pdo->prepare("INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, 'user')");
                $insertStmt->execute([$username, $email, $hashedPassword]);

                header("Location: login.php?registered=1");
                exit;
            } catch (PDOException $e) {
                $error = "Username or email is already taken.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - For-Whom</title>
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
            <h2 style="margin-bottom: 1.5rem;">Create an Account</h2>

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

                <label for="email">Email</label>
                <input type="email"
                       name="email"
                       id="email"
                       value="<?= htmlspecialchars($email) ?>"
                       autocomplete="email"
                       required>

                <label for="password">Password</label>
                <input type="password"
                       name="password"
                       id="password"
                       autocomplete="new-password"
                       required>

                <button type="submit" class="btn-primary" style="width: 100%; justify-content: center; margin-top: 0.5rem;">
                    Register
                </button>
            </form>

            <p class="feed-empty-text" style="margin-top: 1rem; text-align: center; font-size: 0.9rem;">
                Already have an account? <a href="login.php" style="text-decoration: none; font-weight: 600;">Login here</a>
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