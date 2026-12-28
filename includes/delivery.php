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
    private const TOKEN = 's_edv_mail_delivery_token';
    private const STATES = ['delivered', 'bounced', 'deferred'];

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_delivery';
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
            correlation char(64) NOT NULL,
            created_at datetime NOT NULL,
            event_at datetime DEFAULT NULL,
            state varchar(16) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY correlation (correlation),
            KEY created_at (created_at)
        ) $charset;",
            $change,
        );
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
     * Creates a new access token. Only its hash is stored, the token itself is returned once. It is empty if the database
     * refused it.
     */
    public static function generate(): string
    {
        $token = bin2hex(random_bytes(24));
        return update_option(self::TOKEN, hash('sha256', $token), false) ? $token : '';
    }

    /**
     * Deletes the access token, which turns delivery feedback off. False if it is still there.
     */
    public static function revoke(): bool
    {
        $deleted = delete_option(self::TOKEN);
        // WordPress takes the option for deleted, also when the database has refused it.
        wp_cache_delete('notoptions', 'options');
        return $deleted || !self::enabled();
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
            $wpdb->insert(
                self::table(),
                [
                    'id' => $id,
                    'created_at' => $created,
                    'correlation' => self::correlation($message_id),
                ],
                ['%d', '%s', '%s'],
            );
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
        return is_ssl() &&
            strlen($stored) === 64 &&
            preg_match('/^Bearer ([A-Za-z0-9]{32,128})$/D', (string) $request->get_header('authorization'), $parts) ===
                1 &&
            hash_equals($stored, hash('sha256', $parts[1]));
    }

    /**
     * Stores the reported state, marks a bounced email for the alert channels and blocks a recipient that does not exist.
     * Returns status 202 even if no email has this message ID, or an error object. A report about an address that is not a
     * recipient of the email changes nothing. One about the copy address from the settings says nothing about the recipients,
     * so it only blocks that address if it does not exist.
     */
    public static function accept(\WP_REST_Request $request)
    {
        $at = strtotime((string) $request['occurred_at']);
        if (!$at || $at > time() + 5 * MINUTE_IN_SECONDS || $at <= time() - Settings::retention() * DAY_IN_SECONDS) {
            return new \WP_Error('s_edv_mail_event_time', __('The time is outside the accepted range.', 's-edv-mail'), [
                'status' => 400,
            ]);
        }

        // All or nothing, so that the mail service can repeat a report that was not stored completely.
        return Settings::transaction(static fn(): bool => self::note($request, $at))
            ? new \WP_REST_Response(null, 202)
            : new \WP_Error(
                's_edv_mail_delivery_storage',
                __('The delivery status could not be saved.', 's-edv-mail'),
                ['status' => 503],
            );
    }

    /**
     * Stores what a report says. False if the database refused a part of it or could not be read.
     */
    private static function note(\WP_REST_Request $request, int $at): bool
    {
        global $wpdb;
        $state = (string) $request['status'];
        $reason = (string) $request['reason'];
        $event_time = gmdate('Y-m-d H:i:s', $at);
        $recipient = (string) $request['recipient'];
        // Two reports about the same email come one after the other, otherwise one would not see what the other has stored.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, state, event_at, created_at, CONNECTION_ID() AS connection FROM %i
                WHERE correlation = %s AND created_at > %s FOR UPDATE',
                self::table(),
                self::correlation((string) $request['message_id']),
                Log::cutoff(),
            ),
            ARRAY_A,
        );
        if (!$rows) {
            return $wpdb->last_error === '';
        }
        $ids = array_column($rows, 'id');
        if ($recipient !== '') {
            $named = strtolower((string) Blocked::ascii($recipient));
            $known = false;
            $copied = false;
            foreach ($ids as $id) {
                $known = in_array($named, Blocked::recipients((int) $id), true) || $known;
                if ($wpdb->last_error !== '') {
                    return false;
                }
                $copied = self::only_copied((int) $id, $named) || $copied;
                if ($wpdb->last_error !== '') {
                    return false;
                }
            }
            if (!$known) {
                return true;
            }
            if ($copied) {
                return $state !== 'bounced' || self::block($ids, $recipient, $reason);
            }
        }
        // An email to several recipients has one entry. A bounce always counts, also when another recipient was reported first.
        $latest = gmdate('Y-m-d H:i:s', $at + 5 * MINUTE_IN_SECONDS);
        $changed = array_column(
            array_filter(
                $rows,
                static fn(array $row): bool => $row['created_at'] <= $latest &&
                    $row['state'] !== 'bounced' &&
                    ($state === 'bounced' ||
                        (($row['state'] !== 'delivered' || $state !== 'deferred') &&
                            ((string) $row['event_at'] < $event_time ||
                                ($row['event_at'] === $event_time &&
                                    $row['state'] === 'deferred' &&
                                    $state !== 'deferred')))),
            ),
            'id',
        );
        if ($state === 'bounced') {
            // An email to several recipients can bounce more than once. A later report changes no state, but names another address.
            $bounced = array_column(
                array_filter($rows, static fn(array $row): bool => $row['state'] === 'bounced'),
                'id',
            );
            if (!self::block($recipient !== '' ? [...$bounced, ...$changed] : $changed, $recipient, $reason)) {
                return false;
            }
            // A test copy raises no alert, also not later when it has become the live website.
            foreach ($changed !== [] && !SiteCopy::held() ? Alerts::channels() : [] as $flag) {
                if (!Log::mark_waiting($changed, $flag)) {
                    return false;
                }
            }
        }
        // The state comes last and only on the same connection. If something before it is lost or stays without a transaction,
        // the repeated report still counts as a new one.
        foreach ($changed as $id) {
            $stored = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET state = %s, event_at = %s WHERE id = %d AND CONNECTION_ID() = %d',
                    self::table(),
                    $state,
                    $event_time,
                    $id,
                    $rows[0]['connection'],
                ),
            );
            if ($stored !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Blocks the address that these entries bounced for, if it does not exist. False if one of them could not be handled.
     */
    private static function block(array $ids, string $recipient, string $reason): bool
    {
        foreach ($ids as $id) {
            if (!Blocked::bounce((int) $id, $recipient, $reason)) {
                return false;
            }
        }
        return true;
    }

    /**
     * True if this address, in lower case, got the logged email only as the copy that the settings add to every email.
     */
    private static function only_copied(int $id, string $address): bool
    {
        $entry = Log::entry($id);
        if ($entry === null) {
            return false;
        }
        $details = Log::details($entry);
        // Entries of versions before 1.1.0 do not name the copy.
        $copied = $details['copied'] ?? (string) Blocked::ascii(Settings::get()['bcc']);
        return $address === strtolower($copied) &&
            in_array($address, array_map('strtolower', Log::addresses($details['bcc'] ?? [])), true);
    }

    /**
     * Last reported delivery state of a log entry, or an empty string, also if the database gives no answer.
     */
    public static function state(int $id): string
    {
        global $wpdb;
        return (string) Settings::read(
            static fn() => $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT state FROM %i WHERE id = %d AND created_at > %s',
                    self::table(),
                    $id,
                    Log::cutoff(),
                ),
            ),
        );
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
