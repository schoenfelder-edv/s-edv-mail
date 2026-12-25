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
     * Hooks into WooCommerce. Without WooCommerce none of these hooks is ever called.
     */
    public static function register(): void
    {
        add_action('before_woocommerce_init', static function (): void {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', PLUGIN_FILE, true);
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
        if (!$object instanceof \WC_Order || !is_string($headers) || !Transport::active()) {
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
        if (!function_exists('wc_get_page_screen_id') || !in_array($screen, ['shop_order', wc_get_page_screen_id('shop-order')], true) || !current_user_can('edit_shop_orders')) {
            return;
        }
        add_meta_box('s-edv-mail-order', __('Emails of this order', 's-edv-mail'), [self::class, 'render'], $screen, 'normal');
    }

    /**
     * Prints the logged emails of an order and the button to send its email again.
     */
    public static function render($object): void
    {
        $order = wc_get_order($object instanceof \WP_Post ? $object->ID : $object);
        if (!$order instanceof \WC_Order) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the message to show.
        $result = isset($_GET['s_edv_mail_result']) ? sanitize_key(wp_unslash($_GET['s_edv_mail_result'])) : '';
        $messages = Log::resend_messages();
        if (isset($messages[$result])) {
            $text = $result === 'queued' && SiteCopy::held()
                ? __('The email is held back until you have answered whether this website is a test copy.', 's-edv-mail')
                : $messages[$result] . (SiteCopy::state() === 'copy' ? ' ' . SiteCopy::text() : '');
            echo '<p role="status"><strong>' . esc_html($text) . '</strong></p>';
        }
        $waiting = Queue::of_order($order->get_id());
        $rows = Log::of_order($order->get_id(), self::SHOWN);
        if ($rows === [] && $waiting === []) {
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
                        <td><?php echo esc_html($row['subject']); ?></td>
                        <td><?php echo esc_html($row['recipients']); ?></td>
                        <td><?php echo esc_html(Queue::states()[$row['state']]); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($rows as $row) : ?>
                    <?php $delivery = Delivery::state((int) $row['id']); ?>
                    <tr>
                        <td><?php echo esc_html(Admin::time(Log::sent_time($row))); ?></td>
                        <td><?php echo esc_html($row['subject']); ?></td>
                        <td><?php echo esc_html(Log::direct_recipients($row)); ?></td>
                        <td><?php echo esc_html($delivery !== '' ? Delivery::state_label($delivery) : Log::status_label($row['failure'])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
        }
        if ($order->get_billing_email() === '') {
            echo '<p>' . esc_html__('The order has no email address of the customer.', 's-edv-mail') . '</p>';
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
            $question = _n('%s email about this order still waits in the queue. If you send again, the customer can get it twice.', '%s emails about this order still wait in the queue. If you send again, the customer can get them twice.', $number, 's-edv-mail');
            echo '<p role="status"><strong>' . esc_html(sprintf($question, number_format_i18n($number))) . '</strong></p>';
            $address .= '&confirmed=' . $number;
            $label = __('Send anyway', 's-edv-mail');
        }
        echo '<p><a class="button" href="' . esc_url(wp_nonce_url($address, self::ACTION . '-' . $order->get_id())) . '">' . esc_html($label) . '</a></p>';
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
                /* translators: 1: name of an email of WooCommerce, 2: email address. */
                ? ['send' => $class, 'text' => sprintf(__('Sends the email “%1$s” to %2$s, with the current data of the order.', 's-edv-mail'), $title, $to)]
                /* translators: %s: name of an email of WooCommerce. */
                : ['send' => '', 'text' => sprintf(__('The email “%s” is turned off in WooCommerce.', 's-edv-mail'), $title)];
        }
        $open = $order->needs_payment();
        if (in_array($status, ['pending', 'failed'], true) && $open && $order->get_date_paid() === null) {
            /* translators: %s: email address. */
            return ['send' => 'invoice', 'text' => sprintf(__('Sends the order details to %s. The email asks the customer to pay this order.', 's-edv-mail'), $to)];
        }
        if (in_array($status, ['pending', 'failed', 'cancelled', 'refunded'], true) && !$open) {
            /* translators: %s: email address. */
            return ['send' => 'invoice', 'text' => sprintf(__('Sends the order details to %s, with the current data of the order.', 's-edv-mail'), $to)];
        }
        /* translators: %s: state of an order. */
        return ['send' => '', 'text' => sprintf(__('WooCommerce has no matching customer email for the state “%s”.', 's-edv-mail'), wc_get_order_status_name($status))];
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
        $allowed = current_user_can('edit_shop_orders') && (current_user_can('manage_woocommerce') || current_user_can('edit_shop_order', $id));
        $order = $allowed && function_exists('wc_get_order') ? wc_get_order($id) : null;
        if (!$order instanceof \WC_Order) {
            wp_die(esc_html__('You are not allowed to send this email.', 's-edv-mail'), '', ['response' => 403]);
        }
        $waiting = count(Queue::of_order($id));
        $confirmed = isset($_GET['confirmed']) ? absint(wp_unslash($_GET['confirmed'])) : 0;
        $result = $waiting > 0 && $confirmed !== $waiting ? 'waiting' : self::resend($order);
        wp_safe_redirect(add_query_arg('s_edv_mail_result', $result, $order->get_edit_order_url()));
        exit;
    }

    /**
     * Lets WooCommerce create and send the email of plan(), so it shows the current data of the order. Returns sent, queued
     * or failed, the last one also if there is no suitable email.
     */
    private static function resend(\WC_Order $order): string
    {
        $plan = self::plan($order)['send'];
        if ($plan === '') {
            return 'failed';
        }
        $sent = false;
        $listener = static function ($result) use (&$sent): void {
            $sent = $sent || $result === true;
        };
        $before = Queue::added();
        add_action('woocommerce_email_sent', $listener);
        $mailer = WC()->mailer();
        if ($plan === 'invoice') {
            $mailer->customer_invoice($order);
        } else {
            $mailer->get_emails()[$plan]->trigger($order->get_id(), $order);
        }
        remove_action('woocommerce_email_sent', $listener);
        if (!$sent) {
            return 'failed';
        }
        return Queue::added() > $before ? 'queued' : 'sent';
    }
}
