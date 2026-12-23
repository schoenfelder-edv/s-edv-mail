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
            echo '<p role="status"><strong>' . esc_html($messages[$result]) . '</strong></p>';
        }
        $rows = Log::of_order($order->get_id(), self::SHOWN);
        if ($rows === []) {
            echo '<p>' . esc_html__('The email log has no entry for this order. Emails that still wait in the queue are not listed.', 's-edv-mail') . '</p>';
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
                <?php foreach ($rows as $row) : ?>
                    <?php $delivery = Delivery::state((int) $row['id']); ?>
                    <tr>
                        <td><?php echo esc_html(Admin::time(Log::sent_time($row))); ?></td>
                        <td><?php echo esc_html($row['subject']); ?></td>
                        <td><?php echo esc_html($row['recipients']); ?></td>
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
        $address = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&order=' . $order->get_id()), self::ACTION . '-' . $order->get_id());
        echo '<p><a class="button" href="' . esc_url($address) . '">' . esc_html__('Send the order email to the customer again', 's-edv-mail') . '</a></p>';
    }

    /**
     * Sends the customer email for the current state of the order again and returns to the order.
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
        wp_safe_redirect(add_query_arg('s_edv_mail_result', self::resend($order), $order->get_edit_order_url()));
        exit;
    }

    /**
     * Lets WooCommerce create and send the email, so it shows the current data of the order. A state without an email
     * of its own, or one whose email is turned off, sends the order details. Returns sent, queued or failed.
     */
    private static function resend(\WC_Order $order): string
    {
        $sent = false;
        $listener = static function ($result) use (&$sent): void {
            $sent = $sent || $result === true;
        };
        $before = Queue::added();
        add_action('woocommerce_email_sent', $listener);
        $mailer = WC()->mailer();
        $email = $mailer->get_emails()[self::EMAILS[$order->get_status()] ?? ''] ?? null;
        if ($email !== null && $email->is_enabled()) {
            $email->trigger($order->get_id(), $order);
        } else {
            $mailer->customer_invoice($order);
        }
        remove_action('woocommerce_email_sent', $listener);
        if (!$sent) {
            return 'failed';
        }
        return Queue::added() > $before ? 'queued' : 'sent';
    }
}
