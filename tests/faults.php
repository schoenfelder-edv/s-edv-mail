<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Privacy;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Reports;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\Tracking;
use SchoenfelderEDV\Mail\Transfer;
use SchoenfelderEDV\Mail\Vault;

define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';

// The second request of the tests at the end, in a process of its own
if (isset($argv[1])) {
    $_SERVER['HTTPS'] = 'on';
    if ($argv[1] === 'again') {
        answer(200, ['id' => 'accepted']);
        again(newest());
        // Reports how many emails the second request has sent.
        exit(20 + count(Run::$requests));
    }
    exit(
        $argv[1] === 'settings'
            ? (int) !Settings::update(['enabled' => false])
            : (int) (bounced($argv[1], 'b@example.test') !== 202)
    );
}

// Every task below runs once for each query on its way, and that one query goes wrong. What must hold is checked after the
// background task has had time to recover, so a new query is covered without a test of its own. With twice, a
// second round refuses the query after it as well, which is the second try where the plugin makes one. In the other tasks two
// refusals in a row can cost an entry of the log, an alert, the report of a week or the block of an address.

/**
 * Forgets what WordPress has cached, as at the start of a new request.
 */
function new_request(): void
{
    wp_cache_flush();
    forget_settings();
}

/**
 * Runs $do and lets $disturb change or replace the query with this number, counted from 1. Returns the result of $do and the
 * query, which is empty if there were fewer. $disturb also learns whether a transaction has begun. With $times it gets
 * the queries that follow as well.
 */
function disturbed(int $number, callable $disturb, callable $do, int $times = 1): array
{
    global $wpdb;
    $count = 0;
    $hit = '';
    $busy = false;
    $locked = false;
    $filter = static function ($query) use ($number, $disturb, $times, &$count, &$hit, &$busy, &$locked) {
        $locked = $locked || $query === 'START TRANSACTION';
        if ($busy || ++$count < $number || $count >= $number + $times) {
            return $query;
        }
        $hit = $hit === '' ? (string) $query : $hit;
        $busy = true;
        try {
            return $disturb((string) $query, $locked);
        } finally {
            $busy = false;
        }
    };
    add_filter('query', $filter);
    $previous = $wpdb->suppress_errors(true);
    try {
        return [$do(), $hit];
    } finally {
        remove_filter('query', $filter);
        $wpdb->suppress_errors($previous);
    }
}

/**
 * Ends the transaction at a query that writes, as the database does when two requests block each other, and lets it fail.
 */
function deadlock(string $query, bool $locked): string
{
    global $wpdb;
    if (!$locked || !preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|SELECT.+FOR UPDATE)/is', $query)) {
        return $query;
    }
    $wpdb->query('ROLLBACK');
    return 'SELECT id FROM missing_table';
}

/**
 * Breaks the connection right before a query. WordPress then opens a new one and repeats only this query.
 */
function cut(string $query): string
{
    global $wpdb;
    $id = mysqli_thread_id($wpdb->dbh);
    $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $other->query("KILL $id");
    $other->close();
    usleep(5000);
    return $query;
}

/**
 * The ways a query can go wrong. Only a real database server can lose its connection.
 */
function troubles(): array
{
    global $wpdb;
    return ['' => null, ', deadlock' => __NAMESPACE__ . '\deadlock'] +
        ($wpdb->dbh instanceof \mysqli ? [', connection lost' => __NAMESPACE__ . '\cut'] : []);
}

/**
 * Repeats a task until each of its queries went wrong once. $prepare sets the stage, $do is the task, and $problem returns what
 * is wrong afterwards or an empty string. It gets the result of the task and what $prepare returned.
 */
function sweep(
    string $name,
    callable $prepare,
    callable $do,
    callable $problem,
    ?callable $disturb = null,
    bool $twice = false,
): void {
    foreach (range(1, $twice ? 2 : 1) as $times) {
        rounds($times === 1 ? $name : "$name, two refusals in a row", $prepare, $do, $problem, $disturb, $times);
    }
}

/**
 * Does the work of sweep() with this number of queries that go wrong each time.
 */
function rounds(string $name, callable $prepare, callable $do, callable $problem, ?callable $disturb, int $times): void
{
    $refuse = static fn(): string => 'SELECT id FROM missing_table';
    $found = [];
    $number = 0;
    do {
        $number++;
        reset_plugin();
        $prepared = $prepare();
        new_request();
        [$result, $query] = disturbed($number, $disturb ?? $refuse, $do, $times);
        new_request();
        $text = $query === '' ? '' : $problem($result, $prepared);
        if ($text !== '') {
            $found[] = $text . ': ' . substr(preg_replace('/\s+/', ' ', $query), 0, 160);
        }
    } while ($query !== '');
    check("$name: " . ($number - 1) . ' queries', $number > 1 && $found === [], $found);
}

/**
 * How often the mail service has accepted an email for this address.
 */
function accepted(string $address): int
{
    return count(
        array_filter(
            Run::$requests,
            static fn(array $request): bool => str_contains($request['body'], $address) && !empty($request['taken']),
        ),
    );
}

/**
 * Lets hours pass for the queue and the send limit, and runs the background task twice.
 */
function recover(): void
{
    global $wpdb;
    for ($run = 0; $run < 2; $run++) {
        $wpdb->query($wpdb->prepare('UPDATE %i SET next_try = NULL', Queue::table()));
        $wpdb->query($wpdb->prepare("UPDATE %i SET claimed_at = '2020-01-01' WHERE state = 'sending'", Queue::table()));
        $wpdb->query($wpdb->prepare('DELETE FROM %i', Queue::rate_table()));
        new_request();
        Lifecycle::maintain();
    }
}

/**
 * The results in the log for this address.
 */
function results(string $address): array
{
    global $wpdb;
    // WordPress returns an empty value as null.
    return array_map(
        'strval',
        $wpdb->get_col(
            $wpdb->prepare('SELECT failure FROM %i WHERE recipients = %s ORDER BY id', Log::table(), $address),
        ),
    );
}

/**
 * Sets up a mail service and these options and puts emails for the addresses into the queue.
 */
function waiting(array $addresses, array $options = []): void
{
    Settings::save_setup(service_setup());
    Settings::save_options($options + ['queue' => 1, 'retention' => 30]);
    update_option(Lifecycle::HEARTBEAT, time());
    foreach ($addresses as $address) {
        wp_mail($address, 'Order', 'Text');
    }
    Run::$requests = [];
}

/**
 * Says what is wrong if one of these addresses did not get its email exactly once or the log tells something else.
 */
