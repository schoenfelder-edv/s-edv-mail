<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

reset_plugin();
check('sending is off until it is set up', !Settings::enabled() && !Settings::ready());

// A mail server
foreach ([
    'a host that is no name' => ['host' => 'bad host!'],
    'a port outside the range' => ['port' => 70000],
    'an unknown encryption' => ['encryption' => 'rot13'],
    'a sign-in without encryption' => ['encryption' => 'none'],
    'a Google sign-in at another server' => ['auth' => 'google'],
    'a sender that is no address' => ['from' => 'nobody'],
    'an unknown sending method' => ['mailer' => 'pigeon'],
] as $what => $change) {
    $errors = Settings::save_setup($change + server_setup());
    check("refused: $what", $errors !== [] && Settings::$refused && get_option(Settings::OPTION) === false, $errors);
}
$errors = Settings::save_setup(['password' => ''] + server_setup());
check('without a password sending stays off, the rest is stored', $errors !== [] && !Settings::$refused && !Settings::enabled() && Settings::get()['host'] === 'smtp.example.test', $errors);
$errors = Settings::save_setup(server_setup());
check('a complete setup turns sending on', $errors === [] && Settings::enabled() && Settings::ready(), $errors);
check('the password is stored encrypted', !str_contains(serialize(get_option(Settings::OPTION)), 'made-up-password') && Settings::password() === 'made-up-password');
$errors = Settings::save_setup(['password' => ''] + server_setup());
check('an empty password field keeps the password', $errors === [] && Settings::password() === 'made-up-password', $errors);
$errors = Settings::save_setup(['password' => '', 'host' => 'smtp.example.org'] + server_setup());
check('the password does not go to another server', count($errors) === 1 && Settings::get()['host'] === 'smtp.example.test', $errors);

// The entries of a refused form
Flash::keep_form(1, ['host' => " bad\nhost! ", 'port' => ['70000'], 'client' => 'x', 'password' => 'made-up-password', 'api_key' => 'made-up-key-4711', 'oauth_client_secret' => 'made-up-secret'] + server_setup());
$kept = Flash::take_form(1);
check('a refused form keeps its entries without passwords and keys', $kept['host'] === 'badhost!' && $kept['port'] === '' && $kept['username'] === 'user@example.test' && $kept['enabled'] && !$kept['force_from'] && !isset($kept['api_domain']) && !str_contains(serialize($kept), 'made-up'), $kept);
check('the entries are shown once', Flash::take_form(1) === []);
$errors = Connections::promote('gone', server_setup());
check('a saved connection that is gone counts as a refused form', count($errors) === 1 && Settings::$refused, $errors);

// A mail service
$errors = Settings::save_setup(service_setup());
check('a mail service needs only a key', $errors === [] && Settings::enabled() && Settings::api()['key'] === 'made-up-key-4711', $errors);
check('the key is stored encrypted', !str_contains(serialize(get_option(Settings::OPTION)), 'made-up-key-4711'));
Settings::save_setup(['mailer' => 'brevo', 'api_key' => ''] + service_setup());
check('the key does not go to another service', Settings::api()['key'] === '' && !Settings::enabled());

// Options
$errors = Settings::save_options(['rate' => '-1', 'summary_to' => 'nobody', 'retention' => 31, 'rate_period' => 'century']);
$saved = Settings::get();
check('options outside their range are reported or replaced', count($errors) === 2 && (int) $saved['rate'] === 0 && $saved['summary_to'] === ''
    && (int) $saved['retention'] === 30 && $saved['rate_period'] === 'hour', [$errors, $saved]);
$errors = Settings::save_options(['rate' => '50', 'summary_to' => 'admin@example.test', 'retention' => 90, 'rate_period' => 'day']);
$saved = Settings::get();
check('options inside their range are saved', $errors === [] && (int) $saved['rate'] === 50 && $saved['summary_to'] === 'admin@example.test'
    && (int) $saved['retention'] === 90 && $saved['rate_period'] === 'day', [$errors, $saved]);

// What was never saved stays out
reset_plugin();
Settings::save_options(['queue' => '1', 'retention' => 90]);
$raw = get_option(Settings::OPTION);
check('saving the options does not store a mail server or a sender', is_array($raw) && $raw['queue'] === true && !isset($raw['host']) && !isset($raw['port']) && !isset($raw['from'])
    && (int) Settings::get()['port'] === 587, $raw);

// Encryption of the saved values
$sealed = Vault::lock('secret text');
check('an encrypted value can be read again and differs each time', Vault::unlock($sealed) === 'secret text' && Vault::lock('secret text') !== $sealed);
check('a changed value is not accepted', Vault::unlock(substr($sealed, 0, -4) . 'AAAA') === '');

finish();
