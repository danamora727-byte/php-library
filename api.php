<?php
// JSON API used by script.js:  api.php?action=...
header('Content-Type: application/json; charset=utf-8');

const COURSES = ['BSIT', 'BSAIS', 'BS-PSYCH', 'BSBA', 'EDUC'];
const PENALTY_PER_WEEK = 5;   // pesos for every week (started) after the due date
const LOAN_DAYS = 14;

function out(array $data, int $code = 200): never { http_response_code($code); echo json_encode($data); exit; }
function fail(string $msg, int $code = 422): never { out(['error' => $msg], $code); }

try {
    require __DIR__ . '/db.php';
} catch (Throwable $e) {
    fail('Cannot connect to the database: ' . $e->getMessage(), 500);   // shows the real reason while you set things up
}

$action = $_GET['action'] ?? '';
$in     = json_decode(file_get_contents('php://input'), true) ?? [];
$str    = fn(string $k): string => trim((string)($in[$k] ?? ''));

require __DIR__ . '/auth.php';   // starts the login session
$me = loadUser($pdo);            // null when nobody is logged in
function needLogin(): void { global $me; if (!$me) fail('Please log in.', 401); }
function needSuper(): void { global $me; needLogin(); if ($me['role'] !== 'superadmin') fail('Only the super admin can do that.', 403); }

