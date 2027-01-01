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
use SchoenfelderEDV\Mail\Health;
use SchoenfelderEDV\Mail\RenewPage;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SetupPage;
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\Vault;

// The assistant for a changed encryption key, as after a backup was restored to another website.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

// The sign-in of the provider sets a cookie, and PHP refuses that after the first output.
ob_start();

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

/**
 * Sends one step of the assistant and returns the address it leads to.
 */
function step(string $place, array $fields, string $steps = 'main-connections-alerts'): string
{
    $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_renew');
    $_POST = wp_slash(['place' => $place, 'steps' => $steps, 's_edv_mail' => $fields]);
    try {
        Actions::renew();
    } catch (\RuntimeException $redirect) {
        return $redirect->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
}

/**
 * The HTML of the whole setup screen for this query.
 */
function setup_screen(array $query = []): string
{
    $_GET = ['page' => Admin::SETUP] + $query;
    ob_start();
    Admin::render();
    $_GET = [];
    return (string) ob_get_clean();
}

/**
 * Stores a website whose passwords were all encrypted with another key.
 */
function restored(array $main = []): void
{
    $sealed = static fn(): string => base64_encode(random_bytes(60));
    reset_plugin();
    update_option(
        Settings::OPTION,
        $main + [
            'mailer' => 'smtp',
            'host' => 'smtp.example.test',
            'port' => 587,
            'encryption' => 'tls',
            'auth' => 'password',
            'username' => 'shop@example.test',
            'password' => $sealed(),
            'from' => 'shop@example.test',
            'enabled' => true,
            'backup' => 'second',
            'routes' => [
                ['type' => 'subject', 'pattern' => 'Order', 'connection' => 'third'],
                ['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'second'],
            ],
        ],
    );
    update_option(Connections::OPTION, [
        'second' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => $sealed(), 'from' => ''],
        'third' => ['label' => 'Third', 'mailer' => 'mailjet', 'api_key' => $sealed(), 'api_secret' => $sealed(), 'from' => ''],
    ]);
    update_option(Alerts::OPTION, [
        'email' => ['to' => 'admin@example.test', 'connection' => ''],
        'slack' => $sealed(),
        'teams' => Vault::lock('https://teams.example.test/hook'),
        'telegram' => ['token' => $sealed(), 'chat' => '12345'],
    ]);
}

wp_set_current_user(1);
restored();
check(
    'every password and key that cannot be read is named with its place',
    Vault::unreadable_secrets() === [
        'main' => ['password'],
        'connections' => ['second' => ['api_key'], 'third' => ['api_key', 'api_secret']],
        'alerts' => ['slack_url', 'telegram_token'],
    ] && Vault::unreadable() === ['main', 'connections', 'alerts'],
    Vault::unreadable_secrets(),
);

// The notice and the fields
foreach (['simple', 'expert'] as $view) {
    update_user_meta(1, 's_edv_mail_view', $view);
    $html = setup_screen();
    check(
        "$view: the notice brings its solution along",
        str_contains($html, 'The encryption key of this website has changed.') &&
            str_contains($html, 'renew=main') &&
            str_contains($html, 'Solve this now') &&
            !str_contains($html, 'some details are missing'),
    );
    $html = setup_screen(['renew' => 'main', 'steps' => 'main-connections-alerts']);
    check(
        "$view: the assistant takes the place of the setup and asks for the password only",
        str_contains($html, 'data-step="renew"') &&
            str_contains($html, 'Step 1 of 4') &&
            str_contains($html, 'shop@example.test') &&
            str_contains($html, 'name="s_edv_mail[password]"') &&
            !str_contains($html, 'name="s_edv_mail[from]"') &&
            !str_contains($html, 'Solve this now'),
        $html,
    );
}
ob_start();
SetupPage::setup();
$html = (string) ob_get_clean();
check(
    'a password that cannot be read is not called saved',
    str_contains($html, 'No longer readable, enter it again') &&
        !str_contains($html, 'Saved encrypted') &&
        !str_contains($html, 'Saved. Leave empty to keep it.'),
);
check(
    'the header carries the short name',
    str_contains(setup_screen(), '<h1>S-EDV Mail</h1>'),
);

// Main connection
$before = Settings::stored();
$address = step('main', ['password' => '']);
check(
    'an empty field keeps the step open and changes nothing',
    str_contains($address, 'renew=main') && Settings::stored() === $before,
    $address,
);
$address = step('main', ['password' => ' n"e\\w <b> ', 'host' => 'evil.example.test', 'enabled' => '']);
check(
    'the password is stored as typed, and nothing else changes',
    Settings::password() === ' n"e\\w <b> ' &&
        array_diff_key(Settings::stored(), ['password' => '']) === array_diff_key($before, ['password' => '']) &&
        Transport::active(),
    Settings::stored(),
);
check('then follow the additional connections', str_contains($address, 'renew=connections'), $address);

// Additional connections
$html = setup_screen(['renew' => 'main', 'steps' => 'main-connections-alerts']);
check(
    'a place that is done is followed by the next one, and the number of steps stays',
    str_contains($html, 'Step 2 of 4') &&
        str_contains($html, 'name="s_edv_mail[connections][second][api_key]"') &&
        str_contains($html, 'name="s_edv_mail[connections][third][api_secret]"') &&
        str_contains($html, 'name="s_edv_mail[connections][third][delete]"'),
    $html,
);
$address = step('connections', ['connections' => ['second' => ['api_key' => ' new-key ', 'label' => 'Other']]]);
check(
    'one of two connections keeps the step open',
    str_contains($address, 'renew=connections') &&
        Vault::unlock(Connections::stored()['second']['api_key']) === 'new-key' &&
        Connections::stored()['second']['label'] === 'Second' &&
        Vault::unreadable_secrets()['connections'] === ['third' => ['api_key', 'api_secret']],
    [$address, Connections::stored()],
);
$address = step('connections', ['connections' => ['third' => ['delete' => '1'], 'second' => ['api_key' => 'other']]]);
check(
    'a connection that is no longer needed is deleted with its rules, the others and the backup connection stay',
    array_keys(Connections::stored()) === ['second'] &&
        Vault::unlock(Connections::stored()['second']['api_key']) === 'new-key' &&
        array_column(Settings::get()['routes'], 'connection') === ['second'] &&
        Settings::get()['backup'] === 'second' &&
        str_contains($address, 'renew=alerts'),
    [$address, Connections::stored(), Settings::get()['routes'], Settings::get()['backup']],
);

// Alerts
$html = setup_screen(['renew' => 'alerts', 'steps' => 'main-connections-alerts']);
check(
    'only the channels that cannot be read are asked for',
    str_contains($html, 'Step 3 of 4') &&
        str_contains($html, 'name="s_edv_mail[slack_url]"') &&
        str_contains($html, 'name="s_edv_mail[telegram_remove]"') &&
        !str_contains($html, 'teams_url'),
    $html,
);
$address = step('alerts', ['slack_url' => 'http://slack.example.test', 'telegram_remove' => '1']);
check(
    'an address that is refused keeps the step open',
    str_contains($address, 'renew=alerts') && Vault::unreadable_secrets()['alerts'] === ['slack_url'],
    [$address, Alerts::stored()],
);
$address = step('alerts', ['slack_url' => 'https://slack.example.test/new']);
$stored = Alerts::stored();
check(
    'at the end everything can be read and the test email follows',
    Vault::unreadable() === [] &&
        str_contains($address, 'page=' . Admin::OVERVIEW . '&step=test') &&
        $stored['email']['to'] === 'admin@example.test' &&
        Vault::unlock($stored['slack']) === 'https://slack.example.test/new' &&
        Vault::unlock($stored['teams']) === 'https://teams.example.test/hook' &&
        $stored['telegram'] === ['token' => '', 'chat' => ''] &&
        !isset(Health::problems()['renew']),
    [$address, $stored],
);
check(
    'without anything to do the address shows the normal setup',
    !str_contains(setup_screen(['renew' => 'main', 'steps' => 'main']), 'data-step="renew"'),
);
check('a step that is sent again changes nothing', step('main', ['password' => 'late']) !== '' && Settings::password() === ' n"e\\w <b> ');

// A webhook keeps its step open until its token is there as well, and a token never goes to an address entered after it.
restored();
$sealed = base64_encode(random_bytes(60));
update_option(Alerts::OPTION, ['webhook' => ['url' => $sealed, 'token' => $sealed]]);
step('alerts', ['webhook_url' => 'https://hook.example.test']);
check(
    'the address of a webhook alone does not drop its token',
    Vault::unreadable_secrets()['alerts'] === ['webhook_token'],
    Alerts::stored(),
);
update_option(Alerts::OPTION, ['webhook' => ['url' => $sealed, 'token' => $sealed]]);
step('alerts', ['webhook_url' => 'http://hook.example.test', 'webhook_token' => 'token-1']);
check(
    'a token entered without a valid address waits for it',
    Vault::unlock(Alerts::stored()['webhook']['token']) === 'token-1' && Vault::unreadable_secrets()['alerts'] === ['webhook_url'],
    Alerts::stored(),
);
step('alerts', ['webhook_url' => 'https://hook.example.test']);
check(
    'an address entered later does not get the token',
    Alerts::stored()['webhook']['token'] === '' && Vault::unreadable_secrets()['alerts'] === [],
    Alerts::stored(),
);

// Skipping, and values from the address that do not exist
restored();
check(
    'a place can be left out',
    str_contains(RenewPage::url(RenewPage::next('main', 'main-connections-alerts')), 'renew=connections') &&
        RenewPage::next('alerts', 'main-connections-alerts') === '',
);
$html = setup_screen(['renew' => 'nothing', 'steps' => '"><script>-main-main']);
check('made-up places are left out', str_contains($html, 'Step 1 of 4') && !str_contains($html, '"><script>'), $html);

// An account has to sign in again after everything else.
if (Connections::oauth_available()) {
    restored([
        'host' => 'smtp.gmail.com',
        'auth' => 'google',
        'oauth_client_id' => 'client.example.test',
        'oauth_client_secret' => base64_encode(random_bytes(60)),
        'oauth_refresh_token' => base64_encode(random_bytes(60)),
        'password' => '',
    ]);
    $html = setup_screen(['renew' => 'main', 'steps' => '']);
    check(
        'an account comes last and asks for the client secret',
        str_contains(RenewPage::url(), 'renew=connections') &&
            str_contains($html, 'Step 3 of 4') &&
            str_contains($html, 'name="s_edv_mail[oauth_client_secret]"') &&
            !str_contains($html, 'refresh') &&
            str_contains($html, 'Redirect address') &&
            str_contains($html, 'Save and connect account'),
        $html,
    );
    $address = step('main', ['oauth_client_secret' => 'new-secret']);
    check(
        'and leads to the sign-in of the provider',
        str_starts_with($address, 'https://accounts.google.com/') &&
            Vault::unlock(Settings::get()['oauth_client_secret']) === 'new-secret',
        $address,
    );
}

// The server from wp-config.php is another one than the saved one.
restored(['host' => '127.0.0.1', 'encryption' => 'none']);
define('S_EDV_MAIL_HOST', 'fixed.example.test');
step('main', ['password' => 'for-the-fixed-one']);
check(
    'the password belongs to the server from wp-config.php',
    Settings::password() === 'for-the-fixed-one' &&
        Settings::stored()['host'] === 'fixed.example.test' &&
        Settings::stored()['encryption'] === 'tls' &&
        Transport::active(),
    Settings::stored(),
);

reset_plugin();
finish();
