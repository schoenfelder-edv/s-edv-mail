<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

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
    $requests = array_filter(
        Run::$requests,
        static fn(array $request): bool => str_ends_with($request['url'], $channel),
    );
    return array_values(
        array_map(static fn(array $request): array => (array) json_decode($request['body'], true), $requests),
    );
}

/**
 * Moves the last alert of every channel back in time, past any pause.
 */
function wait(): void
{
    update_option(
        Alerts::STATE,
        array_map(static fn(array $state): array => ['time' => time() - DAY_IN_SECONDS] + $state, Alerts::state()),
    );
}

start();
fail('Private subject');
answer(200, []);
Alerts::flush();
$hook = alerts('hook')[0] ?? [];
$entry = (int) last_entry()['id'];
check(
    'one failure is reported once per channel',
    count(alerts('hook')) === 1 &&
        count(alerts('slack')) === 1 &&
        $hook['failed_count'] === 1 &&
        $hook['event_count'] === 1 &&
        $hook['categories'] === ['authentication' => 1],
    $hook,
);
check(
    'the alert links to the entry and not to a filtered list',
    str_ends_with($hook['log_url'], '&entry=' . $entry) &&
        str_contains(alerts('slack')[0]['text'], '&amp;entry=' . $entry),
    Run::$requests,
);
check(
    'an alert names neither recipient nor subject nor text',
    !preg_match('/private/i', serialize(Run::$requests)),
    Run::$requests,
);
wait();
Run::$requests = [];
Alerts::flush();
check('a reported failure is not reported again', Run::$requests === []);

// The pause between two alerts of one channel
start();
fail('First');
answer(200, []);
Alerts::flush();
fail('Second');
answer(200, []);
Alerts::flush();
$soon = count(Run::$requests);
update_option(
    Alerts::STATE,
    array_map(static fn(array $state): array => ['time' => time() - 15 * MINUTE_IN_SECONDS] + $state, Alerts::state()),
);
Alerts::flush();
check(
    'the next alert waits until 15 minutes are over',
    $soon === 0 && count(alerts('hook')) === 1 && count(alerts('slack')) === 1,
    [$soon, Run::$requests],
);
$shorter = static fn(int $minutes): int => $minutes - 20;
add_filter('s_edv_mail_alert_interval', $shorter);
$changed = [Alerts::interval('sms'), Alerts::interval('slack')];
remove_filter('s_edv_mail_alert_interval', $shorter);
check(
    'code can change the pause, which is longer for an SMS and never negative',
    Alerts::interval('sms') === 60 && $changed === [40, 0],
    $changed,
);

start();
fail('One');
fail('Two');
answer(200, []);
Alerts::flush();
check(
    'several failures link to the list of the open ones',
    alerts('hook')[0]['event_count'] === 2 &&
        str_ends_with(alerts('hook')[0]['log_url'], 'page=s-edv-mail-log&status=open'),
    alerts('hook'),
);

start();
fail('One');
fail('Two');
$GLOBALS['wpdb']->query(
    $GLOBALS['wpdb']->prepare(
        'UPDATE %i SET created_at = %s, sent_at = %s',
        Log::table(),
        gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS),
        gmdate('Y-m-d H:i:s'),
    ),
);
answer(200, []);
Alerts::flush();
parse_str((string) wp_parse_url(alerts('hook')[0]['log_url'], PHP_URL_QUERY), $filter);
check('that list also has the ones that waited for ten days before', Log::total($filter) === 2, $filter);

