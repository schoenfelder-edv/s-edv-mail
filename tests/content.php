<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Payload;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Shop;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

global $wpdb;
reset_plugin();
Settings::save_setup(service_setup());
answer(200, ['id' => 'accepted']);

wp_mail('a@example.test', 'Not archived', 'Private text');
check(
    'the log keeps no text unless the archive is on',
    last_entry()['details']['body_saved'] === false &&
        last_entry()['details']['sealed'] === '' &&
        !str_contains(serialize(last_entry()), 'Private text'),
);

Settings::save_options(['store_body' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'Archived', 'Private text');
$entry = last_entry();
check(
    'the archive keeps the text encrypted',
    $entry['details']['body_saved'] === true &&
        !str_contains(serialize($entry), 'Private text') &&
        (Vault::open($entry['details']['sealed'])['message'] ?? '') === 'Private text',
    $entry,
);

$largest = [
    'message' => str_repeat('ж', intdiv(Payload::MAX_BODY, 2)),
    'attachments' => [base64_encode(str_repeat('x', 1572864))],
];
check(
    'an email at the limits for text and files can be stored in any script',
    Vault::open(Vault::seal($largest)) === $largest,
);

// Texts that sign in, confirm something or hand out private data never reach the archive.
$links = [
    'a password link' => 'https://example.test/wp-login.php?action=rp&key=abc&login=a',
    'a link in HTML' => 'https://example.test/wp-login.php?login=a&amp;action=resetpass',
    'a confirmation of a request' =>
        'https://example.test/wp-login.php?action=confirmaction&request_id=1&confirm_key=abc',
    'a new address for the administrator' => 'https://example.test/wp-admin/options.php?adminhash=abc',
    'a new address for a user' => 'https://example.test/wp-admin/profile.php?newuseremail=abc',
    'an activation in a network' => 'https://example.test/wp-activate.php?key=abc',
    'an activation in a shop' => 'https://example.test/my-account/?activate=1700000000%3Aabc',
    'a password link of a shop' => 'https://example.test/my-account/lost-password/?key=abcdef&id=1',
    'a sign-in link' => 'https://example.test/?magic_login_token=abcdef123',
    'exported personal data' => 'https://example.test/wp-content/uploads/wp-personal-data-exports/file.zip',
];
foreach ($links as $what => $link) {
    wp_mail('a@example.test', 'Link', "Please open $link now");
    $entry = last_entry();
    check(
        "not archived: $what",
        $entry['subject'] === 'Link' &&
            $entry['details']['body_saved'] === false &&
            $entry['details']['sealed'] === '' &&
            $entry['details']['body_skipped'] === 'sensitive',
        $entry,
    );
}
wp_mail('a@example.test', 'Plugins', 'https://example.test/wp-admin/plugins.php?activate=true');
check(
    'an ordinary link does not keep a text out of the archive',
    last_entry()['details']['body_saved'] === true,
    last_entry(),
);

wp_mail('a@example.test', 'Newsletter', 'https://example.test/?unsubscribe_token=abcdef123', [
    'List-Unsubscribe: <https://example.test/?token=abcdef123>',
]);
check('a link to unsubscribe does not either', last_entry()['details']['body_saved'] === true, last_entry());
wp_mail('a@example.test', 'Your login code: 482913', 'Text');
check(
    'a code in the subject is hidden in the log',
    last_entry()['subject'] === 'Your login code: ***' &&
        last_entry()['details']['body_skipped'] === 'sensitive' &&
        !str_contains(serialize(last_entry()), '482913') &&
        str_contains(Run::$requests[array_key_last(Run::$requests)]['body'], '482913'),
    last_entry(),
);
foreach (
    [
        'Order 48291 completed',
        'Invoice RE-2026-4711',
        'SMTP code: 550',
        'Buchungsbestätigung Tanzkurs-2026',
        'Neuer Benutzer: Tanja1985',
        'Pink2Go: Ihre Bestellung',
        'Your code SAVE2026',
    ] as $text
) {
    check("not a secret: $text", Settings::mask($text) === $text);
}
foreach (
    [
        'PIN1234',
        'TAN 123456',
        'OTP:482913',
        'Ihr Sicherheitscode lautet 482913',
        '482913 is your code',
        'Your code is 482913',
        'Ihr Code lautet 482913',
        'Dein Code: 482913',
    ] as $text
) {
    check(
        "a secret: $text",
        str_contains(Settings::mask($text), '***') && preg_match('/\d/', Settings::mask($text)) === 0,
        Settings::mask($text),
    );
}

// The addresses from the settings
Settings::update(['bcc' => 'office@example.test', 'reply_to' => 'answers@example.test']);
$add_link = static function ($mailer): void {
    $mailer->Body .= ' https://example.test/wp-login.php?action=rp&key=abc&login=a';
};
wp_mail('a@example.test', 'With a copy', 'Text');
$details = last_entry()['details'];
$archived = implode("\n", (array) (Vault::open($details['sealed'])['headers'] ?? []));
check(
    'the log names the copy, the archive does not keep it for the next send',
    $details['bcc'] === ['office@example.test'] &&
        $details['reply_to'] === ['answers@example.test'] &&
        $archived !== '' &&
        !str_contains($archived, 'office@') &&
        !str_contains($archived, 'answers@'),
    [$details, $archived],
);
wp_mail('a@example.test', 'Own addresses', 'Text', ['Bcc: own@example.test', 'Reply-To: visitor@example.test']);
$archived = implode("\n", (array) (Vault::open(last_entry()['details']['sealed'])['headers'] ?? []));
check(
    'the addresses of the email itself stay in the archive',
    str_contains($archived, 'own@example.test') &&
        str_contains($archived, 'visitor@example.test') &&
        !str_contains($archived, 'office@'),
    $archived,
);
Settings::update(['force_from' => false]);
$held = [];
foreach (['of the settings' => '', 'of the plugin' => 'From: Shop <shop@example.org>'] as $what => $from) {
    wp_mail('a@example.test', 'Sender', 'Text', $from);
    $archived = Vault::open(last_entry()['details']['sealed']);
    $held[$what] = [$archived['usual_sender'], str_contains(serialize($archived), Settings::get()['from'])];
}
Settings::update(['force_from' => true]);
check(
    'the archive names the sender of the settings only if the email had it, so a request for personal data finds it',
    $held === ['of the settings' => [[true, true], true], 'of the plugin' => [[false, false], false]],
    $held,
);
add_action('phpmailer_init', $add_link);
wp_mail('a@example.test', 'Late link', 'Text');
remove_action('phpmailer_init', $add_link);
check(
    'an email that gets a sign-in link late is not copied',
    last_entry()['details']['bcc'] === [] &&
        !str_contains(Run::$requests[array_key_last(Run::$requests)]['body'], 'office@'),
    last_entry(),
);
Settings::update(['bcc' => '', 'reply_to' => '']);

// Attachments
$file = get_temp_dir() . 'private-name.txt';
file_put_contents($file, 'File');
Settings::save_options(['store_body' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'File', 'Text', '', [$file]);
check(
    'without the archive of files only their number is stored',
    last_entry()['details']['attachments'] === 1 &&
        !str_contains(serialize(last_entry()), basename($file)) &&
        Vault::open(last_entry()['details']['sealed'])['replayable'] === false,
    last_entry(),
);
Settings::save_options(['store_body' => 1, 'store_files' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'File', 'Text', '', [$file]);
$copy = Vault::open(last_entry()['details']['sealed']);
check(
    'with it the name is only in the encrypted copy',
    !str_contains(serialize(last_entry()), basename($file)) &&
        $copy['attachments'][0]['name'] === basename($file) &&
        $copy['replayable'] === true,
    last_entry(),
);
wp_mail('a@example.test', 'File', 'Text', '', [$file, $file . '.missing']);
check(
    'a copy without a file that was missing cannot be sent again',
    Vault::open(last_entry()['details']['sealed'])['replayable'] === false,
    last_entry(),
);
wp_delete_file($file);

$file = get_temp_dir() . 'invoice.pdf';
file_put_contents($file, 'File');
$files = ['Invoice 11/2026.pdf' => $file, 'Invoice 12/2026.pdf' => $file];
wp_mail('a@example.test', 'Invoices', 'Text', '', $files);
$names = [array_column(Vault::open(last_entry()['details']['sealed'])['attachments'], 'name')];
Settings::update(['queue' => true]);
wp_mail('a@example.test', 'Invoices', 'Text', '', $files);
answer(200, ['id' => 'accepted']);
Queue::run();
$names[] = array_column(json_decode(Run::$requests[0]['body'] ?? '', true)['attachments'] ?? [], 'filename');
Settings::update(['queue' => false]);
wp_delete_file($file);
check(
    'a slash in the name of a file cuts nothing off, neither in the archive nor in the queue',
    $names === array_fill(0, 2, ['Invoice 11_2026.pdf', 'Invoice 12_2026.pdf']),
    $names,
);

// An invitation to a calendar, which the archive cannot keep
$invitation = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nEND:VCALENDAR";
$invite = static function ($mailer) use ($invitation): void {
    $mailer->AltBody = 'Appointment';
    $mailer->Ical = $invitation;
};
$replayable = [];
add_action('phpmailer_init', $invite);
wp_mail('a@example.test', 'Appointment', '<p>Appointment</p>', ['Content-Type: text/html']);
remove_action('phpmailer_init', $invite);
$replayable['added by a plugin'] = Vault::open(last_entry()['details']['sealed'])['replayable'];
$headers = ['Content-Type: text/calendar; method=REQUEST; charset=UTF-8'];
wp_mail('a@example.test', 'Appointment', $invitation, $headers);
$replayable['as the text'] = Vault::open(last_entry()['details']['sealed'])['replayable'];
Settings::update(['force_from' => false]);
wp_mail('a@example.test', 'Appointment', $invitation, [...$headers, 'From: Form <no-address>']);
Settings::update(['force_from' => true]);
$replayable['before the mailer'] = Vault::open(last_entry()['details']['sealed'])['replayable'];
check(
    'an email with an invitation cannot be sent again without it',
    $replayable === ['added by a plugin' => false, 'as the text' => false, 'before the mailer' => false],
    $replayable,
);

// Direct recipients in the CSV file
wp_mail('direct@example.test', 'Copy', 'Text', ['Cc: cc@example.test', 'Bcc: bcc@example.test']);
$row = Log::export_rows(PHP_INT_MAX)[0];
check(
    'the export names the direct recipient only',
    Log::direct_recipients($row) === 'direct@example.test' &&
        Log::direct_recipients(['head' => '', 'reduced' => '0']) === '',
    $row,
);
check(
    'an old entry with a blocked recipient names none',
    Log::direct_recipients(['head' => '{"to":["copy@example.test"]', 'reduced' => '1']) === '',
);

// The archived email as an EML file
$file = get_temp_dir() . 'offer.txt';
file_put_contents($file, 'Offer 4711');
$add_picture = static function ($mailer): void {
    $mailer->addStringEmbeddedImage('Picture', 'logo', 'logo.png');
};
add_action('phpmailer_init', $add_picture);
wp_mail(
    ['Anna Müller <anna@example.test>', 'ben@example.test'],
    'Angebot für Sie',
    '<p>Grüße</p><img src="cid:logo">',
    [
        'Content-Type: text/html',
        'Cc: Carla Groß <carla@example.test>, dora@example.test',
        'Bcc: hidden@example.test',
        'Reply-To: Visitor <visitor@example.test>',
        'List-Unsubscribe: <https://example.test/leave>',
        Shop::HEADER . ': 4711',
    ],
    [$file],
);
remove_action('phpmailer_init', $add_picture);
wp_delete_file($file);
$details = last_entry()['details'];
$archived = (array) Vault::open($details['sealed']);
$eml = (string) Payload::eml($archived, $details['from'], '2026-07-01 22:20:30');
[$head, $body] = explode("\r\n\r\n", $eml, 2) + ['', ''];
$headers = array_intersect_key(
    iconv_mime_decode_headers($head, 0, 'UTF-8'),
    array_flip(['Date', 'From', 'To', 'Cc', 'Reply-To', 'Subject', 'List-Unsubscribe']),
);
// Depending on the version, PHPMailer writes the day with or without a leading zero.
$headers['Date'] = gmdate('Y-m-d H:i:s', (int) strtotime($headers['Date'] ?? ''));
check(
    'the EML file names sender, recipients, subject and the time of sending',
    $headers == [
        'Date' => '2026-07-01 22:20:30',
        'From' => 'Tests <sender@example.test>',
        'To' => 'Anna Müller <anna@example.test>, ben@example.test',
        'Cc' => 'Carla Groß <carla@example.test>, dora@example.test',
        'Reply-To' => 'Visitor <visitor@example.test>',
        'Subject' => 'Angebot für Sie',
        'List-Unsubscribe' => '<https://example.test/leave>',
    ],
    $headers,
);
check(
    'it contains the text, the file and the picture',
    str_contains($body, 'Content-Type: text/html; charset=UTF-8') &&
        str_contains($body, '<p>Grüße</p>') &&
        str_contains($body, 'offer.txt') &&
        str_contains($body, base64_encode('Offer 4711')) &&
        str_contains($body, 'Content-ID: <logo>') &&
        str_contains($body, base64_encode('Picture')),
    $body,
);
check(
    'it names neither the hidden recipient nor the number of the order',
    !str_contains($eml, 'hidden@') &&
        !str_contains($eml, Shop::HEADER) &&
        in_array('Bcc: hidden@example.test', $archived['headers'], true),
    $eml,
);
wp_mail('a@example.test', 'Plain', 'Only <b>text</b>');
$eml = (string) Payload::eml(
    (array) Vault::open(last_entry()['details']['sealed']),
    'sender@example.test',
    '2026-07-01 22:20:30',
);
check(
    'plain text stays plain text',
    str_contains($eml, 'Content-Type: text/plain') &&
        !str_contains($eml, 'text/html') &&
        str_contains($eml, 'Only <b>text</b>'),
    $eml,
);
check(
    'an email without a text can be saved as an EML file as well',
    Payload::eml(['message' => ''] + $archived, $details['from'], '2026-07-01 22:20:30') !== null,
);
check('without a valid sender there is no EML file', Payload::eml($archived, '', '2026-07-01 22:20:30') === null);

// Sender and type that a plugin sets with filters for its own call only
$filters = [
    'wp_mail_from' => static fn(): string => 'shop@example.test',
    'wp_mail_from_name' => static fn(): string => 'Shop',
    'wp_mail_content_type' => static fn(): string => 'text/html',
];
Settings::update(['queue' => true, 'force_from' => false]);
array_map('add_filter', array_keys($filters), $filters);
$resolved = Payload::resolve([
    'headers' => [
        'From: Old <old@example.test>',
        'X-From: stays',
        'from : older@example.test',
        'content-type: text/plain',
        'Cc: cc@example.test',
        'X-Form: 7',
    ],
])['headers'];
wp_mail('a@example.test', 'Queued', '<p>Text</p>', ['From: Old <old@example.test>']);
array_map('remove_filter', array_keys($filters), $filters);
check(
    'they replace every line of the same name and leave the others in their order',
    $resolved === [
        'Content-Type: text/html; charset=UTF-8',
        'From: Shop <shop@example.test>',
        'X-From: stays',
        'Cc: cc@example.test',
        'X-Form: 7',
    ],
    $resolved,
);
answer(200, ['id' => 'accepted']);
Queue::run();
$request = (array) json_decode(Run::$requests[0]['body'] ?? '', true);
check(
    'an email from the queue keeps them',
    ($request['from'] ?? '') === 'Shop <shop@example.test>' && ($request['html'] ?? '') === '<p>Text</p>',
    $request,
);
Settings::update(['queue' => false, 'force_from' => true]);

retrieve_password(get_userdata(1)->user_login);
check(
    'the password email of WordPress is not archived',
    last_entry()['details']['body_skipped'] === 'sensitive' && last_entry()['details']['sealed'] === '',
    last_entry(),
);

add_filter('s_edv_mail_sensitive_mail', '__return_true');
wp_mail('a@example.test', 'Marked', 'One-time code 123456');
remove_filter('s_edv_mail_sensitive_mail', '__return_true');
check(
    'another plugin can mark its email as sensitive',
    last_entry()['details']['body_skipped'] === 'sensitive' && !str_contains(serialize(last_entry()), '123456'),
    last_entry(),
);

// A mail service that repeats the key in its answer
$error = null;
$catch = static function (\WP_Error $failed) use (&$error): void {
    $error = $failed;
};
add_action('wp_mail_failed', $catch);
answer(401, ['message' => 'The key made-up-key-4711 is not valid']);
wp_mail('a@example.test', 'Repeated key', 'Text');
remove_action('wp_mail_failed', $catch);
check(
    'a key in the answer of a service reaches neither the log nor other plugins',
    last_entry()['failure'] === 'authentication' &&
        !str_contains(serialize(last_entry()), 'made-up-key-4711') &&
        $error instanceof \WP_Error &&
        !str_contains($error->get_error_message(), 'made-up-key-4711'),
    last_entry(),
);

// An email that was sent again
$failed = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT 1', Log::table()), ARRAY_A);
Log::note_resent((int) $failed['id'], 'sent');
$noted = last_entry();
check(
    'a failed entry says that its email was sent again',
    $noted['details']['resent']['result'] === 'sent' &&
        $noted['failure'] === 'authentication' &&
        array_diff_key($noted['details'], ['resent' => 1]) === Log::details($failed),
    $noted,
);
check('the list of the log marks it', Log::rows(1)[0]['resent'] === 'sent', Log::rows(1)[0]);
Log::note_resent((int) $failed['id'], 'queued');
check('a note that comes too late changes nothing', Log::rows(1)[0]['resent'] === 'sent', Log::rows(1)[0]);
Log::claim(Log::entry((int) $failed['id']));
Log::note_resent((int) $failed['id'], 'queued');
check(
    'the list tells an email that only waits in the queue apart',
    Log::rows(1)[0]['resent'] === 'queued',
    Log::rows(1)[0],
);
$changed = ['former' => ['new@example.test']] + Log::details($failed);
$wpdb->update(Log::table(), ['details' => wp_json_encode($changed)], ['id' => $failed['id']]);
Log::note_resent((int) $failed['id'], 'sent');
check(
    'the note keeps what changed in the entry since it was read',
    array_diff_key(last_entry()['details'], ['resent' => 1]) === $changed,
    last_entry(),
);
$database_error = static fn(string $query): string => str_starts_with($query, 'UPDATE')
    ? 'UPDATE missing_table SET broken = 1'
    : $query;
add_filter('query', $database_error);
$log_file = ini_set('error_log', $error_file = tempnam(sys_get_temp_dir(), 's-edv-mail-'));
$shown = $wpdb->show_errors(true);
ob_start();
Log::note_resent((int) $failed['id'], 'replaced');
$printed = ob_get_clean() . file_get_contents($error_file);
$wpdb->show_errors($shown);
ini_set('error_log', (string) $log_file);
remove_filter('query', $database_error);
unlink($error_file);
check('a database error at the note prints nothing', $printed === '' && $wpdb->last_error !== '', $printed);
$wpdb->update(Log::table(), ['erased' => 1, 'details' => '{}'], ['id' => $failed['id']]);
Log::note_resent((int) $failed['id'], 'sent');
check('an erased entry stays erased', last_entry()['details'] === [], last_entry());

finish();
