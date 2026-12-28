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
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Privacy;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Reports;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\TestMail;
use SchoenfelderEDV\Mail\Tracking;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

global $wpdb;

/**
 * Adds an entry for an email that never reached the mailer and returns its number.
 */
function entry(string $failure, array $mail = [], array $message = []): int
{
    Log::record(
        $mail + ['to' => 'a@example.test', 'subject' => 'Entry', 'message' => 'Text', 'headers' => []],
        $failure,
        null,
        $message + ['sensitive' => false],
    );
    return newest();
}

/**
 * Changes a column of an entry.
 */
function change(int $id, string $column, $value): void
{
    global $wpdb;
    $wpdb->update(Log::table(), [$column => $value], ['id' => $id]);
}

/**
 * Starts over with a mail service that accepts every email and with the given options.
 */
function start(array $options = []): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::save_options($options + ['retention' => 30, 'rate_period' => 'hour']);
    answer(200, ['id' => 'accepted']);
}

// Every kind of result once
start();
foreach (['', 'authentication', 'recipient', 'copy', 'blocked', 'uncertain', 'queue_uncertain'] as $failure) {
    entry($failure);
}
entry('authentication', [], ['test' => true]);
Log::note_resent(entry('authentication'), 'sent');
foreach (['' => 9, 'sent' => 1, 'failed' => 4, 'open' => 2, 'held' => 4, 'unknown' => 9] as $status => $number) {
    $found = [
        Log::total(['status' => $status]),
        count(Log::rows(1, ['status' => $status])),
        count(Log::export_rows(PHP_INT_MAX, ['status' => $status])),
    ];
    check("list, number and CSV file agree for the status '$status'", $found === [$number, $number, $number], $found);
}
check(
    'the number of open failures is the one of the list',
    Log::open_failures(7) === Log::total(['status' => 'open', 'days' => 7]) && Log::open_failures(7) === 2,
    Log::open_failures(7),
);
$totals = Reports::totals(7);
check(
    'the reports sort the results in the same way',
    array_intersect_key($totals, array_flip(['attempts', 'accepted', 'failed', 'unclear', 'copy', 'blocked'])) === [
        'attempts' => 9,
        'accepted' => 1,
        'failed' => 4,
        'unclear' => 2,
        'copy' => 1,
        'blocked' => 1,
    ] && Reports::totals(7, false) === $totals,
    $totals,
);
$today = Reports::daily(7)[6];
check('so does the chart', $today['accepted'] === 1 && $today['failed'] === 4, $today);
check(
    'a list can be shorter than a page',
    array_column(Log::rows(2, [], 4), 'id') === array_slice(array_column(Log::rows(1), 'id'), 4, 4),
    Log::rows(2, [], 4),
);

