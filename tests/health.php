<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Health;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Overview;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\RemoteChild;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\TestMail;
use SchoenfelderEDV\Mail\Transport;
use SchoenfelderEDV\Mail\Vault;

// The notice and the box belong to the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/dashboard.php';

/**
 * What a function prints.
 */
function printed(callable $function): string
{
    ob_start();
    $function();
    return (string) ob_get_clean();
}

/**
 * State and text of the sending in one line.
 */
function state(): string
{
    $delivery = Health::delivery();
    return $delivery['state'] . ': ' . $delivery['text'];
}

/**
 * Starts over with a mail service that accepts every email.
 */
function start(array $options = []): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::save_options($options + ['retention' => 30, 'rate_period' => 'hour']);
    update_option(Lifecycle::HEARTBEAT, time());
    answer(200, ['id' => 'accepted']);
}

/**
 * Gives the latest entry of the log another result.
 */
function change(string $failure): void
{
    $GLOBALS['wpdb']->update(Log::table(), ['failure' => $failure], ['id' => newest()]);
}

$notice = [Health::class, 'notice'];
$box = [Overview::class, 'widget'];
$own = static fn(): string => apply_filters('s_edv_status', [])['s-edv-mail']['text'];
$sending = static fn(): string => apply_filters('debug_information', [])['s-edv-mail']['fields']['sending']['value'];
$problem = static fn(string $text): bool => preg_grep('/' . $text . '/', Health::problems()) !== [];
wp_set_current_user(1);

// The places of the results
$placed = static function (): string {
    $GLOBALS['wp_meta_boxes'] = [];
    set_current_screen('dashboard');
    do_action('wp_dashboard_setup');
    return printed(static fn() => do_meta_boxes('dashboard', 'normal', ''));
};
check(
    'the dashboard has the box of the plugin',
    str_contains($placed(), 'id="s_edv_mail_overview"') && str_contains($placed(), printed($box)),
    $placed(),
);
wp_set_current_user(0);
check('people without the right to change the plugin do not see it', !str_contains($placed(), 's_edv_mail_overview'));
wp_set_current_user(1);
set_current_screen('front');
$test = apply_filters('site_status_tests', ['direct' => [], 'async' => []])['direct']['s_edv_mail']['test'] ?? null;
check('Site Health runs the check of the plugin', is_callable($test) && $test() === Health::site_status(), $test);

// The report to the developer
start();
Settings::save_setup(
    ['from_email' => 'private@example.test', 'from_name' => 'Private name', 'api_key' => 'made-up-key-4712'] +
        service_setup(),
);
$report = Health::report_link('authentication');
preg_match('/href="([^"]+)"/', $report, $found);
$mail = rawurldecode(html_entity_decode($found[1] ?? ''));
check(
    'the report is an email to the developer with the versions and the result',
    str_starts_with($mail, 'mailto:marcel@schoenfelder-edv.de?subject=Mail by Schönfelder EDV ') &&
        str_contains($mail, "\r\nWordPress: " . get_bloginfo('version') . "\r\nPHP: " . PHP_VERSION . "\r\n") &&
        str_contains($mail, '(authentication)'),
    $mail,
);
check(
    'the report names no address, no sender and no key',
    !str_contains($mail, 'private@') &&
        !str_contains($mail, 'Private name') &&
        !str_contains($mail, 'made-up-key') &&
        !str_contains($mail, home_url()),
    $mail,
);
check(
    'without an email the report names no result',
    !str_contains(Health::report_link(), rawurlencode('Result:')),
    Health::report_link(),
);

// Before and after the first email
start();
check(
    'without an accepted email the sending counts as new',
    state() === 'new: Since its setup, the main connection has no accepted email in the log yet.' &&
        !isset(Health::delivery()['url']) &&
        $own() === 'Since its setup, the main connection has no accepted email in the log yet.',
    Health::delivery(),
);
Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
answer(200, ['messageId' => 'accepted']);
$tested = TestMail::send('a@example.test', (string) array_key_first(Connections::stored()));
check(
    'the test of a mail service marks every step as passed, also the key',
    array_unique(array_column($tested['help']['trail'], 'state')) === ['done'],
    $tested,
);
check(
    'a test of an additional connection does not change that',
    last_entry()['failure'] === '' &&
        state() === 'new: Since its setup, the main connection has no accepted email in the log yet.',
    state(),
);
start();
wp_mail('a@example.test', 'First', 'Text');
check(
    'with one it counts as good',
    state() === 'good: This website sends its emails' && $sending() === 'On' && printed($notice) === '',
    state(),
);

