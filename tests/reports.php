<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Payload;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\ReportMail;
use SchoenfelderEDV\Mail\Reports;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Tracking;
use SchoenfelderEDV\Mail\Vault;

define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';

const MONDAY = '2026-03-02';
const TUESDAY = '2026-03-03';
const NEXT_MONDAY = '2026-03-09';

/**
 * Starts over with a mail service that accepts every email and an address for the weekly report that has not got one yet.
 */
function start(array $change = []): void
{
    reset_plugin();
    delete_option('s_edv_mail_last_summary');
    delete_option('s_edv_mail_summary_attempt');
    Settings::save_setup(service_setup());
    Settings::update($change + ['summary_to' => 'owner@example.test']);
    answer(200, ['id' => 'accepted']);
}

/**
 * Lets the background task ask for the weekly report on this day and returns the reports it has sent. Reports of earlier
 * calls are forgotten. It stays this day afterwards.
 */
function reports(string $day): array
{
    $calendar = static fn($date, $format) => in_array($format, ['N', 'o-W'], true)
        ? (new \DateTimeImmutable($day))->format($format)
        : $date;
    Run::$requests = [];
    remove_all_filters('wp_date');
    add_filter('wp_date', $calendar, 10, 2);
    Reports::weekly();
    return array_map(static fn(array $request): array => (array) json_decode($request['body'], true), Run::$requests);
}

/**
 * Moves the last attempt to send the report an hour back in time.
 */
function an_hour_later(): void
{
    update_option('s_edv_mail_summary_attempt', (int) get_option('s_edv_mail_summary_attempt') - HOUR_IN_SECONDS);
}

/**
 * Sends an entry again as the action for several entries does, and returns how many emails left the website.
 */
function again(int $id): int
{
    Run::$requests = [];
    \Closure::bind(static fn() => Actions::repeat_all([$id]), null, Actions::class)();
    return count(Run::$requests);
}

/**
 * Sends an entry again as the button of the entry does.
 */
function by_button(int $id): void
{
    $entry = Log::entry($id);
    $copy = Vault::open(Log::details($entry)['sealed']);
    \Closure::bind(static fn() => Actions::send_entry($entry, $copy, 'resend'), null, Actions::class)();
}

/**
 * Adds an email to the log that was created and sent this many days ago, and returns its number.
 */
function email(string $failure = '', int $created = 0, int $sent = 0): int
{
    global $wpdb;
    Log::record(['to' => 'customer@example.test', 'subject' => 'Private subject'], $failure);
    $time = static fn(int $days): string => gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    $wpdb->update(Log::table(), ['created_at' => $time($created), 'sent_at' => $time($sent)], ['id' => newest()]);
    return newest();
}

/**
 * The text part of the first report in one line.
 */
function plain_text(array $reports): string
{
    return preg_replace('/\s+/', ' ', $reports[0]['text'] ?? '');
}

