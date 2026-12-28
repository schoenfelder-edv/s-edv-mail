<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Mailer;
use SchoenfelderEDV\Mail\Providers;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

Connections::load_mailer();

/**
 * Hands an email with this text to a mail service and returns its result. The sign-in details is made up.
 */
function hand_over(
    string $service,
    string $body = 'Text',
    string $type = 'text/plain',
    array $headers = [],
    string $charset = 'UTF-8',
    string $domain = 'mg.example.org',
): array {
    $mailer = new Mailer(true);
    $mailer->From = 'sender@' . $domain;
    $mailer->Subject = 'Test';
    $mailer->CharSet = $charset;
    $mailer->ContentType = $type;
    $mailer->Body = $body;
    $mailer->addAddress('reader@example.test');
    foreach ($headers as $name => $value) {
        $mailer->addCustomHeader($name, $value);
    }
    $api = [
        'provider' => $service,
        'key' => 'made-up-key-4711',
        'secret' => 'made-up-secret-4711',
        'region' => '',
        'domain' => $domain,
    ];
    return Providers::send($api, $mailer, 'Subject: Test', $body);
}

/**
 * The text of the last request to a mail service.
 */
function last_request(): string
{
    return Run::$requests[array_key_last(Run::$requests)]['body'];
}

/**
 * The email in the last request to a mail service that takes it as JSON.
 */
function handed_over(): array
{
    return (array) json_decode(last_request(), true);
}

$services = array_keys(Providers::all());

// An invitation to a calendar
$invitation = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nEND:VCALENDAR";
$invite = static function (object $mailer) use ($invitation): void {
    $mailer->AltBody = 'Appointment';
    $mailer->Ical = $invitation;
};
foreach ($services as $service) {
    reset_plugin();
    Settings::save_setup(
        ['mailer' => $service, 'api_secret' => 'made-up-secret-4711', 'api_domain' => 'mg.example.org'] +
            service_setup(),
    );
    $found = [];
    foreach ([true, false] as $with) {
        answer(202, []);
        if ($with) {
            add_action('phpmailer_init', $invite);
        }
        wp_mail('reader@example.test', 'Appointment', '<p>Appointment</p>', ['Content-Type: text/html']);
        remove_action('phpmailer_init', $invite);
        $found[] =
            str_contains(last_request(), base64_encode($invitation)) || str_contains(last_request(), $invitation);
    }
    check("$service gets an invitation with its email and not with the next one", $found === [true, false], [
        $found,
        last_request(),
    ]);
}

foreach ($services as $service) {
    reset_plugin();
    Settings::save_setup(
        ['mailer' => $service, 'api_secret' => 'made-up-secret-4711', 'api_domain' => 'mg.example.org'] +
            service_setup(),
    );
    answer(202, []);
    wp_mail('reader@example.test', 'Appointment', $invitation, [
        'Content-Type: text/calendar; method=REQUEST; charset=UTF-8',
    ]);
    check(
        "$service gets a calendar as such and not as the text to read",
        $service === 'mailgun'
            ? str_contains(last_request(), 'Content-Type: text/calendar') &&
                str_contains(last_request(), 'BEGIN:VCALENDAR')
            : str_contains(last_request(), 'invite.ics') &&
                str_contains(last_request(), base64_encode($invitation)) &&
                !str_contains(last_request(), 'BEGIN:VCALENDAR'),
        last_request(),
    );
}

foreach ([null, false] as $none) {
    $clear = static function (object $mailer) use ($none): void {
        $mailer->AltBody = 'Appointment';
        $mailer->Ical = $none;
    };
    reset_plugin();
    Settings::save_setup(service_setup());
    answer(202, []);
    add_action('phpmailer_init', $clear);
    wp_mail('reader@example.test', 'Appointment', '<p>Appointment</p>', ['Content-Type: text/html']);
    remove_action('phpmailer_init', $clear);
    check(
        'without an invitation no empty file goes along: ' . var_export($none, true),
        Run::$requests !== [] && !str_contains(last_request(), 'invite.ics'),
        last_request(),
    );
}