// Search and period
start();
$offer = entry('', ['subject' => '50% off']);
$score = entry('', ['subject' => 'under_score']);
$form = entry('', ['headers' => ['Reply-To: Visitor <visitor@example.test>']]);
$order = entry('recipient', ['to' => 'customer@example.test']);
change($order, 'order_id', 4711);
$search = static fn(string $text, string $status = ''): array => array_map(
    'intval',
    array_column(Log::rows(1, ['status' => $status, 'search' => $text]), 'id'),
);
check('the search takes % and _ literally', $search('%') === [$offer] && $search('_') === [$score], [
    $search('%'),
    $search('_'),
]);
check(
    'it finds recipient, reply address and order number',
    $search('customer@') === [$order] &&
        $search('visitor@example') === [$form] &&
        $search('#4711') === [$order] &&
        $search('4711') === [$order],
);
check(
    'it works together with the status',
    $search('customer@', 'sent') === [] && $search('customer@', 'open') === [$order],
);
$many = array_map(static fn(int $number): string => "first.last$number@association.example.test", range(1, 100));
$invited = entry('', ['headers' => ['Bcc: ' . implode(', ', $many)]]);
check('it finds the last one of a hundred recipients', $search('first.last100@') === [$invited], last_entry());
Log::delete($invited);
$numbers = static fn($number): int => ['105' => 4711][$number] ?? 0;
add_filter('woocommerce_shortcode_order_tracking_order_id', $numbers);
$found = [$search('#105'), $search('105'), $search('4711'), $search('999')];
remove_filter('woocommerce_shortcode_order_tracking_order_id', $numbers);
check(
    'in a shop with order numbers of its own it finds the number that is shown, and nothing for an unknown one',
    $found === [[$order], [$order], [], []],
    $found,
);
$midnight = current_datetime()->setTime(0, 0)->getTimestamp();
change($offer, 'created_at', gmdate('Y-m-d H:i:s', $midnight - 60));
change($score, 'created_at', gmdate('Y-m-d H:i:s', $midnight));
check(
    'a period begins at midnight of the website',
    [Log::total(['days' => 1]), Log::total(['days' => 2]), Log::total()] === [3, 4, 4],
    [Log::total(['days' => 1]), Log::total(['days' => 2])],
);
change($offer, 'created_at', gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS + MINUTE_IN_SECONDS));
check(
    'a period longer than the retention period shows every entry',
    Log::total(['days' => 10000000]) === 4 && !str_contains($wpdb->last_query, "'-"),
    $wpdb->last_query,
);

// The entry that says how sending works
start();
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => 'second-key-4711']]);
check('without an entry there is none', Log::latest() === null && Log::last_failure() === null);
$accepted = entry('');
entry('blocked');
entry('copy');
answer(401, ['message' => 'API key is invalid']);
TestMail::send('a@example.test', 'second');
check(
    'the test of an additional connection has failed',
    last_entry()['failure'] === 'authentication' && last_entry()['details']['connection'] === 'second',
    last_entry(),
);
check(
    'emails held back on purpose and the test of an additional connection are left out',
    (int) Log::latest()['id'] === $accepted && Log::last_failure() === null,
    [Log::latest(), Log::last_failure()],
);
$early = entry('mail_error', [], ['test' => true]);
check('a test that failed before a connection was chosen counts', (int) Log::latest()['id'] === $early, Log::latest());
TestMail::send('a@example.test');
$test = newest();
check(
    'a failed test of the main connection counts while it is the newest',
    $test > $early && (int) Log::latest()['id'] === $test && (int) (Log::last_failure()['id'] ?? 0) === $test,
    [Log::latest(), Log::last_failure()],
);
entry('');
check('after a newer email it no longer does', Log::last_failure() === null, Log::last_failure());
$failed = entry('authentication');
entry('');
check('a failed email does', (int) (Log::last_failure()['id'] ?? 0) === $failed, Log::last_failure());
Log::note_resent($failed, 'sent');
check('until it was sent again', Log::last_failure() === null, Log::last_failure());
$before = entry('uncertain');
check('an unclear result is no failure', Log::last_failure() === null, Log::last_failure());

