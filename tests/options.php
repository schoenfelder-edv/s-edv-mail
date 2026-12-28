<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Admin;
use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\OptionsPage;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transfer;
use SchoenfelderEDV\Mail\View;

// The screens are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

/**
 * Runs a form handler with these fields and a valid nonce and returns the address it leads to.
 */
function submit(string $handler, array $fields): string
{
    $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_' . $handler);
    $_POST = wp_slash($fields);
    try {
        Actions::$handler();
    } catch (\RuntimeException $redirect) {
        return $redirect->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
}

/**
 * The HTML of a screen for this query.
 */
function screen(callable $page, array $query = []): string
{
    $_GET = $query;
    ob_start();
    $page();
    $_GET = [];
    return (string) ob_get_clean();
}

/**
 * The fields a browser would send for the form with this section, by name.
 */
function fields(string $html, string $section): array
{
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
    $path = new \DOMXPath($document);
    $fields = [];
    foreach (
        $path->query("//form[input[@name='section' and @value='$section']]//*[starts-with(@name, 's_edv_mail[')]") as $field
    ) {
        if ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked')) {
            continue;
        }
        $chosen = $field->nodeName === 'select' ? $path->query('.//option[@selected]', $field)->item(0) : $field;
        $fields[substr($field->getAttribute('name'), strlen('s_edv_mail['), -1)] = $chosen->getAttribute('value');
    }
    return $fields;
}

/**
 * Saves the form with this section as it is shown, with these changes.
 */
function save(string $section, array $changes = []): string
{
    return submit('save', [
        'section' => $section,
        's_edv_mail' => $changes + fields(screen([OptionsPage::class, $section]), $section),
    ]);
}

/**
 * State in the head of a folded card or line with this title. An open one ends with a plus.
 */
function state(string $html, string $title): string
{
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
    foreach ($document->getElementsByTagName('details') as $details) {
        $head = trim(
            (string) preg_replace('/\s+/', ' ', $details->getElementsByTagName('summary')->item(0)->textContent),
        );
        if (str_starts_with($head, $title)) {
            return trim(substr($head, strlen($title))) . ($details->hasAttribute('open') ? ' +' : '');
        }
    }
    return 'no such card';
}

/**
 * True if every element of the form with this section is closed inside it and its button stands outside of all cards.
 */
function button_below_cards(string $html, string $section): bool
{
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
    $button = (new \DOMXPath($document))->query(
        "//form[input[@name='section' and @value='$section']]/p[@class='submit']",
    );
    return $button->length === 1 &&
        substr_count($html, '<details') === substr_count($html, '</details>') &&
        substr_count($html, '<div') === substr_count($html, '</div>');
}

/**
 * A passphrase that WordPress would change if it cleaned it like other texts.
 */
const PASSPHRASE = 'made-up \\ <pass> %41 phrase';

wp_set_current_user(1);
if (isset($argv[1])) {
    // The request ends with the download, so it runs in a process of its own.
    register_shutdown_function(__NAMESPACE__ . '\\reset_plugin');
    reset_plugin();
    Settings::save_setup(service_setup());
    submit('export', ['passphrase' => PASSPHRASE]);
    exit;
}

$alerts = [OptionsPage::class, 'alerts'];
$options = [OptionsPage::class, 'options'];
reset_plugin();
View::choose(false);

// Nobody is told yet
$html = screen($alerts);
check(
    'without a channel the screen says that nobody is told',
    str_contains($html, 'Nobody is told yet when an email fails.') && !str_contains($html, 'value="Send test alert"'),
);
check(
    'the other channels are folded in the simple view',
    state($html, 'Also by chat, Telegram or SMS') === 'Not set up yet',
);
check(
    'one button below all cards saves the alerts',
    button_below_cards($html, 'alerts') && substr_count($html, 'Save alerts') === 1,
);