// A success status alone proves nothing
foreach ($services as $service) {
    foreach (['', '<html>Sign in to the network</html>', '{}'] as $text) {
        // Only SendGrid answers without content, and always with the status 202.
        answer($service === 'sendgrid' ? 202 : 200, []);
        Run::$answer['body'] = $text;
        $result = hand_over($service);
        $accepted = $service === 'sendgrid' && !str_contains($text, 'html');
        check(
            "$service, answer '$text': " . ($accepted ? 'accepted' : 'unclear'),
            $result['ok'] === $accepted && ($result['uncertain'] ?? false) === !$accepted,
            $result,
        );
    }
}
foreach (
    [
        'brevo' => ['error' => 'Refused'],
        'mailgun' => ['message' => 'Hello'],
        'sendgrid' => ['error' => 'Refused'],
        'postmark' => ['message' => 'Hello'],
        'mailjet' => ['message' => 'Hello'],
        'smtp2go' => ['data' => ['succeeded' => 0, 'failed' => 0]],
        'resend' => ['error' => 'Refused'],
    ] as $service => $body
) {
    answer(200, $body);
    $result = hand_over($service);
    check("$service: an answer of another kind is unclear", !$result['ok'] && $result['uncertain'], $result);
    answer(200, ['note' => 'Session inactive, invalid recipient']);
    $result = hand_over($service);
    check(
        "$service: its words are no reason",
        ($result['failure'] ?? '') !== 'recipient' && $result['uncertain'],
        $result,
    );
}
$unusual = [
    ['sendgrid', 204, ''],
    ['sendgrid', 200, '{}'],
    ['resend', 200, '{"id":true,"error":"refused"}'],
    ['resend', 200, '{"id":"1","error":"refused"}'],
    ['brevo', 201, '{"messageId":true}'],
    ['mailgun', 200, '{"id":1}'],
    ['postmark', 200, '{"ErrorCode":0}'],
    ['smtp2go', 200, '{"data":{"succeeded":true,"failed":0}}'],
    ['mailjet', 200, '{"Messages":[{"Status":["success"]}]}'],
];
foreach ($unusual as [$service, $status, $text]) {
    answer($status, []);
    Run::$answer['body'] = $text;
    $result = hand_over($service);
    check(
        "$service: status $status with '$text' is unclear, and the text says so",
        !$result['ok'] && $result['uncertain'] && str_starts_with($result['message'], 'It is unclear whether'),
        $result,
    );
}
foreach (
    [
        'postmark' => ['ErrorCode' => 406, 'Message' => 'Inactive recipient'],
        'mailjet' => ['Messages' => [['Status' => 'error']]],
        'smtp2go' => ['data' => ['succeeded' => 0, 'failed' => 1]],
    ] as $service => $body
) {
    answer(200, $body);
    $result = hand_over($service);
    check("$service: a refusal with a success status is clear", !$result['ok'] && !$result['uncertain'], $result);
}
foreach (
    [
        'brevo' => ['messageId' => '1'],
        'mailgun' => ['id' => '1'],
        'postmark' => ['ErrorCode' => 0, 'MessageID' => '1'],
        'smtp2go' => ['data' => ['succeeded' => 1, 'failed' => 0, 'email_id' => '1']],
        'resend' => ['id' => '1'],
    ] as $service => $body
) {
    answer(200, $body);
    $result = hand_over($service);
    check("$service: its own answer is accepted", $result['ok'] && $result['id'] === '1', $result);
}

answer(200, [
    'Messages' => [['Status' => 'success', 'To' => [['MessageUUID' => '1'], ['MessageUUID' => '2']]]],
]);
$result = hand_over('mailjet');
$sent = json_decode(Run::$requests[0]['body'], true)['Messages'][0]['CustomID'];
check(
    'mailjet: the email is known by one number for all recipients',
    $result['ok'] && wp_is_uuid($sent) && $result['id'] === $sent,
    [$result, $sent],
);

