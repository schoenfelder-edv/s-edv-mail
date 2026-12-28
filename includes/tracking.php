<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- open and click signals live in their own table.

/**
 * Records opens and clicks, but only for messages and recipients that an integration has cleared.
 */
final class Tracking
{
    public const HEADER = 'X-S-EDV-Mail-Analytics';
    private const QUERY = 's_edv_mail_event';
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_tracking';
    }

    /**
     * Creates the table or brings it up to date. Without $change it only names what is missing. Returns the list of dbDelta().
     */
    public static function install(bool $change = true): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        return dbDelta(
            "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL,
            token char(64) NOT NULL,
            created_at datetime NOT NULL,
            recipient varchar(254) NOT NULL,
            opened tinyint(3) unsigned NOT NULL DEFAULT 0,
            clicked tinyint(3) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY created_at (created_at)
        ) $charset;",
            $change,
        );
    }

    /**
     * True if measuring is turned on and another plugin confirms the consent of this recipient.
     */
    public static function eligible(string $email): bool
    {
        return Settings::get()['tracking'] &&
            is_email($email) &&
            apply_filters('s_edv_mail_tracking_consent', false, $email, get_current_blog_id()) === true;
    }

    /**
     * Adds the measuring pixel and rewrites cleared links of an outgoing message.
     */
    public static function decorate(Mailer $mailer): void
    {
        $opt_in = false;
        foreach ($mailer->getCustomHeaders() as [$header, $value]) {
            if (strcasecmp($header, self::HEADER) === 0) {
                $opt_in = $opt_in || trim($value) === 'yes';
                Payload::remove_header($mailer, $header, $value);
            }
        }
        $addresses = $mailer->s_edv_mail_recipients();
        if (
            !$opt_in ||
            $mailer->s_edv_mail_sensitive ||
            !$mailer->s_edv_mail_html() ||
            count($addresses) !== 1 ||
            !self::eligible((string) $addresses[0]) ||
            wp_parse_url(home_url('/'), PHP_URL_SCHEME) !== 'https'
        ) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $mailer->s_edv_mail_tracking = [$token, (string) $addresses[0]];
        $html = new \WP_HTML_Tag_Processor($mailer->Body);
        while ($html->next_tag('A')) {
            $target = $html->get_attribute('href');
            if (
                is_string($target) &&
                self::valid_target($target) &&
                self::survives($target) &&
                apply_filters('s_edv_mail_tracking_link_allowed', false, $target, get_current_blog_id()) === true
            ) {
                $html->set_attribute('href', self::link($token, $target));
            }
        }
        $mailer->Body =
            $html->get_updated_html() . '<img src="' . esc_url(self::link($token)) . '" alt="" width="1" height="1" />';
    }

    /**
     * Signature that ties the target of a link to one email, so the address cannot be used to redirect elsewhere.
     */
    private static function signature(string $token, string $target): string
    {
        // The key is bound to this purpose, so a signature can never stand in for another value WordPress signs.
        return hash_hmac('sha256', 's-edv-mail-track|' . $token . '|' . $target, wp_salt('auth'));
    }

    /**
     * Address of the pixel, or with a target the address of a measured link.
     */
    private static function link(string $token, string $target = ''): string
    {
        $params = [self::QUERY => $token];
        if ($target !== '') {
            $params += ['destination' => rawurlencode($target), 'signature' => self::signature($token, $target)];
        }
        return add_query_arg($params, home_url('/'));
    }

    /**
     * Only plain HTTPS addresses of this website qualify as click targets.
     */
    private static function valid_target(string $target): bool
    {
        $parts = wp_parse_url($target);
        $site = wp_parse_url(home_url('/'));
        return strlen($target) <= 1500 &&
            !preg_match('/[\x00-\x20\\\\]/', $target) &&
            is_array($parts) &&
            ($parts['scheme'] ?? '') === 'https' &&
            isset($parts['host'], $site['host']) &&
            strtolower($parts['host']) === strtolower($site['host']) &&
            ($parts['port'] ?? 443) === ($site['port'] ?? 443) &&
            !isset($parts['user']) &&
            !isset($parts['pass']) &&
            !isset($parts['query']) &&
            !isset($parts['fragment']);
    }

    /**
     * True for an address that WordPress passes on unchanged when it redirects. All others stay in the email as they are.
     */
    private static function survives(string $target): bool
    {
        $host = (string) wp_parse_url($target, PHP_URL_HOST);
        return $host === strtolower($host) &&
            esc_url_raw($target, ['https']) === $target &&
            preg_match('#^[A-Za-z0-9\-~+_.=&;,/:%!*()@\x80-\xff]+$#D', $target) === 1;
    }

    /**
     * Stores the measuring data of an email. $metadata holds the token, of which only the hash is kept, and the
     * recipient.
     */
    public static function save(int $id, string $created, array $metadata): void
    {
        global $wpdb;
        $wpdb->insert(
            self::table(),
            [
                'id' => $id,
                'token' => hash('sha256', $metadata[0]),
                'created_at' => $created,
                'recipient' => $metadata[1],
            ],
            ['%d', '%s', '%s', '%s'],
        );
    }

    /**
     * Deletes the measuring data of all emails to an address. Returns the number of them, or false if the database refused it.
     */
    public static function erase(string $address)
    {
        global $wpdb;
        return $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE LOWER(recipient) = %s',
                self::table(),
                strtolower((string) Blocked::ascii($address)),
            ),
        );
    }

    /**
     * Answers the pixel and click addresses, notes the event and ends the request. The token identifies the email, a click
     * address also needs a valid signature. Does nothing for every other request.
     */
    public static function endpoint(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public address from an email, protected by token and signature.
        if (!isset($_GET[self::QUERY])) {
            return;
        }
        $token = is_string($_GET[self::QUERY]) ? sanitize_text_field(wp_unslash($_GET[self::QUERY])) : '';
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        $target =
            isset($_GET['destination']) && is_string($_GET['destination'])
                ? esc_url_raw(wp_unslash($_GET['destination']), ['https'])
                : '';
        $signature =
            isset($_GET['signature']) && is_string($_GET['signature'])
                ? sanitize_text_field(wp_unslash($_GET['signature']))
                : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (
            !preg_match('/^[a-f0-9]{64}$/D', $token) ||
            $method !== 'GET' ||
            ($target !== '' &&
                (!self::valid_target($target) || !hash_equals(self::signature($token, $target), $signature)))
        ) {
            status_header(404);
            nocache_headers();
            exit;
        }
        self::count_event($token, $target !== '' ? 'clicked' : 'opened');
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        if ($target !== '') {
            wp_safe_redirect($target, 302, 'S-EDV Mail');
            exit;
        }
        header('Content-Type: image/gif');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed binary image.
        echo base64_decode(self::PIXEL, true);
        exit;
    }

    /**
     * Notes that an email was opened or clicked, but not how often. The consent has to be still valid. $event is the
     * column, opened or clicked.
     */
    private static function count_event(string $token, string $event): void
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, recipient FROM %i WHERE token = %s AND created_at > %s',
                self::table(),
                hash('sha256', $token),
                Log::cutoff(),
            ),
            ARRAY_A,
        );
        if ($row && self::eligible($row['recipient'])) {
            $wpdb->update(self::table(), [$event => 1], ['id' => (int) $row['id']], ['%d'], ['%d']);
        }
    }

    /**
     * Deletes all measuring data of a recipient who has withdrawn the consent.
     */
    public static function withdrawn($email): void
    {
        global $wpdb;
        // Recipients are stored with the technical form of a domain with umlauts.
        $email = Blocked::ascii($email);
        if (is_string($email) && is_email($email)) {
            $delete = static fn() => $wpdb->delete(self::table(), ['recipient' => strtolower($email)], ['%s']);
            // Nobody asks again, so a refusal of the database gets a second try and is noted.
            if ($delete() === false && $delete() === false) {
                update_option(Log::STORAGE_ERROR, time(), false);
            }
        }
    }

    /**
     * Deletes everything past the storage time.
     */
    public static function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at <= %s', self::table(), Log::cutoff()));
    }
}