// An address alone
save('alerts', ['email_to' => 'admin@example.test', 'summary_to' => 'report@example.test']);
$html = screen($alerts);
check(
    'an address without a setup is incomplete',
    str_contains($html, 'admin@example.test') &&
        str_contains($html, '>Incomplete<') &&
        str_contains($html, 'Open the setup') &&
        !str_contains($html, 'value="Send test alert"'),
);
check(
    'the weekly report is saved with the alerts',
    Settings::get()['summary_to'] === 'report@example.test' &&
        (fields($html, 'alerts')['summary_to'] ?? '') === 'report@example.test',
);
Settings::save_setup(service_setup());
$html = screen($alerts);
check(
    'with the setup it can be tested',
    str_contains($html, 'value="Send test alert"') && !str_contains($html, '>Incomplete<'),
);
check(
    'it says that the alert takes the same way as the emails',
    str_contains($html, 'this message does not arrive either') && str_contains($html, 'step=backup'),
);
Settings::update(['backup' => 'gone']);
check(
    'a backup connection that does not exist changes nothing about it',
    str_contains(screen($alerts), 'this message does not arrive either'),
);
Settings::update(['backup' => '']);
check(
    'without a second connection there is no choice',
    !str_contains($html, 'Send through') && fields($html, 'alerts')['email_connection'] === Connections::PRIMARY,
);
Flash::take(1);
save('alerts', ['summary_to' => 'nobody']);
check(
    'a wrong address for the report is refused',
    Settings::get()['summary_to'] === 'report@example.test' && str_contains(serialize(Flash::take(1)), 'weekly report'),
);
save('alerts', ['summary_to' => '']);
check('an empty one turns it off', Settings::get()['summary_to'] === '');

// Everything in use
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => 'second-key-4711']]);
$html = screen($alerts);
check(
    'with a second connection it can be chosen',
    str_contains($html, 'Send through') && str_contains($html, '>Second</option>'),
);
Alerts::save([
    'email_to' => 'admin@example.test',
    'email_connection' => 'second',
    'slack_url' => 'https://hooks.example.com/services/made-up-address',
    'webhook_url' => 'https://example.com/made-up-hook',
    'webhook_token' => 'made-up-token',
    'telegram_token' => '123456789:' . str_repeat('a', 35),
    'telegram_chat' => '-1001234',
    'sms_account' => 'AC' . str_repeat('0', 32),
    'sms_token' => 'made-up-auth',
    'sms_from' => '+491234567',
    'sms_to' => '+491234568',
]);
Settings::save_summary('report@example.test');
Settings::update([
    'queue' => true,
    'rate' => 1200,
    'rate_period' => 'day',
    'retention' => 90,
    'tracking' => true,
    'mainwp' => true,
    'keep_failed' => true,
    'store_files' => true,
    'hide_subject' => true,
    'mute_comment_author' => true,
    'mute_theme_updates' => true,
]);
$secrets = ['made-up-address', 'made-up-hook', 'made-up-token', str_repeat('a', 35), 'made-up-auth'];
foreach (['simple' => false, 'expert' => true] as $view => $expert) {
    View::choose($expert);
    $before = [Alerts::stored(), Settings::get()];
    save('alerts');
    save('options');
    check("$view: saving without a change changes nothing", [Alerts::stored(), Settings::get()] === $before, [
        Alerts::stored(),
        Settings::get(),
        $before,
    ]);
    $html = screen($alerts);
    check("$view: addresses and tokens are not shown", str_replace($secrets, '', $html) === $html);
    check(
        "$view: every channel shows its target",
        str_contains($html, '-1001234') &&
            str_contains($html, '+491234568') &&
            substr_count($html, 'Webhook address saved encrypted') === 2 &&
            substr_count($html, 'value="Send test alert"') === 5,
    );
    check(
        "$view: a test button and a box to remove a secret say what they belong to",
        str_contains($html, 'aria-describedby="s-edv-mail-told-slack"') &&
            str_contains($html, '<strong id="s-edv-mail-told-slack">Slack</strong>') &&
            str_contains($html, 'Remove<span class="screen-reader-text">: Slack webhook address</span>'),
    );
    check(
        "$view: a channel that is set up is on",
        state($html, 'Slack') === 'On' && state($html, 'Discord') === 'Not set up yet',
    );
    check(
        "$view: with another way for the alerts the warning is gone",
        !str_contains($html, 'this message does not arrive either'),
    );
    $html = screen($options);
    check(
        "$view: one button below all cards saves the options",
        button_below_cards($html, 'options') && substr_count($html, 'value="Save settings"') === 1,
    );
    check(
        "$view: the cards name their state",
        state($html, 'WordPress notifications') === '2 of 7 turned off' &&
            state($html, 'Queue and send limit') === 'On · 1,200 per day' &&
            state($html, 'Opens and clicks') === 'On' &&
            state($html, 'More about the log') === 'Subject is not stored · No forwarding',
        state($html, 'Queue and send limit'),
    );
    check(
        "$view: settings that are in use are not hidden",
        preg_match('/<div hidden>\s*<details class="s-edv-mail-card" id="s-edv-mail-limit"/', $html) === 0,
    );
    check(
        "$view: the settings file can be exported and imported",
        str_contains($html, 'settings_file') &&
            str_contains($html, 'Deactivating keeps everything.') &&
            str_contains(
                explode('</form>', (string) strstr($html, 'value="s_edv_mail_export"'))[0],
                'name="passphrase"',
            ) &&
            str_contains($html, 'The file contains the passwords, keys and webhook addresses saved here'),
    );
}
View::choose(false);
check(
    'the simple view opens the channels that are used',
    state(screen($alerts), 'Also by chat, Telegram or SMS') === 'Slack, Telegram, Webhook, SMS (Twilio) +',
    state(screen($alerts), 'Also by chat, Telegram or SMS'),
);

