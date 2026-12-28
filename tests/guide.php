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
use SchoenfelderEDV\Mail\GuidePage;
use SchoenfelderEDV\Mail\Health;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\OptionsPage;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\SetupPage;
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\Vault;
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
    $nonce =
        $handler === 'entry'
            ? 's-edv-mail-entry-' . $fields['entry'] . '-' . $fields['operation']
            : 's_edv_mail_' . $handler;
    $_REQUEST['_wpnonce'] = wp_create_nonce($nonce);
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
 * Saves the short form of the guide.
 */
function guide(array $fields, array $more = []): string
{
    return submit('save', ['section' => 'setup', 'guided' => '1', 's_edv_mail' => $fields] + $more);
}

$page = [GuidePage::class, 'render'];
$overview = [GuidePage::class, 'overview'];
reset_plugin();
wp_set_current_user(1);
delete_user_meta(1, 's_edv_mail_view');

// The view of a user
check('everybody starts with the simple view', View::simple());
check(
    'the switch returns to the screen it was used on',
    str_ends_with(submit('view', ['view' => 'expert', 'page' => Admin::LOG]), 'page=s-edv-mail-log#s-edv-mail-view') &&
        !View::simple(),
);
check(
    'an unknown screen leads to the first one',
    str_ends_with(submit('view', ['view' => 'simple', 'page' => 'users']), 'page=s-edv-mail#s-edv-mail-view') &&
        View::simple(),
);

// First step
$html = screen($page);
check(
    'a new website starts with the provider',
    str_contains($html, 'name="provider" value="ionos"') &&
        str_contains($html, 'name="provider" value="smtp"') &&
        str_contains($html, 'name="provider" value="brevo"') &&
        !str_contains($html, 's_edv_mail[from]'),
);
check(
    'a provider is shown with its first letter, another server with a mark',
    preg_match(
        '~value="ionos"[^>]*>\s*<span class="s-edv-mail-initial" aria-hidden="true">I</span>\s*IONOS~',
        $html,
    ) === 1 &&
        preg_match('~value="smtp"[^>]*>\s*<span class="s-edv-mail-initial" aria-hidden="true">…</span>~', $html) === 1,
    $html,
);
check(
    'nothing is accepted yet',
    !str_contains($html, 's-edv-mail-result is-good') && str_contains($html, 'Not chosen yet'),
);
$html = screen($page, ['provider' => 'nobody']);
check('an unknown provider is ignored', !str_contains($html, 's_edv_mail[from]'));

check(
    'an address names its provider',
    GuidePage::detect('person@googlemail.com') === ['provider' => 'gmail'] &&
        GuidePage::detect('person@GMX.de') === ['provider' => 'gmx'],
);
$to = submit('detect', ['address' => 'person@web.de']);
parse_str((string) wp_parse_url($to, PHP_URL_QUERY), $query);
check(
    'the found provider opens with the address',
    $query['provider'] === 'webde' && str_contains(screen($page, $query), 'value="person@web.de"'),
    $to,
);

// Second step
$html = screen($page, ['provider' => 'ionos']);
check(
    'a mailbox asks for address, password and name',
    str_contains($html, 's_edv_mail[from]') &&
        str_contains($html, 's_edv_mail[password]') &&
        !str_contains($html, 's_edv_mail[host]'),
);
$needed = static fn(string $html): int => preg_match_all('~type="password"[^>]* required~', $html);
check(
    'a password or key that is not stored yet must be entered',
    $needed($html) === 1 &&
        $needed(screen($page, ['provider' => 'brevo'])) === 1 &&
        $needed(screen($page, ['provider' => 'mailjet'])) === 2,
);
check('another provider asks for the server', str_contains(screen($page, ['provider' => 'smtp']), 's_edv_mail[host]'));
$ways = [];
foreach (['ionos', 'smtp', 'brevo'] as $provider) {
    $ways[] = preg_match('~goes via ([^<]*)<~', screen($page, ['provider' => $provider]), $way) === 1 ? $way[1] : '';
}
check('the preview names the way of the email', $ways === ['IONOS', 'SMTP', 'Brevo'], $ways);
Settings::save_setup(server_setup());
check('for another server it names the server', str_contains(screen($page), 'goes via smtp.example.test'));
reset_plugin();
$html = screen($page, ['provider' => 'mailgun']);
check(
    'a mail service asks for its own access data only',
    str_contains($html, 's_edv_mail[api_key]') &&
        str_contains($html, 's_edv_mail[api_domain]') &&
        !str_contains($html, 's_edv_mail[api_secret]') &&
        !str_contains($html, 's_edv_mail[password]'),
);

