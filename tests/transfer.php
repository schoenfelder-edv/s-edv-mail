<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transfer;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

const PASSPHRASE = 'made-up-passphrase';

/**
 * Everything an import may change.
 */
function settings(): array
{
    return array_map('get_option', [Settings::OPTION, Connections::OPTION, Alerts::OPTION]);
}

/**
 * The settings file with other content, encrypted with the same passphrase.
 */
function changed(string $file, callable $change): string
{
    $outer = json_decode($file, true);
    $nonce = base64_decode($outer['nonce']);
    $key = hash_pbkdf2(
        'sha256',
        PASSPHRASE,
        base64_decode($outer['salt']),
        $outer['iterations'],
        SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        true,
    );
    $content = $change(json_decode(sodium_crypto_secretbox_open(base64_decode($outer['data']), $nonce, $key), true));
    return (string) wp_json_encode(
        ['data' => base64_encode(sodium_crypto_secretbox(wp_json_encode($content), $nonce, $key))] + $outer,
    );
}

reset_plugin();
Settings::save_setup(server_setup());
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => 'second-key-4711']]);
Connections::save([
    'backup' => 'second',
    'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'second']],
]);
Alerts::save([
    'email_to' => 'admin@example.test',
    'email_connection' => 'second',
    'webhook_url' => 'https://example.com/hook',
]);
Settings::save_options(['queue' => 1, 'rate' => 40, 'rate_period' => 'day', 'retention' => 7]);
$file = Transfer::export(PASSPHRASE);
check('the file is encrypted', !str_contains($file, 'smtp.example.test') && !str_contains($file, 'second'));

// Files that somebody chose by mistake
$content = (array) json_decode($file, true);
check(
    'a settings file is recognized up to the largest size',
    Transfer::recognizes($file) &&
        Transfer::recognizes(str_pad($file, Transfer::MAX_BYTES)) &&
        !Transfer::recognizes(str_pad($file, Transfer::MAX_BYTES + 1)),
);
foreach (
    [
        'an empty file' => '',
        'a file that was cut off' => substr($file, 0, -1),
        'a file that is no JSON' => 'Subject,Recipient',
        'JSON without fields' => '"s-edv-mail-settings"',
        'the file of another plugin' => (string) wp_json_encode(['format' => 'other-settings'] + $content),
        'a file that does not name its format' => (string) wp_json_encode(array_diff_key($content, ['format' => ''])),
        'a file of a later version' => (string) wp_json_encode(['version' => 2] + $content),
    ] as $what => $other
) {
    check(
        "not recognized as a settings file: $what",
        !Transfer::recognizes($other) && Transfer::import($other, PASSPHRASE)['state'] === 'unreadable',
        $other,
    );
}

reset_plugin();
Settings::save_setup(service_setup());
Settings::save_options(['queue' => 1, 'retention' => 30, 'rate_period' => 'hour']);
$before = settings();
check(
    'a wrong passphrase changes nothing',
    Transfer::import($file, 'another-passphrase')['state'] === 'unreadable' && settings() === $before,
);

// Files with the right passphrase whose content does not fit
foreach (
    [
        'without a part' => [
            static fn(array $content): array => array_diff_key($content, ['alerts' => '']),
            ['The part “alerts” of the settings file is missing or damaged.'],
        ],
        'without its marks' => [
            static fn(array $content): array => ['secrets' => 'yes'] + $content,
            ['The part “secrets, backup” of the settings file is missing or damaged.'],
        ],
        'with a connection that is none' => [
            static fn(array $content): array => ['connections' => ['second' => 'resend']] + $content,
            ['The part “connections” of the settings file is missing or damaged.'],
        ],
        'with too many connections' => [
            static fn(array $content): array => ['connections' => array_fill(1, Connections::MAX_CONNECTIONS + 1, [])] +
                $content,
            ['The maximum number of additional connections is reached.'],
        ],
        'with an empty rule and an unknown storage time' => [
            static fn(array $content): array => [
                'routes' => [['pattern' => ' ']],
                'options' => ['retention' => 8] + $content['options'],
            ] + $content,
            [
                'Rule 1 was not saved because the value is empty.',
                'The storage time or the period of the send limit in the settings file is not known.',
            ],
        ],
    ] as $what => [$change, $problems]
) {
    $result = Transfer::import(changed($file, $change), PASSPHRASE);
    check(
        "refused with the reason: a settings file $what",
        $result === ['state' => 'refused', 'problems' => $problems] && settings() === $before,
        $result,
    );
}

global $wpdb;
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
$refused = static fn(array $content): array => [
    'backup' => 'missing',
    'options' => ['summary_to' => 'gone@example.test'] + $content['options'],
] + $content;
check(
    'a refused settings file releases no blocked address',
    Transfer::import(changed($file, $refused), PASSPHRASE)['state'] === 'refused' && Blocked::total() === 1,
    Blocked::rows(1),
);

