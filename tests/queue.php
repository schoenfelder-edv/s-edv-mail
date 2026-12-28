<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Payload;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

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
    return array_map(
        static fn(array $request): string => (string) (json_decode($request['body'], true)['subject'] ?? ''),
        Run::$requests,
    );
}

/**
 * Moves the waiting emails back in time. Each one may wait for $longest seconds.
 */
function age(int $seconds, int $longest = 3 * DAY_IN_SECONDS): void
{
    global $wpdb;
    $then = gmdate('Y-m-d H:i:s', time() - $seconds);
    $wpdb->query(
        $wpdb->prepare(
            "UPDATE %i SET created_at = %s, expires_at = %s, next_try = NULL WHERE state = 'queued'",
            Queue::table(),
            $then,
            gmdate('Y-m-d H:i:s', time() - $seconds + $longest),
        ),
    );
}

global $wpdb;

start([]);
check(
    'without queue and limit an email is sent at once',
    wp_mail('a@example.test', 'At once', 'Text') && delivered() === ['At once'] && Queue::counts() === [],
    delivered(),
);

start(['queue' => 1]);
check(
    'with the queue an email waits',
    wp_mail('a@example.test', 'Waiting', 'Private text') && delivered() === [] && Queue::counts() === ['queued' => 1],
    Queue::counts(),
);
$payload = (string) $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i', Queue::table()));
check(
    'a waiting email is stored encrypted',
    $payload !== '' && !str_contains($payload, 'Private text') && !str_contains($payload, 'a@example.test'),
);
Queue::run();
check('the maintenance task sends it once', delivered() === ['Waiting'] && Queue::counts() === ['sent' => 1], [
    delivered(),
    Queue::counts(),
]);
Queue::run();
check('a second run sends nothing again', delivered() === ['Waiting']);
check(
    'the content is deleted after sending',
    (int) $wpdb->get_var($wpdb->prepare('SELECT LENGTH(payload) FROM %i', Queue::table())) === 0,
);

start(['rate' => 2]);
foreach (['One', 'Two', 'Three'] as $subject) {
    wp_mail('a@example.test', $subject, 'Text');
}
check('past the send limit an email waits', delivered() === ['One', 'Two'] && Queue::counts() === ['queued' => 1], [
    delivered(),
    Queue::counts(),
]);
Queue::run();
check('the maintenance task keeps to the limit', delivered() === ['One', 'Two'] && Queue::counts() === ['queued' => 1]);
check(
    'a password email does not wait',
    retrieve_password(get_userdata(1)->user_login) === true &&
        count(delivered()) === 3 &&
        Queue::counts() === ['queued' => 1],
    [delivered(), Queue::counts()],
);
$wpdb->query($wpdb->prepare('DELETE FROM %i', Queue::rate_table()));
Queue::run();
check(
    'in the next period the waiting email goes out',
    array_slice(delivered(), -1) === ['Three'] && Queue::counts() === ['sent' => 1],
    [delivered(), Queue::counts()],
);

start(['queue' => 1]);
wp_mail('a@example.test', 'Later', 'Text');
no_answer();
Queue::run();
check(
    'an email waits again when the service cannot be reached',
    Queue::postponed() === 1 && Queue::counts() === ['queued' => 1] && last_entry() === [],
    [Queue::counts(), last_entry()],
);
answer(200, ['id' => 'accepted']);
Queue::run();
check('it is not tried again before the pause is over', delivered() === []);
age(60);
Queue::run();
check('after the pause it goes out', delivered() === ['Later'] && Queue::counts() === ['sent' => 1], [
    delivered(),
    Queue::counts(),
]);

start(['queue' => 1]);
wp_mail('a@example.test', 'Refused', 'Text');
answer(401, ['message' => 'API key is invalid']);
Queue::run();
check(
    'a refused email is not repeated',
    Queue::counts() === ['failed' => 1] && last_entry()['failure'] === 'authentication',
    [Queue::counts(), last_entry()],
);

start(['queue' => 1]);
foreach (['First', 'Second', 'Third'] as $subject) {
    wp_mail('a@example.test', $subject, 'Text');
}
answer(401, ['message' => 'API key is invalid']);
Queue::run();
check(
    'a refused sign-in is tried once in a run and costs only one email',
    delivered() === ['First'] && Queue::counts() === ['failed' => 1, 'queued' => 2] && Queue::postponed() === 2,
    [delivered(), Queue::counts()],
);
answer(200, ['id' => 'accepted']);
Settings::save_setup(['api_key' => 'another-key-4712'] + service_setup());
Queue::run();
check(
    'with a new key the others go out',
    delivered() === ['Second', 'Third'] && Queue::counts() === ['failed' => 1, 'sent' => 2],
    [delivered(), Queue::counts()],
);