function not_once(array $addresses): string
{
    recover();
    foreach ($addresses as $address) {
        $times = accepted($address);
        $entries = results($address);
        if ($times !== 1) {
            return "$address got $times emails";
        }
        if ($entries !== ['']) {
            return "$address in the log: " . wp_json_encode($entries);
        }
    }
    return '';
}

// Marks which requests the mail service has accepted, and gives each its own answer.
$answers = [];
add_filter(
    'pre_http_request',
    static function ($result, $arguments) use (&$answers) {
        $status = array_shift($answers) ?? 200;
        Run::$requests[] = [
            'url' => '',
            'body' => (string) ($arguments['body'] ?? ''),
            'taken' => $status === 200,
        ];
        return $status === 0
            ? new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host')
            : [
                'headers' => [],
                'body' => $status === 200 ? '{"id":"accepted"}' : '{"message":"Try again later"}',
                'response' => ['code' => $status, 'message' => ''],
                'cookies' => [],
                'filename' => null,
            ];
    },
    PHP_INT_MAX,
    2,
);

// It is always a Monday, because the weekly report only goes out then.
add_filter('wp_date', static fn($date, $format) => ['N' => '1', 'o-W' => '2026-40'][$format] ?? $date, 10, 2);

$both = ['a@example.test', 'b@example.test'];

// Emails that wait
foreach (['accepted' => [], 'put off' => [429, 429], 'server not reached' => [0, 0]] as $what => $first) {
    sweep(
        "the queue sends every email once, $what",
        static function () use ($both, $first, &$answers): void {
            waiting($both);
            $answers = $first;
        },
        static fn() => Lifecycle::maintain(),
        static function () use ($both, &$answers): string {
            $answers = [];
            return not_once($both);
        },
    );
}
sweep(
    'the queue sends every email once behind a send limit',
    static fn() => waiting($both, ['rate' => 1, 'rate_period' => 'hour']),
    static fn() => Lifecycle::maintain(),
    static fn(): string => not_once($both),
);
sweep(
    'an email that waited too long is reported once and not sent',
    static function () use ($both): void {
        global $wpdb;
        waiting($both);
        $wpdb->query($wpdb->prepare("UPDATE %i SET expires_at = '2020-01-01'", Queue::table()));
    },
    static fn() => Lifecycle::maintain(),
    static function () use ($both): string {
        recover();
        $found = [accepted($both[0]), accepted($both[1]), results($both[0]), results($both[1])];
        return $found === [0, 0, ['queue_expired'], ['queue_expired']] ? '' : wp_json_encode($found);
    },
);

// While the queue works on an email, somebody else is quicker
foreach (['sent' => "state = 'sent'", 'expired' => "expires_at = '2020-01-01'"] as $what => $change) {
    sweep(
        "an email that is $what meanwhile does not go out",
        static fn() => waiting(['a@example.test']),
        static fn() => Queue::run(),
        static fn(): string => $GLOBALS['taken'] && accepted('a@example.test') > 0 ? 'sent' : '',
        static function ($query) use ($change) {
            global $wpdb, $taken;
            // Once this run has taken the email it is too late for others.
            $taken = $wpdb->query("UPDATE {$wpdb->prefix}s_edv_mail_queue SET $change WHERE state = 'queued'") > 0;
            return $query;
        },
    );
}

// A new email
foreach (['sent at once' => 0, 'put into the queue' => 1] as $what => $queue) {
    sweep(
        "wp_mail() tells the truth about an email $what",
        static fn() => waiting([], ['queue' => $queue, 'rate' => 5]),
        static fn(): bool => wp_mail('a@example.test', 'Order', 'Text'),
        static function (bool $result): string {
            recover();
            $times = accepted('a@example.test');
            return $times === ($result ? 1 : 0) ? '' : wp_json_encode([$result, $times]);
        },
    );
}

// The weekly report
foreach (['accepted' => [], 'refused at first' => [401]] as $what => $first) {
    sweep(
        "the weekly report goes out once, $what",
        static function () use ($first, &$answers): void {
            waiting([], ['queue' => 0, 'summary_to' => 'owner@example.test']);
            delete_option('s_edv_mail_last_summary');
            delete_option('s_edv_mail_summary_attempt');
            $answers = $first;
        },
        static fn() => monday(),
        static function (): string {
            monday();
            monday();
            $times = accepted('owner@example.test');
            return $times === 1 ? '' : "$times reports";
        },
    );
}

sweep(
    'the weekly report never shows wrong numbers',
    static function (): void {
        waiting([], ['queue' => 0, 'summary_to' => 'owner@example.test']);
        delete_option('s_edv_mail_last_summary');
        Delivery::generate();
        wp_mail('a@example.test', 'Order', 'Text');
        Tracking::save(newest(), gmdate('Y-m-d H:i:s'), ['token', 'a@example.test']);
        $delivery = Delivery::table();
        $GLOBALS['wpdb']->query("UPDATE $delivery SET state = 'bounced', event_at = created_at");
        Run::$requests = [];
    },
    static fn() => monday(),
    static function (): string {
        monday();
        $texts = array_map(
            static fn(array $request): string => json_decode($request['body'], true)['text'],
            array_filter(Run::$requests, static fn(array $request): bool => !empty($request['taken'])),
        );
        $right = array_filter(
            $texts,
            static fn(string $text): bool => preg_match(
                '/1\s+Accepted\s+0\s+Failed.+Undeliverable\s+1\s+Measured\s+1/s',
                $text,
            ) === 1,
        );
        return count($texts) === 1 && count($right) === 1 ? '' : wp_json_encode($texts);
    },
    twice: true,
);

sweep(
    'a report that was sent again by hand is not sent once more',
    static function () use (&$answers): void {
        waiting([], ['queue' => 0, 'keep_failed' => 1, 'summary_to' => 'owner@example.test']);
        delete_option('s_edv_mail_last_summary');
        $answers = [401];
        monday();
        again(newest());
    },
    static fn() => monday(),
    static function (): string {
        monday();
        $times = accepted('owner@example.test');
        return $times === 1 ? '' : "$times reports";
    },
    twice: true,
);

// Twice by hand: the first attempt fails as well, and one of its queries goes wrong.
sweep(
    'a report that was sent again by hand twice is not sent once more',
    static function () use (&$answers): void {
        waiting([], ['queue' => 0, 'keep_failed' => 1, 'summary_to' => 'owner@example.test']);
        delete_option('s_edv_mail_last_summary');
        $answers = [401, 401];
        monday();
    },
    static fn() => again(newest()),
    static function () use (&$answers): string {
        $answers = [];
        again(newest());
        monday();
        $times = accepted('owner@example.test');
        return $times === 1 ? '' : "$times reports";
    },
);

