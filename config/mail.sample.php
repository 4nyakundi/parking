<?php
// Copy to mail.local.php. Enter secrets in that private file, never in chat or source control.
return [
    'from_name' => 'Mombasa Mall Parking Security',
    'transports' => [
        ['host' => 'mail.mombasamall.co.ke', 'port' => 465, 'encryption' => 'ssl', 'username' => 'admin@mombasamall.co.ke', 'password' => '', 'from' => 'admin@mombasamall.co.ke'],
        ['host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'mombasamall01@gmail.com', 'password' => '', 'from' => 'mombasamall01@gmail.com'],
    ],
];
