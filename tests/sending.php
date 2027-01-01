<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Guidance;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Mailer;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\TestMail;
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

const GREETING = '220 mail.example.test';
const HELLO = "250-mail.example.test\r\n250 AUTH LOGIN PLAIN";
const SIGNED_IN = [GREETING, HELLO, '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 2.7.0 Welcome'];

/**
 * Starts a mail server on this computer that gives these answers, and returns its port. After -- follow those for the next
 * connection.
 */
function mail_server(string ...$answers): int
{
    static $running = [];
    $running[] = proc_open([PHP_BINARY, __DIR__ . '/mail-server.php', ...$answers], [1 => ['pipe', 'w']], $pipes);
    return (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1);
}

/**
 * Form values for a mail server on this computer.
 */
function local_server(int $port): array
{
    return ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none'] + server_setup();
}

/**
 * Starts over with a mail server that gives these answers, and with a mail service that accepts everything as backup connection.
 */
function start(string ...$answers): void
{
    reset_plugin();
    Settings::save_setup(local_server(mail_server(...$answers)));
    update_option(Connections::OPTION, [
        'second' => [
            'label' => 'Second',
            'mailer' => 'resend',
            'api_key' => Vault::lock('made-up-key-4711'),
            'from' => '',
        ],
    ]);
    answer(200, ['id' => 'accepted']);
}

/**
 * What the mail service got with the latest request.
 */
function received(): array
{
    return Run::$requests === []
        ? []
        : (array) json_decode(Run::$requests[array_key_last(Run::$requests)]['body'], true);
}

/**
 * Starts over with a mail service that accepts everything and with these settings.
 */
function start_service(array $settings = []): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::update($settings);
    answer(200, ['id' => 'accepted']);
}

global $wpdb;

// The first email of a request, before anything else has loaded the mailer. Has to stay at the beginning.
reset_plugin();
Settings::save_setup(service_setup());
update_option('s_edv_mail_site', ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
$file = get_temp_dir() . 'invoice.txt';
file_put_contents($file, 'Invoice');
$loaded = class_exists(Mailer::class, false);
check(
    'while the question about a test copy is open, an email with a file waits',
    !$loaded && wp_mail('a@example.test', 'Held', 'Text', '', [$file]) && Queue::waiting() === 1,
    [$loaded, Queue::counts()],
);
wp_delete_file($file);

// Blocked recipients in a spelling only WordPress reads
foreach (['a mail service' => service_setup(), 'a mail server' => server_setup()] as $what => $setup) {
    foreach (['', 'office@example.test'] as $copy) {
        reset_plugin();
        Settings::save_setup(['bcc' => $copy] + $setup);
        $wpdb->insert(Blocked::table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'address' => 'gone@example.test',
            'reason' => '',
        ]);
        answer(200, ['id' => 'accepted']);
        $sent = wp_mail('gone@example.test <gone@example.test>', 'Blocked', 'Text');
        check(
            "$what gets no email whose recipients are all blocked, " .
                ($copy === '' ? 'without' : 'with') .
                ' a copy address',
            !$sent &&
                Run::$requests === [] &&
                last_entry()['failure'] === 'blocked' &&
                (int) last_entry()['pending'] === 0,
            last_entry(),
        );
    }
}

start_service(['queue' => true]);
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
$reasons = [];
$listener = static function (\WP_Error $error) use (&$reasons): void {
    $reasons[] = $error->get_error_message();
};
add_action('wp_mail_failed', $listener);
$sent = wp_mail('gone@example.test', 'Blocked', 'Text');
remove_action('wp_mail_failed', $listener);
check(
    'with the queue such an email does not wait first',
    !$sent && Queue::counts() === [] && last_entry()['failure'] === 'blocked',
    [Queue::counts(), last_entry()],
);
check(
    'the plugin that sent it learns the reason',
    count($reasons) === 1 && str_starts_with($reasons[0], 'The recipient is blocked, because'),
    $reasons,
);

