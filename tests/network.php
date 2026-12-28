<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use SchoenfelderEDV\Mail\Tests\Network;

/**
 * Lets the plugin believe that this website belongs to a network.
 */
function is_multisite(): bool
{
    return true;
}

/**
 * The websites of the network, a part of them as in WordPress.
 */
function get_sites(array $query): array
{
    $sites = array_filter(
        Network::$sites,
        static fn(object $site): bool => $site->network_id === ($query['network_id'] ?? $site->network_id),
    );
    $sites = array_slice($sites, $query['offset'], $query['number']);
    return ($query['fields'] ?? '') === 'ids'
        ? array_map(static fn(object $site): int => (int) $site->blog_id, $sites)
        : $sites;
}

/**
 * Goes to another website of the network.
 */
function switch_to_blog(int $id): void
{
    Network::$visited[] = $id;
}

/**
 * Goes back to the website before.
 */
function restore_current_blog(): void
{
    array_pop(Network::$visited);
}

/**
 * True until every visit has ended.
 */
function ms_is_switched(): bool
{
    return Network::$visited !== [];
}

/**
 * The network of the current website is always the first one.
 */
function get_site(): object
{
    return (object) ['network_id' => 1];
}

/**
 * True for a plugin that is active on all websites.
 */
function is_plugin_active_for_network(string $file): bool
{
    return isset(Network::$plugins[$file]);
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Admin;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\OptionsPage;
use SchoenfelderEDV\Mail\Settings;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;

// The screens are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

/**
 * The network of this test: its websites with their options, the numbers of the ones visited right now, the plugins that are
 * active everywhere, and the rights of the current user.
 */
final class Network
{
    public static array $sites = [];
    public static array $options = [];
    public static array $visited = [];
    public static array $plugins = [];
    public static array $rights = ['manage_network_options' => true, 'activate_plugins' => true];
}

add_filter('user_has_cap', static fn(array $rights): array => Network::$rights + $rights);
add_filter('pre_site_option_active_sitewide_plugins', static fn(): array => Network::$plugins);
add_filter(
    'pre_option',
    static fn($value, string $name) => Network::$options[end(Network::$visited) ?: 1][$name] ?? $value,
    10,
    2,
);
add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});
add_filter(
    'wp_die_handler',
    static fn(): callable => static function ($message, $title = '', $arguments = []): void {
        throw new \RuntimeException((string) $message, (int) ($arguments['response'] ?? 500));
    },
);

/**
 * Adds a website whose options have these values to a network.
 */
function website(string $name, array $options, int $network = 1): void
{
    $id = count(Network::$sites) + 2;
    Network::$sites[] = (object) [
        'blog_id' => (string) $id,
        'network_id' => $network,
        'domain' => $name . '.example.test',
        'path' => '/',
    ];
    Network::$options[$id] = $options + [
        'siteurl' => "http://$name.example.test",
        'active_plugins' => [plugin_basename(PLUGIN_FILE)],
    ];
}

/**
 * The screen in the dashboard of the network, opened through its entry in the menu.
 */
function screen(array $query = []): \DOMXPath
{
    global $submenu;
    $submenu = [];
    do_action('network_admin_menu');
    $entry = array_values(
        array_filter($submenu['settings.php'] ?? [], static fn(array $entry): bool => current_user_can($entry[1])),
    )[0] ?? ['', '', ''];
    $_GET = ['page' => $entry[2]] + $query;
    ob_start();
    do_action((string) get_plugin_page_hookname($entry[2], 'settings.php'));
    $_GET = [];
    $document = new \DOMDocument();
    // The parser does not know the newer elements of HTML.
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . ob_get_clean() . '</body>');
    libxml_clear_errors();
    return new \DOMXPath($document);
}

/**
 * The texts the screen has at this place, with single spaces.
 */
