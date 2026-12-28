<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 *
 * Runs twice: with the single website of the tests, and in a process of its own that makes it a network for this one run.
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Lifecycle;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Tracking;

use const SchoenfelderEDV\Mail\CRON;
use const SchoenfelderEDV\Mail\INTERVAL;
use const SchoenfelderEDV\Mail\PLUGIN_FILE;

const NETWORK = 'network';

// Plugins are activated in the dashboard.
define('WP_ADMIN', true);
if (($argv[1] ?? '') === NETWORK) {
    // WordPress applies this filter once the database is connected and before it asks whether it is a network.
    $wp_filter['enable_loading_object_cache_dropin'][10][] = [
        'function' => __NAMESPACE__ . '\\become_network',
        'accepted_args' => 1,
    ];
    $current_site = (object) ['id' => 1, 'domain' => 'localhost', 'path' => '/', 'blog_id' => 1];
    $current_blog = (object) ['blog_id' => 1, 'site_id' => 1, 'domain' => 'localhost', 'path' => '/'];
}
require __DIR__ . '/bootstrap.php';

if (is_multisite() && ($argv[1] ?? '') !== NETWORK) {
    echo "Skipped: this WordPress is a network, and the test would delete its websites.\n";
    exit(0);
}

/**
 * Makes this process a network with one website and creates the tables WordPress needs for it. Returns its argument. Ends the
 * test where it would meet the tables of a real network.
 */
function become_network($unchanged)
{
    global $wpdb;
    if (is_multisite() || wp_get_environment_type() !== 'local') {
        exit(1);
    }
    define('MULTISITE', true);
    define('SUBDOMAIN_INSTALL', false);
    $wpdb->set_prefix($wpdb->base_prefix);
    leave_network();
    require_once ABSPATH . 'wp-admin/includes/schema.php';
    foreach (array_filter(array_map('trim', explode(';', wp_get_db_schema('ms_global')))) as $table) {
        $wpdb->query($table);
    }
    $wpdb->insert($wpdb->site, ['id' => 1, 'domain' => 'localhost', 'path' => '/']);
    $wpdb->insert($wpdb->blogs, ['blog_id' => 1, 'site_id' => 1, 'domain' => 'localhost', 'path' => '/']);
    return $unchanged;
}

/**
 * Drops the tables that only a network has.
 */
function leave_network(): void
{
    global $wpdb;
    foreach ($wpdb->tables('ms_global') as $table) {
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
    }
}

/**
 * Adds a website to the network and returns its number.
 */
function add_website(string $path): int
{
    $site = wp_insert_site(['domain' => 'localhost', 'path' => $path, 'network_id' => 1]);
    return is_int($site) ? $site : 0;
}

/**
 * Tables of the plugin on a website, without its prefix.
 */
function tables(int $site = 1): array
{
    global $wpdb;
    $prefix = $wpdb->get_blog_prefix($site);
    return array_values(array_filter(Lifecycle::TABLES, static fn(string $name): bool => Log::exists($prefix . $name)));
}

/**
 * How often the background task is scheduled on the current website.
 */
function schedules(): int
{
    return count(array_filter(_get_cron_array(), static fn(array $hooks): bool => isset($hooks[CRON])));
}

/**
 * The same for another website of the network.
 */
function schedules_on(int $site): int
{
    switch_to_blog($site);
    try {
        return schedules();
    } finally {
        restore_current_blog();
    }
}

/**
 * What the plugin has stored on the current website: its tables, the names of its options and how often its background task
 * is scheduled.
 */
function stored(): array
{
    global $wpdb;
    $options = $wpdb->get_col(
        $wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s',
            $wpdb->options,
            '%' . $wpdb->esc_like('s_edv_mail_') . '%',
        ),
    );
    return [tables(get_current_blog_id()), $options, schedules()];
}

/**
 * Activates or deactivates the plugin through the hooks WordPress uses. WP-CLI passes null if nobody asked for the network.
 */
function switch_plugin(string $action, ?bool $network): void
{
    do_action($action . '_' . plugin_basename(PLUGIN_FILE), $network);
}

/**
 * Starts over with a mail service that accepts every email.
 */
function start(): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::save_options(['retention' => 30, 'rate_period' => 'hour']);
    answer(200, ['id' => 'accepted']);
}

/**
 * Adds an entry to the log that was created this many days ago.
 */
function entry(int $days, string $failure = ''): void
{
    global $wpdb;
    Log::record(['to' => 'a@example.test', 'subject' => "Day $days"], $failure);
    $wpdb->update(
        Log::table(),
        ['created_at' => gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)],
        ['id' => newest()],
    );
}

/**
 * Subjects in the log, oldest entry first.
 */
