<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Privacy;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Tracking;

// WordPress takes texts for the privacy policy only in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';

const PERSON = 'person@example.test';
const OTHER = 'other@example.test';

/**
 * Starts over with a mail service that accepts every email. With $queue all emails wait.
 */
function start(bool $queue = false): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::update(['queue' => $queue]);
    answer(200, ['id' => 'accepted']);
}

/**
 * Entries of an export for one person, as number of the entry => its fields by name. Asks for page after page like WordPress.
 */
function export(string $address): array
{
    $tool = apply_filters('wp_privacy_personal_data_exporters', [])['s-edv-mail']['callback'];
    $items = [];
    $page = 0;
    do {
        $answer = $tool($address, ++$page);
        foreach ($answer['data'] as $item) {
            // An entry that comes twice must not hide behind its number.
            $items[$item['item_id'] . (isset($items[$item['item_id']]) ? ' again' : '')] = array_column(
                $item['data'],
                'value',
                'name',
            );
        }
    } while (!$answer['done'] && $page < 50);
    return $items;
}

/**
 * Erases one person, page after page like WordPress. Returns whether something was removed and retained, and the messages.
 */
function erase(string $address): array
{
    $tool = apply_filters('wp_privacy_personal_data_erasers', [])['s-edv-mail']['callback'];
    $result = [false, false, []];
    $page = 0;
    do {
        $answer = $tool($address, ++$page);
        $result = [
            $result[0] || $answer['items_removed'],
            $result[1] || $answer['items_retained'],
            array_merge($result[2], $answer['messages']),
        ];
    } while (!$answer['done'] && $page < 50);
    return $result;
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
 * Adds an entry for an accepted email to the log and returns its number.
 */
function entry(string $to): int
{
    Log::record(['to' => $to, 'subject' => 'Private subject', 'headers' => []], '');
    return newest();
}

global $wpdb;

// Emails that wait in the queue
start(true);
wp_mail(PERSON, 'Direct', 'Private text');
wp_mail([OTHER, 'Person <PERSON@Example.test>'], 'With name', 'Private text');
wp_mail(OTHER, 'Copy', 'Private text', ['Cc: ' . PERSON]);
wp_mail(OTHER, 'Blind copy', 'Private text', ['Bcc: ' . PERSON]);
wp_mail(OTHER, 'Form', 'Private text', ['Reply-To: Person <' . PERSON . '>']);
wp_mail(OTHER, 'Not about the person', 'This text names ' . PERSON);
wp_mail('another.' . PERSON, 'Similar address', 'Private text');
$created = (string) $wpdb->get_var($wpdb->prepare('SELECT created_at FROM %i ORDER BY id LIMIT 1', Queue::table()));
$items = export(PERSON);
check('an export finds the waiting emails to, from and in copy to a person', count($items) === 5, $items);
check(
    'it names address, time and state',
    reset($items) === ['Email address' => PERSON, 'Time (UTC)' => $created, 'Status' => 'Waiting'],
    reset($items),
);
check('it contains no text and nobody else', !preg_match('/private|other|another/i', serialize($items)), $items);
check(
    'an address without any email gets an empty export',
    export('nobody@example.test') === [] && erase('nobody@example.test') === [false, false, []],
);
check('an export changes nothing', Queue::waiting() === 7);
check('an erasure removes them and keeps nothing', erase(PERSON) === [true, false, []]);
check(
    'their content is gone',
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE payload = ''", Queue::table())) === 5 &&
        export(PERSON) === [],
);
Queue::run();
check(
    'they are not sent to anyone, all others are',
    delivered() === ['Not about the person', 'Similar address'],
    delivered(),
);

start(true);
wp_mail(PERSON, 'Waiting', 'Text');
wp_mail(PERSON, 'On its way', 'Text');
$wpdb->query(
    $wpdb->prepare(
        "UPDATE %i SET state = 'sending', claimed_at = %s ORDER BY id DESC LIMIT 1",
        Queue::table(),
        gmdate('Y-m-d H:i:s'),
    ),
);
$found = erase(PERSON);
check(
    'an email that is being sent right now stays, and the erasure says so',
    $found[0] && $found[1] && count($found[2]) === 1 && Queue::counts() === ['erased' => 1, 'sending' => 1],
    [$found, Queue::counts()],
);

start(true);
wp_mail(PERSON, 'Unreadable', 'Text');
wp_mail(PERSON, 'Readable', 'Text');
$wpdb->query($wpdb->prepare("UPDATE %i SET payload = 'damaged' ORDER BY id DESC LIMIT 1", Queue::table()));
check('an unreadable email does not stop an export', count(export(PERSON)) === 1);
$found = erase(PERSON);
check(
    'an erasure reports that nobody knows whose email it is',
    $found[0] && $found[1] && count($found[2]) === 1 && Queue::counts() === ['erased' => 1, 'queued' => 1],
    [$found, Queue::counts()],
);

// A database that cannot be read says nothing about what is stored.
start();
wp_mail(PERSON, 'Private subject', 'Text');
foreach ([Log::table(), Queue::table()] as $table) {
    $broken = static fn(string $query): string => str_starts_with($query, "SELECT * FROM `$table`")
        ? 'SELECT id FROM missing_table'
        : $query;
    $shown = $wpdb->suppress_errors(true);
    add_filter('query', $broken);
    $answers = [Privacy::export(PERSON), Privacy::erase(PERSON)];
    remove_filter('query', $broken);
    $wpdb->suppress_errors($shown);
    check(
        'an export and an erasure end with an error if a table cannot be read',
        is_wp_error($answers[0]) && is_wp_error($answers[1]),
        $answers,
    );
}
check('afterwards both find the entry', count(export(PERSON)) === 1 && erase(PERSON) === [true, false, []]);

// Entries of the log with all that belongs to them
start();
Delivery::generate();
Alerts::save(['webhook_url' => 'https://example.com/hook']);
foreach ([OTHER, PERSON] as $address) {
    wp_mail($address, 'Private subject', 'Text', ['Reply-To: ' . $address]);
    Tracking::save(newest(), gmdate('Y-m-d H:i:s'), [$address, $address]);
}
$id = newest();
$wpdb->query(
    $wpdb->prepare('UPDATE %i SET order_id = 4711, pending = %d', Log::table(), array_sum(Alerts::channels())),
);
$wpdb->query($wpdb->prepare("UPDATE %i SET state = 'delivered'", Delivery::table()));
$wpdb->query($wpdb->prepare('UPDATE %i SET opened = 1', Tracking::table()));
$items = export(strtoupper(PERSON));
check(
    'an export finds the log entry in any spelling, with signals and feedback',
    count($items) === 1 &&
        array_slice(reset($items), 2) === [
            'Subject' => 'Private subject',
            'Status' => 'Accepted',
            'Open signal' => 'Recorded',
            'Click signal' => 'Not recorded',
            'Delivery feedback' => 'Delivered according to the mail service',
        ],
    $items,
);
check('an erasure of a log entry keeps nothing', erase(PERSON) === [true, false, []]);
$row = (array) $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Log::table(), $id), ARRAY_A);
check(
    'addresses, subject, order and open alerts are gone',
    !preg_match('/person|private|4711/i', serialize($row)) && (int) $row['pending'] === 0,
    $row,
);
$left = static fn(string $table): array => array_map(
    'intval',
    $wpdb->get_col($wpdb->prepare('SELECT id FROM %i ORDER BY id', $table)),
);
check(
    'so are the signals and the feedback, but only for this email',
    $left(Tracking::table()) === [$id - 1] && $left(Delivery::table()) === [$id - 1],
    [$left(Tracking::table()), $left(Delivery::table())],
);
check(
    'the list shows only the other email',
    array_column(Log::rows(1), 'recipients') === [OTHER] && Log::entry($id) === null,
    Log::rows(1),
);
check('a second erasure finds nothing any more', erase(PERSON) === [false, false, []] && export(PERSON) === []);