// The result of an email does not change by what other plugins send in between
$page = [200, [], '<html>Sign in to the network</html>'];
$refusal = [401, ['message' => 'API key is invalid'], null];
$taken = [200, ['id' => 'accepted'], null];
$reply = static function (array $kind): void {
    answer($kind[0], $kind[1]);
    Run::$answer['body'] = $kind[2] ?? Run::$answer['body'];
};
foreach (['wp_mail_failed', 'wp_mail_succeeded', 'wp_mail'] as $moment) {
    foreach (
        ['unclear' => [$page, $taken], 'failed' => [$refusal, $page], 'sent' => [$taken, $page]] as $wanted => [$own, $other]
    ) {
        start();
        $nested = 0;
        $between = static function ($value) use (&$between, &$nested, $moment, $reply, $own, $other) {
            remove_filter($moment, $between);
            $reply($other);
            wp_mail('other@example.test', 'In between', 'Text');
            $reply($own);
            $nested++;
            return $value;
        };
        add_filter($moment, $between);
        $reply($own);
        $result = Log::watch(static fn(): bool => wp_mail('a@example.test', 'Own', 'Text'));
        remove_filter($moment, $between);
        $subject = Log::entry($result['entry'])['subject'] ?? '';
        $expected = $moment === 'wp_mail' || ($moment === 'wp_mail_succeeded') === ($wanted === 'sent') ? 1 : 0;
        check(
            "$moment: an email in between leaves the result $wanted alone",
            $nested === $expected &&
                $result['result'] === $wanted &&
                $result['sent'] === ($wanted === 'sent') &&
                $subject === 'Own' &&
                isset(Log::resend_messages()[$wanted]),
            [$nested, $result, $subject],
        );
    }
}
start(['queue' => 1]);
$result = Log::watch(static fn(): bool => wp_mail('a@example.test', 'Waiting', 'Text'));
check(
    'an email that waits is told apart from an accepted one',
    $result['result'] === 'queued' && $result['sent'],
    $result,
);
start();
$reply($page);
$refuse = static fn($query) => str_starts_with((string) $query, 'INSERT INTO `' . Log::table())
    ? 'SELECT 1 FROM missing_table'
    : $query;