function subjects(): array
{
    global $wpdb;
    return $wpdb->get_col($wpdb->prepare('SELECT subject FROM %i ORDER BY id', Log::table()));
}

/**
 * One old and one failed email in the log, a waiting one, and a Monday with a weekly report that is due.
 */
function busy_website(): void
{
    start();
    Alerts::save(['webhook_url' => 'https://example.com/hook']);
    Settings::update(['queue' => true, 'summary_to' => 'owner@example.test']);
    delete_option('s_edv_mail_last_summary');
    delete_option('s_edv_mail_summary_attempt');
    delete_option(Lifecycle::HEARTBEAT);
    entry(31);
    entry(1, 'authentication');
    wp_mail('a@example.test', 'Waiting', 'Text');
    // The report itself would only wait for the next run otherwise.
    Settings::update(['queue' => false]);
}

global $wpdb;

if (is_multisite()) {
    // WordPress looks for the roles of a website before it has tables, and prints the error of the database.
    $wpdb->suppress_errors(true);

    // Every website of a large network
    for ($number = 1; $number <= 120; ++$number) {
        $wpdb->insert($wpdb->blogs, ['site_id' => 1, 'domain' => 'localhost', 'path' => "/$number/"]);
    }
    $visited = [];
    Lifecycle::sites(static function () use (&$visited): void {
        $visited[] = get_current_blog_id();
    });
    check(
        'a task runs once on every website of a network, also with more than 100 of them',
        count($visited) === 121 && count(array_unique($visited)) === 121,
        $visited,
    );
    check('afterwards WordPress is back on the first website', get_current_blog_id() === 1 && !ms_is_switched());
    try {
        Lifecycle::sites(static function (): void {
            throw new \RuntimeException('Broken');
        });
        $stopped = false;
    } catch (\RuntimeException $error) {
        $stopped = true;
    }
    check('also after a task that breaks off', $stopped && !ms_is_switched());
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE blog_id > 1', $wpdb->blogs));
    wp_cache_flush();

    // New websites
    $first = add_website('/first/');
    check(
        'a new website gets nothing while the plugin is only active on another one',
        $first > 1 && tables($first) === [] && schedules_on($first) === 0,
        tables($first),
    );
    update_network_option(1, 'active_sitewide_plugins', [plugin_basename(PLUGIN_FILE) => time()]);
    switch_to_blog($first + 1);
    Log::install();
    $wpdb->insert(Log::table(), [
        'created_at' => gmdate('Y-m-d H:i:s'),
        'recipients' => 'a@example.test',
        'subject' => 'Left behind',
        'details' => '{}',
    ]);
    restore_current_blog();
    $second = add_website('/second/');
    check(
        'with the plugin active in the whole network it gets the tables and the maintenance task',
        $second === $first + 1 && tables($second) === Lifecycle::TABLES && schedules_on($second) === 1,
        tables($second),
    );
    switch_to_blog($second);
    $found = subjects();
    restore_current_blog();
    check('it does not start with the emails of an earlier website with the same number', $found === [], $found);
    check('WordPress is back on the first website after that', get_current_blog_id() === 1 && !ms_is_switched());

    // Activation and deactivation
    switch_plugin('activate', false);
    check(
        'an activation for one website leaves the others alone',
        tables() === Lifecycle::TABLES && schedules() === 1 && tables($first) === [],
    );
    switch_plugin('activate', true);
    check(
        'one for the network sets up every website',
        tables($first) === Lifecycle::TABLES &&
            [schedules(), schedules_on($first), schedules_on($second)] === [1, 1, 1],
        tables($first),
    );
    switch_plugin('deactivate', false);
    check(
        'a deactivation on one website stops only its maintenance task',
        [schedules(), schedules_on($first), schedules_on($second)] === [0, 1, 1],
    );
    switch_plugin('deactivate', true);
    check(
        'one for the network stops all of them and keeps the data',
        [schedules(), schedules_on($first), schedules_on($second)] === [0, 0, 0] &&
            tables($first) === Lifecycle::TABLES,
    );

    // Deleted websites
    wp_delete_site($second);
    check(
        'a deleted website takes its emails with it',
        tables($second) === [] && !Log::exists($wpdb->get_blog_prefix($second) . 'posts'),
        tables($second),
    );
    check('those of the other websites stay', tables() === Lifecycle::TABLES && tables($first) === Lifecycle::TABLES);

    // Deleting the plugin
    switch_plugin('activate', true);
    update_network_option(1, Settings::NETWORK, ['from' => 'network@example.test']);
    switch_to_blog($first);
    Settings::save_setup(service_setup());
    $before = [stored()];
    restore_current_blog();
    $before[] = stored();
    $forgotten = $wpdb->base_prefix . '99_s_edv_mail_log';
    $wpdb->query($wpdb->prepare('CREATE TABLE %i (id int)', $forgotten));
    define('WP_UNINSTALL_PLUGIN', plugin_basename(PLUGIN_FILE));
    require dirname(__DIR__) . '/uninstall.php';
    switch_to_blog($first);
    $after = [stored()];
    restore_current_blog();
    $after[] = stored();
    check(
        'deleting the plugin clears every website of the network',
        array_filter(array_merge(...$before)) === array_merge(...$before) && $after === [[[], [], 0], [[], [], 0]],
        [$before, $after],
    );
    check(
        'it also removes the defaults of the network',
        get_network_option(1, Settings::NETWORK) === false,
        get_network_option(1, Settings::NETWORK),
    );
    // Only a database that lists tables by a pattern finds those of a website that is not part of the network any more.
    if ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix) . '%')) !== []) {
        check('it finds the tables of a website that was deleted earlier', !Log::exists($forgotten));
    }
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $forgotten));

    wp_delete_site($first);
    leave_network();
    switch_plugin('activate', false);
    finish();
}