function texts(\DOMXPath $screen, string $path): array
{
    return array_map(
        static fn(\DOMNode $node): string => trim((string) preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array($screen->query($path), false),
    );
}

/**
 * The values of the form with the defaults, as a browser sends them.
 */
function values(\DOMXPath $screen): array
{
    $values = [];
    foreach ($screen->query('//form//*[starts-with(@name, "s_edv_mail[")]') as $field) {
        $selected = $field->nodeName === 'select' ? $screen->query('.//option[@selected]', $field)->item(0) : $field;
        if ($field->getAttribute('type') !== 'checkbox' || $field->hasAttribute('checked')) {
            $values[substr($field->getAttribute('name'), 11, -1)] =
                $selected === null ? '' : $selected->getAttribute('value');
        }
    }
    return $values;
}

/**
 * Sends the form with the defaults with these values to where its address leads.
 */
function save(\DOMXPath $screen, array $values): string
{
    $form = $screen->query('//form')->item(0);
    parse_str((string) wp_parse_url($form->getAttribute('action'), PHP_URL_QUERY), $query);
    $_REQUEST['_wpnonce'] = $screen->query('.//input[@name="_wpnonce"]', $form)->item(0)->getAttribute('value');
    $_POST = wp_slash(['s_edv_mail' => $values]);
    try {
        do_action('network_admin_edit_' . $query['action']);
    } catch (\RuntimeException $redirect) {
        return $redirect->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }
    return '';
}

/**
 * A screen of the plugin on the website itself.
 */
function own_screen(string $page): string
{
    $_GET = ['page' => $page];
    ob_start();
    Admin::render();
    $_GET = [];
    return (string) ob_get_clean();
}

reset_plugin();
delete_site_option(Settings::NETWORK);
wp_set_current_user(1);

// The websites
$setup = [
    'enabled' => true,
    'mailer' => 'smtp',
    'host' => 'smtp.example.test',
    'auth' => 'none',
    'from' => 'sender@example.test',
];
website('on', [Settings::OPTION => $setup]);
website('incomplete', [Settings::OPTION => ['host' => ''] + $setup]);
website('off', [Settings::OPTION => ['enabled' => false] + $setup]);
website('new', [Settings::OPTION => []]);
website('without', [Settings::OPTION => $setup, 'active_plugins' => []]);
website('moved', [
    Settings::OPTION => $setup,
    's_edv_mail_site' => ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []],
]);
website('foreign', [Settings::OPTION => $setup], 2);
$screen = screen();
$rows = array_map(
    null,
    texts($screen, '//tbody/tr/td[1]'),
    texts($screen, '//tbody/tr/td[2]'),
    texts($screen, '//tbody/tr/td[3]'),
);
check(
    'every website is listed with its own state',
    array_slice($rows, 0, 6) === [
        ['on.example.test/', 'On', '0'],
        ['incomplete.example.test/', 'On, incomplete', '0'],
        ['off.example.test/', 'Off', '0'],
        ['new.example.test/', 'Not set up yet', '0'],
        ['without.example.test/', 'Plugin not active', ''],
        ['moved.example.test/', 'Sending is paused', '0'],
    ],
    $rows,
);
check('those of another network are not', !in_array('foreign.example.test/', array_column($rows, 0), true), $rows);
$links = array_map(
    static fn(\DOMNode $link): string => $link->getAttribute('href'),
    iterator_to_array($screen->query('//tbody/tr/td[1]/a'), false),
);
check(
    'its name leads to its own dashboard',
    $links[0] === 'http://on.example.test/wp-admin/admin.php?page=s-edv-mail-setup' &&
        $links[4] === 'http://without.example.test/wp-admin/plugins.php',
    $links,
);
check('afterwards WordPress is back on the first website', Network::$visited === [], Network::$visited);

// More than one page
$buttons = '//section[1]/a[contains(@class, "button")]';
for ($number = 7; $number <= 50; $number++) {
    website("site$number", [Settings::OPTION => []]);
}
$screen = screen();
check(
    '50 websites fit on one page',
    count(texts($screen, '//section[1]//tbody/tr')) === 50 && texts($screen, $buttons) === [],
    texts($screen, $buttons),
);
website('site51', [Settings::OPTION => []]);
$screen = screen();
check(
    'with more of them a button leads on',
    count(texts($screen, '//section[1]//tbody/tr')) === 50 && texts($screen, $buttons) === ['Next'],
    texts($screen, $buttons),
);
parse_str((string) wp_parse_url($screen->query($buttons)->item(0)->getAttribute('href'), PHP_URL_QUERY), $query);
$screen = screen($query);
check(
    'to the rest of them and back',
    texts($screen, '//section[1]//tbody/tr/td[1]') === ['site51.example.test/'] &&
        texts($screen, $buttons) === ['Previous'] &&
        str_ends_with($screen->query($buttons)->item(0)->getAttribute('href'), 'page=s-edv-mail-setup&paged=1'),
    [$query, texts($screen, $buttons)],
);

