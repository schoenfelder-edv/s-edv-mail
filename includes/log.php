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
    public const HELD = ['copy', 'blocked'];

    /**
     * Results that leave open whether the email has arrived.
     */
    public const UNCLEAR = ['uncertain', 'queue_uncertain'];

    /**
     * What became of the emails of watch() so far, empty outside of it.
     */
    private static array $watched = [];

    /**
     * Creation time that with_origin() keeps, and the number of calls of wp_mail() around it. Empty outside of it.
     */
    private static array $origin = [];

    /**
     * Name of the table on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_log';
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
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            sent_at datetime DEFAULT NULL,
            failure varchar(32) NOT NULL DEFAULT '',
            pending tinyint(3) unsigned NOT NULL DEFAULT 0,
            erased tinyint(1) unsigned NOT NULL DEFAULT 0,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            recipients text NOT NULL,
            reply_to varchar(191) NOT NULL DEFAULT '',
            subject text NOT NULL,
            details longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY pending_id (pending,id),
            KEY order_id (order_id)
        ) $charset;",
            $change,
        );
    }

    /**
     * True if the database has this table.
     */
    public static function exists(string $table): bool
    {
        global $wpdb;
        // Some database servers return table names in lower case.
        return strcasecmp(
            (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))),
            $table,
        ) === 0;
    }

    /**
     * End of the storage time in UTC. Whatever was created at this time or earlier is due for deletion.
     */
    public static function cutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - Settings::retention() * DAY_IN_SECONDS);
    }

    /**
     * Deletes everything past the storage time. A failure of the database is noted in an option.
     */
    public static function purge(): void
    {
        global $wpdb;
        if (
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at <= %s', self::table(), self::cutoff())) ===
            false
        ) {
            update_option(self::STORAGE_ERROR, time(), false);
        }
    }

    /**
     * Number of entries a storage time of $days would delete now. Null if the database gives no answer.
     */
    public static function older_than(int $days): ?int
    {
        global $wpdb;
        $number = Settings::read(
            static fn() => $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM %i WHERE created_at <= %s',
                    self::table(),
                    gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS),
                ),
            ),
        );
        return $number === false ? null : (int) $number;
    }

    /**
     * Writes one send attempt to the log. Content and attachments are stored encrypted and only if enabled.
     * $message carries the classification and origin of an email that never reached the mailer.
     * Without either, the email counts as sensitive and its text is not stored. An email older than the storage time gets
     * no entry. An accepted email is also noted for delivery feedback and measuring. A failed insert leaves a mark for the
     * notices of the plugin that stays for a day. Returns whether there is an entry. The setting that hides subjects does not apply to a notice of
     * the queue about emails it cannot name. A failed entry whose email fails once more is replaced by the new entry.
     */
    public static function record(array $mail, string $failure, ?Mailer $mailer = null, array $message = []): bool
    {
        global $wpdb;
        $created = self::origin();
        $own = self::own();
        if ($own && in_array($failure, self::UNCLEAR, true)) {
            self::$watched['unclear'] = true;
        }
        // Without the plugin on this website of the network nothing would delete the entry again.
        if ($created <= self::cutoff() || !Settings::active_here()) {
            return false;
        }
        $email = $mailer !== null ? self::from_mailer($mailer) : self::from_arguments($mail, $message);
        $details = self::stored_details($mail, $email, $failure);
        // Whoever sends the test email sees its result at once, so it raises no alert.
        // A held or refused email is no news for the alert channels, and a test copy never raises an alert.
        $quiet = $email['test'] || in_array($failure, self::HELD, true) || SiteCopy::held();
        // Such a notice consists of its subject only. Everything it has to say stands there.
        $hidden = Settings::get()['hide_subject'] && ($mailer !== null || array_keys($mail) !== ['subject']);
        // A database error must not print the insert statement, it contains private mail data.
        $previous = $wpdb->suppress_errors(true);
        try {
            $insert = static fn(): bool => $wpdb->insert(
                self::table(),
                [
                    'created_at' => $created,
                    // A message sent later than it was created, from the queue or sent again, also keeps the real time.
                    'sent_at' => self::kept_time() !== '' ? gmdate('Y-m-d H:i:s') : null,
                    'failure' => $failure,
                    'order_id' => $email['order'],
                    'pending' => !$quiet && ($failure !== '' || $email['fallback']) ? Alerts::pending_flags() : 0,
                    'recipients' => substr(
                        implode(', ', array_merge($email['to'], $email['cc'], $email['bcc'])),
                        0,
                        65535,
                    ),
                    'reply_to' => substr(implode(', ', $email['reply_to']), 0, 191),
                    'subject' => $hidden ? __('(subject not stored)', 's-edv-mail') : self::subject($email['subject']),
                    'details' => $details,
                ],
                ['%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s'],
            ) !== false;
            // A passing problem such as a deadlock must not cost the only trace of an email.
            $saved = $details !== false && ($insert() || $insert());
            $id = $saved ? (int) $wpdb->insert_id : 0;
            if ($own) {
                self::$watched['entry'] = $id;
            }
            if ($saved && $failure === '' && $mailer) {
                Delivery::save($id, $created, $mailer->getLastMessageID());
                if ($mailer->s_edv_mail_tracking) {
                    Tracking::save($id, $created, $mailer->s_edv_mail_tracking);
                }
            }
        } finally {
            $wpdb->suppress_errors($previous);
        }
        $noted = (int) get_option(self::STORAGE_ERROR);
        if (!$saved) {
            update_option(self::STORAGE_ERROR, time(), false);
        } elseif ($noted > 0 && $noted < time() - DAY_IN_SECONDS) {
            delete_option(self::STORAGE_ERROR);
        }
        if ($saved && $failure !== '') {
            foreach ($mailer->s_edv_mail_repeats ?? ($message['repeats'] ?? []) as $repeated) {
                self::replace((int) $repeated, $id, $failure, $details);
            }
        }
        return $saved;
    }

    /**
     * A subject the way the log stores it: without recognizable secrets and at most 4096 bytes long.
     */
    public static function subject(string $subject): string
    {
        return Settings::utf8(Settings::mask($subject), 4096);
    }

    /**
     * Notes in a failed entry that its email failed once more. Only the new entry stays open then, so nobody sends the same
     * email from both. $failure and $details belong to the new entry. If the email cannot be sent again from there, the earlier
     * entry stays open, also after it had waited in the queue, unless the email may have arrived.
     */
    private static function replace(int $id, int $new, string $failure, string $details): void
    {
        $copy = Vault::open((string) (self::details(['details' => $details])['sealed'] ?? ''));
        if (!empty($copy['replayable']) || in_array($failure, self::UNCLEAR, true)) {
            self::note_resent($id, 'replaced', $new);
            in_array($failure, self::UNCLEAR, true) ? Reports::settle($id) : Reports::reopen($id, $new);
            return;
        }
        self::reopen($id);
    }

    /**
     * Takes the note out of a failed entry that its email waits in the queue again. Any other note stays. On a possible test
     * copy this one stays as well, because the live website may have sent the waiting email.
     */
    private static function reopen(int $id): void
    {
        if (!SiteCopy::held()) {
            self::change_note($id, 'queued', []);
            Reports::reopen($id, $id);
        }
    }

    /**
     * Reserves an entry for the request that sends its email again, so two of them do not send it at the same moment. $entry
     * must be as this request has read it. False if another request was faster or the database refused it. If the request
     * breaks off the reservation stays, because nobody knows then whether the email was sent.
     */
    public static function claim(array $entry): bool
    {
        $details = self::details($entry);
        if (self::resent($details) === 'sending') {
            return false;
        }
        return self::exchange(
            $entry,
            ['resent' => ['result' => 'sending', 'at' => gmdate('Y-m-d H:i:s'), 'entry' => 0]] + $details,
        ) === 1;
    }

    /**
     * Takes back what claim() has noted in an entry whose email was not sent, so it is open as before. A result that was noted
     * meanwhile stays.
     */
    public static function release(array $entry): void
    {
        self::change_note(
            (int) $entry['id'],
            'sending',
            array_intersect_key(self::details($entry), ['resent' => true]),
        );
    }

    /**
     * Replaces the note about sending an email again if it has the result $from. $note is empty or has the new one as resent.
     */
    private static function change_note(int $id, string $from, array $note): void
    {
        self::amend($id, static function (array $entry) use ($from, $note): ?array {
            $details = self::details($entry);
            if (($details['resent']['result'] ?? '') !== $from) {
                return null;
            }
            unset($details['resent']);
            return $note + $details;
        });
    }

    /**
     * What became of a failed email that was sent again: a result of note_resent(), sending while another request does it, or
     * unclear if that one broke off. Empty if it was not sent again.
     */
    public static function resent(array $details): string
    {
        $result = $details['resent']['result'] ?? '';
        return $result === 'sending' &&
            $details['resent']['at'] < gmdate('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS)
            ? 'unclear'
            : $result;
    }

    /**
     * What the log needs to know about an email the mailer has prepared, in the form record() works with.
     * The lines hold the addresses with their names, also those that were left out because they are blocked, so an email sent
     * again reaches them once they are released.
     */
    private static function from_mailer(Mailer $mailer): array
    {
        $people = [];
        foreach (['to', 'cc', 'bcc', 'Reply-To'] as $kind) {
            $people[$kind] = $mailer->s_edv_mail_people($kind);
        }
        // An address from the settings stays out of the lines, so that an email sent again uses the settings of that day.
        $lines = static fn(string $kind): array => array_values(
            array_map(
                static fn(array $entry): string => Payload::person((string) $entry[0], (string) ($entry[1] ?? '')),
                array_filter(
                    $mailer->s_edv_mail_written[$kind] ?? $people[$kind],
                    static fn(array $entry): bool => strcasecmp(
                        (string) $entry[0],
                        $mailer->s_edv_mail_added[ucfirst($kind)] ?? '',
                    ) !== 0,
                ),
            ),
        );
        // The sender the message arrived with, so that a copy sent again takes the same route.
        $from = '';
        $sender = (string) Blocked::ascii($mailer->s_edv_mail_from);
        if (is_email($sender)) {
            $name = preg_match('/[<>"\\\\[:cntrl:]]/', $mailer->s_edv_mail_from_name)
                ? ''
                : trim($mailer->s_edv_mail_from_name);
            $from = $name !== '' ? $name . ' <' . $sender . '>' : $sender;
        }
        $files = $mailer->getAttachments();
        return [
            // A plugin can add a link after the email was classified.
            'sensitive' =>
                $mailer->s_edv_mail_sensitive ||
                Transport::private_link([
                    'message' => $mailer->s_edv_mail_original_body,
                    'subject' => (string) $mailer->Subject,
                ]),
            'source' => $mailer->s_edv_mail_source,
            'former' => $mailer->s_edv_mail_former,
            'test' => $mailer->s_edv_mail_test,
            'order' => $mailer->s_edv_mail_order,
            'subject' => (string) $mailer->Subject,
            'body' => $mailer->s_edv_mail_original_body,
            'html' => $mailer->s_edv_mail_html(),
            'charset' => $mailer->CharSet,
            'plain_part' => $mailer->AltBody !== '',
            'header_text' => $mailer->s_edv_mail_header_text,
            // Older WordPress versions lose the boundary of a finished multipart text, and the archive cannot hold an invitation.
            'complete' =>
                !$mailer->s_edv_mail_incomplete &&
                $mailer->s_edv_mail_boundary() === '' &&
                ($mailer->AltBody === '' || empty($mailer->Ical)) &&
                preg_match('#^\s*(?:multipart/(?!alternative)|text/calendar)#i', (string) $mailer->ContentType) !== 1,
            'files' => $files,
            'file_names' => array_column($files, 2),
            'sender' => (string) Blocked::ascii($mailer->From),
            'to' => array_column($people['to'], 0),
            'cc' => array_column($people['cc'], 0),
            'bcc' => array_column($people['bcc'], 0),
            'copied' => $mailer->s_edv_mail_added['Bcc'] ?? '',
            'reply_to' => array_column($people['Reply-To'], 0),
            'lines' => [
                'From' => $from === '' ? [] : [$from],
                'To' => $lines('to'),
                'Cc' => $lines('cc'),
                'Bcc' => $lines('bcc'),
                'Reply-To' => $lines('Reply-To'),
            ],
            'blocked' => $mailer->s_edv_mail_blocked,
            'copy_refused' => $mailer->s_edv_mail_copy_refused,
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
        $resolved = isset($mail['message'])
            ? Payload::resolve($mail)
            : [
                'html' => false,
                'plain_part' => false,
                'calendar' => false,
                'from' => '',
                'charset' => '',
                'boundary' => false,
            ];
        // Domains with umlauts are stored in their technical form, so a request for erasure finds them.
        $mail =
            map_deep(['to' => $mail['to'] ?? [], 'headers' => $mail['headers'] ?? []], [Blocked::class, 'ascii']) +
            $mail;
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
            'plain_part' => $resolved['plain_part'],
            'header_text' => !empty($message['header_text']),
            'complete' => !$resolved['boundary'] && !$resolved['calendar'],
            'files' => null,
            'file_names' => Payload::file_names($mail),
            'sender' => Settings::get()['from'],
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'reply_to' => $reply,
            'lines' => [
                'From' => $from === '' ? [] : [$from],
                'To' => $to,
                'Cc' => $cc,
                'Bcc' => $bcc,
                'Reply-To' => $reply,
            ],
            'blocked' => [],
            'copy_refused' => '',
            'copied' => '',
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
     * if the archive is on or failed emails are kept, and neither the email is sensitive nor a filter objects.
     */
    private static function stored_details(array $mail, array $email, string $failure): string|false
    {
        $settings = Settings::get();
        $archive = apply_filters('s_edv_mail_archive_content', true, $mail) === true;
        $kept = $settings['keep_failed'] && $failure !== '';
        $store_body = ($settings['store_body'] || $kept) && !$email['sensitive'] && $archive;
        $store_files =
            ($settings['store_files'] || $kept) &&
            !$email['sensitive'] &&
            apply_filters('s_edv_mail_archive_attachments', true, $mail) === true;
        $body = $store_body ? (string) $email['body'] : '';
        $snapshot = $store_files ? self::file_copies($mail, $email) : null;
        $whole = strlen($body) <= Payload::MAX_BODY;
        // The archive only takes UTF-8. Some other character sets consist of plain ASCII bytes and look valid.
        $readable =
            preg_match('//u', $body . $email['subject']) === 1 &&
            in_array(strtolower($email['charset']), ['utf-8', 'utf8', 'us-ascii', ''], true);
        // WordPress also sends an email without a file that does not exist. A copy without it must not go out as the original.
        $files =
            $email['files'] ?? ($snapshot === null ? null : array_merge($snapshot['attachments'], $snapshot['embeds']));
        $missing = $files !== null && count(Payload::file_names($mail)) > count($files);
        $headers = self::archived_headers($mail, $email);
        $sealed =
            $store_body || $snapshot
                ? Vault::seal(
                    [
                        'to' => $email['lines']['To'],
                        'subject' => $email['subject'],
                        'message' => substr($body, 0, Payload::MAX_BODY),
                        'headers' => $headers,
                        'source' => $email['source'],
                        'blocked' => $email['blocked'],
                        'usual_sender' => Payload::usual_sender($headers),
                        'plain_part' => $email['plain_part'],
                        'header_text' => $email['header_text'],
                        // Other plugins have changed what the mailer has prepared, for example with a template.
                        'finished' => $email['files'] !== null || Payload::carried($mail)['finished'],
                        'replayable' =>
                            $store_body &&
                            $whole &&
                            $readable &&
                            $email['complete'] &&
                            !$missing &&
                            $email['to'] !== [] &&
                            ($email['file_names'] === [] || $snapshot !== null),
                    ] +
                        ($snapshot ?? ['attachments' => [], 'embeds' => []]),
                )
                : '';
        // latest(), last_accepted() and export_rows() look for some of these keys in this order.
        return wp_json_encode(
            [
                'from' => $email['sender'],
                'raised' => $email['raised'],
                'to' => $email['to'],
                'cc' => $email['cc'],
                'bcc' => $email['bcc'],
                'reply_to' => $email['reply_to'],
                'test' => $email['test'],
                'body_saved' => $store_body && $sealed !== '',
                // Text or files that are only here because the email failed.
                'kept' =>
                    $kept && (!$settings['store_body'] || (!$settings['store_files'] && $email['file_names'] !== [])),
                'body_truncated' => !$whole,
                // Why the content is missing although the archive is on, or because this is a test copy.
                'body_skipped' => match (true) {
                    $email['body'] === null => 'queue',
                    $failure === 'copy' && SiteCopy::state() === 'copy' => 'copy',
                    !$settings['store_body'] && !$kept => '',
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
                'former' => array_values(
                    array_unique(
                        self::addresses(array_merge($email['former'], $sealed !== '' ? $email['lines']['From'] : [])),
                    ),
                ),
                'blocked' => $email['blocked'],
                'copy_refused' => $email['copy_refused'],
                // The hidden copy from the settings of this moment, for later delivery feedback.
                'copied' => $email['copied'],
                'connection' => $email['connection'],
                'rule' => $email['rule'],
                'fallback' => $email['fallback'],
                'problem' => $failure !== '' ? Guidance::compact(self::without_files($email['problem'], $email)) : [],
                'first_problem' => Guidance::compact(self::without_files($email['first_problem'], $email)),
                'sealed' => $sealed,
            ],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Copies of the attached files for the archive, or null if they cannot be kept. The files of an email that never reached
     * the mailer are read from their paths, and one that does not exist is left out.
     */
    private static function file_copies(array $mail, array $email): ?array
    {
        if ($email['files'] !== null) {
            return Payload::mailer_files($email['files']);
        }
        $captured = $email['file_names'] !== [] ? Payload::capture($mail) : null;
        return $captured === null ? null : array_intersect_key($captured, ['attachments' => true, 'embeds' => true]);
    }

    /**
     * Takes the paths and names of the attached files out of the answer of a server or of the mailer.
     */
    private static function without_files(array $problem, array $email): array
    {
        $files = (array) $email['files'];
        // The bytes of a file that exists only in memory stand where the path of the others does.
        $paths = array_column(array_filter($files, static fn(array $file): bool => !$file[5]), 0);
        $names = array_filter(
            array_merge($paths, array_column($files, 1), $email['file_names']),
            static fn($name): bool => is_string($name) && strlen($name) > 3,
        );
        foreach (array_intersect_key($problem, ['message' => '', 'detail' => '']) as $key => $text) {
            $problem[$key] = str_replace($names, '***', (string) $text);
        }
        return $problem;
    }

    /**
     * Brings entries of version 1.0.0 into the current form, 50 with each run: the number of attachments instead of
     * their names, no recognizable secrets in the subject and the answer of the server, and the original sender of an archived
     * copy where a request about personal data finds it. The copy itself stays as it is.
     */
    public static function clean_up(): void
    {
        global $wpdb;
        $last = Settings::read(static fn() => get_option(self::CLEANUP));
        if ($last === false) {
            return;
        }
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE id > %d AND erased = 0 ORDER BY id LIMIT 50',
                self::table(),
                (int) $last,
            ),
        );
        if ($wpdb->last_error !== '') {
            return;
        }
        foreach ($ids as $id) {
            // One at a time, because an archived email can take several megabytes. An entry the database does not give or does not
            // take is tried again with the next run.
            $subject = '';
            $done = self::amend((int) $id, static function (array $entry) use (&$subject): ?array {
                $subject = $entry['subject'];
                return self::current_form($entry);
            });
            // A database error must not print the statement, it contains private mail data.
            $previous = $wpdb->suppress_errors(true);
            $done =
                $done &&
                $wpdb->update(self::table(), ['subject' => Settings::mask($subject)], ['id' => $id, 'erased' => 0]) !==
                    false;
            $wpdb->suppress_errors($previous);
            if (!$done) {
                return;
            }
        }
        $ids === [] ? delete_option(self::CLEANUP) : update_option(self::CLEANUP, (int) end($ids), false);
    }

    /**
     * The details of an entry of version 1.0.0 in the form clean_up() describes, or null if they are not readable.
     */
    private static function current_form(array $entry): ?array
    {
        $details = json_decode($entry['details'], true);
        if (!is_array($details)) {
            return null;
        }
        $archived = Vault::open((string) ($details['sealed'] ?? ''));
        $details['former'] = array_values(
            array_unique(
                self::addresses(
                    array_merge(
                        (array) ($details['former'] ?? []),
                        $archived === null ? [] : self::header_addresses($archived, 'From'),
                    ),
                ),
            ),
        );
        $names = array_filter(
            (array) ($details['attachments'] ?? []),
            static fn($name): bool => is_string($name) && strlen($name) > 3,
        );
        if (is_array($details['attachments'] ?? null)) {
            $details['attachments'] = count($details['attachments']);
        }
        foreach (['problem', 'first_problem'] as $key) {
            $details[$key] = Guidance::compact(
                self::without_files((array) ($details[$key] ?? []), ['files' => [], 'file_names' => $names]),
            );
        }
        return $details;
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
     * The email addresses in one header of an email, whether its headers are a text, a list or named by key. Like WordPress it
     * also reads an indented line and one with a space before the colon.
     */
    public static function header_addresses(array $mail, string $name): array
    {
        $found = [];
        foreach (Payload::header_lines($mail['headers'] ?? []) as $key => $line) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                $found = array_merge($found, self::addresses($line));
            } elseif (is_string($line) && preg_match('/^\s*' . $name . '\s*:(.*)$/is', $line, $match) === 1) {
                $found = array_merge($found, self::addresses($match[1]));
            }
        }
        return $found;
    }

    /**
     * Notes in a failed entry that its email was sent again, so nobody sends it a third time. $result is sent, queued or
     * replaced, if the new attempt failed as well and has an entry of its own, whose number is $newer. A copy with text or
     * files that were only kept for this purpose is deleted then. Only while the email waits in the queue the copy stays.
     */
    public static function note_resent(int $id, string $result, int $newer = 0): void
    {
        // Without the note the entry would offer to send the email once more.
        self::amend($id, static function (array $entry) use ($result, $newer): ?array {
            $noted = self::details($entry)['resent']['result'] ?? '';
            // The background task can be faster than the request that has put the email into the queue.
            $over = $result === 'queued' && in_array($noted, ['sent', 'replaced'], true);
            if ($entry['failure'] === '' || $over) {
                return null;
            }
            // rows() looks for the note in this order.
            $resent = ['result' => $result, 'at' => gmdate('Y-m-d H:i:s'), 'entry' => $newer];
            $details = ['resent' => $resent] + self::details($entry);
            if ($result !== 'queued' && !empty($details['kept'])) {
                $skipped = $result === 'replaced' ? 'replaced' : 'resent';
                $details = ['sealed' => '', 'body_saved' => false, 'body_skipped' => $skipped] + $details;
            }
            return $details;
        });
        if ($result === 'sent') {
            Reports::settle($id);
        }
    }

    /**
     * Text in place of entries that the database did not give.
     */
    public static function unreadable(): string
    {
        return __('The email log cannot be read right now, because the database gave no answer. Try again later.', 's-edv-mail');
    }

    /**
     * True if the email of a failed entry with these details is only sent again from its newer entry. Once that one was
     * deleted, the earlier entry is the only way left.
     */
    public static function superseded(array $details): bool
    {
        global $wpdb;
        $resent = $details['resent'] ?? [];
        return ($resent['result'] ?? '') === 'replaced' &&
            (empty($resent['entry']) || self::entry((int) $resent['entry']) !== null || $wpdb->last_error !== '');
    }

    /**
     * Changes the details of an entry without undoing what another request stores in it at the same moment. $change gets the
     * entry as it is now and returns its new details, or null if it stays as it is. An erased or
     * deleted entry is left alone. False if the database gave no answer, refused the change or others were faster each time.
     */
    private static function amend(int $id, callable $change): bool
    {
        global $wpdb;
        for ($try = 0; $try < 5; $try++) {
            // FOR UPDATE makes the database show the newest entry, also inside the transaction of another plugin.
            $entry = Settings::read(
                static fn() => $wpdb->get_row(
                    $wpdb->prepare(
                        'SELECT id, failure, subject, details FROM %i WHERE id = %d AND erased = 0 FOR UPDATE',
                        self::table(),
                        $id,
                    ),
                    ARRAY_A,
                ),
            );
            if ($entry === false) {
                return false;
            }
            $details = $entry ? $change($entry) : null;
            if ($details === null) {
                return true;
            }
            if (self::exchange($entry, $details) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stores new details in an entry that is still as $entry has read it and was not erased.
     * Returns 1 if it did, 0 if the entry has changed meanwhile, and false if the database refused it.
     */
    private static function exchange(array $entry, array $details): int|false
    {
        global $wpdb;
        $json = wp_json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        // The database reports an update that changes nothing like one that found no entry.
        if ($json === $entry['details']) {
            return 1;
        }
        // A database error must not print the statement, it contains private mail data.
        $previous = $wpdb->suppress_errors(true);
        $changed = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET details = %s WHERE id = %d AND erased = 0 AND SHA2(details, 256) = %s',
                self::table(),
                $json,
                (int) $entry['id'],
                hash('sha256', $entry['details']),
            ),
        );
        $wpdb->suppress_errors($previous);
        return $changed;
    }

    /**
     * Messages for the results of sending an email again: sent, queued, failed, unclear, empty (no complete copy), off
     * (sending is off) and busy (reserved by another request or not readable). While the website may be a test copy, queued says so.
     */
    public static function resend_messages(): array
    {
        return [
            'sent' => __('The email was sent again and accepted. Only the inbox can tell you whether it arrived.', 's-edv-mail'),
            'queued' => SiteCopy::held()
                ? __('The email is held back until you have answered whether this website is a test copy.', 's-edv-mail')
                : __('The email waits in the queue. The background task sends it when its turn comes and the send limit allows it.', 's-edv-mail'),
            'failed' => __('The email was not accepted. The newest entry in the email log names the reason.', 's-edv-mail'),
            'unclear' => __('It is unclear whether the email was sent. Ask the recipient before sending it once more.', 's-edv-mail'),
            'empty' => __('The email was not sent again, because the log has no complete copy of its content.', 's-edv-mail'),
            'off' => __('The email was not sent again, because sending is off.', 's-edv-mail'),
            'busy' => __('The email was not sent, because another request is sending it right now or the database gave no answer. Reload the page and look at the result first.', 's-edv-mail'),
        ];
    }

    /**
     * Time of the send attempt. It differs from the creation time when the email waited or was sent again.
     */
    public static function sent_time(array $row): string
    {
        return (string) ($row['sent_at'] ?? '' ?: $row['created_at']);
    }

    /**
     * Creation time of an email that was sent at least a minute later, otherwise an empty string.
     */
    public static function created_earlier(array $row): string
    {
        $sent = strtotime(self::sent_time($row) . ' UTC');
        $created = strtotime($row['created_at'] . ' UTC');
        return $sent !== false && $created !== false && $sent - $created >= MINUTE_IN_SECONDS
            ? (string) $row['created_at']
            : '';
    }

    /**
     * Creation time for a new entry: that of the original message inside with_origin(), otherwise now.
     */
    public static function origin(): string
    {
        return self::kept_time() ?: gmdate('Y-m-d H:i:s');
    }

    /**
     * The creation time from with_origin() for its own email, otherwise an empty string. An email another plugin sends while
     * that one is on its way is a new one.
     */
    private static function kept_time(): string
    {
        return self::$origin !== [] && self::depth() <= self::$origin['depth'] + 1 ? self::$origin['created'] : '';
    }

    /**
     * How many calls of wp_mail() are running at this moment. More than one means that a plugin sends an email of its own while
     * another one is on its way.
     */
    public static function depth(): int
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- tells an email from one that is sent in between.
        $calls = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        return count(
            array_filter(
                $calls,
                static fn(array $call): bool => $call['function'] === 'wp_mail' && !isset($call['class']),
            ),
        );
    }

    /**
     * True while wp_mail() handles an email that watch() sends itself, and not one that a plugin sends in between.
     */
    public static function own(): bool
    {
        return self::$watched !== [] && !self::$watched['settled'] && self::depth() === self::$watched['depth'] + 1;
    }

    /**
     * Notes that the email of watch() has its result. Whatever is sent from now on belongs to others.
     */
    public static function settle(): void
    {
        self::$watched['settled'] = true;
    }

    /**
     * Notes that the email on its way was added to the queue.
     */
    public static function note_queued(): void
    {
        if (self::own()) {
            self::$watched['queued'] = true;
        }
    }

    /**
     * Runs a send and tells what became of its own emails, whatever other plugins send in between. $send returns whether they
     * were accepted. Returns that in sent, the number of the newest log entry or 0 in entry, and in result one of sent, queued,
     * unclear if the email may have arrived, or failed. All of them are keys of resend_messages().
     */
    public static function watch(callable $send): array
    {
        $outer = self::$watched;
        self::$watched = [
            'depth' => self::depth(),
            'entry' => 0,
            'queued' => false,
            'unclear' => false,
            'settled' => false,
        ];
        try {
            $sent = (bool) $send();
            $own = self::$watched;
        } finally {
            self::$watched = $outer;
        }
        return [
            'sent' => $sent,
            'entry' => $own['entry'],
            'result' => match (true) {
                $sent => $own['queued'] ? 'queued' : 'sent',
                default => $own['unclear'] ? 'unclear' : 'failed',
            },
        ];
    }

    /**
     * Runs a send that keeps the creation time, and with it the deletion date, of the original message.
     * Returns the result of the send, or false without sending if the storage time of that message is over.
     */
    public static function with_origin(string $created, callable $send): bool
    {
        if ($created <= self::cutoff()) {
            return false;
        }
        $previous = self::$origin;
        self::$origin = ['created' => $created, 'depth' => self::depth()];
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
            'queue_full' => __('Too many waiting emails from this plugin or theme', 's-edv-mail'),
            'queue_limit' => __('Too large to wait for the send limit', 's-edv-mail'),
            'queue_expired' => __('Waited too long in the queue', 's-edv-mail'),
            'copy' => __('Not sent from a test copy', 's-edv-mail'),
            'blocked' => __('Recipient blocked', 's-edv-mail'),
            default => __('Sending failed', 's-edv-mail'),
        };
    }

    /**
     * Failures as a list for a database query. Only for the fixed names of this class.
     */
    private static function quoted(array $failures): string
    {
        return "'" . implode("', '", $failures) . "'";
    }

    /**
     * Condition for the results of one status of the list: sent (accepted), held (held back on purpose or unclear), failed
     * (neither of them) and open (failed, but neither a test nor sent again). Empty for all others, which show every entry.
     */
    private static function status_condition(string $status): string
    {
        $held = self::quoted([...self::HELD, ...self::UNCLEAR]);
        $failed = " AND failure NOT IN ('', $held)";
        return match ($status) {
            'sent' => " AND failure = ''",
            'failed' => $failed,
            'open' => $failed . " AND LOCATE('\"resent\":{', details) = 0 AND LOCATE('\"test\":true', details) = 0",
            'held' => " AND failure IN ($held)",
            default => '',
        };
    }

    /**
     * Conditions for the entries a filter lets through, with all values already prepared. The list, its number, the CSV file and
     * the number of open failures share them. The filter can have a status, a search text and a number of days, 1 for today
     * only. As in the reports, the time of creation counts.
     */
    private static function matching(array $filter): string
    {
        global $wpdb;
        // No entry is older than the storage time, and the database refuses a date that lies too far back.
        $days = min((int) ($filter['days'] ?? 0), Settings::retention() + 1);
        $search = (string) ($filter['search'] ?? '');
        $where =
            $wpdb->prepare('created_at > %s AND erased = 0', self::cutoff()) .
            self::status_condition((string) ($filter['status'] ?? ''));
        if ($days > 0) {
            // A day begins at midnight of the website, because the list shows its times as well.
            $from = current_datetime()
                ->setTime(0, 0)
                ->modify('-' . ($days - 1) . ' days');
            $where .= $wpdb->prepare(' AND created_at >= %s', gmdate('Y-m-d H:i:s', $from->getTimestamp()));
        }
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where .= $wpdb->prepare(
                ' AND (subject LIKE %s OR recipients LIKE %s OR reply_to LIKE %s OR order_id = %d)',
                $like,
                $like,
                $like,
                self::order_number($search),
            );
        }
        return $where;
    }

    /**
     * Number under which WooCommerce stores the order a search asks for, with or without a leading #, or -1. A plugin for order
     * numbers of its own translates the number it shows, as it does when a customer tracks an order.
     */
    private static function order_number(string $search): int
    {
        if (preg_match('/^#?([1-9]\d{0,17})$/D', trim($search), $found) !== 1) {
            return -1;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of WooCommerce.
        $order = (int) apply_filters('woocommerce_shortcode_order_tracking_order_id', $found[1]);
        // All emails without an order have the number 0.
        return $order ?: -1;
    }

    /**
     * Entries with the columns of rows() for a condition, newest first. The condition must be prepared. If the database gives
     * no answer there are none, and the error is still in $wpdb->last_error.
     */
    private static function select(string $where, int $limit, int $offset): array
    {
        global $wpdb;
        $rows = Settings::read(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- the condition is prepared.
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at, sent_at, failure, recipients, subject,
             CASE WHEN failure = '' OR LOCATE('\"resent\":{', details) = 0 THEN ''
                 WHEN LOCATE('\"resent\":{\"result\":\"queued\"', details) > 0 THEN 'queued'
                 WHEN LOCATE('\"resent\":{\"result\":\"replaced\"', details) > 0 THEN 'replaced'
                 WHEN LOCATE('\"resent\":{\"result\":\"sending\"', details) > 0 THEN 'sending' ELSE 'sent' END AS resent,
             LOCATE('\"fallback\":true', details) > 0 AS fallback FROM %i WHERE " .
                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the condition is prepared.
                        $where .
                        ' ORDER BY id DESC LIMIT %d OFFSET %d',
                    self::table(),
                    $limit,
                    $offset,
                ),
                ARRAY_A,
            ),
        );
        return $rows ?: [];
    }

    /**
     * One page of the email log for a filter as in matching(), newest entries first. The column resent has the result of
     * note_resent() for a failed email that was sent again, otherwise it is empty. The column fallback is 1 if the backup
     * connection had to step in.
     */
    public static function rows(int $page, array $filter = [], int $limit = self::PER_PAGE): array
    {
        return self::select(self::matching($filter), $limit, (max(1, $page) - 1) * $limit);
    }

    /**
     * Number of entries for a filter as in matching(). If the database gives no answer it is 0, and the error is still in
     * $wpdb->last_error.
     */
    public static function total(array $filter = []): int
    {
        global $wpdb;
        return (int) Settings::read(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- matching() returns a prepared condition.
            static fn() => $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM %i WHERE ' .
                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the condition is prepared.
                        self::matching($filter),
                    self::table(),
                ),
            ),
        );
    }

    /**
     * The newest entry that says how sending works, or null, with the columns of rows(). An email that was held back on
     * purpose and the test of an additional connection say nothing about it. A test that failed before a connection was
     * chosen does.
     */
    public static function latest(): ?array
    {
        // The answer of the server names a connection as well. Only the one of the entry itself stands before the rule.
        $where =
            self::matching([]) .
            ' AND failure NOT IN (' .
            self::quoted(self::HELD) .
            ")
            AND (LOCATE('\"test\":true', details) = 0 OR LOCATE('\"connection\":\"\",\"rule\":', details) > 0
                OR LOCATE('\"connection\":\"" .
            Connections::PRIMARY .
            "\",\"rule\":', details) > 0)";
        return self::select($where, 1, 0)[0] ?? null;
    }

    /**
     * The next EXPORT_BATCH entries for the CSV file, older than the entry with the number $cursor, for a filter as in
     * matching(). Of the details only the beginning is read, which names sender and direct recipients, because the archived
     * content can be large. Null if the database gives no answer.
     */
    public static function export_rows(int $cursor, array $filter = []): ?array
    {
        global $wpdb;
        $rows = Settings::read(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- matching() returns a prepared condition.
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at, sent_at, failure, subject,
             CASE WHEN LOCATE(',\"cc\":', details) > 0 THEN LEFT(details, LOCATE(',\"cc\":', details) - 1) ELSE '' END AS head,
             LOCATE('\"blocked\":[\"', details) > 0 AS reduced FROM %i WHERE id < %d AND " .
                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the condition is prepared.
                        self::matching($filter) .
                        ' ORDER BY id DESC LIMIT %d',
                    self::table(),
                    $cursor,
                    self::EXPORT_BATCH,
                ),
                ARRAY_A,
            ),
        );
        return is_array($rows) ? $rows : null;
    }

    /**
     * Direct recipients of a row from export_rows() or of_order(), without Cc and Bcc. A copy that became the main recipient,
     * because all others are blocked, stays out. Empty if the entry does not say who they were.
     */
    public static function direct_recipients(array $row): string
    {
        $data = json_decode($row['head'] . '}', true);
        // Entries of version 1.0.0 do not say whether a blocked recipient was replaced by a copy.
        if (!isset($data['raised']) && $row['reduced']) {
            return '';
        }
        return implode(', ', array_diff(self::addresses($data['to'] ?? []), self::addresses($data['raised'] ?? [])));
    }

    /**
     * One log entry with all its details, or null if it does not exist, is past the storage time or was erased. If the database
     * gives no answer it is null as well, and the error is still in $wpdb->last_error.
     */
    public static function entry(int $id): ?array
    {
        global $wpdb;
        return Settings::read(
            static fn() => $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE id = %d AND created_at > %s AND erased = 0',
                    self::table(),
                    $id,
                    self::cutoff(),
                ),
                ARRAY_A,
            ),
        ) ?:
            null;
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
     * True if an entry may be sent to a corrected address: nobody got the email, not even a copy, and it had exactly one direct
     * recipient. Cc and Bcc do not count, not even one that took the place of a blocked recipient.
     */
    public static function correctable(array $entry): bool
    {
        $details = self::details($entry);
        return !in_array($entry['failure'], ['', 'copy', 'uncertain', 'queue_uncertain'], true) &&
            empty($details['resent']) &&
            empty($details['problem']['partial']) &&
            count(array_diff((array) ($details['to'] ?? []), (array) ($details['raised'] ?? []))) === 1;
    }

    /**
     * True if the mail server took the email for some of its recipients and refused others.
     */
    public static function partly_accepted(array $entry): bool
    {
        return $entry['failure'] === 'recipient' && !empty(self::details($entry)['problem']['partial']);
    }

    /**
     * Status, time, subject and recipients of these entries, at most ten.
     */
    public static function brief(array $ids): array
    {
        global $wpdb;
        $ids = array_slice(array_map('intval', $ids), 0, 10) ?: [0];
        return (array) $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each number of the list.
            $wpdb->prepare(
                'SELECT id, created_at, sent_at, failure, recipients, subject FROM %i WHERE erased = 0 AND id IN (' .
                    implode(',', array_fill(0, count($ids), '%d')) .
                    ') ORDER BY id',
                self::table(),
                ...$ids,
            ),
            ARRAY_A,
        );
    }

    /**
     * Number of accepted emails of the last days, the same ones the list shows.
     */
    public static function accepted(int $days): int
    {
        return self::total(['status' => 'sent', 'days' => $days]);
    }

    /**
     * Number of emails of the last days that nobody got and nobody has sent again, the same ones the list shows as open. Test
     * emails, unclear results and emails that were held back on purpose do not count.
     */
    public static function open_failures(int $days): int
    {
        return self::total(['status' => 'open', 'days' => $days]);
    }

    /**
     * Deletes all entries with their measuring data and delivery feedback. False if the database refused a part of it.
     */
    public static function clear(): bool
    {
        global $wpdb;
        $done = true;
        foreach ([Tracking::table(), Delivery::table(), self::table()] as $table) {
            $done = $wpdb->query($wpdb->prepare('DELETE FROM %i', $table)) !== false && $done;
        }
        return $done;
    }

    /**
     * Deletes the archived texts and files of all entries, but at most for 20 seconds. The entries themselves stay. True if
     * nothing is left.
     */
    public static function clear_content(): bool
    {
        global $wpdb;
        $end = time() + 20;
        $last = 0;
        do {
            $id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM %i WHERE id > %d AND erased = 0 AND LOCATE('\"sealed\":\"', details) > 0 AND LOCATE('\"sealed\":\"\"', details) = 0 ORDER BY id LIMIT 1",
                    self::table(),
                    $last,
                ),
            );
            if ($id === null) {
                return $wpdb->last_error === '';
            }
            $last = (int) $id;
            $cleared = self::amend(
                $last,
                static fn(array $entry): array => ['sealed' => '', 'body_saved' => false, 'body_skipped' => 'cleared'] +
                    self::details($entry),
            );
            if (!$cleared) {
                return false;
            }
        } while (time() < $end);
        return false;
    }

    /**
     * The latest emails about one WooCommerce order, newest first. Null if the database gives no answer.
     */
    public static function of_order(int $order, int $limit): ?array
    {
        global $wpdb;
        $rows = Settings::read(
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at, sent_at, failure, subject,
             CASE WHEN LOCATE(',\"cc\":', details) > 0 THEN LEFT(details, LOCATE(',\"cc\":', details) - 1) ELSE '' END AS head,
             LOCATE('\"blocked\":[\"', details) > 0 AS reduced FROM %i
             WHERE order_id = %d AND erased = 0 AND created_at > %s ORDER BY id DESC LIMIT %d",
                    self::table(),
                    $order,
                    self::cutoff(),
                    $limit,
                ),
                ARRAY_A,
            ),
        );
        return is_array($rows) ? $rows : null;
    }

    /**
     * UTC time of the latest accepted email, or an empty string. With the UTC time $since only an email counts that the main
     * connection has sent from then on.
     */
    public static function last_accepted(string $since = ''): string
    {
        global $wpdb;
        $main =
            $since === ''
                ? ''
                : $wpdb->prepare(
                    ' AND COALESCE(sent_at, created_at) >= %s AND LOCATE(%s, details) > 0',
                    $since,
                    '"connection":"' . Connections::PRIMARY . '","rule":',
                );
        return (string) $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the condition is prepared.
                "SELECT COALESCE(sent_at, created_at) FROM %i WHERE failure = '' AND erased = 0 AND created_at > %s$main ORDER BY id DESC LIMIT 1",
                self::table(),
                self::cutoff(),
            ),
        );
    }

    /**
     * The latest failed email of the last 24 hours that nobody has sent again, or null. Emails the plugin held back on purpose
     * and unclear results do not count, and a failed test only until a newer email says more about the sending.
     */
    public static function last_failure(): ?array
    {
        global $wpdb;
        $held = self::quoted([...self::HELD, ...self::UNCLEAR]);
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed names of this class.
        return $wpdb->get_row(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed names of this class.
                "SELECT id, created_at, failure, details FROM %i WHERE failure NOT IN ('', $held) AND erased = 0
             AND created_at > %s AND COALESCE(sent_at, created_at) > %s AND LOCATE('\"resent\":{', details) = 0
             AND (LOCATE('\"test\":true', details) = 0 OR id = %d) ORDER BY id DESC LIMIT 1",
                self::table(),
                self::cutoff(),
                gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
                (int) (self::latest()['id'] ?? 0),
            ),
            ARRAY_A,
        );
    }

    /**
     * Entries that still have to be reported through the alert channel with the given flag, at most 5000 at a time. Their
     * failure is bounce for an undeliverable email and failover for one that the backup connection sent.
     */
    public static function pending(int $flag): array
    {
        global $wpdb;
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT logs.id, CASE WHEN delivery.state = 'bounced' THEN 'bounce' WHEN logs.failure = '' THEN 'failover'
             ELSE logs.failure END AS failure FROM %i logs LEFT JOIN %i delivery ON delivery.id = logs.id
             WHERE logs.pending > 0 AND (logs.pending & %d) <> 0 AND logs.created_at > %s ORDER BY logs.id LIMIT 5000",
                self::table(),
                Delivery::table(),
                $flag,
                self::cutoff(),
            ),
            ARRAY_A,
        );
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
            $changed = $wpdb->query(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each number of the list.
                $wpdb->prepare(
                    'UPDATE %i SET pending = pending - %d WHERE (pending & %d) <> 0 AND id IN (' .
                        implode(',', array_fill(0, count($chunk), '%d')) .
                        ')',
                    self::table(),
                    $flag,
                    $flag,
                    ...$chunk,
                ),
            );
            $done = $changed !== false && $done;
        }
        return $done;
    }

    /**
     * Gives entries the flag of an alert channel, because its alert was not accepted or because their email was returned as
     * undeliverable. False if the database refused it.
     */
    public static function mark_waiting(array $ids, int $flag): bool
    {
        global $wpdb;
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $marked = $wpdb->query(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- one placeholder for each number of the list.
                $wpdb->prepare(
                    'UPDATE %i SET pending = pending + %d WHERE (pending & %d) = 0 AND erased = 0 AND id IN (' .
                        implode(',', array_fill(0, count($chunk), '%d')) .
                        ')',
                    self::table(),
                    $flag,
                    $flag,
                    ...$chunk,
                ),
            );
            if ($marked === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Drops the open alerts of one or several channels, all of them or none. The entries themselves stay. $targets are the
     * settings of the alerts that Settings::together() has just stored: on a new connection to the database they are gone, and
     * then the alerts stay as well. Returns false if any is left.
     */
    public static function drop_pending(int $flags, array $targets): bool
    {
        global $wpdb;
        $dropped = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET pending = pending - (pending & %d) WHERE (pending & %d) <> 0
                AND EXISTS (SELECT option_id FROM %i WHERE option_name = %s AND option_value = %s)',
                self::table(),
                $flags,
                $flags,
                $wpdb->options,
                Alerts::OPTION,
                serialize($targets),
            ),
        );
        return $dropped !== false &&
            $wpdb->get_var(
                $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE (pending & %d) <> 0', self::table(), $flags),
            ) === '0';
    }
}