// What is missing or was deleted
Alerts::save([
    'sms_to' => '',
    'sms_account' => 'AC' . str_repeat('0', 32),
    'sms_from' => '+491234567',
    'telegram_chat' => '-1001234',
    'email_to' => 'admin@example.test',
    'email_connection' => 'second',
]);
$html = screen($alerts);
check(
    'a channel that lacks its recipient is open and leads there',
    state($html, 'Also by chat, Telegram or SMS') === 'Incomplete +' &&
        state($html, 'SMS (Twilio)') === 'Incomplete +' &&
        str_contains($html, 'href="#s-edv-mail-channel-sms"') &&
        str_contains($html, 'id="s-edv-mail-channel-sms"'),
);
Connections::save(['connections' => ['second' => ['delete' => '1']]]);
$html = screen($alerts);
check(
    'a deleted connection stays chosen',
    str_contains($html, 'second (no longer available)') &&
        str_contains($html, 'Choose another connection') &&
        fields($html, 'alerts')['email_connection'] === 'second',
);

// Options at rest
reset_plugin();
$html = screen($options);
check(
    'nothing is in use after the installation',
    state($html, 'WordPress notifications') === 'All on' &&
        state($html, 'Queue and send limit') === 'Off · no limit' &&
        state($html, 'Opens and clicks') === 'Off',
);
check(
    'the simple view hides what is not in use, but keeps it in the form',
    preg_match_all('/<div hidden>\s*<details/', $html) === 2 && isset(fields($html, 'options')['rate']),
);
check(
    'the tools for experts are left out',
    !str_contains($html, 'Test copy') && !str_contains($html, 'Delivery feedback'),
);
check('the card for MainWP only appears where MainWP is used', state($html, 'MainWP') === 'no such card');
save('options', ['keep_failed' => '1']);
check('the content of failed emails can be kept', Settings::get()['keep_failed']);
submit('save', ['section' => 'options', 's_edv_mail' => ['keep_failed' => ''] + fields(screen($options), 'options')]);
check('and no longer be kept', !Settings::get()['keep_failed']);