foreach (['unclear results' => 500, 'undeliverable emails' => 200] as $what => $status) {
    start();
    $ids = [];
    foreach (['One', 'Two'] as $subject) {
        answer($status, ['id' => 'accepted']);
        wp_mail('private@example.test', $subject, 'Text');
        $ids[] = (int) last_entry()['id'];
    }
    foreach ($status === 200 ? $ids : [] as $id) {
        $GLOBALS['wpdb']->insert(Delivery::table(), [
            'id' => $id,
            'correlation' => hash('sha256', (string) $id),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'state' => 'bounced',
        ]);
        Log::mark_waiting([$id], Alerts::channels()['webhook']);
    }
    answer(200, []);
    Alerts::flush();
    $hook = alerts('hook')[0] ?? [];
    check(
        "several $what link to the whole list, because none of them is open there",
        $hook['failed_count'] === 2 && str_ends_with($hook['log_url'], 'page=s-edv-mail-log'),
        $hook,
    );
}

// What each service gets
reset_plugin();
Settings::save_setup(service_setup());
Alerts::save([
    'slack_url' => 'https://example.com/slack',
    'teams_url' => 'https://example.com/teams',
    'discord_url' => 'https://example.com/discord',
    'webhook_url' => 'https://example.com/hook',
    'webhook_token' => 'made-up-token',
    'sms_account' => 'AC' . str_repeat('0', 32),
    'sms_token' => 'made-up-token',
    'sms_from' => '+491234567',
    'sms_to' => '+491234568',
    'telegram_token' => '123456789:' . str_repeat('a', 35),
    'telegram_chat' => '-100123',
]);
$headers = [];
$listener = static function (array $arguments, string $url) use (&$headers): array {
    $headers[$url] = $arguments['headers'];
    return $arguments;
};
add_filter('http_request_args', $listener, 10, 2);
fail('Private subject');
answer(200, []);
$headers = [];
Alerts::flush();
remove_filter('http_request_args', $listener);
parse_str(
    array_column(Run::$requests, 'body', 'url')[
        'https://api.twilio.com/2010-04-01/Accounts/AC' . str_repeat('0', 32) . '/Messages.json'
    ] ?? '',
    $sms,
);
$link = '&entry=' . last_entry()['id'];
check(
    'an SMS goes to the saved number, without a link',
    ($sms['To'] ?? '') === '+491234568' &&
        $sms['From'] === '+491234567' &&
        $sms['Body'] !== '' &&
        !str_contains($sms['Body'], 'page=s-edv-mail-log'),
    $sms,
);
$telegram = alerts('bot123456789:' . str_repeat('a', 35) . '/sendMessage')[0] ?? [];
check(
    'Telegram gets the chat, the text and the link',
    ($telegram['chat_id'] ?? '') === '-100123' &&
        str_ends_with($telegram['text'], $link) &&
        $telegram['link_preview_options'] === ['is_disabled' => true],
    $telegram,
);
$teams = alerts('teams')[0] ?? [];
check(
    'Teams gets a card with the text',
    ($teams['type'] ?? '') === 'message' &&
        str_ends_with($teams['attachments'][0]['content']['body'][0]['text'], $link),
    $teams,
);
$slack = alerts('slack')[0] ?? [];
check(
    'Slack gets the text without a link preview',
    str_contains($slack['text'] ?? '', 'page=s-edv-mail-log') && $slack['unfurl_links'] === false,
    $slack,
);
$discord = alerts('discord')[0] ?? [];
check(
    'Discord gets the text without a link preview and mentions nobody',
    str_ends_with($discord['content'] ?? '', $link) &&
        $discord['allowed_mentions'] === ['parse' => []] &&
        $discord['flags'] === 4,
    $discord,
);
check(
    'only the own webhook gets its token, and Twilio the one of the account',
    $headers['https://example.com/hook']['Authorization'] === 'Bearer made-up-token' &&
        count(array_column($headers, 'Authorization')) === 2 &&
        count(preg_grep('/^Basic /', array_column($headers, 'Authorization'))) === 1 &&
        $headers['https://example.com/hook']['Idempotency-Key'] === alerts('hook')[0]['event_id'],
    $headers,
);