add_filter('query', $refuse);
$result = Log::watch(static fn(): bool => wp_mail('a@example.test', 'Own', 'Text'));
remove_filter('query', $refuse);
check(
    'without a log entry an unclear result stays unclear',
    $result === ['sent' => false, 'entry' => 0, 'result' => 'unclear'],
    $result,
);
start();
$reply($refusal);
$between = static function () use (&$between): void {
    remove_action('wp_mail_failed', $between);
    wp_mail('other@example.test', 'In between', 'Text');
};
add_action('wp_mail_failed', $between);
$then = gmdate('Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS);
Log::with_origin($then, static fn(): bool => wp_mail('a@example.test', 'Own', 'Text'));
$times = array_column(Log::rows(1), 'created_at', 'subject');
check(
    'an email in between does not take over the age of the other one',
    $times['Own'] === $then && $times['In between'] > $then,
    $times,
);

// Hidden subjects
start(['queue' => 1]);
Settings::update(['hide_subject' => true]);
wp_mail('a@example.test', 'Private', 'Text');
wp_mail('a@example.test', 'Private', 'Text');
$long_ago = gmdate('Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS);
$wpdb->query($wpdb->prepare('UPDATE %i SET created_at = %s, expires_at = %s', Queue::table(), $long_ago, $long_ago));
$wpdb->query($wpdb->prepare("UPDATE %i SET payload = 'damaged' ORDER BY id DESC LIMIT 1", Queue::table()));
Queue::purge();
$subjects = array_column(Log::rows(1), 'subject');
check(
    'a hidden subject does not hide how many waiting emails have expired',
    count($subjects) === 2 &&
        !in_array('Private', $subjects, true) &&
        str_contains($subjects[0], '1') &&
        $subjects[0] !== $subjects[1],
    $subjects,
);

// Files of failed emails
$file = get_temp_dir() . 'private-name.txt';
file_put_contents($file, 'File');
start(['store_body' => 1, 'keep_failed' => 1]);
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'File', 'Text', '', [$file]);
$kept = last_entry();
Log::note_resent((int) $kept['id'], 'sent');
check(
    'files kept only because of the failure are deleted once the email was sent again',
    $kept['details']['kept'] === true &&
        count(Vault::open($kept['details']['sealed'])['attachments']) === 1 &&
        last_entry()['details']['sealed'] === '',
    [$kept, last_entry()],
);
wp_mail('a@example.test', 'No file', 'Text');
$kept = last_entry();
Log::note_resent((int) $kept['id'], 'sent');
check(
    'a text the archive stores anyway stays',
    $kept['details']['kept'] === false && last_entry()['details']['sealed'] !== '',
    $kept,
);
entry('blocked', ['attachments' => [$file]]);
$copy = Vault::open(last_entry()['details']['sealed']);
check(
    'an email that never reached the mailer keeps its files too',
    $copy['replayable'] === true && $copy['attachments'][0]['name'] === basename($file),
    last_entry(),
);
entry('blocked', ['attachments' => [$file, $file . '.missing']]);
check(
    'but it cannot be sent again if one was missing',
    Vault::open(last_entry()['details']['sealed'])['replayable'] === false,
    last_entry(),
);
wp_delete_file($file);

// An email that is returned as undeliverable
start();
Alerts::save(['webhook_url' => 'https://example.com/hook']);
update_option('s_edv_mail_delivery_token', str_repeat('0', 64));
$bounce = static function (): array {
    $id = entry('', ['to' => 'gone@example.test']);
    Delivery::save($id, gmdate('Y-m-d H:i:s'), "<$id@example.test>");
    $request = new \WP_REST_Request('POST');
    foreach (
        [
            'message_id' => "<$id@example.test>",
            'status' => 'bounced',
            'occurred_at' => gmdate('c'),
            'recipient' => 'gone@example.test',
            'reason' => 'No such user',
        ] as $name => $value
    ) {
        $request->set_param($name, $value);
    }
    $answer = Delivery::accept($request);
    return [$answer->get_status(), Delivery::state($id), (int) last_entry()['pending']];
};
$found = $bounce();
check(
    'it raises an alert and blocks the address',
    $found === [202, 'bounced', array_sum(Alerts::channels())] &&
        $found[2] > 0 &&
        Blocked::among(['gone@example.test']) !== [],
    $found,
);
SiteCopy::answer(true);
$found = $bounce();
check('a test copy raises none', $found === [202, 'bounced', 0], $found);

// What a shorter storage time deletes
start();
foreach ([1, 7, 8, 13, 15, 29] as $days) {
    change(entry(''), 'created_at', gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS));
}
change(entry(''), 'created_at', gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + MINUTE_IN_SECONDS));
$older = [Log::older_than(7), Log::older_than(14), Log::older_than(30)];
check(
    'the number of entries a storage time would delete is known, with the ones of the last day',
    $older === [5, 2, 0],
    $older,
);
Settings::save_options(['retention' => 14, 'rate_period' => 'hour']);
check('exactly these are deleted', Log::total() === 5 && Log::older_than(14) === 0, Log::total());
Settings::save_options(['retention' => 7, 'rate_period' => 'hour']);
check('also with the shortest one', Log::total() === 2 && Log::older_than(7) === 0, Log::total());

