<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\OAuthFlow;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transfer;

require __DIR__ . '/bootstrap.php';

/**
 * Runs $do while the database refuses every change whose statement contains this text, and returns its result.
 */
function refusing(string $text, callable $do)
{
    global $wpdb;
    $refuse = static fn($query) => preg_match('/^\s*(UPDATE|INSERT|ALTER|DELETE)/i', (string) $query) === 1 &&
    str_contains((string) $query, $text)
        ? 'SELECT id FROM missing_table'
        : $query;
    add_filter('query', $refuse);
    $wpdb->suppress_errors(true);
    try {
        return $do();
    } finally {
        $wpdb->suppress_errors(false);
        remove_filter('query', $refuse);
    }
}

/**
 * The same, but the database gives up the whole transaction like after a deadlock.
 */
function deadlock(string $text, callable $do)
{
    $give_up = static function ($query) use ($text, &$give_up) {
        if (preg_match('/^\s*(UPDATE|INSERT|ALTER)/i', (string) $query) === 1 && str_contains((string) $query, $text)) {
            remove_filter('query', $give_up);
            $GLOBALS['wpdb']->query('ROLLBACK');
            return 'SELECT id FROM missing_table';
        }
        return $query;
    };
    add_filter('query', $give_up);
    $GLOBALS['wpdb']->suppress_errors(true);
    try {
        return $do();
    } finally {
        $GLOBALS['wpdb']->suppress_errors(false);
        remove_filter('query', $give_up);
    }
}

/**
 * End of the waiting time of the only email in the queue.
 */
function expires_at(): string
{
    global $wpdb;
    return (string) $wpdb->get_var($wpdb->prepare('SELECT expires_at FROM %i', Queue::table()));
}

/**
 * Runs $do while another plugin ends the transaction with every stored option and the database then refuses this text.
 */
function cut_short(string $text, callable $do)
{
    $commit = static fn() => $GLOBALS['wpdb']->query('COMMIT');
    add_action('updated_option', $commit);
    try {
        return refusing($text, $do);
    } finally {
        remove_action('updated_option', $commit);
    }
}

/**
 * Runs $do while the settings lie in a table without transactions and the database refuses this text.
 */
function without_transactions(string $text, callable $do)
{
    global $wpdb;
    $wpdb->query("ALTER TABLE $wpdb->options ENGINE=MyISAM");
    try {
        return refusing($text, $do);
    } finally {
        $wpdb->query("ALTER TABLE $wpdb->options ENGINE=InnoDB");
    }
}

/**
 * Runs $do while the database starts no transaction.
 */
function never_started(string $text, callable $do)
{
    $refuse = static fn($query) => $query === 'START TRANSACTION' ? 'SELECT id FROM missing_table' : $query;
    add_filter('query', $refuse);
    try {
        return refusing($text, $do);
    } finally {
        remove_filter('query', $refuse);
    }
}

/**
 * Runs $do while the database loses the connection before this text and with it what was changed until then.
 */
function reconnecting(string $text, callable $do)
{
    $lose = static function ($query) use ($text, &$lose) {
        if (preg_match('/^\s*(UPDATE|INSERT)/i', (string) $query) === 1 && str_contains((string) $query, $text)) {
            remove_filter('query', $lose);
            $GLOBALS['wpdb']->query('ROLLBACK');
        }
        return $query;
    };
    add_filter('query', $lose);
    try {
        return $do();
    } finally {
        remove_filter('query', $lose);
    }
}

const FAILURES = ['refusing', 'deadlock', 'cut_short', 'without_transactions', 'never_started'];

global $wpdb;
$not_stored = [Settings::not_stored()];

// A change of the send limit moves no email that already waits
$week = ['rate' => 1, 'rate_period' => 'week', 'retention' => 30, 'queue' => 1];
$none = ['rate' => 0] + $week;
foreach (
    ['a longer wait' => [$none, $week, 3], 'a shorter wait' => [$week, $none, 10]] as $what => [$before, $after, $days]
) {
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::save_options($before);
    wp_mail('a@example.test', 'Waiting', 'Text');
    $end = expires_at();
    $errors = refusing(
        "'" . Settings::OPTION . "'",
        static fn(): array => Settings::save_options(['summary_to' => 'b@example.test'] + $after),
    );
    check(
        "$what: a refused change leaves limit and report address",
        $errors === $not_stored && Settings::get()['rate'] === $before['rate'] && Settings::get()['summary_to'] === '',
        [$errors, Settings::get()],
    );
    $file = Transfer::export('made-up-passphrase');
    $errors = [...Settings::save_options($after), ...Settings::save_options($after)];
    $ends = [expires_at()];
    $ends[] = Transfer::import($file, 'made-up-passphrase')['state'] === 'done' ? expires_at() : '';
    Queue::purge();
    check(
        "$what: however often it is stored, the email ends when it was meant to",
        $errors === [] &&
            abs(strtotime("$end UTC") - time() - $days * DAY_IN_SECONDS) < MINUTE_IN_SECONDS &&
            $ends === [$end, $end] &&
            Queue::counts() === ['queued' => 1],
        [$errors, $end, $ends, Queue::counts()],
    );
}
$wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = NULL', Queue::table()));
update_option(Lifecycle::SCHEMA, 2);
Lifecycle::ensure();
$start = strtotime($wpdb->get_var($wpdb->prepare('SELECT queued_at FROM %i', Queue::table())) . ' UTC');
Settings::save_options($none);
check(
    'an email of version 1.0 gets its end with the update, before anybody changes the limit',
    strtotime(expires_at() . ' UTC') === $start + 10 * DAY_IN_SECONDS,
    [$start, expires_at()],
);