// A shorter storage time while an email waits, without the question of the script
Settings::save_setup(service_setup());
Settings::update(['queue' => true]);
wp_mail('a@example.test', 'Keep me', 'Text');
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET created_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS),
    ),
);
Flash::take(1);
$to = save('options', ['retention' => '7']);
$html = screen($options, ['shorten' => '7']);
check(
    'the form asks to confirm the number of waiting emails',
    str_ends_with($to, 'page=s-edv-mail-options&shorten=7') &&
        Settings::retention() === 30 &&
        fields($html, 'options')['retention'] === '7' &&
        str_contains($html, 'Delete 1 waiting email without sending it') &&
        preg_match('~type="checkbox" name="s_edv_mail\[retention_confirmed\]" value="1"~', $html) === 1,
    $to,
);
$to = submit('save', [
    'section' => 'options',
    's_edv_mail' => ['retention_confirmed' => '1'] + fields($html, 'options'),
]);
check(
    'with the box ticked the storage time changes',
    str_ends_with($to, 'page=s-edv-mail-options') && Settings::retention() === 7 && Queue::waiting() === 0,
    $to,
);
check(
    'without waiting emails nothing asks',
    !str_contains(screen($options, ['shorten' => '7']), 'waiting email without'),
);
Flash::take(1);
reset_plugin();

// Tools
View::choose(true);
$html = screen($options);
check(
    'experts see the test copy and the delivery feedback',
    state($html, 'Test copy') === 'Live website' &&
        state($html, 'Delivery feedback') === 'Off' &&
        state($html, 'Export and import') === '',
);
check(
    'waiting emails that an import would delete open its card',
    str_ends_with(state(screen($options, ['lost' => '3']), 'Export and import'), '+') &&
        str_contains(screen($options, ['lost' => '3']), 'Delete 3 waiting emails without sending them'),
);
$to = submit('token', ['operation' => 'generate']);
$html = screen($options);
check(
    'a new token is shown once',
    str_ends_with($to, '#s-edv-mail-delivery') &&
        str_ends_with(state($html, 'Delivery feedback'), '+') &&
        str_contains($html, 'New access token') &&
        !str_contains(screen($options), 'New access token'),
);
check(
    'without HTTPS the head names the problem',
    str_starts_with(state($html, 'Delivery feedback'), 'Every report is refused'),
);
$to = submit('export', ['passphrase' => 'short']);
check(
    'a refused export opens its card again',
    str_ends_with($to, 'page=s-edv-mail-options#s-edv-mail-transfer') &&
        str_contains(serialize(Flash::take(1)), 'needs at least'),
    $to,
);
$process = proc_open(
    [
        PHP_BINARY,
        '-d',
        'display_errors=1',
        '-d',
        'error_reporting=-1',
        '-d',
        'sendmail_path=/bin/false',
        __FILE__,
        'export',
    ],
    [1 => ['pipe', 'w']],
    $pipes,
);
$file = (string) stream_get_contents($pipes[1]);
proc_close($process);
$result = Transfer::import($file, PASSPHRASE);
check(
    'the file from the browser opens with the passphrase as it was typed',
    $result === ['state' => 'done', 'notes' => []] &&
        Settings::get()['from'] === 'sender@example.test' &&
        Settings::api()['key'] === 'made-up-key-4711',
    [$result, $file],
);
$to = submit('import', ['page' => Admin::SETUP]);
check(
    'a refused import returns to the setup it came from',
    str_ends_with($to, 'page=s-edv-mail-setup&step=provider#s-edv-mail-settings-file') &&
        str_contains(serialize(Flash::take(1)), 'Choose the settings file first.'),
    $to,
);
$to = submit('import', ['page' => 'users']);
check('and otherwise to the options', str_ends_with($to, 'page=s-edv-mail-options#s-edv-mail-settings-file'), $to);

// The address of the website has changed while sending is off
update_option('s_edv_mail_site', ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
$html = screen($options);
check(
    'marking a test copy asks first, also where the script of the plugin is missing',
    str_contains(
        $html,
        'onclick="return confirm(this.dataset.question)" data-question="Mark this website as a test copy?',
    ),
    $html,
);
check(
    'a changed address opens the card with the question',
    state($html, 'Test copy') === 'Address changed +' &&
        str_contains($html, 'Is this a test copy, or has the website moved?'),
    state($html, 'Test copy'),
);

delete_user_meta(1, 's_edv_mail_view');
finish();