// The sender another plugin sets after the filters of wp_mail()
$foreign = static function ($mailer): void {
    $mailer->setFrom('foreign@example.org', 'Foreign');
};
add_action('phpmailer_init', $foreign);
reset_plugin();
Settings::save_setup(['force_from_name' => 1] + service_setup());
answer(200, ['id' => 'accepted']);
wp_mail('a@example.test', 'Sender', 'Text');
check(
    'the sender for every email also replaces one that is set late',
    str_contains(received()['from'], 'sender@example.test') && !str_contains(received()['from'], 'oreign'),
    received(),
);
Settings::save_setup(['force_from' => 0] + service_setup());
wp_mail('a@example.test', 'Sender', 'Text');
check(
    'without this choice the sender of the other plugin stays',
    str_contains(received()['from'], 'foreign@example.org') && str_contains(received()['from'], 'Foreign'),
    received(),
);
remove_action('phpmailer_init', $foreign);

// An email that WordPress refuses before the mailer is prepared
reset_plugin();
Settings::save_setup(['force_from' => 0] + service_setup());
Settings::update(['keep_failed' => true]);
$sent = wp_mail('a@example.test', 'Invalid sender', '<p>Text</p>', [
    'From: Form <no-address>',
    'Content-Type: text/html',
    'Cc: cc@example.test',
    'Reply-To: visitor@example.test',
    'X-Form: 7',
]);
$kept = (array) Vault::open((string) last_entry()['details']['sealed']);
check(
    'the copy of an email with an invalid sender is complete, except for this sender',
    !$sent &&
        last_entry()['failure'] === 'mail_error' &&
        $kept['headers'] === [
            'Content-Type: text/html; charset=UTF-8',
            'Cc: cc@example.test',
            'Reply-To: visitor@example.test',
            'X-Form: 7',
        ],
    $kept,
);

wp_mail(
    'a@example.test',
    'Other spelling',
    'Text',
    "From: Form <no-address>\n  Cc: cc@example.test\n\tBcc : bcc@example.test\nReply-To : visitor@example.test",
);
$kept = (array) Vault::open((string) last_entry()['details']['sealed']);
check(
    'an indented header and one with a space before the colon keep their addresses in the copy',
    $kept['headers'] === [
        'Content-Type: text/plain; charset=UTF-8',
        'Cc: cc@example.test',
        'Bcc: bcc@example.test',
        'Reply-To: visitor@example.test',
    ],
    $kept,
);

// A mail server that stops answering
$steps = [
    'after the greeting' => [GREETING],
    'at the sign-in' => array_slice(SIGNED_IN, 0, 4),
    'at the sender' => SIGNED_IN,
    'at the recipient' => [...SIGNED_IN, '250 2.1.0 Ok'],
];
foreach ($steps as $when => $answers) {
    start(...$answers);
    wp_mail('a@example.test', 'Silence', 'Text');
    $problem = last_entry()['details']['problem'];
    check(
        "silence $when is a broken connection",
        last_entry()['failure'] === 'connection' && $problem['reason'] === 'silent' && !$problem['uncertain'],
        last_entry(),
    );
}
start('');
wp_mail('a@example.test', 'No greeting', 'Text');
check(
    'a server that does not even greet can be the wrong port',
    last_entry()['failure'] === 'connection' && last_entry()['details']['problem']['reason'] === '',
    last_entry(),
);
start(...[...array_slice(SIGNED_IN, 0, 4), '535 5.7.8 Wrong password']);
wp_mail('a@example.test', 'Refused', 'Text');
check(
    'a refused sign-in stays one',
    last_entry()['failure'] === 'authentication' && last_entry()['details']['problem']['code'] === 535,
    last_entry(),
);
$password = server_setup()['password'];
$forms = [$password, base64_encode($password), base64_encode("\0" . server_setup()['username'] . "\0" . $password)];
$repeated = '535 5.7.8 Wrong: ' . implode(' ', $forms);
start(...[...array_slice(SIGNED_IN, 0, 4), $repeated]);
$result = TestMail::send('a@example.test');
check(
    'a server that repeats the password does not bring it into the log or the technical answer',
    str_contains(last_entry()['details']['problem']['detail'], 'Wrong: *** *** ***') &&
        str_contains($result['help']['technical'], 'Wrong: *** *** ***') &&
        str_replace($forms, '', serialize([$result, last_entry()])) === serialize([$result, last_entry()]),
    [$result, last_entry()],
);
start(...[...array_slice(SIGNED_IN, 0, 4), '535 5.7.8 Wrong password', '421 4.4.2 Closing']);
$result = TestMail::send('a@example.test');
check(
    'what goes wrong at the goodbye does not replace the reason',
    last_entry()['failure'] === 'authentication' &&
        last_entry()['details']['problem']['code'] === 535 &&
        str_contains($result['help']['technical'], 'CLIENT -> SERVER: QUIT') &&
        str_contains($result['help']['technical'], '421 4.4.2 Closing'),
    $result,
);