// Another main connection
$spare = [
    'label' => 'Spare',
    'host' => 'spare.example.test',
    'port' => 587,
    'encryption' => 'tls',
    'auth' => 'password',
    'username' => 'spare',
    'password' => 'made-up-password',
];
foreach (["'" . Settings::OPTION . "'", "'" . Connections::OPTION . "'", "'" . Alerts::OPTION . "'"] as $refused) {
    reset_plugin();
    Settings::save_setup(server_setup());
    Connections::save(['new' => $spare]);
    Connections::save([
        'backup' => 'spare',
        'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'spare']],
    ]);
    Alerts::save(['email_to' => 'owner@example.test', 'email_connection' => 'spare']);
    $all = static fn(): array => [Settings::get(), Connections::stored(), Alerts::stored()];
    $before = $all();
    Connections::$promoted = [];
    $errors = refusing($refused, static fn(): array => Connections::promote('spare', server_setup()));
    check(
        "with $refused refused, every connection stays where it was",
        $errors === $not_stored && Settings::$refused && Connections::$promoted === [] && $all() === $before,
        [$errors, array_keys(Connections::stored()), Settings::get()['host']],
    );
}
reset_plugin();
Settings::save_setup(server_setup());
Connections::save(['new' => $spare]);
$before = [Settings::get(), Connections::stored()];
$changed = ['password' => 'another-made-up-password', 'username' => 'other'] + $spare;
foreach (["'" . Connections::OPTION . "'", "'" . Settings::OPTION . "'", 'SET attempts = 0'] as $refused) {
    $errors = refusing(
        $refused,
        static fn(): array => Connections::save([
            'connections' => ['spare' => $changed],
            'backup' => 'spare',
        ]),
    );
    check(
        "with $refused refused, connections and backup connection stay",
        $errors === $not_stored && [Settings::get(), Connections::stored()] === $before,
        [$errors, Settings::get()['backup']],
    );
}
$errors = [];
$key = refusing("'" . Settings::OPTION . "'", static function () use ($spare, &$errors): string {
    return Connections::add_backup(['label' => 'Third'] + $spare, $errors);
});
check(
    'a backup connection the database refused is not added',
    $key === '' && $errors === $not_stored && [Settings::get(), Connections::stored()] === $before,
    [$key, $errors],
);
$errors = deadlock('SET attempts = 0', static fn(): array => Connections::promote('spare', server_setup()));
check(
    'after a deadlock no connection is lost',
    $errors === $not_stored && [Settings::get(), Connections::stored()] === $before,
    [$errors, array_keys(Connections::stored())],
);
Connections::save([
    'backup' => 'spare',
    'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'spare']],
]);
Alerts::save(['email_to' => 'owner@example.test', 'email_connection' => 'spare']);
$errors = Connections::promote('spare', server_setup());
check(
    'without a refusal the connections change places',
    $errors === [] &&
        Settings::get()['host'] === 'spare.example.test' &&
        Settings::get()['backup'] === '' &&
        Settings::get()['routes'][0]['connection'] === Connections::PRIMARY &&
        array_keys(Connections::stored()) === ['smtp-example-test'] &&
        Alerts::stored()['email']['connection'] === Connections::PRIMARY,
    [$errors, Settings::get(), Connections::stored()],
);