// The mail service answers, but not with a success
$left = static fn(): int => strtotime(
    (string) $wpdb->get_var($wpdb->prepare('SELECT next_try FROM %i', Queue::table())) . ' UTC',
) - time();
start(['queue' => 1, 'rate' => 1]);
wp_mail('a@example.test', 'Throttled', 'Text');
answer(429, ['message' => 'Too many requests'], ['retry-after' => '600']);
Queue::run();
check(
    'an email waits when the service asks for a pause',
    Queue::postponed() === 1 && last_entry() === [] && $left() > 580 && $left() <= 600,
    [Queue::counts(), $left()],
);
answer(200, ['id' => 'accepted']);
Queue::run();
check('it is not tried again before that pause is over', delivered() === []);
age(60);
Queue::run();
Queue::run();
check('then it goes out once', delivered() === ['Throttled'] && Queue::counts() === ['sent' => 1], [
    delivered(),
    Queue::counts(),
]);
foreach (
    [
        'a used up monthly quota' => [429, ['message' => 'You have reached your monthly quota'], 'failed', '60'],
        'a blocked account' => [429, ['message' => 'Account suspended'], 'failed', '60'],
        'a pause longer than an email may wait' => [429, ['message' => 'Too many requests'], 'failed', '900000'],
        'an error of the service' => [503, ['message' => 'Unavailable'], 'uncertain', '60'],
    ] as $what => [$status, $body, $state, $pause]
) {
    start(['queue' => 1]);
    wp_mail('a@example.test', 'Ended', 'Text');
    answer($status, $body, ['retry-after' => $pause]);
    Queue::run();
    age(60);
    Queue::run();
    check("$what is not repeated", count(delivered()) === 1 && Queue::counts() === [$state => 1], [
        delivered(),
        Queue::counts(),
    ]);
}

start(['queue' => 1]);
wp_mail('a@example.test', 'Too old', 'Text');
age(4 * DAY_IN_SECONDS);
Queue::purge();
Queue::run();
check(
    'an email older than three days is not sent any more',
    delivered() === [] &&
        Queue::counts() === ['expired' => 1] &&
        last_entry()['failure'] === 'queue_expired' &&
        last_entry()['subject'] === 'Too old',
    [Queue::counts(), last_entry()],
);

start(['queue' => 1]);
wp_mail('a@example.test', 'Interrupted', 'Text');
$wpdb->query(
    $wpdb->prepare(
        "UPDATE %i SET state = 'sending', claimed_at = %s",
        Queue::table(),
        gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
    ),
);
Queue::purge();
Queue::run();
check(
    'an interrupted email is reported and not sent twice',
    delivered() === [] && Queue::counts() === ['uncertain' => 1],
    [delivered(), Queue::counts()],
);

start(['queue' => 1]);
Settings::update(['keep_failed' => true]);
$file = get_temp_dir() . 'invoice.txt';
file_put_contents($file, 'Invoice');
wp_mail(
    'a@example.test',
    'Other mailer',
    '<p>Text</p>',
    ['Content-Type: text/html', 'Cc: cc@example.test', 'Reply-To: visitor@example.test'],
    [$file],
);
wp_delete_file($file);
$own = $GLOBALS['phpmailer'] ?? null;
$GLOBALS['phpmailer'] = new class (true) extends \PHPMailer\PHPMailer\PHPMailer {
    /**
     * Refuses the email.
     */
    public function send()
    {
        throw new \PHPMailer\PHPMailer\Exception('Refused by the other plugin');
    }
};
Queue::run();
$GLOBALS['phpmailer'] = $own;
$kept = (array) Vault::open((string) last_entry()['details']['sealed']);
check(
    'an email of the queue that the mailer of another plugin could not send is reported',
    Queue::counts() === ['failed' => 1] &&
        last_entry()['failure'] === 'mail_error' &&
        last_entry()['subject'] === 'Other mailer' &&
        last_entry()['recipients'] === 'a@example.test, cc@example.test',
    [Queue::counts(), last_entry()],
);
check(
    'its copy in the log is complete',
    $kept['headers'] === [
        'Content-Type: text/html; charset=UTF-8',
        'Cc: cc@example.test',
        'Reply-To: visitor@example.test',
    ] && array_column($kept['attachments'], 'name') === ['invoice.txt'],
    $kept,
);
start(['queue' => 1]);
wp_mail('a@example.test', 'Accepted', 'Text');
$GLOBALS['phpmailer'] = new class (true) extends \PHPMailer\PHPMailer\PHPMailer {
    /**
     * Takes the email over.
     */
    public function send()
    {
        return true;
    }
};
Queue::run();
do_action(
    'wp_mail_failed',
    new \WP_Error('wp_mail_failed', 'Another email', [
        'to' => ['b@example.test'],
        'subject' => 'Another email',
        'message' => 'Text',
        'headers' => [],
        'attachments' => [],
    ]),
);
$GLOBALS['phpmailer'] = $own;
check(
    'once it has sent the email, a failure it reports is about another one',
    Queue::counts() === ['sent' => 1] && last_entry() === [],
    [Queue::counts(), last_entry()],
);

