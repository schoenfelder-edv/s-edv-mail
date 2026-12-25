<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

/**
 * Starts over with a mail service that accepts every email and with the given options.
 */
function start(array $options): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::save_options($options + ['retention' => 30, 'rate_period' => 'hour']);
    update_option(Lifecycle::HEARTBEAT, time());
    answer(200, ['id' => 'accepted']);
}

/**
 * Subjects of the emails that reached the mail service.
 */
function delivered(): array
{
    return array_map(static fn(array $request): string => (string) (json_decode($request['body'], true)['subject'] ?? ''), Run::$requests);
}

/**
 * Moves the waiting emails back in time.
 */
function age(int $seconds): void
{
    global $wpdb;
    $then = gmdate('Y-m-d H:i:s', time() - $seconds);
    $wpdb->query($wpdb->prepare("UPDATE %i SET created_at = %s, queued_at = %s, next_try = NULL WHERE state = 'queued'", Queue::table(), $then, $then));
}

global $wpdb;

start([]);
check('without queue and limit an email is sent at once', wp_mail('a@example.test', 'At once', 'Text') && delivered() === ['At once'] && Queue::counts() === [], delivered());

start(['queue' => 1]);
check('with the queue an email waits', wp_mail('a@example.test', 'Waiting', 'Private text') && delivered() === [] && Queue::counts() === ['queued' => 1], Queue::counts());
$payload = (string) $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i', Queue::table()));
check('a waiting email is stored encrypted', $payload !== '' && !str_contains($payload, 'Private text') && !str_contains($payload, 'a@example.test'));
Queue::run();
check('the maintenance task sends it once', delivered() === ['Waiting'] && Queue::counts() === ['sent' => 1], [delivered(), Queue::counts()]);
Queue::run();
check('a second run sends nothing again', delivered() === ['Waiting']);
check('the content is deleted after sending', (int) $wpdb->get_var($wpdb->prepare('SELECT LENGTH(payload) FROM %i', Queue::table())) === 0);

start(['rate' => 2]);
foreach (['One', 'Two', 'Three'] as $subject) {
    wp_mail('a@example.test', $subject, 'Text');
}
check('past the send limit an email waits', delivered() === ['One', 'Two'] && Queue::counts() === ['queued' => 1], [delivered(), Queue::counts()]);
Queue::run();
check('the maintenance task keeps to the limit', delivered() === ['One', 'Two'] && Queue::counts() === ['queued' => 1]);
check('a password email does not wait', retrieve_password(get_userdata(1)->user_login) === true && count(delivered()) === 3 && Queue::counts() === ['queued' => 1], [delivered(), Queue::counts()]);
$wpdb->query($wpdb->prepare('DELETE FROM %i', Queue::rate_table()));
Queue::run();
check('in the next period the waiting email goes out', array_slice(delivered(), -1) === ['Three'] && Queue::counts() === ['sent' => 1], [delivered(), Queue::counts()]);

start(['queue' => 1]);
wp_mail('a@example.test', 'Later', 'Text');
no_answer();
Queue::run();
check('an email waits again when the service cannot be reached', Queue::postponed() === 1 && Queue::counts() === ['queued' => 1] && last_entry() === [], [Queue::counts(), last_entry()]);
answer(200, ['id' => 'accepted']);
Queue::run();
check('it is not tried again before the pause is over', delivered() === []);
age(60);
Queue::run();
check('after the pause it goes out', delivered() === ['Later'] && Queue::counts() === ['sent' => 1], [delivered(), Queue::counts()]);

start(['queue' => 1]);
wp_mail('a@example.test', 'Refused', 'Text');
answer(401, ['message' => 'API key is invalid']);
Queue::run();
check('a refused email is not repeated', Queue::counts() === ['failed' => 1] && last_entry()['failure'] === 'authentication', [Queue::counts(), last_entry()]);

// The mail service answers, but not with a success
$left = static fn(): int => strtotime((string) $wpdb->get_var($wpdb->prepare('SELECT next_try FROM %i', Queue::table())) . ' UTC') - time();
start(['queue' => 1, 'rate' => 1]);
wp_mail('a@example.test', 'Throttled', 'Text');
answer(429, ['message' => 'Too many requests'], ['retry-after' => '600']);
Queue::run();
check('an email waits when the service asks for a pause', Queue::postponed() === 1 && last_entry() === [] && $left() > 580 && $left() <= 600, [Queue::counts(), $left()]);
answer(200, ['id' => 'accepted']);
Queue::run();
check('it is not tried again before that pause is over', delivered() === []);
age(60);
Queue::run();
Queue::run();
check('then it goes out once', delivered() === ['Throttled'] && Queue::counts() === ['sent' => 1], [delivered(), Queue::counts()]);
foreach ([
    'a used up monthly quota' => [429, ['message' => 'You have reached your monthly quota'], 'failed', '60'],
    'a blocked account' => [429, ['message' => 'Account suspended'], 'failed', '60'],
    'a pause longer than an email may wait' => [429, ['message' => 'Too many requests'], 'failed', '900000'],
    'an error of the service' => [503, ['message' => 'Unavailable'], 'uncertain', '60'],
] as $what => [$status, $body, $state, $pause]) {
    start(['queue' => 1]);
    wp_mail('a@example.test', 'Ended', 'Text');
    answer($status, $body, ['retry-after' => $pause]);
    Queue::run();
    age(60);
    Queue::run();
    check("$what is not repeated", count(delivered()) === 1 && Queue::counts() === [$state => 1], [delivered(), Queue::counts()]);
}

