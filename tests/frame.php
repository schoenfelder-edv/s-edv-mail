<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Admin;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Fields;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Help;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\OptionsPage;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\TestMail;
use SchoenfelderEDV\Mail\View;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;
use const SchoenfelderEDV\Mail\VERSION;

// The frame of the screens is only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

/**
 * What a function prints for this query, with the white space between the tags left out.
 */
function printed(callable $function, array $query = []): string
{
    $_GET = $query;
    ob_start();
    $function();
    $_GET = [];
    return (string) preg_replace(['/>\s+/', '/\s+</'], ['>', '<'], (string) ob_get_clean());
}

/**
 * The whole screen with this menu slug.
 */
function screen(string $page, array $query = []): string
{
    return printed([Admin::class, 'render'], ['page' => $page] + $query);
}

/**
 * Runs a form handler with these fields and a valid nonce and returns the address it leads to.
 */
function submit(string $handler, array $fields): string
{
    $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_' . $handler);
    $_POST = wp_slash($fields);
    try {
        Actions::$handler();
    } catch (\RuntimeException $redirect) {
        return $redirect->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
}

/**
 * Uses the switch between the views with these hidden fields and returns the address it leads to.
 */
function switch_view(string $view, array $fields): string
{
    return submit('view', ['view' => $view] + $fields);
}

/**
 * The hidden fields of the form with this action, or an empty array if it is not there.
 */
function hidden(string $action, string $html): array
{
    preg_match_all(
        '~type="hidden" name="(\w+)" value="([^"]*)"~',
        explode('</form>', (string) strstr($html, 'name="action" value="' . $action . '"'))[0],
        $found,
    );
    return array_diff_key(array_combine($found[1], $found[2]), ['_wp_http_referer' => '']);
}

/**
 * The slugs of the plugin the current user sees in the menu while the screen for this query is open.
 */
function menu(array $query = []): array
{
    global $menu, $submenu;
    $menu = $submenu = [];
    $_GET = $query;
    do_action('admin_menu');
    $_GET = [];
    $top = array_filter(
        $menu,
        static fn(array $entry): bool => $entry[2] === Admin::OVERVIEW && current_user_can($entry[1]),
    );
    return $top === [] ? [] : array_column($submenu[Admin::OVERVIEW] ?? $top, 2);
}

/**
 * The tags for stylesheet and script on the screen for this query, and the data the script gets. Both are empty if nothing is
 * loaded there.
 */
function files(array $query): array
{
    $GLOBALS['wp_scripts'] = $GLOBALS['wp_styles'] = null;
    $tags = printed(static function (): void {
        Admin::assets();
        wp_styles()->do_items();
        wp_scripts()->do_items();
    }, $query);
    return [$tags, preg_match('~var sEdvMail = (\{.*\});~', $tags, $data) === 1 ? json_decode($data[1], true) : []];
}

/**
 * Text and colour of the state in the head of every screen.
 */
function pill(): string
{
    preg_match('~<span class="s-edv-mail-pill ([\w-]+)">([^<]*)<~', screen(Admin::OPTIONS), $match);
    return ($match[2] ?? '') . ' ' . ($match[1] ?? '');
}

/**
 * The link of the plugin in the list of plugins.
 */
function plugin_link(): string
{
    return (string) apply_filters('plugin_action_links_' . plugin_basename(\SchoenfelderEDV\Mail\PLUGIN_FILE), [])[0];
}

global $wpdb;

reset_plugin();
wp_set_current_user(1);
delete_user_meta(1, 's_edv_mail_view');

// Before the setup
check(
    'the list of plugins leads to the setup',
    str_contains(plugin_link(), '>Set up<') && str_contains(plugin_link(), 'page=s-edv-mail-setup'),
    plugin_link(),
);
$welcome = [has_action('admin_notices', [Admin::class, 'welcome'])];
// WordPress would look for updates of the plugins.
remove_action('load-plugins.php', 'wp_update_plugins');
do_action('load-plugins.php');
$welcome[] = has_action('admin_notices', [Admin::class, 'welcome']);
$html = printed([Admin::class, 'welcome']);
check(
    'the list of plugins says that nothing is sent yet',
    $welcome === [false, 10] &&
        str_contains($html, 'does not send yet') &&
        str_contains($html, 'page=s-edv-mail-setup'),
    $html,
);
wp_set_current_user(0);
check('users without the right do not see this', printed([Admin::class, 'welcome']) === '');
wp_set_current_user(1);
check('the head says that it is not set up', pill() === 'Not set up yet is-off', pill());
check(
    'the row of the network says it as well',
    str_contains(printed(static fn() => OptionsPage::website('example.test/')), '>Not set up yet<'),
);
check(
    'an incomplete setup does not point to the expert view',
    !str_contains(screen(Admin::SETUP), 'shows more settings'),
);

// State in the head
Settings::save_setup(service_setup());
check(
    'once the setup is saved the list of plugins shows the settings',
    str_contains(plugin_link(), '>Settings<') && printed([Admin::class, 'welcome']) === '',
    plugin_link(),
);
check('without an accepted email the state is open', pill() === 'On, not confirmed yet is-warn', pill());
answer(200, ['id' => 'test-1']);
TestMail::send('reader@example.test');
check('an accepted email confirms the state', pill() === 'Sending is on is-on', pill());
check(
    'the row of the network is on',
    str_contains(printed(static fn() => OptionsPage::website('example.test/')), '"s-edv-mail-badge is-good">On<'),
);
answer(401, ['message' => 'invalid']);
wp_mail('reader@example.test', 'Invoice', 'Text');
check('a failed email changes it', pill() === 'Sending is failing is-bad', pill());
$html = printed(static fn() => OptionsPage::website('example.test/'));
check(
    'the row of the network counts it and leads to the log',
    str_contains($html, 'data-label="Not sent in the last 7 days"') &&
        str_contains($html, 'status=open&#038;days=7">1</a>'),
    $html,
);
check(
    'the name of a website is escaped',
    str_contains(printed(static fn() => OptionsPage::website('<b>x</b>')), '&lt;b&gt;x&lt;/b&gt;'),
);

$stored = get_option(Settings::OPTION);
update_option(Settings::OPTION, ['enabled' => true, 'from' => 'sender@example.test', 'mailer' => 'smtp', 'host' => '']);
check(
    'a setup without a server is failing, not on',
    pill() === 'Sending is failing is-bad' &&
        str_contains(
            printed(static fn() => OptionsPage::website('example.test/')),
            '"s-edv-mail-badge is-bad">On, incomplete<',
        ),
    pill(),
);
update_option(Settings::OPTION, ['enabled' => false] + $stored);
check('a saved setup that is turned off is only off', pill() === 'Sending is off is-off', pill());
update_option(Settings::OPTION, $stored);

// Tabs and views
View::choose(true);
preg_match_all('~<a class="nav-tab[^"]*" href="[^"]*page=([\w-]+)"~', screen(Admin::OVERVIEW), $tabs);
check(
    'the tabs go from the setup to the details',
    $tabs[1] === [
        Admin::OVERVIEW,
        Admin::SETUP,
        Admin::CONNECTIONS,
        Admin::ALERTS,
        Admin::LOG,
        Admin::REPORTS,
        Admin::OPTIONS,
    ],
    $tabs[1],
);
check('the expert view does not name itself', !str_contains(screen(Admin::OPTIONS), 'shows more settings'));
$html = screen(Admin::LOG, ['entry' => '7', 'step' => 'test', 'provider' => 'ionos']);
$form = substr($html, (int) strpos($html, 'value="s_edv_mail_view"'), 900);
check(
    'the switch carries what is open',
    str_contains($form, 'name="entry" value="7"') &&
        str_contains($form, 'name="step" value="test"') &&
        str_contains($form, 'name="provider" value="ionos"'),
    $form,
);

$to = switch_view('simple', ['page' => Admin::CONNECTIONS]);
check(
    'from a screen of the expert view the simple view leads to the overview',
    str_ends_with($to, 'page=s-edv-mail') && View::simple(),
    $to,
);
$notices = Flash::take(1);
check(
    'and says that the settings stay in effect',
    count($notices) === 1 && str_contains($notices[0]['message'], 'stay in effect'),
    $notices,
);
$to = switch_view('expert', ['page' => Admin::LOG, 'entry' => '7']);
check(
    'the open entry stays open',
    str_contains($to, 'page=s-edv-mail-log') && str_contains($to, 'entry=7') && !View::simple(),
    $to,
);
$to = switch_view('simple', ['page' => Admin::SETUP, 'step' => 'sender', 'provider' => 'ionos']);
check(
    'the step of the setup stays open',
    str_contains($to, 'step=sender') && str_contains($to, 'provider=ionos') && Flash::take(1) === [],
    $to,
);
$open = [
    'the filtered list' => ['page' => Admin::LOG, 'status' => 'open', 'days' => '7', 's' => 'Invoice', 'paged' => '2'],
    'a test that belongs to a setup' => ['page' => Admin::OVERVIEW, 'step' => 'test', 'setup' => '1'],
    'the chosen sign-in' => ['page' => Admin::SETUP, 'provider' => 'gmail', 'auth' => 'google'],
];
foreach ($open as $what => $query) {
    preg_match_all(
        '~name="(\w+)" value="([^"]*)"~',
        explode('</form>', (string) strstr(screen($query['page'], $query), 'value="s_edv_mail_view"'))[0],
        $sent,
    );
    $fields = array_intersect_key(array_combine($sent[1], $sent[2]), $query);
    $to = switch_view('expert', $fields);
    parse_str((string) wp_parse_url($to, PHP_URL_QUERY), $kept);
    check("$what stays open when the view changes", $kept == $query, [$fields, $to]);
}
View::choose(false);
foreach (['test', 'sent', 'missing', 'care'] as $step) {
    $to = switch_view('expert', ['page' => Admin::SETUP, 'step' => $step]);
    check(
        "the step $step of the setup goes on in the expert view",
        str_ends_with($to, 'page=s-edv-mail&step=' . $step . '&setup=1#s-edv-mail-now') &&
            str_contains(screen(Admin::OVERVIEW, ['step' => $step, 'setup' => '1']), 'id="s-edv-mail-now"'),
        $to,
    );
}
View::choose(false);
$named = array_map(static fn(string $page): bool => str_contains(screen($page), 'shows more settings'), [
    Admin::OVERVIEW,
    Admin::SETUP,
    Admin::ALERTS,
    Admin::LOG,
    Admin::OPTIONS,
]);
check(
    'the simple view names the expert view on the complete setup and the options',
    $named === [false, true, false, false, true],
    $named,
);
check(
    'but not in the middle of the setup',
    !str_contains(screen(Admin::SETUP, ['step' => 'test']), 'shows more settings'),
);

// Menu
View::choose(true);
check('the menu has the same entries as the tabs', menu() === $tabs[1], menu());
$opened = array_map(
    static fn(string $page): string => printed(
        static fn() => do_action((string) get_plugin_page_hookname($page, Admin::OVERVIEW)),
        ['page' => $page],
    ),
    $tabs[1],
);
$right = array_filter(
    $opened,
    static fn(string $html, int $number): bool => substr_count($html, '<div class="wrap s-edv-mail">') === 1 &&
        str_contains($html, 'page=' . $tabs[1][$number] . '" aria-current="page"'),
    ARRAY_FILTER_USE_BOTH,
);
check('every entry opens its screen', count($right) === count($tabs[1]), $opened);
View::choose(false);
check(
    'the simple view leaves out two of them',
    menu() === [Admin::OVERVIEW, Admin::SETUP, Admin::ALERTS, Admin::LOG, Admin::OPTIONS],
    menu(),
);
$open = menu(['page' => Admin::CONNECTIONS]);
check(
    'but not the one that is open, otherwise WordPress would refuse it',
    $open === [Admin::OVERVIEW, Admin::SETUP, Admin::CONNECTIONS, Admin::ALERTS, Admin::LOG, Admin::OPTIONS],
    $open,
);
wp_set_current_user(0);
check('users without the right see no menu', menu() === []);
wp_set_current_user(1);

// Help with one button that leads on
$places = [
    'setup' => 'page=s-edv-mail-setup&step=sender#s-edv-mail-now',
    'connections' => 'page=s-edv-mail-connections',
    'limit' => 'page=s-edv-mail-options#s-edv-mail-limit',
    'archive' => 'page=s-edv-mail-options',
    'blocked' => 'page=s-edv-mail-log#s-edv-mail-blocked',
    'dns' => 'page=s-edv-mail#s-edv-mail-dns',
    'alerts' => 'page=s-edv-mail-alerts',
];
check('without a blocked address no button leads to them', Admin::place('blocked') === []);
Blocked::bounce(newest(), 'reader@example.test', 'No such user');
foreach ($places as $place => $address) {
    $html = printed(static fn() => Admin::help(['title' => 'Title', 'steps' => ['First'], 'place' => $place]));
    check(
        "the help for $place has one button",
        substr_count($html, 'class="button"') === 1 &&
            str_ends_with(Admin::place($place)[0], $address) &&
            Admin::place($place)[1] !== '',
        [$html, Admin::place($place)],
    );
}
check(
    'a help without a place has no button',
    !str_contains(printed(static fn() => Admin::help(['title' => 'Title'])), 'button'),
);
check(
    'neither has one with an unknown place',
    Admin::place('elsewhere') === [] &&
        !str_contains(printed(static fn() => Admin::help(['title' => 'Title', 'place' => 'elsewhere'])), 'button'),
);
View::choose(true);
check(
    'in the expert view the setup opens at its first field',
    str_ends_with(Admin::place('setup')[0], 'page=s-edv-mail-setup#s-edv-mail-s_edv_mail-mailer') &&
        str_contains(screen(Admin::SETUP), 'id="s-edv-mail-s_edv_mail-mailer"'),
    Admin::place('setup'),
);
check(
    'the help about the queue names the limit in effect',
    str_contains(
        printed(static fn() => Help::button('queue')),
        number_format_i18n(Queue::source_limit()) . ' emails waiting',
    ),
);

// Cards and fields
$html = printed(static function (): void {
    Fields::fold_open('Limit', 'Only for few websites.', 'queue', false, 'Off', 's-edv-mail-limit');
    echo 'inside';
    Fields::fold_close();
});
check(
    'a folded card shows its state in the head',
    str_starts_with(
        $html,
        '<details class="s-edv-mail-card" id="s-edv-mail-limit"><summary><h2>Limit</h2><span class="s-edv-mail-state">Off</span></summary>',
    ) && str_ends_with($html, 'inside</details>'),
    $html,
);
check('its help is not inside the head', strpos($html, '<button') > strpos($html, '</summary>'), $html);
$html = printed(static fn() => Fields::fold_open('<b>', '', '', true, '<i>', '', true));
check(
    'it can be open and mark a problem',
    $html ===
        '<details class="s-edv-mail-card" open><summary><h2>&lt;b&gt;</h2><span class="s-edv-mail-state is-bad">&lt;i&gt;</span></summary>',
    $html,
);
$html = printed(static fn() => Fields::card_open('Queue', '', 'queue'));
check('the help of a card stands beside its heading', strpos($html, '</h2>') < strpos($html, '<button'), $html);
$box = static fn(array $more): string => printed(
    static fn() => Fields::checkbox('s_edv_mail[keep_failed]', 'Keep', 'Keep it', false, $more),
);
check(
    'a box can send that it was cleared',
    str_contains($box(['always' => true]), '<input type="hidden" name="s_edv_mail[keep_failed]" value="">') &&
        !str_contains($box([]), 'type="hidden"'),
    $box(['always' => true]),
);

$html = printed(
    static fn() => Fields::text('s_edv_mail[host]', 'Server', '', ['help' => 'queue', 'description' => 'Text <b>']),
);
$id = preg_match('~<input[^>]* aria-describedby="([^"]+)"~', $html, $described) === 1 ? $described[1] : 'missing';
check(
    'a screen reader reads the text below a field with it',
    str_contains($html, '<p class="description" id="' . $id . '">Text &lt;b&gt;</p>'),
    $html,
);
check(
    'the help of a field stands beside its name',
    str_contains(explode('</th>', explode('</label>', $html)[1])[0], '<button'),
    $html,
);
$html = printed(static fn() => Fields::text('s_edv_mail[host]', 'Server', ''));
check(
    'a field without both has neither',
    !str_contains($html, 'aria-describedby') && !str_contains($html, '<button') && !str_contains($html, '<p'),
    $html,
);
$html = printed(static fn() => Fields::note('Note <b>', 'Text <b>', 's-edv-mail-if-smtp'));
check(
    'a note is a row that belongs to one kind of sending',
    str_starts_with($html, '<tr class="s-edv-mail-if-smtp">') &&
        str_contains($html, 'Note &lt;b&gt;') &&
        str_contains($html, 'Text &lt;b&gt;') &&
        str_ends_with($html, '</tr>'),
    $html,
);
$html = printed(static fn() => Fields::info('<b>', '<i>', 'is-bad', 's-edv-mail-if-smtp'));
check(
    'a row can show a text as a badge and belong to one kind of sending',
    $html ===
        '<tr class="s-edv-mail-if-smtp"><th scope="row">&lt;b&gt;</th><td><span class="s-edv-mail-badge is-bad">&lt;i&gt;</span></td></tr>',
    $html,
);
$html = printed(static fn() => Fields::info('Server', '<i>'));
check('or only the text', str_ends_with($html, '<th scope="row">Server</th><td>&lt;i&gt;</td></tr>'), $html);
$html = printed(static fn() => Fields::form_open('s_edv_mail_save', 's_edv_mail_save'));
check(
    'after a step back the browser brings no unsaved choices into a form',
    preg_match('/<form [^>]*autocomplete="off"/', $html) === 1,
    $html,
);

// Notices
Admin::notice('success', 'Saved <b>');
$html = screen(Admin::OPTIONS);
check(
    'a notice can take the focus and is escaped',
    str_contains($html, 's-edv-mail-flash') &&
        str_contains($html, 'tabindex="-1"') &&
        str_contains($html, 'Saved &lt;b&gt;'),
);

// Stylesheet and script
check(
    'other screens load nothing',
    files([])[0] === '' && files(['page' => 'other-plugin'])[0] === '',
    files(['page' => 'other-plugin']),
);
[$tags, $data] = files(['page' => Admin::LOG]);
$addresses = array_map(
    static fn(string $file): string => plugins_url("assets/$file", PLUGIN_FILE) .
        '?ver=' .
        VERSION .
        '.' .
        filemtime(dirname(PLUGIN_FILE) . "/assets/$file"),
    ['admin.css', 'admin.js'],
);
check(
    'a changed file gets a new address, also with the same version',
    str_contains($tags, $addresses[0]) && str_contains($tags, $addresses[1]),
    [$addresses, $tags],
);
preg_match_all('/\bconfig\.(\w+)/', (string) file_get_contents(dirname(PLUGIN_FILE) . '/assets/admin.js'), $used);
check('the script gets everything it asks for', $used[1] !== [] && array_diff($used[1], array_keys($data)) === [], [
    $used[1],
    array_keys($data),
]);

// What a shorter storage time deletes
reset_plugin();
Settings::save_setup(service_setup());
Settings::update(['retention' => 60, 'queue' => true]);
// The last one is past the storage time already, but not deleted yet.
foreach ([10, 20, 40, 70] as $days) {
    Log::record(
        ['to' => 'reader@example.test', 'subject' => 'Invoice', 'message' => 'Text', 'headers' => []],
        '',
        null,
        ['sensitive' => false],
    );
    $wpdb->update(
        Log::table(),
        ['created_at' => gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)],
        ['id' => newest()],
    );
}
wp_mail('reader@example.test', 'Waiting', 'Text');
$wpdb->query(
    $wpdb->prepare(
        'UPDATE %i SET created_at = %s',
        Queue::table(),
        gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS),
    ),
);
$lost = files(['page' => Admin::OPTIONS])[1]['lost'] ?? [];
check(
    'the options ask before a shorter storage time deletes something',
    array_keys($lost) === [7, 14, 30] &&
        str_contains($lost[7]['question'], '4 entries of the email log are deleted') &&
        str_contains($lost[7]['question'], '1 waiting email is deleted') &&
        (int) $lost[7]['count'] === 1 &&
        str_contains($lost[14]['question'], '3 entries') &&
        str_contains($lost[30]['question'], '2 entries') &&
        !str_contains($lost[30]['question'], 'waiting') &&
        $lost[30]['count'] === '',
    $lost,
);
check('the other screens do not count this', (files(['page' => Admin::LOG])[1]['lost'] ?? null) === []);

