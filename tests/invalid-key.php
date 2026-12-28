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
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\Vault;

// A typing error in wp-config.php
define('S_EDV_MAIL_KEY', 'too-short');

require __DIR__ . '/bootstrap.php';

global $wpdb;

reset_plugin();
Settings::update([
    'mailer' => 'smtp',
    'host' => 'smtp.example.test',
    'auth' => 'none',
    'from' => 'sender@example.test',
    'enabled' => true,
]);
$now = gmdate('Y-m-d H:i:s');
$wpdb->insert(Queue::table(), [
    'state' => 'queued',
    'created_at' => $now,
    'queued_at' => $now,
    'expires_at' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS),
    'payload' => 'stored with the right key',
]);
check('sending is on although the key cannot be used', Transport::active() && Vault::key_invalid());
define('SECRET_KEY', AUTH_KEY);
check('with a key of its own the plugin does not depend on those of WordPress', !Vault::key_in_database());
Queue::run();
check(
    'waiting emails keep their content until the key is corrected',
    Queue::counts() === ['queued' => 1] &&
        $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i', Queue::table())) === 'stored with the right key' &&
        last_entry() === [],
    [Queue::counts(), last_entry()],
);

$before = Settings::stored();
$errors = array_merge(
    Settings::save_setup(service_setup()),
    Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'resend', 'api_key' => 'made-up-key-4711']]),
    Alerts::save(['webhook_url' => 'https://example.com/hook']),
    [Transfer::export_problem()],
);
check(
    'nothing is saved or exported with it, and every form says why',
    count(preg_grep('/^S_EDV_MAIL_KEY in wp-config\.php is not a valid encryption key/', $errors)) === 4 &&
        count($errors) === 4 &&
        Settings::stored() === $before &&
        Connections::stored() === [] &&
        Alerts::channels() === [] &&
        Transfer::export('made-up-passphrase') === '',
    $errors,
);

finish();
