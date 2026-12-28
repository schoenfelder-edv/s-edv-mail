<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\RemoteChild;
use SchoenfelderEDV\Mail\RemoteDashboard;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;

// The extension belongs to the dashboard of MainWP.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';

// MainWP with three connected websites. Every request goes to this one, and the user may not manage the last one.
$asked = [];
$enabled = true;
add_filter('mainwp_extension_enabled_check', static function () use (&$enabled) {
    return $enabled ? ['key' => 'made-up-key'] : false;
});
add_filter(
    'mainwp_getsites',
    static fn(): array => [
        ['id' => 5, 'name' => 'Example'],
        ['id' => 6, 'name' => '<b>Second</b>'],
        ['id' => 7, 'name' => 'Foreign'],
    ],
);
add_filter(
    'mainwp_currentusercan',
    static fn($allowed, string $what, $which): bool => $what !== 'site' || $which !== 7,
    10,
    3,
);
add_filter(
    'mainwp_fetchurlauthed',
    static function ($file, $key, $site, $what, $post) use (&$asked): array {
        $asked[] = json_decode($post[RemoteChild::REQUEST], true)['command'];
        return apply_filters('mainwp_child_extra_execution', [], wp_slash($post));
    },
    10,
    5,
);
add_filter('wp_doing_ajax', '__return_true');
add_filter(
    'wp_die_ajax_handler',
    static fn(): callable => static function (): void {
        throw new \RuntimeException('end of the request');
    },
);

/**
 * Sends a command to the website as the button does and returns the texts of its row.
 */
function command(string $command): array
{
    $_POST = ['site' => '5', 'command' => $command];
    $_REQUEST['_ajax_nonce'] = wp_create_nonce('s_edv_mail_remote');
    ob_start();
    try {
        RemoteDashboard::run();
    } catch (\RuntimeException $end) {
        return (array) (json_decode((string) ob_get_clean(), true)['data'] ?? []);
    } finally {
        $_POST = $_REQUEST = [];
    }
    return [];
}

/**
 * What this website answers to a command of the dashboard.
 */
function answered(array $request): array
{
    return apply_filters(
        'mainwp_child_extra_execution',
        [],
        wp_slash([RemoteChild::REQUEST => wp_json_encode($request)]),
    )[RemoteChild::ANSWER];
}

/**
 * The page inside the frame of MainWP.
 */
function page(): \DOMXPath
{
    $extension = array_values(
        array_filter(
            (array) apply_filters('mainwp_getextensions', []),
            static fn(array $entry): bool => $entry['plugin'] === PLUGIN_FILE,
        ),
    )[0];
    ob_start();
    call_user_func($extension['callback']);
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . ob_get_clean() . '</body>');
    return new \DOMXPath($document);
}

/**
 * The texts of a table row on this page, from the name of the website on.
 */
function row(\DOMXPath $page, int $site): array
{
    return array_map(
        static fn(\DOMNode $cell): string => $cell->textContent,
        iterator_to_array($page->query("//tbody/tr[td/input[@value='$site']]/td[position() > 1]"), false),
    );
}

/**
 * The data the script gets on this page of the dashboard. Empty if the script is not loaded there.
 */
function script(string $page): array
{
    $GLOBALS['wp_scripts'] = null;
    $_GET = ['page' => $page];
    RemoteDashboard::assets();
    $_GET = [];
    ob_start();
    wp_scripts()->do_items();
    return preg_match(
        '~var sEdvMailRemote = (\{[^\n]*\});.*<script [^>]*/assets/mainwp\.js\?ver=~s',
        (string) ob_get_clean(),
        $found,
    ) === 1
        ? json_decode($found[1], true)
        : [];
}

reset_plugin();
delete_option('s_edv_mail_websites');
wp_set_current_user(1);
Settings::save_setup(service_setup());

$texts = command('options');
check(
    'a website that does not allow it is asked once',
    $asked === ['preview'] && str_starts_with($texts[0] ?? '', 'Not allowed there.'),
    [$asked, $texts],
);
Settings::update(['mainwp' => true]);
$asked = [];
$texts = command('options');
check(
    'the others get the options after the preview',
    $asked === ['preview', 'options'] && str_ends_with($texts[0] ?? '', 'Options transferred'),
    [$asked, $texts],
);
$texts = command('status');
check('a website that sends is shown as on', str_starts_with($texts[0] ?? '', 'Sending is on'), $texts);
update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))]]);
$states = [command('status')[0] ?? ''];
SiteCopy::answer(true);
$states[] = command('status')[0] ?? '';
delete_option(SiteCopy::OPTION);
check(
    'a confirmed test copy is told apart from a website that still has to answer',
    str_starts_with($states[0], 'Emails are held back, possible test copy') &&
        str_starts_with($states[1], 'Marked as a test copy, emails are stopped'),
    $states,
);