// The name of the domain says nothing about the reason
foreach (['mg.microcredits.org', 'mg.example.org'] as $domain) {
    answer(403, ['message' => "Domain $domain is not allowed to send"]);
    $result = hand_over('mailgun', 'Text', 'text/plain', [], 'UTF-8', $domain);
    check(
        "a refused sender domain is named as such: $domain",
        $result['failure'] === 'sender' && str_contains($result['message'], $domain),
        $result,
    );
}

// An answer names more than the reason
answer(400, [
    'Messages' => [
        [
            'Status' => 'error',
            'CustomID' => 'internal-1',
            'Errors' => [
                [
                    'ErrorIdentifier' => 'internal-2',
                    'ErrorCode' => 'mj-0013',
                    'StatusCode' => 400,
                    'ErrorMessage' => '<b>Invalid</b> address',
                    'ErrorRelatedTo' => ['To[0].Email'],
                ],
            ],
        ],
    ],
]);
$result = hand_over('mailjet');
check(
    'only the reason of a refusal is kept, without its tags',
    $result['message'] === 'Mailjet did not accept the email: mj-0013 Invalid address To[0].Email',
    $result,
);

// An email another plugin has already put together from several parts
$text = "--b\nContent-Type: text/plain; charset=utf-8\n\nHello\n\nWorld\n";
$html = "--b\nContent-Type: text/html\n\n<p>Hello</p>\n";
$end = "--b--\n";
$mixed = 'multipart/mixed; boundary="b"';
// Without the function of PHP that converts texts, umlauts of another character set cannot be read, but the email still goes out.
$umlauts = function_exists('mb_convert_encoding') ? 'Grüße' : "Gr\u{fffd}\u{fffd}e";
answer(200, ['id' => '1']);
foreach (
    [
        'text and HTML' => [$text . $html . $end, "Hello\n\nWorld", '<p>Hello</p>'],
        'an inner structure' => [
            "--b\nContent-Type: multipart/alternative; boundary=\"inner\"\n\n" .
            str_replace('--b', '--inner', $text . $html . $end) .
            $end,
            "Hello\n\nWorld",
            '<p>Hello</p>',
        ],
        'a part without headers' => [
            "--b\n\nFirst paragraph\n\nSecond paragraph\n" . $end,
            "First paragraph\n\nSecond paragraph",
            '',
        ],
        'a part with one line' => ["--b\n\nHello\n" . $end, 'Hello', ''],
        'line ends of Windows' => [str_replace("\n", "\r\n", $text . $html . $end), "Hello\n\nWorld", '<p>Hello</p>'],
        'another character set' => [
            "--b\nContent-Type: text/plain; charset=iso-8859-1\n\nGr\xfc\xdfe\n" . $end,
            $umlauts,
            '',
        ],
        'an unknown character set' => [
            "--b\nContent-Type: text/plain; charset=nonsense\n\nGr\xfc\xdfe\n" . $end,
            $umlauts,
            '',
        ],
    ] as $what => [$body, $plain, $rich]
) {
    $result = hand_over('resend', $body, $mixed);
    check(
        "taken over: $what",
        $result['ok'] && (handed_over()['text'] ?? '') === $plain && (handed_over()['html'] ?? '') === $rich,
        handed_over(),
    );
}
$file = "--b\nContent-Type: %s\nContent-Disposition: attachment; filename=\"file\"\n\nContent of the file\n";
foreach (
    [
        'a file' => $text . sprintf($file, 'application/pdf') . $end,
        'a text file next to a text' => $text . sprintf($file, 'text/plain') . $end,
        'a text file next to HTML' => $html . sprintf($file, 'text/plain') . $end,
        'a second text' => $text . $text . $end,
        'a second text further inside' =>
            $text .
            "--b\nContent-Type: multipart/alternative; boundary=\"inner\"\n\n" .
            str_replace('--b', '--inner', $text . $end) .
            $end,
        'a file further inside' =>
            "--b\nContent-Type: multipart/mixed; boundary=\"inner\"\n\n" .
            str_replace('--b', '--inner', $text . sprintf($file, 'application/pdf') . $end) .
            $end,
        'an inner structure without a boundary' => "--b\nContent-Type: multipart/alternative\n\nHello\n" . $end,
    ] as $what => $body
) {
    Run::$requests = [];
    $result = hand_over('resend', $body, $mixed);
    check(
        "refused before the handover: $what",
        !$result['ok'] && !$result['uncertain'] && $result['reason'] === 'structure' && Run::$requests === [],
        [$result, Run::$requests],
    );
}
$result = hand_over('mailgun', $text . sprintf($file, 'application/pdf') . $end, $mixed);
check(
    'Mailgun gets the finished email with its file',
    $result['ok'] && str_contains(last_request(), 'Content of the file'),
    $result,
);
$result = hand_over('resend', "Gr\xfc\xdfe", 'text/plain', [], 'iso-8859-1');
check(
    'an ordinary email in another character set goes out in UTF-8',
    $result['ok'] && handed_over()['text'] === $umlauts,
    $result,
);