reset_plugin();
Settings::save_setup(service_setup());
answer(200, ['id' => 'accepted']);
TestMail::send('a@example.test');
$test = (array) json_decode(Run::$requests[0]['body'] ?? '', true);
check(
    'the test email has the look of the plugin and a text part, and names the connection',
    ($test['subject'] ?? '') === 'S-EDV Mail test email' &&
        str_contains($test['html'] ?? '', 'Sending works</h1>') &&
        str_contains($test['html'] ?? '', Connections::labels()[Connections::PRIMARY]) &&
        str_contains($test['text'] ?? '', 'Sending works') &&
        !str_contains($test['text'] ?? '', '<') &&
        !str_contains(serialize($test), 'wp-admin'),
    $test,
);
Connections::save(['new' => ['label' => 'Shop & <b>Spare</b>', 'mailer' => 'resend', 'api_key' => 'made-up-key-4712']]);
Run::$requests = [];
TestMail::send('a@example.test', (string) array_key_first((array) get_option(Connections::OPTION)));
$html = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['html'] ?? '');
check(
    'the test of an additional connection names that one, without its markup',
    str_contains($html, 'Spare') && !str_contains($html, '<b>'),
    $html,
);

// When the backup connection takes over
$taken = [...SIGNED_IN, '250 2.1.0 Ok', '250 2.1.5 Ok'];
// So many lines that the server has hung up long before the last one, but small enough for the queue.
$long = str_repeat("A\r\n", 80000);
foreach (
    [
        'the server refuses the sender' => [[...SIGNED_IN, '550 5.7.1 Not allowed'], 'Text', 550],
        'the server refuses the whole message' => [
            [...$taken, '354 Go on', '554 5.7.60 Not allowed to send as this sender'],
            'Text',
            554,
        ],
        'the server refuses the message for now' => [
            [...$taken, '354 Go on', '451 4.3.0 Try again later'],
            'Text',
            451,
        ],
        'the server refuses the command for the text' => [[...$taken, '554 5.5.1 No valid recipients'], 'Text', 554],
        'the connection breaks before the text was handed over completely' => [[...$taken, '354 Go on'], $long, null],
    ] as $when => [$answers, $text, $code]
) {
    start(...$answers);
    Settings::update(['backup' => 'second']);
    $sent = wp_mail('a@example.test', 'Backup', $text);
    $details = last_entry()['details'];
    check(
        "the backup connection takes over when $when",
        $sent &&
            count(Run::$requests) === 1 &&
            $details['fallback'] &&
            $details['connection'] === 'second' &&
            $details['first_problem']['connection'] === Connections::PRIMARY &&
            ($code === null || $details['first_problem']['code'] === $code),
        last_entry(),
    );
}
start(...[...$taken, '354 Go on', '']);
Settings::update(['backup' => 'second']);
$sent = wp_mail('a@example.test', 'Unclear', 'Text');
check(
    'silence after the whole text stays unclear and leads to no second attempt',
    !$sent && Run::$requests === [] && last_entry()['failure'] === 'uncertain',
    last_entry(),
);
start(...[...$taken, '354 Go on', '250 2.0.0 Queued', '221 Bye']);
check(
    'a server that accepts the email needs no backup connection',
    wp_mail('a@example.test', 'Accepted', 'Text') && Run::$requests === [] && last_entry()['failure'] === '',
    last_entry(),
);
check(
    'the mailbox that signed in is noted',
    get_option(Transport::MAILBOX) === 'user@example.test',
    get_option(Transport::MAILBOX),
);