check(
    'an email waits when the server name cannot be found, but not for a private address',
    Queue::unreached(['failure' => 'connection', 'reason' => 'not_public']) &&
        !Queue::unreached(['failure' => 'connection', 'reason' => 'private']),
);

// Send limit
start(['queue' => 1, 'rate' => 100, 'rate_period' => 'day']);
for ($number = 1; $number <= 120; ++$number) {
    wp_mail('a@example.test', "Number $number", 'Text');
}
for ($run = 0; $run < 12; ++$run) {
    Queue::run();
}
check(
    'of 120 emails a limit of 100 lets 100 out and keeps 20',
    count(delivered()) === 100 &&
        count(array_unique(delivered())) === 100 &&
        Queue::counts() === ['queued' => 20, 'sent' => 100],
    [count(delivered()), Queue::counts()],
);

start(['rate' => 1]);
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Refused at once', 'Text');
answer(200, ['id' => 'accepted']);
check(
    'an email that never left gives its place in the send limit back',
    wp_mail('a@example.test', 'Next', 'Text') && delivered() === ['Next'] && Queue::counts() === [],
    [delivered(), Queue::counts()],
);

start(['rate' => 1]);
answer(500, ['message' => 'Internal error']);
wp_mail('a@example.test', 'Unclear', 'Text');
answer(200, ['id' => 'accepted']);
wp_mail('a@example.test', 'Next', 'Text');
check('an email with an unclear result keeps its place', delivered() === [] && Queue::counts() === ['queued' => 1], [
    delivered(),
    Queue::counts(),
]);

start(['queue' => 1]);
answer(500, ['message' => 'Internal error']);
wp_mail('a@example.test', 'Unclear', 'Text');
Queue::run();
Queue::run();
check(
    'an email of the queue with an unclear result is shown as unclear and not sent again',
    count(delivered()) === 1 && Queue::counts() === ['uncertain' => 1],
    [delivered(), Queue::counts()],
);

start(['queue' => 1, 'rate' => 1]);
wp_mail('a@example.test', 'Not reached', 'Text');
no_answer();
Queue::run();
answer(200, ['id' => 'accepted']);
age(60);
Queue::run();
check(
    'a postponed email does not use up the send limit',
    delivered() === ['Not reached'] && Queue::counts() === ['sent' => 1],
    [delivered(), Queue::counts()],
);

// When the waiting emails go out
start([]);
$without = Queue::forecast();
start(['rate' => 2, 'rate_period' => 'day']);
for ($number = 1; $number <= 5; ++$number) {
    wp_mail('a@example.test', "Number $number", 'Text');
}
$tomorrow = (intdiv(time(), DAY_IN_SECONDS) + 1) * DAY_IN_SECONDS;
$found = Queue::forecast();
check(
    'the forecast counts two more days for three waiting emails and a limit of two a day',
    $without === [] &&
        $found === [
            'used' => 2,
            'limit' => 2,
            'next' => $tomorrow,
            'done' => $tomorrow + DAY_IN_SECONDS,
            'late' => false,
        ],
    [$without, $found],
);
age(30 * DAY_IN_SECONDS);
check('it warns if they wait too long until then', Queue::forecast()['late'], Queue::forecast());
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET expires_at = %s, created_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', $found['done'] + DAY_IN_SECONDS),
        gmdate('Y-m-d H:i:s', $found['done'] - Settings::retention() * DAY_IN_SECONDS),
    ),
);
$late = [Queue::forecast()['late']];
$wpdb->query($wpdb->prepare('UPDATE %i SET created_at = DATE_ADD(created_at, INTERVAL 1 SECOND)', Queue::table()));
$late[] = Queue::forecast()['late'];
check('it also warns if they are deleted by then', $late === [true, false], $late);

// The oldest of three emails is put off beyond its own end, while the others have time
Settings::update(['rate' => 5]);
$now = time();
$ends = static function (int $seconds) use ($now): bool {
    global $wpdb;
    $first = (int) $wpdb->get_var($wpdb->prepare('SELECT MIN(id) FROM %i', Queue::table()));
    $wpdb->update(
        Queue::table(),
        [
            'expires_at' => gmdate('Y-m-d H:i:s', $now + $seconds),
            'next_try' => gmdate('Y-m-d H:i:s', $now + 2 * MINUTE_IN_SECONDS),
        ],
        ['id' => $first],
    );
    return Queue::forecast()['late'];
};
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET created_at = %s, expires_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s'),
        gmdate('Y-m-d H:i:s', $now + 9 * DAY_IN_SECONDS),
    ),
);
$late = [$ends(10), $ends(2 * MINUTE_IN_SECONDS), $ends(2 * MINUTE_IN_SECONDS + 1)];
check('one email that ends before its next try is enough for the warning', $late === [true, true, false], $late);
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET next_try = NULL, expires_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', $now + WEEK_IN_SECONDS),
    ),
);
Settings::update(['rate' => 2]);
Settings::save_options(['rate' => 2, 'rate_period' => 'day', 'retention' => 30]);
$errors = Settings::save_options(['rate' => '-1', 'rate_period' => 'minute', 'retention' => 30]);
$limit = array_intersect_key(Settings::get(), ['rate' => 1, 'rate_period' => 1]);
check(
    'an invalid send limit leaves the whole limit as it was',
    count($errors) === 1 && $limit == ['rate' => 2, 'rate_period' => 'day'],
    [$errors, $limit],
);
Settings::update(['rate' => 5, 'rate_period' => 'month']);
$found = Queue::forecast();
check(
    'a month ends with its last day, and with room for all of them they go out at once',
    $found['next'] === strtotime('first day of next month 00:00 UTC') &&
        $found['used'] === 0 &&
        $found['done'] <= time(),
    $found,
);

