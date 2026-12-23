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

finish();