$mailer = $GLOBALS['phpmailer'];
check(
    'afterwards the mailer that all plugins share has no access data any more',
    [$mailer->Mailer, $mailer->Host, $mailer->SMTPAuth, $mailer->Username, $mailer->Password, $mailer->Sender] === [
        'mail',
        'localhost',
        false,
        '',
        '',
        '',
    ],
    [$mailer->Mailer, $mailer->Host],
);
foreach (
    [
        '550 5.1.1 Mailbox unavailable' => false,
        '550 No such user here' => false,
        '550 5.7.1 Relaying denied' => true,
        '550 Blocked' => true,
    ] as $answer => $again
) {
    start(...[...SIGNED_IN, '250 2.1.0 Ok', $answer]);
    Settings::update(['backup' => 'second']);
    $sent = wp_mail('a@example.test', 'Recipient', 'Text');
    check(
        "the recipient is refused with $answer: " .
            ($again ? 'the backup connection tries it' : 'no other connection can deliver it'),
        $sent === $again &&
            count(Run::$requests) === (int) $again &&
            last_entry()['failure'] === ($again ? '' : 'recipient'),
        last_entry(),
    );
}

// Emails of the queue that the server refuses
foreach (
    [
        '451 4.2.1 Mailbox busy' => ['queued' => 1],
        '550 5.2.1 Mailbox disabled' => ['failed' => 1],
        '450 5.7.1 Not allowed' => ['failed' => 1],
    ] as $answer => $counts
) {
    start(...[...SIGNED_IN, '250 2.1.0 Ok', $answer]);
    Settings::update(['queue' => true]);
    wp_mail('a@example.test', 'Recipient', 'Text');
    Queue::run();
    check(
        "after $answer an email " . (isset($counts['queued']) ? 'waits for another attempt' : 'is not repeated'),
        Queue::counts() === $counts,
        [Queue::counts(), last_entry()],
    );
}

// The copy address from the settings when the server refuses the recipient
$accepts = [...$taken, '354 Go on', '250 2.0.0 Queued', '221 Bye'];
$with_copy = static fn(string $refusal): array => [
    ...SIGNED_IN,
    '250 2.1.0 Ok',
    $refusal,
    '250 2.1.5 Ok',
    '354 Go on',
    '250 2.0.0 Queued',
    '221 Bye',
];
foreach (
    ['for good' => '554 5.7.1 Relay access denied', 'for now' => '451 4.7.1 Try again later'] as $when => $refusal
) {
    start(...$with_copy($refusal));
    Settings::update(['bcc' => 'copy@example.test', 'backup' => 'second']);
    $sent = wp_mail('a@example.test', 'Copy', 'Text');
    check(
        "if the only recipient is refused $when, the copy alone does not count as sent and the backup connection takes over",
        $sent &&
            count(Run::$requests) === 1 &&
            received()['to'] === ['a@example.test'] &&
            last_entry()['details']['fallback'],
        last_entry(),
    );
}
start(...$with_copy('451 4.7.1 Try again later'));
Settings::update(['bcc' => 'copy@example.test', 'queue' => true]);
wp_mail('a@example.test', 'Copy', 'Text');
Queue::run();
check('without a backup connection the queue tries it again', Queue::counts() === ['queued' => 1], [
    Queue::counts(),
    last_entry(),
]);
start(...$with_copy('550 5.1.1 User unknown'));
Settings::update(['bcc' => 'copy@example.test', 'backup' => 'second']);
$sent = wp_mail('a@example.test', 'Copy', 'Text');
check(
    'an address that does not exist is not tried through the backup connection',
    !$sent &&
        Run::$requests === [] &&
        last_entry()['failure'] === 'recipient' &&
        Log::correctable((array) Log::entry(newest())),
    last_entry(),
);
start(...$with_copy('554 5.7.1 Relay access denied'));
Settings::update(['backup' => 'second']);
$sent = wp_mail('a@example.test', 'Copy', 'Text', ['Cc: b@example.test']);
check(
    'a second recipient of the email still gets it',
    !$sent &&
        Run::$requests === [] &&
        last_entry()['failure'] === 'recipient' &&
        last_entry()['details']['problem']['partial'],
    last_entry(),
);
start(...$with_copy('550 5.1.1 User unknown'));
Settings::update(['bcc' => 'copy@example.test']);
wp_mail('a@example.test', 'Copy', 'Text');
check(
    'the technical answer keeps the reply of the server and its code',
    str_contains(last_entry()['details']['problem']['message'], 'SMTP code: 550') &&
        !str_contains(last_entry()['details']['problem']['message'], 'SMTP server error: The copy'),
    last_entry()['details']['problem'],
);
// PHPMailer adds a recipient with an umlaut domain later than the others.
start(
    ...[
        ...SIGNED_IN,
        '250 2.1.0 Ok',
        '554 5.7.1 Relay access denied',
        '250 2.1.5 Ok',
        '250 2.1.5 Ok',
        '354 Go on',
        '250 2.0.0 Queued',
        '221 Bye',
    ],
);
Settings::update(['bcc' => 'copy@example.test']);
wp_mail('a@example.test', 'Copy', 'Text', ['Bcc: b@müller.example']);
check(
    'the copy also follows a recipient with an umlaut domain',
    last_entry()['details']['problem']['partial'] && !str_contains(serialize(last_entry()), 'not offered'),
    last_entry(),
);
start(...$with_copy('554 5.7.1 Relay access denied'));
Settings::update(['bcc' => 'copy@example.test', 'backup' => 'second']);
wp_mail([], 'Copy', 'Text', ['Bcc: b@müller.example']);
check(
    'if only such a recipient is refused, the backup connection has its turn',
    last_entry()['details']['connection'] === 'second',
    last_entry(),
);

