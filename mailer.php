<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require __DIR__ . '/phpmailer/Exception.php';
require __DIR__ . '/phpmailer/PHPMailer.php';
require __DIR__ . '/phpmailer/SMTP.php';

/**
 * Emails the borrower of one overdue loan. Returns ['ok' => bool, 'msg' => string].
 * Skips loans that are not overdue, have no email on file, or were already reminded today.
 */
function sendOverdueReminder(PDO $pdo, int $loanId): array {
    $cfg = require __DIR__ . '/mail_config.php';

    $q = $pdo->prepare(
        'SELECT l.due, l.last_reminded, b.name, b.email, k.title,
                DATEDIFF(CURDATE(), l.due) AS days,
                CEIL(DATEDIFF(CURDATE(), l.due) / 7) * ' . PENALTY_PER_WEEK . ' AS fee
         FROM loans l
         JOIN borrowers b ON b.id = l.borrower_id
         JOIN books k ON k.id = l.book_id
         WHERE l.id = ? AND l.returned IS NULL AND l.due < CURDATE()'
    );
    $q->execute([$loanId]);
    $r = $q->fetch();

    if (!$r)                                   return ['ok' => false, 'msg' => 'That loan is not overdue.'];
    if (!$r['email'])                          return ['ok' => false, 'msg' => 'No email address on file for ' . $r['name'] . '.'];
    if ($r['last_reminded'] === date('Y-m-d')) return ['ok' => false, 'msg' => $r['name'] . ' was already reminded today.'];

    $subject = 'Overdue library book: ' . $r['title'];
    $body = "Hello {$r['name']},\n\n"
          . "This is a reminder from the library that \"{$r['title']}\" was due on {$r['due']} and has not been returned yet.\n\n"
          . "Days overdue: {$r['days']}\n"
          . "Penalty so far: \u{20B1}{$r['fee']} (\u{20B1}" . PENALTY_PER_WEEK . " for every week late, and it grows each week until the book is returned).\n\n"
          . "Please return the book as soon as possible.\n\nThank you,\n" . $cfg['from_name'];

    if (!empty($cfg['dry_run'])) {
        file_put_contents(__DIR__ . '/mail_log.txt',
            '[' . date('Y-m-d H:i') . "] To: {$r['email']}\nSubject: $subject\n\n$body\n\n----------\n\n", FILE_APPEND);
        $msg = 'Test mode: reminder for ' . $r['name'] . ' saved to mail_log.txt (not sent).';
    } else {
        $m = new PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host       = $cfg['host'];
            $m->SMTPAuth   = true;
            $m->Username   = $cfg['username'];
            $m->Password   = $cfg['password'];
            $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $m->Port       = $cfg['port'];
            $m->CharSet    = 'UTF-8';
            $m->setFrom($cfg['username'], $cfg['from_name']);
            $m->addAddress($r['email'], $r['name']);
            $m->Subject = $subject;
            $m->Body    = $body;
            $m->send();
        } catch (Exception $e) {
            return ['ok' => false, 'msg' => 'Could not send the email: ' . $m->ErrorInfo];
        }
        $msg = 'Reminder emailed to ' . $r['name'] . '.';
    }

    $pdo->prepare('UPDATE loans SET last_reminded = CURDATE() WHERE id = ?')->execute([$loanId]);
    return ['ok' => true, 'msg' => $msg];
}