$to = guide([
    'provider' => 'ionos',
    'auth' => 'password',
    'from' => 'info@example.test',
    'username' => '',
    'password' => 'made-up-password',
    'from_name' => 'Tests',
]);
$saved = Settings::get();
check(
    'one save fills in the server, turns sending on and leads to the test',
    str_ends_with($to, 'page=s-edv-mail-setup&step=test#s-edv-mail-now') &&
        Settings::enabled() &&
        $saved['host'] === 'smtp.ionos.de' &&
        $saved['port'] === 465 &&
        $saved['encryption'] === 'ssl',
    [$to, $saved['host']],
);
check('the address is the user name unless another one is given', $saved['username'] === 'info@example.test');
check('the password is not printed', !str_contains(screen($page, ['step' => 'sender']), 'made-up-password'));

// What the guide does not show
Settings::update([
    'port' => 587,
    'encryption' => 'tls',
    'force_from' => false,
    'backup' => 'spare',
    'queue' => true,
    'retention' => 90,
    'rate' => 7,
    'tracking' => true,
]);
guide([
    'provider' => 'ionos',
    'auth' => 'password',
    'from' => 'shop@example.test',
    'username' => 'mailbox-1',
    'password' => '',
    'from_name' => 'Tests',
]);
$saved = Settings::get();
check(
    'settings the guide does not ask for stay',
    $saved['port'] === 587 &&
        $saved['encryption'] === 'tls' &&
        !$saved['force_from'] &&
        $saved['backup'] === 'spare' &&
        $saved['queue'],
);
check(
    'the saved password and an own user name stay',
    Settings::password() === 'made-up-password' && $saved['username'] === 'mailbox-1' && Settings::enabled(),
);
$html = screen([OptionsPage::class, 'options']);
preg_match_all('/<input[^>]*name="s_edv_mail\[(\w+)\]"[^>]*>/', $html, $inputs, PREG_SET_ORDER);
$fields = [];
foreach ($inputs as [$input, $name]) {
    if (!str_contains($input, 'type="checkbox"') || str_contains($input, 'checked')) {
        preg_match('/value="([^"]*)"/', $input, $value);
        $fields[$name] = $value[1] ?? '';
    }
}
preg_match_all(
    '/<select name="s_edv_mail\[(\w+)\]".*?<option value="(\w*)"\s+selected/s',
    $html,
    $selects,
    PREG_SET_ORDER,
);
$fields += array_column($selects, 2, 1);
submit('save', ['section' => 'options', 's_edv_mail' => $fields]);
$saved = Settings::get();
check(
    'saving the short options keeps what is hidden',
    $saved['queue'] && $saved['rate'] === 7 && $saved['tracking'] && $saved['retention'] === 90,
    $fields,
);

// A refused form
$to = guide([
    'provider' => 'smtp',
    'auth' => 'password',
    'host' => 'bad host!',
    'port' => '587',
    'encryption' => 'tls',
    'from' => 'other@example.test',
    'username' => '',
    'password' => 'made-up-2',
    'from_name' => 'Tests',
]);
$html = screen($page);
check(
    'a refused form keeps the entries and changes nothing',
    !str_contains($to, 'step=') &&
        str_contains($html, 'value="bad host!"') &&
        str_contains($html, 'value="other@example.test"') &&
        !str_contains($html, 'made-up-2') &&
        Settings::get()['host'] === 'smtp.ionos.de',
    $to,
);