// The figures
global $wpdb;
start();
foreach (['', '', 'authentication', 'recipient', 'mail_error', 'uncertain', 'copy', 'blocked'] as $failure) {
    email($failure);
}
email('', 8, 1);
$returned = email('', 8, 8);
foreach ([newest() - 1 => 'delivered', $returned => 'bounced'] as $id => $state) {
    $wpdb->insert(Delivery::table(), [
        'id' => $id,
        'correlation' => hash('sha256', (string) $id),
        'created_at' => gmdate('Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS),
        'event_at' => gmdate('Y-m-d H:i:s'),
        'state' => $state,
    ]);
}
$found = reports(MONDAY);
$text = plain_text($found);
check(
    'on a Monday the weekly report goes to the saved address',
    count($found) === 1 &&
        $found[0]['to'] === ['owner@example.test'] &&
        $found[0]['subject'] === 'S-EDV Mail weekly report',
    $found,
);
check(
    'it names the website',
    str_contains($text, 'This report belongs to ' . preg_replace('#^https?://#', '', home_url())),
    $text,
);
check(
    'an email counts in the week in which it was sent, also when it had waited',
    str_contains($text, ' 3 Accepted '),
    $text,
);
check(
    'failed emails are counted apart from unclear and held back ones',
    str_contains($text, ' 3 Failed ') &&
        str_contains($text, 'Result unclear 1 Not sent from a test copy 1 Recipient blocked 1 '),
    $text,
);
check(
    'the feedback of the week counts, also for an older email',
    str_contains($text, 'Delivery confirmed 1 Undeliverable 1 '),
    $text,
);
check('without measured emails there is no line about them', !str_contains($text, 'Measured'), $text);
check('the report names neither recipients nor subjects', !preg_match('/customer|private subject/i', $text), $text);
check(
    'failed emails lead to the log',
    str_contains($found[0]['html'], 'page=s-edv-mail-log&#038;status=failed'),
    $found[0]['html'],
);

start();
Tracking::save(email(), gmdate('Y-m-d H:i:s'), ['made-up-token', 'customer@example.test']);
$wpdb->query($wpdb->prepare('UPDATE %i SET opened = 1', Tracking::table()));
$text = plain_text(reports(MONDAY));
check(
    'measured emails are named with their opens and clicks',
    str_contains($text, 'Measured 1 Opened 1 Clicked 0'),
    $text,
);
check(
    'results that did not occur are left out',
    !str_contains($text, 'Result unclear') && !str_contains($text, 'Recipient blocked'),
    $text,
);

// Once per week
start();
check('on another day no report goes out', reports(TUESDAY) === []);
check('the first Monday sends one', count(reports(MONDAY)) === 1);
an_hour_later();
check('the same Monday sends no second one', reports(MONDAY) === []);
check('the next Monday sends the next one', count(reports(NEXT_MONDAY)) === 1);
start(['summary_to' => '']);
check('without an address there is no report', reports(MONDAY) === []);
start(['enabled' => false]);
check('neither is there one while sending is off', reports(MONDAY) === [] && last_entry() === []);
Settings::update(['enabled' => true]);
check('it follows on the same day once sending is on', count(reports(MONDAY)) === 1);

// A report that cannot be sent
start();
answer(401, ['message' => 'API key is invalid']);
check(
    'a refused report is noted in the log',
    count(reports(MONDAY)) === 1 && last_entry()['failure'] === 'authentication',
    last_entry(),
);
answer(200, ['id' => 'accepted']);
check('it is not tried again with the next run', reports(MONDAY) === []);
an_hour_later();
check('but an hour later', count(reports(MONDAY)) === 1 && last_entry()['failure'] === '', last_entry());
check(
    'then nothing is open any more',
    Log::open_failures(7) === 0 && get_option('s_edv_mail_summary_failed') === false,
    Log::rows(1),
);
an_hour_later();
check('and no more once it was accepted', reports(MONDAY) === []);

start();
answer(401, ['message' => 'API key is invalid']);
for ($attempt = 0; $attempt < 3; $attempt++) {
    reports(MONDAY);
    an_hour_later();
}
check(
    'several failed attempts of a week are open once',
    Log::total() === 3 && Log::open_failures(7) === 1,
    Log::rows(1),
);
reports(NEXT_MONDAY);
check('the report of the next week is another one', Log::total() === 4 && Log::open_failures(7) === 2, Log::rows(1));

start();
answer(500, ['message' => 'Internal error']);
check(
    'a report with an unclear result is noted as unclear',
    count(reports(MONDAY)) === 1 && last_entry()['failure'] === 'uncertain',
    last_entry(),
);
answer(200, ['id' => 'accepted']);
an_hour_later();
check('it may have arrived, so it is not sent twice', reports(MONDAY) === []);
check('the next week has its own report', count(reports(NEXT_MONDAY)) === 1);

start();
answer(500, ['message' => 'Internal error']);
wp_mail('customer@example.test', 'Private subject', 'Text');
answer(200, ['id' => 'accepted']);
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'owner@example.test',
    'reason' => '',
]);
check('a report to a blocked address is not sent', reports(MONDAY) === []);
Blocked::erase('owner@example.test');
an_hour_later();
check('the unclear result of an email before it does not count for the report', count(reports(MONDAY)) === 1);