// The forecast knows that the senders take turns and that an email that was put off holds back nobody
$end_of_hour = gmdate('Y-m-d H:00:00', time() + HOUR_IN_SECONDS);
$soon = gmdate('Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS);
foreach (
    [
        'one sender has more than its turn' => [
            2,
            [['alpha', $end_of_hour, null], ['alpha', $end_of_hour, null], ['beta', null, null]],
            true,
        ],
        'every sender has its turn' => [
            2,
            [['alpha', $end_of_hour, null], ['beta', $end_of_hour, null], ['alpha', null, null]],
            false,
        ],
        'the first one was put off' => [1, [['alpha', null, $soon], ['alpha', $end_of_hour, null]], false],
    ] as $what => [$rate, $emails, $late]
) {
    start(['queue' => 1, 'rate' => $rate]);
    foreach ($emails as [$source, $end, $next]) {
        wp_mail('a@example.test', 'Turn', 'Text');
        $wpdb->update(Queue::table(), array_filter(['source' => $source, 'expires_at' => $end, 'next_try' => $next]), [
            'id' => $wpdb->insert_id,
        ]);
    }
    $found = Queue::forecast()['late'];
    answer(200, ['id' => 'accepted']);
    Queue::run();
    $left = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND expires_at = %s",
            Queue::table(),
            $end_of_hour,
        ),
    );
    check("the forecast is right if $what", $found === $late && $left > 0 === $late, [$found, $left, Queue::counts()]);
}

// A mail server that does not answer puts the emails off
start(['queue' => 1, 'rate' => 50]);
wp_mail('a@example.test', 'Put off', 'Text');
no_answer();
Queue::run();
$next_try = strtotime($wpdb->get_var($wpdb->prepare('SELECT MAX(next_try) FROM %i', Queue::table())) . ' UTC');
check(
    'an email that was put off does not go out before its next try',
    $next_try > time() && Queue::forecast()['done'] === $next_try,
    [$next_try - time(), Queue::forecast()],
);

// What the overview shows as next in line
start(['queue' => 1]);
wp_mail('a@example.test', 'Postponed', 'Text');
no_answer();
Queue::run();
foreach (['Form 1' => 'form', 'Form 2' => 'form', 'Shop 1' => 'shop', '' => 'other'] as $subject => $source) {
    wp_mail('a@example.test', $subject, 'Text');
    $wpdb->query($wpdb->prepare('UPDATE %i SET source = %s ORDER BY id DESC LIMIT 1', Queue::table(), $source));
}
$next = Queue::upcoming(10);
check(
    'the next emails are listed in the order in which they go out',
    array_column(Queue::upcoming(3), 'subject') === ['Form 1', 'Shop 1', ''],
    Queue::upcoming(3),
);
check(
    'an email that waits for another attempt comes last',
    count($next) === 5 && end($next)['subject'] === 'Postponed',
    $next,
);
answer(200, ['id' => 'accepted']);
Queue::run();
check(
    'they really go out in this order',
    delivered() === array_slice(array_column($next, 'subject'), 0, 4),
    delivered(),
);

start(['queue' => 1, 'rate' => 5]);
wp_mail('a@example.test', '', 'Text');
wp_mail('a@example.test', 'Damaged', 'Text');
$created = gmdate('Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS);
$wpdb->query($wpdb->prepare('UPDATE %i SET created_at = %s', Queue::table(), $created));
$wpdb->query($wpdb->prepare("UPDATE %i SET payload = 'damaged' ORDER BY id DESC LIMIT 1", Queue::table()));
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'month', 'retention' => 90]);
$next = Queue::upcoming(3);
check(
    'the list shows when an email was created, also after a change of the send limit',
    array_column($next, 'created_at') === [$created, $created],
    $next,
);
check(
    'it tells an email without a subject from one that cannot be read',
    array_column($next, 'readable') === [true, false] && array_column($next, 'subject') === ['', ''],
    $next,
);

