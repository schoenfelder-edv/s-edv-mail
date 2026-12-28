<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 *
 * The parts of WooCommerce the plugin asks for the order of tests/shop.php.
 */

/**
 * One paid order with the number 7.
 */
final class WC_Order
{
    public static string $subject = 'Your order';

    /**
     * Number of the order.
     */
    public function get_id(): int
    {
        return 7;
    }

    /**
     * State of the order.
     */
    public function get_status(): string
    {
        return 'processing';
    }

    /**
     * Address of the customer.
     */
    public function get_billing_email(): string
    {
        return 'customer@example.test';
    }

    /**
     * Address of the order screen.
     */
    public function get_edit_order_url(): string
    {
        return admin_url('post.php?post=7');
    }
}

/**
 * What plugins tell the shop about the features they work with.
 */
final class ShopFeatures
{
    public static array $declared = [];

    /**
     * Notes a feature with the file of the plugin.
     */
    public static function declare_compatibility(string $feature, string $file, bool $compatible = true): bool
    {
        self::$declared[] = [$feature, $file, $compatible];
        return true;
    }
}
class_alias(ShopFeatures::class, 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil');

/**
 * The mailer of the shop with its one email.
 */
final class ShopMailer
{
    /**
     * The mailer.
     */
    public function mailer(): self
    {
        return $this;
    }

    /**
     * The emails by class.
     */
    public function get_emails(): array
    {
        return ['WC_Email_Customer_Processing_Order' => $this];
    }

    /**
     * Name of the email.
     */
    public function get_title(): string
    {
        return 'Processing order';
    }

    /**
     * Whether the email is turned on.
     */
    public function is_enabled(): bool
    {
        return true;
    }

    /**
     * Sends the email of an order.
     */
    public function trigger(int $id, WC_Order $order): void
    {
        $headers = \SchoenfelderEDV\Mail\Shop::mark('Content-Type: text/plain', '', $order);
        do_action('woocommerce_email_sent', wp_mail($order->get_billing_email(), WC_Order::$subject, 'Text', $headers));
    }
}

/**
 * The shop.
 */
function WC(): ShopMailer
{
    return new ShopMailer();
}

/**
 * Name of the order screen of a shop that keeps its orders in tables of their own.
 */
function wc_get_page_screen_id(string $for): string
{
    return $for === 'shop-order' ? 'woocommerce_page_wc-orders' : '';
}

/**
 * The order.
 */
function wc_get_order($order): WC_Order
{
    return new WC_Order();
}
