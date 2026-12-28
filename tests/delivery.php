<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

const ROUTE = '/s-edv-mail/v1/delivery';

/**
 * Sends a request to the address for delivery feedback the way a mail service does, and returns the answer. Fields that are
 * null are left out. WordPress starts its REST API anew each time, as it does for a real request.
 */
function report(string $token, array $fields = [], string $method = 'POST'): \WP_REST_Response
{
    $GLOBALS['wp_rest_server'] = null;
    $request = new \WP_REST_Request($method, ROUTE);
    $request->set_header('Content-Type', 'application/json');
    $request->set_header('Authorization', 'Bearer ' . $token);
    $request->set_body(
        (string) wp_json_encode(
            array_filter(
                $fields + ['message_id' => 'first', 'status' => 'delivered', 'occurred_at' => gmdate('c')],
                static fn($value): bool => $value !== null,
            ),
        ),
    );
    return rest_do_request($request);
}

/**
 * Status and error code of an answer, for example "401 rest_forbidden".
 */
function result(\WP_REST_Response $answer): string
{
    return trim($answer->get_status() . ' ' . ($answer->get_data()['code'] ?? ''));
}

/**
 * Sends an email that the mail service accepts under this message ID, and returns the number of its log entry.
 */
function send(string $id, string $to = 'a@example.test', array $headers = []): int
{
    answer(200, ['id' => $id]);
    wp_mail($to, 'Feedback', 'Text', $headers);
    return (int) last_entry()['id'];
}

global $wpdb;
reset_plugin();
Settings::save_setup(service_setup());
$_SERVER['HTTPS'] = 'on';
wp_set_current_user(0);

// Turned off
check(
    'without an access token the address does not exist',
    result(report('')) === '404 rest_no_route',
    result(report('')),
);
$unnoted = send('early');
$token = Delivery::generate();
report($token, ['message_id' => 'early']);
check(
    'feedback about an email from before it was turned on is not assigned',
    Delivery::state($unnoted) === '',
    Delivery::state($unnoted),
);

// An accepted report
$first = send('first');
$second = send('second');
$answer = report($token, ['message_id' => 'first']);
check(
    'a report with the token is accepted and noted at its email only',
    $answer->get_status() === 202 &&
        $answer->get_data() === null &&
        Delivery::state($first) === 'delivered' &&
        Delivery::state($second) === '',
    [result($answer), Delivery::state($first), Delivery::state($second)],
);
report($token, ['message_id' => ' <second> ', 'status' => 'deferred']);
check(
    'angle brackets around the message ID do not count',
    Delivery::state($second) === 'deferred',
    Delivery::state($second),
);
check(
    'the address shown for the mail service is the one that takes the reports',
    Delivery::endpoint() === rest_url(ltrim(ROUTE, '/')),
    Delivery::endpoint(),
);
$listed = array_keys(rest_do_request(new \WP_REST_Request('GET', '/s-edv-mail/v1'))->get_data()['routes']);
check('the list of the REST API does not name the address', $listed !== [] && !in_array(ROUTE, $listed, true), $listed);

// Refused reports
$third = send('third');
$report = ['message_id' => 'third', 'status' => 'bounced'];
check(
    'refused: a wrong token',
    result(report(strrev($token), $report)) === '401 rest_forbidden',
    result(report(strrev($token), $report)),
);
unset($_SERVER['HTTPS']);
check(
    'refused: the token without encryption',
    result(report($token, $report)) === '401 rest_forbidden',
    result(report($token, $report)),
);
$_SERVER['HTTPS'] = 'on';
check(
    'refused: a request that only reads',
    result(report($token, $report, 'GET')) === '404 rest_no_route',
    result(report($token, $report, 'GET')),
);
$missing = '400 rest_missing_callback_param';
$invalid = '400 rest_invalid_param';
$outside = '400 s_edv_mail_event_time';
foreach (
    [
        'no message ID' => [['message_id' => null], $missing],
        'a message ID that is too short' => [['message_id' => 'ab'], $invalid],
        'a message ID that is too long' => [['message_id' => str_repeat('a', 256)], $invalid],
        'no state' => [['status' => null], $missing],
        'an unknown state' => [['status' => 'opened'], $invalid],
        'no time' => [['occurred_at' => null], $missing],
        'a time that is none' => [['occurred_at' => 'yesterday'], $invalid],
        'a time in the future' => [['occurred_at' => gmdate('c', time() + HOUR_IN_SECONDS)], $outside],
        'a time before the storage time' => [
            ['occurred_at' => gmdate('c', time() - (Settings::retention() + 1) * DAY_IN_SECONDS)],
            $outside,
        ],
        'a recipient that is no address' => [['recipient' => 'nobody'], $invalid],
        'a reason that is too long' => [['reason' => str_repeat('a', 1001)], $invalid],
    ] as $what => [$change, $expected]
) {
    $found = result(report($token, $change + $report));
    check("refused: $what", $found === $expected, $found);
}
check('a refused report changes nothing', Delivery::state($third) === '', Delivery::state($third));