// More than one page
start(true);
for ($number = 1; $number <= 20; ++$number) {
    entry(PERSON);
    entry(OTHER);
    wp_mail($number % 2 === 0 ? PERSON : OTHER, 'Waiting', 'Text');
}
$items = export(PERSON);
$kinds = array_count_values(
    array_map(static fn(string $item): string => (string) preg_replace('/\d+/', '', $item), array_keys($items)),
);
check(
    'an export of several pages names every entry once',
    $kinds === ['s-edv-mail-log-' => 20, 's-edv-mail-queue-' => 10],
    $kinds,
);
check('an erasure of several pages skips none', erase(PERSON) === [true, false, []] && export(PERSON) === []);
check(
    'and takes nobody else with it',
    Log::total() === 20 && Queue::counts() === ['erased' => 10, 'queued' => 10] && count(export(OTHER)) === 30,
    [Log::total(), Queue::counts()],
);

// The block of an address
start();
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => PERSON,
    'reason' => 'No such user',
]);
$wpdb->insert(Blocked::table(), [
    'created_at' => gmdate('Y-m-d H:i:s'),
    'address' => OTHER,
    'reason' => 'No such user',
]);
$items = export(PERSON);
check(
    'an export names the block of an address with its reason',
    count($items) === 1 && reset($items)['Blocked address'] === PERSON && reset($items)['Reason'] === 'No such user',
    $items,
);
$found = erase(PERSON);
check(
    'an erasure removes the block and says so',
    [$found[0], $found[1], count($found[2])] === [true, false, 1] &&
        Blocked::find(PERSON) === null &&
        Blocked::find(OTHER) !== null,
    $found,
);
check('emails can be sent there again', wp_mail(PERSON, 'Again', 'Text') && delivered() === ['Again'], delivered());
Blocked::release((int) Blocked::find(OTHER)['id']);
check(
    'an erasure also forgets that an address was released',
    get_option('s_edv_mail_released') !== false &&
        erase(OTHER) === [true, false, []] &&
        get_option('s_edv_mail_released') === false,
);

// The text for the privacy policy
start();
Settings::update(['retention' => 60]);
add_filter('pre_option_wp_page_for_privacy_policy', '__return_zero');
// WordPress would look for updates and send a header after the output of this test.
foreach (['_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_admin_headers'] as $function) {
    remove_action('admin_init', $function);
}
$texts = [];
foreach ([false, true] as $hidden) {
    Settings::update(['hide_subject' => $hidden]);
    do_action('admin_init');
    $texts[] =
        array_column(\WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name')[
            'Mail by Schönfelder EDV'
        ] ?? '';
}
check('WordPress offers a text that names the storage time', str_contains($texts[0], 'for up to 60 days'), $texts[0]);
check(
    'it says what the log knows about the subject',
    str_contains($texts[0], 'The log also contains the subject.') &&
        !str_contains($texts[1], 'The log also contains the subject.') &&
        str_contains($texts[1], 'does not show the subject'),
    $texts[1],
);

finish();