start(['summary_to' => '']);
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'owner@example.test',
    'reason' => '',
]);
Settings::save_summary('Owner@example.test');
check(
    'an address that was blocked before gets the report once it is saved for it',
    count(reports(MONDAY)) === 1 && Blocked::total() === 0,
    [last_entry(), Blocked::rows(1)],
);

// Failures of other emails and attempts by hand
start(['keep_failed' => true]);
$other = 0;
$meanwhile = static function () use (&$other): void {
    global $wpdb;
    // Another request writes to the log at the same moment.
    $wpdb->insert(Log::table(), [
        'created_at' => gmdate('Y-m-d H:i:s'),
        'failure' => 'authentication',
        'recipients' => 'customer@example.test',
        'subject' => 'Order',
        'details' => '{}',
    ]);
    $other = $wpdb->insert_id;
};
answer(401, ['message' => 'API key is invalid']);
add_action('wp_mail_failed', $meanwhile);
reports(MONDAY);
remove_action('wp_mail_failed', $meanwhile);
answer(200, ['id' => 'accepted']);
an_hour_later();
reports(MONDAY);
$rows = array_column(Log::rows(1), 'resent', 'id');
check(
    'the note about a failed report never lands on another email',
    $rows[$other] === '' && $rows[$other - 1] === 'replaced',
    $rows,
);

start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
again(newest());
check('a report that also fails by hand is open once', Log::open_failures(7) === 1, Log::rows(1));
answer(200, ['id' => 'accepted']);
again(newest());
an_hour_later();
check(
    'once it was accepted by hand no second one follows',
    reports(MONDAY) === [] && Log::open_failures(7) === 0,
    Log::rows(1),
);
an_hour_later();
check('the next week has its own report again', count(reports(NEXT_MONDAY)) === 1);