// An umlaut before the @ needs a capability that many mail servers do not have
reset_plugin();
Settings::save_setup(['force_from' => 0] + local_server(1));
$first = wp_mail('a@example.test', 'Form', 'Text', ['From: Jörg <jörg@müller.example>']);
Settings::save_setup(local_server(mail_server(...$accepts)));
check(
    'an address with an umlaut before the @ does not stop the next email',
    !$first && wp_mail('b@example.test', 'Order', 'Text') && last_entry()['failure'] === '',
    last_entry(),
);

// The same recipient with an umlaut domain and in its technical form
$umlauts = ['info@müller.example', 'info@xn--mller-kva.example'];
foreach (['cc', 'bcc'] as $kind) {
    start_service();
    $sent = wp_mail($umlauts[0], 'Twice', 'Text', ["$kind: $umlauts[1], b@example.test"]);
    check(
        "a direct recipient with an umlaut domain stays one if its technical form is also in $kind",
        !function_exists('idn_to_ascii') ||
            ($sent && received()['to'] === [$umlauts[1]] && received()[$kind] === ['b@example.test']),
        [Run::$requests, last_entry()],
    );
}
foreach (['to' => [$umlauts[0], []], 'cc' => ['a@example.test', ["Cc: $umlauts[0]"]]] as $kind => [$to, $headers]) {
    start_service();
    $sent = wp_mail($to, 'Reply', 'Text', [...$headers, "Reply-To: $umlauts[0]"]);
    check(
        "a recipient with an umlaut domain in $kind also gets the email if it is the reply address as well",
        !function_exists('idn_to_ascii') ||
            ($sent && received()[$kind] === [$umlauts[1]] && received()['reply_to'] === [$umlauts[1]]),
        [Run::$requests, last_entry()],
    );
}
start_service();
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
$sent = wp_mail('gone@example.test', 'Twice', 'Text', ["Cc: $umlauts[0]", "Bcc: $umlauts[1]"]);
check(
    'so does a copy that takes the place of a blocked recipient',
    !function_exists('idn_to_ascii') || ($sent && received()['to'] === [$umlauts[1]] && empty(received()['bcc'])),
    [Run::$requests, last_entry()],
);
foreach ($umlauts as $address) {
    answer(200, ['id' => 'accepted']);
    $sent = wp_mail('gone@example.test', 'Hidden copy', 'Text', ["Bcc: $address"]);
    check(
        "the only hidden copy takes the place of a blocked recipient: $address",
        !function_exists('idn_to_ascii') ||
            ($sent && received()['to'] === [$umlauts[1]] && last_entry()['details']['raised'] === [$umlauts[1]]),
        [Run::$requests, last_entry()],
    );
}
answer(200, ['id' => 'accepted']);
$sent = wp_mail('gone@example.test', 'Hidden copy', 'Text', ['Bcc: in valid@müller.example']);
check('but not if its address is invalid', !$sent && Run::$requests === [], [Run::$requests, last_entry()]);