wp_mail('a@example.test', 'Waiting', 'Text');
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET created_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS),
    ),
);
$result = Transfer::import($file, PASSPHRASE);
check(
    'waiting emails are not deleted without a confirmation',
    $result === ['state' => 'confirm', 'lost' => 1] && settings() === $before && Queue::waiting() === 1,
    $result,
);

// The last option cannot be stored
$block = static fn($new, $old) => Transfer::rehearsing() ? $new : $old;
add_filter('pre_update_option_' . Alerts::OPTION, $block, 10, 2);
$result = Transfer::import($file, PASSPHRASE, 1);
remove_filter('pre_update_option_' . Alerts::OPTION, $block, 10);
check(
    'an import that breaks off restores the former settings',
    $result['state'] === 'failed' && settings() == $before && Queue::waiting() === 1,
    [$result, settings(), $before],
);

$result = Transfer::import($file, PASSPHRASE, 1);
$saved = Settings::get();
check(
    'a complete import takes over everything and leaves sending off',
    $result === ['state' => 'done', 'notes' => []] &&
        !Settings::enabled() &&
        $saved['host'] === 'smtp.example.test' &&
        Settings::password() === 'made-up-password' &&
        $saved['backup'] === 'second' &&
        $saved['routes'][0]['connection'] === 'second' &&
        (int) $saved['rate'] === 40 &&
        Settings::retention() === 7 &&
        isset(Connections::all()['second']) &&
        Alerts::stored()['email']['connection'] === 'second' &&
        Queue::waiting() === 0,
    [$result, $saved],
);
check(
    'a second import of the same file changes nothing',
    Transfer::import($file, PASSPHRASE)['state'] === 'done' && count(Connections::stored()) === 1,
);

// What the forms store although it is incomplete
$sms = sprintf(
    __('Alert channel “%s” is not completely set up. Add what is missing in the “Alerts” tab.', 's-edv-mail'),
    Alerts::labels()['sms'],
);
Alerts::save([
    'email_to' => 'admin@example.test',
    'email_connection' => 'second',
    'sms_account' => 'AC' . str_repeat('0', 32),
    'sms_token' => 'made-up-token',
    'sms_from' => '+491234567',
]);
$result = Transfer::import(Transfer::export(PASSPHRASE), PASSPHRASE);
check(
    'a file with an alert channel that lacks its recipient is accepted with a note',
    $result === ['state' => 'done', 'notes' => [$sms]] && Alerts::stored()['sms']['from'] === '+491234567',
    $result,
);
Connections::save(['connections' => ['second' => ['delete' => '1']]]);
$result = Transfer::import(Transfer::export(PASSPHRASE), PASSPHRASE);
check(
    'so is one whose connection for alert emails was deleted',
    $result === ['state' => 'done', 'notes' => [Alerts::connection_problem(), $sms]] &&
        Alerts::connection_problem() !== '',
    $result,
);

Alerts::save(['webhook_url' => 'https://example.com/new', 'webhook_token_remove' => '1']);
$export = Transfer::export(PASSPHRASE);
Alerts::save(['webhook_url' => 'https://example.com/old', 'webhook_token' => 'made-up-token']);
$result = Transfer::import($export, PASSPHRASE);
$webhook = Alerts::config()['webhook'];
check(
    'a webhook without a token replaces one with a token',
    $result['state'] === 'done' && $webhook === ['url' => 'https://example.com/new', 'token' => ''],
    [$result, $webhook],
);

// A file without passwords, as a website with locked file changes creates it
reset_plugin();
Settings::save_setup(server_setup());
$spare = [
    'label' => 'Spare',
    'mailer' => 'smtp',
    'host' => 'spare.example.test',
    'port' => 587,
    'encryption' => 'tls',
    'auth' => 'password',
    'username' => 'spare@example.test',
    'password' => 'made-up-password',
];
Connections::save(['new' => $spare]);
$content = [];
$bare = changed(Transfer::export(PASSPHRASE), static function (array $plain) use (&$content): array {
    return $content = ['secrets' => false] + $plain;
});
$saved = [];
foreach (['the same mailboxes' => 'USER', 'other mailboxes' => 'other'] as $what => $name) {
    Settings::save_setup(['username' => $name . '@example.test', 'password' => 'made-up-password'] + server_setup());
    Connections::save([
        'connections' => [
            'spare' => ['username' => $name === 'other' ? 'other@example.test' : 'SPARE@example.test'] + $spare,
        ],
    ]);
    $result = Transfer::import($bare, PASSPHRASE);
    $saved[$what] = [
        $result['state'],
        count($result['notes'] ?? []),
        Settings::password(),
        Vault::unlock(Connections::stored()['spare']['password']),
    ];
}
check(
    'a file without passwords keeps the saved ones only for the same mailboxes and names the missing ones',
    $saved === [
        'the same mailboxes' => ['done', 0, 'made-up-password', 'made-up-password'],
        'other mailboxes' => ['done', 2, '', ''],
    ],
    $saved,
);
check(
    'the time of the last change of the connection is no part of the file, an import notes its own',
    !str_contains((string) wp_json_encode($content), 'way_since') && (Settings::get()['way_since'] ?? '') !== '',
    $content['setup'],
);

