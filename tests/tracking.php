<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use SchoenfelderEDV\Mail\Tests\Site;

/**
 * Notes the headers of an answer, because PHP can send none on the command line. The answer with the pixel ends here, so
 * that the test goes on.
 */
function header(string $line): void
{
    Site::$headers[] = $line;
    if ($line === 'Content-Type: image/gif' && !Site::$complete) {
        throw new \RuntimeException('image');
    }
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Tracking;

require __DIR__ . '/bootstrap.php';

const READER = 'reader@example.test';
const OPT_IN = Tracking::HEADER . ': yes';

/**
 * The address of the website, what another plugin says about the consent of the reader, and the headers of the last answer.
 * With $complete the pixel is delivered to its end.
 */
final class Site
{
    public static string $home = 'https://example.test';
    public static $consent = true;
    public static array $headers = [];
    public static bool $complete = false;
}

add_filter('pre_option_home', static fn(): string => Site::$home);
add_filter(
    's_edv_mail_tracking_consent',
    static fn($given, string $email) => $email === READER ? Site::$consent : $given,
    10,
    2,
);
add_filter(
    's_edv_mail_tracking_link_allowed',
    static fn($allowed, string $target): bool => !str_contains($target, 'private'),
    10,
    2,
);
add_filter(
    'status_header',
    static function ($header, $status): void {
        throw new \RuntimeException((string) $status);
    },
    10,
    2,
);
add_filter(
    'wp_redirect',
    static function ($target, $status): void {
        throw new \RuntimeException("$status $target");
    },
    10,
    2,
);

/**
 * Starts over with measuring turned on and a reader who agreed to it.
 */
function start(): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::update(['tracking' => true]);
    Site::$consent = true;
}

/**
 * Sends an HTML email and returns the HTML the mail service got.
 */
function send(string $html, array $headers = [OPT_IN, 'Content-Type: text/html'], string $to = READER): string
{
    answer(200, ['id' => 'accepted']);
    wp_mail($to, 'News', $html, $headers);
    return (string) (json_decode(Run::$requests[0]['body'], true)['html'] ?? '');
}

/**
 * An HTML email with a link to each of these addresses.
 */
function links(string ...$targets): string
{
    return implode(
        ' ',
        array_map(
            static fn(string $target): string => '<a href="' . htmlspecialchars($target) . '">Read</a>',
            $targets,
        ),
    );
}

/**
 * The addresses a mail program finds in an email, first those of the links, then the one of the pixel.
 */
function addresses(string $html): array
{
    preg_match_all('/ (?:href|src)="([^"]*)"/', $html, $found);
    return array_map(static fn(string $address): string => html_entity_decode($address, ENT_QUOTES), $found[1]);
}

/**
 * Opens an address like a browser. Returns the status and the target of a redirect, "image" for the pixel, or nothing if the
 * plugin leaves the request to WordPress.
 */
function visit(string $address, string $method = 'GET'): string
{
    parse_str((string) wp_parse_url($address, PHP_URL_QUERY), $query);
    $_GET = wp_slash($query);
    $_SERVER['REQUEST_METHOD'] = $method;
    Site::$headers = [];
    try {
        Tracking::endpoint();
    } catch (\RuntimeException $ended) {
        return $ended->getMessage();
    } finally {
        $_GET = [];
    }
    return '';
}

/**
 * What is noted about the latest measured email, or an empty array if none was measured.
 */
function signals(): array
{
    global $wpdb;
    return array_map(
        'intval',
        (array) $wpdb->get_row(
            $wpdb->prepare('SELECT opened, clicked FROM %i ORDER BY id DESC LIMIT 1', Tracking::table()),
            ARRAY_A,
        ),
    );
}

global $wpdb;

