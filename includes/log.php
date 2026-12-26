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
    public const CLEANUP = 's_edv_mail_log_cleanup';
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
        // Without the plugin on this website of the network nothing would delete the entry again.
        if ($created <= self::cutoff() || !Settings::active_here()) {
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
                'subject' => Settings::utf8(Settings::mask($email['subject']), 4096),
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
        $people = [];
        foreach (['to', 'cc', 'bcc', 'Reply-To'] as $kind) {
            $people[$kind] = $mailer->s_edv_mail_people($kind);
        }
        $lines = static fn(string $kind): array => array_map(static fn(array $entry): string => Payload::person((string) $entry[0], (string) ($entry[1] ?? '')), $people[$kind]);
        // The sender the message arrived with, so that a copy sent again takes the same route.
        $from = '';
        $sender = (string) Blocked::ascii($mailer->s_edv_mail_from);
        if (is_email($sender)) {
            $name = preg_match('/[<>"\\\\[:cntrl:]]/', $mailer->s_edv_mail_from_name) ? '' : trim($mailer->s_edv_mail_from_name);
            $from = $name !== '' ? $name . ' <' . $sender . '>' : $sender;
        }
        $files = $mailer->getAttachments();
        return [
            // A plugin can add a link after the email was classified.
            'sensitive' => $mailer->s_edv_mail_sensitive || Transport::private_link(['message' => $mailer->s_edv_mail_original_body, 'subject' => (string) $mailer->Subject]),
            'source' => $mailer->s_edv_mail_source,
            'former' => $mailer->s_edv_mail_former,
            'test' => $mailer->s_edv_mail_test,
            'order' => $mailer->s_edv_mail_order,
            'subject' => (string) $mailer->Subject,
            'body' => $mailer->s_edv_mail_original_body,
            'html' => $mailer->s_edv_mail_html(),
            'charset' => $mailer->CharSet,
            // Older WordPress versions lose the boundary of a finished multipart text.
            'complete' => !$mailer->s_edv_mail_incomplete && $mailer->s_edv_mail_boundary() === '' && preg_match('#^\s*multipart/(?!alternative)#i', (string) $mailer->ContentType) !== 1,
            'files' => $files,
            'file_names' => array_column($files, 2),
            'sender' => (string) Blocked::ascii($mailer->From),
            'to' => array_column($people['to'], 0),
            'cc' => array_column($people['cc'], 0),
            'bcc' => array_column($people['bcc'], 0),
            'reply_to' => array_column($people['Reply-To'], 0),
            'lines' => [
                'From' => $from === '' ? [] : [$from],
                'To' => $lines('to'),
                'Cc' => $lines('cc'),
                'Bcc' => $lines('bcc'),
                'Reply-To' => $lines('Reply-To'),
            ],
            'blocked' => $mailer->s_edv_mail_blocked,
            'raised' => $mailer->s_edv_mail_raised,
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
        $resolved = isset($mail['message']) ? Payload::resolve($mail) : ['html' => false, 'from' => '', 'charset' => '', 'boundary' => false];
        // Domains with umlauts are stored in their technical form, so a request for erasure finds them.
        $mail = map_deep(['to' => $mail['to'] ?? [], 'headers' => $mail['headers'] ?? []], [Blocked::class, 'ascii']) + $mail;
        $to = self::addresses($mail['to']);
        $cc = self::header_addresses($mail, 'Cc');
        $bcc = self::header_addresses($mail, 'Bcc');
        $reply = self::header_addresses($mail, 'Reply-To');
        $from = (string) Blocked::ascii($resolved['from']);
        return [
            'sensitive' => (bool) ($message['sensitive'] ?? true),
            'source' => (string) ($message['source'] ?? ''),
            'former' => $message['former'] ?? [],
            'test' => !empty($message['test']),
            'order' => Shop::order($mail),
            'subject' => (string) ($mail['subject'] ?? ''),
            'body' => isset($mail['message']) ? (string) $mail['message'] : null,
            'html' => $resolved['html'],
            'charset' => $resolved['charset'],
            'complete' => !$resolved['boundary'],
            'files' => null,
            'file_names' => Payload::file_names($mail),
            'sender' => Settings::get()['from'],
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'reply_to' => $reply,
            'lines' => ['From' => $from === '' ? [] : [$from], 'To' => $to, 'Cc' => $cc, 'Bcc' => $bcc, 'Reply-To' => $reply],
            'blocked' => [],
            'raised' => $message['raised'] ?? [],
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
        $whole = strlen($body) <= Payload::MAX_BODY;
        // The archive only takes UTF-8. Some other character sets consist of plain ASCII bytes and look valid.
        $readable = preg_match('//u', $body . $email['subject']) === 1 && in_array(strtolower($email['charset']), ['utf-8', 'utf8', 'us-ascii', ''], true);
        // WordPress also sends an email without a file that does not exist. A copy without it must not go out as the original.
        $missing = $email['files'] !== null && count(Payload::file_names($mail)) > count($email['files']);
        $sealed = $store_body || $snapshot ? Vault::seal([
            'to' => $email['lines']['To'],
            'subject' => $email['subject'],
            'message' => substr($body, 0, Payload::MAX_BODY),
            'headers' => self::archived_headers($mail, $email),
            'source' => $email['source'],
            'replayable' => $store_body && $whole && $readable && $email['complete'] && !$missing && $email['to'] !== [] && ($email['file_names'] === [] || $snapshot !== null),
        ] + ($snapshot ?? ['attachments' => [], 'embeds' => []])) : '';
        return wp_json_encode([
            'from' => $email['sender'],
            'raised' => $email['raised'],
            'to' => $email['to'],
            'cc' => $email['cc'],
            'bcc' => $email['bcc'],
            'reply_to' => $email['reply_to'],
            'body_saved' => $store_body && $sealed !== '',
            'body_truncated' => !$whole,
            // Why the content is missing although the archive is on.
            'body_skipped' => match (true) {
                $email['body'] === null => 'queue',
                !$settings['store_body'] => '',
                $email['sensitive'] => 'sensitive',
                !$archive => 'filter',
                $sealed === '' => 'storage',
                default => '',
            },
            // The names of the files are only in the encrypted copy.
            'attachments' => count($email['file_names']),
            'source' => $email['source'],
            // A copy remembers the addresses of the original email, so a request for erasure also finds the copy. The archived
            // sender can be a visitor whose address the settings have replaced.
            'former' => array_values(array_unique(self::addresses(array_merge($email['former'], $sealed !== '' ? $email['lines']['From'] : [])))),
            'blocked' => $email['blocked'],
            'connection' => $email['connection'],
            'rule' => $email['rule'],
            'fallback' => $email['fallback'],
            'problem' => $failure !== '' ? Guidance::compact(self::without_files($email['problem'], $email)) : [],
            'first_problem' => Guidance::compact(self::without_files($email['first_problem'], $email)),
            'sealed' => $sealed,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Takes the paths and names of the attached files out of the answer of a server or of the mailer.
     */
    private static function without_files(array $problem, array $email): array
    {
        $files = (array) $email['files'];
        // The bytes of a file that exists only in memory stand where the path of the others does.
        $paths = array_column(array_filter($files, static fn(array $file): bool => !$file[5]), 0);
        $names = array_filter(array_merge($paths, array_column($files, 1), $email['file_names']), static fn($name): bool => is_string($name) && strlen($name) > 3);
        foreach (array_intersect_key($problem, ['message' => '', 'detail' => '']) as $key => $text) {
            $problem[$key] = str_replace($names, '***', (string) $text);
        }
        return $problem;
    }

    /**
     * Brings entries of the first package into the current form, 50 with each run: the number of attachments instead of
     * their names, no recognizable secrets in the subject and the answer of the server, and the original sender of an archived
     * copy where a request about personal data finds it. The copy itself stays as it is.
     */
    public static function clean_up(): void
    {
        global $wpdb;
        $last = get_option(self::CLEANUP);
        if ($last === false) {
            return;
        }
        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE id > %d AND erased = 0 ORDER BY id LIMIT 50', self::table(), (int) $last));
        if ($wpdb->last_error !== '') {
            return;
        }
        foreach ($ids as $id) {
            // Read one at a time, because an archived email can take several megabytes.
            $row = $wpdb->get_row($wpdb->prepare('SELECT subject, details FROM %i WHERE id = %d', self::table(), $id), ARRAY_A);
            $details = $row ? json_decode($row['details'], true) : null;
            if (!is_array($details)) {
                continue;
            }
            $archived = Vault::open((string) ($details['sealed'] ?? ''));
            $details['former'] = array_values(array_unique(self::addresses(array_merge((array) ($details['former'] ?? []), $archived === null ? [] : self::header_addresses($archived, 'From')))));
            $names = array_filter((array) ($details['attachments'] ?? []), static fn($name): bool => is_string($name) && strlen($name) > 3);
            if (is_array($details['attachments'] ?? null)) {
                $details['attachments'] = count($details['attachments']);
            }
            foreach (['problem', 'first_problem'] as $key) {
                $details[$key] = Guidance::compact(self::without_files((array) ($details[$key] ?? []), ['files' => [], 'file_names' => $names]));
            }
            $json = wp_json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
            if ($json === false || !self::rewrite((int) $id, ['subject' => Settings::mask($row['subject']), 'details' => $json])) {
                return;
            }
        }
        $ids === [] ? delete_option(self::CLEANUP) : update_option(self::CLEANUP, (int) end($ids), false);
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
     * Notes in a failed entry that its email was sent again, so nobody sends it a third time. $result is sent or queued.
     */
    public static function note_resent(int $id, string $result): void
    {
        global $wpdb;
        // Read now and not before the send, because the entry may have changed in the meantime.
        $entry = $wpdb->get_row($wpdb->prepare("SELECT details FROM %i WHERE id = %d AND failure <> '' AND erased = 0", self::table(), $id), ARRAY_A);
        if (!$entry) {
            return;
        }
        // rows() looks for the note in this order.
        $details = ['resent' => ['result' => $result, 'at' => gmdate('Y-m-d H:i:s')]] + self::details($entry);
        $json = wp_json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            self::rewrite($id, ['details' => $json]);
        }
    }

    /**
     * Changes the given columns of an entry. An entry that was erased in the meantime stays erased. False if the database
     * refused it.
     */
    private static function rewrite(int $id, array $columns): bool
    {
        global $wpdb;
        // A database error must not print the statement, it contains private mail data.
        $previous = $wpdb->suppress_errors(true);
        $changed = $wpdb->update(self::table(), $columns, ['id' => $id, 'erased' => 0]);
        $wpdb->suppress_errors($previous);
        return $changed !== false;
    }

    /**
     * Messages for the results of sending an email again: sent, queued and failed.
     */
    public static function resend_messages(): array
    {
        return [
            'sent' => __('The email was sent again and accepted. Whether it arrives only the inbox shows.', 's-edv-mail'),
            'queued' => __('The email waits in the queue. The background task sends it when its turn comes and the send limit allows it.', 's-edv-mail'),
            'failed' => __('The email was not sent again, or its result is unclear. If the attempt was made, a new entry in the email log names the reason.', 's-edv-mail'),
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
            'uncertain' => __('Result unclear', 's-edv-mail'),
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
     * One page of the email log, newest entries first. The column resent is sent or queued for a failed email that
     * was sent again, otherwise empty.
     */
    public static function rows(int $page, string $status, string $search): array
    {
        global $wpdb;
        $mode = self::mode($status);
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, sent_at, failure, recipients, subject,
             CASE WHEN failure = '' OR LOCATE('\"resent\":{', details) = 0 THEN ''
                 WHEN LOCATE('\"resent\":{\"result\":\"queued\"', details) > 0 THEN 'queued' ELSE 'sent' END AS resent FROM %i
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
     * The next EXPORT_BATCH entries for the CSV file, older than the entry with the number $cursor. Of the details only the
     * beginning is read, which names sender and direct recipients, because the archived content can be large.
     */
    public static function export_rows(int $cursor, string $status, string $search): array
    {
        global $wpdb;
        $mode = self::mode($status);
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, sent_at, failure, subject,
             CASE WHEN LOCATE(',\"cc\":', details) > 0 THEN LEFT(details, LOCATE(',\"cc\":', details) - 1) ELSE '' END AS head,
             LOCATE('\"blocked\":[\"', details) > 0 AS reduced FROM %i
             WHERE id < %d AND created_at > %s AND erased = 0
             AND (%d = 0 OR (%d = 1 AND failure <> '') OR (%d = 2 AND failure = ''))
             AND (%s = '' OR subject LIKE %s OR recipients LIKE %s)
             ORDER BY id DESC LIMIT %d",
            self::table(), $cursor, self::cutoff(), $mode, $mode, $mode, $search, $like, $like, self::EXPORT_BATCH
        ), ARRAY_A);
    }

    /**
     * Direct recipients of a row from export_rows() or of_order(), without Cc and Bcc. A copy that became the main recipient,
     * because all others are blocked, stays out. Empty if the entry does not say who they were.
     */
    public static function direct_recipients(array $row): string
    {
        $data = json_decode($row['head'] . '}', true);
        // Entries of the first package do not say whether a blocked recipient was replaced by a copy.
        if (!isset($data['raised']) && $row['reduced']) {
            return '';
        }
        return implode(', ', array_diff(self::addresses($data['to'] ?? []), self::addresses($data['raised'] ?? [])));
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
            "SELECT id, created_at, sent_at, failure, subject,
             CASE WHEN LOCATE(',\"cc\":', details) > 0 THEN LEFT(details, LOCATE(',\"cc\":', details) - 1) ELSE '' END AS head,
             LOCATE('\"blocked\":[\"', details) > 0 AS reduced FROM %i
             WHERE order_id = %d AND erased = 0 AND created_at > %s ORDER BY id DESC LIMIT %d",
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

    /**
     * Gives entries the flag of an alert channel back, because the alert was not accepted.
     */
    public static function mark_waiting(array $ids, int $flag): void
    {
        global $wpdb;
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each number of the list.
            $wpdb->query($wpdb->prepare(
                'UPDATE %i SET pending = pending + %d WHERE (pending & %d) = 0 AND erased = 0 AND id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')',
                self::table(), $flag, $flag, ...$chunk
            ));
        }
    }

    /**
     * Drops the open alerts of one or several channels, all of them or none. The entries themselves stay. Returns false if
     * the database refuses it.
     */
    public static function drop_pending(int $flags): bool
    {
        global $wpdb;
        return $wpdb->query($wpdb->prepare('UPDATE %i SET pending = pending - (pending & %d) WHERE (pending & %d) <> 0', self::table(), $flags, $flags)) !== false;
    }
}