// WordPress leaves out an address that PHPMailer does not accept
start_service(['bcc' => 'copy@example.test']);
$sent = wp_mail('not an address', 'Order', 'Text');
$entry = last_entry();
check(
    'without a valid recipient the copy address does not get the email either',
    !$sent && $entry['failure'] === 'recipient' && Run::$requests === [],
    $entry,
);
check(
    'and the log says why',
    Guidance::explain('recipient', $entry['details']['problem'])['title'] === 'The email has no valid recipient',
    $entry,
);

// Emails of the queue when the server hangs up
foreach (
    [
        'at the recipient' => [[...SIGNED_IN, '250 2.1.0 Ok'], 'Text'],
        'during the text' => [[...$taken, '354 Go on'], $long],
    ] as $when => [$answers, $text]
) {
    start(...[...$answers, '--', ...$accepts]);
    Settings::update(['queue' => true]);
    wp_mail('first@example.test', 'First', $text);
    wp_mail('second@example.test', 'Second', 'Text');
    Queue::run();
    check(
        "a server that hangs up $when of one email still gets the next one",
        Queue::counts() === ['queued' => 1, 'sent' => 1] &&
            last_entry()['subject'] === 'Second' &&
            last_entry()['failure'] === '',
        [Queue::counts(), last_entry()],
    );
}
start(...[...array_slice(SIGNED_IN, 0, 4), '--', ...$accepts]);
Settings::update(['queue' => true]);
wp_mail('first@example.test', 'First', 'Text');
wp_mail('second@example.test', 'Second', 'Text');
Queue::run();
check(
    'one that hangs up at the sign-in is not asked again in the same run',
    Queue::counts() === ['queued' => 2] && Queue::postponed() === 2,
    Queue::counts(),
);
$wpdb->query($wpdb->prepare('UPDATE %i SET next_try = NULL', Queue::table()));
Queue::run();
check('but in a later one', last_entry()['subject'] === 'First' && last_entry()['failure'] === '', last_entry());

// The test email
$obstacles = array_map(
    [TestMail::class, 'obstacle'],
    ['', 'a@example.test, b@example.test', 'nobody', 'a@example.test'],
);
Settings::update(['enabled' => false]);
$obstacles[] = TestMail::obstacle('a@example.test');
check(
    'what is missing for a test is named',
    array_map(static fn(string $text): string => implode(' ', array_slice(explode(' ', $text), 0, 3)), $obstacles) === [
        'Enter the address',
        'Enter only one',
        'Enter a valid',
        '',
        'Save a complete',
    ],
    $obstacles,
);
foreach (['wp_mail_failed' => '554 5.7.1 Blocked', 'wp_mail_succeeded' => ''] as $moment => $refusal) {
    $refusal !== '' ? start($refusal) : start_service();
    $wanted = TestMail::send('a@example.test');
    $between = static function () use (&$between, $moment): void {
        remove_action($moment, $between);
        wp_mail('other@example.test', 'In between', 'Text');
    };
    add_action($moment, $between);
    $result = TestMail::send('a@example.test');
    check(
        "$moment: an email another plugin sends in between does not change the result of the test",
        $result['sent'] === ($refusal === '') &&
            [$result['message'], $result['result']] === [$wanted['message'], $wanted['result']],
        [$wanted, $result],
    );
}
start('554 5.7.1 Blocked');
$result = TestMail::send('a@example.test');
check(
    'a server that refused the connection leads to no advice about other ports',
    !$result['sent'] &&
        $result['help']['steps'] === Guidance::explain('connection', ['mailer' => 'smtp', 'code' => 554])['steps'],
    $result,
);
Settings::save_setup(local_server(1));
$result = TestMail::send('a@example.test');
check(
    'one that cannot be reached does',
    count($result['help']['steps']) ===
        count(Guidance::explain('connection', ['mailer' => 'smtp'])['steps']) +
            (int) function_exists('stream_socket_client') && $result['help']['place'] === 'setup',
    $result,
);
check(
    'its technical answer names the server and the time',
    preg_match('/^127\.0\.0\.1:1 · \d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC$/m', $result['help']['technical']) === 1,
    $result['help']['technical'],
);
// If the port is taken already, it is open as well.
$open = @stream_socket_server('tcp://127.0.0.1:2525');
$step = TestMail::send('a@example.test')['help']['steps'][0];
check(
    'the advice names a port that is open, if PHP can try one',
    preg_match(
        '~^From this web server, port (465|587|2525) of the mail server is open\. Try port \1 with (SSL/TLS|STARTTLS)\.$~',
        $step,
    ) === (int) function_exists('stream_socket_client'),
    $step,
);
if ($open !== false) {
    fclose($open);
}
answer(401, ['message' => 'API key is invalid']);
$result = TestMail::send('a@example.test', 'second');
check(
    'the test of an additional connection leads to the connections',
    !$result['sent'] &&
        $result['help']['place'] === 'connections' &&
        last_entry()['details']['problem']['connection'] === 'second',
    $result,
);
answer(200, ['id' => 'accepted']);
$result = TestMail::send('a@example.test', 'second');
check('an accepted test names no place', $result['sent'] && $result['help']['place'] === '', $result);
$replace = static function (array $mail): array {
    return ['headers' => 'Content-Type: text/html', 'subject' => 'Changed'] + $mail;
};
add_filter('wp_mail', $replace);
$result = TestMail::send('a@example.test', 'second');
remove_filter('wp_mail', $replace);
check(
    'a plugin that replaces the headers of every email also does so for the test, which stays one',
    $result['sent'] && received()['subject'] === 'Changed' && isset(received()['html']),
    [$result, received()],
);

