<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Takeover;

require __DIR__ . '/bootstrap.php';

/**
 * Stores a connection the way Post SMTP does it. Server and password are made up.
 */
function post_smtp(array $change = []): void
{
    update_option(
        'postman_options',
        $change + [
            'transport_type' => 'smtp',
            'hostname' => 'smtp.example.test',
            'port' => 25,
            'enc_type' => 'none',
            'auth_type' => 'login',
            'basic_auth_username' => 'user@example.test',
            'basic_auth_password' => base64_encode('made-up-password'),
            'sender_email' => 'sender@example.test',
            'sender_name' => 'Tests',
        ],
    );
}

/**
 * Seals the made-up password the way WP Mail SMTP and Easy WP SMTP do it.
 */
function sealed(string $key): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox('made-up-password', $nonce, $key));
}

/**
 * Stores a connection the way WP Mail SMTP does it, with this sealed password and this key. Easy WP SMTP uses the same form
 * under another name.
 */
function wp_mail_smtp(string $password, string $key, string $option = 'wp_mail_smtp'): void
{
    update_option($option . '_mail_key', base64_encode($key));
    update_option($option, [
        'mail' => ['mailer' => 'smtp', 'from_email' => 'sender@example.test', 'from_name' => 'Tests'],
        'smtp' => [
            'host' => 'smtp.example.test',
            'port' => 465,
            'encryption' => 'ssl',
            'auth' => true,
            'user' => 'user@example.test',
            'pass' => $password,
        ],
    ]);
}

/**
 * Stores a connection the way FluentSMTP does it, with the made-up password encrypted by this key and this salt.
 */
function fluent_smtp(string $key, string $salt, array $change = []): void
{
    $start = random_bytes(16);
    update_option('fluentmail-settings', [
        'misc' => ['default_connection' => 'main'],
        'connections' => [
            'main' => [
                'provider_settings' => $change + [
                    'provider' => 'smtp',
                    'host' => 'smtp.example.test',
                    'port' => '587',
                    'encryption' => 'tls',
                    'auth' => 'yes',
                    'username' => 'user@example.test',
                    'password' => base64_encode(
                        $start . openssl_encrypt('made-up-password' . $salt, 'aes-256-ctr', $key, 0, $start),
                    ),
                    'key_store' => 'db',
                    'sender_email' => 'sender@example.test',
                    'sender_name' => 'Tests',
                ],
            ],
        ],
    ]);
}

/**
 * True if the connection of this plugin is offered with its password, does not show it, and works after it was taken over.
 */
function taken(string $plugin): bool
{
    reset_plugin();
    $found = Takeover::found();
    return $found[$plugin]['password'] === 'ready' &&
        !str_contains(serialize($found), 'made-up-password') &&
        Takeover::take($plugin) === [] &&
        Settings::enabled() &&
        Settings::password() === 'made-up-password';
}

/**
 * True if the connection of this plugin is offered without its password, and sending stays off after it was taken over.
 */
function taken_without_password(string $plugin): bool
{
    reset_plugin();
    return Takeover::found()[$plugin]['password'] === 'missing' &&
        count(Takeover::take($plugin)) === 1 &&
        Settings::get()['host'] === 'smtp.example.test' &&
        Settings::password() === '' &&
        !Settings::enabled();
}

/**
 * Stores a connection the way SureMail does it, next to one that is not the default. Its password lacks the filling characters.
 */
function suremail(array $change = []): void
{
    $connection = $change + [
        'type' => 'SMTP',
        'host' => 'smtp.example.test',
        'port' => 587,
        'encryption' => 'TLS',
        'username' => 'user@example.test',
        'password' => rtrim(base64_encode('made-up-password'), '='),
        'from_email' => 'sender@example.test',
        'from_name' => 'Tests',
    ];
    update_option('suremails_connections', [
        'default_connection' => ['type' => 'SMTP', 'id' => 'second'],
        'connections' => ['first' => ['host' => 'other.example.test'] + $connection, 'second' => $connection],
    ]);
}

reset_plugin();
post_smtp();
check(
    'a sign-in without encryption is offered with STARTTLS',
    Takeover::found()['post-smtp']['encryption'] === 'tls' && Takeover::found()['post-smtp']['password'] === 'ready',
    Takeover::found(),
);
$errors = Takeover::take('post-smtp');
check(
    'what is offered can be taken over',
    $errors === [] &&
        Settings::enabled() &&
        Settings::get()['host'] === 'smtp.example.test' &&
        Settings::password() === 'made-up-password',
    $errors,
);

