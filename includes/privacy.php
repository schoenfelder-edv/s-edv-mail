<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- personal data requests read and clear the plugin's own tables.

/**
 * Connects the email log to the personal data export and erasure tools of WordPress.
 */
final class Privacy
{
    private const PAGE_SIZE = 8;
    private const GROUP = 's-edv-mail';
    private const CURSOR = 's_edv_mail_privacy_';

    /**
     * Adds the plugin to the tools of WordPress for exporting and erasing personal data and to the privacy policy
     * guide.
     */
    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', static function (array $exporters): array {
            $exporters[self::GROUP] = [
                'exporter_friendly_name' => 'Mail by Schönfelder EDV',
                'callback' => [self::class, 'export'],
            ];
            return $exporters;
        });
        add_filter('wp_privacy_personal_data_erasers', static function (array $erasers): array {
            $erasers[self::GROUP] = [
                'eraser_friendly_name' => 'Mail by Schönfelder EDV',
                'callback' => [self::class, 'erase'],
            ];
            return $erasers;
        });
        add_action('admin_init', static function (): void {
            $subject = Settings::get()['hide_subject']
                ? __('The log does not show the subject of new emails. Only the encrypted copy of an email contains it.', 's-edv-mail')
                : __('The log also contains the subject.', 's-edv-mail');
            // WordPress leaves paragraphs with this class out when the text is copied into the privacy policy.
            $note = '<p class="privacy-policy-tutorial">';
            wp_add_privacy_policy_content(
                'Mail by Schönfelder EDV',
                '<p>' .
                    esc_html(
                        sprintf(
                            /* translators: %d: number of days. */
                            __('This website keeps a log of the emails it sends for up to %d days to find and fix delivery problems. The log contains the sender, recipient, Cc, Bcc and reply addresses, times, delivery status, the plugin or theme that sends the email, number of attachments and, for shop emails, the order number. Depending on the settings it also contains an encrypted copy of the message text and the attachments. Emails that wait in the queue are stored encrypted until they are sent.', 's-edv-mail'),
                            Settings::retention(),
                        ) .
                            ' ' .
                            $subject,
                    ) .
                    '</p>' .
                    $note .
                    esc_html__('Name the purpose, legal basis, service providers and storage time in your privacy policy. Measuring opens and clicks is off by default and needs a separate, revocable consent.', 's-edv-mail') .
                    '</p>' .
                    $note .
                    esc_html__('The tools of WordPress for exporting and erasing personal data find a person by the sender, recipient and reply addresses in this log. Addresses inside the subject or the stored message content are not searched. A request for the sender address of the website covers every logged email. An erasure clears the log details of every email to this person for all of its recipients. An email that still waits in the queue is then not sent to anyone.', 's-edv-mail') .
                    '</p><p>' .
                    esc_html__('An address that a mail service reports as not existing is stored with the reason and date until somebody releases it or the address is erased. After that emails can be sent to it again. This block is not an unsubscription.', 's-edv-mail') .
                    ' ' .
                    esc_html__('After a release, the time and an identifier that does not show the address stay until the storage time is over.', 's-edv-mail') .
                    '</p>' .
                    $note .
                    esc_html__('An alert by email names the recipients and subjects of the failed emails. If a copy of every email is turned on, the mailbox for the copies receives the full content of the emails. Both leave the website, so an erasure on this website does not reach them. Delete them in these mailboxes as well.', 's-edv-mail') .
                    ' ' .
                    esc_html__('An erasure for the copy address or the reply address of the settings clears every logged email that carries it.', 's-edv-mail') .
                    '</p>',
            );
        });
    }

    /**
     * Reads the next rows of both tables for one page of a request. The database only picks the log entries that
     * name the address somewhere, also those that wait for their deletion. Each page continues after the last row of the
     * page before, so rows that are deleted in between do not make the walk skip others. That position is kept for an hour.
     * Without it an export counts the pages and an erasure starts again. Returns the log rows and the queue rows, or an
     * error if the database could not be read, because an empty answer would mean that nothing is stored.
     */
    private static function read(string $kind, string $address, int $page): array|\WP_Error
    {
        global $wpdb;
        $page = max(1, $page);
        $key =
            self::CURSOR .
            substr(hash('sha256', $kind . '|' . strtolower($address) . '|' . get_current_user_id()), 0, 32);
        $cursor = get_transient($key);
        $start = null;
        if ($page === 1) {
            $start = ['log' => 0, 'queue' => 0];
        } elseif (is_array($cursor) && (int) ($cursor['page'] ?? 0) === $page - 1) {
            $start = $cursor['next'];
        } elseif (is_array($cursor) && (int) ($cursor['page'] ?? 0) === $page) {
            $start = $cursor['start'];
        }
        // Erased rows are no longer found, so without the remembered position an erasure begins at the front again.
        if ($start === null && $kind === 'erase') {
            $start = ['log' => 0, 'queue' => 0];
        }
        // Details are stored as JSON, which writes letters beyond ASCII in another form. Some collations tell capital letters apart.
        $like =
            preg_match('/^[\x20-\x7e]+$/D', $address) === 1 ? '%' . $wpdb->esc_like(strtolower($address)) . '%' : '%';
        $rows = [];
        foreach (
            ['log' => [Log::table(), 'details'], 'queue' => [Queue::table(), 'payload']] as $name => [$table, $column]
        ) {
            $pattern = $name === 'log' ? $like : '_%';
            $rows[$name] =
                $start !== null
                    ? (array) $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT * FROM %i WHERE id > %d AND LOWER(%i) LIKE %s ORDER BY id LIMIT %d',
                            $table,
                            (int) $start[$name],
                            $column,
                            $pattern,
                            self::PAGE_SIZE,
                        ),
                        ARRAY_A,
                    )
                    : (array) $wpdb->get_results(
                        $wpdb->prepare(
                            'SELECT * FROM %i WHERE LOWER(%i) LIKE %s ORDER BY id LIMIT %d OFFSET %d',
                            $table,
                            $column,
                            $pattern,
                            self::PAGE_SIZE,
                            ($page - 1) * self::PAGE_SIZE,
                        ),
                        ARRAY_A,
                    );
            if ($wpdb->last_error !== '') {
                return self::unreadable();
            }
        }
        if ($start !== null) {
            $next = $start;
            foreach ($rows as $name => $list) {
                $next[$name] = $list ? (int) end($list)['id'] : (int) $start[$name];
            }
            set_transient($key, ['page' => $page, 'start' => $start, 'next' => $next], HOUR_IN_SECONDS);
        }
        return [$rows['log'], $rows['queue']];
    }

    /**
     * The error for a request that the database did not answer. Without it an export would look complete.
     */
    private static function unreadable(): \WP_Error
    {
        return new \WP_Error(
            self::GROUP,
            __('The stored emails could not be read. Check the database, then try again.', 's-edv-mail'),
        );
    }

    /**
     * Decrypts the email in a queue row, or returns null if it cannot be read.
     */
    private static function waiting(array $row): ?array
    {
        $payload = Vault::open((string) $row['payload']);
        return $payload === null ? null : Payload::decode($payload);
    }

    /**
     * True if the address is the sender or a recipient of the email. Upper and lower case do not matter.
     */
    private static function matches(?array $data, string $address): bool
    {
        if ($data === null) {
            return false;
        }
        // The queue keeps a domain with umlauts as it was written, the log has its technical form.
        $data = map_deep(
            array_intersect_key(
                $data,
                array_flip(['from', 'to', 'cc', 'bcc', 'reply_to', 'former', 'blocked', 'headers']),
            ),
            [Blocked::class, 'ascii'],
        );
        $found = array_merge(
            Log::addresses($data['from'] ?? []),
            Log::addresses($data['to'] ?? []),
            Log::addresses($data['cc'] ?? []),
            Log::addresses($data['bcc'] ?? []),
            Log::addresses($data['reply_to'] ?? []),
            Log::addresses($data['former'] ?? []),
            Log::addresses($data['blocked'] ?? []),
            Log::header_addresses($data, 'Cc'),
            Log::header_addresses($data, 'Bcc'),
            Log::header_addresses($data, 'Reply-To'),
            Log::header_addresses($data, 'From'),
        );
        return in_array(strtolower((string) Blocked::ascii($address)), array_map('strtolower', $found), true);
    }

    /**
     * Exports what is stored about an address: log entries with open and click signals and delivery feedback, waiting
     * emails and its entry among the blocked addresses. Message texts and attachments stay out because they can contain
     * data of other people. Returns an error if the database could not be read.
     */
    public static function export(string $address, int $page = 1): array|\WP_Error
    {
        global $wpdb;
        $items = [];
        $rows = self::read('export', $address, $page);
        if (is_wp_error($rows)) {
            return $rows;
        }
        [$log, $queue] = $rows;
        foreach ($log as $row) {
            if (!self::matches(Log::details($row), $address)) {
                continue;
            }
            $fields = [
                ['name' => __('Email address', 's-edv-mail'), 'value' => $address],
                ['name' => __('Time (UTC)', 's-edv-mail'), 'value' => $row['created_at']],
                ['name' => __('Subject', 's-edv-mail'), 'value' => $row['subject']],
                ['name' => __('Status', 's-edv-mail'), 'value' => Log::status_label($row['failure'])],
            ];
            $measure = Settings::read(
                static fn() => $wpdb->get_row(
                    $wpdb->prepare(
                        'SELECT opened, clicked FROM %i WHERE id = %d AND LOWER(recipient) = %s',
                        Tracking::table(),
                        $row['id'],
                        strtolower((string) Blocked::ascii($address)),
                    ),
                    ARRAY_A,
                ),
            );
            $state = $measure === false ? '' : Delivery::state((int) $row['id']);
            if ($wpdb->last_error !== '') {
                return self::unreadable();
            }
            if ($measure) {
                $fields[] = [
                    'name' => __('Open signal', 's-edv-mail'),
                    'value' => $measure['opened'] ? __('Recorded', 's-edv-mail') : __('Not recorded', 's-edv-mail'),
                ];
                $fields[] = [
                    'name' => __('Click signal', 's-edv-mail'),
                    'value' => $measure['clicked'] ? __('Recorded', 's-edv-mail') : __('Not recorded', 's-edv-mail'),
                ];
            }
            if ($state !== '') {
                $fields[] = ['name' => __('Delivery feedback', 's-edv-mail'), 'value' => Delivery::state_label($state)];
            }
            $items[] = self::item('log', (int) $row['id'], $fields);
        }
        foreach ($queue as $row) {
            if (self::matches(self::waiting($row), $address)) {
                $items[] = self::item('queue', (int) $row['id'], [
                    ['name' => __('Email address', 's-edv-mail'), 'value' => $address],
                    ['name' => __('Time (UTC)', 's-edv-mail'), 'value' => $row['created_at']],
                    ['name' => __('Status', 's-edv-mail'), 'value' => Queue::states()[$row['state']] ?? $row['state']],
                ]);
            }
        }
        $blocked = $page === 1 ? Blocked::find($address) : null;
        if ($page === 1 && $wpdb->last_error !== '') {
            return self::unreadable();
        }
        if ($blocked !== null) {
            $items[] = self::item('blocked', (int) $blocked['id'], [
                ['name' => __('Blocked address', 's-edv-mail'), 'value' => $address],
                ['name' => __('Time (UTC)', 's-edv-mail'), 'value' => $blocked['created_at']],
                ['name' => __('Reason', 's-edv-mail'), 'value' => $blocked['reason']],
            ]);
        }
        return ['data' => $items, 'done' => count($log) < self::PAGE_SIZE && count($queue) < self::PAGE_SIZE];
    }

    /**
     * Puts one entry into the form the export of WordPress expects.
     */
    private static function item(string $type, int $id, array $fields): array
    {
        return [
            'group_id' => self::GROUP,
            'group_label' => 'Mail by Schönfelder EDV',
            'item_id' => self::GROUP . '-' . $type . '-' . $id,
            'data' => $fields,
        ];
    }

    /**
     * Clears the log entries, waiting emails and the block of a person, one page for each call. What could not be cleared is
     * reported as retained. Returns an error if the database could not be read.
     */
    public static function erase(string $address, int $page = 1): array|\WP_Error
    {
        global $wpdb;
        $removed = false;
        $retained = false;
        $messages = [];
        $rows = self::read('erase', $address, $page);
        if (is_wp_error($rows)) {
            return $rows;
        }
        [$log, $queue] = $rows;
        foreach ($log as $row) {
            if (!self::matches(Log::details($row), $address)) {
                continue;
            }
            $id = (int) $row['id'];
            // The entry goes last. It is the only way to these data, so without it nobody could erase them in a second try.
            $tracking = $wpdb->delete(Tracking::table(), ['id' => $id], ['%d']);
            $delivery = $wpdb->delete(Delivery::table(), ['id' => $id], ['%d']);
            $removed = $removed || $tracking > 0 || $delivery > 0;
            if ($tracking === false || $delivery === false) {
                $retained = true;
                continue;
            }
            $updated = $wpdb->update(
                Log::table(),
                [
                    'details' => Log::REDACTED,
                    'subject' => '',
                    'recipients' => '',
                    'reply_to' => '',
                    'pending' => 0,
                    'erased' => 1,
                    'order_id' => 0,
                ],
                ['id' => $id],
            );
            $removed = $removed || $updated > 0;
            $retained = $retained || $updated === false;
        }
        foreach ($queue as $row) {
            $payload = self::waiting($row);
            if ($payload === null) {
                $retained = true;
            }
            if (!self::matches($payload, $address)) {
                continue;
            }
            // A message that a worker has already claimed may be on its way and is left alone.
            $count = $wpdb->update(
                Queue::table(),
                ['state' => 'erased', 'payload' => '', 'order_id' => 0],
                ['id' => (int) $row['id'], 'state' => 'queued'],
            );
            $removed = $removed || $count === 1;
            $retained = $retained || $count !== 1;
        }
        if ($page === 1) {
            $released = Blocked::erase($address);
            $forgotten = Blocked::forget($address);
            // An earlier version could leave measuring data behind whose entry no longer names the address.
            $measured = Tracking::erase($address);
            $removed = $removed || $released > 0 || $forgotten > 0 || $measured > 0;
            $retained = $retained || $released === false || $forgotten === false || $measured === false;
            if ($released > 0) {
                $messages[] = __('The technical block of this address was removed as well. Emails can be sent to it again. Unsubscriptions and advertising blocks in other plugins are not changed.', 's-edv-mail');
            }
        }
        if ($retained) {
            $messages[] = __('Some queue or log entries could not be removed. Possible reasons: an email is being sent right now, the encryption key has changed, or the database reports an error. Check this, then run the erasure again.', 's-edv-mail');
        }
        return [
            'items_removed' => $removed,
            'items_retained' => $retained,
            'messages' => $messages,
            'done' => count($log) < self::PAGE_SIZE && count($queue) < self::PAGE_SIZE,
        ];
    }
}