// work even when the mbstring extension is not enabled
function len(string $s): int   { return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s); }
function lower(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }
function validDate(string $d): bool {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}
function available(PDO $pdo, int $bookId): int {
    $q = $pdo->prepare('SELECT b.copies - COUNT(l.id) FROM books b
                        LEFT JOIN loans l ON l.book_id = b.id AND l.returned IS NULL
                        WHERE b.id = ? GROUP BY b.id');
    $q->execute([$bookId]);
    return (int)$q->fetchColumn();
}
function hasActiveLoan(PDO $pdo, string $col, int $id): bool {
    $q = $pdo->prepare("SELECT 1 FROM loans WHERE $col = ? AND returned IS NULL LIMIT 1");   // $col is fixed below, never user input
    $q->execute([$id]);
    return (bool)$q->fetchColumn();
}

try {
    if ($action === 'all') {
        needLogin();
        $books = $pdo->query('SELECT CAST(id AS CHAR) AS id, title, author, copies FROM books ORDER BY id')->fetchAll();
        $people = $pdo->query('SELECT CAST(id AS CHAR) AS id, name, student_id AS sid, course, COALESCE(email, \'\') AS email FROM borrowers ORDER BY id')->fetchAll();
        // days late stop counting once the book is returned; fee = started weeks x rate
        $loans = $pdo->query(
            'SELECT CAST(id AS CHAR) AS id, CAST(borrower_id AS CHAR) AS pid, CAST(book_id AS CHAR) AS bid,
                    borrowed, due, returned,
                    GREATEST(0, DATEDIFF(COALESCE(returned, CURDATE()), due)) AS days,
                    CEIL(GREATEST(0, DATEDIFF(COALESCE(returned, CURDATE()), due)) / 7) * ' . PENALTY_PER_WEEK . ' AS fee
             FROM loans ORDER BY id'
        )->fetchAll();
        foreach ($books as &$b) { $b['copies'] = (int)$b['copies']; }
        foreach ($loans as &$l) { $l['returned'] = $l['returned'] ?? ''; $l['days'] = (int)$l['days']; $l['fee'] = (int)$l['fee']; }
        $users = $me['role'] === 'superadmin'
            ? $pdo->query('SELECT CAST(id AS CHAR) AS id, username, full_name, role, DATE(created_at) AS created FROM users ORDER BY role, username')->fetchAll()
            : [];
        out(['me' => $me, 'books' => $books, 'people' => $people, 'loans' => $loans, 'users' => $users]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST for this action.', 405);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) fail('Bad request.', 415);   // blocks forged form posts from other sites

    if ($action === 'login') {
        $q = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $q->execute([$str('username')]);
        $row = $q->fetch();
        if (!$row || !password_verify((string)($in['password'] ?? ''), $row['password_hash'])) {
            usleep(700000);                                   // slows down password guessing
            fail('Wrong username or password.', 401);
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$row['id'];
        out(['ok' => true]);
    }
    if ($action === 'logout') { $_SESSION = []; session_destroy(); out(['ok' => true]); }

    needLogin();   // everything below needs a logged-in user

    switch ($action) {
        case 'add_borrower':   // Add Borrower form: finds or creates the borrower and book, then records the loan
            $name = $str('name'); $sid = $str('sid'); $course = $str('course'); $email = $str('email'); $title = $str('title'); $author = $str('author');
            if ($name === '' || $sid === '' || $title === '' || $author === '') fail('Fill in the name, ID number, book title and author.');
            if (!preg_match('/^\d{1,20}$/', $sid)) fail('The ID number can only contain numbers.');
            if ($email === '' || len($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.');
            if (!in_array($course, COURSES, true)) fail('Choose a course or program from the list.');
            if (len($name) > 100 || len($title) > 200 || len($author) > 150) fail('One of the fields is too long.');

            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id, name FROM borrowers WHERE student_id = ? FOR UPDATE');
            $q->execute([$sid]);
            $p = $q->fetch();
            if ($p && lower($p['name']) !== lower($name)) fail('That ID number belongs to ' . $p['name'] . '.');

            $q = $pdo->prepare('SELECT id FROM books WHERE title = ? AND author = ? FOR UPDATE');
            $q->execute([$title, $author]);
            $bookId = $q->fetchColumn();
            if ($bookId && available($pdo, (int)$bookId) < 1) fail('All copies of that book are already lent out.');

            if (!$p) {
                $pdo->prepare('INSERT INTO borrowers (name, student_id, course, email) VALUES (?,?,?,?)')->execute([$name, $sid, $course, $email]);
                $personId = (int)$pdo->lastInsertId();
            } else {
                $personId = (int)$p['id'];
                // fill in the email for borrowers that were added before emails existed
                $pdo->prepare("UPDATE borrowers SET email = ? WHERE id = ? AND (email IS NULL OR email = '')")->execute([$email, $personId]);
            }
            if (!$bookId) {
                $pdo->prepare('INSERT INTO books (title, author, copies) VALUES (?,?,1)')->execute([$title, $author]);
                $bookId = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('INSERT INTO loans (borrower_id, book_id, borrowed, due) VALUES (?,?,CURDATE(),CURDATE() + INTERVAL ' . LOAN_DAYS . ' DAY)')
                ->execute([$personId, $bookId]);
            $pdo->commit();
            out(['ok' => true]);

        case 'add_book':
            $title = $str('title'); $author = $str('author'); $copies = (int)($in['copies'] ?? 1);
            if ($title === '' || $author === '') fail('Enter a title and an author.');
            if (len($title) > 200 || len($author) > 150) fail('The title or author is too long.');
            $copies = max(1, min(99, $copies));
            $pdo->prepare('INSERT INTO books (title, author, copies) VALUES (?,?,?)')->execute([$title, $author, $copies]);
            out(['ok' => true]);

        case 'add_loan':       // New Loan dialog
            $pid = (int)($in['pid'] ?? 0); $bid = (int)($in['bid'] ?? 0);
            $borrowed = $str('borrowed'); $due = $str('due');
            if (!validDate($borrowed) || !validDate($due)) fail('Enter valid dates.');
            if ($due < $borrowed) fail('The due date cannot be before the borrow date.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT 1 FROM borrowers WHERE id = ?'); $q->execute([$pid]);
            if (!$q->fetchColumn()) fail('Choose a borrower.');
            $q = $pdo->prepare('SELECT 1 FROM books WHERE id = ? FOR UPDATE'); $q->execute([$bid]);
            if (!$q->fetchColumn()) fail('Choose a book.');
            if (available($pdo, $bid) < 1) fail('No copies of that book are available.');
            $pdo->prepare('INSERT INTO loans (borrower_id, book_id, borrowed, due) VALUES (?,?,?,?)')->execute([$pid, $bid, $borrowed, $due]);
            $pdo->commit();
            out(['ok' => true]);

        case 'send_reminder':      // "Send reminder" button on one overdue row
            require __DIR__ . '/mailer.php';
            $r = sendOverdueReminder($pdo, (int)($in['id'] ?? 0));
            $r['ok'] ? out(['ok' => true, 'msg' => $r['msg']]) : fail($r['msg']);

        case 'send_all_reminders': // "Email all overdue" button
            require __DIR__ . '/mailer.php';
            $ids = $pdo->query('SELECT id FROM loans WHERE returned IS NULL AND due < CURDATE() AND borrower_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
            $sent = 0; $skipped = 0;
            foreach ($ids as $id) { sendOverdueReminder($pdo, (int)$id)['ok'] ? $sent++ : $skipped++; }
            out(['ok' => true, 'msg' => "Reminders done: $sent sent, $skipped skipped (no email, already reminded today, or failed)."]);

        case 'return_loan':
            $pdo->prepare('UPDATE loans SET returned = CURDATE() WHERE id = ? AND returned IS NULL')->execute([(int)($in['id'] ?? 0)]);
            out(['ok' => true]);

        case 'delete_loan':
            needSuper();
            $pdo->prepare('DELETE FROM loans WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            out(['ok' => true]);

        case 'delete_borrower':
            needSuper();
            $id = (int)($in['id'] ?? 0);
            if (hasActiveLoan($pdo, 'borrower_id', $id)) fail('This borrower still has books out.');
            $pdo->prepare('DELETE FROM borrowers WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        case 'delete_book':
            needSuper();
            $id = (int)($in['id'] ?? 0);
            if (hasActiveLoan($pdo, 'book_id', $id)) fail('Copies of this book are still lent out.');
            $pdo->prepare('DELETE FROM books WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        case 'edit_borrower':   // super admin only
            needSuper();
            $id = (int)($in['id'] ?? 0); $name = $str('name'); $sid = $str('sid'); $course = $str('course'); $email = $str('email');
            if ($name === '' || $sid === '') fail('Fill in the name and ID number.');
            if (len($name) > 100) fail('The name is too long.');
            if (!preg_match('/^\d{1,20}$/', $sid)) fail('The ID number can only contain numbers.');
            if (!in_array($course, COURSES, true)) fail('Choose a course or program from the list.');
            if ($email === '' || len($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.');
            $q = $pdo->prepare('SELECT 1 FROM borrowers WHERE student_id = ? AND id <> ?'); $q->execute([$sid, $id]);
            if ($q->fetchColumn()) fail('That ID number belongs to another borrower.');
            $pdo->prepare('UPDATE borrowers SET name = ?, student_id = ?, course = ?, email = ? WHERE id = ?')->execute([$name, $sid, $course, $email, $id]);
            out(['ok' => true]);

        case 'edit_book':       // super admin only
            needSuper();
            $id = (int)($in['id'] ?? 0); $title = $str('title'); $author = $str('author'); $copies = (int)($in['copies'] ?? 0);
            if ($title === '' || $author === '') fail('Enter a title and an author.');
            if (len($title) > 200 || len($author) > 150) fail('The title or author is too long.');
            if ($copies < 1 || $copies > 99) fail('Copies must be between 1 and 99.');
            $q = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE book_id = ? AND returned IS NULL'); $q->execute([$id]);
            $out = (int)$q->fetchColumn();
            if ($copies < $out) fail("$out copies are still lent out, so the total cannot be lower than $out.");
            $pdo->prepare('UPDATE books SET title = ?, author = ?, copies = ? WHERE id = ?')->execute([$title, $author, $copies, $id]);
            out(['ok' => true]);

        case 'add_user':        // super admin only; new accounts are always librarians
            needSuper();
            $u = $str('username'); $name = $str('full_name'); $pw = (string)($in['password'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_.]{3,40}$/', $u)) fail('Username: 3 to 40 letters, numbers, dots or underscores.');
            if ($name === '' || len($name) > 100) fail('Enter the full name.');
            if (!validPassword($pw)) fail('The password must be 8 to 72 characters.');
            $q = $pdo->prepare('SELECT 1 FROM users WHERE username = ?'); $q->execute([$u]);
            if ($q->fetchColumn()) fail('That username is already taken.');
            $pdo->prepare("INSERT INTO users (username, full_name, password_hash, role) VALUES (?,?,?, 'librarian')")
                ->execute([$u, $name, password_hash($pw, PASSWORD_DEFAULT)]);
            out(['ok' => true]);

        case 'reset_password':  // super admin sets a new password for any account
            needSuper();
            $id = (int)($in['id'] ?? 0); $pw = (string)($in['password'] ?? '');
            if (!validPassword($pw)) fail('The password must be 8 to 72 characters.');
            $q = $pdo->prepare('SELECT 1 FROM users WHERE id = ?'); $q->execute([$id]);
            if (!$q->fetchColumn()) fail('Account not found.');
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
            out(['ok' => true]);

        case 'delete_user':
            needSuper();
            $id = (int)($in['id'] ?? 0);
            $q = $pdo->prepare('SELECT role FROM users WHERE id = ?'); $q->execute([$id]);
            $role = $q->fetchColumn();
            if (!$role) fail('Account not found.');
            if ($role === 'superadmin') fail('The super admin account cannot be deleted.');
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        case 'change_password': // any logged-in user changes their own password
            $cur = (string)($in['current'] ?? ''); $new = (string)($in['new'] ?? '');
            $q = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?'); $q->execute([(int)$me['id']]);
            if (!password_verify($cur, (string)$q->fetchColumn())) { usleep(700000); fail('The current password is wrong.'); }
            if (!validPassword($new)) fail('The new password must be 8 to 72 characters.');
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), (int)$me['id']]);
            out(['ok' => true]);

        default:
            fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fail('Database error. Please try again.', 500);
}