start(['queue' => 1]);
wp_mail('a@example.test', 'Too old', 'Text');
age(4 * DAY_IN_SECONDS);
Queue::purge();
Queue::run();
check('an email older than three days is not sent any more', delivered() === [] && Queue::counts() === ['expired' => 1]
    && last_entry()['failure'] === 'queue_expired' && last_entry()['subject'] === 'Too old', [Queue::counts(), last_entry()]);

start(['queue' => 1]);
wp_mail('a@example.test', 'Interrupted', 'Text');
$wpdb->query($wpdb->prepare("UPDATE %i SET state = 'sending', claimed_at = %s", Queue::table(), gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)));
Queue::run();
check('an interrupted email is reported and not sent twice', delivered() === [] && Queue::counts() === ['uncertain' => 1], [delivered(), Queue::counts()]);

check('an email waits when the server name cannot be found, but not for a private address', Queue::unreached(['failure' => 'connection', 'reason' => 'not_public'])
    && !Queue::unreached(['failure' => 'connection', 'reason' => 'private']));

// Send limit
start(['queue' => 1, 'rate' => 100, 'rate_period' => 'day']);
for ($number = 1; $number <= 120; ++$number) {
    wp_mail('a@example.test', "Number $number", 'Text');
}
for ($run = 0; $run < 12; ++$run) {
    Queue::run();
}
check('of 120 emails a limit of 100 lets 100 out and keeps 20', count(delivered()) === 100 && count(array_unique(delivered())) === 100 && Queue::counts() === ['queued' => 20, 'sent' => 100], [count(delivered()), Queue::counts()]);

start(['rate' => 1]);
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Refused at once', 'Text');
answer(200, ['id' => 'accepted']);
check('an email that never left gives its place in the send limit back', wp_mail('a@example.test', 'Next', 'Text') && delivered() === ['Next'] && Queue::counts() === [], [delivered(), Queue::counts()]);

start(['rate' => 1]);
answer(500, ['message' => 'Internal error']);
wp_mail('a@example.test', 'Unclear', 'Text');
answer(200, ['id' => 'accepted']);
wp_mail('a@example.test', 'Next', 'Text');
check('an email with an unclear result keeps its place', delivered() === [] && Queue::counts() === ['queued' => 1], [delivered(), Queue::counts()]);

start(['queue' => 1]);
answer(500, ['message' => 'Internal error']);
wp_mail('a@example.test', 'Unclear', 'Text');
Queue::run();
Queue::run();
check('an email of the queue with an unclear result is shown as unclear and not sent again', count(delivered()) === 1 && Queue::counts() === ['uncertain' => 1], [delivered(), Queue::counts()]);

start(['queue' => 1, 'rate' => 1]);
wp_mail('a@example.test', 'Not reached', 'Text');
no_answer();
Queue::run();
answer(200, ['id' => 'accepted']);
age(60);
Queue::run();
check('a postponed email does not use up the send limit', delivered() === ['Not reached'] && Queue::counts() === ['sent' => 1], [delivered(), Queue::counts()]);

// Saved settings and the pauses between two attempts
start(['queue' => 1]);
wp_mail('a@example.test', 'Pause', 'Text');
no_answer();
Queue::run();
answer(200, ['id' => 'accepted']);
Settings::save_setup(['api_key' => ''] + service_setup());
Queue::run();
check('saving the same setup again keeps the pause', delivered() === [] && Queue::counts() === ['queued' => 1], [delivered(), Queue::counts()]);
Settings::save_setup(['api_key' => 'another-key-4712'] + service_setup());
Queue::run();
check('a new key lets the email go out at once', delivered() === ['Pause'], delivered());

// Storage time and waiting emails
start(['queue' => 1]);
wp_mail('a@example.test', 'Keep me', 'Text');
$wpdb->query($wpdb->prepare('UPDATE %i SET created_at = %s', Queue::table(), gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS)));
$options = ['queue' => 1, 'retention' => 7, 'rate_period' => 'hour'];
check('the number of waiting emails a shorter storage time deletes is known', Queue::lost_with(7) === 1 && Queue::lost_with(14) === 0 && Queue::lost_with(60) === 0);
$errors = Settings::save_options($options);
check('without confirmation the storage time stays', count($errors) === 1 && Settings::retention() === 30 && Queue::waiting() === 1, $errors);
$errors = Settings::save_options($options + ['retention_confirmed' => 2]);
check('a wrong number confirms nothing', count($errors) === 1 && Settings::retention() === 30 && Queue::waiting() === 1, $errors);
$errors = Settings::save_options($options + ['retention_confirmed' => 1]);
check('with the right number the storage time changes and the email is deleted', $errors === [] && Settings::retention() === 7 && Queue::waiting() === 0, $errors);

start(['queue' => 1, 'rate' => 5, 'rate_period' => 'month']);
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'month', 'retention' => 7]);
check('a storage time shorter than the longest wait is pointed out', Queue::retention_warning() !== '');
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'hour', 'retention' => 30]);
check('otherwise there is no such hint', Queue::retention_warning() === '');

finish();