// Other mail plugins
reset_plugin();
update_option('postman_options', [
    'transport_type' => 'smtp',
    'hostname' => 'smtp.example.test',
    'port' => 587,
    'enc_type' => 'tls',
    'auth_type' => 'login',
    'basic_auth_username' => 'user@example.test',
    'sender_email' => '',
]);
$html = screen(Admin::SETUP);
delete_option('postman_options');
check(
    'the offer to import a connection marks what is missing',
    str_contains($html, '<td>smtp.example.test:587 · STARTTLS (usually port 587)</td>') &&
        str_contains($html, '"s-edv-mail-badge is-bad">missing<') &&
        str_contains($html, '"s-edv-mail-badge is-bad">cannot be read'),
    $html,
);
Settings::save_setup(service_setup());
$plugins = get_option('active_plugins');
update_option(
    'active_plugins',
    array_merge($plugins, ['wp-mail-smtp/wp_mail_smtp.php', 'fluent-smtp/fluent-smtp.php']),
);
$may = false;
add_filter('user_has_cap', static function (array $rights) use (&$may): array {
    return ['activate_plugins' => $may] + $rights;
});
$html = screen(Admin::LOG, ['entry' => '7']);
check(
    'users who may not deactivate plugins get no button for it',
    str_contains($html, 'Another mail plugin is active: WP Mail SMTP, FluentSMTP.') &&
        !str_contains($html, 's_edv_mail_rivals'),
    $html,
);
$may = true;
$html = screen(Admin::LOG, ['entry' => '7']);
check(
    'the others can deactivate them right there',
    str_contains($html, 'value="Deactivate WP Mail SMTP, FluentSMTP now"'),
    $html,
);
Admin::notice('success', 'Saved');
$notices = screen(Admin::LOG);
preg_match_all('/class="notice ([^"]*)"/', $notices, $classes);
check(
    'WordPress leaves the result of a form above such a warning, so it keeps the focus',
    str_contains((string) strstr($notices, '<p>Saved</p>'), 'Another mail plugin is active') &&
        preg_grep('/\binline\b/', $classes[1], PREG_GREP_INVERT) === [],
    $classes[1],
);
$to = submit('rivals', hidden('s_edv_mail_rivals', $html));
check(
    'this ends only the other mail plugins',
    get_option('active_plugins') === $plugins &&
        !str_contains(screen(Admin::OVERVIEW), 'Another mail plugin is active'),
    get_option('active_plugins'),
);
check('and goes on where the button was', str_ends_with($to, 'page=s-edv-mail-log&entry=7'), $to);