// An email of a reader who agreed
start();
[$link, $pixel] = addresses(send('<p>Hello</p>' . links('https://example.test/offer'))) + ['', ''];
parse_str((string) wp_parse_url($pixel, PHP_URL_QUERY), $query);
$token = (string) current($query);
check(
    'the link and the pixel of a measured email lead to this website',
    str_starts_with($link, 'https://example.test/?') &&
        str_starts_with($pixel, 'https://example.test/?') &&
        str_contains($link, $token) &&
        strlen($token) === 64,
    [$link, $pixel],
);
check(
    'the reader does not get the mark of the sending plugin',
    !str_contains(Run::$requests[0]['body'], Tracking::HEADER),
    Run::$requests,
);
$stored = (array) $wpdb->get_row($wpdb->prepare('SELECT * FROM %i', Tracking::table()), ARRAY_A);
check(
    'the database knows only a hash of the address in the email',
    ($stored['token'] ?? '') === hash('sha256', $token) &&
        $stored['recipient'] === READER &&
        (int) $stored['id'] === (int) last_entry()['id'],
    $stored,
);
check('nothing is noted before the email is opened', signals() === ['opened' => 0, 'clicked' => 0], signals());
check(
    'the pixel notes that the email was opened',
    visit($pixel) === 'image' && signals() === ['opened' => 1, 'clicked' => 0],
    signals(),
);
visit($pixel);
check('opening it again changes nothing', signals() === ['opened' => 1, 'clicked' => 0], signals());
$answer = visit($link);
check(
    'the link leads to its target, notes the click and does not pass the address on',
    $answer === '302 https://example.test/offer' &&
        signals() === ['opened' => 1, 'clicked' => 1] &&
        in_array('Referrer-Policy: no-referrer', Site::$headers, true),
    [$answer, signals(), Site::$headers],
);

// Addresses nobody got from this website
start();
[$link, $pixel] = addresses(send(links('https://example.test/offer'))) + ['', ''];
[$other] = addresses(send(links('https://example.test/other'))) + [''];
$signature = '/(?<=signature=)[a-f0-9]+/';
preg_match($signature, $other, $foreign);
foreach (
    [
        'another target on this website' => str_replace('offer', 'other', $link),
        'a target on another website' => str_replace('example.test%2Foffer', 'example.org%2Foffer', $link),
        'no signature' => (string) preg_replace('/&signature=[a-f0-9]+/', '', $link),
        'the signature of another email' => (string) preg_replace(
            $signature,
            $foreign[0] ?? '',
            str_replace('offer', 'other', $link),
        ),
        'a token that is too short' => substr($pixel, 0, -1),
        'a list instead of a token' => str_replace('=', '[]=', $pixel),
    ] as $what => $address
) {
    check("refused: $what", visit($address) === '404', [$address, visit($address)]);
}
check('refused: a request that sends data', visit($link, 'POST') === '404' && visit($pixel, 'POST') === '404');
check(
    'refused requests note nothing',
    array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT opened + clicked FROM %i', Tracking::table()))) === [
        0,
        0,
    ],
);
check(
    'an unknown token gets the pixel and notes nothing',
    visit((string) preg_replace('/[a-f0-9]{64}/', str_repeat('0', 64), $pixel)) === 'image' &&
        signals() === ['opened' => 0, 'clicked' => 0],
    signals(),
);
check(
    'every other request is left to WordPress',
    visit('https://example.test/?s=offer') === '' && Site::$headers === [],
);

// Links that are measured, and those that stay as they are
$measured = [
    'https://example.test',
    'https://example.test/',
    'https://example.test:443/offer',
    'https://example.test/a%20b/%C3%BC',
    'https://example.test/a+b/(c),d;e=f&g!*~@:1',
    'https://example.test/' . str_repeat('a', 1479),
];
start();
foreach (addresses(send(links(...$measured))) as $number => $address) {
    if (isset($measured[$number])) {
        check(
            'a measured link leads to exactly the same address: ' . substr($measured[$number], 0, 60),
            $address !== $measured[$number] && visit($address) === '302 ' . $measured[$number],
            [$address, visit($address)],
        );
    }
}
[$link] = addresses(send(links('https://example.test/über-uns'))) + [''];
check(
    'a letter outside ASCII arrives encoded, as a browser would ask for it',
    visit($link) === '302 https://example.test/%C3%BCber-uns',
    visit($link),
);
$kept = [
    'one the other plugin has not cleared' => 'https://example.test/private',
    'another website' => 'https://example.org/offer',
    'a part of the website under another name' => 'https://shop.example.test/offer',
    'no encryption' => 'http://example.test/offer',
    'another port' => 'https://example.test:8443/offer',
    'a query' => 'https://example.test/offer?customer=1',
    'a mark within the page' => 'https://example.test/offer#price',
    'a user name' => 'https://user@example.test/offer',
    'a user name and a password' => 'https://user:word@example.test/offer',
    'capital letters in the domain' => 'https://Example.test/offer',
    'a space' => 'https://example.test/the offer',
    'a backslash' => 'https://example.test/\\example.org',
    'a character WordPress removes from a redirect' => 'https://example.test/offer|1',
    'an encoded line break' => 'https://example.test/offer%0A1',
    'a quotation mark' => "https://example.test/today's",
    'more than 1500 characters' => 'https://example.test/' . str_repeat('a', 1480),
    'no website at all' => 'mailto:office@example.test',
    'no domain' => '/offer',
    'no scheme' => '//example.test/offer',
];
$found = addresses(send(links(...array_values($kept))));
foreach (array_keys($kept) as $number => $what) {
    check("a link stays as it is: $what", ($found[$number] ?? '') === $kept[$what], $found[$number] ?? '');
}