// Saved settings and the pauses between two attempts
start(['queue' => 1]);
wp_mail('a@example.test', 'Pause', 'Text');
no_answer();
Queue::run();
answer(200, ['id' => 'accepted']);
Settings::save_setup(['api_key' => ''] + service_setup());
Queue::run();
check('saving the same setup again keeps the pause', delivered() === [] && Queue::counts() === ['queued' => 1], [
    delivered(),
    Queue::counts(),
]);
Settings::save_setup(['api_key' => 'another-key-4712'] + service_setup());
Queue::run();
check('a new key lets the email go out at once', delivered() === ['Pause'], delivered());

// A change of the send limit does not change until when an email may wait
start(['queue' => 1]);
wp_mail('a@example.test', 'Too old', 'Text');
age(4 * DAY_IN_SECONDS);
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'month', 'retention' => 90]);
Queue::purge();
check(
    'a new send limit does not revive an email that waited too long',
    Queue::counts() === ['expired' => 1],
    Queue::counts(),
);
start(['queue' => 1, 'rate' => 5, 'rate_period' => 'month', 'retention' => 90]);
wp_mail('a@example.test', 'Next month', 'Text');
age(10 * DAY_IN_SECONDS, 34 * DAY_IN_SECONDS);
Settings::save_options(['queue' => 1, 'retention' => 90, 'rate_period' => 'hour']);
Queue::purge();
check(
    'without the limit one that waited for the next month still goes out',
    Queue::counts() === ['queued' => 1],
    Queue::counts(),
);