// With the queue on: the report is not queued, and one sent again by hand that fails in the queue is tried again.
start(['queue' => true, 'keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
check(
    'the report never waits in the queue',
    Queue::waiting() === 0 && last_entry()['failure'] === 'authentication',
    last_entry(),
);
$report = newest();
again($report);
an_hour_later();
check('while the one sent by hand waits there is no second one', reports(MONDAY) === [] && Queue::waiting() === 1);
Queue::run();
answer(200, ['id' => 'accepted']);
an_hour_later();
check('after it failed in the queue the report goes out', count(reports(MONDAY)) === 1, Log::rows(1));
an_hour_later();
check('and only once', reports(MONDAY) === [], Log::rows(1));

start(['queue' => true, 'keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
again(newest());
Log::delete(newest());
answer(200, ['id' => 'accepted']);
an_hour_later();
$early = reports(MONDAY);
$during = [];
$beside = static function ($answer) use (&$during, &$beside) {
    remove_filter('pre_http_request', $beside, 1);
    an_hour_later();
    $during = [Queue::waiting(), get_option('s_edv_mail_last_summary')];
    Reports::weekly();
    return $answer;
};
add_filter('pre_http_request', $beside, 1);
Run::$requests = [];
Queue::run();
$sent = count(Run::$requests);
an_hour_later();
check(
    'nor if the failed entry was deleted meanwhile, also while the waiting one is being sent',
    $early === [] && $during === [0, '2026-10'] && $sent === 1 && reports(MONDAY) === [],
    [$early, $during, $sent, Log::rows(1)],
);

start(['queue' => true, 'keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
again(newest());
answer(500, []);
Queue::run();
$unclear = last_entry()['failure'];
Log::delete(newest());
answer(200, ['id' => 'accepted']);
an_hour_later();
check(
    'one sent by hand that may have arrived is not followed by another, also without its entry',
    $unclear === 'uncertain' && reports(MONDAY) === [],
    [$unclear, Log::rows(1)],
);

// Somebody sends the refused report again before the background task has noted which entry it is.
foreach ([200 => 0, 401 => 1, 500 => 0] as $status => $expected) {
    start(['keep_failed' => true]);
    answer(401, ['message' => 'API key is invalid']);
    $early = static function () use (&$early, $status): void {
        remove_action('wp_mail_failed', $early, PHP_INT_MAX);
        answer($status, ['id' => 'accepted']);
        again(newest());
    };
    add_action('wp_mail_failed', $early, PHP_INT_MAX);
    reports(MONDAY);
    answer(200, ['id' => 'accepted']);
    an_hour_later();
    $sent = count(reports(MONDAY));
    check("after a report sent by hand at once with status $status, $expected more follow", $sent === $expected, [
        $sent,
        Log::rows(1),
    ]);
}

// Sent again twice: the first email still waits, the second one is refused.
start(['queue' => true, 'keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
$failed = newest();
again($failed);
Settings::update(['queue' => false]);
by_button($failed);
answer(200, ['id' => 'accepted']);
an_hour_later();
check(
    'as long as an earlier one waits, a refused one does not bring another',
    Queue::waiting() === 1 && reports(MONDAY) === [],
    [Queue::waiting(), Log::rows(1)],
);

// The archive keeps the text of every attempt. Without the later ones an earlier one can be sent again.
foreach ([200 => 0, 401 => 1, 500 => 0] as $status => $expected) {
    start(['store_body' => true]);
    answer(401, ['message' => 'API key is invalid']);
    reports(MONDAY);
    $first = newest();
    again($first);
    again(newest());
    Log::delete(newest());
    Log::delete(newest());
    answer($status, ['id' => 'accepted']);
    by_button($first);
    answer(200, ['id' => 'accepted']);
    an_hour_later();
    $sent = count(reports(MONDAY));
    check(
        "after the first of several attempts was sent again with status $status, $expected more follow",
        $sent === $expected,
        [$sent, Log::rows(1)],
    );
}

start(['queue' => true, 'keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
Log::delete(newest());
wp_mail('customer@example.test', 'Order', 'Text');
answer(200, ['id' => 'accepted']);
an_hour_later();
check(
    'the waiting email of somebody else does not hold the report back',
    count(reports(MONDAY)) === 1 && Queue::waiting() === 1,
    Queue::waiting(),
);

start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
Log::delete(newest());
answer(200, ['id' => 'accepted']);
an_hour_later();
check('without a waiting email a deleted report is made anew', count(reports(MONDAY)) === 1, Log::rows(1));

// The report sent by hand is refused. Before that request ends, somebody sends its new entry again, which waits.
start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
$early = static function () use (&$early): void {
    remove_action('wp_mail_failed', $early, PHP_INT_MAX);
    Settings::update(['queue' => true]);
    again(newest());
    Settings::update(['queue' => false]);
};
add_action('wp_mail_failed', $early, PHP_INT_MAX);
again(newest());
answer(200, ['id' => 'accepted']);
an_hour_later();
$early = reports(MONDAY);
Queue::run();
check(
    'no report goes out while the one sent again during a refusal waits',
    $early === [] && count(Run::$requests) === 1,
    [$early, Run::$requests, Log::rows(1)],
);

// The new entry of a refusal is sent again before the week counts as open.
start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
$early = static function (string $query) use (&$early): string {
    if (str_starts_with($query, 'UPDATE') && str_contains($query, 's_edv_mail_summary_failed')) {
        remove_filter('query', $early);
        answer(200, ['id' => 'accepted']);
        again(newest());
    }
    return $query;
};
add_filter('query', $early);
again(newest());
remove_filter('query', $early);
an_hour_later();
check('no report follows one that was sent again before the refusal was noted', reports(MONDAY) === [], Log::rows(1));

// Somebody tries to send the failed entry once more while the sending is off. The email that waits is refused later.
start(['keep_failed' => true, 'queue' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
$failed = newest();
by_button($failed);
an_hour_later();
Settings::update(['enabled' => false]);
by_button($failed);
Settings::update(['enabled' => true]);
Queue::run();
answer(200, ['id' => 'accepted']);
an_hour_later();
check('an attempt while the sending is off costs no report', count(reports(MONDAY)) === 1, Log::rows(1));

// Two attempts of a chain can be sent again, because the one between them was deleted. Either of them can be refused.
foreach (
    ['the later one is refused at once' => false, 'the first one is refused in the queue' => true] as $what => $both
) {
    start(['keep_failed' => true, 'store_body' => true]);
    answer(401, ['message' => 'API key is invalid']);
    reports(MONDAY);
    $first = newest();
    again($first);
    $between = newest();
    again($between);
    $last = newest();
    Log::delete($between);
    an_hour_later();
    Settings::update(['queue' => true]);
    by_button($first);
    Settings::update(['queue' => $both]);
    by_button($last);
    $answers = $both ? [400, 200] : [200];
    $accepted = 0;
    $service = static function (mixed $response) use (&$answers, &$accepted): mixed {
        $status = array_shift($answers) ?? 200;
        $accepted += (int) ($status === 200);
        answer($status, ['id' => 'accepted']);
        return $response;
    };
    add_filter('pre_http_request', $service, 1);
    Queue::run();
    an_hour_later();
    reports(MONDAY);
    remove_filter('pre_http_request', $service, 1);
    check("of two attempts that are open, one arrives: $what", $accepted === 1, [$accepted, Log::rows(1)]);
}

// Somebody sends an earlier attempt again while the mail service still answers the background task.
start(['keep_failed' => true, 'store_body' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
$first = newest();
again($first);
Log::delete(newest());
an_hour_later();
answer(200, ['id' => 'accepted']);
$during = static function (mixed $response) use (&$during, $first): mixed {
    remove_filter('pre_http_request', $during, 0);
    by_button($first);
    return $response;
};
add_filter('pre_http_request', $during, 0);
check('nothing is sent by hand while the background task sends the report', count(reports(MONDAY)) === 1, Log::rows(1));

// Large numbers stand next to each other on a phone
$sizes = [];
foreach ([7, 1234567, 123456789] as $number) {
    $totals = array_replace(Reports::totals(7), ['attempts' => $number, 'accepted' => $number]);
    $html = ReportMail::build('owner@example.test', $totals)['message'];
    preg_match('/font-size:(\d+)px[^>]*>' . number_format_i18n($number) . '</', $html, $size);
    $sizes[] = (int) ($size[1] ?? 0);
}
check('a long number is smaller', $sizes === [36, 23, 18], $sizes);

$labels = [];
foreach ([[], ['accepted' => 5], ['accepted' => 5, 'unclear' => 1], ['accepted' => 5, 'bounced' => 1], ['failed' => 1]] as $numbers) {
    $totals = array_replace(array_map(static fn(): int => 0, Reports::totals(7)), $numbers);
    preg_match('/border-radius:14px[^>]*>([^<]+)</', ReportMail::build('owner@example.test', $totals)['message'], $label);
    $labels[] = $label[1] ?? '';
}
check(
    'the report only says that all is good if nothing is open',
    $labels === ['For information', 'All good', 'With a note', 'With a note', 'With a note'],
    $labels,
);

start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
an_hour_later();
reports(MONDAY);
an_hour_later();
reports(MONDAY);
check('a report that keeps failing is open once', Log::open_failures(7) === 1, Log::rows(1));

// An unclear report, and another plugin sends an email of its own when it hears of that
start(['keep_failed' => true]);
answer(200, []);
Run::$answer['body'] = '<html>Sign in to the network</html>';
$between = static function () use (&$between): void {
    remove_action('wp_mail_failed', $between);
    answer(200, ['id' => 'accepted']);
    wp_mail('other@example.test', 'In between', 'Text');
};
add_action('wp_mail_failed', $between);
reports(MONDAY);
an_hour_later();
check('a report that may have arrived is not sent twice', count(reports(MONDAY)) === 0, Log::rows(1));

start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
again(newest());
answer(200, ['id' => 'accepted']);
an_hour_later();
check(
    'after a failed attempt by hand the next report settles all of them',
    count(reports(MONDAY)) === 1 && Log::open_failures(7) === 0,
    Log::rows(1),
);

start(['keep_failed' => true]);
answer(401, ['message' => 'API key is invalid']);
reports(MONDAY);
an_hour_later();
add_filter('pre_wp_mail', '__return_false');
reports(MONDAY);
remove_filter('pre_wp_mail', '__return_false');
check('an attempt without an entry of its own leaves the failed one open', Log::open_failures(7) === 1, Log::rows(1));

delete_option('s_edv_mail_last_summary');
delete_option('s_edv_mail_summary_attempt');
finish();