// Another connection than the one that accepted the emails so far
$age = static fn(): int => $GLOBALS['wpdb']->query(
    $GLOBALS['wpdb']->prepare(
        'UPDATE %i SET created_at = %s',
        Log::table(),
        gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS),
    ),
);
$age();
Settings::update(['way_since' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)]);
Settings::save_setup(['from_name' => 'New name', 'api_key' => ''] + service_setup());
check('a new sender name does not change that', state() === 'good: This website sends its emails', state());
$states = [];
Settings::save_setup(['mailer' => 'brevo'] + service_setup());
$states[] = Health::delivery()['state'];
Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
answer(200, ['messageId' => 'accepted']);
TestMail::send('a@example.test', (string) array_key_first(Connections::stored()));
$states[] = Health::delivery()['state'];
wp_mail('a@example.test', 'Accepted', 'Text');
$states[] = Health::delivery()['state'];
check(
    'after a change of the mail service the sending counts as new until that one has accepted an email',
    $states === ['new', 'new', 'good'],
    $states,
);
$age();
$states = [];
foreach (
    [
        'a mail server' => server_setup(),
        'another server' => ['host' => 'other.example.test'] + server_setup(),
        'another mailbox' => ['host' => 'other.example.test', 'username' => 'other@example.test'] + server_setup(),
    ] as $what => $setup
) {
    Settings::update(['way_since' => '']);
    Settings::save_setup($setup);
    $states[$what] = Health::delivery()['state'];
}
check(
    'after a change to another server or another mailbox as well',
    array_values(array_unique($states)) === ['new'],
    $states,
);
start();
wp_mail('a@example.test', 'Waited', 'Text');
$age();
Settings::update(['way_since' => gmdate('Y-m-d H:i:s')]);
$states = [Health::delivery()['state']];
$GLOBALS['wpdb']->update(Log::table(), ['sent_at' => gmdate('Y-m-d H:i:s')], ['id' => newest()]);
$states[] = Health::delivery()['state'];
check('an email that was waiting at the change counts from when it was sent', $states === ['new', 'good'], $states);

// Results that say nothing about the sending or leave it open
start();
wp_mail('a@example.test', 'First', 'Text');
foreach (['blocked', 'copy'] as $held) {
    wp_mail('a@example.test', 'Held back', 'Text');
    change($held);
}
check('emails held back on purpose do not count', state() === 'good: This website sends its emails', state());
Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
no_answer();
TestMail::send('a@example.test', (string) array_key_first(Connections::stored()));
check(
    'neither does the failed test of an additional connection',
    last_entry()['failure'] === 'connection' &&
        state() === 'good: This website sends its emails' &&
        printed($notice) === '',
    state(),
);
answer(200, ['id' => 'accepted']);
wp_mail('a@example.test', 'Unclear', 'Text');
change('uncertain');
check(
    'an unclear result is a warning and no failure',
    state() === 'warn: Last email: Result unclear' &&
        printed($notice) === '' &&
        Health::site_status()['label'] !== 'Emails failed in the last 24 hours',
    state(),
);

// Emails fail
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Refused', 'Text');
$html = printed($notice);
check(
    'a refused sign-in is reported on every screen of the dashboard',
    has_action('admin_notices', $notice) !== false &&
        state() === 'bad: Last email: Sign-in failed' &&
        str_contains($html, 'Emails from this website are failing at the moment (Sign-in failed).') &&
        str_contains($html, 'entry=' . newest()),
    $html,
);
$_GET['page'] = 's-edv-mail-log';
check('but not on the screens of the plugin, which show it anyway', printed($notice) === '');
unset($_GET['page']);
wp_set_current_user(0);
check('and not to people without the right to change it', printed($notice) === '');
wp_set_current_user(1);
foreach (['limit', 'sender', 'recipient', 'queue_full'] as $other) {
    change($other);
    check("a result that does not stop all emails is not: $other", printed($notice) === '');
}
change('authentication');
Log::note_resent(newest(), 'sent');
check(
    'an email that was sent again is no problem any more',
    printed($notice) === '' && !str_starts_with(state(), 'bad'),
    state(),
);
wp_mail('a@example.test', 'Refused', 'Text');
answer(200, ['id' => 'accepted']);
wp_mail('a@example.test', 'Accepted', 'Text');
check(
    'the notice ends with the next accepted email, the failed one stays countable',
    printed($notice) === '' &&
        state() === 'warn: 1 email of the last 7 days was not sent' &&
        str_ends_with(Health::delivery()['url'], 'status=open&days=7'),
    Health::delivery(),
);

check(
    'the box leads to all failed emails, because its days do not begin at midnight of the website',
    str_contains(printed($box), 'page=s-edv-mail-log&#038;status=failed"'),
    printed($box),
);

