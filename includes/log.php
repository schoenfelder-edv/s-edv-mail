<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the email log lives in its own table.

/**
 * The email log. Every email has one entry with addresses, subject, result and, if turned on, its encrypted
 * content.
 */
final class Log
{
    public const STORAGE_ERROR = 's_edv_mail_storage_error';
    public const REDACTED = '{"erased":true}';
    public const PER_PAGE = 25;
    public const EXPORT_BATCH = 200;

    /**
     * Category of the errors with which the plugin itself refuses an email, by error code.
     */
    public const OWN_FAILURES = [
        's_edv_mail_config' => 'configuration',
        's_edv_mail_queue' => 'queue_error',
        's_edv_mail_queue_full' => 'queue_full',
        's_edv_mail_limit' => 'queue_limit',
        's_edv_mail_copy' => 'copy',
        's_edv_mail_blocked' => 'blocked',
    ];

    /**
     * Failures the plugin causes on purpose: emails of a test copy and to blocked addresses.
     */
    private const HELD = ['copy', 'blocked'];

    private static ?string $origin = null;

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_log';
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
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            sent_at datetime DEFAULT NULL,
            failure varchar(32) NOT NULL DEFAULT '',
            pending tinyint(3) unsigned NOT NULL DEFAULT 0,
            erased tinyint(1) unsigned NOT NULL DEFAULT 0,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            recipients text NOT NULL,
            subject text NOT NULL,
            details longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY pending_id (pending,id),
            KEY order_id (order_id)
        ) $charset;");
    }

    /**
     * True if the database has this table.
     */
    public static function exists(string $table): bool
    {
        global $wpdb;
        // Some database servers return table names in lower case.
        return strcasecmp((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))), $table) === 0;
    }

    /**
     * End of the retention period in UTC. Whatever was created at this time or earlier is due for deletion.
     */
    public static function cutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - Settings::retention() * DAY_IN_SECONDS);
    }

    /**
     * Deletes everything past the retention period. A failure of the database is noted in an option.
     */
    public static function purge(): void
    {
        global $wpdb;
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at <= %s', self::table(), self::cutoff())) === false) {
            update_option(self::STORAGE_ERROR, true, false);
        }
    }

    /**
     * Writes one send attempt to the log. Content and attachments are stored encrypted and only if enabled.
     * $message carries the classification and origin of an email that never reached the mailer.
     * Without either, the email counts as sensitive and its text is not stored. An email older than the retention period gets
     * no entry. An accepted email is also noted for delivery feedback and measuring. A failed insert leaves a mark for the
     * notices of the plugin until an entry can be stored again.
     */
    public static function record(array $mail, string $failure, ?Mailer $mailer = null, array $message = []): void
    {
        global $wpdb;
        $created = self::origin();
        if ($created <= self::cutoff()) {
            return;
        }
        $email = $mailer !== null ? self::from_mailer($mailer) : self::from_arguments($mail, $message);
        $details = self::stored_details($mail, $email, $failure);
        // Whoever sends the test email sees its result at once, so it raises no alert.
        // A held or refused email is no news for the alert channels, and a test copy never raises an alert.
        $quiet = $email['test'] || in_array($failure, self::HELD, true) || SiteCopy::held();
        // A database error must not print the insert statement, it contains private mail data.
        $previous = $wpdb->suppress_errors(true);
        try {
            $saved = $details !== false && $wpdb->insert(self::table(), [
                'created_at' => $created,
                // A message sent later than it was created, from the queue or sent again, also keeps the real time.
                'sent_at' => self::$origin !== null ? gmdate('Y-m-d H:i:s') : null,
                'failure' => $failure,
                'order_id' => $email['order'],
                'pending' => !$quiet && ($failure !== '' || $email['fallback']) ? Alerts::pending_flags() : 0,
                'recipients' => substr(implode(', ', array_merge($email['to'], $email['cc'], $email['bcc'])), 0, 2000),
                'subject' => Settings::utf8($email['subject'], 4096),
                'details' => $details,
            ], ['%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']) !== false;
            if ($saved && $failure === '' && $mailer) {
                $id = (int) $wpdb->insert_id;
                Delivery::save($id, $created, $mailer->getLastMessageID());
                if ($mailer->s_edv_mail_tracking) {
                    Tracking::save($id, $created, $mailer->s_edv_mail_tracking);
                }
            }
        } finally {
            $wpdb->suppress_errors($previous);
        }
        if (!$saved) {
            update_option(self::STORAGE_ERROR, true, false);
        } elseif (get_option(self::STORAGE_ERROR)) {
            delete_option(self::STORAGE_ERROR);
        }
    }

    /**
     * What the log needs to know about an email the mailer has prepared, in the form record() works with.
     * The lines hold the addresses with their names.
     */
    private static function from_mailer(Mailer $mailer): array
    {
        $people = static fn(array $entries): array => array_map(static fn(array $entry): string => Payload::person((string) $entry[0], (string) ($entry[1] ?? '')), array_values($entries));
        // The sender the message arrived with, so that a copy sent again takes the same route.
        $from = '';
        if (is_email($mailer->s_edv_mail_from)) {
            $name = preg_match('/[<>"\\\\[:cntrl:]]/', $mailer->s_edv_mail_from_name) ? '' : trim($mailer->s_edv_mail_from_name);
            $from = $name !== '' ? $name . ' <' . $mailer->s_edv_mail_from . '>' : $mailer->s_edv_mail_from;
        }
        $files = $mailer->getAttachments();
        return [
            'sensitive' => $mailer->s_edv_mail_sensitive,
            'source' => $mailer->s_edv_mail_source,
            'former' => $mailer->s_edv_mail_former,
            'test' => $mailer->s_edv_mail_test,
            'order' => $mailer->s_edv_mail_order,
            'subject' => (string) $mailer->Subject,
            'body' => $mailer->s_edv_mail_original_body,
            'html' => $mailer->s_edv_mail_html(),
            'files' => $files,
            'file_names' => array_column($files, 2),
            'sender' => $mailer->From,
            'to' => array_column($mailer->getToAddresses(), 0),
            'cc' => array_column($mailer->getCcAddresses(), 0),
            'bcc' => array_column($mailer->getBccAddresses(), 0),
            'reply_to' => array_column($mailer->getReplyToAddresses(), 0),
            'lines' => [
                'From' => $from === '' ? [] : [$from],
                'To' => $people($mailer->getToAddresses()),
                'Cc' => $people($mailer->getCcAddresses()),
                'Bcc' => $people($mailer->getBccAddresses()),
                'Reply-To' => $people($mailer->getReplyToAddresses()),
            ],
            'blocked' => $mailer->s_edv_mail_blocked,
            'connection' => $mailer->s_edv_mail_connection,
            'rule' => $mailer->s_edv_mail_rule,
            'fallback' => $mailer->s_edv_mail_fallback_used,
            'problem' => $mailer->s_edv_mail_problem,
            'first_problem' => $mailer->s_edv_mail_fallback_used ? $mailer->s_edv_mail_first_problem : [],
        ];
    }

    /**
     * The same for an email that never reached the mailer. Its headers and the filters of the sending plugin tell the rest.
     * The body is null if only the queue knew the email and its text is gone.
     */
    private static function from_arguments(array $mail, array $message): array
    {
        $resolved = isset($mail['message']) ? Payload::resolve($mail) : ['html' => false, 'from' => ''];
        $to = self::addresses($mail['to'] ?? []);
        $cc = self::header_addresses($mail, 'Cc');
        $bcc = self::header_addresses($mail, 'Bcc');
        $reply = self::header_addresses($mail, 'Reply-To');
        return [
            'sensitive' => (bool) ($message['sensitive'] ?? true),
            'source' => (string) ($message['source'] ?? ''),
            'former' => $message['former'] ?? [],
            'test' => !empty($message['test']),
            'order' => Shop::order($mail),
            'subject' => (string) ($mail['subject'] ?? ''),
            'body' => isset($mail['message']) ? (string) $mail['message'] : null,
            'html' => $resolved['html'],
            'files' => null,
            'file_names' => Payload::file_names($mail),
            'sender' => Settings::get()['from'],
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'reply_to' => $reply,
            'lines' => ['From' => $resolved['from'] === '' ? [] : [$resolved['from']], 'To' => $to, 'Cc' => $cc, 'Bcc' => $bcc, 'Reply-To' => $reply],
            'blocked' => [],
            'connection' => '',
            'rule' => [],
            'fallback' => false,
            'problem' => [],
            'first_problem' => [],
        ];
    }

    /**
     * The details column of an entry as JSON, or false if they cannot be written. Text and files are only in it, encrypted,
     * if the archive is on and neither the email is sensitive nor a filter objects.
     */
    private static function stored_details(array $mail, array $email, string $failure): string|false
    {
        $settings = Settings::get();
        $archive = apply_filters('s_edv_mail_archive_content', true, $mail) === true;
        $store_body = $settings['store_body'] && !$email['sensitive'] && $archive;
        $store_files = $settings['store_files'] && !$email['sensitive'] && apply_filters('s_edv_mail_archive_attachments', true, $mail) === true;
        $body = $store_body ? (string) $email['body'] : '';
        $snapshot = $store_files && $email['files'] !== null ? Payload::mailer_files($email['files']) : null;
        $complete = strlen($body) <= Payload::MAX_BODY;
        $sealed = $store_body || $snapshot ? Vault::seal([
            'to' => $email['lines']['To'],
            'subject' => $email['subject'],
            'message' => substr($body, 0, Payload::MAX_BODY),
            'headers' => self::archived_headers($mail, $email),
            'source' => $email['source'],
            'replayable' => $store_body && $complete && $email['to'] !== [] && ($email['file_names'] === [] || $snapshot !== null),
        ] + ($snapshot ?? ['attachments' => [], 'embeds' => []])) : '';
        return wp_json_encode([
            'from' => $email['sender'],
            'to' => $email['to'],
            'cc' => $email['cc'],
            'bcc' => $email['bcc'],
            'reply_to' => $email['reply_to'],
            'body_saved' => $store_body && $sealed !== '',
            'body_truncated' => !$complete,
            // Why the content is missing although the archive is on.
            'body_skipped' => match (true) {
                $email['body'] === null => 'queue',
                !$settings['store_body'] => '',
                $email['sensitive'] => 'sensitive',
                !$archive => 'filter',
                default => '',
            },
            'attachments' => $email['file_names'],
            'source' => $email['source'],
            // A copy remembers the addresses of the original email, so a request for erasure also finds the copy.
            'former' => array_values(array_unique(self::addresses($email['former']))),
            'blocked' => $email['blocked'],
            'connection' => $email['connection'],
            'rule' => $email['rule'],
            'fallback' => $email['fallback'],
            'problem' => $failure !== '' ? Guidance::compact($email['problem']) : [],
            'first_problem' => Guidance::compact($email['first_problem']),
            'sealed' => $sealed,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The headers for the archive. The content type comes first, Payload::is_html() relies on it.
     */
    private static function archived_headers(array $mail, array $email): array
    {
        $headers = ['Content-Type: ' . ($email['html'] ? 'text/html' : 'text/plain') . '; charset=UTF-8'];
        foreach (['From', 'Cc', 'Bcc', 'Reply-To'] as $name) {
            if ($email['lines'][$name] !== []) {
                $headers[] = $name . ': ' . implode(', ', $email['lines'][$name]);
            }
        }
        return array_merge($headers, Payload::further_headers($mail));
    }

    /**
     * The valid email addresses from a list or a comma-separated text, without the names around them.
     */
    public static function addresses($input): array
    {
        $input = is_string($input) ? str_getcsv($input, ',', '"', '') : (array) $input;
        $addresses = [];
        foreach ($input as $address) {
            if (!is_string($address)) {
                continue;
            }
            $address = trim($address);
            if (preg_match('/<([^<>]+)>\s*$/', $address, $parts)) {
                $address = trim($parts[1]);
            }
            if (is_email($address)) {
                $addresses[] = $address;
            }
        }
        return $addresses;
    }

    /**
     * The email addresses in one header of an email, whether its headers are a text, a list or named by key.
     */
    public static function header_addresses(array $mail, string $name): array
    {
        $found = [];
        foreach (Payload::header_lines($mail['headers'] ?? []) as $key => $line) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                $found = array_merge($found, self::addresses($line));
            } elseif (is_string($line) && strncasecmp($line, $name . ':', strlen($name) + 1) === 0) {
                $found = array_merge($found, self::addresses(substr($line, strlen($name) + 1)));
            }
        }
        return $found;
    }

    /**
     * Messages for the results of sending an email again: sent, queued and failed.
     */
    public static function resend_messages(): array
    {
        return [
            'sent' => __('The email was sent again.', 's-edv-mail'),
            'queued' => __('The email waits in the queue. The background task sends it within the next minutes or when the send limit allows it.', 's-edv-mail'),
            'failed' => __('The email could not be sent again.', 's-edv-mail'),
        ];
    }

    /**
     * Time of the send attempt. It differs from the creation time when the email waited or was sent again.
     */
    public static function sent_time(array $row): string
    {
        return (string) (($row['sent_at'] ?? '') ?: $row['created_at']);
    }

    /**
     * Creation time of an email that was sent at least a minute later, otherwise an empty string.
     */
    public static function created_earlier(array $row): string
    {
        $sent = strtotime(self::sent_time($row) . ' UTC');
        $created = strtotime($row['created_at'] . ' UTC');
        return $sent !== false && $created !== false && $sent - $created >= MINUTE_IN_SECONDS ? (string) $row['created_at'] : '';
    }

    /**
     * Creation time for a new entry: that of the original message inside with_origin(), otherwise now.
     */
    public static function origin(): string
    {
        return self::$origin ?? gmdate('Y-m-d H:i:s');
    }

    /**
     * Runs a send that keeps the creation time, and with it the deletion date, of the original message.
     * Returns the result of the send, or false without sending if the retention period of that message is over.
     */
    public static function with_origin(string $created, callable $send): bool
    {
        if ($created <= self::cutoff()) {
            return false;
        }
        $previous = self::$origin;
        self::$origin = $created;
        try {
            return (bool) $send();
        } finally {
            self::$origin = $previous;
        }
    }

    /**
     * Decodes the details of a log entry.
     */
    public static function details(array $entry): array
    {
        return (array) json_decode((string) $entry['details'], true);
    }

    /**
     * Category under which the log keeps a failure. Without a mailer only the errors of the plugin itself can be told
     * apart.
     */
    public static function failure_category(\WP_Error $error, ?Mailer $mailer = null): string
    {
        $own = self::OWN_FAILURES[$error->get_error_code()] ?? null;
        if ($own !== null) {
            return $own;
        }
        return $mailer ? $mailer->s_edv_mail_failure($error->get_error_message()) : 'mail_error';
    }

    /**
     * Text for the category of a failure. An empty one means that the email was accepted.
     */
    public static function status_label(string $failure): string
    {
        return match ($failure) {
            '' => __('Accepted', 's-edv-mail'),
            'configuration' => __('Setup incomplete', 's-edv-mail'),
            'authentication' => __('Sign-in failed', 's-edv-mail'),
            'connection' => __('Connection failed', 's-edv-mail'),
            'recipient' => __('Recipient rejected', 's-edv-mail'),
            'sender' => __('Sender rejected', 's-edv-mail'),
            'message' => __('Message rejected', 's-edv-mail'),
            'limit' => __('Send limit reached', 's-edv-mail'),
            'account' => __('Account not cleared for sending', 's-edv-mail'),
            'queue_error' => __('Queue could not process the message', 's-edv-mail'),
            'queue_uncertain' => __('Result unclear after an interruption', 's-edv-mail'),
            'queue_full' => __('Too many waiting emails from this sender', 's-edv-mail'),
            'queue_limit' => __('Too large to wait for the send limit', 's-edv-mail'),
            'queue_expired' => __('Waited too long in the queue', 's-edv-mail'),
            'copy' => __('Not sent from a test copy', 's-edv-mail'),
            'blocked' => __('Recipient blocked', 's-edv-mail'),
            default => __('Sending failed', 's-edv-mail'),
        };
    }

    /**
     * Turns the status filter of the list into the number its database queries use. 0 shows all entries.
     */
    private static function mode(string $status): int
    {
        return ['failed' => 1, 'sent' => 2][$status] ?? 0;
    }

    /**
     * One page of the email log, newest entries first.
     */
    public static function rows(int $page, string $status, string $search): array
    {
        global $wpdb;
        $mode = self::mode($status);
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, sent_at, failure, recipients, subject FROM %i
             WHERE created_at > %s AND erased = 0
             AND (%d = 0 OR (%d = 1 AND failure <> '') OR (%d = 2 AND failure = ''))
             AND (%s = '' OR subject LIKE %s OR recipients LIKE %s)
             ORDER BY id DESC LIMIT %d OFFSET %d",
            self::table(), self::cutoff(), $mode, $mode, $mode, $search, $like, $like,
            self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE
        ), ARRAY_A);
    }

    /**
     * Number of entries that match the filter and search of the list.
     */
    public static function total(string $status, string $search): int
    {
        global $wpdb;
        $mode = self::mode($status);
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE created_at > %s AND erased = 0
             AND (%d = 0 OR (%d = 1 AND failure <> '') OR (%d = 2 AND failure = ''))
             AND (%s = '' OR subject LIKE %s OR recipients LIKE %s)",
            self::table(), self::cutoff(), $mode, $mode, $mode, $search, $like, $like
        ));
    }

    /**
     * The next EXPORT_BATCH entries for the CSV file, older than the entry with the number $cursor.
     */
    public static function export_rows(int $cursor, string $status, string $search): array
    {
        global $wpdb;
        $mode = self::mode($status);
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, sent_at, failure, recipients, subject FROM %i
             WHERE id < %d AND created_at > %s AND erased = 0
             AND (%d = 0 OR (%d = 1 AND failure <> '') OR (%d = 2 AND failure = ''))
             AND (%s = '' OR subject LIKE %s OR recipients LIKE %s)
             ORDER BY id DESC LIMIT %d",
            self::table(), $cursor, self::cutoff(), $mode, $mode, $mode, $search, $like, $like, self::EXPORT_BATCH
        ), ARRAY_A);
    }

    /**
     * One log entry with all its details, or null if it does not exist, is past the retention period or was erased.
     */
    public static function entry(int $id): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d AND created_at > %s AND erased = 0',
            self::table(), $id, self::cutoff()
        ), ARRAY_A);
    }

    /**
     * Deletes a log entry with its measuring data and delivery feedback. True only if all of it worked.
     */
    public static function delete(int $id): bool
    {
        global $wpdb;
        $tracking = $wpdb->delete(Tracking::table(), ['id' => $id], ['%d']);
        $delivery = $wpdb->delete(Delivery::table(), ['id' => $id], ['%d']);
        return $tracking !== false && $delivery !== false && $wpdb->delete(self::table(), ['id' => $id], ['%d']) === 1;
    }

    /**
     * The latest emails about one WooCommerce order, newest first.
     */
    public static function of_order(int $order, int $limit): array
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, created_at, sent_at, failure, recipients, subject FROM %i
             WHERE order_id = %d AND erased = 0 AND created_at > %s ORDER BY id DESC LIMIT %d',
            self::table(), $order, self::cutoff(), $limit
        ), ARRAY_A);
    }

    /**
     * UTC time of the latest accepted email, or an empty string.
     */
    public static function last_accepted(): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(sent_at, created_at) FROM %i WHERE failure = '' AND erased = 0 AND created_at > %s ORDER BY id DESC LIMIT 1",
            self::table(), self::cutoff()
        ));
    }

    /**
     * The latest failed email of the last 24 hours, or null. Emails the plugin held back on purpose do not count.
     */
    public static function last_failure(): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT id, created_at, failure, details FROM %i WHERE failure NOT IN ('', 'copy', 'blocked') AND erased = 0 AND created_at > %s
             AND COALESCE(sent_at, created_at) > %s ORDER BY id DESC LIMIT 1",
            self::table(), self::cutoff(), gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)
        ), ARRAY_A);
    }

    /**
     * Entries that still have to be reported through the alert channel with the given flag, at most 5000 at a time. Their
     * failure is bounce for an undeliverable email and failover for one that the backup connection sent.
     */
    public static function pending(int $flag): array
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT logs.id, CASE WHEN delivery.state = 'bounced' THEN 'bounce' WHEN logs.failure = '' THEN 'failover'
             ELSE logs.failure END AS failure FROM %i logs LEFT JOIN %i delivery ON delivery.id = logs.id
             WHERE logs.pending > 0 AND (logs.pending & %d) <> 0 AND logs.created_at > %s ORDER BY logs.id LIMIT 5000",
            self::table(), Delivery::table(), $flag, self::cutoff()
        ), ARRAY_A);
    }

    /**
     * Removes the flag of an alert channel from the entries it has reported. False if the database refused a part of
     * it.
     */
    public static function mark_notified(array $ids, int $flag): bool
    {
        global $wpdb;
        $done = true;
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each number of the list.
            $done = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET pending = pending - %d WHERE (pending & %d) <> 0 AND id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')',
                self::table(), $flag, $flag, ...$chunk
            )) !== false && $done;
        }
        return $done;
    }
}
