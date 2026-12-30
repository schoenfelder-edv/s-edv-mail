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
use SchoenfelderEDV\Mail\DnsCheck;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\OAuthFlow;
use SchoenfelderEDV\Mail\Providers;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SetupPage;
use SchoenfelderEDV\Mail\Vault;
use SchoenfelderEDV\Mail\View;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;

// The screens are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

// A started sign-in sets a cookie, which is only possible before the first output.
ob_start();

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
 * A screen of the plugin with its frame, as a document that can be searched.
 */
function screen(string $page, array $query = []): \DOMXPath
{
    $_GET = ['page' => $page] + $query;
    ob_start();
    Admin::render();
    $_GET = [];
    $document = new \DOMDocument();
    // The parser does not know the newer elements of HTML.
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean());
    libxml_clear_errors();
    return new \DOMXPath($document);
}

/**
 * True if the screen has an element for this path.
 */
function has(\DOMXPath $screen, string $path): bool
{
    return $screen->query($path)->length > 0;
}

/**
 * Text of the first element for this path, or an empty string.
 */
function read(\DOMXPath $screen, string $path): string
{
    return trim((string) preg_replace('/\s+/', ' ', (string) $screen->query($path)->item(0)?->textContent));
}

/**
 * The choices of the first field with this name, as value => text.
 */
function choices(\DOMXPath $screen, string $name): array
{
    $choices = [];
    foreach ($screen->query('(//select[@name="' . $name . '"])[1]//option') as $option) {
        $choices[$option->getAttribute('value')] = trim($option->textContent);
    }
    return $choices;
}

/**
 * The fields a browser sends for the form that saves this section, as they are on the screen.
 */
function form(\DOMXPath $screen, string $section): array
{
    $pairs = [];
    $form = '//form[input[@name="section" and @value="' . $section . '"]]';
    foreach (
        $screen->query($form . '//*[(self::input or self::select) and @name and not(ancestor::template)]') as $field
    ) {
        if (in_array($field->getAttribute('type'), ['checkbox', 'submit'], true) && !$field->hasAttribute('checked')) {
            continue;
        }
        $value =
            $field->nodeName === 'select'
                ? (
                    $screen->query('option[@selected]', $field)->item(0) ?? $screen->query('option', $field)->item(0)
                )->getAttribute('value')
                : $field->getAttribute('value');
        $pairs[] = rawurlencode($field->getAttribute('name')) . '=' . rawurlencode($value);
    }
    parse_str(implode('&', $pairs), $fields);
    return $fields;
}

/**
 * Entries for the form of a new connection to a mail server. Server and password are made up.
 */
function spare(array $change = []): array
{
    return $change + [
        'label' => 'Spare',
        'host' => 'spare.example.test',
        'username' => 'spare@example.test',
        'password' => 'made-up-password',
    ];
}

/**
 * Saves the screen with the connections as it is, with these changes, and returns the address it leads to.
 */
function save_connections(array $change = []): string
{
    $fields = form(screen(Admin::CONNECTIONS), 'connections');
    $fields['s_edv_mail'] = array_replace_recursive($fields['s_edv_mail'], $change);
    return submit('save', $fields);
}

const ADD = '//details[summary[normalize-space()="Add a connection"]]';
const TRY_CARD = '//details[@id="s-edv-mail-try"]';

/**
 * Checks the DNS records of the sender domain with these texts instead of real ones and returns the card with the result.
 */
function dns_card(array $texts): \DOMXPath
{
    add_filter('s_edv_mail_dns_texts', $answer = static fn($found, string $name): array => $texts[$name] ?? [], 10, 2);
    DnsCheck::run();
    remove_filter('s_edv_mail_dns_texts', $answer);
    return screen(Admin::OVERVIEW);
}

const MORE = '//details[summary[contains(., "More about the sender")]]';
const TEST_CARD = '//*[@id="s-edv-mail-test"]';
const DNS_CARD = '//details[@id="s-edv-mail-dns"]';

reset_plugin();
wp_set_current_user(1);
View::choose(true);

// The setup on a new website
$screen = screen(Admin::SETUP);
$ways = choices($screen, 's_edv_mail[mailer]');
check(
    'every mail service is offered between the mail server and the web server',
    array_keys($ways) === ['smtp', ...array_keys(Providers::all()), 'webserver'] &&
        $ways['smtp'] === 'SMTP server (mailbox)' &&
        $ways['resend'] === 'Resend (mail service over HTTPS)' &&
        str_starts_with($ways['webserver'], 'Web server without SMTP'),
    $ways,
);
$accounts = ['google' => 'Google account (OAuth 2.0)', 'microsoft' => 'Microsoft account (OAuth 2.0)'];
check(
    'so are the ways to sign in that WordPress supports',
    choices($screen, 's_edv_mail[auth]') ==
        ['password' => 'User name and password', 'none' => 'No sign-in (local relay)'] +
            (Connections::oauth_available() ? $accounts : []),
    choices($screen, 's_edv_mail[auth]'),
);
$titles = [];
foreach ($screen->query('//h2 | //details[contains(@class, "s-edv-mail-card")]/summary') as $title) {
    $titles[] = trim((string) preg_replace('/\s+/', ' ', $title->textContent));
}
$order = array_map(
    static fn(string $name): int => (int) key(
        array_filter($titles, static fn(string $title): bool => str_contains($title, $name)),
    ),
    ['Sending method', 'Sender', 'Test email', 'No mailbox or no sign-in details?'],
);
$sorted = $order;
sort($sorted);
check(
    'method, sender, test and the guide without a mailbox follow each other',
    $order === $sorted && count(array_unique($order)) === 4,
    $titles,
);
check(
    'a screen reader hears the step numbers the texts refer to',
    has($screen, '//h2[contains(., "Sending method")]/span[@class="s-edv-mail-step" and not(@aria-hidden) and .="1"]'),
);
check(
    'the button to save stands in the form below its cards',
    has($screen, '//form[input[@name="section" and @value="setup"]]/p[@class="submit"]//*[@type="submit"]'),
);
check(
    'on a new setup sending starts with the first save',
    (form($screen, 'setup')['s_edv_mail']['enabled'] ?? '') === '1',
);
check(
    'what few websites need is folded up',
    has($screen, MORE . '[not(@open)]//input[@name="s_edv_mail[bounce_to]"]') &&
        str_contains(read($screen, MORE . '/summary'), 'None'),
);

