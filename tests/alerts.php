<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

/**
 * Starts over with alerts to an own webhook and to Slack, both without a pause.
 */
function start(): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Alerts::save(['webhook_url' => 'https://example.com/hook', 'slack_url' => 'https://example.com/slack']);
}

/**
 * Lets an email fail, so that an alert waits.
 */
function fail(string $subject): void
{
    answer(401, ['message' => 'API key is invalid']);
    wp_mail('private@example.test', $subject, 'Private text');
    Run::$requests = [];
}

/**
 * Requests of the last run to one channel, with their decoded content.
 */
function alerts(string $channel): array
{
    $requests = array_filter(Run::$requests, static fn(array $request): bool => str_ends_with($request['url'], $channel));
    return array_values(array_map(static fn(array $request): array => (array) json_decode($request['body'], true), $requests));
}

/**
 * Moves the last alert of every channel back in time, past any pause.
 */
function wait(): void
{
    update_option(Alerts::STATE, array_map(static fn(array $state): array => ['time' => time() - DAY_IN_SECONDS] + $state, Alerts::state()));
}

start();
fail('Private subject');
answer(200, []);
Alerts::flush();
$hook = alerts('hook')[0] ?? [];
$entry = (int) last_entry()['id'];
check('one failure is reported once per channel', count(alerts('hook')) === 1 && count(alerts('slack')) === 1 && $hook['failed_count'] === 1 && $hook['event_count'] === 1 && $hook['categories'] === ['authentication' => 1], $hook);
check('the alert links to the entry and not to a filtered list', str_ends_with($hook['log_url'], '&entry=' . $entry) && str_contains(alerts('slack')[0]['text'], '&amp;entry=' . $entry), Run::$requests);
check('an alert names neither recipient nor subject nor text', !preg_match('/private/i', serialize(Run::$requests)), Run::$requests);
wait();
Run::$requests = [];
Alerts::flush();
check('a reported failure is not reported again', Run::$requests === []);

fail('One');
fail('Two');
answer(200, []);
wait();
Alerts::flush();
check('several failures link to the whole list', alerts('hook')[0]['event_count'] === 2 && str_ends_with(alerts('hook')[0]['log_url'], 'page=s-edv-mail-log'), alerts('hook'));

// A clear refusal is repeated, an unclear result is not
start();
fail('Refused');
answer(503, []);
Alerts::flush();
check('a refused alert waits for the next attempt', Alerts::state()['webhook']['result'] === 'http_503' && Alerts::state()['webhook']['failures'] === 1 && count(Log::pending(1)) === 1, Alerts::state());
answer(200, []);
wait();
Alerts::flush();
check('and arrives with it', count(alerts('hook')) === 1 && Log::pending(1) === [] && Alerts::state()['webhook']['failures'] === 0, Alerts::state());

foreach (['cURL error 28: Operation timed out after 8000 milliseconds' => ['unclear', 0], 'cURL error 7: Failed to connect' => ['http_error', 1]] as $text => [$result, $waiting]) {
    start();
    fail('Timeout');
    Run::$answer = new \WP_Error('http_request_failed', $text);
    Alerts::flush();
    check("$text: $result", Alerts::state()['webhook']['result'] === $result && count(Log::pending(1)) === $waiting, Alerts::state());
}

// The target
start();
fail('Old target');
Alerts::save(['webhook_url' => 'https://example.com/new/hook']);
check('a new target does not get the events of the former one', Log::pending(1) === [] && count(Log::pending(2)) === 1);
Alerts::save(['webhook_token' => 'made-up-token']);
check('a new token keeps the events of the same target', count(Log::pending(2)) === 1);
Alerts::save(['slack_remove' => 1]);
check('a removed channel drops its open events', Log::pending(2) === []);
$errors = Alerts::save(['email_to' => 'admin@example.test', 'email_connection' => 'gone']);
check('a missing connection for alert emails is named and not replaced', count($errors) === 1 && Alerts::stored()['email']['connection'] === 'gone' && Alerts::connection_problem() !== ''
    && Alerts::deliver('test', [], '', 'email') === 'mail_missing', [$errors, Alerts::stored()['email']]);

foreach (['http_401', 'http_404', 'http_429', 'http_503', 'http_418', 'http_blocked', 'http_error', 'mail_authentication', 'mail_missing', 'unclear', 'database_error', 'telegram_blocked'] as $result) {
    $labels[$result] = Alerts::result_label($result);
}
check('every result has an explanation of its own', !in_array('', $labels, true) && count(array_unique($labels)) === count($labels), $labels);

finish();