// The question whether this website is a test copy
$notice = [SiteCopy::class, 'notice'];
check('the live website is not asked', printed($notice) === '');
update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))]]);
$html = printed($notice);
check(
    'after a change of the address every screen asks',
    str_contains($html, 'has changed from former.example.test to ') &&
        str_contains($html, 'value="copy"') &&
        str_contains($html, 'value="live"'),
    $html,
);
wp_set_current_user(0);
check('but only those who can answer', printed($notice) === '');
wp_set_current_user(1);
Settings::update(['enabled' => false]);
check('with sending off nobody is asked', printed($notice) === '');
Settings::update(['enabled' => true]);
wp_mail('reader@example.test', 'Waiting', 'Text');
$html = printed($notice);
check(
    'the answer names the emails it deletes',
    str_contains($html, '>This is a test copy, delete 1 waiting email<'),
    $html,
);
submit('site', ['answer' => 'copy'] + hidden('s_edv_mail_site', $html));
check('one click is enough for it', SiteCopy::state() === 'copy' && Queue::waiting() === 0, SiteCopy::state());
Settings::update(['enabled' => false]);
check(
    'a known test copy is only named on the screens of the plugin, also with sending off',
    printed($notice) === '' &&
        printed($notice, ['page' => 'other-plugin']) === '' &&
        str_contains(printed($notice, ['page' => Admin::LOG]), 'is marked as a test copy'),
);
$html = printed($notice, ['page' => Admin::LOG]);
check(
    'there it can only become the live website',
    str_contains($html, '>This is the live website<') && !str_contains($html, 'value="copy"'),
    $html,
);

delete_user_meta(1, 's_edv_mail_view');
reset_plugin();
finish();