// An alert by email goes to the operator only, so it may name the emails
reset_plugin();
Settings::save_setup(service_setup());
Alerts::save(['email_to' => 'owner@example.test']);
for ($number = 1; $number <= 11; $number++) {
    fail("Order $number");
}
answer(200, ['id' => 'accepted']);
Alerts::flush();
$text = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['text'] ?? '');
preg_match_all('/^.* · Sign-in failed · private@example\.test · (Order \d+)$/m', $text, $lines);
check(
    'an alert by email names the first ten failed emails with reason, recipient and subject',
    count(Run::$requests) === 1 &&
        $lines[1] === array_map(static fn(int $number): string => "Order $number", range(1, 10)) &&
        str_contains($text, "Order 10\n…\n") &&
        !str_contains($text, 'Private text'),
    $text,
);

$html = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['html'] ?? '');
check(
    'the same alert has a part with the look of the plugin',
    str_contains($html, '11 emails need attention</h1>') &&
        str_contains($html, '>Action needed</span>') &&
        substr_count($html, '<br>private@example.test') === 10,
    $html,
);

// Visitors can write the subject, for example in a contact form
reset_plugin();
Settings::save_setup(service_setup());
Alerts::save(['email_to' => 'owner@example.test']);
fail('<img src=x onerror=alert(1)>Offer');
answer(200, ['id' => 'accepted']);
Alerts::flush();
$html = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['html'] ?? '');
check('a subject with markup stays text in the alert', str_contains($html, 'Offer</strong>') && !str_contains($html, '<img src=x'), $html);

$shown = [];
foreach ([['failover'], ['uncertain'], ['failover', 'authentication'], ['bounce']] as $kinds) {
    Run::$requests = [];
    $data = ['event_count' => count($kinds), 'first_log_id' => 1, 'last_log_id' => 2, 'categories' => array_fill_keys($kinds, 1)];
    Alerts::deliver('alert', $data, '[]', 'email');
    $html = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['html'] ?? '');
    preg_match('/border-radius:14px[^>]*>([^<]+)</', $html, $label);
    $shown[] = $label[1] ?? '';
}
check('an alert asks for action only if an email did not arrive', $shown === ['With a note', 'With a note', 'Action needed', 'Action needed'], $shown);

Run::$requests = [];
Alerts::deliver('test', [], '', 'email');
$html = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['html'] ?? '');
check('a test alert says that all is good', str_contains($html, 'The alert channel works</h1>') && str_contains($html, '>All good</span>'), $html);

answer(401, ['message' => 'API key is invalid']);
$many = array_map(static fn(int $number): string => "member$number@example.test", range(1, 100));
wp_mail($many, 'Invitation', 'Text');
answer(200, ['id' => 'accepted']);
wait();
Alerts::flush();
$text = (string) (json_decode(Run::$requests[0]['body'] ?? '', true)['text'] ?? '');
check(
    'of many recipients it only names the first five',
    str_contains($text, ' · ' . implode(', ', array_slice($many, 0, 5)) . ", … · Invitation\n"),
    $text,
);

// A clear refusal is repeated, an unclear result is not
start();
fail('Refused');
answer(503, []);
Alerts::flush();
check(
    'a refused alert waits for the next attempt',
    Alerts::state()['webhook']['result'] === 'http_503' &&
        Alerts::state()['webhook']['failures'] === 1 &&
        count(Log::pending(1)) === 1,
    Alerts::state(),
);
answer(200, []);
wait();
Alerts::flush();
check(
    'and arrives with it',
    count(alerts('hook')) === 1 && Log::pending(1) === [] && Alerts::state()['webhook']['failures'] === 0,
    Alerts::state(),
);

foreach (
    [
        'cURL error 28: Operation timed out after 8000 milliseconds' => ['unclear', 0],
        'cURL error 7: Failed to connect' => ['http_error', 1],
    ] as $text => [$result, $waiting]
) {
    start();
    fail('Timeout');
    Run::$answer = new \WP_Error('http_request_failed', $text);
    Alerts::flush();
    check(
        "$text: $result",
        Alerts::state()['webhook']['result'] === $result && count(Log::pending(1)) === $waiting,
        Alerts::state(),
    );
}