// The queue and the backup connection
start(['keep_failed' => 1]);
wp_mail('a@example.test', 'Accepted', 'Text');
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Refused', 'Text');
Log::note_resent(newest(), 'replaced');
check(
    'an email that was tried again without success still counts',
    state() === 'bad: Last email: Sign-in failed',
    state(),
);
Log::claim(Log::entry(newest()));
Log::note_resent(newest(), 'queued');
check('one that waits to be sent again does not', !str_starts_with(state(), 'bad'), state());

start(['queue' => 1]);
wp_mail('a@example.test', 'Accepted', 'Text');
Queue::run();
wp_mail('a@example.test', 'Waiting', 'Text');
no_answer();
Queue::run();
check(
    'an email that waits for another attempt is named',
    state() === 'warn: 1 email waits for another attempt',
    state(),
);
start();
Connections::save(['new' => ['label' => 'Spare', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
Connections::save(['backup' => (string) array_key_first(Connections::stored())]);
$first = static fn($result, $arguments, $url) => str_contains($url, 'resend')
    ? new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect')
    : $result;
answer(200, ['messageId' => 'accepted']);
add_filter('pre_http_request', $first, PHP_INT_MAX, 3);
wp_mail('a@example.test', 'Backup', 'Text');
remove_filter('pre_http_request', $first, PHP_INT_MAX);
check(
    'the backup connection is named without blaming the main one',
    state() === 'warn: The last email went through the backup connection' &&
        str_ends_with(Health::delivery()['url'], 'entry=' . newest()),
    [state(), last_entry()],
);

// Turned on, but not complete
start();
wp_mail('a@example.test', 'Accepted', 'Text');
Settings::update(['api_key' => '']);
$html = printed($notice);
check(
    'an incomplete setup is a problem and not the same as off',
    !Settings::ready() &&
        state() === 'bad: Setup incomplete' &&
        $own() === 'Setup incomplete' &&
        $sending() === 'Setup incomplete' &&
        str_contains(printed($box), 'Setup incomplete'),
    [state(), $own(), $sending()],
);
check(
    'the notice leads to the setup',
    str_contains($html, '(Setup incomplete)') && str_contains($html, 'page=s-edv-mail-setup'),
    $html,
);
Settings::update(['mainwp' => true]);
$answer = RemoteChild::respond([], wp_slash([RemoteChild::REQUEST => wp_json_encode(['command' => 'status'])]))[
    RemoteChild::ANSWER
];
check(
    'a MainWP dashboard learns that sending is on and has a problem',
    $answer['active'] === true && $answer['problems'] > 0,
    $answer,
);

// Turned off
Settings::update(['enabled' => false]);
$html = printed($box);
check(
    'while sending is off the box offers the setup and shows no numbers',
    str_contains($html, 'WordPress sends the emails itself.') &&
        str_contains($html, 'Set up now') &&
        !str_contains($html, 'Accepted:') &&
        printed($notice) === '' &&
        $own() === 'Sending is off' &&
        $sending() === 'Off',
    $html,
);
Settings::save_setup(['enabled' => 0] + service_setup());
check('with a complete setup it offers to turn it on', str_contains(printed($box), 'Turn on sending'), printed($box));
check(
    'Site Health says that it is off and lists no problems',
    Health::site_status()['status'] === 'recommended' &&
        str_contains(Health::site_status()['description'], 'does not send or log'),
    Health::site_status(),
);
SiteCopy::answer(true);
$html = printed($box);
check(
    'on a test copy it does not claim that WordPress sends',
    str_contains($html, 'marked as a test copy') && !str_contains($html, 'WordPress sends the emails itself.'),
    $html,
);
Settings::update(['enabled' => true]);
$states = [Health::delivery()['text']];
delete_option(SiteCopy::OPTION);
update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))]]);
$states[] = Health::delivery()['text'];
check(
    'a confirmed test copy is told apart from a website that has not answered yet',
    $states === ['Marked as a test copy, emails are stopped', 'Emails are held back, possible test copy'],
    $states,
);

// Another plugin that replaces the mailer of WordPress
start();
$replaced = [];
foreach (
    [
        'one that is still there' => [\ArrayObject::class, 0],
        'one from two days ago' => [\ArrayObject::class, 2 * DAY_IN_SECONDS],
        'one that is gone' => ['Other\\Mailer', 0],
    ] as $which => [$class, $age]
) {
    update_option(Transport::STEPPED_ASIDE, ['mailer' => $class, 'time' => time() - $age]);
    $replaced[$which] = [$problem('replaced the mailer'), get_option(Transport::STEPPED_ASIDE) !== false];
}
check(
    'it is only reported while it can still be loaded and was seen on the last day',
    $replaced === [
        'one that is still there' => [true, true],
        'one from two days ago' => [false, false],
        'one that is gone' => [false, false],
    ] && !$problem('replaced the mailer'),
    $replaced,
);

