<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Keeps messages for a user until the next settings screen is shown.
 */
final class Flash
{
    private const PREFIX = 's_edv_mail_flash_';
    private const FORM = 's_edv_mail_form_';

    /**
     * Fields of the setup form that may be kept. Passwords and keys are not among them.
     */
    private const FORM_FIELDS = [
        'mailer',
        'host',
        'port',
        'encryption',
        'auth',
        'username',
        'from',
        'from_name',
        'reply_to',
        'bcc',
        'bounce_to',
        'oauth_client_id',
        'oauth_tenant',
        'api_domain',
        'api_region',
    ];
    private const FORM_BOXES = ['enabled', 'force_from', 'force_from_name'];

    /**
     * Keeps a message for a user for five minutes, at most the newest 60. The optional help carries an explanation with steps, as built by the Guidance class.
     * $place names the card of the setup screen that shows the message, without it the message stands at the top.
     */
    public static function add(int $user, string $type, string $message, array $help = [], string $place = ''): void
    {
        $messages = self::read($user);
        $messages[] = ['type' => $type, 'message' => $message, 'help' => $help, 'place' => $place];
        set_transient(self::PREFIX . $user, array_slice($messages, -60), 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Returns the messages for a user and deletes them.
     */
    public static function take(int $user): array
    {
        $messages = self::read($user);
        if ($messages) {
            delete_transient(self::PREFIX . $user);
        }
        return $messages;
    }

    /**
     * Keeps the entries of a setup form that was refused for five minutes, so the user can correct them.
     */
    public static function keep_form(int $user, array $input): void
    {
        $form = [];
        // A field that is hidden or set in wp-config.php does not arrive and keeps its saved value. A box that is not ticked does not arrive either.
        foreach (array_intersect(self::FORM_FIELDS, array_keys($input)) as $field) {
            $form[$field] = mb_substr(Settings::clean_line($input[$field]), 0, 320);
        }
        foreach (self::FORM_BOXES as $box) {
            $form[$box] = !empty($input[$box]);
        }
        set_transient(self::FORM . $user, $form, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Returns the kept entries of the setup form and deletes them. Empty if there are none.
     */
    public static function take_form(int $user): array
    {
        $form = get_transient(self::FORM . $user);
        delete_transient(self::FORM . $user);
        return is_array($form) ? $form : [];
    }

    /**
     * Returns the messages for a user and keeps them.
     */
    private static function read(int $user): array
    {
        $messages = get_transient(self::PREFIX . $user);
        return is_array($messages) ? $messages : [];
    }

    /**
     * Leads the browser to a screen of the dashboard, which shows the messages, and ends the request. The dashboard may
     * answer under another host name than the website, which is the only one WordPress accepts by default.
     *
     * @return never
     */
    public static function show_on(string $url): void
    {
        $dashboard = (string) wp_parse_url(admin_url(), PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static fn(array $hosts): array => array_merge($hosts, [$dashboard]));
        wp_safe_redirect($url);
        exit;
    }
}