// Sending turned off
Settings::update(['enabled' => false]);
$html = screen($page);
check(
    'with sending off the guide offers to turn it on',
    str_contains($html, 'WordPress still sends its emails without this plugin.'),
);
check(
    'one click turns it on',
    str_ends_with(guide(['provider' => 'ionos']), 'step=test#s-edv-mail-now') &&
        Settings::enabled() &&
        Settings::get()['username'] === 'mailbox-1',
);

submit('save', ['section' => 'off']);
check(
    'one click turns it off and keeps the settings',
    !Settings::enabled() && Settings::ready() && Settings::get()['username'] === 'mailbox-1',
);
guide(['provider' => 'ionos']);

// On a test copy WordPress does not take over when sending is turned off
$claims = [];
foreach (['live' => false, 'test copy' => true] as $what => $copy) {
    SiteCopy::answer($copy);
    foreach ([true, false] as $enabled) {
        Settings::update(['enabled' => $enabled]);
        $html = screen($page, ['step' => 'sender']) . screen($page);
        $claims[$what][] = str_contains($html, 'its emails without this plugin');
        $claims[$what][] = str_contains($html, $enabled ? 'Turn off sending' : 'Turn on sending');
    }
}
SiteCopy::answer(false);
Settings::update(['enabled' => true]);
check(
    'only on a live website the setup says that WordPress sends without the plugin',
    $claims === ['live' => [true, true, true, true], 'test copy' => [false, true, false, true]],
    $claims,
);

// Google account
Settings::update([
    'host' => 'smtp.gmail.com',
    'auth' => 'google',
    'username' => 'person@example.test',
    'oauth_client_id' => 'client-1',
    'oauth_client_secret' => Vault::lock('made-up-secret'),
    'oauth_refresh_token' => Vault::lock('made-up-token'),
]);
guide(
    [
        'provider' => 'gmail',
        'auth' => 'google',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => '',
        'from' => 'alias@example.test',
        'from_name' => 'Tests',
    ],
    ['connect' => '1'],
);
$saved = Settings::get();
// WordPress before 6.9 has no sign-in with an account and refuses the form.
check(
    'a connected account keeps its user name and its connection',
    $saved['username'] === 'person@example.test' &&
        $saved['from'] === (Connections::oauth_available() ? 'alias@example.test' : 'shop@example.test') &&
        $saved['oauth_refresh_token'] !== '',
    $saved['username'],
);
$html = screen($page, ['step' => 'sender']);
check(
    'a connected account can be connected again',
    !Connections::oauth_available() || str_contains($html, 'value="connect"'),
);
if (Connections::oauth_available()) {
    $ways = [];
    foreach (['gmail' => 'google', 'microsoft' => 'microsoft'] as $provider => $auth) {
        $html = screen($page, ['provider' => $provider, 'auth' => $auth]);
        $ways[$provider] = [
            array_map(static fn(string $name): bool => str_contains($html, "name=\"s_edv_mail[$name]\""), [
                'oauth_client_id',
                'oauth_client_secret',
                'oauth_tenant',
                'password',
            ]),
            str_contains($html, 's-edv-mail/v1/oauth'),
            str_contains($html, 'Use an app password instead'),
        ];
    }
    check(
        'with an account the form asks for the data of the app, for Microsoft also for the tenant',
        $ways === [
            'gmail' => [[true, true, false, false], true, true],
            'microsoft' => [[true, true, true, false], true, false],
        ],
        $ways,
    );
    check(
        'with a password the account is offered',
        str_contains(
            screen($page, ['provider' => 'gmail', 'auth' => 'password']),
            'provider=gmail&#038;auth=google#s-edv-mail-now">Connect a Google account instead',
        ),
    );
}
if (Connections::oauth_available()) {
    $name = static fn(string $html): string => preg_match(
        '/name="s_edv_mail\[username\]"[^>]*value="([^"]*)"/',
        $html,
        $found,
    ) === 1
        ? $found[1]
        : 'missing';
    Settings::update(['from' => 'person@example.test']);
    check(
        'it shows its user name, because the connection only holds for this one',
        $name(screen($page, ['step' => 'sender'])) === 'person@example.test',
        $name(screen($page, ['step' => 'sender'])),
    );
    guide([
        'provider' => 'gmail',
        'auth' => 'google',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => '',
        'from' => 'alias@example.test',
        'username' => 'right@example.test',
        'from_name' => 'Tests',
    ]);
    check(
        'a wrong user name can be corrected there',
        Settings::get()['username'] === 'right@example.test',
        Settings::get()['username'],
    );
    Settings::update(['from' => 'right@example.test', 'oauth_refresh_token' => '']);
    check(
        'before the connection the field is empty, because the address is enough',
        $name(screen($page, ['step' => 'sender'])) === '',
        $name(screen($page, ['step' => 'sender'])),
    );
    update_option(Transport::MAILBOX, 'right@example.test');
    guide([
        'provider' => 'gmail',
        'auth' => 'google',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => '',
        'from' => 'next@example.test',
        'username' => '',
        'from_name' => 'Tests',
    ]);
    check(
        'so another account does not get the user name of the disconnected one',
        Settings::get()['username'] === 'next@example.test',
        Settings::get()['username'],
    );
}
// An address that was typed in the first step
$value = static fn(string $field, array $query): string => preg_match(
    '/name="s_edv_mail\[' . $field . '\]"[^>]*value="([^"]*)"/',
    screen($page, $query),
    $found,
) === 1
    ? $found[1]
    : '';
