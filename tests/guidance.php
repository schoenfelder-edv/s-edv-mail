<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Guidance;

require __DIR__ . '/bootstrap.php';

// Every explanation once, and the cases in which two of them could be mistaken for each other.
$smtp = ['mailer' => 'smtp'];
$service = ['mailer' => 'resend'];
$cases = [
    // Failures of the plugin itself
    ['configuration', [], 'setup', 'The setup is not complete'],
    ['copy', [], '', 'This website is or may be a test copy'],
    ['blocked', [], '', 'The recipient is blocked'],
    ['queue_error', [], '', 'The queue could not store or read the email'],
    ['queue_full', [], '', 'Too many emails from one plugin wait in the queue'],
    ['queue_limit', [], '', 'The email was too large to wait for the send limit'],
    ['queue_uncertain', [], '', 'It is unclear whether the email was sent'],
    ['queue_expired', [], '', 'The email waited too long and was not sent'],
    // Account at a mail service
    ['limit', $service, 'message', 'The send limit of the mail service is reached'],
    ['account', $service, 'signin', 'The account at the mail service may not send yet'],
    // Sign-in
    ['authentication', $service, 'signin', 'The mail service did not accept the API key'],
    ['authentication', ['oauth' => true, 'code' => 535, 'detail' => '5.7.139 SmtpClientAuthentication is disabled'] + $smtp, 'signin', 'Microsoft 365 does not allow sending through SMTP for this mailbox'],
    ['authentication', ['code' => 535, 'detail' => '5.7.139 Authentication unsuccessful'] + $smtp, 'signin', 'Microsoft 365 refused the sign-in with a password'],
    ['authentication', ['oauth' => true, 'code' => 535] + $smtp, 'signin', 'The mail server did not accept the connected account'],
    ['authentication', ['oauth' => true] + $smtp, 'signin', 'The connected account did not grant access'],
    ['authentication', ['host' => 'smtp.gmail.com', 'code' => 535] + $smtp, 'signin', 'The mail provider expects an app password'],
    ['authentication', ['host' => 'smtp.example.test', 'message' => 'Application-specific password required'] + $smtp, 'signin', 'The mail provider expects an app password'],
    ['authentication', ['host' => 'smtp.example.test', 'code' => 535] + $smtp, 'signin', 'The mail server did not accept user name or password'],
    // Connection
    ['connection', $service, 'connect', 'The web server could not reach the mail service'],
    ['connection', ['reason' => 'private'] + $smtp, 'name', 'The mail server is not on the internet'],
    ['connection', ['reason' => 'not_public'] + $smtp, 'name', 'The mail server was not found'],
    ['connection', ['code' => 554] + $smtp, 'connect', 'The mail server refused the connection'],
    ['connection', ['code' => 454, 'detail' => 'STARTTLS not available'] + $smtp, 'secure', 'The secure connection could not be set up'],
    ['connection', ['reason' => 'name'] + $smtp, 'name', 'The mail server was not found'],
    ['connection', ['detail' => 'getaddrinfo failed: Name or service not known'] + $smtp, 'name', 'The mail server was not found'],
    ['connection', ['detail' => 'Peer certificate did not match'] + $smtp, 'secure', 'The secure connection could not be set up'],
    ['connection', $smtp, 'connect', 'The web server could not reach the mail server'],
    // Sender
    ['sender', $service, 'sender', 'The mail service does not accept the sender address'],
    ['sender', ['code' => 550] + $smtp, 'sender', 'The mail server rejected the sender address'],
    ['sender', ['code' => 451] + $smtp, 'sender', 'The mail server is busy at the moment'],
    ['sender', ['code' => 450, 'extended' => '4.1.8'] + $smtp, 'sender', 'The mail server rejected the sender address'],
    ['message', ['code' => 554, 'detail' => '5.2.252 SendAsDenied'] + $smtp, 'sender', 'The mail server rejected the sender address'],
    // Recipient
    ['recipient', ['code' => 550] + $smtp, 'recipient', 'A recipient address was rejected'],
    ['recipient', ['code' => 554, 'detail' => 'Relay access denied'] + $smtp, 'recipient', 'The mail server refuses to pass the email on'],
    ['recipient', ['code' => 450] + $smtp, 'recipient', 'The mail server is busy at the moment'],
    ['recipient', ['code' => 450] + $service, 'recipient', 'A recipient address was rejected'],
    // Content
    ['message', ['uncertain' => true, 'code' => 451] + $smtp, 'message', 'It is unclear whether the email was sent'],
    ['message', ['extended' => '4.3.2'] + $smtp, 'message', 'The mail server is busy at the moment'],
    ['message', ['code' => 552] + $smtp, 'message', 'The email is too large'],
    ['message', ['status' => 413] + $service, 'message', 'The email is too large'],
    ['message', ['code' => 554, 'detail' => 'Rejected as spam'] + $smtp, 'message', 'The content of the email was rejected'],
    ['message', ['code' => 554] + $smtp, 'message', 'The email itself was not accepted'],
    // Everything else
    ['mail_error', ['reason' => 'no_to'] + $service, '', 'The email has no main recipient'],
    ['mail_error', ['reason' => 'unreadable'] + $smtp, '', 'An attachment could not be read'],
    ['mail_error', ['code' => 421] + $smtp, 'message', 'The mail server is busy at the moment'],
    ['mail_error', ['mailer' => 'webserver'], 'connect', 'The web server could not send the email itself'],
    ['mail_error', ['uncertain' => true, 'status' => 502] + $service, 'message', 'It is unclear whether the email was sent'],
    ['mail_error', $smtp, '', 'The email could not be sent'],
    ['not a category', [], '', 'The email could not be sent'],
];
foreach ($cases as [$failure, $problem, $stage, $title]) {
    $help = Guidance::explain($failure, $problem);
    check("$failure " . wp_json_encode($problem), $help['stage'] === $stage && $help['title'] === $title && $help['text'] !== ''
        && $help['steps'] !== [] && !in_array('', $help['steps'], true), $help);
}

$unreached = Guidance::explain('connection', ['mailer' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587]);
check('a failed connection names server and port', str_contains($unreached['text'], 'smtp.example.test on port 587'), $unreached);

$refused = Guidance::explain('recipient', ['mailer' => 'smtp', 'code' => 550]);
$partial = Guidance::explain('recipient', ['mailer' => 'smtp', 'code' => 550, 'partial' => true]);
check('an email that reached its other recipients gets one more piece of advice', array_slice($partial['steps'], 1) === $refused['steps'], $partial['steps']);

check('the steps before the failure worked, those after it were not reached',
    array_column(Guidance::trail('smtp', 'signin'), 'state') === ['done', 'done', 'done', 'failed', 'open', 'open', 'open'], Guidance::trail('smtp', 'signin'));
check('a step the sending method does not have shows no steps', Guidance::trail('webserver', 'signin') === []);

finish();