// Order and content
start(['queue' => 1]);
wp_mail('a@example.test', 'First', 'Text');
$ahead = static fn(): int => 99;
add_filter('s_edv_mail_queue_priority', $ahead);
wp_mail('a@example.test', 'Ahead', 'Text');
remove_filter('s_edv_mail_queue_priority', $ahead);
$highest = (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(priority) FROM %i', Queue::table()));
Queue::run();
check('code can put an email ahead of the others', $highest === 9 && delivered() === ['Ahead', 'First'], [
    $highest,
    delivered(),
]);
start(['queue' => 1]);
$footer = static fn(array $mail): array => ['message' => $mail['message'] . ' Footer'] + $mail;
add_filter('wp_mail', $footer);
$callbacks = $GLOBALS['wp_filter']['wp_mail']->callbacks;
wp_mail('a@example.test', 'Template', 'Text');
Queue::run();
$left = $GLOBALS['wp_filter']['wp_mail']->callbacks;
Settings::update(['queue' => false]);
wp_mail('a@example.test', 'At once', 'Other text');
remove_filter('wp_mail', $footer);
$texts = array_map(
    static fn(array $request): string => (string) (json_decode($request['body'], true)['text'] ?? ''),
    Run::$requests,
);
check(
    'what another plugin adds to an email is added once, also with the queue',
    $texts === ['Text Footer', 'Other text Footer'],
    $texts,
);
check('the queue leaves none of its own filters behind', $left === $callbacks, [
    array_map('count', $callbacks),
    array_map('count', $left),
]);

foreach (['a text' => "Content-Type: text/html\r\n", 'a list' => ['Content-Type: text/html']] as $form => $headers) {
    start(['queue' => 1]);
    $archive = static function (array $mail): array {
        is_array($mail['headers'])
            ? ($mail['headers'][] = 'Bcc: archive@example.test')
            : ($mail['headers'] .= "Bcc: archive@example.test\r\n");
        return $mail;
    };
    $seen = [];
    $watch = static function (array $mail) use (&$seen): array {
        $seen[] = gettype($mail['headers']);
        return $mail;
    };
    // Yet another plugin hands them on in the other form.
    $change = static function (array $mail): array {
        $mail['headers'] = is_array($mail['headers'])
            ? implode("\r\n", $mail['headers'])
            : explode("\r\n", $mail['headers']);
        return $mail;
    };
    add_filter('wp_mail', $watch, 1);
    add_filter('wp_mail', $archive);
    add_filter('wp_mail', $change, 11);
    wp_mail('a@example.test', 'Headers', '<p>Text</p>', $headers);
    Queue::run();
    remove_filter('wp_mail', $change, 11);
    remove_filter('wp_mail', $archive);
    remove_filter('wp_mail', $watch, 1);
    $sent = json_decode(Run::$requests[0]['body'] ?? '', true);
    check(
        "a filter of another plugin gets headers given as $form in this form again when the queue sends",
        count(array_unique($seen)) === 1 &&
            count($seen) === 2 &&
            isset($sent['html']) &&
            $sent['bcc'] === ['archive@example.test'],
        [$seen, $sent],
    );
}

// Inside an email with headers as a text, another plugin starts one with a list that never gets as far as being sent
$report = ['to' => 'b@example.test', 'subject' => 'Report', 'message' => 'Text', 'headers' => [], 'attachments' => []];
$ways = [
    'fails in a filter' => [
        'wp_mail',
        static function (array $mail) use ($report): array {
            if ($mail['subject'] === 'Report') {
                throw new \RuntimeException('No connection');
            }
            try {
                wp_mail(...$report);
            } catch (\RuntimeException $error) {
                // The other plugin goes on without its report.
            }
            return $mail;
        },
    ],
    'only runs through the filters' => [
        'pre_wp_mail',
        static function ($result) use ($report) {
            apply_filters('wp_mail', $report);
            return $result;
        },
    ],
];
foreach ($ways as $way => [$hook, $inside]) {
    start(['queue' => 1]);
    $seen = [];
    $watch = static function (array $mail) use (&$seen): array {
        $seen[$mail['subject']][] = gettype($mail['headers']);
        return $mail;
    };
    add_filter('wp_mail', $watch, 1);
    add_filter($hook, $inside);
    wp_mail('a@example.test', 'Order', 'Text', "X-Form: order\r\n");
    Queue::run();
    remove_filter($hook, $inside);
    remove_filter('wp_mail', $watch, 1);
    check(
        "headers given as a text stay one if an email of another plugin inside of it $way",
        $seen['Order'] === ['string', 'string'] && $seen['Report'] === ['array', 'array'] && delivered() === ['Order'],
        [$seen, delivered()],
    );
}

// Another plugin runs the filters of wp_mail() itself, once on its own and once inside an email with headers in the other form
$plugin = new class {
    /**
     * Has the name of the WordPress function, but takes the whole email as one argument.
     */
    public function wp_mail(array $mail): void
    {
        apply_filters('pre_wp_mail', null, apply_filters('wp_mail', $mail));
    }
};
$ways = [
    'a method called wp_mail' => [$plugin, 'wp_mail'],
    'a function of its own' => static function (array $mail): void {
        apply_filters('pre_wp_mail', null, apply_filters('wp_mail', $mail));
    },
];
$forms = ['a text' => "X-Form: report\r\n", 'a list' => ['X-Form: report']];
foreach ($ways as $way => $send) {
    foreach ($forms as $form => $headers) {
        start(['queue' => 1]);
        $seen = [];
        $watch = static function (array $mail) use (&$seen): array {
            $seen[$mail['subject']][] = gettype($mail['headers']);
            return $mail;
        };
        $inside = static function (array $mail) use ($send, $headers, $report): array {
            if ($mail['subject'] === 'Order') {
                $send(['headers' => $headers] + $report);
            }
            return $mail;
        };
        add_filter('wp_mail', $watch, 1);
        $send(['headers' => $headers] + $report);
        add_filter('wp_mail', $inside);
        wp_mail('a@example.test', 'Order', 'Text', $forms[$form === 'a text' ? 'a list' : 'a text']);
        remove_filter('wp_mail', $inside);
        Queue::run();
        remove_filter('wp_mail', $watch, 1);
        check(
            "headers given as $form stay one if $way runs the filters instead of WordPress",
            array_map('count', $seen) === ['Report' => 4, 'Order' => 2] &&
                array_unique($seen['Report']) === [gettype($headers)] &&
                count(array_unique($seen['Order'])) === 1 &&
                count(delivered()) === 3,
            [$seen, delivered()],
        );
    }
}

// Another plugin puts headers given as one line into a list
$found = [];
$archive = static function (array $mail): array {
    $mail['headers'] = (array) $mail['headers'];
    $mail['headers'][] = 'Bcc: archive@example.test';
    return $mail;
};
add_filter('wp_mail', $archive);
foreach (['at once' => [], 'later' => ['queue' => 1]] as $when => $options) {
    start($options);
    Settings::update(['force_from' => false]);
    foreach (['From: Shop <shop@example.test>', 'Cc: c@example.test', 'Reply-To: r@example.test'] as $header) {
        wp_mail('a@example.test', 'One line', 'Text', $header);
    }
    Queue::run();
    foreach (Run::$requests as $request) {
        $sent = json_decode($request['body'], true);
        $found[$when][] = [$sent['from'], $sent['cc'] ?? [], $sent['reply_to'] ?? [], $sent['bcc']];
    }
}
remove_filter('wp_mail', $archive);
check(
    'headers given as one line are all kept when a filter of another plugin puts them into a list',
    count($found['at once']) === 3 && $found['later'] === $found['at once'],
    $found,
);

// With null as headers, a filter of another plugin can start a list without looking at their form
start(['queue' => 1]);
$archive = static function (array $mail): array {
    $mail['headers'][] = 'Bcc: archive@example.test';
    return $mail;
};
add_filter('wp_mail', $archive);
wp_mail('a@example.test', 'Null', 'Text', null);
try {
    Queue::run();
} catch (\Error $error) {
    // The check finds the email missing.
}
remove_filter('wp_mail', $archive);
check(
    'an email with null as headers goes out when a filter of another plugin adds one with []',
    delivered() === ['Null'] &&
        json_decode(Run::$requests[0]['body'], true)['bcc'] === ['archive@example.test'] &&
        Queue::counts() === ['sent' => 1],
    [delivered(), Queue::counts()],
);

// Another plugin turns headers given as a text into a list, and some of its lines contain a line break
$found = [];
$watch = static function (array $mail) use (&$form): array {
    $form = gettype($mail['headers']);
    return $mail;
};
$add = static function (array $mail): array {
    $mail['headers'] = [
        "X-Topic: Question\r\nBcc: stranger@example.test",
        "Bcc: first@example.test,\r\n second@example.test\r\n",
    ];
    return $mail;
};
add_filter('wp_mail', $watch, 1);
foreach (['at once' => [], 'later' => ['queue' => 1]] as $when => $options) {
    start($options);
    add_filter('wp_mail', $add);
    wp_mail('a@example.test', 'Topic', 'Text', "X-Form: contact\r\n");
    remove_filter('wp_mail', $add);
    Queue::run();
    $found[$when] = [$form, json_decode(Run::$requests[0]['body'] ?? '', true)['bcc'] ?? []];
}
remove_filter('wp_mail', $watch, 1);
check(
    'a line break inside a header adds no recipient and loses none when the queue sends',
    $found['later'] === ['string', ['first@example.test', 'second@example.test']] &&
        $found['at once'] === $found['later'],
    $found,
);

// A shop sends its email in several parts and adds the plain text only during its own call
$texts = [];
foreach (['at once' => [], 'later' => ['queue' => 1]] as $when => $options) {
    start($options);
    $add = static function ($mailer): void {
        $mailer->AltBody = 'Your order';
    };
    add_action('phpmailer_init', $add);
    wp_mail('a@example.test', 'Order', '<p>Your order</p>', 'Content-Type: multipart/alternative');
    remove_action('phpmailer_init', $add);
    Queue::run();
    $sent = json_decode(Run::$requests[0]['body'] ?? '', true);
    $texts[$when] = [$sent['html'] ?? '', $sent['text'] ?? ''];
}
check(
    'an email in several parts still has a plain text when the queue sends it',
    $texts['later'] === ['<p>Your order</p>', 'Your order'] && $texts['at once'] === $texts['later'],
    $texts,
);

// Text in another character set
$bodies = [];
foreach (['at once' => [], 'later' => ['queue' => 1]] as $when => $options) {
    start($options);
    wp_mail('a@example.test', 'Greeting', "Gr\xFC\xDFe", 'Content-Type: text/plain; charset=iso-8859-1');
    Queue::run();
    $bodies[$when] = array_map(
        static fn(array $request): string => (string) (json_decode($request['body'], true)['text'] ?? ''),
        Run::$requests,
    );
}
check(
    'a text in another character set arrives in full, also after waiting',
    $bodies === ['at once' => ['Grüße'], 'later' => ['Grüße']],
    $bodies,
);

// Storage time and waiting emails
start(['queue' => 1]);
wp_mail('a@example.test', 'Keep me', 'Text');
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET created_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS),
    ),
);
$options = ['queue' => 1, 'retention' => 7, 'rate_period' => 'hour'];
check(
    'the number of waiting emails a shorter storage time deletes is known',
    Queue::lost_with(7) === 1 && Queue::lost_with(14) === 0 && Queue::lost_with(60) === 0,
);
$errors = Settings::save_options($options);
check(
    'without confirmation the storage time stays',
    count($errors) === 1 && Settings::retention() === 30 && Queue::waiting() === 1,
    $errors,
);
$errors = Settings::save_options($options + ['retention_confirmed' => 2]);
check(
    'a wrong number confirms nothing',
    count($errors) === 1 && Settings::retention() === 30 && Queue::waiting() === 1,
    $errors,
);
$errors = Settings::save_options($options + ['retention_confirmed' => 1]);
check(
    'with the right number the storage time changes and the email is deleted',
    $errors === [] && Settings::retention() === 7 && Queue::waiting() === 0,
    $errors,
);

