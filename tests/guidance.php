<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Guidance;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

// Every explanation once with its stage and its place, and the cases in which two of them could be mistaken for each other.
$smtp = ['mailer' => 'smtp'];
$service = ['mailer' => 'resend'];
$cases = [
    // Failures of the plugin itself
    ['configuration', [], 'setup', 'The setup is not complete', 'setup'],
    ['copy', [], '', 'This website is or may be a test copy', ''],
    ['blocked', [], '', 'The recipient is blocked', 'blocked'],
    ['queue_error', [], '', 'The queue could not store or read the email', ''],
    ['queue_full', [], '', 'Too many emails from one plugin or theme wait in the queue', 'limit'],
    ['queue_limit', [], '', 'The email was too large to wait for the send limit', 'limit'],
    ['queue_uncertain', [], '', 'It is unclear whether the email was sent', ''],
    ['queue_expired', [], '', 'The email waited too long and was not sent', 'limit'],
    // Account at a mail service
    ['limit', $service, 'message', 'The send limit of the mail service is reached', 'limit'],
    ['account', $service, 'signin', 'The account at the mail service is not yet allowed to send', ''],
    [
        'sender',
        ['detail' => 'You can only send testing emails to your own email address (owner@example.test).'] + $service,
        'recipient',
        'The mail service only sends to your own address so far',
        'setup',
    ],
    // Sign-in
    ['authentication', $service, 'signin', 'The mail service did not accept the API key', 'setup'],
    [
        'authentication',
        ['oauth' => true, 'code' => 535, 'detail' => '5.7.139 SmtpClientAuthentication is disabled'] + $smtp,
        'signin',
        'Microsoft 365 does not allow sending through SMTP for this mailbox',
        '',
    ],
    [
        'authentication',
        ['code' => 535, 'detail' => '5.7.139 Authentication unsuccessful'] + $smtp,
        'signin',
        'Microsoft 365 refused the sign-in with a password',
        'setup',
    ],
    [
        'authentication',
        ['oauth' => true, 'code' => 535] + $smtp,
        'signin',
        'The mail server did not accept the connected account',
        'setup',
    ],
    ['authentication', ['oauth' => true] + $smtp, 'signin', 'The connected account did not grant access', 'setup'],
    [
        'authentication',
        ['host' => 'smtp.gmail.com', 'code' => 535] + $smtp,
        'signin',
        'The mail provider expects an app password',
        'setup',
    ],
    [
        'authentication',
        ['host' => 'smtp.example.test', 'message' => 'Application-specific password required'] + $smtp,
        'signin',
        'The mail provider expects an app password',
        'setup',
    ],
    [
        'authentication',
        ['host' => 'smtp.example.test', 'code' => 535] + $smtp,
        'signin',
        'The mail server did not accept user name or password',
        'setup',
    ],
    // Connection
    ['connection', $service, 'connect', 'The web server could not reach the mail service', ''],
    ['connection', ['reason' => 'private'] + $smtp, 'name', 'The mail server is not on the internet', 'setup'],
    ['connection', ['reason' => 'not_public'] + $smtp, 'name', 'The mail server was not found', 'setup'],
    ['connection', ['code' => 554] + $smtp, 'connect', 'The mail server refused the connection', 'setup'],
    ['connection', ['code' => 421] + $smtp, 'connect', 'The mail server refused the connection', ''],
    ['connection', ['reason' => 'silent'] + $smtp, '', 'The mail server stopped answering', ''],
    ['connection', ['reason' => 'silent', 'code' => 550] + $smtp, '', 'The mail server stopped answering', ''],
    [
        'connection',
        ['code' => 454, 'detail' => 'STARTTLS not available'] + $smtp,
        'secure',
        'The secure connection could not be set up',
        'setup',
    ],
    ['connection', ['reason' => 'name'] + $smtp, 'name', 'The mail server was not found', 'setup'],
    [
        'connection',
        ['detail' => 'getaddrinfo failed: Name or service not known'] + $smtp,
        'name',
        'The mail server was not found',
        'setup',
    ],
    [
        'connection',
        ['detail' => 'Peer certificate did not match'] + $smtp,
        'secure',
        'The secure connection could not be set up',
        'setup',
    ],
    ['connection', $smtp, 'connect', 'The web server could not reach the mail server', 'setup'],
    // Sender
    ['sender', $service, 'sender', 'The mail service does not accept the sender address', 'setup'],
    ['sender', ['code' => 550] + $smtp, 'sender', 'The mail server rejected the sender address', 'setup'],
    ['sender', ['code' => 451] + $smtp, 'sender', 'The mail server is busy at the moment', 'limit'],
    [
        'sender',
        ['code' => 450, 'extended' => '4.1.8'] + $smtp,
        'sender',
        'The mail server rejected the sender address',
        'setup',
    ],
    [
        'message',
        ['code' => 554, 'detail' => '5.2.252 SendAsDenied'] + $smtp,
        'sender',
        'The mail server rejected the sender address',
        'setup',
    ],
    // Answer 530 to the sender address: the server expects something before it
    [
        'sender',
        ['code' => 530, 'detail' => '5.7.0 Authentication required'] + $smtp,
        'signin',
        'The mail server refuses to pass the email on',
        'setup',
    ],
    [
        'sender',
        ['code' => 530, 'detail' => '5.7.0 Must issue a STARTTLS command first'] + $smtp,
        'secure',
        'The encryption does not fit the port',
        'setup',
    ],
    // Recipient
    ['recipient', ['code' => 550] + $smtp, 'recipient', 'A recipient address was rejected', ''],
    [
        'recipient',
        ['code' => 554, 'detail' => 'Relay access denied'] + $smtp,
        'recipient',
        'The mail server refuses to pass the email on',
        'setup',
    ],
    ['recipient', ['code' => 450] + $smtp, 'recipient', 'The mail server is busy at the moment', 'limit'],
    ['recipient', ['code' => 450] + $service, 'recipient', 'A recipient address was rejected', ''],
    // Content
    [
        'message',
        ['uncertain' => true, 'code' => 451] + $smtp,
        'message',
        'It is unclear whether the email was sent',
        '',
    ],
    ['message', ['extended' => '4.3.2'] + $smtp, 'message', 'The mail server is busy at the moment', 'limit'],
    ['message', ['code' => 552] + $smtp, 'message', 'The email is too large', ''],
    ['message', ['status' => 413] + $service, 'message', 'The email is too large', ''],
    [
        'message',
        ['code' => 554, 'detail' => 'Rejected as spam'] + $smtp,
        'message',
        'The content of the email was rejected',
        'dns',
    ],
    ['message', ['code' => 554] + $smtp, 'message', 'The email itself was not accepted', ''],
    // Everything else
    ['mail_error', ['reason' => 'no_to'] + $service, '', 'The email has no main recipient', ''],
    ['mail_error', ['reason' => 'unreadable'] + $smtp, '', 'An attachment could not be read', ''],
    [
        'message',
        ['reason' => 'structure'] + $service,
        '',
        'A mail service cannot take over this email completely',
        'connections',
    ],
    ['mail_error', ['code' => 421] + $smtp, 'message', 'The mail server is busy at the moment', 'limit'],
    ['mail_error', ['mailer' => 'webserver'], 'connect', 'The web server could not send the email itself', 'setup'],
    [
        'mail_error',
        ['uncertain' => true, 'status' => 502] + $service,
        'message',
        'It is unclear whether the email was sent',
        '',
    ],
    ['mail_error', $smtp, '', 'The email could not be sent', ''],
    ['not a category', [], '', 'The email could not be sent', ''],
];
foreach ($cases as [$failure, $problem, $stage, $title, $place]) {
    $help = Guidance::explain($failure, $problem);
    check(
        "$failure " . wp_json_encode($problem),
        $help['stage'] === $stage &&
            $help['title'] === $title &&
            $help['place'] === $place &&
            $help['text'] !== '' &&
            $help['steps'] !== [] &&
            !in_array('', $help['steps'], true),
        $help,
    );
}