reset_plugin();
waiting([], ['queue' => 0, 'keep_failed' => 1, 'summary_to' => 'owner@example.test']);
delete_option('s_edv_mail_last_summary');
$answers = [401];
monday();
$failed = newest();
again($failed);
Log::delete($failed);
monday();
check(
    'a report that was sent again by hand is done, also after its failed entry was deleted',
    accepted('owner@example.test') === 1,
    accepted('owner@example.test'),
);

/**
 * Runs the task for the weekly report an hour after the last attempt.
 */
function monday(): void
{
    delete_option('s_edv_mail_summary_attempt');
    Reports::weekly();
}

// A report that waits in the queue again: whatever goes wrong at any of the steps, it does not go out twice.
foreach (['fails', 'is sent again', 'is delivered from the queue'] as $step => $what) {
    $run = [static fn() => monday(), static fn() => again(newest()), static fn() => Queue::run()];
    sweep(
        "a report that $what is not doubled by the queue",
        static function () use ($step, $run, &$answers): void {
            waiting([], ['queue' => 1, 'keep_failed' => 1, 'summary_to' => 'owner@example.test']);
            delete_option('s_edv_mail_last_summary');
            $answers = [401];
            array_map(static fn(callable $do) => $do(), array_slice($run, 0, $step));
        },
        $run[$step],
        static function () use ($step, $run, &$answers): string {
            $answers = [];
            array_map(static fn(callable $do) => $do(), array_slice($run, $step + 1));
            monday();
            recover();
            monday();
            $times = accepted('owner@example.test');
            return $times <= 1 ? '' : "$times reports";
        },
        twice: true,
    );
}

// The report waits in the queue and is sent again by hand once more, which is refused.
sweep(
    'a report that is sent again twice arrives once',
    static function () use (&$answers, &$repeated): void {
        waiting([], ['queue' => 1, 'keep_failed' => 1, 'summary_to' => 'owner@example.test']);
        delete_option('s_edv_mail_last_summary');
        $answers = [401];
        monday();
        $entry = Log::entry(newest());
        again((int) $entry['id']);
        Settings::update(['queue' => false]);
        $answers = [401];
        $repeated = [Log::entry((int) $entry['id']), Vault::open(Log::details($entry)['sealed']), 'resend'];
    },
    static function () use (&$repeated): void {
        \Closure::bind(static fn() => Actions::send_entry(...$repeated), null, Actions::class)();
    },
    static function () use (&$answers): string {
        $answers = [];
        Queue::run();
        monday();
        recover();
        monday();
        $times = accepted('owner@example.test');
        return $times <= 1 ? '' : "$times reports";
    },
    twice: true,
);

// Either the new target counts and gets nothing from before, or the former one stays with its open alert.
foreach (troubles() as $trouble => $disturb) {
    sweep(
        "another alert target drops the open alerts only with the change$trouble",
        static function (): void {
            Settings::save_setup(service_setup());
            Alerts::save(['email_to' => 'former@example.test']);
            Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
        },
        static fn(): array => Alerts::save(['email_to' => 'next@example.test']),
        static function (array $errors): string {
            $changed = Alerts::stored()['email']['to'] === 'next@example.test';
            $waiting = count(Log::pending(array_sum(Alerts::channels())));
            return $changed === ($errors === []) && $waiting === (int) !$changed
                ? ''
                : wp_json_encode([$changed, $errors, $waiting]);
        },
        $disturb,
    );
}

// A redirect or a refusal ends the request.
$end = static fn() => throw new \RuntimeException();
add_filter('wp_redirect', $end);
add_filter('wp_die_handler', static fn(): callable => $end);
wp_set_current_user(1);

