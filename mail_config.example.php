<?php
// Copy this file to mail_config.php and fill it in.
// mail_config.php is listed in .gitignore so your Gmail password never goes to GitHub.
return [
    'dry_run'   => true,                    // true = do NOT send; write each email to mail_log.txt instead (safe for demos)
    'host'      => 'smtp.gmail.com',
    'port'      => 587,
    'username'  => 'yourlibrary@gmail.com', // the Gmail account that sends the reminders
    'password'  => 'xxxx xxxx xxxx xxxx',   // a Gmail App Password (not your normal password)
    'from_name' => 'Library System',
];