// Several recipients and the region of the account
$mailer = new Mailer(true);
$mailer->From = 'sender@example.test';
$mailer->Body = 'Text';
$mailer->addAddress('one@example.test', 'One');
$mailer->addAddress('two@example.test', 'Two, Second');
$mailer->addCC('three@example.test');
$mailer->addReplyTo('answers@example.test', 'Answers');
$both = ['One <one@example.test>', '"Two, Second" <two@example.test>'];
foreach (['postmark' => implode(', ', $both), 'smtp2go' => $both] as $service => $expected) {
    Providers::send(
        ['provider' => $service, 'key' => 'made-up-key-4711', 'secret' => '', 'region' => '', 'domain' => ''],
        $mailer,
        '',
        '',
    );
    $sent = array_change_key_case(handed_over());
    check(
        "$service gets every recipient with its name",
        $sent['to'] === $expected &&
            (array) $sent['cc'] === ['three@example.test'] &&
            str_contains(last_request(), 'Answers <answers@example.test>'),
        $sent,
    );
}
foreach (
    [
        'mailgun' => ['api.mailgun.net', 'api.eu.mailgun.net'],
        'sendgrid' => ['api.sendgrid.com', 'api.eu.sendgrid.com'],
        'smtp2go' => ['api.smtp2go.com', 'eu-api.smtp2go.com'],
    ] as $service => $expected
) {
    $hosts = [];
    foreach (['', 'eu'] as $region) {
        Providers::send(
            [
                'provider' => $service,
                'key' => 'made-up-key-4711',
                'secret' => '',
                'region' => $region,
                'domain' => 'mg.example.org',
            ],
            $mailer,
            'Subject: Test',
            'Text',
        );
        $hosts[] = wp_parse_url(Run::$requests[array_key_last(Run::$requests)]['url'], PHP_URL_HOST);
    }
    check("$service: an account in Europe uses the server there", $hosts === $expected, $hosts);
}

// The headers of a conversation
$headers = ['In-Reply-To' => '<1@example.test>', 'References' => '<0@example.test> <1@example.test>'];
foreach (
    ['brevo' => 0, 'sendgrid' => 2, 'postmark' => 1, 'mailjet' => 2, 'smtp2go' => 2, 'resend' => 2] as $service => $count
) {
    hand_over($service, 'Text', 'text/plain', $headers + ['X-Ticket' => '7']);
    $body = last_request();
    check(
        "$service gets $count headers of the conversation",
        str_contains($body, '<0@example.test> <1@example.test>') === $count > 0 &&
            str_contains($body, 'In-Reply-To') === ($count === 2) &&
            str_contains($body, 'X-Ticket'),
        $body,
    );
}

finish();