// The backup connection is taken back after a refused test email. A shared cache can lose the others at any moment.
foreach (['' => false, ', and the cache loses them' => true] as $trouble => $lose) {
    $evict = static function ($query) {
        wp_cache_delete(Connections::OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        return $query;
    };
    sweep(
        "a refused backup connection leaves the others alone$trouble",
        static function () use (&$answers): array {
            waiting([], ['queue' => 0]);
            foreach (['One', 'Two'] as $label) {
                $row = ['label' => $label, 'mailer' => 'postmark', 'from' => 'b@example.test', 'api_key' => 'made-up'];
                Connections::save(['new' => $row]);
            }
            $answers = [401];
            return Connections::stored();
        },
        static function () use ($lose, $evict): void {
            $fields = ['provider' => 'postmark', 'from' => 'c@example.test', 'api_key' => 'made-up'];
            $_POST = ['to' => 'a@example.test', 's_edv_mail' => $fields];
            $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_backup');
            if ($lose) {
                add_filter('query', $evict, 1);
            }
            try {
                Actions::backup();
            } catch (\RuntimeException) {
                // Only what is stored counts.
            } finally {
                remove_filter('query', $evict, 1);
                $_POST = $_REQUEST = [];
                Flash::take(1);
            }
        },
        static function ($result, array $before): string {
            $left = Connections::stored();
            return count($before) === 2 && array_intersect_key($left, $before) === $before
                ? ''
                : wp_json_encode([array_keys($before), array_keys($left)]);
        },
        twice: true,
    );
}

// Another connection is removed, as after a failed test
foreach (troubles() as $trouble => $disturb) {
    sweep(
        "removing one connection keeps the others$trouble",
        static function (): void {
            waiting([], ['queue' => 0]);
            Settings::together(static fn(): bool => Settings::store(Connections::OPTION, ['one' => [], 'two' => []]));
        },
        static fn(): bool => Settings::together(
            static fn(): bool => Settings::store(
                Connections::OPTION,
                array_diff_key(Connections::stored(), ['two' => true]),
            ),
            true,
        ),
        static function (bool $done): string {
            $left = array_keys((array) get_option(Connections::OPTION));
            return $left === ($done ? ['one'] : ['one', 'two']) ? '' : wp_json_encode([$done, $left]);
        },
        $disturb,
        twice: $disturb === null,
    );
}

// A slow request puts the former connections into a shared cache while they are read under the lock.
reset_plugin();
waiting([], ['queue' => 0]);
$store = static fn(array $names): bool => Settings::together(
    static fn(): bool => Settings::store(Connections::OPTION, array_fill_keys($names, [])),
);
$store(['one', 'bad']);
$former = serialize(['one' => [], 'bad' => []]);
$store(['one', 'bad', 'two']);
$locked = false;
$slow = static function ($query) use ($former, &$locked) {
    $locked = $locked || str_contains($query, 'FOR UPDATE');
    if ($locked) {
        wp_cache_add(Connections::OPTION, $former, 'options');
    }
    return $query;
};
add_filter('query', $slow);
$removed = Settings::together(
    static fn(): bool => Settings::store(Connections::OPTION, array_diff_key(Connections::stored(), ['bad' => true])),
    true,
);
remove_filter('query', $slow);
new_request();
check('a former value in a shared cache does not remove a connection', isset(Connections::stored()['two']), [
    $removed,
    Connections::stored(),
]);

// Another request adds a connection after this one has read them, and the cache loses its entry.
$known = Connections::stored();
$wpdb->update(
    $wpdb->options,
    ['option_value' => serialize($known + ['three' => []])],
    ['option_name' => Connections::OPTION],
);
wp_cache_delete(Connections::OPTION, 'options');
Connections::stored();
$stored = Settings::together(static fn(): bool => Settings::store(Connections::OPTION, $known));
check('a change that builds on former connections is refused', !$stored && isset(Connections::stored()['three']), [
    $stored,
    Connections::stored(),
]);

// Alerts
foreach (['accepted' => [], 'refused at first' => [403]] as $what => $first) {
    sweep(
        "an alert arrives once, $what",
        static function () use ($first, &$answers): void {
            waiting([], ['queue' => 0]);
            Alerts::save(['slack_url' => 'https://example.com/slack']);
            Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
            Run::$requests = [];
            $answers = $first;
        },
        static fn() => Alerts::flush(),
        static function (): string {
            global $wpdb;
            for ($run = 0; $run < 2; $run++) {
                new_request();
                $wpdb->query("DELETE FROM $wpdb->options WHERE option_name = 's_edv_mail_alert_lock'");
                update_option(
                    Alerts::STATE,
                    array_map(static fn(array $state): array => ['time' => 0] + $state, Alerts::state()),
                );
                Alerts::flush();
            }
            $taken = count(array_filter(array_column(Run::$requests, 'taken')));
            return $taken === 1 ? '' : "$taken alerts";
        },
    );
}

// The channels take breaks after failures.
sweep(
    'an alert of one channel leaves the state of the others alone',
    static function (): void {
        waiting([], ['queue' => 0]);
        Alerts::save(['slack_url' => 'https://example.com/slack']);
        update_option(Alerts::STATE, ['sms' => ['time' => time(), 'result' => 'http_500', 'failures' => 5]], false);
        Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
        new_request();
    },
    static fn() => Alerts::flush(),
    static function (): string {
        new_request();
        return (Alerts::state()['sms']['failures'] ?? 0) === 5 ? '' : wp_json_encode(Alerts::state());
    },
    twice: true,
);

/**
 * Everything somebody has entered in the settings.
 */
function entered(): array
{
    return array_map('get_option', [Settings::OPTION, Connections::OPTION, Alerts::OPTION]);
}

/**
 * Such settings as text that can be compared. Sealed values and times differ each time, and the order of the fields says
 * nothing.
 */
function plain(array $values): string
{
    array_walk($values, static fn(&$value) => is_array($value) && ksort($value));
    return preg_replace(
        ['~"[A-Za-z0-9+/=]{40,}"~', '/"way_since":"[^"]+"/'],
        ['"sealed"', '"way_since":"time"'],
        wp_json_encode($values, JSON_UNESCAPED_SLASHES),
    );
}

// Settings
$spare = [
    'label' => 'Spare',
    'host' => 'spare.example.test',
    'port' => 587,
    'encryption' => 'tls',
    'auth' => 'password',
    'username' => 'spare',
    'password' => 'made-up-password',
];
$forms = [
    'options' => static fn(): array => Settings::save_options(['retention' => 7, 'rate' => 9, 'queue' => 1]),
    'setup' => static fn(): array => Settings::save_setup(['from' => 'new@example.test'] + server_setup()),
    'connections' => static fn(): array => Connections::save([
        'new' => ['label' => 'Third', 'host' => 'third.example.test'] + $spare,
        'backup' => 'spare',
    ]),
    'alerts' => static fn(): array => Alerts::save(['email_to' => 'new@example.test']),
    'main connection' => static fn(): array => Connections::promote('spare', server_setup()),
    'switch' => static fn(): array => Settings::update(['enabled' => false]) ? [] : ['refused'],
    'report address' => static fn(): array => Settings::save_summary('new@example.test'),
];
$prepare = static function () use ($spare): array {
    waiting([]);
    Connections::save(['new' => $spare, 'backup' => 'spare']);
    Alerts::save(['email_to' => 'owner@example.test']);
    return entered();
};
// The same website after a change of the encryption key
$restored = static function () use ($prepare): array {
    $prepare();
    // Not the form of a sealed value, so plain() tells it from a new one.
    $sealed = 'cannot be read';
    update_option(Settings::OPTION, [
        'password' => $sealed,
        'routes' => [['type' => 'subject', 'pattern' => 'Order', 'connection' => 'spare']],
    ] + get_option(Settings::OPTION));
    update_option(
        Connections::OPTION,
        array_map(static fn(array $item): array => ['password' => $sealed] + $item, get_option(Connections::OPTION)),
    );
    update_option(Alerts::OPTION, ['slack' => $sealed] + get_option(Alerts::OPTION));
    return entered();
};
$starts = array_fill_keys(
    ['renewed main connection', 'renewed connection', 'deleted unreadable connection', 'renewed alerts'],
    $restored,
);
$forms += [
    'renewed main connection' => static fn(): array => Settings::renew(['password' => 'new']),
    'renewed connection' => static fn(): array => Connections::renew(['spare' => ['password' => 'new']]),
    'deleted unreadable connection' => static fn(): array => Connections::renew(['spare' => ['delete' => '1']]),
    'renewed alerts' => static fn(): array => Alerts::renew(['slack_url' => 'https://example.com/new']),
];
foreach ($forms as $name => $save) {
    $start = $starts[$name] ?? $prepare;
    reset_plugin();
    $start();
    new_request();
    $errors = $save();
    $wanted = entered();
    check("$name: without a disturbance the form is stored", $errors === [], $errors);
    foreach (troubles() as $trouble => $disturb) {
        sweep(
            "$name: what the form says is true$trouble",
            $start,
            $save,
            static function (array $errors, array $before) use ($wanted): string {
                $now = entered();
                $text = implode(' ', $errors);
                // Two texts say that only a part of the form was not done.
                $expected = $text === '' || str_contains($text, 'is saved but still blocked') ? $wanted : $before;
                if (str_contains($text, 'The storage time was not changed')) {
                    $expected = $wanted;
                    $expected[0]['retention'] = $before[0]['retention'];
                }
                return plain($now) === plain($expected) ? '' : wp_json_encode([$errors, plain($now)]);
            },
            $disturb,
        );
    }
}

// Another request changes something of its own at any moment. The lock of the database lets it in until the transaction.
foreach ($forms as $name => $save) {
    $start = $starts[$name] ?? $prepare;
    reset_plugin();
    $start();
    new_request();
    $save();
    $wanted = entered();
    $field = in_array($name, ['setup', 'main connection'], true) ? 'summary_to' : 'reply_to';
    $changed = false;
    sweep(
        "$name: a change somebody else makes at the same moment stays",
        static function () use ($start, &$changed): array {
            $changed = false;
            return $start();
        },
        $save,
        static function (array $errors, array $before) use ($wanted, $field, &$changed): string {
            $now = entered();
            $expected = $errors === [] ? $wanted : $before;
            if ($changed) {
                $expected[0][$field] = 'other@example.test';
            }
            return plain($now) === plain($expected) ? '' : wp_json_encode([$errors, plain($now)]);
        },
        static function (string $query, bool $locked) use ($field, &$changed): string {
            global $wpdb;
            if (!$locked) {
                $value = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT option_value FROM %i WHERE option_name = %s',
                        $wpdb->options,
                        Settings::OPTION,
                    ),
                );
                $changed =
                    $wpdb->update(
                        $wpdb->options,
                        [
                            'option_value' => serialize(
                                array_replace(unserialize($value), [$field => 'other@example.test']),
                            ),
                        ],
                        ['option_name' => Settings::OPTION],
                    ) === 1;
            }
            return $query;
        },
    );
}