$typed = static function (string $address, string $provider = '') use ($page): array {
    parse_str(
        (string) wp_parse_url(submit('detect', ['address' => $address, 'provider' => $provider]), PHP_URL_QUERY),
        $query,
    );
    return $query;
};
$mailbox = [
    'provider' => 'ionos',
    'auth' => 'password',
    'from' => 'old@example.test',
    'username' => '',
    'password' => 'made-up-password',
    'from_name' => 'Tests',
];
if (Connections::oauth_available()) {
    $account = [
        'from' => 'person@gmail.com',
        'username' => 'person@gmail.com',
        'oauth_client_secret' => Vault::lock('made-up-secret'),
        'oauth_refresh_token' => Vault::lock('made-up-token'),
    ];
    Settings::update($account);
    $query = $typed('alias@gmail.com', 'gmail');
    check(
        'the connected account keeps its user name although another address was typed',
        [$value('from', $query), $value('username', $query)] === ['alias@gmail.com', 'person@gmail.com'],
        $query,
    );
    $form = [
        'provider' => 'gmail',
        'auth' => 'google',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => '',
        'from_name' => 'Tests',
    ];
    guide($form + ['from' => $value('from', $query), 'username' => $value('username', $query)]);
    check(
        'so saving the form does not end the connection',
        Settings::get()['oauth_refresh_token'] !== '' &&
            Settings::enabled() &&
            Settings::get()['username'] === 'person@gmail.com',
        Settings::get()['username'],
    );
}
guide($mailbox);
$query = $typed('new@example', 'ionos');
check(
    'the user name also follows an address that is not complete yet',
    [$value('from', $query), $value('username', $query)] === ['new@example', ''],
    $query,
);
screen($page);
check(
    'opening the setup anew forgets the typed address',
    $value('from', $query) === 'old@example.test',
    $value('from', $query),
);
$query = $typed('person@gmail.com');
$to = guide([
    'provider' => 'gmail',
    'auth' => 'password',
    'from' => 'person@gmail.com',
    'username' => '',
    'password' => '',
    'from_name' => 'Tests',
]);
screen($page);
check(
    'a refused form keeps it for the other way to sign in',
    !str_contains($to, 'step=') && $value('from', $query) === 'person@gmail.com',
    $to,
);