// Notices of WordPress to and about its users
require_once ABSPATH . 'wp-admin/includes/user.php';
// Left behind when an earlier run was interrupted.
wp_delete_user((int) username_exists('s-edv-mail-customer'));
$customer = wp_insert_user([
    'user_login' => 's-edv-mail-customer',
    'user_pass' => wp_generate_password(),
    'user_email' => 'customer@example.test',
    'role' => 'subscriber',
]);
$priorities = static fn(): array => array_map(
    'intval',
    $wpdb->get_col($wpdb->prepare("SELECT priority FROM %i WHERE state = 'queued' ORDER BY id", Queue::table())),
);

start_service(['queue' => true]);
wp_new_user_notification($customer, null, 'both');
check(
    'after a registration the new user gets the link at once',
    count(Run::$requests) === 1 && received()['to'] === ['customer@example.test'],
    Run::$requests,
);
check('the notice to the administrator waits behind the other emails', $priorities() === [0], $priorities());
$extra = static function (array $mail) use (&$extra): array {
    remove_filter('wp_mail', $extra);
    wp_mail('extra@example.test', 'Extra', 'Text');
    return $mail;
};
add_filter('wp_mail', $extra);
wp_new_user_notification($customer, null, 'both');
check(
    'also when another plugin sends an email in between',
    $priorities() === [0, 0, 0] && count(Run::$requests) === 2 && received()['to'] === ['customer@example.test'],
    [$priorities(), Run::$requests],
);

start_service(['queue' => true]);
wp_update_user(['ID' => $customer, 'user_pass' => wp_generate_password(), 'user_email' => 'moved@example.test']);
check(
    'the notice about a new password goes out at once, the one about a new address waits',
    count(Run::$requests) === 1 && str_contains(received()['subject'], 'Password Changed') && $priorities() === [2],
    [Run::$requests, Queue::counts()],
);
wp_update_user(['ID' => $customer, 'user_email' => 'customer@example.test']);
check('a new address alone waits as well', count(Run::$requests) === 1 && Queue::waiting() === 2, [
    Run::$requests,
    Queue::counts(),
]);

// The notice to the administrator about a password a user has set
start_service();
reset_password(get_userdata($customer), wp_generate_password());
check(
    'the administrator learns that a user has a new password',
    count(Run::$requests) === 1 &&
        received()['to'] === [get_option('admin_email')] &&
        str_contains(received()['subject'], 'Password Changed'),
    Run::$requests,
);
check('the log names WordPress as the sender', last_entry()['details']['source'] === 'WordPress', last_entry());
Settings::update(['mute_password_change' => true]);
answer(200, ['id' => 'accepted']);
reset_password(get_userdata($customer), wp_generate_password());
check('unless that is turned off', Run::$requests === [], Run::$requests);
$source = static fn(string $file): string => \Closure::bind(
    static fn(): string => Transport::source([
        ['function' => 'intercept'],
        ['function' => 'wp_mail', 'file' => $file],
        ['function' => 'wp_mail', 'file' => WP_PLUGIN_DIR . '/other/other.php'],
    ]),
    null,
    Transport::class,
)();
$sources = array_map($source, [
    WP_PLUGIN_DIR . '/form/includes/send.php',
    WP_PLUGIN_DIR . '/single.php',
    get_theme_root() . '/theme/functions.php',
    ABSPATH . 'wp-includes/user.php',
]);
check(
    'for other emails it names the folder of the plugin or theme',
    $sources === ['form', 'single', 'theme', 'WordPress'],
    $sources,
);