// The defaults for all websites
Network::$sites = [];
$screen = screen();
$values = values($screen);
check(
    'without saved defaults the form is empty, except for the usual port',
    $values === [
        'host' => '',
        'pair' => '587-tls',
        'port' => '587',
        'encryption' => 'tls',
        'username' => '',
        'from' => '',
    ],
    $values,
);
$defaults = [
    'host' => 'smtp.example.test',
    'port' => '2525',
    'encryption' => 'ssl',
    'username' => 'o\'neil "x"@example.test',
    'from' => 'sender@example.test',
];
$to = save($screen, $defaults + ['site_admins' => '1']);
$screen = screen();
check(
    'what is saved stands in the form again',
    str_ends_with($to, 'settings.php?page=s-edv-mail-setup') &&
        values($screen) == $defaults + ['pair' => '', 'site_admins' => '1'],
    [$to, values($screen)],
);
check(
    'and applies to the websites',
    Settings::get()['host'] === 'smtp.example.test' && Settings::capability() === 'manage_options',
    Settings::network_defaults(),
);
check(
    'the result is shown once',
    texts($screen, '//div[contains(@class, "notice-success")]') === ['Network defaults saved.'] &&
        texts(screen(), '//div[contains(@class, "notice")]') === [],
    texts($screen, '//div[contains(@class, "notice")]'),
);
check(
    'WordPress leaves it in its place, so it keeps the focus',
    texts($screen, '//div[contains(@class, "notice") and not(contains(@class, " inline "))]') === [],
);
check(
    'after a step back the browser brings no unsaved choices into the form',
    texts($screen, '//form[not(@autocomplete="off")]') === [],
);
save($screen, ['host' => 'no server!'] + $defaults);
$screen = screen();
check(
    'with a mistake nothing changes and the screen says so',
    count(texts($screen, '//div[contains(@class, "notice-error")]')) === 1 &&
        values($screen)['host'] === 'smtp.example.test' &&
        Settings::delegated(),
    values($screen),
);
save($screen, $defaults);
check(
    'the websites can be managed centrally again',
    !Settings::delegated() &&
        !isset(values(screen())['site_admins']) &&
        Settings::capability() === 'manage_network_options',
);
$split = static fn(string $url): string => str_replace('//localhost', '//dashboard.example.test', $url);
add_filter('site_url', $split);
$to = save($screen, $defaults);
remove_filter('site_url', $split);
check(
    'a dashboard under another address stays in the network administration',
    str_ends_with($to, '/settings.php?page=s-edv-mail-setup'),
    $to,
);
screen();

// Another mail plugin that is active in the whole network
Settings::save_setup(service_setup());
$plugins = get_option('active_plugins');
Network::$plugins = ['wp-mail-smtp/wp_mail_smtp.php' => time()];
$html = own_screen(Admin::OPTIONS);
check(
    'a mail plugin of the whole network is not offered to a single website',
    str_contains($html, 'Another mail plugin is active: WP Mail SMTP.') &&
        str_contains($html, 'only be deactivated in the network administration') &&
        !str_contains($html, 's_edv_mail_rivals'),
    $html,
);
update_option('active_plugins', array_merge($plugins, ['fluent-smtp/fluent-smtp.php']));
$html = own_screen(Admin::OPTIONS);
check(
    'one of the website itself still is',
    str_contains($html, 'value="Deactivate FluentSMTP now"') &&
        Admin::deactivatable_rivals() === ['fluent-smtp/fluent-smtp.php' => 'FluentSMTP'],
    Admin::deactivatable_rivals(),
);
update_option('active_plugins', $plugins);

// Without the right
Network::$rights = ['manage_network_options' => false];
$refused = '';
ob_start();
try {
    OptionsPage::network();
} catch (\RuntimeException $ended) {
    $refused = $ended->getCode() . ' ' . $ended->getMessage();
}
ob_end_clean();
check(
    'only network administrators see the screen',
    $refused === '403 You are not allowed to manage the network settings.',
    $refused,
);

// The background tasks of the websites
website('own', []);
website('foreign', [], 2);
$own = array_filter(Network::$sites, static fn(object $site): bool => $site->network_id === 1);
$visited = [];
Lifecycle::sites(static function () use (&$visited): void {
    $visited[] = end(Network::$visited);
});
check(
    'turning the plugin on or off in a network leaves the websites of other networks alone',
    $visited === array_map('intval', array_column($own, 'blog_id')),
    $visited,
);

delete_site_option(Settings::NETWORK);
finish();