start(['queue' => 1, 'rate' => 5, 'rate_period' => 'month']);
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'month', 'retention' => 7]);
check('a storage time shorter than the longest wait is pointed out', Queue::retention_warning() !== '');
Settings::save_options(['queue' => 1, 'rate' => 5, 'rate_period' => 'hour', 'retention' => 30]);
check('otherwise there is no such hint', Queue::retention_warning() === '');

// Emails that are not taken
$errors = [];
$listener = static function (\WP_Error $error) use (&$errors): void {
    $errors[] = $error;
};
add_action('wp_mail_failed', $listener);
$room = static fn(): int => 2;
add_filter('s_edv_mail_queue_source_limit', $room);
start(['queue' => 1]);
wp_mail('a@example.test', 'First', 'Text');
wp_mail('a@example.test', 'Second', 'Text');
$taken = wp_mail('c@example.test', 'One too many', 'Text', "Reply-To: r@example.test\r\nX-Form: 1");
check('a sender with too many waiting emails gets a refusal', !$taken && Queue::waiting() === 2 && delivered() === [], [
    $taken,
    Queue::counts(),
]);
check(
    'the plugin that sent it learns the reason and which email it was',
    count($errors) === 1 &&
        $errors[0]->get_error_code() === 's_edv_mail_queue_full' &&
        str_contains($errors[0]->get_error_message(), 'already holds 2 waiting emails') &&
        $errors[0]->get_error_data()['to'] === ['c@example.test'] &&
        $errors[0]->get_error_data()['headers'] === ['Reply-To: r@example.test', 'X-Form: 1'] &&
        last_entry()['reply_to'] === 'r@example.test',
    $errors,
);
check(
    'the log names it too',
    last_entry()['failure'] === 'queue_full' &&
        last_entry()['subject'] === 'One too many' &&
        last_entry()['recipients'] === 'c@example.test',
    last_entry(),
);
$wpdb->query($wpdb->prepare("UPDATE %i SET source = 'form'", Queue::table()));
check(
    'the emails of other senders still find room',
    wp_mail('a@example.test', 'Other sender', 'Text') && Queue::waiting() === 3,
    Queue::counts(),
);
Queue::run();
check(
    'once its emails are sent, the sender has room again',
    delivered() === ['First', 'Other sender', 'Second'] &&
        wp_mail('a@example.test', 'Later', 'Text') &&
        Queue::waiting() === 1,
    [delivered(), Queue::counts()],
);