// The address of the website
$at = static function (string $address, callable $function) {
    $home = static fn(): string => $address;
    add_filter('pre_option_home', $home);
    $result = $function();
    remove_filter('pre_option_home', $home);
    return $result;
};
$adopt = static function (): string {
    SiteCopy::adopt_trusted();
    return get_option(SiteCopy::OPTION) === false ? 'nothing' : SiteCopy::state();
};
check(
    'the dashboard stores the address of the website',
    has_action('admin_init', [SiteCopy::class, 'adopt_trusted']) !== false &&
        has_action('admin_notices', [SiteCopy::class, 'notice']) !== false,
);
wp_set_current_user(0);
delete_option(SiteCopy::OPTION);
$steps = [$at('https://www.shop.example.test', $adopt), $adopt()];
wp_set_current_user(1);
delete_option(SiteCopy::OPTION);
$steps[] = $at('https://www.shop.example.test', $adopt);
check(
    'a visitor cannot choose it, the address in the database and that of an administrator count',
    $steps === ['nothing', 'live', 'live'],
    $steps,
);
$steps = [
    $at('http://Shop.example.test/', [SiteCopy::class, 'state']),
    $at('https://test.shop.example.test', [SiteCopy::class, 'state']),
    $at('https://shop.example.test/copy', [SiteCopy::class, 'state']),
];
check(
    'https and www do not make another website, a subdomain and a folder do',
    $steps === ['live', 'unknown', 'unknown'],
    $steps,
);
SiteCopy::adopt();
check('a known address is not replaced on its own', SiteCopy::held() && SiteCopy::state() === 'unknown');

// A website that moves
$move = static function (string $address): string {
    update_option('home', $address);
    return SiteCopy::state();
};
$home = (string) get_option('home');
foreach (['a move' => [false], 'a test copy has become the live website' => [true, false]] as $what => $answers) {
    $move('https://dev.example.test');
    delete_option(SiteCopy::OPTION);
    SiteCopy::adopt();
    $steps = [$move('https://www.shop.example.test')];
    array_map([SiteCopy::class, 'answer'], $answers);
    $steps[] = SiteCopy::state();
    $steps[] = $move('https://dev.example.test');
    check(
        "after $what a copy at the former address is asked about again",
        $steps === ['unknown', 'live', 'unknown'] &&
            str_contains(SiteCopy::text(), 'from shop.example.test to dev.example.test'),
        [$steps, SiteCopy::text()],
    );
}
$move($home);
delete_option(SiteCopy::OPTION);
SiteCopy::adopt();
foreach (['https://one.example.test', 'https://two.example.test'] as $address) {
    $at($address, static fn(): bool => SiteCopy::answer(false));
}
$steps = [
    $at('https://one.example.test', [SiteCopy::class, 'state']),
    $at('https://two.example.test', [SiteCopy::class, 'state']),
];
check('a website that runs under two addresses is asked only once for each', $steps === ['live', 'live'], $steps);

// The line about the other plugins
start();
add_filter(
    's_edv_status',
    static fn(array $entries): array => $entries + [
        'other' => ['label' => 'Backup', 'text' => 'fine', 'url' => 'https://example.test/'],
    ],
);
$queries = 0;
$count = static function ($query) use (&$queries) {
    $queries += str_contains((string) $query, 's_edv_mail_') && str_contains((string) $query, 'failure') ? 1 : 0;
    return $query;
};
add_filter('query', $count);
$html = printed([Overview::class, 'line']);
remove_filter('query', $count);
check(
    'the line names the other plugins without asking the log about this one',
    str_contains($html, 'Backup: fine') && !str_contains($html, 'Email:') && $queries === 0,
    [$html, $queries],
);

// Values in wp-config.php that are no text. They stay defined, so these checks come last.
define('S_EDV_MAIL_API_KEY', false);
define('S_EDV_MAIL_USERNAME', null);
$before = Health::problems();
define('S_EDV_MAIL_PASSWORD', 12345678);
check(
    'a password without quotation marks in wp-config.php is reported, an empty value is not',
    Settings::unusable_constants() === ['S_EDV_MAIL_PASSWORD'] &&
        preg_grep('/constants in wp-config.php/', $before) === [] &&
        $problem('cannot be used: S_EDV_MAIL_PASSWORD. .*quotation marks'),
    [$before, Health::problems()],
);

// WordPress ignores a key that is used twice and takes one from the database. The key stays defined as well.
$before = [Vault::key_in_database(), $problem('stored in the database')];
define('SECRET_KEY', AUTH_KEY);
check(
    'keys that come from the database are reported',
    $before === [false, false] && Vault::key_in_database() && $problem('stored in the database'),
    [$before, Health::problems()],
);

finish();
