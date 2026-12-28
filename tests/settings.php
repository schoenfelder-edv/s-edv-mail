<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use SchoenfelderEDV\Mail\Tests\Network;

/**
 * Lets the plugin believe that this website belongs to a network while the test asks for it.
 */
function is_multisite(): bool
{
    return Network::$exists || \is_multisite();
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Host;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

/**
 * Whether the website counts as part of a network.
 */
final class Network
{
    public static bool $exists = false;
}

reset_plugin();
check('sending is off until it is set up', !Settings::enabled() && !Settings::ready());

// A mail server
foreach (
    [
        'a host that is no name' => ['host' => 'bad host!'],
        'a port outside the range' => ['port' => 70000],
        'an unknown encryption' => ['encryption' => 'rot13'],
        'a sign-in without encryption' => ['encryption' => 'none'],
        'a Google sign-in at another server' => ['auth' => 'google'],
        'a Microsoft tenant that is neither a name nor an ID' => [
            'host' => 'smtp.office365.com',
            'auth' => 'microsoft',
            'oauth_client_id' => 'client-1',
            'oauth_client_secret' => 'made-up-secret',
            'oauth_tenant' => '../common',
        ],
        'a sender that is no address' => ['from' => 'nobody'],
        'an unknown sending method' => ['mailer' => 'pigeon'],
    ] as $what => $change
) {
    $errors = Settings::save_setup($change + server_setup());
    check(
        "refused: $what",
        array_filter($errors) !== [] && Settings::$refused && get_option(Settings::OPTION) === false,
        $errors,
    );
}
$errors = Settings::save_setup(['password' => ''] + server_setup());
check(
    'without a password sending stays off, the rest is stored',
    $errors !== [] && !Settings::$refused && !Settings::enabled() && Settings::get()['host'] === 'smtp.example.test',
    $errors,
);
$errors = Settings::save_setup(server_setup());
check('a complete setup turns sending on', $errors === [] && Settings::enabled() && Settings::ready(), $errors);
check(
    'the password is stored encrypted',
    !str_contains(serialize(get_option(Settings::OPTION)), 'made-up-password') &&
        Settings::password() === 'made-up-password',
);
$errors = Settings::save_setup(['password' => ''] + server_setup());
check(
    'an empty password field keeps the password',
    $errors === [] && Settings::password() === 'made-up-password',
    $errors,
);
$errors = Settings::save_setup(['password' => '', 'host' => 'smtp.example.org'] + server_setup());
check(
    'the password does not go to another server',
    count($errors) === 1 && Settings::get()['host'] === 'smtp.example.test',
    $errors,
);

// The entries of a refused form
Flash::keep_form(
    1,
    [
        'host' => " bad\nhost! ",
        'port' => ['70000'],
        'client' => 'x',
        'password' => 'made-up-password',
        'api_key' => 'made-up-key-4711',
        'oauth_client_secret' => 'made-up-secret',
    ] + server_setup(),
);
$kept = Flash::take_form(1);
check(
    'a refused form keeps its entries without passwords and keys',
    $kept['host'] === 'badhost!' &&
        $kept['port'] === '' &&
        $kept['username'] === 'user@example.test' &&
        $kept['enabled'] &&
        !$kept['force_from'] &&
        !isset($kept['api_domain']) &&
        !str_contains(serialize($kept), 'made-up'),
    $kept,
);
check('the entries are shown once', Flash::take_form(1) === []);
$errors = Connections::promote('gone', server_setup());
check('a saved connection that is gone counts as a refused form', count($errors) === 1 && Settings::$refused, $errors);

// A mail service
$errors = Settings::save_setup(service_setup());
check(
    'a mail service needs only a key',
    $errors === [] && Settings::enabled() && Settings::api()['key'] === 'made-up-key-4711',
    $errors,
);
check('the key is stored encrypted', !str_contains(serialize(get_option(Settings::OPTION)), 'made-up-key-4711'));
$errors = Settings::save_setup(['mailer' => 'brevo', 'api_key' => ''] + service_setup());
check(
    'an incomplete change does not stop sending that works',
    $errors !== [] &&
        Settings::$refused &&
        Settings::mailer() === 'resend' &&
        Settings::api()['key'] === 'made-up-key-4711' &&
        Settings::enabled(),
    $errors,
);
Settings::update(['enabled' => false]);
Settings::save_setup(['mailer' => 'brevo', 'api_key' => ''] + service_setup());
check('the key does not go to another service', Settings::api()['key'] === '' && !Settings::enabled());

// Further addresses
$errors = Settings::save_setup(
    ['reply_to' => 'nobody', 'bcc' => 'a@example.test, b@example.test', 'bounce_to' => 'bounce@example.test'] +
        service_setup(),
);
check('further addresses have to be single valid addresses', count($errors) === 2 && Settings::$refused, $errors);
$errors = Settings::save_setup(
    ['reply_to' => 'office@example.test', 'bcc' => 'copy@example.test', 'bounce_to' => 'bounce@example.test'] +
        service_setup(),
);
$errors = array_merge($errors, Settings::save_setup(service_setup()));
check(
    'a form without these fields keeps them',
    $errors === [] &&
        Settings::get()['reply_to'] === 'office@example.test' &&
        Settings::get()['bcc'] === 'copy@example.test' &&
        Settings::get()['bounce_to'] === 'bounce@example.test',
    $errors,
);

// A Google account
if (Connections::oauth_available()) {
    $account =
        [
            'host' => 'smtp.gmail.com',
            'auth' => 'google',
            'username' => 'person@example.test',
            'oauth_client_id' => 'client-1',
            'oauth_client_secret' => '',
        ] + server_setup();
    Settings::save_setup(['oauth_client_secret' => 'made-up-secret'] + $account);
    Settings::update(['oauth_refresh_token' => Vault::lock('made-up-token'), 'enabled' => true]);
    $errors = Settings::save_setup(['username' => 'Person@example.test', 'from_name' => 'Renamed'] + $account);
    check(
        'a save with the same account keeps it connected',
        $errors === [] &&
            Settings::enabled() &&
            (Settings::oauth()['refresh_token'] ?? '') === 'made-up-token' &&
            Settings::oauth()['client_secret'] === 'made-up-secret',
        $errors,
    );
    $errors = Settings::save_setup(['username' => 'other@example.test'] + $account);
    check(
        'another user name ends the connection of the account',
        count($errors) === 1 &&
            !Settings::$refused &&
            !Settings::enabled() &&
            Settings::oauth() === [] &&
            Settings::oauth(false)['client_secret'] === 'made-up-secret',
        $errors,
    );
    $errors = Settings::save_setup(server_setup());
    check(
        'a password instead of the account clears its data',
        $errors === [] &&
            array_filter(
                array_intersect_key(
                    Settings::get(),
                    array_flip(['oauth_client_id', 'oauth_client_secret', 'oauth_tenant', 'oauth_refresh_token']),
                ),
            ) === [],
        $errors,
    );
}

// Options
$errors = Settings::save_options([
    'rate' => '-1',
    'summary_to' => 'nobody',
    'retention' => 31,
    'rate_period' => 'century',
]);
$saved = Settings::get();
check(
    'options outside their range are reported or replaced',
    count($errors) === 2 &&
        (int) $saved['rate'] === 0 &&
        $saved['summary_to'] === '' &&
        (int) $saved['retention'] === 30 &&
        $saved['rate_period'] === 'hour',
    [$errors, $saved],
);
$errors = Settings::save_options([
    'rate' => '50',
    'summary_to' => 'admin@example.test',
    'retention' => 90,
    'rate_period' => 'day',
]);
$saved = Settings::get();
check(
    'options inside their range are saved',
    $errors === [] &&
        (int) $saved['rate'] === 50 &&
        $saved['summary_to'] === 'admin@example.test' &&
        (int) $saved['retention'] === 90 &&
        $saved['rate_period'] === 'day',
    [$errors, $saved],
);

// Options that are saved elsewhere too
Settings::keep_failed(true);
$errors = Settings::save_options(['retention' => 90]);
check(
    'a form without the report and the box for failed emails keeps both',
    $errors === [] && Settings::get()['summary_to'] === 'admin@example.test' && Settings::get()['keep_failed'] === true,
    $errors,
);
Settings::save_options(['retention' => 90, 'summary_to' => '', 'keep_failed' => '']);
check('empty values turn both off', Settings::get()['summary_to'] === '' && Settings::get()['keep_failed'] === false);
$errors = Settings::save_summary(' report@example.test ');
check(
    'the address for the report can be saved alone',
    $errors === [] &&
        Settings::get()['summary_to'] === 'report@example.test' &&
        (int) Settings::get()['retention'] === 90,
    $errors,
);
$errors = Settings::save_summary('nobody');
check(
    'an invalid address keeps the saved one',
    count($errors) === 1 && Settings::get()['summary_to'] === 'report@example.test',
    $errors,
);

// What was never saved stays out
reset_plugin();
Settings::save_options(['queue' => '1', 'retention' => 90]);
$raw = get_option(Settings::OPTION);
check(
    'saving the options does not store a mail server or a sender',
    is_array($raw) &&
        $raw['queue'] === true &&
        !isset($raw['host']) &&
        !isset($raw['port']) &&
        !isset($raw['from']) &&
        (int) Settings::get()['port'] === 587,
    $raw,
);

// Encryption of the saved values
$sealed = Vault::lock('secret text');
check(
    'an encrypted value can be read again and differs each time',
    Vault::unlock($sealed) === 'secret text' && Vault::lock('secret text') !== $sealed,
);
check('a changed value is not accepted', Vault::unlock(substr($sealed, 0, -4) . 'AAAA') === '');

$errors = Settings::save_setup(['port' => 65536] + server_setup());
check(
    'a wrong port is answered with the range of ports',
    $errors === ['The port must be a number between 1 and 65535.'],
    $errors,
);

// Access data in wp-config.php
$saved_server = [
    'mailer' => 'smtp',
    'host' => 'smtp.example.test',
    'auth' => 'password',
    'username' => 'user@example.test',
    'password' => 'made-up-password',
];
$saved_service = static fn(string $service): array => ['mailer' => $service, 'api' => ['key' => 'made-up-key-4711']];
check(
    'without constants no server and no service gets access data',
    !Settings::password_bound_to('smtp.example.test') && !Settings::api_key_bound_to('resend'),
);
check(
    'and none of them would replace a saved connection',
    Settings::overriding_constant($saved_server) === '' &&
        Settings::overriding_constant($saved_service('brevo')) === '' &&
        Settings::unusable_constants() === [],
);
define('S_EDV_MAIL_PASSWORD', 'made-up-constant');
define('S_EDV_MAIL_API_KEY', 'made-up-constant');
define('S_EDV_MAIL_API_SERVICE', 'brevo');
check(
    'a password applies to every server, a key only to its service',
    Settings::password_bound_to('smtp.example.test') &&
        Settings::api_key_bound_to('brevo') &&
        !Settings::api_key_bound_to('resend'),
);
$constants = [
    Settings::overriding_constant($saved_server),
    Settings::overriding_constant(['password' => 'made-up-constant'] + $saved_server),
    Settings::overriding_constant(['auth' => 'none'] + $saved_server),
    Settings::overriding_constant($saved_service('brevo')),
    Settings::overriding_constant($saved_service('resend')),
];
check(
    'the constant is named that would replace a different password or key of a saved connection',
    $constants === ['S_EDV_MAIL_PASSWORD', '', '', 'S_EDV_MAIL_API_KEY', ''],
    $constants,
);
Settings::save_setup(server_setup());
check(
    'the password from wp-config.php counts before the saved one',
    Settings::password() === 'made-up-constant' && !Settings::password_unused(),
);
Settings::save_setup(service_setup());
check(
    'a key for another service is not used, and that is reported',
    Settings::api()['key'] === 'made-up-key-4711' && Settings::api_key_unused(),
);
Settings::save_setup(['mailer' => 'brevo'] + service_setup());
check(
    'for its own service it counts before the saved one',
    Settings::api()['key'] === 'made-up-constant' && !Settings::api_key_unused(),
);

// The defaults of a network
reset_plugin();
Network::$exists = true;
$defaults = [
    'host' => 'relay.example.test',
    'port' => '465',
    'encryption' => 'ssl',
    'username' => 'user@example.test',
    'from' => 'network@example.test',
];
foreach (
    [
        'a host that is no name' => ['host' => 'bad host!'],
        'a port outside the range' => ['port' => '70000'],
        'no port' => ['port' => ''],
        'an unknown encryption' => ['encryption' => 'rot13'],
        'a sender that is no address' => ['from' => 'nobody'],
        'a user name without encryption' => ['encryption' => 'none'],
    ] as $what => $change
) {
    delete_site_option(Settings::NETWORK);
    $errors = Settings::save_network($change + $defaults);
    check(
        "refused for the network: $what",
        count($errors) === 1 && get_site_option(Settings::NETWORK) === false,
        $errors,
    );
}
foreach (
    [
        'a user name without encryption on this server' => ['host' => 'localhost', 'encryption' => 'none'],
        'another server without encryption and user name' => ['encryption' => 'none', 'username' => ''],
        'neither a server nor a sender' => ['host' => '', 'from' => ''],
    ] as $what => $change
) {
    $errors = Settings::save_network($change + $defaults);
    check(
        "accepted for the network: $what",
        $errors === [] && array_intersect_key(Settings::network_defaults(), $change) === $change,
        [$errors, Settings::network_defaults()],
    );
}
Settings::update(['from' => 'own@example.test']);
$errors = Settings::save_network(['host' => ' Relay.Example.test '] + $defaults);
$saved = array_intersect_key(Settings::get(), $defaults);
check(
    'the defaults apply to every field a website has not saved itself',
    $errors === [] && $saved == ['port' => 465, 'from' => 'own@example.test'] + $defaults,
    [$errors, $saved],
);
check(
    'the password from wp-config.php only goes to the server of the network',
    Settings::password_bound_to('relay.example.test') && !Settings::password_bound_to('smtp.example.test'),
);
Settings::update(['host' => 'smtp.example.test']);
check(
    'a password that stays unused for another server is reported',
    Settings::password_unused() && Settings::password() === '',
);
Settings::update(['password' => Vault::lock('made-up-password')]);
check('but not if one is saved for it', !Settings::password_unused() && Settings::password() === 'made-up-password');
$problems = [Connections::rule_problem(['type' => 'source', 'pattern' => 'not-installed'])];
Network::$exists = false;
$problems[] = Connections::rule_problem(['type' => 'source', 'pattern' => 'not-installed']);
Network::$exists = true;
check(
    'only on a single website a rule tells that a plugin is not installed',
    $problems[0] === '' && $problems[1] !== '',
    $problems,
);
check(
    'the administrators of the network manage the plugin',
    Settings::capability() === 'manage_network_options' && !Settings::restricted() && Host::allowed('10.0.0.6'),
);
Settings::save_network(['host' => '10.0.0.5', 'site_admins' => '1'] + $defaults);
check(
    'they can hand it to those of the websites, who reach no private server except the one of the network',
    Settings::capability() === 'manage_options' &&
        Settings::restricted() &&
        Host::allowed('10.0.0.5') &&
        !Host::allowed('10.0.0.6'),
    Settings::network_defaults(),
);
Settings::save_network(['host' => '10.0.0.5'] + $defaults);
Settings::save_network(['host' => '10.0.0.5'] + $defaults);
check(
    'after they took it back, the servers chosen meanwhile still have to be on the internet',
    Settings::capability() === 'manage_network_options' && !Settings::restricted() && !Host::allowed('10.0.0.6'),
);
Network::$exists = false;
delete_site_option(Settings::NETWORK);
$refuse = static fn($query) => preg_match('/^\s*(INSERT|UPDATE)/', (string) $query) === 1 &&
str_contains((string) $query, Settings::NETWORK)
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $refuse);
$GLOBALS['wpdb']->suppress_errors(true);
$errors = Settings::save_network($defaults);
$GLOBALS['wpdb']->suppress_errors(false);
remove_filter('query', $refuse);
check('network defaults the database did not store are reported', count($errors) === 1, $errors);
check(
    'stored ones are not, also without a change',
    Settings::save_network($defaults) === [] && Settings::save_network($defaults) === [],
);
delete_site_option(Settings::NETWORK);

