<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

/**
 * Notes a header of the plugin for this test, because PHP has none on the command line.
 */
function header(string $line): void
{
    Tests\Download::$headers[] = $line;
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Admin;
use SchoenfelderEDV\Mail\Blocked;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\LogPage;
use SchoenfelderEDV\Mail\Payload;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\SiteCopy;
use SchoenfelderEDV\Mail\Tracking;
use SchoenfelderEDV\Mail\Vault;

// The screens are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

global $wpdb;

/**
 * The content of an attachment that is no text.
 */
const BYTES = "\x00\xFF<b>\r\n\n\x1A\xEF\xBB\xBF\n";

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

/**
 * The headers sent with a download.
 */
final class Download
{
    public static array $headers = [];
}

/**
 * Runs a form handler with these fields and a valid nonce and returns the query of the address it leads to, with the
 * anchor under the key #.
 */
function submit(string $handler, array $fields): array
{
    $nonce =
        $handler === 'entry'
            ? 's-edv-mail-entry-' . $fields['entry'] . '-' . $fields['operation']
            : 's_edv_mail_' . $handler;
    $_REQUEST['_wpnonce'] = wp_create_nonce($nonce);
    $_POST = wp_slash($fields);
    try {
        Actions::$handler();
    } catch (\RuntimeException $redirect) {
        return query($redirect->getMessage());
    } finally {
        $_POST = $_REQUEST = [];
    }
    return [];
}

/**
 * The query of an address as WordPress reads it, with the anchor under the key #. The page is only named if it is not the
 * email log.
 */
function query(string $address): array
{
    $address = html_entity_decode($address, ENT_QUOTES);
    parse_str((string) wp_parse_url($address, PHP_URL_QUERY), $query);
    return array_filter(
        array_diff($query, [Admin::LOG]) + ['#' => (string) wp_parse_url($address, PHP_URL_FRAGMENT)],
        static fn(string $value): bool => $value !== '',
    );
}

/**
 * The HTML of the email log for this query.
 */
function log_screen(array $query = [], string $screen = 'log'): string
{
    $_GET = wp_slash($query);
    ob_start();
    LogPage::$screen();
    $_GET = [];
    return (string) ob_get_clean();
}

/**
 * The query of the first link in the HTML whose text begins with these words.
 */
function link_to(string $text, string $html): array
{
    return preg_match('~href="([^"]*)"[^>]*>(?:\S+ |<strong>)?' . preg_quote($text, '~') . '~', $html, $found) === 1
        ? query($found[1])
        : ['missing' => $text];
}

/**
 * The hidden fields of the form with this action, for an entry the one with this operation.
 */
function hidden(string $action, string $html, string $operation = ''): array
{
    foreach (explode('<form ', $html) as $form) {
        preg_match_all('/<input type="hidden" name="(\w+)" value="([^"]*)"/', explode('</form>', $form)[0], $found);
        $fields = array_combine($found[1], array_map('html_entity_decode', $found[2]));
        if (($fields['action'] ?? '') === $action && ($operation === '' || $fields['operation'] === $operation)) {
            return array_diff_key(
                $fields,
                array_flip(['action', '_wpnonce', '_wp_http_referer', 'entry', 'operation']),
            );
        }
    }
    return ['missing' => $action];
}

/**
 * Adds an entry for an email that never reached the mailer and returns its number.
 */
function entry(string $failure, array $mail = [], array $message = []): int
{
    Log::record(
        $mail + ['to' => 'a@example.test', 'subject' => 'Entry', 'message' => 'Text', 'headers' => []],
        $failure,
        null,
        $message + ['sensitive' => false],
    );
    return newest();
}

/**
 * Starts over with a mail service that accepts every email and with the given settings.
 */
function start(array $settings = []): void
{
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::update($settings);
    answer(200, ['id' => 'accepted']);
}

/**
 * The label of the only main button, or the number of main buttons if it is not one.
 */
function main_button(string $html): string
{
    $number = preg_match_all(
        '~<(?:a|input)[^>]*button-primary[^>]*?(?: value="([^"]*)"[^>]*>|>([^<]*)<)~',
        $html,
        $found,
    );
    return $number === 1 ? $found[1][0] . $found[2][0] : (string) $number;
}

/**
 * Fills the log and downloads one file from it: the filtered log as csv, an email as eml, or the attachment with this number.
 * The request ends with the download. After the file follows one line with the headers and the PHP messages.
 */
function download(string $what): void
{
    register_shutdown_function(static function (): void {
        echo "\n", wp_json_encode([Download::$headers, did_filter('nocache_headers') > 0, Run::$warnings]);
    });
    if ($what === 'csv') {
        start();
        entry('recipient', ['subject' => '=1+1;"Größe" \\', 'to' => ['a@example.test', 'b@example.test']]);
        entry('', ['subject' => 'Accepted']);
        for ($number = 1; $number <= Log::EXPORT_BATCH; $number++) {
            entry('recipient', ['subject' => "Order $number"]);
        }
        submit('csv', ['status' => 'failed']);
        return;
    }
    start(['store_body' => true, 'store_files' => true]);
    $files = [];
    foreach (['first.txt' => 'First', '見積 "A4".bin' => BYTES, '"?"' => 'Third'] as $name => $bytes) {
        $files[] = get_temp_dir() . $name;
        file_put_contents(get_temp_dir() . $name, $bytes);
    }
    wp_mail('a@example.test', 'Offer', 'Text of the offer', '', $files);
    array_map('wp_delete_file', $files);
    submit(
        'entry',
        ['entry' => (string) newest()] +
            ($what === 'eml' ? ['operation' => 'eml'] : ['operation' => 'download', 'file' => $what]),
    );
}

/**
 * The file of download() and its headers. It comes from a process of its own, because the download ends the request.
 */
function downloaded(string $what): array
{
    $process = proc_open(
        [
            PHP_BINARY,
            '-d',
            'display_errors=1',
            '-d',
            'error_reporting=-1',
            '-d',
            'sendmail_path=/bin/false',
            __FILE__,
            $what,
        ],
        [1 => ['pipe', 'w']],
        $pipes,
    );
    $output = (string) stream_get_contents($pipes[1]);
    proc_close($process);
    $end = (int) strrpos($output, "\n");
    [$headers, $uncached, $warnings] = json_decode(substr($output, $end + 1), true) ?? [[], false, [$output]];
    array_push(Run::$warnings, ...$warnings);
    return [substr($output, 0, $end), $headers, $uncached];
}

wp_set_current_user(1);
if (isset($argv[1])) {
    download($argv[1]);
    exit;
}

// An empty log
start();
$html = log_screen();
check(
    'an empty log says so and leads to the test',
    str_contains($html, 'No emails yet.') &&
        link_to('Send test email', $html) === ['page' => Admin::OVERVIEW, 'step' => 'test', '#' => 's-edv-mail-now'] &&
        !str_contains($html, 's_edv_mail_csv') &&
        !str_contains($html, 's-edv-mail-clear'),
    $html,
);
Settings::update(['enabled' => false]);
$html = log_screen();
check(
    'with sending off it leads to the setup',
    !str_contains($html, 'Send test email') &&
        str_contains($html, 'does not send or log any emails at the moment') &&
        link_to('Open the setup', $html)['page'] === Admin::SETUP,
    $html,
);
SiteCopy::answer(true);
$html = log_screen();
check(
    'a test copy also logs while sending is off, so the empty log does not deny it',
    str_contains($html, 'No emails yet.') && link_to('Open the setup', $html)['page'] === Admin::SETUP,
    $html,
);

// Status and period
start();
entry('');
entry('authentication');
check(
    'emails held back are only offered if there are any',
    !str_contains(log_screen(), 'Held back or unclear') &&
        str_contains(log_screen(['status' => 'held']), 'No emails found.'),
);
foreach (['recipient', 'copy', 'blocked', 'uncertain'] as $failure) {
    $id = entry($failure);
}
$html = log_screen(['status' => 'held', 'days' => '7']);
check(
    'the list shows a status and marks the chosen one',
    substr_count($html, 'name="entries[]"') === 3 &&
        str_contains($html, 'class="current" aria-current="page"') &&
        str_contains($html, 'Held back or unclear'),
    $html,
);
check(
    'an email held back is no failure',
    substr_count($html, 's-edv-mail-badge is-warn') === 3 && !str_contains($html, 's-edv-mail-badge is-bad'),
);
check(
    'a status keeps the period, the page starts over',
    link_to('Still open', log_screen(['days' => '7', 's' => 'example', 'paged' => '2'])) === [
        'status' => 'open',
        'days' => '7',
        's' => 'example',
    ],
);
$wpdb->update(Log::table(), ['created_at' => gmdate('Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS)], ['id' => $id]);
check(
    'a period leaves out older emails',
    substr_count(log_screen(['status' => 'held', 'days' => '7']), 'name="entries[]"') === 2 &&
        substr_count(log_screen(['status' => 'held', 'days' => '30']), 'name="entries[]"') === 3,
);
check(
    'values that are not offered are left out',
    LogPage::view(
        static fn(string $key): string => ['status' => 'other', 'days' => '5', 's' => '', 'paged' => '1'][$key],
    ) === [],
);

// What the list showed goes along
$found = [];
foreach (['#4711', '50% off', '0', 'a+b&c="d"', 'Q&amp;A'] as $search) {
    start();
    entry('recipient', ['subject' => 'Order #4711 50% off a+b&c="d" Q&amp;A']);
    entry('recipient', ['subject' => 'Other', 'to' => 'b@example.test']);
    $view = ['status' => 'failed', 'days' => '7', 's' => $search];
    $html = log_screen($view);
    $entry = link_to('Order', $html);
    $found[$search] = [
        substr_count($html, 'name="entries[]"') === 1 && str_contains($html, 'value="' . esc_textarea($search) . '"'),
        array_diff_key($entry, ['entry' => '']) == $view && link_to('Details', $html) == $entry,
        hidden('s_edv_mail_bulk', $html) == $view && hidden('s_edv_mail_csv', $html) == $view,
        link_to('Back to the email log', log_screen($entry)) == $view,
        hidden('s_edv_mail_entry', log_screen($entry), 'delete') == $view,
        submit('bulk', ['operation' => 'delete'] + $view) == $view,
        submit('entry', ['entry' => $entry['entry'], 'operation' => 'delete'] + $view) == $view,
    ];
}
check(
    'links, forms and the way back keep status, period and search',
    array_unique(array_merge(...array_values($found))) === [true],
    $found,
);

// An address the way a mail program copies it
start();
entry('recipient', ['to' => 'max@example.test']);
entry('recipient', ['to' => 'b@example.test']);
$found = [];
foreach (['Max Muster <max@example.test>', '<max@example.test>', 'max@example.test'] as $search) {
    $html = log_screen(['s' => $search]);
    $found[$search] = [substr_count($html, 'name="entries[]"'), hidden('s_edv_mail_bulk', $html)];
}
check(
    'the search finds an address that is copied together with its name',
    array_unique($found, SORT_REGULAR) === ['Max Muster <max@example.test>' => [1, ['s' => 'max@example.test']]],
    $found,
);

start();
for ($number = 0; $number <= Log::PER_PAGE; $number++) {
    entry('');
}
$html = log_screen(['status' => 'sent', 'paged' => '9']);
check(
    'a page that no longer exists shows the last one',
    substr_count($html, 'name="entries[]"') === 1 &&
        link_to('Details', $html)['paged'] === '2' &&
        link_to('Previous', $html) === ['status' => 'sent'],
    $html,
);

// Nothing found
$html = log_screen(['s' => 'nothing like this']);
check(
    'without a match the way back to all emails is offered',
    str_contains($html, 'No emails found.') &&
        link_to('Show all emails', $html) === [] &&
        !str_contains($html, 's_edv_mail_bulk') &&
        !str_contains($html, 's_edv_mail_csv'),
    $html,
);
check(
    'the emails can still be deleted there',
    str_contains($html, '<details class="s-edv-mail-card" id="s-edv-mail-clear">'),
);

// Sent again and failed again
$copies = static fn(int ...$ids): array => array_map(
    static fn(int $id): array => [
        Log::details(Log::entry($id))['resent']['result'] ?? '',
        Log::details(Log::entry($id))['sealed'] !== '',
    ],
    $ids,
);
foreach ([false, true] as $queue) {
    start(['keep_failed' => true]);
    $id = entry('message');
    Settings::update(['queue' => $queue]);
    answer(401, ['message' => 'API key is invalid']);
    submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
    Queue::run();
    $name = $queue ? 'from the queue' : 'at once';
    check(
        "an email that fails once more $name stays open once, in the newer entry",
        Log::open_failures(7) === 1 && $copies($id, newest()) === [['replaced', false], ['', true]],
        $copies($id, newest()),
    );
}
$html = log_screen(['entry' => (string) $id]);
check(
    'the earlier entry leads to the newer one',
    str_contains($html, 'A newer entry of the email log shows the result.') &&
        str_contains($html, 'because there is a newer entry for it') &&
        !str_contains($html, 'value="resend"'),
    $html,
);
check('so does the list', str_contains(log_screen(), 'Tried again, see the newer entry'));
start(['keep_failed' => true]);
$id = entry('message');
Settings::update(['keep_failed' => false]);
answer(401, ['message' => 'API key is invalid']);
submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
check(
    'without a copy in the newer entry the earlier one can still be sent',
    $copies($id, newest()) === [['', true], ['', false]],
    $copies($id, newest()),
);
answer(503, ['message' => 'Unavailable']);
submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
check('unless the email may have arrived', $copies($id) === [['replaced', false]], $copies($id));

// Sent again, but the queue could not send it
$question = static fn(int $id): string => preg_match(
    '~value="resend".*?data-confirm="([^"]*)"~s',
    log_screen(['entry' => (string) $id]),
    $found,
) === 1
    ? $found[1]
    : '';
$requeue = static function (): int {
    start(['keep_failed' => true, 'queue' => true]);
    $id = entry('message');
    submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
    return $id;
};
$long_ago = gmdate('Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS);
$id = $requeue();
check(
    'while the email waits again its earlier entry asks before a second one',
    $copies($id) === [['queued', true]] && str_starts_with($question($id), 'It is unclear whether'),
    [$copies($id), $question($id)],
);
$wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = %s', Queue::table(), $long_ago));
Queue::purge();
check(
    'an email that waited too long is open again in the entry that has its content',
    last_entry()['failure'] === 'queue_expired' &&
        $copies($id, newest()) === [['', true], ['', false]] &&
        str_starts_with($question($id), 'Send this email'),
    [$copies($id, newest()), $question($id)],
);
$id = $requeue();
Settings::update(['keep_failed' => false]);
answer(401, ['message' => 'API key is invalid']);
Queue::run();
check(
    'so is one the queue could not send, if the newer entry has no copy',
    last_entry()['failure'] === 'authentication' && $copies($id, newest()) === [['', true], ['', false]],
    $copies($id, newest()),
);
$id = $requeue();
$wpdb->query($wpdb->prepare("UPDATE %i SET state = 'sending', claimed_at = %s", Queue::table(), $long_ago));
Queue::purge();
check(
    'after an interruption the earlier entry keeps the only copy and asks before it is sent',
    last_entry()['failure'] === 'queue_uncertain' &&
        $copies($id, newest()) === [['queued', true], ['', false]] &&
        str_starts_with($question($id), 'It is unclear whether'),
    [$copies($id, newest()), $question($id)],
);
foreach (
    ['queue_expired' => [Queue::class, 'purge'], 'copy' => static fn() => SiteCopy::answer(true)] as $end => $close
) {
    $id = $requeue();
    $wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = %s', Queue::table(), $long_ago));
    update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
    $close();
    delete_option(SiteCopy::OPTION);
    check(
        "so does it on a possible test copy, because the live website may have sent the email: $end",
        last_entry()['failure'] === $end && $copies($id, newest()) === [['queued', true], ['', false]],
        [last_entry(), $copies($id, newest())],
    );
}

start(['store_body' => true, 'allow_forward' => true]);
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Archived', 'Text');
$id = newest();
$to = submit('entry', ['entry' => (string) $id, 'operation' => 'resend', 'status' => 'open']);
$newer = newest();
check(
    'a failed attempt leads to its own entry and keeps the filter',
    $newer > $id && $to == ['entry' => (string) $newer, 'status' => 'open'],
    $to,
);
check(
    'with the archive the earlier entry keeps its copy but no button to send it again',
    $copies($id, $newer) === [['replaced', true], ['', true]] &&
        !str_contains(log_screen(['entry' => (string) $id]), 'value="resend"') &&
        str_contains(log_screen(['entry' => (string) $newer]), 'value="resend"'),
    $copies($id, $newer),
);
$kept = Log::entry($newer);
Log::delete($newer);
check(
    'once the newer entry is deleted the earlier one offers the button again',
    str_contains(log_screen(['entry' => (string) $id]), 'value="resend"'),
);
$GLOBALS['wpdb']->insert(Log::table(), $kept);
answer(200, ['id' => 'accepted']);
submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
check(
    'a page that was opened before cannot send it from there either',
    newest() === $newer && Run::$requests === [],
    Run::$requests,
);
$to = submit('entry', ['entry' => (string) $newer, 'operation' => 'resend']);
check(
    'sent from the newer entry nothing is open any more',
    $to['entry'] === (string) $newer && Log::open_failures(7) === 0,
    $to,
);
answer(401, ['message' => 'API key is invalid']);
$to = submit('entry', ['entry' => (string) $id, 'operation' => 'forward', 'forward_to' => 'office@example.test']);
$copy = newest();
check(
    'a copy that fails leads to its own entry as well',
    $to['entry'] === (string) $copy && last_entry()['recipients'] === 'office@example.test',
    $to,
);
answer(200, ['id' => 'accepted']);
submit('entry', ['entry' => (string) $copy, 'operation' => 'resend']);
check('from there it can be sent again', Log::open_failures(7) === 0, Log::rows(1));

submit('entry', ['entry' => (string) $id, 'operation' => 'forward', 'forward_to' => 'office@example.test']);
$notice = serialize(Flash::take(1));
check('after a copy the message speaks of the copy', str_contains($notice, 'The copy was sent and accepted.'), $notice);

// A template that another plugin puts around every email at the last moment
$template = static function ($mailer): void {
    $mailer->Subject = '[Shop] ' . $mailer->Subject;
    $mailer->isHTML(true);
    $mailer->Body = "<header>Shop</header>$mailer->Body<footer>Imprint</footer>";
    $mailer->AltBody = $mailer->html2text($mailer->Body);
    $mailer->addStringEmbeddedImage('Picture', 'logo', 'logo.png');
};
$received = static fn(): array => array_intersect_key(
    (array) json_decode(Run::$requests[array_key_last(Run::$requests)]['body'] ?? '', true),
    array_flip(['from', 'to', 'cc', 'bcc', 'subject', 'html', 'text', 'attachments']),
);
$block = static fn(string $address) => Blocked::bounce(entry('', ['to' => $address]), $address, 'No such user');
$release = static fn(string $address): bool => Blocked::release((int) Blocked::find($address)['id']);
$file = get_temp_dir() . 'terms.txt';
file_put_contents($file, 'Terms');
add_action('phpmailer_init', $template);
foreach ([false, true] as $queue) {
    start(['keep_failed' => true]);
    answer(401, ['message' => 'API key is invalid']);
    wp_mail('a@example.test', 'Offer', '<p>Text</p>', ['Content-Type: text/html'], [$file]);
    $first = $received();
    $id = (string) newest();
    $block('a@example.test');
    Settings::update(['queue' => $queue]);
    submit('entry', ['entry' => $id, 'operation' => 'resend']);
    $blocked = last_entry();
    $release('a@example.test');
    answer(200, ['id' => 'accepted']);
    submit('entry', ['entry' => $blocked['id'], 'operation' => 'resend']);
    Queue::run();
    check(
        'sent again ' . ($queue ? 'through the queue' : 'at once') . ' an email has its template and its files once',
        count($first['attachments'] ?? []) === 2 && $blocked['failure'] === 'blocked' && $received() == $first,
        [$first, $received()],
    );
}
start(['keep_failed' => true]);
$id = entry('message', ['headers' => ['Content-Type: text/html']]);
submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
check(
    'an email that never got that far gets the template now',
    ($received()['html'] ?? '') === '<header>Shop</header>Text<footer>Imprint</footer>',
    $received(),
);
remove_action('phpmailer_init', $template);
wp_delete_file($file);

// A recipient that was blocked when the email was sent
$recipients = static fn(): array => array_filter(array_intersect_key($received(), array_flip(['to', 'cc', 'bcc'])));
$eml = static fn(): string => (string) Payload::eml(
    (array) Vault::open(last_entry()['details']['sealed']),
    'sender@example.test',
    '2026-07-01 22:20:30',
);
foreach (
    [
        'the direct one of two' => [
            ['gone@example.test', 'b@example.test'],
            [],
            ['to' => ['b@example.test']],
            ['to' => ['gone@example.test', 'b@example.test']],
            'To: b@example.test',
        ],
        'the one in Cc' => [
            ['b@example.test'],
            ['Cc: gone@example.test'],
            ['to' => ['b@example.test']],
            ['to' => ['b@example.test'], 'cc' => ['gone@example.test']],
            'To: b@example.test',
        ],
        'the only direct one with a copy' => [
            ['gone@example.test'],
            ['Cc: b@example.test, c@example.test'],
            ['to' => ['b@example.test'], 'cc' => ['c@example.test']],
            ['to' => ['gone@example.test'], 'cc' => ['b@example.test', 'c@example.test']],
            'Cc: c@example.test',
        ],
        'the only direct one with a hidden copy' => [
            ['gone@example.test'],
            ['Bcc: b@example.test'],
            ['to' => ['b@example.test']],
            ['to' => ['gone@example.test'], 'bcc' => ['b@example.test']],
            'To: b@example.test',
        ],
    ] as $who => [$to, $headers, $reached, $all, $line]
) {
    start(['store_body' => true]);
    $block('gone@example.test');
    wp_mail($to, 'News', 'Text', $headers);
    $first = $recipients();
    $id = (string) newest();
    $saved = $eml();
    submit('entry', ['entry' => $id, 'operation' => 'resend']);
    $still = $recipients();
    $release('gone@example.test');
    submit('entry', ['entry' => $id, 'operation' => 'resend']);
    check(
        "once it is released, sending again reaches $who",
        [$first, $still, $recipients()] == [$reached, $reached, $all],
        [$first, $still, $recipients()],
    );
    check(
        "the EML file of the first email does not name it as a recipient: $who",
        str_contains($saved, "To: b@example.test\r\n") &&
            str_contains($saved, $line . "\r\n") &&
            !str_contains($saved, 'gone@'),
        $saved,
    );
}
start(['store_body' => true]);
$block('gone@example.test');
wp_mail('gone@example.test', 'News', 'Text', ['Bcc: b@example.test, c@example.test']);
check('several hidden copies do not become visible in an EML file', !str_contains($eml(), 'b@example.test'), $eml());
wp_mail('next@example.test', 'News', 'Text');
$copy = (array) Vault::open(last_entry()['details']['sealed']);
check(
    'the next email of the same request keeps its own recipients',
    $copy['to'] === ['next@example.test'] &&
        $copy['blocked'] === [] &&
        !str_contains(serialize($copy), 'b@example.test'),
    $copy,
);
start(['keep_failed' => true]);
$block('typo@example.test');
answer(401, ['message' => 'API key is invalid']);
wp_mail('typo@example.test', 'News', 'Text', ['Cc: chief@example.test']);
$html = log_screen(['entry' => (string) newest()]);
check(
    'a copy that took its place is no address to correct',
    !str_contains($html, 'value="correct"') && str_contains($html, 'value="resend"'),
    $html,
);
$release('typo@example.test');
submit('entry', ['entry' => (string) newest(), 'operation' => 'resend']);
$html = log_screen(['entry' => (string) newest()]);
check(
    'once it is released, its own address can be corrected',
    str_contains($html, 'value="correct"') && str_contains($html, 'value="typo@example.test"'),
    $html,
);

// A sender that was corrected in the settings after the failure
foreach (
    [
        'the one from the settings' => ['', 'New name <new@example.test>'],
        'an own name' => ['From: "Shop, North" <sender@example.test>', '"Shop, North" <new@example.test>'],
        'an own address' => ['From: Shop <shop@example.org>', 'Shop <shop@example.org>'],
    ] as $what => [$header, $expected]
) {
    start(['keep_failed' => true, 'force_from' => false]);
    answer(403, ['message' => 'The sender domain is not verified']);
    wp_mail('a@example.test', 'Offer', 'Text', $header);
    $id = (string) newest();
    Settings::update(['from' => 'new@example.test', 'from_name' => 'New name']);
    answer(200, ['id' => 'accepted']);
    submit('entry', ['entry' => $id, 'operation' => 'resend']);
    check(
        "sent again an email has the sender of today where it came from the settings: $what",
        ($received()['from'] ?? '') === $expected,
        [$received(), $header],
    );
}

start(['keep_failed' => true, 'force_from' => false]);
answer(401, ['message' => 'API key is invalid']);
wp_mail('a@example.test', 'Offer', 'Text');
$id = (string) newest();
Settings::update(['queue' => true]);
submit('entry', ['entry' => $id, 'operation' => 'resend']);
Settings::update(['from' => 'new@example.test', 'from_name' => 'New name']);
answer(200, ['id' => 'accepted']);
Queue::run();
check(
    'one that waits in the queue has the sender of the day it goes out',
    ($received()['from'] ?? '') === 'New name <new@example.test>',
    $received(),
);

// A plain text from before another plugin made every email HTML
$html_type = static fn(): string => 'text/html';
foreach ([false, true] as $queue) {
    start(['store_body' => true]);
    wp_mail('a@example.test', 'Request', "Max <max@example.test>\nCall me");
    $first = $received();
    Settings::update(['queue' => $queue]);
    add_filter('wp_mail_content_type', $html_type);
    add_action('phpmailer_init', $template);
    submit('entry', ['entry' => (string) newest(), 'operation' => 'resend']);
    Queue::run();
    remove_filter('wp_mail_content_type', $html_type);
    remove_action('phpmailer_init', $template);
    check(
        'sent again ' . ($queue ? 'through the queue' : 'at once') . ' a plain text stays one',
        count(Run::$requests) === 2 && $received() === $first && !isset($first['html']),
        [$first, $received()],
    );
}

// Another plugin adds a header as text, and a shop adds the plain text of its email only during its own call
$add_header = static function (array $mail): array {
    $mail['headers'] .= "X-Site: shop\r\n";
    return $mail;
};
$add_text = static function ($mailer): void {
    $mailer->AltBody = 'Your order';
};
add_filter('wp_mail', $add_header);
foreach ([false, true] as $queue) {
    start(['keep_failed' => true, 'queue' => $queue, 'force_from' => false]);
    answer(422, ['message' => 'The from address is invalid']);
    add_action('phpmailer_init', $add_text);
    wp_mail(
        'a@example.test',
        'Order',
        '<p>Your order</p>',
        "Content-Type: multipart/alternative\r\nFrom: Shop <shop@example.org>\r\nReply-To: b@example.test\r\nCc: c@example.test\r\n",
    );
    remove_action('phpmailer_init', $add_text);
    Queue::run();
    $first = (array) json_decode(Run::$requests[0]['body'] ?? '', true);
    answer(200, ['id' => 'accepted']);
    submit('entry', ['entry' => (string) newest(), 'operation' => 'resend']);
    Queue::run();
    $again = (array) json_decode(Run::$requests[0]['body'] ?? '', true);
    check(
        'sent again ' . ($queue ? 'through the queue' : 'at once') . ' an email keeps its headers and its plain text',
        $again === $first && isset($first['reply_to'], $first['cc'], $first['headers'], $first['html'], $first['text']),
        [$first, $again],
    );
}
remove_filter('wp_mail', $add_header);

// The solution after a failure
start(['keep_failed' => true]);
$first = [];
foreach (['authentication', 'configuration', 'recipient', 'blocked', 'message', 'limit', 'uncertain'] as $failure) {
    $id = entry($failure);
    $html = log_screen(['entry' => (string) $id]);
    $first[$failure] = [
        main_button($html),
        substr_count($html, 'name="operation" value="resend"'),
        substr_count($html, 'name="operation" value="correct"'),
    ];
}
check(
    'one main button leads to the solution, sending again stands there once',
    $first === [
        'authentication' => ['Open the setup', 1, 1],
        'configuration' => ['Open the setup', 1, 1],
        'recipient' => ['Send to this address', 1, 1],
        'blocked' => ['Send to this address', 1, 1],
        'message' => ['Send again', 1, 1],
        'limit' => ['Send again', 1, 1],
        'uncertain' => ['Send again', 1, 0],
    ],
    $first,
);
check(
    'an unclear result asks before sending again',
    str_contains($html, 'data-confirm="It is unclear whether this email was already sent.'),
);
$html = log_screen(['entry' => (string) entry('recipient', ['to' => ['a@example.test', 'b@example.test']])]);
check(
    'with several recipients there is no address to correct',
    main_button($html) === 'Send again' && !str_contains($html, 'value="correct"'),
);
check(
    'the solution comes before the content, deleting at the end',
    strpos($html, 'value="resend"') < strpos($html, 's-edv-mail-source') &&
        strpos($html, 'value="delete"') > strpos($html, 's-edv-mail-entry-actions'),
);
$id = entry('message');
submit('entry', ['entry' => (string) $id, 'operation' => 'resend']);
$html = log_screen(['entry' => (string) $id]);
check(
    'after the email was sent again nothing is left to do',
    main_button($html) === '0' &&
        str_contains($html, 'This email was sent again on') &&
        !str_contains($html, 'value="resend"'),
    $html,
);

// Many recipients
$to = array_map(static fn(int $number): string => "r$number@example.test", range(1, 6));
$html = log_screen(['entry' => (string) entry('message', ['to' => array_slice($to, 1)])]);
check(
    'up to five recipients stand in the head',
    str_contains($html, 'To r2@example.test, r3@example.test, r4@example.test, r5@example.test, r6@example.test ·') &&
        substr_count($html, 'r6@example.test') === 1,
    $html,
);
$html = log_screen(['entry' => (string) entry('message', ['to' => $to])]);
check(
    'of more only the first ones, the details name all',
    str_contains($html, 'To r1@example.test, r2@example.test, r3@example.test and 3 more ·') &&
        str_contains($html, '<td>' . implode(', ', $to) . '</td>'),
    $html,
);

// Without the content
$id = entry('message');
$details = Log::details(Log::entry($id));
$wpdb->update(Log::table(), ['details' => wp_json_encode(['sealed' => 'damaged'] + $details)], ['id' => $id]);
$html = log_screen(['entry' => (string) $id]);
check(
    'a content that cannot be decrypted is named as the reason',
    str_contains($html, 'again from here, because its content cannot be read with the current encryption key') &&
        !str_contains($html, 'value="keep"') &&
        !str_contains($html, 'value="resend"'),
    $html,
);
start();
$advice = [];
foreach (['message', 'limit', 'queue_error'] as $failure) {
    $html = log_screen(['entry' => (string) entry($failure)]);
    $advice[$failure] = [
        str_contains($html, 'cannot be sent again from here'),
        preg_match('~<li>[^<]*[Ss]end the email again~', $html),
    ];
}
check(
    'without the content no step says to send it again',
    array_unique($advice, SORT_REGULAR) === ['message' => [true, 0]],
    $advice,
);
$id = entry('connection');
$html = log_screen(['entry' => (string) $id, 'status' => 'open']);
check(
    'without its content the entry says why it cannot be sent again',
    str_contains($html, 'because its content was not kept') &&
        str_contains($html, 'value="keep"') &&
        !str_contains($html, 'value="resend"') &&
        preg_match('~<h2>\s*Message\s*</h2>~', $html) !== 1,
    $html,
);
$refuse = static fn($query) => str_starts_with((string) $query, 'UPDATE') &&
str_contains((string) $query, "'" . Settings::OPTION . "'")
    ? 'SELECT id FROM missing_table'
    : $query;
add_filter('query', $refuse);
$wpdb->suppress_errors(true);
submit('entry', ['entry' => (string) $id, 'operation' => 'keep', 'status' => 'open']);
$wpdb->suppress_errors(false);
remove_filter('query', $refuse);
check(
    'if the database refuses this, the notice says so',
    !Settings::get()['keep_failed'] && str_contains(serialize(Flash::take(1)), Settings::not_stored()),
);
$to = submit('entry', ['entry' => (string) $id, 'operation' => 'keep', 'status' => 'open']);
check(
    'one click keeps the content from now on and stays there',
    Settings::get()['keep_failed'] &&
        $to == ['entry' => (string) $id, 'status' => 'open'] &&
        str_contains(serialize(Flash::take(1)), 'is kept encrypted'),
    $to,
);
check('then this is not offered any more', !str_contains(log_screen(['entry' => (string) $id]), 'value="keep"'));
$html = log_screen(['entry' => (string) entry('connection', [], ['sensitive' => true])]);
check(
    'an email with a sign-in link is never kept',
    str_contains($html, 'Lost your password?') &&
        !str_contains($html, 'value="keep"') &&
        !str_contains($html, 'value="resend"'),
    $html,
);

foreach (
    ['off' => [], 'for failed emails' => ['keep_failed' => true], 'on' => ['store_body' => true]] as $archive => $settings
) {
    start($settings);
    SiteCopy::answer(true);
    wp_mail('a@example.test', 'Form', 'Text');
    $html = log_screen(['entry' => (string) newest()]);
    check(
        "a test copy names the right reason for the missing content and offers no way to keep it, archive $archive",
        last_entry()['failure'] === 'copy' &&
            str_contains($html, 'because its content was not kept') &&
            !str_contains($html, 'Lost your password?') &&
            !str_contains($html, 'value="keep"') &&
            preg_match('~<h2>\s*Message\s*</h2>~', $html) !== 1,
        $html,
    );
}
start();
$id = entry('connection');

$to = submit('entry', ['entry' => (string) $id, 'operation' => 'eml', 'status' => 'open']);
$notice = Flash::take(1);
check(
    'a download the log no longer has leads back to the entry',
    $to == ['entry' => (string) $id, 'status' => 'open'] && $notice[0]['type'] === 'error',
    [$to, $notice],
);
Log::delete($id);
$to = submit('entry', ['entry' => (string) $id, 'operation' => 'resend', 'status' => 'open']);
$notice = Flash::take(1);
check(
    'an entry deleted in the meantime leads back to the list',
    $to === ['status' => 'open'] && str_contains($notice[0]['message'], 'has expired or does not exist'),
    [$to, $notice],
);

// An accepted email
start(['store_body' => true, 'store_files' => true, 'allow_forward' => true]);
$file = get_temp_dir() . 'offer.txt';
file_put_contents($file, 'File');
wp_mail('a@example.test', '<b>Offer</b>', 'Text', ['Cc: copy@example.test'], [$file]);
wp_delete_file($file);
$id = (string) newest();
$html = log_screen(['entry' => $id]);
$at = array_map(static fn(string $part): int => (int) strpos($html, $part), [
    '&lt;b&gt;Offer&lt;/b&gt;',
    'is-good">Accepted',
    'To a@example.test ·',
    'value="Download offer.txt"',
    '>Text</pre>',
    'value="Send again to the original recipients"',
    'name="forward_to"',
    'value="Download as EML file"',
    '<details class="s-edv-mail-card" id="s-edv-mail-entry-details">',
    'copy@example.test',
    'value="Delete log entry"',
]);
$sorted = $at;
sort($sorted);
check(
    'an accepted email shows head, files, content, actions, details and deleting in this order',
    !in_array(0, $at, true) && $at === $sorted && main_button($html) === '0',
    $at,
);
check(
    'sending it again asks first',
    str_contains($html, 'data-confirm="Send this email to its original recipients again?"'),
);
check('it is not marked as without delivery feedback', !str_contains($html, 'No feedback received'));
Delivery::generate();
check('unless a mail service reports back', str_contains(log_screen(['entry' => $id]), 'No feedback received'));
$wpdb->update(Delivery::table(), ['state' => 'bounced'], ['id' => $id]);
$html = log_screen(['entry' => $id]);
check(
    'a bounce stands in the head',
    strpos($html, 'Undeliverable according to the mail service') < strpos($html, '>Text</pre>') &&
        substr_count($html, 'Delivery feedback') === 1,
    $html,
);

// Several entries at once
start(['keep_failed' => true]);
$ids = [(string) entry('message'), (string) entry('message')];
answer(503, ['message' => 'Unavailable']);
submit('bulk', ['entries' => $ids, 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'an unclear result is named and not counted as refused',
    $notice[0]['type'] === 'warning' &&
        str_contains($notice[0]['message'], 'Result unclear: 2.') &&
        !str_contains($notice[0]['message'], 'Not accepted'),
    $notice,
);
answer(200, ['id' => 'accepted']);
submit('bulk', ['entries' => $ids, 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'from the earlier entries they are not sent once more',
    Run::$requests === [] && $notice[0]['message'] === 'Already sent again earlier, so left out: 2.',
    $notice,
);
$partly = entry('recipient');
$details = Log::details(Log::entry($partly));
$wpdb->update(
    Log::table(),
    ['details' => wp_json_encode(['problem' => ['partial' => true]] + $details)],
    ['id' => $partly],
);
submit('bulk', ['entries' => [(string) $partly], 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'an email that some of its recipients already have is left out',
    Run::$requests === [] && $notice[0]['message'] === 'Already accepted for some of the recipients, so left out: 1.',
    $notice,
);
$html = log_screen(['entry' => (string) $partly]);
check(
    'its own page warns of the second email and does not recommend it',
    str_contains($html, 'data-confirm="The mail server has already accepted this email for the other recipients.') &&
        main_button($html) === '0',
    $html,
);
$ids = [(string) entry('message'), (string) entry('message')];
submit('bulk', ['entries' => $ids, 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'accepted emails are counted',
    $notice[0]['type'] === 'success' && $notice[0]['message'] === 'Accepted again: 2.',
    $notice,
);
$damaged = entry('message');
$details = Log::details(Log::entry($damaged));
$wpdb->update(Log::table(), ['details' => wp_json_encode(['sealed' => 'damaged'] + $details)], ['id' => $damaged]);
submit('bulk', ['entries' => [(string) $damaged], 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'a content that cannot be read is not called missing, and while the archive is off the notice leads to it',
    $notice[0]['message'] === 'Not sent, because the log has no complete, readable copy of the content: 1.' &&
        $notice[0]['help'] === ['place' => 'archive'],
    $notice,
);
Settings::update(['store_body' => true]);
submit('bulk', ['entries' => [(string) $damaged], 'operation' => 'resend']);
Settings::update(['store_body' => false]);
check('with the archive on it does not', Flash::take(1)[0]['help'] === []);
update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
submit('entry', ['entry' => (string) entry('message'), 'operation' => 'resend']);
$notice = Flash::take(1);
delete_option(SiteCopy::OPTION);
check(
    'as long as the website may be a test copy the notice says what the email waits for',
    $notice[0]['message'] === 'The email is held back until you have answered whether this website is a test copy.',
    $notice,
);
Settings::update(['enabled' => false]);
$newest = newest();
submit('bulk', ['entries' => $ids, 'operation' => 'resend']);
$notice = Flash::take(1);
check(
    'with sending off nothing is sent and the notice says why',
    newest() === $newest && str_contains($notice[0]['message'], 'because sending is off'),
    $notice,
);

// The CSV file
start();
update_option('timezone_string', 'Europe/Berlin');
entry('', ['to' => '=1+1@example.test']);
$row = ['created_at' => '2026-12-26 23:30:00', 'sent_at' => null] + Log::export_rows(PHP_INT_MAX)[0];
$cells = \Closure::bind(static fn(): array => Actions::csv_cells($row), null, Actions::class)();
check(
    'the CSV file shows the time of the website',
    $cells[0] === '2026-12-27 00:30:00' && $cells[2] === 'Accepted',
    $cells,
);
delete_option('timezone_string');
[$file, $headers, $uncached] = downloaded('csv');
$lines = explode("\r\n", $file);
$cells = array_map(static fn(string $line): array => str_getcsv($line, ';', '"', ''), $lines);
$oldest = $cells[Log::EXPORT_BATCH + 1] ?? [];
check(
    'it begins with the mark for UTF-8 and one line of headings',
    $lines[0] === "\u{FEFF}\"Time\";\"Log number\";\"Status\";\"Recipients\";\"Subject\"",
    $lines[0],
);
check(
    'it has every email of the chosen status once, the newest first',
    array_column($cells, 4) ===
        array_merge(
            ['Subject'],
            array_map(static fn(int $number): string => "Order $number", range(Log::EXPORT_BATCH, 1)),
            ["'=1+1;\"Größe\" \\"],
        ),
    array_column($cells, 4),
);
check(
    'quotes and separators stay inside their cell',
    array_slice($oldest, 2) === ['Recipient rejected', 'a@example.test, b@example.test', "'=1+1;\"Größe\" \\"],
    $oldest,
);
check(
    'the last line ends like the others',
    array_slice($lines, -1) === [''] && count($lines) === Log::EXPORT_BATCH + 3,
    array_slice($lines, -2),
);
check(
    'the browser saves it and keeps no copy',
    $uncached &&
        $headers === [
            'Content-Type: text/csv; charset=UTF-8',
            'X-Content-Type-Options: nosniff',
            'Content-Disposition: attachment; filename="s-edv-mail-email-log.csv"',
        ],
    $headers,
);

// The database gives no answer
$refuse = static fn(string $part): \Closure => static fn($query) => str_contains((string) $query, $part)
    ? 'SELECT id FROM missing_table'
    : $query;
start();
entry('recipient');
$wpdb->suppress_errors(true);
foreach (
    ['the number' => 'SELECT COUNT(*) FROM `' . Log::table(), 'the entries' => 'ORDER BY id DESC LIMIT'] as $what => $part
) {
    add_filter('query', $refuse($part));
    $html = log_screen();
    remove_all_filters('query');
    check(
        "the list does not look empty if the database does not give $what",
        str_contains($html, esc_html(Log::unreadable())) && !str_contains($html, 'No emails'),
        $html,
    );
}
add_filter('query', $refuse('ORDER BY id DESC LIMIT'));
$target = submit('csv', ['status' => 'failed']);
remove_all_filters('query');
check('without an answer there is no CSV file and the list opens again', $target === ['status' => 'failed'], $target);
$wpdb->suppress_errors(false);

// Files of an email
[$file, $headers, $uncached] = downloaded('1');
check('an attachment arrives byte by byte', $file === BYTES, bin2hex($file));
check(
    'the browser saves it under its name and does not open it',
    $uncached &&
        $headers === [
            'Content-Type: application/octet-stream',
            'X-Content-Type-Options: nosniff',
            "Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('見積-A4.bin'),
        ],
    $headers,
);
[$file, $headers] = downloaded('2');
check(
    'one without a usable name gets one',
    $file === 'Third' && str_ends_with($headers[2] ?? '', "''attachment.bin"),
    $headers,
);
[$file, $headers] = downloaded('eml');
check(
    'an email is saved as a file for a mail program',
    preg_match('/^[A-Z][\w-]+: /', $file) === 1 &&
        str_contains($file, 'Subject: Offer') &&
        str_contains($file, 'Text of the offer') &&
        preg_match("/''s-edv-mail-email-\\d+\\.eml$/D", $headers[2] ?? '') === 1,
    [$headers, $file],
);

// Blocked addresses and deleting
start();
check('without a blocked address there is no link to them', !str_contains(log_screen(), 's-edv-mail-blocked'));
Blocked::bounce(entry('', ['to' => 'gone@example.test']), 'gone@example.test', 'No such user');
$html = log_screen(['days' => '7']);
check(
    'with one the filters lead to it',
    str_contains($html, '<a href="#s-edv-mail-blocked">Blocked addresses (1)</a>') &&
        str_contains($html, 'gone@example.test</td>'),
    $html,
);
$fields = hidden('s_edv_mail_release', $html);
$to = submit('release', $fields);
check(
    'releasing it stays in the same view of the list',
    Blocked::total() === 0 && $to == ['days' => '7', '#' => 's-edv-mail-blocked'],
    $to,
);
for ($number = 0; $number <= Log::PER_PAGE; $number++) {
    Blocked::bounce(entry('', ['to' => "gone$number@example.test"]), "gone$number@example.test", 'No such user');
}
Blocked::bounce(entry('', ['to' => 'gone@example.test']), 'gone@example.test', 'No such user');
$to = submit('release', hidden('s_edv_mail_release', log_screen(['blocked' => '2'])));
check(
    'releasing one of many stays on the page of the list',
    $to == ['blocked' => '2', '#' => 's-edv-mail-blocked'],
    $to,
);
$to = submit('clear', ['what' => 'entries']);
check(
    'emptying the log leads back to it',
    $to === [] && Log::total() === 0 && str_contains(log_screen(), 'No emails yet.'),
    $to,
);

// The way an email took
start();
Connections::save(['new' => ['label' => 'Second', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
Connections::save([
    'backup' => 'second',
    'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'second']],
]);
$sent = static function (string $subject, array $body): array {
    answer(200, $body);
    wp_mail('a@example.test', $subject, 'Text');
    $html = log_screen(['entry' => (string) newest()]);
    preg_match('~<th scope="row">Connection</th><td>([^<]*)</td>~', $html, $way);
    return [
        html_entity_decode($way[1] ?? ''),
        str_contains($html, 'Why the backup connection was used') && str_contains($html, 'cURL error 7'),
    ];
};
$ways = [$sent('Invoice 7', ['messageId' => '1']), $sent('Hello', ['id' => '1'])];
$first = static fn($result, $arguments, $url) => str_contains($url, 'resend')
    ? new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect')
    : $result;
add_filter('pre_http_request', $first, PHP_INT_MAX, 3);
$ways[] = $sent('Hello', ['messageId' => '1']);
remove_filter('pre_http_request', $first, PHP_INT_MAX);
check(
    'an entry says which connection the email took and why',
    $ways === [
        ['Second · rule 1: Subject contains “Invoice”', false],
        [Connections::choices()[Connections::PRIMARY] . ' · no rule matched', false],
        ['Second · backup connection used', true],
    ],
    $ways,
);

// An email that waited
start();
$id = entry('');
$shown = [];
foreach (['59 seconds' => 59, '10 minutes' => 600] as $wait => $seconds) {
    $created = gmdate('Y-m-d H:i:s', time() - $seconds);
    $wpdb->update(
        Log::table(),
        ['created_at' => $created, 'sent_at' => gmdate('Y-m-d H:i:s', strtotime($created . ' UTC') + $seconds)],
        ['id' => $id],
    );
    $time = Admin::time($created);
    $shown[$wait] = [
        str_contains(log_screen(), "Created: $time<"),
        str_contains(log_screen(['entry' => (string) $id]), "<th scope=\"row\">Created</th><td>$time</td>"),
    ];
}
check(
    'an email that waited longer than a minute also shows when it was created',
    $shown === ['59 seconds' => [false, false], '10 minutes' => [true, true]],
    $shown,
);

// Numbers per day
start(['retention' => 60]);
$wpdb->update(
    Log::table(),
    ['created_at' => gmdate('Y-m-d H:i:s', time() - 6 * DAY_IN_SECONDS)],
    ['id' => entry('connection')],
);
entry('');
entry('');
$days = static function (string $html): array {
    preg_match_all('~<th scope="row">([^<]+)</th>\s*<td>(\d+)</td>\s*<td>(\d+)</td>~', $html, $rows, PREG_SET_ORDER);
    return array_map(static fn(array $row): array => array_slice($row, 1), $rows);
};
$date = static fn(int $ago): string => gmdate(get_option('date_format'), time() - $ago * DAY_IN_SECONDS);
$html = log_screen(['days' => '7'], 'reports');
$rows = $days($html);
check(
    'the reports count every day of the period',
    count($rows) === 7 &&
        $rows[0] === [$date(6), '0', '1'] &&
        $rows[1] === [$date(5), '0', '0'] &&
        $rows[6] === [$date(0), '2', '0'],
    $rows,
);
check(
    'the chart has a bar for each number, the highest day fills it',
    substr_count($html, 'class="s-edv-mail-bar"') === 7 &&
        substr_count($html, 'class="s-edv-mail-bar is-bad"') === 7 &&
        substr_count($html, ' height="210"') === 1 &&
        substr_count($html, ' height="105"') === 1 &&
        str_contains($html, '<title>' . $date(0) . ': 2 accepted, 0 failed</title>') &&
        str_contains($html, 'Peak: 2 per day'),
    $html,
);
$periods = [];
foreach (['7' => 60, '30' => 60, '60' => 60, '5' => 60, '14' => 7] as $asked => $retention) {
    Settings::update(['retention' => $retention]);
    $html = log_screen(['days' => (string) $asked], 'reports');
    preg_match_all('~<a class="button [^>]*>(\d+) days</a>~', $html, $offered);
    $periods[] = [
        implode(' ', $offered[1]),
        preg_match('~aria-current="true"[^>]*>(\d+) days<~', $html, $chosen) === 1 ? (int) $chosen[1] : 0,
        count($days($html)),
    ];
}
check(
    'only periods within the storage time can be chosen',
    $periods === [['7 30 60', 7, 7], ['7 30 60', 30, 30], ['7 30 60', 60, 60], ['7 30 60', 30, 30], ['7', 7, 7]],
    $periods,
);

// Reports
start();
$id = entry('', ['subject' => 'Newsletter']);
$html = log_screen([], 'reports');
check(
    'the reports leave out what is not used',
    !str_contains($html, 'Delivery confirmed') &&
        !str_contains($html, 'Undeliverable') &&
        !str_contains($html, 's-edv-mail-queue') &&
        !str_contains($html, 'Opens and clicks'),
    $html,
);
Delivery::generate();
check('with delivery feedback they show it', str_contains(log_screen([], 'reports'), 'Delivery confirmed'));
Settings::update(['queue' => true]);
$html = log_screen([], 'reports');
check(
    'an empty queue is one sentence',
    str_contains($html, 'No email is waiting at the moment.') && !str_contains($html, '<span>Waiting</span>'),
    $html,
);
Settings::update(['queue' => false, 'rate' => 1, 'rate_period' => 'hour']);
wp_mail('a@example.test', 'First', 'Text');
wp_mail('a@example.test', '', 'Text');
wp_mail('a@example.test', 'Third', 'Text');
$wpdb->query($wpdb->prepare("UPDATE %i SET payload = 'damaged' ORDER BY id DESC LIMIT 1", Queue::table()));
$html = log_screen([], 'reports');
$queue = substr($html, (int) strpos($html, 'id="s-edv-mail-queue"'));
check(
    'a send limit shows the waiting emails and leads to the limit',
    str_contains($queue, '<strong>2</strong> <span>Waiting</span>') &&
        !str_contains($queue, '<strong>0</strong>') &&
        link_to('Change the send limit', $queue) === ['page' => Admin::OPTIONS, '#' => 's-edv-mail-limit'],
    $queue,
);
check(
    'a waiting email without a subject and one that cannot be read say so',
    str_contains($queue, '(no subject)') &&
        substr_count($queue, 'cannot be read with the current encryption key') === 1,
    $queue,
);
$told = ['on' => str_contains($html, 'the last waiting email goes out around')];
Settings::update(['enabled' => false]);
$told['off'] = str_contains(log_screen([], 'reports'), 'the last waiting email goes out around');
Settings::update(['enabled' => true]);
update_option(SiteCopy::OPTION, ['live' => [strrev(rawurlencode('former.example.test'))]]);
$told['asked'] = str_contains(log_screen([], 'reports'), 'the last waiting email goes out around');
delete_option(SiteCopy::OPTION);
check(
    'when the last email goes out is only told while emails go out',
    $told === ['on' => true, 'off' => false, 'asked' => false],
    $told,
);
Tracking::save($id, gmdate('Y-m-d H:i:s'), ['token', 'a@example.test']);
$html = log_screen([], 'reports');
check(
    'measured emails are shown by subject',
    preg_match('~>Newsletter</span></td>\s*<td>1</td>\s*<td>0</td>\s*<td>0</td>~', $html) === 1,
    $html,
);
check('the log counts them as well', str_contains(log_screen(), '2 emails wait in the queue.'));

finish();