// Which mailbox counts as the one in use
guide($mailbox);
$alias = static function (string $address) use ($mailbox): string {
    guide(['from' => $address, 'password' => ''] + $mailbox);
    return Settings::get()['username'];
};
Log::record(['to' => 'a@example.test', 'subject' => 'Accepted'], '');
update_option(Transport::MAILBOX, 'somebody@example.test');
check(
    'an email accepted from another mailbox says nothing about this one',
    $alias('corrected@example.test') === 'corrected@example.test',
    Settings::get()['username'],
);
Log::delete(newest());
update_option(Transport::MAILBOX, 'corrected@example.test');
Log::record(['to' => 'a@example.test', 'subject' => 'Newsletter'], 'authentication', null, [
    'connection' => 'newsletter',
]);
$GLOBALS['wpdb']->query(
    $GLOBALS['wpdb']->prepare(
        'UPDATE %i SET details = %s WHERE id = %d',
        Log::table(),
        '{"connection":"newsletter"}',
        newest(),
    ),
);
check(
    'a refused sign-in of another connection does not count for the main one',
    $alias('alias@example.test') === 'corrected@example.test',
    Settings::get()['username'],
);
Log::delete(newest());

check(
    'the way back to a password is offered',
    str_contains(screen($page, ['provider' => 'gmail', 'auth' => 'password']), 's_edv_mail[password]'),
);
// The user name of a known provider is folded away unless it matters
Settings::save_setup(service_setup());
$folded = static fn(string $provider): array => preg_match(
    '/<details class="s-edv-mail-more"( open)?>\s*<summary>User name \(optional\)/',
    screen($page, ['provider' => $provider]),
    $found,
) === 1
    ? [trim($found[1] ?? '')]
    : [];
check(
    'a provider that signs in with the address folds the user name away',
    $folded('ionos') === [''],
    $folded('ionos'),
);
check('one that gives out user names of its own shows it', $folded('mailbox') === ['open'], $folded('mailbox'));
guide(['username' => 'mailbox-2'] + $mailbox);
check('so does an own user name', $folded('ionos') === ['open'], $folded('ionos'));
$html = screen($page, ['step' => 'test']);
check(
    'the guide names its step for the style sheet and tells what the preview shows while an email is sent',
    str_contains($html, 'data-step="test"') &&
        str_contains($html, '<span class="s-edv-mail-sending" aria-hidden="true">Sending …</span>'),
    $html,
);

check(
    'Amazon SES never uses the address as user name',
    GuidePage::input(['provider' => 'ses-eu', 'from' => 'info@example.test', 'username' => ''])['username'] === '',
);

// Another provider
guide([
    'provider' => 'resend',
    'api_key' => 'made-up-key-4711',
    'from' => 'sender@example.test',
    'from_name' => 'Tests',
]);
check(
    'a mail service replaces the mailbox and its password',
    Settings::mailer() === 'resend' && Settings::enabled() && Settings::get()['password'] === '',
);

// Test email and overview
answer(200, ['id' => 'test-1']);
$to = submit('test_mail', ['to' => 'reader@example.test']);
check(
    'an accepted test leads to the question whether it arrived',
    str_ends_with($to, 'page=s-edv-mail-setup&step=sent#s-edv-mail-now'),
    $to,
);
$html = screen($page, ['step' => 'sent']);
check(
    'the email shows its recipient and that it was accepted',
    str_contains($html, 's-edv-mail-result is-good') && str_contains($html, 'reader@example.test'),
);
check('a missing email gets help', str_contains(screen($page, ['step' => 'missing']), 'typos: reader@example.test'));
check(
    'the overview shows the last email',
    str_contains(screen($overview), 'This website sends its emails') &&
        str_contains(screen($overview), 'reader@example.test'),
);
add_filter('pre_option_time_format', $time = static fn(): string => 'H:i');
add_filter('pre_option_date_format', $date = static fn(): string => 'Y-m-d');
$shown = static fn(): array => preg_match_all('~<time>([^<]*)</time>~', screen($overview), $times) > 0
    ? array_unique($times[1])
    : [];
