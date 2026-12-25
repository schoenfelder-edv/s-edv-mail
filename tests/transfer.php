<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transfer;

require __DIR__ . '/bootstrap.php';

const PASSPHRASE = 'made-up-passphrase';

/**
 * Everything an import may change.
 */
function settings(): array
{
    return array_map('get_option', [Settings::OPTION, Connections::OPTION, Alerts::OPTION]);
}

reset_plugin();
Settings::save_setup(server_setup());
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => 'second-key-4711']]);
Connections::save(['backup' => 'second', 'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'second']]]);
Alerts::save(['email_to' => 'admin@example.test', 'email_connection' => 'second', 'webhook_url' => 'https://example.com/hook']);
Settings::save_options(['queue' => 1, 'rate' => 40, 'rate_period' => 'day', 'retention' => 7]);
$file = Transfer::export(PASSPHRASE);
check('the file is encrypted', !str_contains($file, 'smtp.example.test') && !str_contains($file, 'second'));

reset_plugin();
Settings::save_setup(service_setup());
Settings::save_options(['queue' => 1, 'retention' => 30, 'rate_period' => 'hour']);
$before = settings();
check('a wrong passphrase changes nothing', Transfer::import($file, 'another-passphrase')['state'] === 'unreadable' && settings() === $before);

wp_mail('a@example.test', 'Waiting', 'Text');
global $wpdb;
$wpdb->query($wpdb->prepare('UPDATE %i SET created_at = %s', Queue::table(), gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS)));
$result = Transfer::import($file, PASSPHRASE);
check('waiting emails are not deleted without a confirmation', $result === ['state' => 'confirm', 'lost' => 1] && settings() === $before && Queue::waiting() === 1, $result);

// The last option cannot be stored
$block = static fn($new, $old) => Transfer::rehearsing() ? $new : $old;
add_filter('pre_update_option_' . Alerts::OPTION, $block, 10, 2);
$result = Transfer::import($file, PASSPHRASE, 1);
remove_filter('pre_update_option_' . Alerts::OPTION, $block, 10);
check('an import that breaks off restores the former settings', $result['state'] === 'failed' && settings() == $before && Queue::waiting() === 1, [$result, settings(), $before]);

$result = Transfer::import($file, PASSPHRASE, 1);
$saved = Settings::get();
check('a complete import takes over everything and leaves sending off', $result === ['state' => 'done', 'notes' => []] && !Settings::enabled() && $saved['host'] === 'smtp.example.test'
    && Settings::password() === 'made-up-password' && $saved['backup'] === 'second' && $saved['routes'][0]['connection'] === 'second' && (int) $saved['rate'] === 40 && Settings::retention() === 7
    && isset(Connections::all()['second']) && Alerts::stored()['email']['connection'] === 'second' && Queue::waiting() === 0, [$result, $saved]);
check('a second import of the same file changes nothing', Transfer::import($file, PASSPHRASE)['state'] === 'done' && count(Connections::stored()) === 1);

finish();