// A website on a port of its own
Site::$home = 'https://example.test:8443';
[$link] = addresses(send(links('https://example.test:8443/offer'))) + [''];
check(
    'a website on another port measures the links to this port',
    visit($link) === '302 https://example.test:8443/offer',
    $link,
);
Site::$home = 'https://example.test';

// Emails that are not measured
$html = links('https://example.test/offer');
foreach (
    [
        'measuring is off' => ['off' => true],
        'the sending plugin did not ask for it' => ['headers' => ['Content-Type: text/html']],
        'the sending plugin says no' => ['headers' => [Tracking::HEADER . ': no', 'Content-Type: text/html']],
        'the reader did not agree' => ['consent' => false],
        'the consent is only something like a yes' => ['consent' => 1],
        'nobody asked this recipient' => ['to' => 'other@example.test'],
        'the email has two recipients' => ['headers' => [OPT_IN, 'Content-Type: text/html', 'Cc: other@example.test']],
        'the email is plain text' => ['headers' => [OPT_IN]],
        'the email contains a sign-in link' => [
            'html' => $html . ' https://example.test/wp-login.php?action=rp&amp;key=abc&amp;login=a',
        ],
        'the website has no encryption' => ['home' => 'http://example.test'],
    ] as $why => $case
) {
    start();
    Settings::update(['tracking' => !isset($case['off'])]);
    Site::$consent = $case['consent'] ?? true;
    Site::$home = $case['home'] ?? 'https://example.test';
    send($case['html'] ?? $html, $case['headers'] ?? [OPT_IN, 'Content-Type: text/html'], $case['to'] ?? READER);
    $body = Run::$requests[0]['body'] ?? '';
    check(
        "not measured: $why",
        last_entry()['failure'] === '' &&
            signals() === [] &&
            str_contains($body, 'offer') &&
            !str_contains($body, 's_edv_mail_event') &&
            !str_contains($body, Tracking::HEADER),
        [signals(), $body],
    );
}
Site::$home = 'https://example.test';

// What changes after the email was sent
foreach (
    [
        'the reader withdrew the consent' => static fn() => (Site::$consent = false),
        'measuring was turned off' => static fn() => Settings::update(['tracking' => false]),
        'the storage time is over' => static fn() => $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET created_at = %s',
                Tracking::table(),
                gmdate('Y-m-d H:i:s', time() - (Settings::retention() + 1) * DAY_IN_SECONDS),
            ),
        ),
    ] as $when => $change
) {
    start();
    [$link, $pixel] = addresses(send($html)) + ['', ''];
    $change();
    check(
        "the link still works but nothing is noted when $when",
        visit($link) === '302 https://example.test/offer' &&
            visit($pixel) === 'image' &&
            signals() === ['opened' => 0, 'clicked' => 0],
        signals(),
    );
}
start();
send($html);
do_action('s_edv_mail_tracking_withdrawn', 'Reader@example.test');
check('a withdrawn consent deletes what was noted', signals() === [], signals());

// The pixel itself. The plugin ends the request with it, so the last checks run at the end of PHP.
start();
[, $pixel] = addresses(send($html)) + ['', ''];
add_action(
    'shutdown',
    static function (): void {
        $image = (string) ob_get_clean();
        $size = getimagesizefromstring($image) ?: [];
        check(
            'the pixel is a picture of one by one points',
            array_slice($size, 0, 3) === [1, 1, IMAGETYPE_GIF] &&
                in_array('Content-Type: image/gif', Site::$headers, true),
            [base64_encode($image), Site::$headers],
        );
        finish();
    },
    0,
);
Site::$complete = true;
ob_start();
visit($pixel);
