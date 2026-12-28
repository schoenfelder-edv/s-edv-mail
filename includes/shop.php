<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Connects the email log with the orders of WooCommerce: every order shows its emails and can send its email again.
 */
final class Shop
{
    /**
     * Carries the number of the order to the log, also through the queue. It is taken out before the email leaves.
     */
    public const HEADER = 'X-S-EDV-Mail-Order';

    private const ACTION = 's_edv_mail_order_mail';
    private const SHOWN = 20;

    /**
     * Customer email of WooCommerce for the states of an order that have one of their own.
     */
    private const EMAILS = [
        'on-hold' => 'WC_Email_Customer_On_Hold_Order',
        'processing' => 'WC_Email_Customer_Processing_Order',
        'completed' => 'WC_Email_Customer_Completed_Order',
    ];

    /**
     * Numbers of the failed entries that the email being sent from an order repeats.
     */
    private static array $repeats = [];

    /**
     * Hooks into WooCommerce. Without WooCommerce none of these hooks is ever called.
     */
    public static function register(): void
    {
        add_action('before_woocommerce_init', static function (): void {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                    'custom_order_tables',
                    PLUGIN_FILE,
                    true,
                );
            }
        });
        add_filter('woocommerce_email_headers', [self::class, 'mark'], PHP_INT_MAX, 3);
        add_action('add_meta_boxes', [self::class, 'box']);
        add_action('admin_post_' . self::ACTION, [self::class, 'send']);
    }

    /**
     * Adds the number of the order to an email about it.
     */
    public static function mark($headers, $email = '', $object = null)
    {
        if (!($object instanceof \WC_Order) || !is_string($headers) || !Transport::active()) {
            return $headers;
        }
        return rtrim($headers) . "\r\n" . self::HEADER . ': ' . $object->get_id() . "\r\n";
    }

    /**
     * Number of the order an email belongs to, or 0.
     */
    public static function order(array $mail): int
    {
        return absint(Payload::header($mail, self::HEADER));
    }

    /**
     * Adds the box to the order screen, with both ways WooCommerce stores its orders.
     */
    public static function box($screen): void
    {
        if (
            !function_exists('wc_get_page_screen_id') ||
            !in_array($screen, ['shop_order', wc_get_page_screen_id('shop-order')], true) ||
            !current_user_can('edit_shop_orders')
        ) {
            return;
        }
        add_meta_box(
            's-edv-mail-order',
            __('Emails for this order', 's-edv-mail'),
            [self::class, 'render'],
            $screen,
            'normal',
        );
    }

    /**
     * Prints the logged emails of an order and the button to send its email again. While the email is being
     * sent, a second click on it does nothing. The middle mouse button never does anything there.
     */
    public static function render($object): void
    {
        $order = wc_get_order($object instanceof \WP_Post ? $object->ID : $object);
        if (!($order instanceof \WC_Order)) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the message to show.
        $result = isset($_GET['s_edv_mail_result']) ? sanitize_key(wp_unslash($_GET['s_edv_mail_result'])) : '';
        $messages = Log::resend_messages();
        if (isset($messages[$result])) {
            $text = $messages[$result] . (SiteCopy::state() === 'copy' ? ' ' . SiteCopy::text() : '');
            echo '<p role="status"><strong>' . esc_html($text) . '</strong></p>';
        }
        $waiting = Queue::of_order($order->get_id());
        $rows = Log::of_order($order->get_id(), self::SHOWN);
        if ($rows === null || $waiting === null) {
            echo '<p>' . esc_html(Log::unreadable()) . '</p>';
        } elseif ($rows === [] && $waiting === []) {
            echo '<p>' . esc_html__('The email log has no entry for this order.', 's-edv-mail') . '</p>';
        } else {
            ?>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Time', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Subject', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Recipient', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Status', 's-edv-mail'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($waiting as $row) : ?>
                    <tr>
                        <td><?php echo esc_html(Admin::time($row['created_at'])); ?></td>
                        <td><?php echo esc_html($row['readable'] ? self::subject($row) : __('The content cannot be read with the current encryption key.', 's-edv-mail')); ?></td>
                        <td><?php echo esc_html($row['recipients']); ?></td>
                        <td><?php echo esc_html(Queue::states()[$row['state']]); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($rows as $row) : ?>
                    <?php $delivery = Delivery::state((int) $row['id']); ?>
                    <tr>
                        <td><?php echo esc_html(Admin::time(Log::sent_time($row))); ?></td>
                        <td><?php echo esc_html(self::subject($row)); ?></td>
                        <td><?php echo esc_html(Log::direct_recipients($row)); ?></td>
                        <td><?php echo esc_html($delivery !== '' ? Delivery::state_label($delivery) : Log::status_label($row['failure'])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
        }
        if ($order->get_billing_email() === '') {
            echo '<p>' . esc_html__('The order has no customer email address.', 's-edv-mail') . '</p>';
            return;
        }
        $plan = self::plan($order);
        echo '<p>' . esc_html($plan['text']) . '</p>';
        if ($plan['send'] === '') {
            return;
        }
        $address = admin_url('admin-post.php?action=' . self::ACTION . '&order=' . $order->get_id());
        $label = __('Send the order email to the customer again', 's-edv-mail');
        if ($result === 'waiting' && $waiting !== []) {
            $number = count($waiting);
            /* translators: %s: number of emails. */
            $question = _n('%s email about this order is still waiting in the queue. If you send again, the customer can get it twice.', '%s emails about this order are still waiting in the queue. If you send again, the customer can get them twice.', $number, 's-edv-mail');
            echo '<p role="status"><strong>' .
                esc_html(sprintf($question, number_format_i18n($number))) .
                '</strong></p>';
            $address .= '&confirmed=' . $number;
            $label = __('Send anyway', 's-edv-mail');
        }
        // A second click while the email is still being sent would send it twice. The button comes back after three minutes,
        // because the browser can stay on this page. The middle mouse button would send in a new tab, past the onclick.
        echo '<p><a class="button" href="' .
            esc_url(wp_nonce_url($address, self::ACTION . '-' . $order->get_id())) .
            '" onauxclick="return false;" onclick="if (this.classList.contains(\'disabled\')) { return false; }' .
            ' this.classList.add(\'disabled\'); setTimeout(() => this.classList.remove(\'disabled\'), 180000);">' .
            esc_html($label) .
            '</a></p>';
    }

    /**
     * Subject of an email in the list, never an empty cell.
     */
    private static function subject(array $row): string
    {
        return $row['subject'] !== '' ? $row['subject'] : __('(no subject)', 's-edv-mail');
    }

    /**
     * What a resend creates for the current state of the order. In send stands the class of the email of this state, invoice
     * for the order details, or nothing if there is no suitable email. The text says it in plain words.
     */
    private static function plan(\WC_Order $order): array
    {
        $status = $order->get_status();
        $class = self::EMAILS[$status] ?? '';
        $to = $order->get_billing_email();
        $emails = WC()->mailer()->get_emails();
        if ($class !== '' && isset($emails[$class])) {
            $title = $emails[$class]->get_title();
            return $emails[$class]->is_enabled()
                ? [
                    'send' => $class,
                    'text' => sprintf(
                        /* translators: 1: name of an email of WooCommerce, 2: email address. */
                        __('Sends the email “%1$s” to %2$s, with the current data of the order.', 's-edv-mail'),
                        $title,
                        $to,
                    ),
                ]
                : [
                    'send' => '',
                    /* translators: %s: name of an email of WooCommerce. */
                    'text' => sprintf(__('The email “%s” is turned off in WooCommerce.', 's-edv-mail'), $title),
                ];
        }
        $open = $order->needs_payment();
        if (in_array($status, ['pending', 'failed'], true) && $open && $order->get_date_paid() === null) {
            return [
                'send' => 'invoice',
                'text' => sprintf(
                    /* translators: %s: email address. */
                    __('Sends the order details to %s. The email asks the customer to pay for this order.', 's-edv-mail'),
                    $to,
                ),
            ];
        }
        if (in_array($status, ['pending', 'failed', 'cancelled', 'refunded'], true) && !$open) {
            return [
                'send' => 'invoice',
                'text' => sprintf(
                    /* translators: %s: email address. */
                    __('Sends the order details to %s, with the current data of the order.', 's-edv-mail'),
                    $to,
                ),
            ];
        }
        return [
            'send' => '',
            'text' => sprintf(
                /* translators: %s: state of an order. */
                __('WooCommerce has no matching customer email for the order status “%s”.', 's-edv-mail'),
                wc_get_order_status_name($status),
            ),
        ];
    }

    /**
     * Sends the customer email for the current state of the order again and returns to the order. While emails about it still
     * wait, their number has to be confirmed first.
     */
    public static function send(): void
    {
        $id = isset($_GET['order']) ? absint(wp_unslash($_GET['order'])) : 0;
        check_admin_referer(self::ACTION . '-' . $id);
        // The same rights WooCommerce asks for on the order screen, also for a role that may only edit its own orders.
        $allowed =
            current_user_can('edit_shop_orders') &&
            (current_user_can('manage_woocommerce') || current_user_can('edit_shop_order', $id));
        $order = $allowed && function_exists('wc_get_order') ? wc_get_order($id) : null;
        if (!($order instanceof \WC_Order)) {
            wp_die(esc_html__('You are not allowed to send this email.', 's-edv-mail'), '', ['response' => 403]);
        }
        $emails = Queue::of_order($id);
        $waiting = count($emails ?? []);
        $confirmed = isset($_GET['confirmed']) ? absint(wp_unslash($_GET['confirmed'])) : 0;
        $result = match (true) {
            $emails === null => 'busy',
            $waiting > 0 && $confirmed !== $waiting => 'waiting',
            default => self::resend($order),
        };
        Flash::show_on(add_query_arg('s_edv_mail_result', $result, $order->get_edit_order_url()));
    }

    /**
     * Numbers of the failed entries that the email being sent from an order repeats. Empty for every other email.
     */
    public static function repeats(): array
    {
        return Log::own() ? self::$repeats : [];
    }

    /**
     * Lets WooCommerce create and send the email of plan(), so it shows the current data of the order. The failed entries it
     * repeats travel along, because an email from the queue goes out long after it was sent again. Returns sent, queued,
     * unclear if the customer may have got it, or failed, the last one also if there is no suitable email.
     */
    private static function resend(\WC_Order $order): string
    {
        $plan = self::plan($order)['send'];
        if ($plan === '') {
            return 'failed';
        }
        $sent = null;
        $depth = Log::depth();
        // Another plugin can send an email of the shop while this one is on its way or as soon as it hears of the result.
        $listener = static function ($result) use (&$sent, $depth): void {
            if ($sent === null && Log::depth() === $depth) {
                $sent = $result === true;
                Log::settle();
            }
        };
        $reader = static function ($mail) use ($order) {
            if (Log::own()) {
                self::$repeats = self::earlier(
                    $order,
                    is_array($mail) ? Log::subject((string) ($mail['subject'] ?? '')) : '',
                );
            }
            return $mail;
        };
        add_action('woocommerce_email_sent', $listener, PHP_INT_MIN);
        add_filter('wp_mail', $reader, PHP_INT_MAX);
        $mailer = WC()->mailer();
        $result = Log::watch(static function () use ($plan, $mailer, $order, &$sent): bool {
            if ($plan === 'invoice') {
                $mailer->customer_invoice($order);
            } else {
                $mailer->get_emails()[$plan]->trigger($order->get_id(), $order);
            }
            return (bool) $sent;
        })['result'];
        remove_filter('wp_mail', $reader, PHP_INT_MAX);
        remove_action('woocommerce_email_sent', $listener, PHP_INT_MIN);
        $repeats = self::$repeats;
        self::$repeats = [];
        foreach ($sent ? $repeats : [] as $id) {
            Log::note_resent($id, $result);
        }
        return $result;
    }

    /**
     * Numbers of the open failed entries of an order with this subject and the customer as recipient. An entry without a stored
     * subject is left out, because the emails of an order look alike then.
     */
    private static function earlier(\WC_Order $order, string $subject): array
    {
        $ids = [];
        foreach ($subject === '' ? [] : Log::of_order($order->get_id(), self::SHOWN) ?? [] as $row) {
            if (
                $row['failure'] !== '' &&
                $row['subject'] === $subject &&
                strcasecmp(Log::direct_recipients($row), $order->get_billing_email()) === 0
            ) {
                $entry = Log::entry((int) $row['id']);
                if ($entry !== null && empty(Log::details($entry)['resent'])) {
                    $ids[] = (int) $row['id'];
                }
            }
        }
        return $ids;
    }
}
