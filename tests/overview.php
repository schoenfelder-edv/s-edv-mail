<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use SchoenfelderEDV\Mail\Tests\Zone;

/**
 * Answers every DNS lookup of the plugin from the zone of this test. Only mail servers are known there.
 */
function dns_get_record(string $name, int $type): array
{
    $servers = $type === DNS_MX ? Zone::$servers[rtrim($name, '.')] ?? [] : [];
    return array_map(static fn(string $server): array => ['type' => 'MX', 'target' => $server], $servers);
}

/**
 * Keeps a cookie of the plugin for this test, because PHP cannot send one on the command line.
 */
function setcookie(string $name, string $value): bool
{
    $_COOKIE[$name] = $value;
    return true;
}

/**
 * Lets the plugin believe that this website belongs to a network while the test asks for it.
 */
function is_multisite(): bool
{
    return Zone::$network || \is_multisite();
}

/**
 * Only a network has this function. The test never leaves its website.
 */
function ms_is_switched(): bool
{
    return false;
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Admin;
use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\DnsCheck;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\GuidePage;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\OAuthFlow;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\View;

// The screens are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

// The sign-in sends its fields as a list, the tests note the body of a request as text.
add_filter(
    'http_request_args',
    static fn(array $arguments): array => is_array($arguments['body'] ?? null)
        ? ['body' => http_build_query($arguments['body'])] + $arguments
        : $arguments,
);

/**
 * The mail servers of this test, by domain, and whether the website counts as part of a network.
 */
final class Zone
{
    public static bool $network = false;
    public static array $servers = [
        'hosted.example.test' => ['mx1.agenturserver.de'],
        'customer.example.test' => ['www321.your-server.de'],
        'own-server.example.test' => ['static.1.2.3.4.clients.your-server.de'],
        'second.example.test' => ['backup.example.test', 'w0123abc.kasserver.com'],
        'abroad.example.test' => ['mx00.ionos.com'],
    ];
}

/**
 * Runs a form handler with these fields and a valid nonce and returns the address it leads to, without the path.
 */
function submit(string $handler, array $fields): string
{
    $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_' . $handler);
    $_POST = wp_slash($fields);
    try {
        Actions::$handler();
    } catch (\RuntimeException $redirect) {
        return (string) substr((string) strrchr($redirect->getMessage(), '?'), 1);
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
}

/**
 * A screen of the plugin with its frame, for the query of this address.
 */
function screen(string $query): string
{
    parse_str(explode('#', $query)[0], $_GET);
    ob_start();
    Admin::render();
    $_GET = [];
    return (string) ob_get_clean();
}

/**
 * Saves the short form of the setup.
 */
function guide(array $fields): string
{
    return submit('save', ['section' => 'setup', 'guided' => '1', 's_edv_mail' => $fields]);
}

/**
 * True if these texts stand on the screen in this order.
 */
function in_order(string $html, array $texts): bool
{
    $places = array_map(static fn(string $text) => strpos($html, $text), $texts);
    $sorted = $places;
    sort($sorted);
    return !in_array(false, $places, true) && $places === $sorted;
}

$setup = 'page=' . Admin::SETUP;
$overview = 'page=' . Admin::OVERVIEW;
$now = '#' . GuidePage::NOW;
reset_plugin();
wp_set_current_user(1);
delete_user_meta(1, 's_edv_mail_view');
foreach ([Actions::TEST_TO, Actions::TESTED, Actions::BACKUP] as $name) {
    delete_transient($name . '1');
}

// Finding the provider
check(
    'a hosting company is found by its mail server',
    GuidePage::detect('a@hosted.example.test') === ['provider' => 'mittwald'] &&
        GuidePage::detect('a@customer.example.test') === ['provider' => 'hetzner'],
);
check(
    'a server that a customer runs is no mail server of the hosting company',
    GuidePage::detect('a@own-server.example.test') === [],
);
check('a similar name is not enough', GuidePage::detect('a@notgmx.de.example.test') === []);
check('a contract abroad does not get the German server', GuidePage::detect('a@abroad.example.test') === []);
$found = GuidePage::detect('a@second.example.test');
check(
    'the receiving server is used where it also sends',
    $found['provider'] === 'smtp' &&
        $found['host'] === 'w0123abc.kasserver.com' &&
        $found['port'] === 465 &&
        $found['encryption'] === 'ssl',
    $found,
);
$to = submit('detect', ['address' => 'a@second.example.test']);
$html = screen($to);
check(
    'its name and the address are already filled in',
    str_contains($html, 'value="w0123abc.kasserver.com"') &&
        str_contains($html, 'value="a@second.example.test"') &&
        str_contains($html, 'Found: All-Inkl'),
    $to,
);
$to = submit('detect', ['address' => 'info@example.test', 'provider' => 'ionos']);
check(
    'a tile takes a typed address along, but not in the address of the page',
    $to === $setup . '&provider=ionos' . $now && str_contains(screen($to), 'value="info@example.test"'),
    $to,
);
$to = submit('detect', ['address' => '', 'provider' => 'gmail']);
$html = screen($to);
check('a tile works without an address', $to === $setup . '&provider=gmail' . $now && Flash::take(1) === []);
check(
    'Google starts with the app password',
    str_contains($html, 's_edv_mail[password]') &&
        str_contains($html, 'Google needs an app password') &&
        !str_contains($html, 's_edv_mail[oauth_client_id]'),
);
check(
    'the fields go from the address to the user name',
    in_order($html, [
        'name="s_edv_mail[from]"',
        'name="s_edv_mail[password]"',
        'name="s_edv_mail[from_name]"',
        'name="s_edv_mail[username]"',
    ]),
);
check(
    'Amazon SES asks for its own user name first',
    in_order(screen($setup . '&provider=ses-eu'), [
        'name="s_edv_mail[from]"',
        'name="s_edv_mail[username]"',
        'name="s_edv_mail[password]"',
    ]),
);
$to = submit('detect', ['address' => 'nobody']);
check(
    'without a valid address the question stays',
    $to === $setup . '&step=provider' . $now &&
        str_contains($html = screen($to), 'Enter one valid email address.') &&
        str_contains($html, 'value="nobody"'),
    $to,
);
$to = submit('detect', ['address' => 'person@gmail.com']);
$html = screen($to);
check(
    'the address stays with another way to sign in and after a reload',
    // WordPress before 6.9 cannot sign in with an account.
    str_contains($html, 'auth=google') === Connections::oauth_available() &&
        str_contains(screen(str_replace('#', '&auth=google#', $to)), 'value="person@gmail.com"') &&
        str_contains(screen($to), 'value="person@gmail.com"'),
    $to,
);
$html = screen($setup);
check(
    'the first button finds the provider, so the Enter key does as well',
    in_order($html, ['Find provider', 'name="provider" value="ionos"']),
);
check(
    'the settings file of another website can be used at once',
    str_contains($html, 'name="settings_file"') && str_contains($html, 'name="page" value="' . Admin::SETUP . '"'),
);
$to = submit('import', ['page' => Admin::SETUP]);
check(
    'a refused settings file leads back to its form',
    $to === $setup . '&step=provider#s-edv-mail-settings-file' &&
        in_order(screen($to), ['Choose the settings file first.', 'name="settings_file"']),
    $to,
);
Settings::update(['host' => 'smtp.example.test']);
check(
    'also when a server is already saved',
    str_contains(screen(submit('import', ['page' => Admin::SETUP])), 'name="settings_file"'),
);
reset_plugin();

// Defaults of a network are no setup of the website
Zone::$network = true;
update_site_option('s_edv_mail_network_defaults', [
    'host' => 'smtp.example.test',
    'from' => 'network@example.test',
    'site_admins' => true,
]);
ob_start();
Admin::welcome();
check(
    'a website with defaults of a network still has to be set up',
    str_contains((string) ob_get_clean(), 'Set up now') && str_contains(screen($setup), '>Not set up yet<'),
);
Zone::$network = false;
delete_site_option('s_edv_mail_network_defaults');

// First setup
$to = guide([
    'provider' => 'resend',
    'api_key' => 'made-up-key-1',
    'from' => 'shop@example.test',
    'from_name' => 'Shop',
]);
check(
    'the first save leads to the test in the setup',
    $to === $setup . '&step=test' . $now && str_contains(screen($to), 'Step 3 of 4'),
    $to,
);
$html = screen($overview);
check(
    'before the first email the overview asks for a test',
    str_contains($html, 'A test email shows whether emails really arrive.') &&
        str_contains($html, 'The email log is empty.'),
);
check('this test still belongs to the setup', str_contains($html, 'step=test&#038;setup=1'));
no_answer();
$to = submit('test_mail', ['to' => 'reader@example.test', 'page' => Admin::SETUP]);
$html = screen($to);
check(
    'after a failed test the sign-in details come first',
    $to === $setup . '&step=test' . $now &&
        in_order($html, ['The test email could not be sent.', 'Change the sign-in details', 'Send another test']) &&
        !str_contains($html, 'Open the setup'),
    $to,
);
check('it is still the first setup', str_contains(screen($setup), 'Step 2 of 4'));
check(
    'after a failed test nobody is asked whether it arrived',
    !str_contains(screen($setup . '&step=sent'), 'Did it arrive?') &&
        str_contains(screen($setup . '&step=missing'), 'Change the sign-in details'),
);
guide(['provider' => 'resend', 'api_key' => 'made-up-key-2', 'from' => 'shop@example.test', 'from_name' => 'Shop']);
check(
    'after a correction the test starts again',
    !str_contains(screen($setup . '&step=test'), 'Change the sign-in details'),
);
answer(200, ['id' => 'test-1']);
$to = submit('test_mail', ['to' => 'reader@example.test', 'page' => Admin::SETUP]);
wp_mail('other@example.test', 'Another email', 'Text');
$html = screen($to);
check(
    'the email next to the question is the test and not a later one',
    str_contains($html, 'To <span') &&
        str_contains($html, 'reader@example.test') &&
        str_contains($html, 's-edv-mail-result is-good') &&
        !str_contains($html, 'other@example.test'),
);
$html = screen($setup . '&step=missing');
check(
    'a missing email shows what the DNS records say and a way on',
    str_contains($html, '#s-edv-mail-dns') &&
        str_contains($html, 'Continue without confirmation') &&
        str_contains($html, 'step=care'),
);
$to = submit('save', [
    'section' => 'care',
    'page' => Admin::SETUP,
    'setup' => '1',
    'alert_to' => '',
    'keep_failed' => '1',
    'without_alert' => 'Finish',
]);
check(
    'a setup without alerts still keeps failed emails',
    $to === $overview &&
        Alerts::channels() === [] &&
        Settings::get()['keep_failed'] &&
        str_contains(serialize(Flash::take(1)), 'The setup is complete.'),
    $to,
);

// Changing a setup that works
$html = screen($setup);
check(
    'a working setup is no guide any more',
    !str_contains($html, 's-edv-mail-progress') &&
        str_contains($html, 'Mail service and sender') &&
        str_contains($html, 'Change provider'),
);
$to = guide(['provider' => 'resend', 'api_key' => '', 'from' => 'shop@example.test', 'from_name' => 'New name']);
check('a new name leads back to the overview', $to === $overview && Settings::get()['from_name'] === 'New name', $to);
$to = guide([
    'provider' => 'resend',
    'api_key' => 'made-up-key-3',
    'from' => 'shop@example.test',
    'from_name' => 'New name',
]);
$html = screen($to);
check(
    'a new key leads to the test',
    $to === $overview . '&step=test&setup=1' . $now && str_contains($html, 'name="setup" value="1"'),
    $to,
);
check(
    'the notice stands in the step',
    in_order($html, ['id="' . GuidePage::NOW . '"', 'Settings saved. Now send a test email']),
    $html,
);
$to = guide(['provider' => 'resend', 'api_key' => '', 'from' => 'office@example.test', 'from_name' => 'New name']);
check('a new sender address does as well', $to === $overview . '&step=test&setup=1' . $now, $to);
$GLOBALS['wpdb']->query(
    $GLOBALS['wpdb']->prepare(
        'UPDATE %i SET created_at = %s',
        Log::table(),
        gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS),
    ),
);
$to = guide([
    'provider' => 'strato',
    'auth' => 'password',
    'from' => 'office@example.test',
    'username' => '',
    'password' => 'made-up-password',
    'from_name' => 'New name',
]);
check(
    'another provider starts the guide again',
    $to === $setup . '&step=test' . $now && str_contains(screen($to), 'Step 3 of 4'),
    $to,
);
check('it goes on when the setup was left before the test', str_contains(screen($setup), 'Step 2 of 4'));
$html = screen($overview);
check(
    'an email the former provider has accepted does not stand next to the new sender',
    str_contains($html, 'goes via STRATO') &&
        str_contains($html, 'No recipient yet"></span>') &&
        !str_contains($html, 's-edv-mail-result is-good') &&
        !str_contains($html, 'The email log is empty.'),
    $html,
);
update_option(Transport::MAILBOX, 'office@example.test');
guide([
    'provider' => 'strato',
    'auth' => 'password',
    'from' => 'alias@example.test',
    'username' => '',
    'password' => '',
    'from_name' => 'New name',
]);
check(
    'a mailbox that works keeps signing in when the sender becomes an alias',
    Settings::get()['from'] === 'alias@example.test' && Settings::get()['username'] === 'office@example.test',
);
Settings::update(['from' => 'office@example.test']);
$GLOBALS['wpdb']->update(Log::table(), ['failure' => 'authentication'], ['id' => newest()]);
guide([
    'provider' => 'strato',
    'auth' => 'password',
    'from' => 'right@example.test',
    'username' => '',
    'password' => '',
    'from_name' => 'New name',
]);
check(
    'after a refused sign-in the user name follows the corrected address',
    Settings::get()['username'] === 'right@example.test',
);

// Sign-in with an account. Before WordPress 6.9 there is none, and the form is refused.
if (Connections::oauth_available()) {
    $form = [
        'provider' => 'gmail',
        'auth' => 'google',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => 'made-up-secret',
        'from' => 'person@example.test',
        'from_name' => 'Shop',
    ];
    set_transient(Actions::TESTED . '1', newest(), 60);
    $to = submit('save', ['section' => 'setup', 'guided' => '1', 'connect' => '1', 's_edv_mail' => $form]);
    parse_str($to, $query);
    $pending = get_transient('s_edv_mail_oauth_' . hash('sha256', $query['state'] ?? ''));
    check(
        'the short form leads to the sign-in and turns sending on afterwards',
        ($query['client_id'] ?? '') === 'client-1' && !empty($pending['turn_on']) && !Settings::enabled(),
        $to,
    );
    check('an earlier test does not count for the new account', get_transient(Actions::TESTED . '1') === false);
    answer(200, ['access_token' => 'made-up-access', 'refresh_token' => 'made-up-refresh', 'expires_in' => 3600]);
    check(
        'after the sign-in the test follows',
        OAuthFlow::complete($query['state'], 'code') === 'test' && Settings::enabled(),
    );
    $html = screen($setup . '&step=test');
    check(
        'the success stands at the top, where the way back ends',
        in_order($html, ['notice-success', 'id="' . GuidePage::NOW . '"', 'name="to"']),
    );
    check('an account in place of a mailbox is tested in the setup', str_contains($html, 'Step 3 of 4'));
    Log::record(['to' => 'reader@example.test', 'subject' => 'Accepted'], '');
    $GLOBALS['wpdb']->update(Log::table(), ['details' => '{"connection":"primary","rule":[]}'], ['id' => newest()]);
    parse_str(submit('oauth', ['operation' => 'connect', 'turn_on' => '1']), $query);
    OAuthFlow::complete($query['state'], 'code');
    $html = screen($setup . '&step=test');
    check(
        'an account that is connected again is tested on the overview',
        !str_contains($html, 's-edv-mail-progress') &&
            str_contains($html, 'name="page" value="' . Admin::OVERVIEW . '"') &&
            str_contains($html, 'name="setup" value="1"'),
    );
    Log::delete(newest());
    unset($_COOKIE[OAuthFlow::COOKIE]);
    Flash::take(1);
}

// Steps on the overview
$html = screen($overview . '&step=sent&setup=1');
check(
    'a test that belongs to a setup goes on to the alerts',
    str_contains($html, 'step=care&#038;setup=1') &&
        str_contains($html, 'step=missing&#038;setup=1') &&
        !str_contains($html, 's-edv-mail-progress'),
);
check('any other test ends on the overview', !str_contains(screen($overview . '&step=sent'), 'step=care'));
$to = submit('save', ['section' => 'care', 'page' => Admin::OVERVIEW, 'setup' => '1', 'alert_to' => 'nobody']);
check('a wrong address for alerts returns to the same place', $to === $overview . '&step=care&setup=1' . $now, $to);
$html = screen($to);
check(
    'what was entered stands there once, also the cleared box',
    str_contains($html, 'required value="nobody"') &&
        !str_contains($html, 'name="keep_failed" value="1" checked') &&
        !str_contains(screen($to), 'value="nobody"'),
    $html,
);
Flash::take(1);
Alerts::report_to('chief@example.test');
screen($overview . '&step=care');
check(
    'the saved address for alerts is not replaced by the one of the user',
    str_contains(screen($overview . '&step=care'), 'name="alert_to" type="email" required value="chief@example.test"'),
);
submit('save', ['section' => 'care', 'page' => Admin::OVERVIEW, 'setup' => '1', 'without_alert' => 'Finish']);
check(
    'a setup that ends without a new address keeps the alerts and says so',
    isset(Alerts::channels()['email']) && str_contains(serialize(Flash::take(1)), 'Alerts are on.'),
);
delete_option(Alerts::OPTION);
Settings::keep_failed(false);
$html = screen($overview . '&step=care');
check(
    'without a setup the alerts can only be turned on or left',
    !str_contains($html, 'without_alert') &&
        !str_contains($html, 'name="keep_failed" value="1" checked') &&
        str_contains($html, 'this message does not arrive either'),
);

// The overview itself
Settings::save_setup(service_setup());
$html = screen($overview);
check(
    'the button for a failure is the main one',
    in_order($html, ['button-primary', 'Show the reason', 'Send test email']) &&
        substr_count($html, 'button-primary') === 1,
);
check('the number of failed emails opens exactly these', str_contains($html, 'status=open&#038;days=7'));
check(
    'the overview names what is missing',
    str_contains($html, 'Nobody is told when an email fails.') &&
        str_contains($html, 'emails are not sent.') &&
        !str_contains($html, 'Routing rules</th>') &&
        !str_contains($html, 'Send limit</th>'),
);
check(
    'a long list of recipients is cut off after a few lines, next to the state and in the latest entries',
    preg_match('~<small class="s-edv-mail-clamp">To <span data-letter="to"~', $html) === 1 &&
        preg_match('~<small class="s-edv-mail-clamp">[^<]+@~', $html) === 1,
    $html,
);
Alerts::report_to('chief@example.test');
Settings::update(['queue' => true, 'rate' => 100, 'rate_period' => 'day']);
$html = screen($overview);
check(
    'it names who gets alerts and that they fail too',
    str_contains($html, 'chief@example.test') &&
        str_contains($html, 'emails wait for another attempt. An alert by email does not arrive then either.'),
);
check('it names the send limit', str_contains($html, '100 per day'));
Settings::update(['queue' => false, 'rate' => 0, 'backup' => 'gone']);
check(
    'a backup connection that does not exist does not count',
    str_contains(screen($overview), 'emails are not sent.'),
);
Settings::update(['backup' => '']);
DnsCheck::run();
set_transient(
    's_edv_mail_dns_result',
    ['rows' => [['name' => 'SPF', 'state' => 'critical', 'text' => 'Text']]] + DnsCheck::last(),
);
$html = screen($overview);
check(
    'a DNS record that blocks emails stands out',
    str_contains($html, 's-edv-mail-tile is-text is-bad') && str_contains($html, 'Must be changed'),
);
check(
    'it is named where an email is missing',
    str_contains(screen($overview . '&step=missing'), 'The DNS records of the sender domain have a problem.'),
);
set_transient(
    's_edv_mail_dns_result',
    ['rows' => [['name' => 'SPF', 'state' => 'open', 'text' => 'Text']]] + DnsCheck::last(),
);
check(
    'a check without an answer does not clear the DNS records',
    str_contains(screen($overview . '&step=missing'), 'Check the DNS records of the sender domain.'),
);

// Backup connection in one step
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4']]);
$second = (string) array_key_first(Connections::stored());
Settings::update(['routes' => [['type' => 'domain', 'pattern' => 'shop.example.test', 'connection' => $second]]]);
$rules = Settings::get()['routes'];
$html = screen($overview . '&step=backup');
check(
    'only providers without an account can be the backup',
    str_contains($html, 'value="ionos"') &&
        str_contains($html, 'value="mailjet"') &&
        !str_contains($html, 'value="microsoft"') &&
        !str_contains($html, 'value="outlook"') &&
        !str_contains(screen($overview . '&step=backup&provider=microsoft'), 's_edv_mail[from]'),
);
$shown = [];
foreach (['', 'postmark', 'ionos', 'smtp'] as $provider) {
    $html = screen($overview . '&step=backup&provider=' . $provider);
    $shown[$provider] = [
        preg_match('~data-letter="from"[^>]*>([^<]*)<~', $html, $from) === 1 ? $from[1] : null,
        preg_match('~goes via ([^<]*)<~', $html, $way) === 1 ? $way[1] : '',
    ];
}
$from = Settings::get()['from'];
check(
    'the email next to it shows sender and way, a mailbox brings its own sender',
    $from !== '' &&
        $shown === [
            '' => [$from, ''],
            'postmark' => [$from, 'Postmark'],
            'ionos' => ['', 'IONOS'],
            'smtp' => ['', 'SMTP'],
        ],
    $shown,
);
answer(200, ['MessageID' => 'test-2', 'ErrorCode' => 0]);
$fields = ['provider' => 'postmark', 'from' => 'backup@example.test', 'api_key' => ''];
$to = submit('backup', ['s_edv_mail' => $fields, 'to' => 'reader@example.test']);
check(
    'without a key nothing is stored and the form keeps the rest',
    $to === $overview . '&step=backup&provider=postmark' . $now &&
        count(Connections::stored()) === 1 &&
        Run::$requests === [] &&
        str_contains(screen($to), 'value="backup@example.test"'),
    $to,
);
$to = submit('backup', ['s_edv_mail' => ['api_key' => 'made-up-key-5'] + $fields, 'to' => 'nobody']);
check(
    'a wrong address for the test is refused before anything is stored',
    count(Connections::stored()) === 1 &&
        !str_contains(serialize(get_transient(Actions::BACKUP . '1')), 'made-up-key-5'),
);
check(
    'the reason stands above the form',
    in_order(screen($to), ['id="' . GuidePage::NOW . '"', 'notice-error', 'name="s_edv_mail[from]"']),
    $to,
);
check(
    'the address for the test stands there again as well',
    preg_match('/name="to"[^>]*value="nobody"/', screen($to)) === 1,
    $to,
);
Flash::take(1);
no_answer();
$to = submit('backup', ['s_edv_mail' => ['api_key' => 'made-up-key-5'] + $fields, 'to' => 'reader@example.test']);
$html = screen($to);
Settings::update(['backup' => 'gone']);
submit('backup', ['s_edv_mail' => ['api_key' => 'made-up-key-5'] + $fields, 'to' => 'reader@example.test']);
check(
    'then the former choice stays, because its connection may only be missing for now',
    Settings::get()['backup'] === 'gone' && count(Connections::stored()) === 1,
    Settings::get()['backup'],
);
Settings::update(['backup' => '']);
Flash::take(1);
check(
    'a connection that fails its test is not kept',
    count(Connections::stored()) === 1 &&
        Settings::get()['backup'] === '' &&
        Settings::get()['routes'] === $rules &&
        str_contains($html, 'The backup connection was not saved.') &&
        str_contains($html, 'value="backup@example.test"') &&
        !str_contains($html, 'made-up-key-5'),
    $to,
);
answer(200, ['MessageID' => 'test-3', 'ErrorCode' => 0]);
$to = submit('backup', ['s_edv_mail' => ['api_key' => 'made-up-key-5'] + $fields, 'to' => 'reader@example.test']);
$key = Settings::get()['backup'];
check(
    'one form stores, chooses and tests the backup connection',
    $to === $overview . '&step=backup' . $now &&
        count(Connections::stored()) === 2 &&
        isset(Connections::labels()[$key]) &&
        last_entry()['details']['connection'] === $key &&
        count(Run::$requests) === 1,
    [$to, $key],
);
check('the routing rules stay', Settings::get()['routes'] === $rules);
$html = screen($to);
check(
    'the step then shows the connection',
    str_contains($html, '“Postmark” takes over') &&
        preg_match('~data-letter="from"[^>]*>backup@example\.test<~', $html) === 1 &&
        str_contains($html, 'name="via" value="' . $key . '"') &&
        !str_contains($html, 'name="provider"'),
);
submit('backup', ['s_edv_mail' => ['api_key' => 'made-up-key-6'] + $fields, 'to' => 'reader@example.test']);
check('there is only one backup connection', count(Connections::stored()) === 2 && Settings::get()['backup'] === $key);
Flash::take(1);
$to = submit('test_mail', ['to' => 'reader@example.test', 'via' => $key, 'page' => Admin::OVERVIEW]);
check(
    'its test stays on the overview and shows the result',
    $to === $overview . '&step=backup' . $now &&
        in_order(screen($to), ['id="' . GuidePage::NOW . '"', 'was accepted', 'name="via"']),
    $to,
);

// The raw answer of a mail service: a network keeps it from the administrators of a website
update_site_option('s_edv_mail_network_defaults', ['site_admins' => true]);
foreach ([false, true] as $network) {
    Zone::$network = $network;
    $answers = [];
    foreach (
        [
            'test_mail' => ['via' => $key, 'page' => Admin::OVERVIEW],
            'backup' => ['s_edv_mail' => ['api_key' => 'made-up-key-5'] + $fields],
        ] as $handler => $form
    ) {
        Settings::update(['backup' => $handler === 'backup' ? '' : $key]);
        answer(422, ['ErrorCode' => 300, 'Message' => 'Refused by relay-7']);
        submit($handler, ['to' => 'reader@example.test'] + $form);
        $answers[] = str_contains(serialize(Flash::take(1)), 'relay-7');
    }
    check(
        $network ? 'in a network it is not kept for them' : 'a single website keeps it for its administrator',
        $answers === [!$network, !$network],
        $answers,
    );
}
Zone::$network = false;
delete_site_option('s_edv_mail_network_defaults');
Settings::update(['backup' => $key]);

Admin::notice('info', 'Result of a test', [], 'test');
$html = screen($overview);
check('without a step the notice stands at the top', in_order($html, ['Result of a test', 's-edv-mail-hero']));
check(
    'the overview names the backup connection and the rules',
    str_contains($html, '“Postmark” takes over if the main connection fails.') &&
        str_contains($html, '1 rule sends certain emails another way.'),
);
$row = GuidePage::backup_row([
    'provider' => 'ionos',
    'host' => 'smtp.example.test',
    'from' => 'a@example.test',
    'password' => 'made-up-password',
]);
check(
    'the server of a known provider cannot be replaced',
    $row['host'] === 'smtp.ionos.de' && $row['username'] === 'a@example.test' && $row['label'] === 'IONOS',
    $row,
);

// A sentence and the email next to it are about the same entry
answer(401, ['message' => 'invalid']);
wp_mail('reader@example.test', 'Invoice 4711', 'Text');
answer(200, ['MessageID' => 'test-4', 'ErrorCode' => 0]);
submit('test_mail', ['to' => 'other@example.test', 'via' => $key, 'page' => Admin::OVERVIEW]);
Flash::take(1);
$html = explode('</section>', (string) strstr(screen($overview), 's-edv-mail-hero'))[0];
check(
    'a test of the backup connection does not cover the failure of the main one',
    str_contains($html, 'Last email: Sign-in failed') && str_contains($html, 'Invoice 4711'),
    $html,
);

// A step whose place is taken by the setup, because sending is off
Settings::update(['enabled' => false]);
$html = screen($overview . '&step=backup&provider=brevo');
check(
    'the provider of the backup connection is not offered as the main one',
    str_contains($html, 'Turn on sending') && !str_contains($html, 'Connect Brevo'),
);
View::choose(true);
check(
    'neither is it in the expert view',
    preg_match('~value="brevo"\s+selected~', screen($overview . '&step=backup&provider=brevo')) === 0,
);

// Every explanation that names the setup has a button to it
Settings::save_setup(['mailer' => Settings::WEBSERVER, 'from' => 'sender@example.test', 'enabled' => 1]);
foreach ([false, true] as $expert) {
    View::choose($expert);
    $to = submit('test_mail', ['to' => 'reader@example.test', 'page' => Admin::OVERVIEW]);
    $html = screen($to);
    check(
        'a failure of the web server leads to the setup, view ' . ($expert ? 'expert' : 'simple'),
        last_entry()['failure'] === 'mail_error' && substr_count($html, 'Open the setup') === 1,
        $html,
    );
}
delete_user_meta(1, 's_edv_mail_view');

foreach ([Actions::TEST_TO, Actions::TESTED, Actions::BACKUP] as $name) {
    delete_transient($name . '1');
}
delete_transient('s_edv_mail_dns_result');
reset_plugin();
finish();