// Whatever the database does, a failed change leaves nothing behind
foreach (FAILURES as $way) {
    reset_plugin();
    Settings::save_setup(server_setup());
    Connections::save(['new' => $spare]);
    Connections::save(['backup' => 'spare']);
    Alerts::save(['email_to' => 'owner@example.test', 'email_connection' => 'spare']);
    $file = Transfer::export('made-up-passphrase');
    Alerts::save(['email_to' => 'second@example.test', 'email_connection' => 'spare']);
    $all = static fn(): array => [Settings::get(), Connections::stored(), Alerts::stored()];
    $before = $all();
    $fail = __NAMESPACE__ . '\\' . $way;
    $errors = $fail("'" . Alerts::OPTION . "'", static fn(): array => Connections::promote('spare', server_setup()));
    check("$way: another main connection", $errors === $not_stored && $all() === $before, [$errors, $all()]);
    $errors = $fail('SET pending', static fn(): array => Alerts::report_to('third@example.test'));
    check("$way: another address for alerts", $errors === $not_stored && $all() === $before, [$errors, $all()]);
    $state = $fail('SET pending', static fn(): array => Transfer::import($file, 'made-up-passphrase'))['state'];
    check("$way: an import", $state === 'failed' && $all() === $before, [$state, $all()]);
}
foreach (['deadlock', 'refusing', 'reconnecting'] as $way) {
    reset_plugin();
    Settings::save_setup(service_setup());
    Alerts::save(['email_to' => 'owner@example.test']);
    update_option(Alerts::STATE, ['email' => ['failures' => 3]], false);
    $before = [Alerts::stored(), get_option(Alerts::STATE)];
    $fail = __NAMESPACE__ . '\\' . $way;
    $errors = $fail("'" . Alerts::STATE . "'", static fn(): array => Alerts::report_to('new@example.test'));
    $after = [Alerts::stored(), get_option(Alerts::STATE)];
    check("$way: a lost change at the end is noticed", $errors === $not_stored && $after === $before, [
        $errors,
        $after,
    ]);
}
Settings::update(['rate' => 5]);
$other = static function ($query) use (&$other) {
    if ($query === 'START TRANSACTION') {
        remove_filter('query', $other);
        update_option(Settings::OPTION, ['rate' => 77] + get_option(Settings::OPTION));
    }
    return $query;
};
add_filter('query', $other);
$done = Settings::together(static fn(): bool => false);
check(
    'a change without success leaves what another request stored just before',
    !$done && Settings::get()['rate'] === 77,
);
$fail = static function (): bool {
    Settings::update(['rate' => 7]);
    $GLOBALS['wpdb']->query('COMMIT');
    // From here on the database takes no settings any more.
    add_filter('query', $GLOBALS['refuse_options']);
    return false;
};
$refuse_options = static fn($query) => preg_match('/^\s*UPDATE.*' . Settings::OPTION . '/s', (string) $query) === 1
    ? 'SELECT id FROM missing_table'
    : $query;
$wpdb->suppress_errors(true);
$done = Settings::together($fail);
remove_filter('query', $refuse_options);
$wpdb->suppress_errors(false);
check(
    'a part that cannot be taken back is reported as such',
    !$done && Settings::$partial && Settings::get()['rate'] === 7 && Settings::not_stored() !== $not_stored[0],
    [$done, Settings::$partial, Settings::get()['rate']],
);
$done = Settings::together(static function (): bool {
    Settings::update(['rate' => 8]);
    $GLOBALS['wpdb']->query('COMMIT');
    // Another request stores its own value before this one gives up.
    $stored = get_option(Settings::OPTION);
    add_filter(
        'query',
        $later = static function ($query) use (&$later, $stored) {
            if ($query === 'ROLLBACK') {
                remove_filter('query', $later);
                update_option(Settings::OPTION, ['rate' => 9] + $stored);
            }
            return $query;
        },
    );
    return false;
});
check(
    'what another request has stored meanwhile stays',
    !$done && Settings::get()['rate'] === 9,
    Settings::get()['rate'],
);

// A block that cannot be deleted
reset_plugin();
Settings::save_setup(service_setup());
Settings::save_summary('owner@example.test');
$file = Transfer::export('made-up-passphrase');
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'owner@example.test',
    'reason' => '',
]);
$keep = static fn($query) => str_starts_with((string) $query, 'DELETE FROM `' . Blocked::table())
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $keep);
$wpdb->suppress_errors(true);
$found = [
    Settings::save_summary('owner@example.test'),
    Settings::save_options(['summary_to' => 'owner@example.test', 'retention' => 30]),
    Transfer::import($file, 'made-up-passphrase')['notes'],
];
$wpdb->suppress_errors(false);
remove_filter('query', $keep);
check(
    'a report address that stays blocked is reported',
    Blocked::total() === 1 &&
        count(array_filter($found, static fn(array $texts): bool => str_contains(implode($texts), 'still blocked'))) ===
            3,
    $found,
);
check(
    'without a refusal it is released',
    Settings::save_summary('owner@example.test') === [] && Blocked::total() === 0,
);

// The setup and the address for the report
$before = Settings::get();
$errors = refusing(
    "'" . Settings::OPTION . "'",
    static fn(): array => [
        Settings::save_setup(['host' => 'other.example.test'] + server_setup()),
        Settings::save_summary('new@example.test'),
    ],
);
check(
    'a setup and a report address the database refused are reported',
    $errors[0] === $not_stored && count($errors[1]) === 1 && Settings::get() === $before,
    [$errors, Settings::get()],
);