// The way back into a test copy
$manager = get_userdata(1);
start_service();
SiteCopy::answer(true);
check(
    'on a test copy an administrator can get a new password',
    retrieve_password($manager->user_login) === true &&
        count(Run::$requests) === 1 &&
        received()['to'] === [$manager->user_email],
    Run::$requests,
);
check(
    'a customer cannot',
    is_wp_error(retrieve_password('s-edv-mail-customer')) &&
        count(Run::$requests) === 1 &&
        last_entry()['failure'] === 'copy',
    last_entry(),
);
foreach (
    [
        'a copy' => ['headers' => 'Cc: customer@example.test'],
        'a hidden copy' => ['headers' => ['Bcc: customer@example.test']],
        'a second recipient' => ['to' => $manager->user_email . ', customer@example.test'],
    ] as $what => $change
) {
    $changed = static fn(array $email): array => $change + $email;
    answer(200, ['id' => 'accepted']);
    add_filter('retrieve_password_notification_email', $changed);
    $result = retrieve_password($manager->user_login);
    remove_filter('retrieve_password_notification_email', $changed);
    check(
        "no password email leaves a test copy with $what for a customer",
        is_wp_error($result) && Run::$requests === [] && last_entry()['failure'] === 'copy',
        last_entry(),
    );
}
$shop = new class {
    /**
     * Sends an email from a method that is named like the function of WordPress.
     */
    public function retrieve_password(string $to): bool
    {
        return wp_mail($to, 'Shop', 'Text');
    }
};
check(
    'another plugin gets no email out by the name of its method',
    !$shop->retrieve_password($manager->user_email) && Run::$requests === [] && last_entry()['failure'] === 'copy',
    last_entry(),
);
wp_delete_user($customer);

// Notices about automatic updates
$reported = static fn(string $kind, $results): bool => (bool) apply_filters(
    "auto_{$kind}_update_send_email",
    true,
    $results,
);
$worked = (object) ['result' => true];
reset_plugin();
check(
    'WordPress reports its updates unless that is turned off',
    $reported('plugin', [$worked]) && $reported('theme', [$worked]),
);
foreach (['plugin' => 'theme', 'theme' => 'plugin'] as $kind => $other) {
    reset_plugin();
    Settings::update(["mute_{$kind}_updates" => true]);
    check(
        "$kind updates that worked are not reported any more, those of the other kind are",
        !$reported($kind, [$worked, $worked]) && $reported($other, [$worked]),
    );
    foreach (
        ['was refused' => false, 'failed' => new \WP_Error('failed', 'Failed'), 'has no result' => null] as $what => $result
    ) {
        check(
            "a $kind update that $what is always reported",
            $reported($kind, [$worked, (object) ['result' => $result]]) &&
                $reported($kind, [(object) ['result' => $result], $worked]),
        );
    }
    check(
        "$kind updates nothing is known about are reported",
        $reported($kind, []) && $reported($kind, null) && $reported($kind, [$worked, 'unknown']),
    );
}

// A recipient that is also the copy address, with an umlaut domain
reset_plugin();
Settings::save_setup(service_setup());
Settings::update(['bcc' => 'info@xn--mller-kva.example']);
answer(200, ['id' => 'accepted']);
update_option(Transport::MAILBOX, 'user@example.test');
$sent = wp_mail('info@müller.example', 'Copy', 'Text');
check(
    'the only recipient stays one, even if it is also the copy address',
    $sent && count(Run::$requests) === 1,
    last_entry(),
);
check(
    'an email accepted by a mail service names no mailbox',
    get_option(Transport::MAILBOX) === '',
    get_option(Transport::MAILBOX),
);

finish();