$screen = screen(Admin::SETUP, ['service' => 'brevo']);
check(
    'a service from the address of the page is chosen in advance',
    form($screen, 'setup')['s_edv_mail']['mailer'] === 'brevo',
);
check(
    'an unknown service changes nothing',
    form(screen(Admin::SETUP, ['service' => 'nobody']), 'setup')['s_edv_mail']['mailer'] === Settings::SMTP,
);
Settings::save_setup(service_setup());
$saved_key = '//tr[.//input[@name="s_edv_mail[api_key]"]]//*[normalize-space()="Saved encrypted"]';
check(
    'a saved key does not count for another service',
    has(screen(Admin::SETUP), $saved_key) && !has(screen(Admin::SETUP, ['service' => 'brevo']), $saved_key),
);

// The suggested sender and a saved connection as the main one
reset_plugin();
$from = static fn(): string => form(screen(Admin::SETUP), 'setup')['s_edv_mail']['from'];
$suggested = [];
foreach (['https://www.shop.example.test', 'http://localhost'] as $home) {
    add_filter('pre_option_home', $own = static fn(): string => $home);
    $suggested[] = $from();
    remove_filter('pre_option_home', $own);
}
Settings::update(['username' => 'user@example.test']);
$suggested[] = $from();
check(
    'the suggested sender is that of WordPress, without a domain the administrator, and the mailbox where it is known',
    $suggested === ['wordpress@shop.example.test', get_option('admin_email'), 'user@example.test'],
    $suggested,
);
reset_plugin();
Settings::save_setup(service_setup());
$choices = '//select[@name="s_edv_mail[mailer]"]/option[starts-with(@value, "saved:")]';
$before = has(screen(Admin::SETUP), $choices);
save_connections(['new' => spare()]);
Flash::take(1);
add_filter(
    's_edv_mail_connections',
    $relay = static fn(array $connections): array => $connections + [
        'relay' => ['label' => 'Relay', 'host' => 'relay.example.test', 'auth' => 'none'],
    ],
);
$screen = screen(Admin::SETUP);
remove_filter('s_edv_mail_connections', $relay);
check(
    'a saved connection can become the main one, one from code cannot',
    !$before &&
        $screen->query($choices)->length === 1 &&
        has($screen, $choices . '[@value="saved:spare" and .="Saved connection: Spare"]'),
    read($screen, '//select[@name="s_edv_mail[mailer]"]'),
);

// The script takes the mark off a saved password or key as soon as the field it belongs to changes.
$script = (string) file_get_contents(dirname(PLUGIN_FILE) . '/assets/admin.js');
preg_match_all("/\['(\w+)', '(\w+)'\]/", $script, $pairs);
$owners = array_combine($pairs[1], $pairs[2]);
$missing = [];
foreach ([Admin::SETUP, Admin::CONNECTIONS] as $page) {
    $screen = screen($page);
    foreach ($screen->query('//table//input[@type="password"]') as $input) {
        preg_match('/^(.+)\[(\w+)\]$/', $input->getAttribute('name'), $name);
        $owner = $name[1] . '[' . ($owners[$name[2]] ?? '') . ']';
        if (!has($screen, '//table[.//input[@name="' . $name[0] . '"]]//*[@name="' . $owner . '"]')) {
            $missing[] = $name[0];
        }
    }
}
check('the script knows what every password and key of a connection belongs to', $missing === [], $missing);

