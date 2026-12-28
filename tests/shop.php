<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Log;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Shop;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;

// The box belongs to the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

if (class_exists('WooCommerce')) {
    echo "Skipped: WooCommerce is active, so its place cannot be taken by the stand-ins of this test.\n";
    exit(0);
}

/**
 * What WordPress prints in the place for boxes on this screen of the dashboard.
 */
function boxes(string $screen, $order = null): string
{
    $GLOBALS['wp_meta_boxes'] = [];
    do_action('add_meta_boxes', $screen, $order);
    ob_start();
    do_meta_boxes($screen, 'normal', $order);
    return (string) ob_get_clean();
}

$rights = ['edit_shop_orders' => true, 'manage_woocommerce' => true];
add_filter('user_has_cap', static function (array $all) use (&$rights): array {
    return $rights + $all;
});
wp_set_current_user(1);
do_action('before_woocommerce_init');
check(
    'without WooCommerce there is no box',
    !str_contains(boxes('shop_order'), 's-edv-mail-order'),
    boxes('shop_order'),
);

require __DIR__ . '/shop-stand-ins.php';

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});

/**
 * Sends the email of the order again and returns the result the order screen is opened with.
 */
function resend(): string
{
    $_GET = ['order' => '7'];
    $_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_order_mail-7');
    try {
        Shop::send();
    } catch (\RuntimeException $redirect) {
        parse_str((string) wp_parse_url($redirect->getMessage(), PHP_URL_QUERY), $query);
        return (string) ($query['s_edv_mail_result'] ?? '');
    } finally {
        $_GET = $_REQUEST = [];
    }
    return '';
}

/**
 * The box of the order.
 */
function box(): string
{
    ob_start();
    Shop::render(new \WC_Order());
    return (string) ob_get_clean();
}

reset_plugin();
Settings::save_setup(service_setup());

do_action('before_woocommerce_init');
check(
    'the shop learns that its own tables for orders are supported',
    \ShopFeatures::$declared === [['custom_order_tables', PLUGIN_FILE, true]],
    \ShopFeatures::$declared,
);

// The place of the box
foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
    $html = boxes($screen, new \WC_Order());
    check(
        "the order screen $screen has the box",
        substr_count($html, 'id="s-edv-mail-order"') === 1 &&
            str_contains($html, 'Emails for this order') &&
            str_contains($html, 'The email log has no entry for this order.'),
        $html,
    );
}
check(
    'other screens do not',
    !str_contains(
        boxes('post', new \WC_Order()) . boxes('woocommerce_page_wc-settings', new \WC_Order()),
        's-edv-mail-order',
    ),
);
$rights = ['edit_shop_orders' => false];
check(
    'neither do users who may not edit orders',
    !str_contains(boxes('shop_order', new \WC_Order()), 's-edv-mail-order'),
);
$rights = ['edit_shop_orders' => true, 'manage_woocommerce' => true];
check(
    'a second click on the button does nothing while the email is being sent',
    str_contains(
        box(),
        ' onclick="if (this.classList.contains(\'disabled\')) { return false; } this.classList.add(\'disabled\');',
    ),
    box(),
);
check(
    'neither does the middle mouse button, whose click never reaches onclick',
    str_contains(box(), ' onauxclick="return false;"'),
    box(),
);

// Sending again
answer(200, ['id' => 'accepted']);
check('an accepted email is reported as sent', resend() === 'sent', last_entry());
answer(401, ['message' => 'API key is invalid']);
check('a refused one as failed', resend() === 'failed' && last_entry()['failure'] === 'authentication', last_entry());
answer(500, ['message' => 'Internal error']);
check(
    'one with an unclear result as unclear, so nobody sends it twice',
    resend() === 'unclear' && last_entry()['failure'] === 'uncertain',
    last_entry(),
);

answer(401, ['message' => 'API key is invalid']);
$between = static function () use (&$between): void {
    remove_action('wp_mail_failed', $between);
    answer(200, ['id' => 'accepted']);
    wp_mail('other@example.test', 'In between', 'Text');
    do_action('woocommerce_email_sent', true);
};
add_action('wp_mail_failed', $between);
check('an email of another plugin in between changes nothing about that', resend() === 'failed', Log::rows(1));

foreach (['unclear' => 500, 'queued' => 200] as $wanted => $status) {
    reset_plugin();
    Settings::save_setup(service_setup());
    answer(401, ['message' => 'API key is invalid']);
    resend();
    $open = newest();
    Settings::update(['queue' => $wanted === 'queued']);
    answer($status, ['message' => 'Internal error']);
    $after = static function () use (&$after): void {
        remove_action('woocommerce_email_sent', $after, 0);
        Settings::update(['queue' => false]);
        answer(200, ['id' => 'accepted']);
        do_action('woocommerce_email_sent', wp_mail('other@example.test', 'Afterwards', 'Text'));
    };
    add_action('woocommerce_email_sent', $after, 0);
    $result = resend();
    $resent = Log::details(Log::entry($open))['resent']['result'] ?? '';
    check(
        "an email that another plugin sends after the result leaves it $wanted",
        $result === $wanted && $resent === ($wanted === 'queued' ? 'queued' : 'replaced'),
        [$result, $resent],
    );
}
reset_plugin();
Settings::save_setup(service_setup());