$times = [$shown()];
$created = last_entry()['created_at'];
$GLOBALS['wpdb']->update(
    Log::table(),
    ['created_at' => gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS)],
    ['id' => newest()],
);
$times[] = $shown();
$GLOBALS['wpdb']->update(Log::table(), ['created_at' => $created], ['id' => newest()]);
remove_filter('pre_option_time_format', $time);
remove_filter('pre_option_date_format', $date);
check(
    'an email of today shows its time, an older one its date',
    $times === [[wp_date('H:i', strtotime($created . ' UTC'))], [wp_date('Y-m-d', time() - 2 * DAY_IN_SECONDS)]],
    $times,
);
check(
    'after the test the guide asks for alerts',
    str_contains($html, 'step=care') && str_contains(screen($page, ['step' => 'care']), 'name="alert_to"'),
);
check(
    'the address for alerts is the one of the user and not of the last test',
    str_contains(screen($page, ['step' => 'care']), 'value="' . wp_get_current_user()->user_email . '"') &&
        !str_contains(screen($page, ['step' => 'care']), 'value="reader@example.test"'),
);
check(
    'a wrong address returns to the question',
    str_ends_with(
        submit('save', ['section' => 'care', 'alert_to' => 'nobody']),
        'page=s-edv-mail-setup&step=care#s-edv-mail-now',
    ) && !Settings::get()['keep_failed'],
);
$refuse = static fn($query) => str_starts_with((string) $query, 'UPDATE') &&
str_contains((string) $query, "'" . Settings::OPTION . "'")
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $refuse);
$wpdb->suppress_errors(true);
$to = submit('save', ['section' => 'care', 'alert_to' => 'admin@example.test', 'keep_failed' => '1']);
$wpdb->suppress_errors(false);
remove_filter('query', $refuse);
check(
    'if the database refuses the answer, the question stays',
    str_ends_with($to, 'step=care#s-edv-mail-now') && !Settings::get()['keep_failed'],
    $to,
);
$to = submit('save', ['section' => 'care', 'alert_to' => 'admin@example.test', 'keep_failed' => '1']);
check(
    'the answer turns on alerts and leads to the overview',
    str_ends_with($to, 'page=s-edv-mail') && isset(Alerts::channels()['email']) && Settings::get()['keep_failed'],
    $to,
);
check('the question is asked only once', !str_contains(screen($page, ['step' => 'sent']), 'step=care'));
no_answer();
check(
    'a failed test returns to the test',
    str_ends_with(submit('test_mail', ['to' => 'reader@example.test']), 'step=test#s-edv-mail-now'),
);
$html = screen($overview);
check(
    'after a failure the overview names it and does not call the email accepted',
    str_contains($html, 'Last email: ') && !str_contains($html, 's-edv-mail-result is-good'),
);

// A new sender address without an entry in the log
foreach (
    ['the mailbox that signed in stays' => 'office@example.test', 'without a sign-in the address is corrected' => ''] as $what => $mailbox
) {
    reset_plugin();
    guide([
        'provider' => 'ionos',
        'auth' => 'password',
        'from' => 'office@example.test',
        'username' => '',
        'password' => 'made-up-password',
        'from_name' => 'Tests',
    ]);
    update_option(Transport::MAILBOX, $mailbox);
    guide([
        'provider' => 'ionos',
        'auth' => 'password',
        'from' => 'shop@example.test',
        'username' => '',
        'password' => '',
        'from_name' => 'Tests',
    ]);
    check(
        "after the log was emptied $what",
        Settings::get()['from'] === 'shop@example.test' &&
            Settings::get()['username'] === ($mailbox ?: 'shop@example.test'),
        Settings::get()['username'],
    );
}
reset_plugin();
guide([
    'provider' => 'resend',
    'api_key' => 'made-up-key-4711',
    'from' => 'sender@example.test',
    'from_name' => 'Tests',
]);
submit('save', ['section' => 'care', 'alert_to' => 'admin@example.test', 'keep_failed' => '1']);
no_answer();