// A settings file
reset_plugin();
$prepare();
Settings::save_options(['retention' => 7, 'rate' => 9, 'queue' => 1]);
Alerts::save(['email_to' => 'new@example.test']);
$file = Transfer::export('made-up-passphrase');
$import = static fn(): string => Transfer::import($file, 'made-up-passphrase')['state'];
reset_plugin();
$prepare();
new_request();
check('without a disturbance the settings file is imported', $import() === 'done');
$wanted = entered();
foreach (troubles() as $trouble => $disturb) {
    sweep(
        "the import says whether it has changed the settings$trouble",
        $prepare,
        $import,
        static fn(string $state, array $before): string => plain(entered()) ===
        plain($state === 'done' ? $wanted : $before)
            ? ''
            : wp_json_encode([$state, plain(entered())]),
        $disturb,
    );
}

/**
 * Reports to the plugin that the mail service could not deliver the email to this address. Returns the status of the answer.
 */
function bounced(string $token, string $address = 'a@example.test'): int
{
    $GLOBALS['wp_rest_server'] = null;
    $request = new \WP_REST_Request('POST', '/s-edv-mail/v1/delivery');
    $request->set_header('Content-Type', 'application/json');
    $request->set_header('Authorization', 'Bearer ' . $token);
    $request->set_body(
        wp_json_encode([
            'message_id' => 'accepted',
            'status' => 'bounced',
            'occurred_at' => gmdate('c'),
            'recipient' => $address,
            'reason' => '550 5.1.1 User unknown',
        ]),
    );
    return rest_do_request($request)->get_status();
}

// Feedback of a mail service, which repeats a report until it is accepted
$_SERVER['HTTPS'] = 'on';
$token = '';
foreach (troubles() as $trouble => $disturb) {
    sweep(
        "a reported bounce blocks the address and raises an alert$trouble",
        static function () use (&$token): void {
            waiting([], ['queue' => 0]);
            Alerts::save(['slack_url' => 'https://example.com/slack']);
            $token = Delivery::generate();
            wp_mail('a@example.test', 'Order', 'Text');
        },
        static function () use (&$token): int {
            return bounced($token);
        },
        static function (int $status) use (&$token): string {
            if ($status !== 202) {
                bounced($token);
            }
            $entry = last_entry();
            $found = [$status, Delivery::state((int) $entry['id']), Blocked::total(), (int) $entry['pending'] > 0];
            return array_slice($found, 1) === ['bounced', 1, true] ? '' : wp_json_encode($found);
        },
        $disturb,
    );
}

// Tables without transactions keep what was stored before the refusal
sweep(
    'a repeated report completes the bounce if nothing can be taken back',
    static function () use (&$token): void {
        waiting([], ['queue' => 0]);
        Alerts::save(['slack_url' => 'https://example.com/slack']);
        $token = Delivery::generate();
        wp_mail('a@example.test', 'Order', 'Text');
    },
    static function () use (&$token): int {
        $keep = static fn($query) => $query === 'ROLLBACK' ? 'COMMIT' : $query;
        add_filter('query', $keep, 20);
        try {
            return bounced($token);
        } finally {
            remove_filter('query', $keep, 20);
        }
    },
    static function (int $status) use (&$token): string {
        if ($status !== 202) {
            bounced($token);
        }
        $entry = last_entry();
        $found = [$status, Delivery::state((int) $entry['id']), Blocked::total(), (int) $entry['pending'] > 0];
        return array_slice($found, 1) === ['bounced', 1, true] ? '' : wp_json_encode($found);
    },
);

// A request for erasure
/**
 * Two emails to this address, one accepted with measuring data and feedback and one that waits, and a block.
 */
function personal(string $address): void
{
    waiting([], ['queue' => 0]);
    Delivery::generate();
    wp_mail($address, 'Order', 'Text');
    Tracking::save(newest(), gmdate('Y-m-d H:i:s'), ['token', $address]);
    $entry = newest();
    Settings::save_options(['queue' => 1, 'retention' => 30]);
    wp_mail($address, 'Invoice', 'Text');
    // Only now, because an email to a blocked address does not get into the queue.
    Blocked::bounce($entry, $address, '550 5.1.1 User unknown');
}

/**
 * The tables that still name the address, and whether the accepted email still has delivery feedback.
 */
function traces(string $address): array
{
    global $wpdb;
    $found = [];
    foreach (['log' => 'details', 'tracking' => 'recipient', 'blocked' => 'address'] as $table => $column) {
        $found[$table] = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE LOWER(%i) LIKE %s',
                $wpdb->prefix . 's_edv_mail_' . $table,
                $column,
                '%' . $address . '%',
            ),
        );
    }
    $found['queue'] = Queue::waiting();
    $found['delivery'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Delivery::table()));
    return array_filter($found);
}