// Open alerts
foreach (['save' => ['email_to' => 'new@example.test'], 'report_to' => 'new@example.test'] as $method => $entered) {
    reset_plugin();
    Settings::save_setup(service_setup());
    Alerts::save(['email_to' => 'owner@example.test']);
    answer(401, ['message' => 'API key is invalid']);
    wp_mail('a@example.test', 'Failed', 'Text');
    $pending = (int) last_entry()['pending'];
    $errors = refusing("'" . Alerts::OPTION . "'", static fn(): array => Alerts::$method($entered));
    check(
        "$method: open alerts stay while the new target is not stored",
        $pending > 0 &&
            $errors === $not_stored &&
            (int) last_entry()['pending'] === $pending &&
            Alerts::stored()['email']['to'] === 'owner@example.test',
        [$pending, $errors, last_entry()['pending'], Alerts::stored()['email']],
    );
    $errors = Alerts::$method($entered);
    check(
        "$method: nobody new receives the alerts of the past",
        $errors === [] && (int) last_entry()['pending'] === 0 && Alerts::stored()['email']['to'] === 'new@example.test',
        [$errors, last_entry()['pending'], Alerts::stored()['email']],
    );
}

// An update of the tables that the database refuses
foreach (
    [Log::table() => ['sent_at', 'reply_to'], Queue::table() => ['expires_at', 'next_try']] as $table => $columns
) {
    foreach ($columns as $column) {
        $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN %i', $table, $column));
        update_option(Lifecycle::SCHEMA, Lifecycle::VERSION - 1);
        refusing($column, [Lifecycle::class, 'ensure']);
        $states = [(int) get_option(Lifecycle::SCHEMA) === Lifecycle::VERSION];
        delete_transient('s_edv_mail_install_retry');
        Lifecycle::ensure();
        $states[] = (int) get_option(Lifecycle::SCHEMA) === Lifecycle::VERSION;
        $states[] = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $column)) === $column;
        check("a refused update of $column is tried again", $states === [false, true, true], $states);
    }
}

// The end of the waiting that version 1.0 did not store yet
reset_plugin();
Settings::save_setup(service_setup());
Settings::save_options($week);
wp_mail('a@example.test', 'Waiting', 'Text');
$end = expires_at();
$wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = NULL', Queue::table()));
update_option(Lifecycle::SCHEMA, Lifecycle::VERSION - 1);
[$schema, $stored] = refusing('SET expires_at', static function () use ($none): array {
    Lifecycle::ensure();
    return [(int) get_option(Lifecycle::SCHEMA), Settings::save_options($none)];
});
check(
    'as long as the end of the waiting is not stored, the update is not done and the send limit stays',
    $schema === Lifecycle::VERSION - 1 && $stored === $not_stored && Settings::get()['rate'] === $week['rate'],
    [$schema, $stored, Settings::get()['rate']],
);
delete_transient('s_edv_mail_install_retry');
Settings::save_options($none);
check(
    'a change of the send limit before the next update leaves the end where it was',
    abs(strtotime(expires_at()) - strtotime($end)) < MINUTE_IN_SECONDS && Settings::get()['rate'] === 0,
    [$end, expires_at()],
);
Lifecycle::ensure();

// What the admin pages report as done
$token = Delivery::generate();
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
$blocked = $wpdb->insert_id;
$answers = [
    'a new token' => refusing('delivery_token', [Delivery::class, 'generate']) === '',
    'the removal of the token' =>
        refusing('delivery_token', [Delivery::class, 'revoke']) === false && Delivery::enabled(),
    'the release of an address' =>
        refusing('s_edv_mail_released', static fn(): bool => Blocked::release($blocked)) === false &&
        Blocked::total() === 1,
    'the end of the connection to an account' =>
        refusing("'" . Settings::OPTION . "'", [OAuthFlow::class, 'disconnect']) === false,
];
check('a refused change is not reported as done', !in_array(false, $answers, true), $answers);
$answers = [
    $token !== '',
    Delivery::revoke(),
    !Delivery::enabled(),
    Blocked::release($blocked),
    Blocked::total() === 0,
];
check('without a disturbance all of them work', !in_array(false, $answers, true), $answers);

// Tables the database user may not change
$wpdb->query($wpdb->prepare('DROP TABLE %i', Queue::table()));
$wpdb->suppress_errors(true);
$stored = Settings::update(['enabled' => false]);
$wpdb->suppress_errors(false);
check('without the table of the queue sending can still be turned off', $stored && !Settings::enabled());
Queue::install(true);

finish();