$unreached = Guidance::explain('connection', ['mailer' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587]);
check(
    'a failed connection names server and port',
    str_contains($unreached['text'], 'smtp.example.test on port 587'),
    $unreached,
);

$refused = Guidance::explain('recipient', ['mailer' => 'smtp', 'code' => 550]);
$partial = Guidance::explain('recipient', ['mailer' => 'smtp', 'code' => 550, 'partial' => true]);
check(
    'an email that reached its other recipients gets one more piece of advice',
    array_slice($partial['steps'], 1) === $refused['steps'],
    $partial['steps'],
);

$signin = Guidance::explain('recipient', ['mailer' => 'smtp', 'code' => 530, 'partial' => true]);
check(
    'also when the server asks for a sign-in only for some of the recipients',
    $signin['stage'] === 'signin' && $signin['steps'][0] === $partial['steps'][0] && count($signin['steps']) === 2,
    $signin,
);

$problem = ['mailer' => 'smtp', 'code' => 553, 'connection' => Connections::PRIMARY];
$second = ['connection' => 'second'] + $problem;
$before = [Guidance::explain('sender', $problem), Guidance::explain('sender', $second)];
Settings::update(['bounce_to' => 'bounces@example.test']);
$after = [Guidance::explain('sender', $problem), Guidance::explain('sender', $second)];
Settings::update(['bounce_to' => '']);
check(
    'after a refused sender of the main connection the address for undeliverable emails is named first',
    str_contains($after[0]['steps'][0], '“Address for undeliverable emails”') &&
        array_slice($after[0]['steps'], 1) === $before[0]['steps'] &&
        $after[1] === $before[1],
    $after,
);