reset_plugin();
personal('a@example.test');
check('there is something to erase in every table', count(traces('a@example.test')) === 5, traces('a@example.test'));
sweep(
    'personal data that could not be erased is reported, and the second try erases it',
    static fn() => personal('a@example.test'),
    static fn() => Privacy::erase('a@example.test'),
    static function ($result): string {
        $left = traces('a@example.test');
        if ($left !== [] && !is_wp_error($result) && !$result['items_retained']) {
            return wp_json_encode($left);
        }
        $second = Privacy::erase('a@example.test');
        $left = traces('a@example.test');
        return $left === [] && !$second['items_retained'] ? '' : 'second try: ' . wp_json_encode([$left, $second]);
    },
    twice: true,
);
sweep(
    'an export is complete or says that it is not',
    static fn() => personal('a@example.test'),
    static fn() => Privacy::export('a@example.test'),
    static fn($result): string => is_wp_error($result) ||
    (str_contains(wp_json_encode($result), 'Open signal') && count($result['data']) === 3)
        ? ''
        : wp_json_encode($result),
    twice: true,
);

// Measuring data that an earlier version has left behind
reset_plugin();
waiting([], ['queue' => 0]);
Tracking::save(77, gmdate('Y-m-d H:i:s'), ['token', 'A@example.test']);
Privacy::erase('a@example.test');
check('measuring data without an entry are erased as well', traces('a@example.test') === [], traces('a@example.test'));

// A blocked address among others
sweep(
    'a blocked address gets nothing, and the others get the email once',
    static function (): void {
        waiting([], ['queue' => 0, 'bcc' => 'a@example.test']);
        wp_mail('a@example.test', 'Order', 'Text');
        Blocked::bounce(newest(), 'a@example.test', '550 5.1.1 User unknown');
        Run::$requests = [];
    },
    static fn(): bool => wp_mail(['a@example.test', 'b@example.test'], 'News', 'Text'),
    static fn(): string => [accepted('a@example.test'), accepted('b@example.test')] === [0, 1]
        ? ''
        : wp_json_encode(array_column(Run::$requests, 'body')),
);

// The update from version 1.0
/**
 * A waiting email four days old in the table of version 1.0, with a weekly send limit. The limit makes it wait up to ten days.
 */
function old_queue(): void
{
    global $wpdb;
    waiting(['a@example.test'], ['rate' => 1, 'rate_period' => 'week']);
    $past = gmdate('Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS);
    $wpdb->query($wpdb->prepare('UPDATE %i SET created_at = %s, queued_at = %s', Queue::table(), $past, $past));
    $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN %i', Queue::table(), 'expires_at'));
    update_option(Lifecycle::SCHEMA, 1);
}

foreach (['ALTER TABLE', 'SET expires_at'] as $refused) {
    reset_plugin();
    old_queue();
    $refuse = static fn($query) => str_contains($query, $refused) ? 'SELECT id FROM missing_table' : $query;
    $wpdb->suppress_errors(true);
    add_filter('query', $refuse);
    Lifecycle::ensure();
    $off = Settings::update(['enabled' => false]);
    Settings::save_options(['rate' => 0, 'queue' => 1, 'retention' => 30]);
    remove_filter('query', $refuse);
    $wpdb->suppress_errors(false);
    delete_transient('s_edv_mail_install_retry');
    new_request();
    Lifecycle::ensure();
    Settings::update(['enabled' => true]);
    Settings::save_options(['rate' => 0, 'queue' => 1, 'retention' => 30]);
    recover();
    check(
        "an update that was refused ($refused) keeps the time an email may wait, whatever is changed meanwhile",
        accepted('a@example.test') === 1 && get_option('s_edv_mail_longest_wait') === false,
        [$off, results('a@example.test'), get_option('s_edv_mail_longest_wait')],
    );
    check("sending can be turned off after such an update ($refused)", $off || $refused !== 'ALTER TABLE');
}

sweep(
    'after the update from version 1.0 a waiting email goes out once and keeps its end',
    static function (): string {
        global $wpdb;
        waiting(['a@example.test'], ['rate' => 1, 'rate_period' => 'week']);
        $end = $wpdb->get_var($wpdb->prepare('SELECT expires_at FROM %i', Queue::table()));
        $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN %i', Queue::table(), 'expires_at'));
        update_option(Lifecycle::SCHEMA, 1);
        return $end;
    },
    static fn() => Lifecycle::ensure(),
    static function ($result, string $end): string {
        global $wpdb;
        delete_transient('s_edv_mail_install_retry');
        Lifecycle::ensure();
        Settings::save_options(['queue' => 1, 'retention' => 30]);
        $now = (string) $wpdb->get_var($wpdb->prepare('SELECT expires_at FROM %i', Queue::table()));
        return abs(strtotime($now) - strtotime($end)) > MINUTE_IN_SECONDS
            ? "$end became $now"
            : not_once(['a@example.test']);
    },
);

// A website that became a test copy
sweep(
    'a test copy never sends what waited before the answer',
    static function (): void {
        waiting(['a@example.test']);
    },
    static fn(): bool => SiteCopy::answer(true),
    static function (bool $stored): string {
        if (!$stored) {
            SiteCopy::answer(true);
        }
        recover();
        SiteCopy::answer(false);
        recover();
        return accepted('a@example.test') === 0 ? '' : 'sent';
    },
    twice: true,
);

// One database under two addresses, and only one of them is a test copy
reset_plugin();
waiting(['a@example.test']);
$other = static fn(): string => 'http://copy.example.test';
add_filter('pre_option_home', $other);
$answered = SiteCopy::answer(true);
remove_filter('pre_option_home', $other);
SiteCopy::answer(false);
wp_mail('b@example.test', 'Order', 'Text');
add_filter('pre_option_home', $other);
recover();
remove_filter('pre_option_home', $other);
recover();
check(
    'the task under the address of a test copy leaves the emails of the live website',
    $answered && accepted('b@example.test') === 1,
    [$answered, accepted('b@example.test')],
);

// An email that was sent again
sweep(
    'an email that was sent again carries the note about it',
    static function (): int {
        waiting([], ['queue' => 0]);
        Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
        return $GLOBALS['entry'] = newest();
    },
    static fn() => Log::note_resent($GLOBALS['entry'], 'sent'),
    static fn($result, int $id): string => isset(last_entry()['details']['resent']) ? '' : 'no note',
);

// The archive is emptied while the note about an email that was sent again is on its way, and the other way round
foreach (['the note', 'the deletion'] as $first) {
    reset_plugin();
    failed_order();
    $id = newest();
    $steps = [static fn() => Log::note_resent($id, 'queued'), static fn(): bool => Log::clear_content()];
    [$one, $other] = $first === 'the note' ? $steps : array_reverse($steps);
    $ran = false;
    $between = static function ($query) use ($other, &$ran) {
        if (!$ran && str_starts_with((string) $query, 'UPDATE') && str_contains((string) $query, Log::table())) {
            $ran = true;
            $other();
        }
        return $query;
    };
    add_filter('query', $between);
    $one();
    remove_filter('query', $between);
    $details = last_entry()['details'];
    check(
        "archived content stays deleted and the note stays, $first begins",
        $ran && $details['sealed'] === '' && ($details['resent']['result'] ?? '') === 'queued',
        $details,
    );
}

// Entries of version 1.0.0
sweep(
    'an entry of version 1.0.0 keeps no code and no file name',
    static function (): void {
        global $wpdb;
        waiting([], ['queue' => 0]);
        foreach ([1, 2, 3] as $number) {
            Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
            $details = ['attachments' => ["private-$number.pdf"]] + last_entry()['details'];
            $wpdb->update(
                Log::table(),
                ['subject' => 'Your login code: 123456', 'details' => wp_json_encode($details)],
                ['id' => newest()],
            );
        }
        update_option(Log::CLEANUP, 0, false);
    },
    static fn() => Log::clean_up(),
    static function (): string {
        global $wpdb;
        for ($run = 0; $run < 3; $run++) {
            new_request();
            Log::clean_up();
        }
        $left = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE subject LIKE %s OR details LIKE %s',
                Log::table(),
                '%123456%',
                '%private-%',
            ),
        );
        return $left === '0' && get_option(Log::CLEANUP) === false ? '' : "$left entries";
    },
    twice: true,
);