start();
Alerts::save(['webhook_url' => 'https://192.0.2.1:5678/hook']);
Run::$answer = new \WP_Error('http_request_failed', 'A valid URL was not provided.');
check(
    'an address WordPress does not connect to is named as the reason',
    Alerts::test('webhook') === 'http_refused',
    Alerts::state(),
);

// What Telegram answers, in the form in which it does
reset_plugin();
Settings::save_setup(service_setup());
Alerts::save(['telegram_token' => '123456789:' . str_repeat('a', 35), 'telegram_chat' => '-100123']);
foreach (
    [
        'nobody has started the chat yet' => [400, 'Bad Request: chat not found', 'telegram_start'],
        'the recipient has blocked the bot' => [403, 'Forbidden: bot was blocked by the user', 'telegram_blocked'],
        'the token is wrong' => [401, 'Unauthorized', 'telegram_token'],
        'the token has the wrong form' => [404, 'Not Found', 'telegram_token'],
        'the text is refused' => [400, 'Bad Request: message is too long', 'http_400'],
        'there are too many messages' => [429, 'Too Many Requests: retry after 5', 'http_429'],
        'Telegram has a problem of its own' => [502, 'Bad Gateway', 'http_502'],
    ] as $when => [$status, $description, $expected]
) {
    answer($status, ['ok' => false, 'error_code' => $status, 'description' => $description]);
    $result = Alerts::test('telegram');
    check(
        "Telegram, when $when: $expected",
        $result === $expected && str_ends_with(Alerts::last('telegram'), Alerts::result_label($expected)),
        [$result, Alerts::last('telegram')],
    );
}
Run::$answer['response']['code'] = 400;
Run::$answer['body'] = '<html>Bad Request</html>';
check(
    'an answer that does not come from Telegram itself keeps its status',
    Alerts::test('telegram') === 'http_400',
    Alerts::state(),
);
fail('Unknown chat');
answer(400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']);
Alerts::flush();
$waiting = count(Log::pending(array_sum(Alerts::channels())));
answer(200, ['ok' => true]);
wait();
Alerts::flush();
check(
    'an alert waits until somebody has started the chat',
    $waiting === 1 && count(alerts('sendMessage')) === 1 && Log::pending(array_sum(Alerts::channels())) === [],
    [$waiting, Alerts::state()],
);

// The target
start();
fail('Old target');
Alerts::save(['webhook_url' => 'https://example.com/new/hook']);
check('a new target does not get the events of the former one', Log::pending(1) === [] && count(Log::pending(2)) === 1);

// Somebody changes the target while the background task sends: after it has looked for events, or during the request
start();
foreach (
    ['after the events were read' => 'query', 'while the alert is refused' => 'pre_http_request'] as $when => $hook
) {
    $chosen = $hook !== 'query';
    Alerts::save(['webhook_url' => 'https://example.com/hook', 'slack_remove' => 1]);
    delete_option(Alerts::STATE);
    fail('Old target');
    answer(500, []);
    $change = static function ($value) use (&$change, &$chosen, $hook) {
        if (!$chosen) {
            $chosen = str_contains($value, 'SELECT logs.id, CASE');
            return $value;
        }
        remove_filter($hook, $change, 1);
        Alerts::save(['webhook_url' => 'https://example.com/new/hook']);
        return $value;
    };
    add_filter($hook, $change, 1);
    Alerts::flush();
    answer(200, ['ok' => true]);
    Alerts::flush();
    $former = alerts('/new/hook');
    fail('New target');
    answer(200, ['ok' => true]);
    Alerts::flush();
    check(
        "a target that changes $when only gets what happens from then on",
        $former === [] && count(alerts('/new/hook')) === 1 && Log::pending(1) === [],
        [$former, Run::$requests, Alerts::state()],
    );
}

// The website sets the channels or the settings in its code, in place of what is stored
foreach (['nothing' => ['webhook_remove' => 1], 'another target' => []] as $what => $input) {
    start();
    Alerts::save($input + ['slack_remove' => 1]);
    $fixed = static fn(): array => ['webhook' => ['url' => Vault::lock('https://example.com/code')]];
    add_filter('pre_option_' . Alerts::OPTION, $fixed);
    fail('Order');
    answer(200, ['ok' => true]);
    Alerts::flush();
    remove_filter('pre_option_' . Alerts::OPTION, $fixed);
    check(
        "an alert goes to the target from the code while $what is stored",
        array_column(Run::$requests, 'url') === ['https://example.com/code'],
        [Run::$requests, Alerts::state()],
    );
}
start();
$fixed = get_option(Settings::OPTION);
delete_option(Settings::OPTION);
$code = static fn(): array => $fixed;
add_filter('pre_option_' . Settings::OPTION, $code);
Alerts::save(['webhook_remove' => 1, 'slack_remove' => 1, 'email_to' => 'admin@example.test']);
fail('Order');
answer(200, ['id' => 'accepted']);
Alerts::flush();
remove_filter('pre_option_' . Settings::OPTION, $code);
check('an alert email is sent with settings from the code', count(Run::$requests) === 1, Alerts::state());

start();
fail('Old target');
Alerts::save(['webhook_url' => 'https://example.com/new/hook']);
Alerts::save(['webhook_token' => 'made-up-token']);
check('a new token keeps the events of the same target', count(Log::pending(2)) === 1);
Alerts::save(['slack_remove' => 1]);
check('a removed channel drops its open events', Log::pending(2) === []);
$errors = Alerts::save(['email_to' => 'admin@example.test', 'email_connection' => 'gone']);
check(
    'a missing connection for alert emails is named and not replaced',
    count($errors) === 1 &&
        Alerts::stored()['email']['connection'] === 'gone' &&
        Alerts::connection_problem() !== '' &&
        Alerts::deliver('test', [], '', 'email') === 'mail_missing',
    [$errors, Alerts::stored()['email']],
);

// Only the address for alert emails
start();
$errors = Alerts::report_to('nobody');
check('a wrong address for alerts is refused', $errors !== [] && !isset(Alerts::channels()['email']), $errors);
$errors = Alerts::report_to('admin@example.test');
check(
    'the address for alerts leaves the other channels as they are',
    $errors === [] &&
        array_keys(array_intersect_key(Alerts::channels(), ['email' => 1, 'webhook' => 1, 'slack' => 1])) !== [] &&
        count(Alerts::channels()) === 3,
    Alerts::channels(),
);
check(
    'without an address nothing is stored',
    Alerts::report_to(' ') !== [] && Alerts::stored()['email']['to'] === 'admin@example.test',
);
$refuse = static fn($query) => str_contains((string) $query, 'SET pending = pending')
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $refuse);
$GLOBALS['wpdb']->suppress_errors(true);
$errors = Alerts::report_to('other@example.test');
$GLOBALS['wpdb']->suppress_errors(false);
remove_filter('query', $refuse);
check(
    'an address the database did not take is reported',
    count($errors) === 1 &&
        str_starts_with($errors[0], 'Nothing was changed') &&
        Alerts::stored()['email']['to'] === 'admin@example.test',
    $errors,
);

foreach (
    [
        'http_401',
        'http_404',
        'http_429',
        'http_503',
        'http_418',
        'http_blocked',
        'http_refused',
        'http_error',
        'mail_authentication',
        'mail_missing',
        'unclear',
        'database_error',
        'telegram_blocked',
    ] as $result
) {
    $labels[$result] = Alerts::result_label($result);
}
check(
    'every result has an explanation of its own',
    !in_array('', $labels, true) && count(array_unique($labels)) === count($labels),
    $labels,
);

finish();