// The background task
add_filter('wp_date', static fn($date, $format) => $format === 'N' ? '1' : $date, 10, 2);
busy_website();
update_option(Log::CLEANUP, 0);
$old = gmdate('Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS);
$new = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
foreach ([1000001 => $old, 1000002 => $new] as $id => $time) {
    Tracking::save($id, $time, ["token-$id", 'a@example.test']);
    $wpdb->insert(Delivery::table(), [
        'id' => $id,
        'correlation' => hash('sha256', (string) $id),
        'created_at' => $time,
    ]);
}
update_option('s_edv_mail_released', ['old' => $old, 'new' => $new], false);
do_action(CRON);
$emails = array_filter(
    array_map(
        static fn(array $request): string => (string) (json_decode($request['body'], true)['subject'] ?? ''),
        Run::$requests,
    ),
);
check(
    'the maintenance task sends the waiting email and then the weekly report',
    array_values($emails) === ['Waiting', 'Mail by Schönfelder EDV weekly report'] && Queue::waiting() === 0,
    Run::$requests,
);
check(
    'it reports the failed email',
    array_column(Run::$requests, 'url')[0] === 'https://example.com/hook' &&
        Log::pending(array_sum(Alerts::channels())) === [],
    Run::$requests,
);
check(
    'it deletes what is past the storage time and nothing else',
    array_slice(subjects(), 0, 2) === ['Day 1', 'Waiting'],
    subjects(),
);
$left = static fn(string $table): array => array_map(
    'intval',
    $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE id > 1000000 ORDER BY id', $table)),
);
check(
    'the same goes for the signals, the feedback and the released addresses',
    $left(Tracking::table()) === [1000002] &&
        $left(Delivery::table()) === [1000002] &&
        get_option('s_edv_mail_released') === ['new' => $new],
    [$left(Tracking::table()), $left(Delivery::table()), get_option('s_edv_mail_released')],
);
check('it notes that it is running', Lifecycle::running());
check(
    'it goes on with the change of entries of the first version',
    (int) get_option(Log::CLEANUP) > 0,
    get_option(Log::CLEANUP),
);
delete_option(Log::CLEANUP);

busy_website();
update_option('s_edv_mail_site', ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
do_action(CRON);
check(
    'on a website that may be a test copy it sends nothing at all',
    Run::$requests === [] && Queue::waiting() === 1 && count(Log::pending(array_sum(Alerts::channels()))) === 1,
    Run::$requests,
);
check('but it still deletes old entries', subjects() === ['Day 1'] && Lifecycle::running(), subjects());

// An update. The former version is still running then: it loads PHPMailer and of the new files only the one of the mailer.
$update = proc_open(
    [
        PHP_BINARY,
        '-r',
        'define("ABSPATH", "/"); foreach (array_slice($argv, 1) as $file) { require $file; } echo "loaded";',
        ABSPATH . WPINC . '/PHPMailer/PHPMailer.php',
        ABSPATH . WPINC . '/PHPMailer/SMTP.php',
        dirname(__DIR__) . '/includes/mailer.php',
    ],
    [1 => ['pipe', 'w']],
    $pipes,
);
$output = (string) stream_get_contents($pipes[1]);
check('the file of the mailer brings its parts along', $output === 'loaded', $output);

// Activation and deactivation
start();
entry(1);
switch_plugin('deactivate', false);
check(
    'a deactivation stops the maintenance task',
    schedules() === 0 && has_action('deactivate_' . plugin_basename(PLUGIN_FILE)) !== false,
);
check('it keeps the settings and the log', Settings::enabled() && subjects() === ['Day 1'], subjects());
$wpdb->query($wpdb->prepare('DROP TABLE %i', Tracking::table()));
delete_option(Lifecycle::HEARTBEAT);
switch_plugin('activate', null);
check(
    'an activation creates the missing table and starts the maintenance task',
    tables() === Lifecycle::TABLES && schedules() === 1,
    tables(),
);
check(
    'it runs every minute',
    wp_get_schedule(CRON) === INTERVAL && wp_get_schedules()[INTERVAL]['interval'] === MINUTE_IN_SECONDS,
);
check('it does not count as standing still before its first run', Lifecycle::running());
wp_clear_scheduled_hook(CRON);
wp_schedule_event(time() - MINUTE_IN_SECONDS, INTERVAL, CRON);
switch_plugin('activate', false);
check(
    'a second activation neither schedules it twice nor touches the log',
    schedules() === 1 && subjects() === ['Day 1'],
    [schedules(), subjects()],
);
$runs = 0;
Lifecycle::sites(static function () use (&$runs): void {
    ++$runs;
});
check('without a network a task for every website runs once', $runs === 1, $runs);

// A table the database does not create
$wpdb->query($wpdb->prepare('DROP TABLE %i', Tracking::table()));
delete_option(Lifecycle::SCHEMA);
$refused = 0;
$refuse = static function ($query) use (&$refused) {
    if (!str_starts_with(ltrim((string) $query), 'CREATE TABLE')) {
        return $query;
    }
    ++$refused;
    return 'SELECT id FROM missing_table';
};
add_filter('query', $refuse);
$wpdb->suppress_errors(true);
Lifecycle::ensure();
$attempts = $refused;
Lifecycle::ensure();
$wpdb->suppress_errors(false);
remove_filter('query', $refuse);
check(
    'a table the database refuses is not tried again with the next page view',
    $attempts > 0 && $refused === $attempts && get_option(Lifecycle::SCHEMA) === false,
    [$attempts, $refused],
);
delete_transient('s_edv_mail_install_retry');
Lifecycle::ensure();
check(
    'after the pause it is',
    tables() === Lifecycle::TABLES && (int) get_option(Lifecycle::SCHEMA) === Lifecycle::VERSION,
    tables(),
);

// What the dashboard repairs
wp_clear_scheduled_hook(CRON);
Lifecycle::ensure();
check('a lost maintenance task is scheduled again', schedules() === 1);
update_option(Lifecycle::SCHEMA, 1);
Lifecycle::ensure();
check(
    'entries of the first version are noted for the change to the current form',
    (int) get_option(Lifecycle::SCHEMA) === Lifecycle::VERSION && get_option(Log::CLEANUP) !== false,
);
delete_option(Log::CLEANUP);
start();
update_option(Lifecycle::HEARTBEAT, time() - 2 * DAY_IN_SECONDS);
entry(31);
Lifecycle::ensure();
check(
    'old entries are deleted although the maintenance task stands still',
    subjects() === [] && !Lifecycle::running(),
    subjects(),
);
entry(31);
Lifecycle::ensure();
check('but not with every page view', subjects() === ['Day 31'], subjects());
update_option(Lifecycle::HEARTBEAT, time());

// Deleting the plugin
start();
update_user_meta(1, 's_edv_mail_view', 'expert');
set_transient('s_edv_mail_flash_1', 'Notice', HOUR_IN_SECONDS);
set_transient('other_plugin', 'kept', HOUR_IN_SECONDS);
$before = stored();
define('WP_UNINSTALL_PLUGIN', plugin_basename(PLUGIN_FILE));
require dirname(__DIR__) . '/uninstall.php';
check(
    'deleting the plugin removes everything it has stored',
    array_filter($before) === $before && stored() === [[], [], 0] && get_user_meta(1, 's_edv_mail_view') === [],
    [$before, stored()],
);
check(
    'and nothing else',
    get_transient('other_plugin') === 'kept' && get_userdata(1) !== false && get_option('home') !== false,
);
delete_transient('other_plugin');
switch_plugin('activate', false);

$network = proc_open(
    [
        PHP_BINARY,
        '-d',
        'display_errors=1',
        '-d',
        'error_reporting=-1',
        '-d',
        'sendmail_path=/bin/false',
        __FILE__,
        NETWORK,
    ],
    [1 => ['pipe', 'w'], 2 => STDERR],
    $pipes,
);
$output = (string) stream_get_contents($pipes[1]);
echo $output;
// A process that ends early can report success as well, but not the number of its checks.
check(
    'all checks in a network have passed',
    proc_close($network) === 0 && preg_match('/^[1-9]\d* passed, 0 failed$/m', $output) === 1,
);

finish();