// A shared cache outlives the request in which the database did not say where the cleaning goes on.
waiting([], ['queue' => 0]);
Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
$wpdb->update(Log::table(), ['subject' => 'Your login code: 123456'], ['id' => newest()]);
update_option(Log::CLEANUP, 0, false);
new_request();
$position = static fn($query) => str_contains((string) $query, "option_name = '" . Log::CLEANUP . "'")
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $position);
$previous = $wpdb->suppress_errors(true);
Log::clean_up();
remove_filter('query', $position);
$wpdb->suppress_errors($previous);
Log::clean_up();
Log::clean_up();
check(
    'the cleaning goes on after a missing answer, also with a shared cache',
    !str_contains(last_entry()['subject'], '123456') && get_option(Log::CLEANUP) === false,
    last_entry()['subject'],
);

// A table whose columns have different encodings
if ($wpdb->dbh instanceof \mysqli) {
    $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY recipients TEXT CHARACTER SET latin2 NOT NULL', Log::table()));
    $forget = \Closure::bind(
        static fn(\wpdb $database): array => ($database->table_charset = $database->col_meta = []),
        null,
        \wpdb::class,
    );
    $forget($wpdb);
    waiting([], ['queue' => 0]);
    $wpdb->insert(Log::table(), [
        'created_at' => gmdate('Y-m-d H:i:s'),
        'failure' => 'authentication',
        'recipients' => 'a@example.test',
        'subject' => 'Größe 📦',
        'details' => '{}',
    ]);
    $id = (int) $wpdb->insert_id;
    $claimed = Log::claim(Log::entry($id));
    Log::note_resent($id, 'sent');
    check(
        'an entry with any characters can be sent again and noted in a mixed table',
        $claimed && Log::details(Log::entry($id))['resent']['result'] === 'sent',
        [$claimed, Log::entry($id)],
    );
    $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY recipients TEXT CHARACTER SET utf8mb4 NOT NULL', Log::table()));
    $forget($wpdb);
}

// The CSV file and the room of a sender in the queue
sweep(
    'the rows for the CSV file are complete or missing as a whole',
    static function (): void {
        waiting([], ['queue' => 0]);
        Log::record(['to' => 'a@example.test', 'subject' => 'Order'], 'authentication');
    },
    static fn(): ?array => Log::export_rows(PHP_INT_MAX),
    static fn(?array $rows): string => $rows === null || count($rows) === 1 ? '' : 'an empty file',
    twice: true,
);
$room = static fn(): int => 1;
add_filter('s_edv_mail_queue_source_limit', $room);
sweep(
    'a sender never gets more room in the queue than it has',
    static fn() => waiting(['a@example.test']),
    static fn(): bool => wp_mail('b@example.test', 'Order', 'Text'),
    static fn(): string => Queue::waiting() <= 1 ? '' : Queue::waiting() . ' waiting',
    twice: true,
);
remove_filter('s_edv_mail_queue_source_limit', $room);

// A released address
sweep(
    'a release keeps the notes about the earlier ones',
    static function (): void {
        global $wpdb;
        waiting([], ['queue' => 0]);
        foreach (['a@example.test', 'b@example.test'] as $address) {
            wp_mail($address, 'Order', 'Text');
            Blocked::bounce(newest(), $address, '550 5.1.1 User unknown');
        }
        $ids = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}s_edv_mail_blocked ORDER BY id");
        Blocked::release((int) $ids[0]);
        $GLOBALS['entry'] = (int) $ids[1];
    },
    static fn(): bool => Blocked::release($GLOBALS['entry']),
    static function (bool $released): string {
        $notes = count((array) get_option('s_edv_mail_released'));
        // A note too many does no harm while the address is still blocked.
        return $notes === 2 || (!$released && $notes === 1) ? '' : wp_json_encode([$released, $notes]);
    },
    twice: true,
);

// A renewed sign-in inside the transaction of another plugin
reset_plugin();
$prepare();
$wpdb->query('START TRANSACTION');
update_option('s_edv_mail_foreign', 'changed');
check(
    'a single setting is exchanged without a transaction',
    Settings::exchange(['reply_to' => 'other@example.test'], '__return_true'),
);
$wpdb->query('ROLLBACK');
new_request();
check('the transaction of another plugin stays open', get_option('s_edv_mail_foreign') === false);
delete_option('s_edv_mail_foreign');
check(
    'a setting somebody else has changed is not overwritten',
    disturbed(
        3,
        static function (string $query): string {
            Settings::exchange(['reply_to' => 'first@example.test'], '__return_true');
            return $query;
        },
        static fn(): bool => Settings::exchange(['reply_to' => 'second@example.test'], '__return_true'),
    )[0] === false && Settings::get()['reply_to'] === 'first@example.test',
    Settings::get()['reply_to'],
);