$problem = ['mailer' => 'smtp', 'code' => 535, 'connection' => Connections::PRIMARY];
$main = Guidance::explain('authentication', $problem);
$second = Guidance::explain('authentication', Guidance::compact(['connection' => 'second'] + $problem));
check(
    'the access data of an additional connection are changed in the Connections tab',
    $main['place'] === 'setup' &&
        $second['place'] === 'connections' &&
        array_slice($second['steps'], 1) === $main['steps'] &&
        str_contains($second['steps'][0], '“Connections” tab'),
    $second,
);
$problem = ['mailer' => 'smtp', 'code' => 550];
check(
    'that does not matter where the access data are not the reason',
    Guidance::explain('recipient', ['connection' => 'second'] + $problem) === Guidance::explain('recipient', $problem),
);
check(
    'a failure the backup connection has made up for keeps its place',
    Guidance::replaced(['failure' => 'authentication', 'mailer' => 'smtp'])['place'] === 'setup',
);

check(
    'the steps before the failure worked, those after it were not reached',
    array_column(Guidance::trail('smtp', 'signin'), 'state') === [
        'done',
        'done',
        'done',
        'failed',
        'open',
        'open',
        'open',
    ],
    Guidance::trail('smtp', 'signin'),
);
check(
    'a step the connection does without is marked as not used',
    array_column(Guidance::trail('smtp', '', ['secure', 'signin']), 'state') === [
        'done',
        'done',
        'off',
        'off',
        'done',
        'done',
        'done',
    ],
    Guidance::trail('smtp', '', ['secure', 'signin']),
);
check('a step the sending method does not have shows no steps', Guidance::trail('webserver', 'signin') === []);
$stages = Guidance::stages([
    'trail' => [
        ['label' => 'Connect', 'state' => 'done'],
        ['label' => 'Sign in', 'state' => 'failed'],
        ['label' => 'Send', 'state' => 'unknown'],
        ['label' => 'Encrypt', 'state' => 'off'],
        [],
    ],
]);
check(
    'every step is shown with its state in words, an unknown one as not reached',
    array_column($stages, 'text', 'label') === [
        'Connect' => 'worked',
        'Sign in' => 'failed',
        'Send' => 'not reached',
        'Encrypt' => 'not used',
        '' => 'not reached',
    ] &&
        array_column($stages, 'state') === ['done', 'failed', 'open', 'off', 'open'] &&
        Guidance::stages([]) === [],
    $stages,
);

// The technical answer in one line
$long = str_repeat('Refused by the server ', 10);
foreach (
    [
        'Not sent · 550 No such user' => ['message' => 'Not sent', 'detail' => '550 No such user'],
        'Not accepted: Refused · HTTP 422' => [
            'message' => 'Not accepted: Refused',
            'detail' => 'Refused',
            'status' => 422,
        ],
        '550 No such user' => ['detail' => '550 No such user', 'status' => 0],
        substr($long, 0, 100) => ['message' => substr($long, 0, 100), 'detail' => $long],
        '' => [],
    ] as $line => $problem
) {
    check(
        'technical answer: ' . ($line !== '' ? $line : 'none'),
        Guidance::technical($problem) === (string) $line,
        Guidance::technical($problem),
    );
}

finish();