// Rules after a change of the main connection
reset_plugin();
Settings::save_setup(server_setup());
$promote = static function (string $key): string {
    Connections::$promoted = [];
    submit('save', ['section' => 'setup', 's_edv_mail' => ['mailer' => 'saved:' . $key] + server_setup()]);
    return implode(' ', array_column(Flash::take(1), 'message'));
};
save_connections(['new' => spare()]);
Flash::take(1);
$notes = [$promote('spare')];
Connections::save(['routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'smtp-example-test']]]);
$notes[] = $promote('smtp-example-test');
$notes[] = $promote('spare-example-test');
check(
    'the rules that send through another connection after the change are named',
    !str_contains($notes[0], 'rule') &&
        str_contains($notes[1], '1 routing rule leads to the main connection') &&
        str_contains($notes[1], 'now sends through “smtp.example.test”') &&
        str_contains($notes[2], 'now sends through “spare.example.test”'),
    $notes,
);

// The setup of a website that sends
reset_plugin();
Settings::save_setup(['reply_to' => 'office@example.test', 'bounce_to' => 'bounces@example.test'] + server_setup());
$screen = screen(Admin::SETUP);
check(
    'the folded line names what is set',
    str_contains(
        read($screen, MORE . '/summary'),
        'Replies to office@example.test · Undeliverable emails to bounces@example.test',
    ) && has($screen, MORE . '[not(@open)]'),
    read($screen, MORE . '/summary'),
);
$before = Settings::get();
submit('save', form($screen, 'setup'));
check(
    'saving the unchanged setup keeps everything',
    Settings::get() === $before,
    array_diff_assoc(array_map('serialize', Settings::get()), array_map('serialize', $before)),
);
Flash::take(1);
$fields = form($screen, 'setup');
$fields['s_edv_mail']['password'] = 'another-made-up-password';
$address = submit('save', $fields);
$screen = screen(Admin::SETUP);
check(
    'after a change the notice stands at the form of the test',
    str_ends_with($address, 'page=s-edv-mail-setup#s-edv-mail-test') &&
        has($screen, TEST_CARD . '//*[contains(@class, "s-edv-mail-flash") and contains(., "Now send a test email")]'),
    $address,
);
$fields = form($screen, 'setup');
$fields['s_edv_mail']['bcc'] = 'no address';
submit('save', $fields);
$screen = screen(Admin::SETUP);
check(
    'a refused entry in the folded line is in sight',
    has($screen, MORE . '[@open]//input[@name="s_edv_mail[bcc]" and @value="no address"]'),
    read($screen, MORE . '/summary'),
);

// The test email of the setup
no_answer();
$address = submit('test_mail', ['to' => 'reader@example.test']);
$screen = screen(Admin::SETUP);
check(
    'a failed test is explained at the form of the test',
    str_ends_with($address, 'page=s-edv-mail-setup#s-edv-mail-test') &&
        has($screen, TEST_CARD . '//*[contains(@class, "notice-error")]'),
    $address,
);
$address = submit('test_mail', ['to' => 'no address']);
$screen = screen(Admin::SETUP);
check(
    'so is an address that cannot be used',
    str_ends_with($address, '#s-edv-mail-test') &&
        has($screen, TEST_CARD . '//*[contains(@class, "notice-error")]') &&
        has($screen, TEST_CARD . '//input[@name="to" and @value="no address"]'),
    $address,
);
foreach (
    ['reader@example.test' => 'after a failed test', 'no address' => 'after an address that cannot be used'] as $to => $when
) {
    $address = submit('test_mail', ['to' => $to, 'page' => Admin::OVERVIEW, 'setup' => '1']);
    $screen = screen(Admin::OVERVIEW, ['step' => 'test', 'setup' => '1']);
    check(
        'the overview shows the reason ' . $when,
        str_contains($address, 'page=s-edv-mail&step=test&setup=1') &&
            has($screen, '//*[contains(@class, "s-edv-mail-flash") and contains(@class, "notice-error")]'),
        $address,
    );
}
Settings::save_setup(service_setup());
answer(200, ['id' => 'test-1']);
$address = submit('test_mail', ['to' => 'reader@example.test']);
check(
    'an accepted test leads to the question whether it arrived',
    str_contains($address, 'page=s-edv-mail&step=sent&setup=1') && Flash::take(1) === [],
    $address,
);
check(
    'the question is asked there',
    str_contains(read(screen(Admin::OVERVIEW, ['step' => 'sent', 'setup' => '1']), '//body'), 'Yes, it arrived'),
);

// The settings of another mail plugin and a mail service instead of a mailbox, in both views
foreach (
    ['page=s-edv-mail-setup#s-edv-mail-test' => true, 'page=s-edv-mail-setup&step=test#s-edv-mail-now' => false] as $expected => $expert
) {
    reset_plugin();
    View::choose($expert);
    update_option('postman_options', [
        'transport_type' => 'smtp',
        'hostname' => 'smtp.example.test',
        'port' => 587,
        'enc_type' => 'tls',
        'auth_type' => 'login',
        'basic_auth_username' => 'user@example.test',
        'basic_auth_password' => base64_encode('made-up-password'),
        'sender_email' => 'sender@example.test',
        'sender_name' => 'Tests',
    ]);
    $address = submit('takeover', ['plugin' => 'post-smtp']);
    check(
        'settings taken over lead to the test, ' . ($expert ? 'expert' : 'simple') . ' view',
        str_ends_with($address, $expected) && Settings::enabled(),
        $address,
    );
    delete_option('postman_options');
    reset_plugin();
    Flash::take(1);
    $link =
        screen(Admin::SETUP)
            ->query('//details[@id="s-edv-mail-no-access"]//a[contains(@href, "service=brevo")]/@href')
            ->item(0)?->nodeValue ?? '';
    $target = (string) wp_parse_url($link, PHP_URL_FRAGMENT);
    check(
        'the link to a mail service has a target, ' . ($expert ? 'expert' : 'simple') . ' view',
        $target !== '' && has(screen(Admin::SETUP, ['service' => 'brevo']), '//*[@id="' . $target . '"]'),
        $link,
    );
}
View::choose(true);
$notes = [];
foreach (['sender@example.test', 'büro@example.test'] as $from) {
    reset_plugin();
    update_option('postman_options', [
        'transport_type' => 'smtp',
        'hostname' => 'smtp.example.test',
        'port' => 587,
        'enc_type' => 'tls',
        'auth_type' => 'login',
        'basic_auth_username' => 'user@example.test',
        'sender_email' => $from,
    ]);
    submit('takeover', ['plugin' => 'post-smtp']);
    $notes[] = implode(' ', array_column(Flash::take(1), 'message'));
}
delete_option('postman_options');
check(
    'without a readable password the sender only counts as imported if it was',
    str_starts_with($notes[0], 'Server and sender were imported') &&
        str_starts_with($notes[1], 'The settings are saved. Sending stays off'),
    $notes,
);

// The DNS records
reset_plugin();
Settings::save_setup(server_setup());
check(
    'without a check the card with the records says so',
    has(screen(Admin::OVERVIEW), DNS_CARD . '[not(@open)]') && SetupPage::dns_state() === ['Not checked', false],
    SetupPage::dns_state(),
);
$screen = dns_card(['example.test' => ['v=spf1 -all'], '_dmarc.example.test' => ['v=DMARC1; p=reject']]);
check(
    'a record that keeps emails out stands open and is named as such',
    has($screen, DNS_CARD . '[@open]//*[contains(@class, "is-bad")]') &&
        SetupPage::dns_state() === ['Must be changed', true],
    SetupPage::dns_state(),
);
$screen = dns_card(['example.test' => ['v=spf1 include:_spf.example.test ~all']]);
check(
    'a record to improve stands open without alarm',
    has($screen, DNS_CARD . '[@open]') &&
        !has($screen, DNS_CARD . '//*[contains(@class, "is-bad")]') &&
        SetupPage::dns_state() === ['Can be improved', false],
    SetupPage::dns_state(),
);
$last = get_transient('s_edv_mail_dns_result');
set_transient(
    's_edv_mail_dns_result',
    ['rows' => [['name' => 'SPF', 'state' => 'open', 'text' => 'No answer']]] + $last,
);
check(
    'without an answer of the name server nothing is called fine',
    SetupPage::dns_state() === ['Could not be checked', false] &&
        has(screen(Admin::OVERVIEW), DNS_CARD . '[not(@open)]'),
    SetupPage::dns_state(),
);

// The sign-in with an account
reset_plugin();
Settings::save_setup(
    [
        'host' => 'smtp.office365.com',
        'auth' => 'microsoft',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => 'made-up-secret',
        'oauth_tenant' => 'common',
    ] + server_setup(),
);
Flash::take(1);
$turn_on = '//form[input[@name="operation" and @value="connect"]]//input[@name="turn_on" and @checked]';
check(
    'connecting the account turns sending on unless the box is cleared',
    !Connections::oauth_available() || has(screen(Admin::SETUP), $turn_on),
);
if (Connections::oauth_available()) {
    foreach (['1' => true, '' => false] as $box => $expected) {
        $address = submit('oauth', ['operation' => 'connect', 'turn_on' => (string) $box]);
        parse_str((string) wp_parse_url($address, PHP_URL_QUERY), $query);
        $started = get_transient('s_edv_mail_oauth_' . hash('sha256', $query['state'] ?? ''));
        check(
            'the box decides about it: ' . ($expected ? 'on' : 'off'),
            ($started['turn_on'] ?? null) === $expected,
            $address,
        );
    }
    $address = submit('save', [
        'section' => 'setup',
        'guided' => '1',
        'connect' => '1',
        's_edv_mail' => [
            'provider' => 'microsoft',
            'auth' => 'microsoft',
            'from' => 'sender@example.test',
            'oauth_client_id' => 'client-2',
            'oauth_client_secret' => 'made-up-secret',
            'oauth_tenant' => 'common',
        ],
    ]);
    parse_str((string) wp_parse_url($address, PHP_URL_QUERY), $query);
    $started = get_transient('s_edv_mail_oauth_' . hash('sha256', $query['state'] ?? ''));
    check(
        'a save in the guide leads on to the sign-in and turns sending on afterwards',
        ($started['turn_on'] ?? null) === true,
        $address,
    );
    Flash::take(1);
}
$_GET = ['state' => str_repeat('a', 64), 'code' => 'code'];
$address = submit('oauth_return', []);
$_GET = [];
check(
    'a sign-in that is no longer valid leads back with a message',
    str_ends_with($address, 'page=s-edv-mail-setup') &&
        array_column(Flash::take(1), 'message') === [OAuthFlow::expired()],
    $address,
);
add_filter('pre_option_permalink_structure', '__return_empty_string');
foreach (['Microsoft' => true, 'Google' => false] as $provider => $warned) {
    ob_start();
    SetupPage::redirect_row($warned);
    $row = (string) ob_get_clean();
    check(
        "the redirect address warns about a question mark, $provider",
        str_contains(OAuthFlow::redirect_uri(), '?') &&
            str_contains($row, 'question mark') === $warned &&
            str_contains($row, 's-edv-mail/v1/oauth'),
        $row,
    );
}
remove_filter('pre_option_permalink_structure', '__return_empty_string');

reset_plugin();
Settings::save_setup(server_setup());

// The first additional connection
$screen = screen(Admin::CONNECTIONS);
check(
    'the main connection stands first in the list',
    str_contains(read($screen, '//*[contains(@class, "s-edv-mail-fixed")]'), 'smtp.example.test · sender@example.test'),
);
check(
    'without a second connection the form for it is open and nothing else is offered',
    has($screen, ADD . '[@open]') &&
        !has($screen, '//*[@name="s_edv_mail[backup]"]') &&
        !has($screen, '//table[contains(@class, "s-edv-mail-rules")]') &&
        !has($screen, TRY_CARD),
);
check(
    'the box for the backup connection is ticked in advance',
    (form($screen, 'connections')['s_edv_mail']['new']['backup'] ?? '') === '1',
);
$address = save_connections();
check('the empty form adds nothing', Connections::stored() === [] && !str_contains($address, 'via='), $address);
Flash::take(1);

$address = save_connections(['new' => spare(['password' => ''])]);
$kept = (string) wp_json_encode(get_transient(Actions::REFUSED . '1'));
$screen = screen(Admin::CONNECTIONS);
$new = form($screen, 'connections')['s_edv_mail']['new'];
check(
    'a refused connection comes back into its open form',
    Connections::stored() === [] &&
        has($screen, ADD . '[@open]') &&
        $new['host'] === 'spare.example.test' &&
        $new['username'] === 'spare@example.test' &&
        $new['backup'] === '1',
    $new,
);
check('its password is not kept', !str_contains($kept, 'password":'), $kept);
check(
    'the entries come back once',
    form(screen(Admin::CONNECTIONS), 'connections')['s_edv_mail']['new']['host'] === '',
);

$address = save_connections(['new' => spare()]);
check(
    'one save adds the connection as backup and leads to its test',
    Settings::get()['backup'] === 'spare' && str_ends_with($address, '&via=spare#s-edv-mail-try'),
    $address,
);
$screen = screen(Admin::CONNECTIONS, ['via' => 'spare']);
check(
    'the test is open with the new connection and the message',
    has($screen, TRY_CARD . '[@open]//option[@value="spare" and @selected]') &&
        has($screen, TRY_CARD . '//*[contains(@class, "s-edv-mail-flash")]'),
);
check(
    'a line tells what the connection is used for',
    str_contains(
        read($screen, '//details[contains(., "spare.example.test")]/summary'),
        'Spare Backup connection spare.example.test',
    ),
    read($screen, '//details/summary'),
);
check(
    'the form for another one is folded and no backup is ticked',
    has($screen, ADD . '[not(@open)]') && !isset(form($screen, 'connections')['s_edv_mail']['new']['backup']),
);

// Trying the connection
no_answer();
$address = submit('test_mail', ['to' => 'reader@example.test, second@example.test', 'via' => 'spare']);
$screen = screen(Admin::CONNECTIONS, ['via' => 'spare']);
check(
    'the result of the test stands next to its form',
    str_contains($address, 'via=spare#s-edv-mail-try') &&
        has($screen, TRY_CARD . '//*[contains(@class, "notice-error")]'),
    $address,
);
$address = submit('test_mail', ['to' => 'reader@example.test', 'via' => 'nobody']);
check(
    'an unknown connection is refused at the top of the screen',
    !str_contains($address, 'via=') &&
        str_contains(serialize(Flash::take(1)), 'There is no connection with this name.'),
    $address,
);

// Saving keeps what is not changed
Alerts::save(['email' => 'office@example.test', 'email_connection' => 'spare']);
save_connections(['routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'spare']]]);
save_connections([
    'routes' => [1 => ['type' => 'domain', 'pattern' => 'no domain', 'connection' => Connections::PRIMARY]],
]);
$notes = serialize(Flash::take(1));
check(
    'a rule that cannot match is saved and explained',
    count(Settings::get()['routes']) === 2 &&
        str_contains($notes, 'Rule 2: ') &&
        str_contains($notes, 'Settings saved.'),
    $notes,
);
$screen = screen(Admin::CONNECTIONS);
$problem = '//*[contains(@class, "s-edv-mail-rule-problem")]';
check(
    'the problem of a rule belongs to its value',
    $screen->query($problem)->length === 1 &&
        has(
            $screen,
            '//input[@value="no domain" and contains(@aria-describedby, "' .
                $screen->evaluate('string(' . $problem . '/@id)') .
                '")]',
        ),
);
check(
    'the line counts the rules and names the alerts',
    str_contains(
        read($screen, '//details[contains(., "spare.example.test")]/summary'),
        'Spare Backup connection 1 rule Alerts',
    ),
    read($screen, '//details/summary'),
);
check(
    'the rules end with one empty row and a template for more',
    $screen->query('//table[contains(@class, "s-edv-mail-rules")]/tbody/tr')->length === 3 &&
        has($screen, '//template//*[@name="s_edv_mail[routes][__index__][pattern]"]'),
);
$before = [Settings::get()['backup'], Settings::get()['routes'], Connections::stored()];
save_connections(['new' => ['backup' => '1']]);
check(
    'saving the unchanged screen keeps everything, also with the box ticked',
    [Settings::get()['backup'], Settings::get()['routes'], Connections::stored()] === $before,
    Settings::get()['routes'],
);

add_filter(
    's_edv_mail_connections',
    $relay = static fn(array $connections): array => $connections + [
        'relay' => ['label' => 'Relay', 'host' => 'relay.example.test', 'auth' => 'none'],
    ],
);
save_connections(['backup' => 'relay', 'routes' => [['connection' => 'relay']]]);
remove_filter('s_edv_mail_connections', $relay);
$before = [Settings::get()['backup'], Settings::get()['routes']];
$screen = screen(Admin::CONNECTIONS);
save_connections();
check(
    'a chosen connection from code that is off at the moment is kept and named',
    $before[0] === 'relay' &&
        [Settings::get()['backup'], Settings::get()['routes']] === $before &&
        read($screen, '//select[@name="s_edv_mail[backup]"]/option[@selected]') === 'relay (no longer available)',
    Settings::get()['routes'],
);

save_connections(['backup' => '', 'connections' => ['spare' => ['delete' => '1']], 'routes' => [['pattern' => '']]]);
$screen = screen(Admin::CONNECTIONS);
save_connections();
check(
    'a rule for the main connection stays without a second connection',
    Connections::stored() === [] &&
        count(Settings::get()['routes']) === 1 &&
        has($screen, '//table[contains(@class, "s-edv-mail-rules")]'),
    Settings::get()['routes'],
);

// Two connections with the same name
save_connections(['new' => spare(['label' => ''])]);
save_connections(['new' => spare(['label' => '', 'username' => 'second@example.test'])]);
$screen = screen(Admin::CONNECTIONS);
$names = array_slice(choices($screen, 's_edv_mail[backup]'), 1);
$lines = array_map(
    static fn(string $name): bool => has($screen, '//details/summary[contains(., "' . $name . '")]'),
    $names,
);
check(
    'the lists show two connections with the same name with their keys',
    $names === [
        'spare-example-test' => 'spare.example.test (spare-example-test)',
        'spare-example-test-2' => 'spare.example.test (spare-example-test-2)',
    ] &&
        $lines === ['spare-example-test' => true, 'spare-example-test-2' => true] &&
        has(
            $screen,
            '//input[@name="s_edv_mail[connections][spare-example-test][label]"][@value="spare.example.test"]',
        ),
    [$names, $lines],
);
check(
    'so does the choice of the main connection',
    in_array(
        'Saved connection: spare.example.test (spare-example-test-2)',
        choices(screen(Admin::SETUP), 's_edv_mail[mailer]'),
        true,
    ),
    choices(screen(Admin::SETUP), 's_edv_mail[mailer]'),
);
save_connections([
    'connections' => ['spare-example-test' => ['delete' => '1'], 'spare-example-test-2' => ['delete' => '1']],
]);
Flash::take(1);

// Trying the rules
$address = submit('route', ['to' => 'reader@example.test', 'subject' => 'Hello', 'from' => '', 'source' => '']);
$screen = screen(Admin::CONNECTIONS);
$route = '//details[@id="s-edv-mail-route"]';
check(
    'the way of an email is shown in the open card with what was tried',
    str_ends_with($address, '#s-edv-mail-route') &&
        has($screen, $route . '[@open]//*[contains(@class, "s-edv-mail-flash")]') &&
        has($screen, $route . '//input[@name="subject" and @value="Hello"]'),
    $address,
);
check('afterwards the card is folded again', has(screen(Admin::CONNECTIONS), $route . '[not(@open)]'));

save_connections(['routes' => [['pattern' => '']]]);
Admin::notice('info', 'Result of the try', [], 'route');
$screen = screen(Admin::CONNECTIONS);
check(
    'without the card for the rules its result still shows',
    !has($screen, $route) &&
        has($screen, '//*[contains(@class, "s-edv-mail-flash") and contains(., "Result of the try")]'),
);

// What the database does not store is not reported as done
$refuse = static fn($query) => preg_match(
    '/^\s*UPDATE.*option_name[`\s=\']+' . Settings::OPTION . "'/s",
    (string) $query,
) === 1
    ? 'SELECT id FROM missing_table'
    : $query;
$refused = static function (callable $do) use ($refuse) {
    Flash::take(1);
    add_filter('query', $refuse);
    $GLOBALS['wpdb']->suppress_errors(true);
    try {
        return $do();
    } finally {
        $GLOBALS['wpdb']->suppress_errors(false);
        remove_filter('query', $refuse);
    }
};
$refused(static fn(): string => submit('save', ['section' => 'off']));
$text = read(screen(Admin::SETUP), '//body');
check(
    'sending that could not be turned off is still on, and the screen says so',
    Settings::enabled() && str_contains($text, 'Nothing was changed') && !str_contains($text, 'Sending is off.'),
    $text,
);
$before = Alerts::stored();
$keep = Settings::get()['keep_failed'] ? [] : ['keep_failed' => '1'];
$refused(static fn(): string => submit('save', ['section' => 'care', 'alert_to' => 'new@example.test'] + $keep));
check(
    'the last question of the setup stores both answers or none',
    Alerts::stored() === $before && Settings::get()['keep_failed'] === ($keep === []),
    [Alerts::stored(), Settings::get()['keep_failed']],
);
Flash::take(1);

Settings::update(['enabled' => false]);
$address = save_connections(['new' => spare()]);
check(
    'while sending is off a new connection does not lead to a test',
    isset(Connections::stored()['spare']) && !str_contains($address, 'via='),
    $address,
);
Flash::take(1);

// What is typed loses its markup before it is used or kept for the next screen. Passwords, keys and percent signs stay.
$markup = '<<B onclick="x()">Shop</b><script>alert(1)</script>';
$kept = static fn(string $name): string => serialize(get_transient($name . get_current_user_id()));
reset_plugin();
submit('save', [
    'section' => 'setup',
    's_edv_mail' =>
        ['from' => 'nobody', 'from_name' => $markup, 'username' => $markup, 'host' => $markup] + server_setup(),
]);
$form = $kept('s_edv_mail_form_');
check(
    'a refused setup comes back without markup',
    str_contains($form, 'nobody') && str_contains($form, 'Shop') && !str_contains($form, '<'),
    $form,
);
Flash::take_form(1);
Settings::save_setup(server_setup());
submit('save', [
    'section' => 'connections',
    's_edv_mail' => ['new' => spare(['label' => $markup, 'from' => 'nobody', 'username' => $markup])],
]);
$form = $kept(Actions::REFUSED);
check(
    'so does a refused connection',
    str_contains($form, 'nobody') && str_contains($form, 'Shop') && !str_contains($form, '<'),
    $form,
);
delete_transient(Actions::REFUSED . 1);
submit('backup', ['to' => 'nobody', 's_edv_mail' => ['provider' => 'smtp', 'from' => $markup, 'username' => $markup]]);
$form = $kept(Actions::BACKUP);
check('and a refused backup connection', str_contains($form, 'Shop') && !str_contains($form, '<'), $form);
delete_transient(Actions::BACKUP . 1);
Flash::take(1);

// sanitize_text_field() would change every one of these values.
$typed = ' made-up \\ <pass> %41 word ';
$emails = array_combine(
    ['reply_to', 'bcc', 'bounce_to', 'email_to', 'summary_to'],
    [
        'reply%ab@example.test',
        'copy%ab@example.test',
        'back%ab@example.test',
        'alert%ab@example.test',
        'week%ab@example.test',
    ],
);
submit('save', [
    'section' => 'setup',
    's_edv_mail' => ['username' => 'user<42%fa', 'password' => $typed] + $emails + server_setup(),
]);
submit('save', ['section' => 'options', 's_edv_mail' => $emails]);
save_connections([
    'new' => spare(['username' => 'A>B%fa', 'password' => $typed]),
    'routes' => [
        ['type' => 'subject', 'pattern' => '50%ab today', 'connection' => Connections::PRIMARY],
        ['type' => 'body', 'pattern' => '<div id="shop">', 'connection' => Connections::PRIMARY],
    ],
]);
$settings = Settings::get();
$spare = Connections::all()['spare'] ?? [];
$names = ['reply_to' => '', 'bcc' => '', 'bounce_to' => '', 'summary_to' => ''];
check(
    'passwords, sign-in names, addresses and rules are stored as typed',
    [Settings::password(), $settings['username']] === [$typed, 'user<42%fa'] &&
        [$spare['password'] ?? '', $spare['username'] ?? ''] === [$typed, 'A>B%fa'] &&
        array_intersect_key($settings, $names) == array_intersect_key($emails, $names) &&
        array_column($settings['routes'], 'pattern') === ['50%ab today', '<div id="shop">'],
    [$settings, $spare],
);
// Stored without the form, as the version before did it.
Settings::save_setup(['username' => 'user<42%fa'] + server_setup());
Connections::save(['connections' => ['spare' => spare(['username' => 'A>B%fa'])]]);
$before = [Settings::get(), Connections::stored()];
submit('save', form(screen(Admin::SETUP), 'setup'));
save_connections();
check(
    'saving both screens unchanged keeps every sign-in name',
    [$before[0]['username'], $before[1]['spare']['username'] ?? ''] === ['user<42%fa', 'A>B%fa'] &&
        [Settings::get(), Connections::stored()] === $before,
    [$before, Settings::get(), Connections::stored()],
);
$fields = ['provider' => 'smtp', 'username' => 'guide<42%fa', 'password' => $typed] + server_setup();
submit('save', ['section' => 'setup', 'guided' => '1', 's_edv_mail' => $fields]);
check('so does the simple view', Settings::get()['username'] === 'guide<42%fa', Settings::get()['username']);
submit('save', [
    'section' => 'setup',
    's_edv_mail' => ['from' => 'nobody', 'username' => 'user<42%fa'] + server_setup(),
]);
$form = $kept('s_edv_mail_form_');
check('a refused setup comes back with the name as typed', str_contains($form, '"user<42%fa"'), $form);
Flash::take_form(1);
$address = 'https://hooks.example.test/run?sp=%2Ftriggers%2Fmanual%2Frun&sig=a%2Bb';
$sms = ['sms_account' => 'AC' . str_repeat('a', 32), 'sms_from' => '+491234567', 'sms_to' => '+491234568'];
submit('save', [
    'section' => 'alerts',
    's_edv_mail' =>
        array_fill_keys(['slack_url', 'teams_url', 'discord_url', 'webhook_url'], $address) + [
            'webhook_token' => 'made<b>up',
            'telegram_token' => '123456789:' . str_repeat('A', 35) . '%41',
        ] + ['sms_token' => $typed] +
        $sms +
        $emails,
]);
$stored = Alerts::stored();
$addresses = [$stored['slack'], $stored['teams'], $stored['discord'], $stored['webhook']['url']];
check(
    'so are the addresses and the token of the alert channels',
    array_unique(array_map([Vault::class, 'unlock'], $addresses)) === [$address] &&
        Vault::unlock($stored['sms']['token']) === $typed &&
        $stored['email']['to'] === $emails['email_to'],
    $stored,
);
check(
    'a token with a wrong character is refused instead of changed',
    $stored['webhook']['token'] === '' && $stored['telegram']['token'] === '',
    $stored,
);
if (Connections::oauth_available()) {
    submit('save', [
        'section' => 'setup',
        's_edv_mail' =>
            ['host' => 'smtp.office365.com', 'auth' => 'microsoft', 'oauth_tenant' => 'common'] + [
                'oauth_client_id' => 'client-1',
                'oauth_client_secret' => $typed,
            ] +
            server_setup(),
    ]);
    check(
        'the client secret is stored as typed',
        Vault::unlock((string) Settings::get()['oauth_client_secret']) === $typed,
        Settings::get(),
    );
}
submit('save', [
    'section' => 'setup',
    's_edv_mail' => ['mailer' => 'mailjet', 'api_key' => trim($typed), 'api_secret' => trim($typed)] + service_setup(),
]);
$settings = Settings::get();
check(
    'so are the keys of a mail service',
    [Vault::unlock($settings['api_key']), Vault::unlock($settings['api_secret'])] === [trim($typed), trim($typed)],
    $settings,
);
Settings::save_setup(server_setup());
submit('save', [
    'section' => 'setup',
    's_edv_mail' =>
        ['host' => '<other.example.test>', 'from' => '<other@example.test>', 'username' => '<other@example.test>'] +
        server_setup(),
]);
check(
    'a server and an address in angle brackets are not taken for an empty field',
    [Settings::get()['host'], Settings::get()['from'], Settings::get()['username']] === [
        'other.example.test',
        'other@example.test',
        'other@example.test',
    ],
    [Settings::get()['host'], Settings::get()['from'], Settings::get()['username']],
);
$named = 'Name<info@example.test>';
$server = 'Name<mail.example.test>';
$complete = ['port' => 587, 'encryption' => 'tls', 'auth' => 'password'];
$refused = [
    ['setup', ['host' => $server] + server_setup()],
    ['setup', ['port' => '25<587>'] + server_setup()],
    ['setup', ['from' => $named] + server_setup()],
    ['setup', ['reply_to' => $named] + server_setup()],
    ['setup', ['bcc' => $named] + server_setup()],
    ['setup', ['bounce_to' => $named] + server_setup()],
    ['setup', ['bounce_to' => '<>'] + server_setup()],
    ['setup', ['bounce_to' => '< >'] + server_setup()],
    ['setup', ['mailer' => 'mailgun', 'api_domain' => $server] + service_setup()],
    ['connections', ['new' => spare(['host' => $server] + $complete)]],
    ['connections', ['new' => spare(['from' => $named] + $complete)]],
    ['options', ['summary_to' => $named]],
    ['alerts', ['email_to' => $named] + $sms],
    ['alerts', ['slack_url' => 'Name<https://hooks.example.test/other>'] + $sms + $emails],
    ['alerts', ['slack_url' => '<https://hooks.example.test/other>,'] + $sms + $emails],
    ['alerts', ['sms_to' => '+49123456<9>'] + $sms + $emails],
    ['alerts', ['sms_from' => '+49123%4567'] + $sms + $emails],
    ['alerts', ['telegram_chat' => '@other%20'] + $sms + $emails],
];
$stored = static fn(): array => [
    array_intersect_key(
        Settings::get(),
        ['mailer' => '', 'host' => '', 'port' => '', 'from' => '', 'api_domain' => ''] + $names,
    ),
    Connections::stored(),
    Vault::unlock(Alerts::stored()['slack']),
    array_diff_key(Alerts::stored()['sms'], ['token' => '']),
    [Alerts::stored()['email']['to'], Alerts::stored()['telegram']['chat']],
];
$before = $stored();
$changed = [];
foreach ($refused as [$section, $fields]) {
    submit('save', ['section' => $section, 's_edv_mail' => $fields]);
    if ($stored() !== $before) {
        $changed[] = [$fields, $stored()];
    }
}
check(
    'an address, a number or a server with a part in brackets is refused and does not become another one',
    $changed === [],
    $changed,
);
Flash::take_form(1);
delete_transient(Actions::REFUSED . 1);
submit('save', [
    'section' => 'setup',
    's_edv_mail' =>
        ['from' => 'nobody', 'username' => "<\nb onclick=x>", 'from_name' => "<\x0bb>Shop"] + server_setup(),
]);
$form = $kept('s_edv_mail_form_');
check('a control character does not hide markup', str_contains($form, 'nobody') && !str_contains($form, '<'), $form);
Flash::take_form(1);
Flash::take(1);

finish();