// Server and user name in wp-config.php. They stay defined, so these checks come last.
reset_plugin();
Settings::save_setup(server_setup());
define('S_EDV_MAIL_USERNAME', ' named@example.test ');
define('S_EDV_MAIL_HOST', 'smtp://mail.example.test');
check(
    'the user name from wp-config.php replaces the saved one',
    Settings::get()['username'] === 'named@example.test' &&
        Settings::overriding_constant(['password' => 'made-up-constant'] + $saved_server) === 'S_EDV_MAIL_USERNAME',
    Settings::get()['username'],
);
check(
    'a server name with a typing error is reported and changes nothing',
    Settings::unusable_constants() === ['S_EDV_MAIL_HOST'] && Settings::get()['host'] === 'smtp.example.test',
    Settings::unusable_constants(),
);

// Code of the website that changes a setting on its way out of the database
reset_plugin();
Settings::save_setup(service_setup());
$fixed = static fn($settings) => is_array($settings) ? ['reply_to' => 'fixed@example.test'] + $settings : $settings;
add_filter('option_' . Settings::OPTION, $fixed);
Settings::get();
$stored = [Settings::update(['hide_subject' => true]), Settings::update(['hide_subject' => false])];
remove_filter('option_' . Settings::OPTION, $fixed);
check('settings can be stored next to a filter for them', $stored === [true, true], $stored);

