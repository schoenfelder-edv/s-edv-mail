<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- delivery feedback lives in its own table.

/**
 * Accepts delivery feedback (delivered, bounced, deferred) from a mail service over the REST API.
 */
final class Delivery
{
    public const TOKEN = 's_edv_mail_delivery_token';
    public const STATES = ['delivered', 'bounced', 'deferred'];

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_delivery';
    }

    /**
     * Creates the table or brings it up to date.
     */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL,
            correlation char(64) NOT NULL,
            created_at datetime NOT NULL,
            event_at datetime DEFAULT NULL,
            state varchar(16) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY correlation (correlation),
            KEY created_at (created_at)
        ) $charset;");
    }

    /**
     * True once an access token exists. Without one the plugin accepts no feedback.
     */
    public static function enabled(): bool
    {
        return strlen((string) get_option(self::TOKEN, '')) === 64;
    }

    /**
     * Address to which the mail service sends its feedback.
     */
    public static function endpoint(): string
    {
        return rest_url(REST_NAMESPACE . '/delivery');
    }

    /**
     * Creates a new access token. Only its hash is stored, the token itself is returned once.
     */
    public static function generate(): string
    {
        $token = bin2hex(random_bytes(24));
        update_option(self::TOKEN, hash('sha256', $token), false);
        return $token;
    }

    /**
     * Deletes the access token, which turns delivery feedback off.
     */
    public static function revoke(): void
    {
        delete_option(self::TOKEN);
    }

    /**
     * Text for a delivery state. An empty or unknown one counts as no feedback.
     */
    public static function state_label(string $state): string
    {
        return match ($state) {
            'delivered' => __('Delivered according to the mail service', 's-edv-mail'),
            'bounced' => __('Undeliverable according to the mail service', 's-edv-mail'),
            'deferred' => __('Delayed according to the mail service', 's-edv-mail'),
            default => __('No feedback received', 's-edv-mail'),
        };
    }

    /**
     * Remembers the message ID of a log entry, so later feedback can be assigned to it. Does nothing while feedback is
     * off.
     */
    public static function save(int $id, string $created, string $message_id): void
    {
        global $wpdb;
        if (self::enabled() && $message_id !== '') {
            $wpdb->insert(self::table(), [
                'id' => $id, 'created_at' => $created, 'correlation' => self::correlation($message_id),
            ], ['%d', '%s', '%s']);
        }
    }

    /**
     * Hash under which a message ID is stored. Angle brackets and spaces around it do not count.
     */
    private static function correlation(string $message): string
    {
        return hash('sha256', trim($message, " <>\r\n\t"));
    }

    /**
     * Registers the address for delivery feedback in the REST API while feedback is turned on.
     */
    public static function register_route(): void
    {
        if (!self::enabled()) {
            return;
        }
        register_rest_route(REST_NAMESPACE, '/delivery', [
            'methods' => 'POST',
            'show_in_index' => false,
            'permission_callback' => [self::class, 'authorize'],
            'callback' => [self::class, 'accept'],
            'args' => [
                'message_id' => ['type' => 'string', 'required' => true, 'minLength' => 3, 'maxLength' => 255],
                'status' => ['type' => 'string', 'required' => true, 'enum' => self::STATES],
                'occurred_at' => ['type' => 'string', 'required' => true, 'format' => 'date-time'],
                'recipient' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254],
                'reason' => ['type' => 'string', 'maxLength' => 1000],
            ],
        ]);
    }

    /**
     * Accepts a request only over HTTPS and with the current access token.
     */
    public static function authorize(\WP_REST_Request $request): bool
    {
        $stored = (string) get_option(self::TOKEN, '');
        return is_ssl() && strlen($stored) === 64
            && preg_match('/^Bearer ([A-Za-z0-9]{32,128})$/D', (string) $request->get_header('authorization'), $parts) === 1
            && hash_equals($stored, hash('sha256', $parts[1]));
    }

    /**
     * Stores the reported state, marks a bounced email for the alert channels and blocks a recipient that does not exist.
     * Returns status 202 even if no email has this message ID, or an error object. A report about an address that is not a
     * recipient of the email changes nothing.
     */
    public static function accept(\WP_REST_Request $request)
    {
        global $wpdb;
        $at = strtotime((string) $request['occurred_at']);
        if (!$at || $at > time() + 5 * MINUTE_IN_SECONDS || $at <= time() - Settings::retention() * DAY_IN_SECONDS) {
            return new \WP_Error('s_edv_mail_event_time', __('The time is outside the accepted range.', 's-edv-mail'), ['status' => 400]);
        }

        $state = (string) $request['status'];
        $event_time = gmdate('Y-m-d H:i:s', $at);
        $correlation = self::correlation((string) $request['message_id']);
        $recipient = (string) $request['recipient'];
        if ($recipient !== '') {
            $named = strtolower((string) Blocked::ascii($recipient));
            $ids = (array) $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE correlation = %s AND created_at > %s', self::table(), $correlation, Log::cutoff()));
            if (array_filter($ids, static fn($id): bool => in_array($named, Blocked::recipients((int) $id), true)) === []) {
                return new \WP_REST_Response(null, 202);
            }
        }
        // An email to several recipients has one entry. A bounce always counts, also when another recipient was reported first.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state = %s, event_at = %s WHERE correlation = %s AND created_at > %s AND created_at <= %s
             AND (event_at IS NULL OR event_at < %s OR (event_at = %s AND state = 'deferred') OR %s = 'bounced')
             AND state <> 'bounced'
             AND (state <> 'delivered' OR %s <> 'deferred')",
            self::table(), $state, $event_time, $correlation, Log::cutoff(), gmdate('Y-m-d H:i:s', $at + 5 * MINUTE_IN_SECONDS), $event_time, $event_time, $state, $state
        ));
        if ($updated === false) {
            return new \WP_Error('s_edv_mail_delivery_storage', __('The delivery status could not be saved.', 's-edv-mail'), ['status' => 503]);
        }
        // An email to several recipients can bounce more than once. The later reports change no state, but name another address.
        if ($state === 'bounced' && ($updated > 0 || $recipient !== '')) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM %i WHERE correlation = %s AND state = 'bounced' AND created_at > %s",
                self::table(), $correlation, Log::cutoff()
            ));
            foreach ((array) $ids as $id) {
                Blocked::bounce((int) $id, $recipient, (string) $request['reason']);
                if ($updated === 0) {
                    continue;
                }
                // A test copy raises no alert, also not later when it has become the live website.
                foreach (SiteCopy::held() ? [] : Alerts::channels() as $flag) {
                    $wpdb->query($wpdb->prepare(
                        'UPDATE %i SET pending = pending + %d WHERE (pending & %d) = 0 AND id = %d',
                        Log::table(), $flag, $flag, $id
                    ));
                }
            }
        }
        return new \WP_REST_Response(null, 202);
    }

    /**
     * Last reported delivery state of a log entry, or an empty string.
     */
    public static function state(int $id): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            'SELECT state FROM %i WHERE id = %d AND created_at > %s',
            self::table(), $id, Log::cutoff()
        ));
    }

    /**
     * Deletes everything past the retention period.
     */
    public static function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at <= %s', self::table(), Log::cutoff()));
    }
}