reset_plugin();
post_smtp(['hostname' => 'localhost']);
check(
    'a mail server on the same machine stays without encryption',
    Takeover::found()['post-smtp']['encryption'] === 'none' && Takeover::take('post-smtp') === [],
    Takeover::found(),
);
post_smtp(['auth_type' => 'none']);
check('so does a relay without a sign-in', Takeover::found()['post-smtp']['encryption'] === 'none', Takeover::found());

// Sender addresses this plugin does not store as they are
if (function_exists('idn_to_ascii')) {
    reset_plugin();
    post_smtp(['sender_email' => 'info@müller.example']);
    $errors = Takeover::take('post-smtp');
    check(
        'a sender domain with umlauts is stored in its technical form',
        $errors === [] && Settings::enabled() && Settings::get()['from'] === 'info@xn--mller-kva.example',
        [$errors, Settings::get()['from']],
    );
}
foreach (['büro@example.test', 'info@example.test, shop@example.test'] as $from) {
    reset_plugin();
    post_smtp(['sender_email' => $from]);
    $errors = Takeover::take('post-smtp');
    check(
        "a sender that cannot be used is left empty instead of changed: $from",
        count($errors) === 1 && Settings::get()['from'] === '' && !Settings::enabled(),
        [$errors, Settings::get()['from']],
    );
}

// Passwords that another plugin has sealed or encrypted
$key = sodium_crypto_secretbox_keygen();
foreach (['wp-mail-smtp' => 'wp_mail_smtp', 'easy-wp-smtp' => 'easy_wp_smtp'] as $plugin => $option) {
    wp_mail_smtp(sealed($key), $key, $option);
    check("$plugin: the sealed password is taken over", taken($plugin), Settings::get());
}
foreach (
    [
        'another key' => [sealed(sodium_crypto_secretbox_keygen()), $key],
        'a damaged key' => [sealed($key), substr($key, 1)],
        'a password that was cut off' => [substr(sealed($key), 0, 20), $key],
        'a password that is not sealed' => ['made-up-password', $key],
    ] as $what => [$password, $stored_key]
) {
    wp_mail_smtp($password, $stored_key);
    check(
        "wp-mail-smtp: with $what the password has to be entered",
        taken_without_password('wp-mail-smtp'),
        Settings::get(),
    );
}
reset_plugin();
Settings::save_setup(['username' => 'other@example.test', 'port' => 465, 'encryption' => 'ssl'] + server_setup());
wp_mail_smtp('made-up-password', $key);
$errors = Takeover::take('wp-mail-smtp');
check(
    'a password saved for another mailbox at the same server is not used',
    count($errors) === 1 && Settings::password() === '' && !Settings::enabled(),
    $errors,
);
fluent_smtp(LOGGED_IN_KEY, LOGGED_IN_SALT);
check('fluent-smtp: the encrypted password is taken over', taken('fluent-smtp'), Settings::get());
foreach (
    [
        'another key' => ['former-key', LOGGED_IN_SALT, []],
        'another salt' => [LOGGED_IN_KEY, 'former-salt', []],
        'a password that was cut off' => [LOGGED_IN_KEY, LOGGED_IN_SALT, ['password' => base64_encode('0123456789')]],
        'a password in wp-config.php' => [LOGGED_IN_KEY, LOGGED_IN_SALT, ['key_store' => 'wp_config']],
    ] as $what => $arguments
) {
    fluent_smtp(...$arguments);
    check(
        "fluent-smtp: with $what the password has to be entered",
        taken_without_password('fluent-smtp'),
        Settings::get(),
    );
}

suremail();
check(
    'suremails: the encoded password of the default connection is taken over',
    taken('suremails') && Settings::get()['host'] === 'smtp.example.test' && Settings::get()['encryption'] === 'tls',
    Settings::get(),
);
suremail(['type' => 'BREVO']);
check(
    'suremails: a connection that is no mail server is not offered',
    !isset(Takeover::found()['suremails']),
    Takeover::found(),
);

// Keys from wp-config.php count before the stored ones. They stay defined, so these checks come last.
define('WPMS_CRYPTO_KEY', sodium_crypto_secretbox_keygen());
wp_mail_smtp(sealed(WPMS_CRYPTO_KEY), $key);
check('wp-mail-smtp: a key from wp-config.php opens the password', taken('wp-mail-smtp'), Settings::get());
define('FLUENTMAIL_ENCRYPT_KEY', 'own-key');
define('FLUENTMAIL_ENCRYPT_SALT', 'own-salt');
fluent_smtp('own-key', 'own-salt');
check('fluent-smtp: so does its own one', taken('fluent-smtp'), Settings::get());

foreach (
    [
        'postman_options',
        'wp_mail_smtp',
        'wp_mail_smtp_mail_key',
        'easy_wp_smtp',
        'easy_wp_smtp_mail_key',
        'fluentmail-settings',
        'suremails_connections',
    ] as $option
) {
    delete_option($option);
}
finish();