// Code of the website sets an encrypted target, which looks different each time
reset_plugin();
$fixed = static fn(): array => ['webhook' => ['url' => Vault::lock('https://example.com/code')]];
add_filter('pre_option_' . Alerts::OPTION, $fixed);
Alerts::channels();
$problems = Settings::save_setup(service_setup());
remove_filter('pre_option_' . Alerts::OPTION, $fixed);
check('the setup can be saved next to an alert target from the code', Settings::ready(), [$problems, Settings::get()]);

// Somebody else saves at the same moment, next to code of the website that only looks at the option
reset_plugin();
$look = static fn($value) => $value;
add_filter('pre_option_' . Alerts::OPTION, $look);
$other = static function (string $query) use (&$other): string {
    if (str_contains($query, 'GET_LOCK')) {
        remove_filter('query', $other);
        Alerts::save(['slack_url' => 'https://example.com/slack']);
    }
    return $query;
};
add_filter('query', $other);
$errors = Alerts::save(['email_to' => 'admin@example.test']);
remove_filter('pre_option_' . Alerts::OPTION, $look);
check(
    'a change of somebody else is noticed although a filter looks at the option',
    count($errors) === 1 && Alerts::stored()['slack'] !== '',
    [$errors, Alerts::stored()],
);

// Code of the website that gives an option a default
reset_plugin();
$default = static fn(): array => [];
add_filter('default_option_' . Alerts::OPTION, $default);
Settings::get();
Alerts::stored();
$errors = Alerts::save(['email_to' => 'admin@example.test']);
remove_filter('default_option_' . Alerts::OPTION, $default);
check(
    'the first alert address can be stored next to a default for it',
    $errors === [] && Alerts::stored()['email']['to'] === 'admin@example.test',
    $errors,
);

finish();
