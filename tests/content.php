<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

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
    'exported personal data' => 'https://example.test/wp-content/uploads/wp-personal-data-exports/file.zip',
];
foreach ($links as $what => $link) {
    wp_mail('a@example.test', 'Link', "Please open $link now");
    $entry = last_entry();
    check("not archived: $what", $entry['subject'] === 'Link' && $entry['details']['body_saved'] === false && $entry['details']['sealed'] === '' && $entry['details']['body_skipped'] === 'sensitive', $entry);
}
wp_mail('a@example.test', 'Plugins', 'https://example.test/wp-admin/plugins.php?activate=true');
check('an ordinary link does not keep a text out of the archive', last_entry()['details']['body_saved'] === true, last_entry());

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

finish();