// Earlier attempts of the same email
reset_plugin();
Settings::save_setup(service_setup());
$others = [];
foreach (
    ['owner@example.test' => \WC_Order::$subject, 'customer@example.test' => 'A note about your order'] as $to => $subject
) {
    Log::record(['to' => $to, 'subject' => $subject, 'message' => 'Text', 'headers' => []], 'message', null, [
        'sensitive' => false,
    ]);
    $others[] = newest();
}
$GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET order_id = 7', Log::table()));
answer(401, ['message' => 'API key is invalid']);
resend();
resend();
answer(200, ['id' => 'accepted']);
check('before the order email is accepted all attempts are open', Log::open_failures(7) === 4, Log::rows(1));
resend();
$open = array_column(
    array_filter(Log::rows(1), static fn(array $row): bool => $row['failure'] !== '' && $row['resent'] === ''),
    'id',
);
check(
    'afterwards only emails to others or with another subject are',
    array_map('intval', array_values($open)) === array_reverse($others),
    Log::rows(1),
);
Settings::update(['hide_subject' => true]);
answer(401, ['message' => 'API key is invalid']);
resend();
answer(200, ['id' => 'accepted']);
resend();
check('without stored subjects no entry counts as sent again', Log::open_failures(7) === 3, Log::rows(1));
Settings::update(['hide_subject' => false]);
answer(401, ['message' => 'API key is invalid']);
resend();
Settings::update(['hide_subject' => true]);
answer(200, ['id' => 'accepted']);
resend();
check(
    'an earlier entry with its subject does, even if the subject is left out by now',
    Log::open_failures(7) === 3,
    Log::rows(1),
);
Settings::update(['hide_subject' => false]);

$split = static fn(string $url): string => str_replace('//localhost', '//dashboard.example.test', $url);
add_filter('site_url', $split);
answer(200, ['id' => 'accepted']);
check('a dashboard under another address opens the order again', resend() === 'sent');
remove_filter('site_url', $split);

// The website may be a test copy
$_GET = ['s_edv_mail_result' => 'queued'];
$texts = [box()];
update_option('s_edv_mail_site', ['live' => [strrev(rawurlencode('former.example.test'))], 'copy' => []]);
$texts[] = box();
delete_option('s_edv_mail_site');
$_GET = [];
check(
    'the box says whether a waiting email is held back',
    str_contains($texts[0], '<strong>The email waits in the queue.') &&
        str_contains($texts[1], '<strong>The email is held back until') &&
        !str_contains($texts[1], 'The email waits in the queue.'),
    $texts,
);

// Earlier attempts whose email waits in the queue
$attempts = [];
foreach (['accepted', 'refused', 'expired'] as $end) {
    reset_plugin();
    Settings::save_setup(service_setup());
    Settings::update(['keep_failed' => true]);
    answer(401, ['message' => 'API key is invalid']);
    foreach ([1, 2] as $number) {
        WC()->trigger(7, new \WC_Order());
    }
    Settings::update(['queue' => true]);
    resend();
    if ($end === 'accepted') {
        answer(200, ['id' => 'accepted']);
    }
    if ($end === 'expired') {
        $GLOBALS['wpdb']->query(
            $GLOBALS['wpdb']->prepare('UPDATE %i SET expires_at = %s', Queue::table(), '2026-01-01 00:00:00'),
        );
        Queue::purge();
    }
    Queue::run();
    foreach (array_slice(Log::rows(1), 1) as $row) {
        $attempts[$end][] = [$row['resent'], Log::details(Log::entry((int) $row['id']))['sealed'] !== ''];
    }
}
check(
    'all earlier attempts learn what became of the email from the queue',
    $attempts === [
        'accepted' => [['sent', false], ['sent', false]],
        'refused' => [['replaced', false], ['replaced', false]],
        'expired' => [['', true], ['', true]],
    ],
    $attempts,
);
reset_plugin();
Settings::save_setup(service_setup());
answer(200, ['id' => 'accepted']);
resend();

// Emails without a subject or without readable content
$GLOBALS['wpdb']->update(Log::table(), ['subject' => ''], ['id' => newest()]);
Settings::update(['queue' => true]);
\WC_Order::$subject = '';
check('with the queue the email waits', resend() === 'queued' && Queue::waiting() === 1);
$html = box();
check(
    'a missing subject is named in both lists',
    substr_count($html, '(no subject)') === 2 && !str_contains($html, '<td></td>'),
    $html,
);
$GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare("UPDATE %i SET payload = 'damaged'", Queue::table()));
$html = box();
check(
    'a waiting email that cannot be read says so',
    substr_count($html, '(no subject)') === 1 &&
        str_contains($html, 'The content cannot be read with the current encryption key.'),
    $html,
);

finish();