// A failed email of a visitor
Settings::update(['queue' => false, 'rate' => 0]);
wp_mail('typo@example.test', 'Offer', 'Text to keep');
$failed = newest();
check(
    'a failed email keeps its content without the archive',
    !Settings::get()['store_body'] && last_entry()['details']['body_saved'],
);
check('a failure on the way counts as a failing sending', Health::delivery()['state'] === 'bad');
$GLOBALS['wpdb']->update(Log::table(), ['failure' => 'recipient'], ['id' => $failed]);
check('a refused recipient does not', Health::delivery()['state'] === 'warn', Health::delivery());
$GLOBALS['wpdb']->update(
    Log::table(),
    ['failure' => last_entry()['details']['problem']['failure'] ?? 'connection'],
    ['id' => $failed],
);
$entry = Log::entry($failed);
check(
    'it can be sent to a corrected address, but not after a part of the recipients got it',
    Log::correctable($entry) &&
        !Log::correctable(
            ['details' => wp_json_encode(['problem' => ['partial' => true]] + Log::details($entry))] + $entry,
        ),
);
Log::note_resent($failed, 'queued');
check('while the email waits in the queue its copy stays', last_entry()['details']['sealed'] !== '');
$GLOBALS['wpdb']->update(Log::table(), ['details' => $entry['details']], ['id' => $failed]);
answer(200, ['id' => 'test-3']);
submit('test_mail', ['to' => 'reader@example.test']);
$html = screen($overview);
check(
    'an accepted email does not hide the failed one',
    str_contains($html, '1 email of the last 7 days was not sent') && str_contains($html, 'status=open&#038;days=7'),
);
submit('entry', ['entry' => (string) $failed, 'operation' => 'correct', 'correct_to' => 'right@example.test']);
$entry = Log::entry($failed);
check(
    'it goes to the corrected address',
    last_entry()['recipients'] === 'right@example.test' &&
        last_entry()['failure'] === '' &&
        Log::details($entry)['resent']['result'] === 'sent',
    last_entry(),
);
check('the copy kept for it is gone', Log::details($entry)['sealed'] === '' && !Log::correctable($entry));
check('then nothing is open any more', Log::open_failures(7) === 0);
$newest = newest();
submit('bulk', ['entries' => [(string) $failed], 'operation' => 'resend']);
$notice = serialize(Flash::take(1));
check(
    'sending several again leaves out what was sent again before',
    newest() === $newest && str_contains($notice, 'so left out: 1.') && !str_contains($notice, 'Accepted again'),
    $notice,
);
submit('entry', ['entry' => (string) $failed, 'operation' => 'resend']);
check(
    'without content the message says so',
    str_contains(serialize(Flash::take(1)), 'no complete copy of its content'),
);

// Sending again through the queue
Settings::update(['queue' => false, 'allow_forward' => true]);
no_answer();
wp_mail('reader@example.test', 'Offer', 'Text to keep');
wp_mail('reader@example.test', 'Invoice', 'Text to keep');
$failed = newest();
$copy = static fn(int $id): array => array_intersect_key(Log::details(Log::entry($id)), [
    'resent' => [],
    'sealed' => '',
]);
answer(200, ['id' => 'test-5']);
Settings::update(['queue' => true]);
submit('entry', ['entry' => (string) $failed, 'operation' => 'forward', 'forward_to' => 'office@example.test']);
Queue::run();
check(
    'a forwarded copy does not count as sent again',
    last_entry()['recipients'] === 'office@example.test' &&
        !isset($copy($failed)['resent']) &&
        $copy($failed)['sealed'] !== '',
    $copy($failed),
);
submit('entry', ['entry' => (string) $failed, 'operation' => 'resend']);
submit('bulk', ['entries' => [(string) ($failed - 1)], 'operation' => 'resend']);
check(
    'while the emails wait their copies stay',
    Queue::waiting() === 2 &&
        $copy($failed)['resent']['result'] === 'queued' &&
        $copy($failed)['sealed'] !== '' &&
        $copy($failed - 1)['sealed'] !== '',
    $copy($failed),
);
Queue::run();
check(
    'once the queue has sent them the copies are gone',
    Queue::waiting() === 0 &&
        $copy($failed)['resent']['result'] === 'sent' &&
        $copy($failed)['sealed'] === '' &&
        $copy($failed - 1)['resent']['result'] === 'sent' &&
        $copy($failed - 1)['sealed'] === '',
    [$copy($failed), $copy($failed - 1)],
);
Settings::update(['queue' => false, 'allow_forward' => false]);
Flash::take(1);

