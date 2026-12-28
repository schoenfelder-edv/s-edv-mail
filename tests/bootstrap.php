<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Transport;

if (PHP_SAPI !== 'cli') {
    exit;
}
if (ini_get('sendmail_path') !== '/bin/false') {
    fwrite(
        STDERR,
        "Start the tests with tests/run.sh. It takes the mail program away from PHP, so no email can leave.\n",
    );
    exit(1);
}

// The background task would run in a process of its own, past the prepared answers below.
define('DISABLE_WP_CRON', true);

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

/**
 * What the running test has found so far, the answer for the next requests to a mail service and the requests made.
 */
final class Run
{
    public static int $passed = 0;
    public static int $failed = 0;
    public static array $warnings = [];
    public static $answer = null;
    public static array $requests = [];
}

set_error_handler(static function (int $level, string $text, string $file, int $line): bool {
    // An error silenced with @ is not reported by PHP either.
    if (str_contains($file, 's-edv-mail') && (error_reporting() & $level) !== 0) {
        Run::$warnings[] = "$text in $file:$line";
    }
    return false;
});

// Every test has a folder of its own for its files, so it touches no file of somebody else.
define('WP_TEMP_DIR', sys_get_temp_dir() . '/s-edv-mail-' . bin2hex(random_bytes(8)));
mkdir(WP_TEMP_DIR);
register_shutdown_function(static function (): void {
    array_map('unlink', glob(WP_TEMP_DIR . '/*'));
    rmdir(WP_TEMP_DIR);
});

require getenv('S_EDV_MAIL_TEST_SITE') . '/wp-load.php';

if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "These tests delete the data of the plugin. They only run where WP_ENVIRONMENT_TYPE is local.\n");
    exit(1);
}
if (!class_exists(Settings::class)) {
    fwrite(STDERR, "Mail by Schönfelder EDV is not active in this WordPress.\n");
    exit(1);
}

// No request leaves the test. Without a prepared answer it fails like a server that cannot be reached.
add_filter(
    'pre_http_request',
    static function ($result, $arguments, $url) {
        Run::$requests[] = ['url' => $url, 'body' => (string) ($arguments['body'] ?? '')];
        return Run::$answer ?? new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host');
    },
    PHP_INT_MAX,
    3,
);

/**
 * Counts one check and prints it. $found is shown when the check fails.
 */
function check(string $name, bool $passed, $found = null): void
{
    $passed ? Run::$passed++ : Run::$failed++;
    echo $passed ? 'ok   ' : 'FAIL ', $name, $passed ? '' : ' -> ' . wp_json_encode($found), "\n";
}

/**
 * Checks that the plugin caused no PHP message, prints the result and ends the test.
 */
function finish(): void
{
    reset_plugin();
    check('no PHP message from the plugin', Run::$warnings === [], array_unique(Run::$warnings));
    echo Run::$passed, ' passed, ', Run::$failed, " failed\n";
    exit(Run::$failed === 0 ? 0 : 1);
}

/**
 * Prepares the answer of the mail service for the next requests and forgets the earlier requests.
 */
function answer(int $status, array $body, array $headers = []): void
{
    Run::$answer = [
        'headers' => $headers,
        'body' => wp_json_encode($body),
        'response' => ['code' => $status, 'message' => ''],
        'cookies' => [],
        'filename' => null,
    ];
    Run::$requests = [];
}

/**
 * Lets the next requests fail as if the mail service could not be reached and forgets the earlier requests.
 */
function no_answer(): void
{
    Run::$answer = null;
    Run::$requests = [];
}

/**
 * Number of the newest entry in the log, 0 if there is none.
 */
function newest(): int
{
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', Log::table()));
}

/**
 * Forgets which settings this request has read, as if a new one began. The tests change them directly, without the plugin.
 */
function forget_settings(): void
{
    \Closure::bind(static fn() => (Settings::$seen = []), null, Settings::class)();
}

foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
    add_action($hook, __NAMESPACE__ . '\\forget_settings');
}

/**
 * Deletes the settings and the stored emails of the plugin.
 */
function reset_plugin(): void
{
    global $wpdb;
    foreach ([Settings::OPTION, Connections::OPTION, Alerts::OPTION, Alerts::STATE, Transport::MAILBOX] as $option) {
        delete_option($option);
    }
    foreach (['delivery_token', 'released', 'site', 'summary_failed'] as $name) {
        delete_option('s_edv_mail_' . $name);
    }
    foreach (['log', 'queue', 'rate', 'tracking', 'delivery', 'blocked'] as $table) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . 's_edv_mail_' . $table));
    }
}

/**
 * Form values for a complete setup with a mail service. The key is made up.
 */
function service_setup(): array
{
    return [
        'mailer' => 'resend',
        'api_key' => 'made-up-key-4711',
        'from' => 'sender@example.test',
        'from_name' => 'Tests',
        'force_from' => 1,
        'enabled' => 1,
    ];
}

/**
 * Form values for a complete setup with a mail server. Server and password are made up.
 */
function server_setup(): array
{
    return [
        'mailer' => 'smtp',
        'host' => 'smtp.example.test',
        'port' => 587,
        'encryption' => 'tls',
        'auth' => 'password',
        'username' => 'user@example.test',
        'password' => 'made-up-password',
        'from' => 'sender@example.test',
        'from_name' => 'Tests',
        'enabled' => 1,
    ];
}

/**
 * The latest entry of the email log with its details, or an empty array.
 */
function last_entry(): array
{
    global $wpdb;
    $entry = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT 1', Log::table()), ARRAY_A);
    return $entry ? ['details' => Log::details($entry)] + $entry : [];
}
