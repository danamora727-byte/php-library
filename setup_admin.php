<?php
// One-time page: creates the single super admin account. It refuses to run once a super admin exists.
// After using it, delete this file from the server.
try { require __DIR__ . '/db.php'; }
catch (Throwable $e) { die('Cannot connect to the database: ' . htmlspecialchars($e->getMessage())); }

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$error = ''; $done = false; $exists = false;

try {
    $exists = (bool)$pdo->query("SELECT 1 FROM users WHERE role = 'superadmin' LIMIT 1")->fetchColumn();
} catch (Throwable $e) {
    $error = 'The users table is missing. Run upgrade_login.sql (or import schema.sql) in phpMyAdmin first.';
}

if (!$exists && !$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim($_POST['username'] ?? ''); $name = trim($_POST['full_name'] ?? '');
    $pw = (string)($_POST['password'] ?? ''); $pw2 = (string)($_POST['confirm'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_.]{3,40}$/', $user)) $error = 'Username: 3 to 40 letters, numbers, dots or underscores.';
    elseif ($name === '' || strlen($name) > 100)       $error = 'Enter the full name.';
    elseif (strlen($pw) < 8 || strlen($pw) > 72)       $error = 'The password must be 8 to 72 characters.';
    elseif ($pw !== $pw2)                              $error = 'The two passwords do not match.';
    else {
        try {
            $pdo->prepare("INSERT INTO users (username, full_name, password_hash, role) VALUES (?,?,?, 'superadmin')")
                ->execute([$user, $name, password_hash($pw, PASSWORD_DEFAULT)]);
            $done = true;
        } catch (Throwable $e) { $error = 'Could not create the account. Is there already a super admin?'; }
    }
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Set up super admin</title><link rel="stylesheet" href="style.css"></head>
<body><main class="login">
<h1>Set up super admin</h1>
<?php if ($done): ?>
  <p class="sub">The super admin account was created. For safety, <b>delete setup_admin.php</b> from your library-system folder, then <a href="index.html" style="color:var(--accent)">go to the login page</a>.</p>
<?php elseif ($exists): ?>
  <p class="sub">A super admin already exists, so this page is switched off. Delete setup_admin.php, then <a href="index.html" style="color:var(--accent)">go to the login page</a>.</p>
<?php elseif ($error && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
  <p class="sub"><?= $h($error) ?></p>
<?php else: ?>
  <p class="sub">Create the one super admin who controls the whole system.</p>
  <?php if ($error): ?><p class="sub" style="color:var(--danger)"><?= $h($error) ?></p><?php endif; ?>
  <form method="post" class="card form" autocomplete="off">
    <label for="full_name">Full Name</label><input id="full_name" name="full_name" required maxlength="100" value="<?= $h($_POST['full_name'] ?? '') ?>">
    <label for="username">Username</label><input id="username" name="username" required minlength="3" maxlength="40" value="<?= $h($_POST['username'] ?? '') ?>">
    <label for="password">Password <small>(8 characters or more)</small></label><input id="password" name="password" type="password" required minlength="8" maxlength="72">
    <label for="confirm">Confirm password</label><input id="confirm" name="confirm" type="password" required minlength="8" maxlength="72">
    <button class="btn">Create super admin</button>
  </form>
<?php endif; ?>
</main></body></html>