// Emptying the log
Settings::update(['store_body' => true]);
wp_mail('reader@example.test', 'Archived', 'Text to keep');
submit('clear', ['what' => 'content']);
check(
    'the content goes, the entry stays',
    last_entry()['subject'] === 'Archived' &&
        last_entry()['details']['sealed'] === '' &&
        !last_entry()['details']['body_saved'],
);
Settings::update(['hide_subject' => true, 'store_body' => false]);
wp_mail('reader@example.test', 'Secret subject', 'Text');
check('the subject can stay out of the log', !str_contains(serialize(last_entry()), 'Secret subject'));
submit('clear', ['what' => 'entries']);
check('the log can be emptied', newest() === 0);

// Expert view
View::choose(true);
answer(200, ['id' => 'test-2']);
check(
    'the expert view leads to the same question and shows all options',
    str_contains(submit('test_mail', ['to' => 'reader@example.test']), 'page=s-edv-mail&step=sent') &&
        str_contains(screen([OptionsPage::class, 'options']), 'settings_file'),
);

$to = submit('test_mail', ['to' => 'reader@example.test', 'page' => Admin::OVERVIEW]);
check('a test from the overview stays there', str_ends_with($to, 'page=s-edv-mail&step=sent#s-edv-mail-now'), $to);
$html = screen($overview);
check(
    'the overview leads to the test and not to the setup form',
    str_contains($html, 'page=s-edv-mail&#038;step=test') && str_contains($html, '>Details<'),
);
$html = screen($overview, ['step' => 'test']);
check(
    'there the test stands on its own',
    str_contains($html, 'name="to"') &&
        !str_contains($html, 's-edv-mail-progress') &&
        !str_contains($html, 'step=sender'),
);

// Rules and additional connections
Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
$spare = (string) array_key_first(Connections::stored());
Connections::save([
    'routes' => [
        ['type' => 'domain', 'pattern' => 'shop.example.test', 'connection' => $spare],
        ['type' => 'subject', 'pattern' => 'Invoice', 'connection' => Connections::PRIMARY],
    ],
]);
check(
    'a rule can be tried without sending',
    Connections::preview('a@shop.example.test', 'Hello', '', '')['connection'] === 'Spare' &&
        Connections::preview('a@example.test', 'Invoice 7', '', '')['rule']['number'] === 2 &&
        Connections::preview('a@example.test', 'Hello', '', '')['rule'] === [],
);
answer(200, ['messageId' => 'test-4']);
submit('test_mail', ['to' => 'reader@example.test', 'via' => $spare]);
check(
    'an additional connection is tested on its own',
    str_contains(Run::$requests[0]['url'], 'brevo') && last_entry()['details']['connection'] === $spare,
    Run::$requests,
);
check(
    'the screen with the rules offers to try them',
    str_contains(screen([SetupPage::class, 'connections']), 's_edv_mail_route'),
);

$to = submit('route', ['to' => 'a@shop.example.test', 'subject' => 'Hello', 'from' => '', 'source' => '']);
check(
    'the tried email stays in the form once',
    str_ends_with($to, '#s-edv-mail-route') &&
        str_contains(screen([SetupPage::class, 'connections']), 'a@shop.example.test') &&
        !str_contains(screen([SetupPage::class, 'connections']), 'a@shop.example.test'),
    $to,
);

// The password in wp-config.php. It stays defined, so this check comes last.
reset_plugin();
define('S_EDV_MAIL_PASSWORD', 'made-up-constant');
$server = [
    'provider' => 'smtp',
    'auth' => 'password',
    'host' => 'old.example.test',
    'port' => '587',
    'encryption' => 'tls',
    'from' => 'web@old.example.test',
    'username' => '',
    'password' => '',
    'from_name' => 'Tests',
];
guide($server);
update_option(Transport::MAILBOX, 'web@old.example.test');
guide(['from' => 'alias@old.example.test'] + $server);
$names = [Settings::get()['username']];
guide($server);
guide(['host' => 'new.example.test', 'from' => 'web@new.example.test'] + $server);
$names[] = Settings::get()['username'];
check(
    'a new address at the same server is an alias, at another server it is the mailbox',
    $names === ['web@old.example.test', 'web@new.example.test'],
    $names,
);

delete_user_meta(1, 's_edv_mail_view');
reset_plugin();
finish();