// The test email
answer(200, ['id' => 'accepted']);
$texts = command('test');
$sent = json_decode(Run::$requests[0]['body'] ?? '', true);
check(
    'a test email goes to the administrator of the website',
    str_ends_with($texts[0] ?? '', 'Test email accepted') &&
        count(Run::$requests) === 1 &&
        $sent['to'] === [get_option('admin_email')],
    [$texts, Run::$requests],
);
$request = ['command' => 'test', 'id' => wp_generate_uuid4()];
answer(200, ['id' => 'accepted']);
$first = answered($request);
check(
    'a request MainWP repeats sends no second one',
    $first['accepted'] && answered($request) === $first && count(Run::$requests) === 1,
    [$first, Run::$requests],
);
check(
    'the next click does',
    answered(['id' => wp_generate_uuid4()] + $request)['accepted'] && count(Run::$requests) === 2,
    Run::$requests,
);
check(
    'without a valid number of the request nothing is sent',
    answered(['id' => '1'] + $request) === ['state' => 'invalid'] &&
        answered(['command' => 'test']) === ['state' => 'invalid'] &&
        count(Run::$requests) === 2,
    Run::$requests,
);
answer(401, ['message' => 'API key is invalid']);
$texts = command('test');
check('a refused test email is reported as failed', str_ends_with($texts[0] ?? '', 'Test email failed'), $texts);
Settings::update(['enabled' => false]);
answer(200, ['id' => 'accepted']);
$answer = answered(['id' => wp_generate_uuid4()] + $request);
check(
    'with sending off none is sent',
    $answer['state'] === 'ok' && !$answer['accepted'] && Run::$requests === [],
    $answer,
);
Settings::update(['enabled' => true, 'mainwp' => false]);
check(
    'neither is one from a dashboard that is not allowed',
    answered(['id' => wp_generate_uuid4()] + $request) === ['state' => 'locked'] && Run::$requests === [],
    Run::$requests,
);
Settings::update(['mainwp' => true]);

// The page of the extension
$texts = command('status');
$page = page();
check(
    'every website has a row with its last known state',
    row($page, 5) === ['Example', ...$texts] && row($page, 6) === ['<b>Second</b>', 'not checked yet', '', '', ''],
    [row($page, 5), row($page, 6)],
);
check(
    'the script finds the four texts of a row',
    $page->query('//tbody/tr[1]/td[@data-text]')->length === count($texts) && count($texts) === 4,
);
check(
    'a website the user may not manage is not listed',
    row($page, 7) === [] && $page->query('//tbody/tr')->length === 2,
    row($page, 7),
);
$commands = array_map(
    static fn(\DOMNode $button): string => $button->getAttribute('data-command'),
    iterator_to_array($page->query('//button'), false),
);
check(
    'every button has a command the dashboard knows',
    $commands === ['status', 'test', 'options'] &&
        array_filter($commands, static fn(string $command): bool => count(command($command)) !== 4) === [],
    $commands,
);
$asks = array_map(
    static fn(\DOMNode $button): bool => $button->getAttribute('data-question') !== '',
    iterator_to_array($page->query('//button'), false),
);
check('what sends or changes something asks first', $asks === [false, true, true], $asks);

// The script
$data = script('Extensions-S-Edv-Mail');
preg_match_all('/\bconfig\.(\w+)/', (string) file_get_contents(dirname(PLUGIN_FILE) . '/assets/mainwp.js'), $used);
check('the script gets everything it asks for', $used[1] !== [] && array_diff($used[1], array_keys($data)) === [], [
    $used[1],
    $data,
]);
check(
    'its requests reach the dashboard',
    has_action('wp_ajax_' . ($data['action'] ?? '')) &&
        wp_verify_nonce($data['nonce'] ?? '', 's_edv_mail_remote') === 1 &&
        str_ends_with($data['address'] ?? '', '/admin-ajax.php'),
    $data,
);
check('other pages of the dashboard do not load it', script('Extensions-Other') === [] && script('s-edv-mail') === []);

// Without the extension or the right
$enabled = false;
$page = page();
check(
    'if MainWP does not allow the extension, the page says so and shows no website',
    str_contains($page->document->textContent, 'You are not allowed to manage') &&
        $page->query('//table')->length === 0,
    $page->document->textContent,
);
check('then the script is not loaded either', script('Extensions-S-Edv-Mail') === []);
$enabled = true;
wp_set_current_user(0);
check('the same goes for a visitor', page()->query('//table')->length === 0 && script('Extensions-S-Edv-Mail') === []);

// A website is removed from MainWP
wp_set_current_user(1);
$other = [6 => get_option('s_edv_mail_websites')[5]];
update_option('s_edv_mail_websites', get_option('s_edv_mail_websites') + $other);
$before = array_keys(get_option('s_edv_mail_websites'));
do_action('mainwp_delete_site', (object) ['id' => '5']);
check(
    'its last known state goes with it, the others stay',
    $before === [5, 6] && get_option('s_edv_mail_websites') === $other && row(page(), 5)[1] === 'not checked yet',
    [$before, get_option('s_edv_mail_websites')],
);

delete_option('s_edv_mail_websites');

finish();