// A table from an old installation stores letters in another encoding than the connection
if ($wpdb->dbh instanceof \mysqli) {
    reset_plugin();
    $prepare();
    Settings::update(['from_name' => 'Müller']);
    $wpdb->query("ALTER TABLE $wpdb->options CONVERT TO CHARACTER SET latin1");
    $done = Settings::exchange(['reply_to' => 'other@example.test'], '__return_true');
    new_request();
    $found = [$done, Settings::get()['from_name'], Settings::get()['reply_to']];
    $wpdb->query("ALTER TABLE $wpdb->options CONVERT TO CHARACTER SET utf8mb4 COLLATE {$wpdb->collate}");
    check(
        'a setting is exchanged in a table with another encoding',
        $found === [true, 'Müller', 'other@example.test'],
        $found,
    );
}

// Two real requests at the same moment
if ($wpdb->dbh instanceof \mysqli) {
    reset_plugin();
    waiting([], ['queue' => 0]);
    $token = Delivery::generate();
    wp_mail($both, 'Order', 'Text');
    $status = beside('INSERT IGNORE', $token, static fn(): int => bounced($token));
    check('two reports about one email block both addresses', [$status, Blocked::total()] === [202, 2], [
        $status,
        Blocked::total(),
    ]);
    reset_plugin();
    $prepare();
    foreach (['InnoDB', 'MyISAM'] as $engine) {
        reset_plugin();
        $prepare();
        $wpdb->query("ALTER TABLE $wpdb->options ENGINE = $engine");
        $table = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->options), ARRAY_A);
        $done = beside(
            'UPDATE',
            'settings',
            static fn(): bool => Settings::update(['reply_to' => 'other@example.test']),
        );
        new_request();
        $now = [$table['Engine'], $done, Settings::get()['reply_to'], Settings::get()['enabled']];
        $wpdb->query("ALTER TABLE $wpdb->options ENGINE = InnoDB");
        check(
            "two changes at the same moment both stay: $engine",
            $now === [$engine, true, 'other@example.test', false],
            $now,
        );
    }
    // The database refuses the lock itself.
    foreach (['InnoDB', 'MyISAM'] as $engine) {
        reset_plugin();
        $prepare();
        $wpdb->query("ALTER TABLE $wpdb->options ENGINE = $engine");
        $refuse = static fn($query) => str_contains($query, 'GET_LOCK') ? 'SELECT id FROM missing_table' : $query;
        add_filter('query', $refuse);
        $wpdb->suppress_errors(true);
        $done = null;
        $change = static function () use (&$done): bool {
            return $done = Settings::update(['reply_to' => 'other@example.test']);
        };
        // On MyISAM nothing is written, so the other request has to begin earlier.
        beside($engine === 'InnoDB' ? 'UPDATE' : 'SHOW TABLE STATUS', 'settings', $change);
        remove_filter('query', $refuse);
        $wpdb->suppress_errors(false);
        new_request();
        $now = [$done, Settings::get()['enabled']];
        $wpdb->query("ALTER TABLE $wpdb->options ENGINE = InnoDB");
        check(
            "turning off stays, also without a lock of the database: $engine",
            $now === [$engine === 'InnoDB', false],
            $now,
        );
    }
    reset_plugin();
    waiting([], ['queue' => 0]);
    $reader = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $reader->set_prefix($wpdb->prefix);
    // Another request fills the shared cache with what it still sees before the end of the transaction.
    $fill = static function ($query) use ($reader) {
        if ($query === 'COMMIT') {
            $writer = $GLOBALS['wpdb'];
            $GLOBALS['wpdb'] = $reader;
            wp_cache_delete('alloptions', 'options');
            wp_load_alloptions(true);
            $GLOBALS['wpdb'] = $writer;
        }
        return $query;
    };
    add_filter('query', $fill);
    $off = Settings::update(['enabled' => false]) && !Settings::enabled();
    remove_filter('query', $fill);
    check('a shared cache does not turn sending on again', $off, Settings::enabled());
    // The same, but the other request is only done after the change.
    Settings::update(['enabled' => true]);
    $late = [];
    $read = static function ($query) use ($reader, &$late) {
        if ($query === 'COMMIT') {
            $late = $reader->get_results(
                "SELECT option_name, option_value FROM $reader->options WHERE autoload IN ('yes', 'on', 'auto', 'auto-on')",
                OBJECT_K,
            );
        }
        return $query;
    };
    add_filter('query', $read);
    Settings::update(['enabled' => false]);
    remove_filter('query', $read);
    $late = array_map(static fn($row): string => $row->option_value, $late);
    wp_cache_add('alloptions', $late, 'options');
    check('also if the other request is slow', count($late) > 10 && !Settings::enabled(), Settings::enabled());
    // Now it gets in between the moment in which the cache is emptied and the one in which it is filled again.
    Settings::update(['enabled' => true]);
    $ended = false;
    $end = static function ($query) use (&$ended) {
        $ended = $ended || $query === 'COMMIT';
        return $query;
    };
    $between = static function ($value) use ($late, &$ended) {
        if ($ended) {
            wp_cache_add('alloptions', $late, 'options');
            $ended = false;
        }
        return $value;
    };
    add_filter('query', $end);
    add_filter('pre_cache_alloptions', $between);
    Settings::update(['enabled' => false]);
    remove_filter('query', $end);
    remove_filter('pre_cache_alloptions', $between);
    check('also if it fills the cache first', !$ended && !Settings::enabled(), [$ended, Settings::enabled()]);
    $reader->close();
    reset_plugin();
    failed_order();
    $sent = beside('UPDATE', 'again', static fn(): int => again(newest()), 21);
    check('two requests send a failed email again only once', $sent === 0, $sent);
}

/**
 * A failed email whose content was kept.
 */
function failed_order(): void
{
    global $answers;
    waiting([], ['queue' => 0, 'keep_failed' => 1]);
    $answers = [401];
    wp_mail('a@example.test', 'Order', 'Text');
    Run::$requests = [];
}

/**
 * Sends an entry again as the action for several entries does. Returns how many emails left the website.
 */
function again(int $id): int
{
    \Closure::bind(static fn() => Actions::repeat_all([$id]), null, Actions::class)();
    return accepted('a@example.test');
}

/**
 * Runs $do and starts a second request at its first query that begins like this. Waits for the end of both. The second one
 * must end with the status $expected.
 */
function beside(string $start, string $argument, callable $do, int $expected = 0)
{
    $process = null;
    $filter = static function ($query) use ($start, $argument, &$process) {
        if ($process === null && str_starts_with(ltrim((string) $query), $start)) {
            $command = [PHP_BINARY, '-d', 'sendmail_path=/bin/false', __FILE__, $argument];
            $process = proc_open($command, [], $pipes);
            sleep(3);
        }
        return $query;
    };
    add_filter('query', $filter);
    try {
        return $do();
    } finally {
        remove_filter('query', $filter);
        check("the second request succeeds: $start", $process && proc_close($process) === $expected);
    }
}

finish();
