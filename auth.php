<?php
// Login sessions. Included by api.php before anything is sent to the browser.
session_name('library_session');
session_set_cookie_params([
    'lifetime' => 0,                                                    // ends when the browser closes
    'path'     => (rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') ?: '/'),
    'httponly' => true,                                                 // JavaScript cannot read the cookie
    'samesite' => 'Lax',                                                // other sites cannot make the browser send it
]);
session_start();

/** The logged-in user, read fresh from the database on every request (so deleted accounts are logged out). */
function loadUser(PDO $pdo): ?array {
    if (empty($_SESSION['uid'])) return null;
    try {
        $q = $pdo->prepare('SELECT id, username, full_name, role FROM users WHERE id = ?');
        $q->execute([(int)$_SESSION['uid']]);
        $u = $q->fetch();
    } catch (Throwable $e) { return null; }
    if (!$u) { $_SESSION = []; return null; }
    $u['id'] = (string)$u['id'];
    return $u;
}

function validPassword(string $p): bool {
    return strlen($p) >= 8 && strlen($p) <= 72;    // 72 = longest password bcrypt can use
}