// Reports that belong to no email
$answers = [
    result(report($token, ['message_id' => 'unknown'] + $report)),
    result(report($token, ['recipient' => 'other@example.test'] + $report)),
];
check(
    'an unknown message ID and a foreign recipient get the usual answer and change nothing',
    $answers === ['202', '202'] && Delivery::state($third) === '',
    [$answers, Delivery::state($third)],
);

// Several reports about one email, which was sent an hour ago
foreach (
    [
        'a delivery after a delay' => [['deferred', 20], ['delivered', 10], 'delivered'],
        'a delay that is reported after the delivery' => [['delivered', 20], ['deferred', 10], 'delivered'],
        'an old delay that is reported after a delivery' => [['delivered', 10], ['deferred', 20], 'delivered'],
        'an old delivery that is reported after a later delay' => [['deferred', 10], ['delivered', 20], 'deferred'],
        'a bounce after the delivery' => [['delivered', 20], ['bounced', 10], 'bounced'],
        'a delivery after a bounce' => [['bounced', 20], ['delivered', 10], 'bounced'],
        'a report from before the email was sent' => [['deferred', 80], ['delivered', 70], ''],
    ] as $what => [$one, $two, $state]
) {
    $id = send(md5($what));
    $wpdb->update(Delivery::table(), ['created_at' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)], ['id' => $id]);
    foreach ([$one, $two] as [$status, $minutes]) {
        report($token, [
            'message_id' => md5($what),
            'status' => $status,
            'occurred_at' => gmdate('c', time() - $minutes * MINUTE_IN_SECONDS),
        ]);
    }
    check("$what: " . ($state !== '' ? $state : 'no feedback'), Delivery::state($id) === $state, Delivery::state($id));
}

// One of two recipients does not exist
$both = send('both', 'a@example.test', ['Cc: gone@example.test']);
report($token, [
    'message_id' => 'both',
    'status' => 'bounced',
    'recipient' => 'Gone@example.test',
    'reason' => '550 5.1.1 No such user',
]);
check(
    'a bounce blocks the recipient it names',
    Delivery::state($both) === 'bounced' &&
        Blocked::among(['a@example.test', 'gone@example.test']) === ['gone@example.test'],
    [Delivery::state($both), Blocked::rows(1)],
);

// The copy address from the settings
Settings::update(['bcc' => 'Archive@example.test']);
foreach (
    [
        'only the copy is undeliverable' => [['a@' => 'delivered', 'archive@' => 'bounced'], 'delivered'],
        'only the copy is delivered at once' => [['archive@' => 'delivered', 'a@' => 'deferred'], 'deferred'],
        'only the recipient is undeliverable' => [['archive@' => 'delivered', 'a@' => 'bounced'], 'bounced'],
        'nothing is known about the recipient' => [['archive@' => 'delivered'], ''],
    ] as $what => [$reports, $state]
) {
    $id = send(md5($what));
    foreach ($reports as $name => $status) {
        report($token, [
            'message_id' => md5($what),
            'status' => $status,
            'recipient' => $name . 'example.test',
            'reason' => '552 5.2.2 Mailbox full',
        ]);
    }
    check("the copy address does not decide: $what", Delivery::state($id) === $state, Delivery::state($id));
}
foreach (['other@example.test', ''] as $later) {
    Settings::update(['bcc' => 'archive@example.test']);
    $id = send(md5("then $later"));
    Settings::update(['bcc' => $later]);
    report($token, [
        'message_id' => md5("then $later"),
        'status' => 'delivered',
        'recipient' => 'archive@example.test',
    ]);
    check(
        'nor does the copy address of that time, when it is now ' . ($later ?: 'off'),
        Delivery::state($id) === '',
        Delivery::state($id),
    );
}
Settings::update(['bcc' => 'Archive@example.test']);
$main = send('main', 'archive@example.test', ['Cc: a@example.test']);
report($token, ['message_id' => 'main', 'status' => 'bounced', 'recipient' => 'archive@example.test']);
check(
    'an email that is written to this address itself can be undeliverable',
    Delivery::state($main) === 'bounced',
    Delivery::state($main),
);
$copied = send('copied');
report($token, [
    'message_id' => 'copied',
    'status' => 'bounced',
    'recipient' => 'archive@example.test',
    'reason' => '550 5.1.1 No such user',
]);
check(
    'a copy address that does not exist is still blocked',
    Delivery::state($copied) === '' && Blocked::among(['archive@example.test']) === ['archive@example.test'],
    [Delivery::state($copied), Blocked::rows(1)],
);

Delivery::revoke();
check(
    'after the token was withdrawn the address is gone',
    result(report($token)) === '404 rest_no_route',
    result(report($token)),
);

unset($_SERVER['HTTPS']);
finish();