start([]);
update_option('s_edv_mail_site', ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
wp_mail('a@example.test', 'First', 'Text');
wp_mail('a@example.test', 'Second', 'Text');
check(
    'on a website that may be a test copy an email without room does not go out either',
    !wp_mail('a@example.test', 'One too many', 'Text') &&
        delivered() === [] &&
        last_entry()['failure'] === 'queue_full' &&
        Queue::waiting() === 2,
    [delivered(), last_entry()],
);
remove_filter('s_edv_mail_queue_source_limit', $room);

start([]);
Settings::update(['api_key' => '']);
$errors = [];
check(
    'with an incomplete setup an email is refused and not left to WordPress',
    !wp_mail('a@example.test', 'No key', 'Text') &&
        Run::$requests === [] &&
        count($errors) === 1 &&
        $errors[0]->get_error_code() === 's_edv_mail_config' &&
        last_entry()['failure'] === 'configuration' &&
        last_entry()['subject'] === 'No key',
    [$errors, last_entry()],
);

// An email that cannot be stored only goes out if the send limit has room for it
$refuse = static fn($query) => str_starts_with((string) $query, 'INSERT INTO `' . Queue::table() . '`')
    ? 'SELECT id FROM missing_table'
    : $query;
foreach (
    [
        'the database refuses' => ['Text', 'queue_error'],
        'is too large to wait' => [str_repeat('x', Payload::MAX_BODY + 1), 'queue_limit'],
    ] as $what => [$text, $failure]
) {
    start(['queue' => 1, 'rate' => 1]);
    add_filter('query', $refuse);
    $sent = [wp_mail('a@example.test', 'Room', $text), wp_mail('a@example.test', 'No room', $text)];
    remove_filter('query', $refuse);
    check(
        "an email that $what goes out at once and counts, the next one is refused",
        $sent === [true, false] &&
            delivered() === ['Room'] &&
            Queue::counts() === [] &&
            last_entry()['subject'] === 'No room' &&
            last_entry()['failure'] === $failure,
        [$sent, delivered(), last_entry()],
    );
}
remove_action('wp_mail_failed', $listener);

// An address that was blocked while its email waited
start(['queue' => 1, 'rate' => 1]);
wp_mail('gone@example.test', 'Blocked', 'Text');
wp_mail('a@example.test', 'Next', 'Text');
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => 'gone@example.test',
    'reason' => '',
]);
Queue::run();
check(
    'an email of the queue that this plugin refuses leaves its place in the send limit to the next one',
    delivered() === ['Next'] && Queue::counts() === ['failed' => 1, 'sent' => 1],
    [delivered(), Queue::counts()],
);
check('it is in the log once', Log::total(['status' => 'held']) === 1 && Log::total() === 2, Log::rows(1));

// Emails that are put off to the same time share the places of that time window
foreach ([1 => true, 2 => false] as $limit => $late) {
    start(['queue' => 1, 'rate' => $limit, 'rate_period' => 'hour']);
    wp_mail('a@example.test', 'One', 'Text');
    wp_mail('b@example.test', 'Two', 'Text');
    $try = (intdiv(time(), HOUR_IN_SECONDS) + 3) * HOUR_IN_SECONDS;
    $wpdb->query(
        $wpdb->prepare(
            'UPDATE %i SET next_try = %s, expires_at = %s',
            Queue::table(),
            gmdate('Y-m-d H:i:s', $try),
            gmdate('Y-m-d H:i:s', $try + HOUR_IN_SECONDS / 2),
        ),
    );
    $forecast = Queue::forecast();
    check(
        "with a send limit of $limit the forecast knows whether both put off emails go out in time",
        $forecast['late'] === $late && $forecast['done'] === $try,
        $forecast,
    );
}

finish();