// The accounts of another website do not match the keys of this one. WordPress before 6.9 has no sign-in with an account
// and refuses a file with one.
$sign_in = Connections::oauth_available();
$accounts = static function (string $website) use ($sign_in): void {
    reset_plugin();
    $digit = $website === 'first' ? '1' : '2';
    Settings::save_setup(server_setup());
    if ($sign_in) {
        Settings::update([
            'host' => 'smtp.gmail.com',
            'auth' => 'google',
            'oauth_client_id' => "client-$digit",
            'oauth_client_secret' => Vault::lock('made-up-secret'),
        ]);
    }
    Connections::save([
        'new' => [
            'label' => 'Spare',
            'mailer' => 'mailgun',
            'api_key' => 'made-up-key',
            'api_domain' => "mg.$website.example.test",
        ],
    ]);
    Alerts::save([
        'sms_account' => 'AC' . str_repeat($digit, 32),
        'sms_token' => str_repeat('a', 32),
        'sms_from' => '+491234567',
        'sms_to' => '+491234568',
        'telegram_token' => '123456789:' . str_repeat('a', 35),
        'telegram_chat' => '-100' . $digit,
    ]);
};
$keys = static fn(): array => array_map(static fn(string $sealed): bool => $sealed !== '', [
    'app' => Settings::get()['oauth_client_secret'],
    'mailgun' => Connections::stored()['spare']['api_key'],
    'sms' => Alerts::stored()['sms']['token'],
    'telegram' => Alerts::stored()['telegram']['token'],
]);
$accounts('first');
$bare = changed(Transfer::export(PASSPHRASE), static fn(array $plain): array => ['secrets' => false] + $plain);
$saved = [];
foreach (['first', 'second'] as $website) {
    $accounts($website);
    $result = Transfer::import($bare, PASSPHRASE);
    $saved[$website] = [$result['state'], count($result['notes'] ?? [])] + $keys();
}
check(
    'keys that belong to another account, app, chat or domain than the one in the file are not kept, and the import says so',
    $saved === [
        'first' => ['done', 0, 'app' => $sign_in, 'mailgun' => true, 'sms' => true, 'telegram' => true],
        'second' => ['done', $sign_in ? 4 : 3] + array_fill_keys(['app', 'mailgun', 'sms', 'telegram'], false),
    ],
    [$saved, $result],
);

// Passwords that the current key cannot read
$sealed = base64_encode(random_bytes(60));
$places = [
    'main' => [Settings::OPTION, ['password' => $sealed] + Settings::stored()],
    'connections' => [
        Connections::OPTION,
        ['second' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => $sealed]],
    ],
    'alerts' => [Alerts::OPTION, ['slack' => $sealed]],
];
foreach ($places as $place => [$option, $value]) {
    $former = get_option($option);
    update_option($option, $value);
    check(
        "no file without a password that cannot be read: $place",
        Vault::unreadable() === [$place] && Transfer::export_problem() !== '' && Transfer::export(PASSPHRASE) === '',
        Vault::unreadable(),
    );
    update_option($option, $former);
}
check(
    'with readable ones the file is created',
    Vault::unreadable() === [] &&
        Transfer::export_problem() === '' &&
        Transfer::recognizes(Transfer::export(PASSPHRASE)),
);

// A mail server set in wp-config.php
define('S_EDV_MAIL_HOST', 'other.example.test');
$result = Transfer::import($file, PASSPHRASE);
check(
    'the note names the server from wp-config.php when the password of the file does not belong to it',
    $result['state'] === 'done' &&
        count($result['notes']) === 1 &&
        str_contains($result['notes'][0], 'other.example.test') &&
        Settings::get()['host'] === 'other.example.test' &&
        Settings::password() === '',
    $result,
);

// The address for the weekly report
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
$taken = static fn(array $content): array => [
    'options' => ['summary_to' => 'gone@example.test'] + $content['options'],
] + $content;
$state = Transfer::import(changed($file, $taken), PASSPHRASE)['state'];
check(
    'an address for the report from a settings file is released',
    $state === 'done' && Blocked::total() === 0,
    $state,
);

finish();