// Entries of version 1.0.0
start();
$sealed = Vault::seal([
    'to' => ['a@example.test'],
    'subject' => 'Entry',
    'message' => 'Text',
    'headers' => ['From: Visitor <visitor@example.test>'],
]);
$first_version = static function (array $columns = []) use ($sealed): int {
    $id = entry('message');
    $details = [
        'from' => 'sender@example.test',
        'to' => ['a@example.test'],
        'attachments' => ['private-name.pdf', 'b.txt'],
        'sealed' => $sealed,
        'problem' => ['failure' => 'message', 'message' => 'Could not access file: private-name.pdf', 'code' => 0],
    ];
    foreach (
        $columns + ['subject' => 'Your login code: 123456', 'details' => wp_json_encode($details)] as $column => $value
    ) {
        change($id, $column, $value);
    }
    return $id;
};
$row = static fn(int $id): array => (array) $wpdb->get_row(
    $wpdb->prepare('SELECT subject, details FROM %i WHERE id = %d', Log::table(), $id),
    ARRAY_A,
);
$old = $first_version();
Log::clean_up();
check(
    'without the note of an update they stay as they are',
    $row($old)['subject'] === 'Your login code: 123456' && str_contains($row($old)['details'], 'private-name'),
    $row($old),
);
$damaged = $first_version(['details' => 'damaged']);
$erased = $first_version(['details' => Log::REDACTED, 'subject' => '', 'erased' => 1]);
$last = $first_version();
update_option(Log::CLEANUP, 0, false);
check(
    'a request about personal data does not find their sender yet',
    Privacy::export('visitor@example.test')['data'] === [],
);
Log::clean_up();
$details = Log::details($row($old));
check('the update hides the code in the subject', $row($old)['subject'] === 'Your login code: ***', $row($old));
check(
    'it keeps the number of the files and removes their names',
    $details['attachments'] === 2 &&
        !str_contains($row($old)['details'], 'private-name') &&
        str_contains($details['problem']['message'], 'Could not access file'),
    $details,
);
check(
    'the sender is found from now on, and the archived email stays complete',
    count(Privacy::export('visitor@example.test')['data']) === 2 &&
        $details['sealed'] === $sealed &&
        $details['to'] === ['a@example.test'],
    $details,
);
check(
    'an unreadable entry does not stop it, and an erased one stays erased',
    $row($damaged)['details'] === 'damaged' &&
        $row($erased) === ['subject' => '', 'details' => Log::REDACTED] &&
        Log::details($row($last))['attachments'] === 2,
    [$row($damaged), $row($erased), $row($last)],
);
Log::clean_up();
check('then it is over', get_option(Log::CLEANUP) === false);

start();
for ($number = 0; $number < 60; ++$number) {
    $first_version();
}
$open = static fn(): int => (int) $wpdb->get_var(
    $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE LOCATE(%s, details) > 0', Log::table(), 'private-name'),
);
update_option(Log::CLEANUP, 0, false);
$refuse = static fn($query) => str_starts_with((string) $query, 'UPDATE') && str_contains((string) $query, Log::table())
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $refuse);
Log::clean_up();
remove_filter('query', $refuse);
$steps = [$open()];
for ($run = 0; $run < 3; ++$run) {
    Log::clean_up();
    $steps[] = $open();
}
check(
    'it takes 50 entries with each run and leaves none out, also after the database refused a change',
    $steps === [60, 10, 0, 0] && get_option(Log::CLEANUP) === false,
    $steps,
);

// Personal data
start();
$form = entry('', ['headers' => ['Reply-To: Visitor <visitor@example.test>']]);
check(
    'the export of personal data finds a reply address',
    count(Privacy::export('visitor@example.test')['data']) === 1,
);
Privacy::erase('visitor@example.test');
$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Log::table(), $form), ARRAY_A);
check(
    'its erasure deletes the reply address',
    (int) $row['erased'] === 1 && !str_contains(serialize($row), 'visitor@'),
    $row,
);
$measured = entry('', ['to' => 'user@xn--bcher-kva.example']);
Tracking::save($measured, gmdate('Y-m-d H:i:s'), ['measured', 'user@xn--bcher-kva.example']);
$names = array_column(Privacy::export('User@bücher.example')['data'][0]['data'] ?? [], 'name');
check(
    'the export finds the measuring data of a domain with umlauts',
    !function_exists('idn_to_ascii') || in_array('Open signal', $names, true),
    $names,
);
Tracking::save($form, gmdate('Y-m-d H:i:s'), ['token', 'user@xn--bcher-kva.example']);
Tracking::withdrawn('User@bücher.example');
check(
    'a withdrawn consent also counts for a domain with umlauts',
    !function_exists('idn_to_ascii') ||
        (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tracking::table())) === 0,
);

check(
    'the files of the tests are in a folder of their own, where no file of somebody else can be',
    trailingslashit(get_temp_dir()) !== trailingslashit(sys_get_temp_dir()) &&
        WP_TEMP_DIR === untrailingslashit(get_temp_dir()),
    get_temp_dir(),
);

finish();
