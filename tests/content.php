<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

global $wpdb;
reset_plugin();
Settings::save_setup(service_setup());
answer(200, ['id' => 'accepted']);

wp_mail('a@example.test', 'Not archived', 'Private text');
check('the log keeps no text unless the archive is on', last_entry()['details']['body_saved'] === false && last_entry()['details']['sealed'] === '' && !str_contains(serialize(last_entry()), 'Private text'));

Settings::save_options(['store_body' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'Archived', 'Private text');
$entry = last_entry();
check('the archive keeps the text encrypted', $entry['details']['body_saved'] === true && !str_contains(serialize($entry), 'Private text')
    && (Vault::open($entry['details']['sealed'])['message'] ?? '') === 'Private text', $entry);

// Texts that sign in, confirm something or hand out private data never reach the archive.
$links = [
    'a password link' => 'https://example.test/wp-login.php?action=rp&key=abc&login=a',
    'a link in HTML' => 'https://example.test/wp-login.php?login=a&amp;action=resetpass',
    'a confirmation of a request' => 'https://example.test/wp-login.php?action=confirmaction&request_id=1&confirm_key=abc',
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
    check("not archived: $what", $entry['subject'] === 'Link' && $entry['details']['body_saved'] === false && $entry['details']['sealed'] === '' && $entry['details']['body_skipped'] === 'sensitive', $entry);
}
wp_mail('a@example.test', 'Plugins', 'https://example.test/wp-admin/plugins.php?activate=true');
check('an ordinary link does not keep a text out of the archive', last_entry()['details']['body_saved'] === true, last_entry());

wp_mail('a@example.test', 'Newsletter', 'https://example.test/?unsubscribe_token=abcdef123', ['List-Unsubscribe: <https://example.test/?token=abcdef123>']);
check('a link to unsubscribe does not either', last_entry()['details']['body_saved'] === true, last_entry());
wp_mail('a@example.test', 'Your login code: 482913', 'Text');
check('a code in the subject is hidden in the log', last_entry()['subject'] === 'Your login code: ***' && last_entry()['details']['body_skipped'] === 'sensitive' && !str_contains(serialize(last_entry()), '482913')
    && str_contains(Run::$requests[array_key_last(Run::$requests)]['body'], '482913'), last_entry());
foreach (['Order 48291 completed', 'Invoice RE-2026-4711', 'SMTP code: 550'] as $text) {
    check("not a secret: $text", Settings::mask($text) === $text);
}

// Attachments
$file = get_temp_dir() . 'private-name.txt';
file_put_contents($file, 'File');
Settings::save_options(['store_body' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'File', 'Text', '', [$file]);
check('without the archive of files only their number is stored', last_entry()['details']['attachments'] === 1 && !str_contains(serialize(last_entry()), basename($file))
    && Vault::open(last_entry()['details']['sealed'])['replayable'] === false, last_entry());
Settings::save_options(['store_body' => 1, 'store_files' => 1, 'retention' => 30, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'File', 'Text', '', [$file]);
$copy = Vault::open(last_entry()['details']['sealed']);
check('with it the name is only in the encrypted copy', !str_contains(serialize(last_entry()), basename($file)) && $copy['attachments'][0]['name'] === basename($file) && $copy['replayable'] === true, last_entry());
wp_mail('a@example.test', 'File', 'Text', '', [$file, $file . '.missing']);
check('a copy without a file that was missing cannot be sent again', Vault::open(last_entry()['details']['sealed'])['replayable'] === false, last_entry());
wp_delete_file($file);

// Direct recipients in the CSV file
wp_mail('direct@example.test', 'Copy', 'Text', ['Cc: cc@example.test', 'Bcc: bcc@example.test']);
$row = Log::export_rows(PHP_INT_MAX, '', '')[0];
check('the export names the direct recipient only', Log::direct_recipients($row) === 'direct@example.test' && Log::direct_recipients(['head' => '', 'reduced' => '0']) === '', $row);
check('an old entry with a blocked recipient names none', Log::direct_recipients(['head' => '{"to":["copy@example.test"]', 'reduced' => '1']) === '');

retrieve_password(get_userdata(1)->user_login);
check('the password email of WordPress is not archived', last_entry()['details']['body_skipped'] === 'sensitive' && last_entry()['details']['sealed'] === '', last_entry());

add_filter('s_edv_mail_sensitive_mail', '__return_true');
wp_mail('a@example.test', 'Marked', 'One-time code 123456');
remove_filter('s_edv_mail_sensitive_mail', '__return_true');
check('another plugin can mark its email as sensitive', last_entry()['details']['body_skipped'] === 'sensitive' && !str_contains(serialize(last_entry()), '123456'), last_entry());

// A mail service that repeats the key in its answer
$error = null;
$catch = static function (\WP_Error $failed) use (&$error): void {
    $error = $failed;
};
add_action('wp_mail_failed', $catch);
answer(401, ['message' => 'The key made-up-key-4711 is not valid']);
wp_mail('a@example.test', 'Repeated key', 'Text');
remove_action('wp_mail_failed', $catch);
check('a key in the answer of a service reaches neither the log nor other plugins', last_entry()['failure'] === 'authentication' && !str_contains(serialize(last_entry()), 'made-up-key-4711')
    && $error instanceof \WP_Error && !str_contains($error->get_error_message(), 'made-up-key-4711'), last_entry());

// An email that was sent again
$failed = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT 1', Log::table()), ARRAY_A);
Log::note_resent((int) $failed['id'], 'sent');
$noted = last_entry();
check('a failed entry says that its email was sent again', $noted['details']['resent']['result'] === 'sent' && $noted['failure'] === 'authentication'
    && array_diff_key($noted['details'], ['resent' => 1]) === Log::details($failed), $noted);
check('the list of the log marks it', Log::rows(1, '', '')[0]['resent'] === 'sent', Log::rows(1, '', '')[0]);
Log::note_resent((int) $failed['id'], 'queued');
check('the list tells an email that only waits in the queue apart', Log::rows(1, '', '')[0]['resent'] === 'queued', Log::rows(1, '', '')[0]);
$changed = ['former' => ['new@example.test']] + Log::details($failed);
$wpdb->update(Log::table(), ['details' => wp_json_encode($changed)], ['id' => $failed['id']]);
Log::note_resent((int) $failed['id'], 'sent');
check('the note keeps what changed in the entry since it was read', array_diff_key(last_entry()['details'], ['resent' => 1]) === $changed, last_entry());
$database_error = static fn(string $query): string => str_starts_with($query, 'UPDATE') ? 'UPDATE missing_table SET broken = 1' : $query;
add_filter('query', $database_error);
$log_file = ini_set('error_log', $error_file = tempnam(sys_get_temp_dir(), 's-edv-mail-'));
$shown = $wpdb->show_errors(true);
ob_start();
Log::note_resent((int) $failed['id'], 'sent');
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
