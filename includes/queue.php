<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the queue and the rate counter live in their own tables.

/**
 * The queue for sending in the background, and the send limit.
 */
final class Queue
{
    public const STORAGE_ERROR = 's_edv_mail_queue_error';
    private const BATCH = 20;
    private const SOURCE_LIMIT = 500;
    private const PRIORITY_SOURCES = ['WordPress' => 2, 'woocommerce' => 1, 'easy-digital-downloads' => 1, 'surecart' => 1];
    private const TIME_BUDGET = 25;
    private const MAX_AGE = 3 * DAY_IN_SECONDS;

    /**
     * Length of the time windows. Their order is part of the stored counts and must not change.
     */
    private const WINDOWS = [
        'minute' => MINUTE_IN_SECONDS,
        'hour' => HOUR_IN_SECONDS,
        'day' => DAY_IN_SECONDS,
        'week' => WEEK_IN_SECONDS,
        'month' => 31 * DAY_IN_SECONDS,
    ];

    /**
     * Minutes until the next attempt when the mail server could not be reached or refused only for now. After the last one
     * the email counts as failed.
     */
    private const PAUSES = [1, 5, 15, 30, 60];

    private static int $added = 0;

    /**
     * Whether the email of the queue that is being sent may wait for another attempt, and whether it has to.
     */
    private static bool $repeatable = false;
    private static bool $postponed = false;

    /**
     * The connections that email waits for, the pause until its next attempt in seconds, the time until which it may wait,
     * whether a server that could be reached put it off, whether nobody has taken it, and whether its result is unclear.
     */
    private static string $waits_for = '';
    private static int $pause = 0;
    private static int $latest = 0;
    private static bool $put_off = false;
    private static bool $unsent = false;
    private static bool $unclear = false;

    /**
     * State of the current run: connections that could not be reached, its end and the time kept free for a slow server.
     */
    private static array $unreachable = [];
    private static float $deadline = 0.0;
    private static float $spare = 0.0;

    /**
     * Time window in which the last send was counted, 0 without a send limit.
     */
    private static int $bucket = 0;

    /**
     * Name of the table with the waiting emails on the current website.
     */
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_queue';
    }

    /**
     * Name of the table that counts the emails for the send limit.
     */
    public static function rate_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 's_edv_mail_rate';
    }

    /**
     * The periods a send limit can apply to, with their labels.
     */
    public static function periods(): array
    {
        return [
            'minute' => __('minute', 's-edv-mail'),
            'hour' => __('hour', 's-edv-mail'),
            'day' => __('day', 's-edv-mail'),
            'week' => __('week', 's-edv-mail'),
            'month' => __('month', 's-edv-mail'),
        ];
    }

    /**
     * The states of an email in the queue, with their labels.
     */
    public static function states(): array
    {
        return [
            'queued' => __('Waiting', 's-edv-mail'),
            'sending' => __('In progress', 's-edv-mail'),
            'sent' => __('Processed', 's-edv-mail'),
            'failed' => __('Failed', 's-edv-mail'),
            'uncertain' => __('Result unclear', 's-edv-mail'),
            'expired' => __('Waited too long', 's-edv-mail'),
        ];
    }

    /**
     * Creates both tables or brings them up to date.
     */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $rate = self::rate_table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            queued_at datetime NOT NULL,
            claimed_at datetime DEFAULT NULL,
            state varchar(16) NOT NULL,
            source varchar(100) NOT NULL DEFAULT '',
            priority tinyint(3) unsigned NOT NULL DEFAULT 0,
            attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
            next_try datetime DEFAULT NULL,
            connection varchar(255) NOT NULL DEFAULT '',
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY state_id (state,id),
            KEY state_priority (state,priority,id),
            KEY state_source (state,source),
            KEY order_id (order_id),
            KEY created_at (created_at)
        ) $charset;");
        dbDelta("CREATE TABLE $rate (
            bucket bigint(20) unsigned NOT NULL,
            hits int(10) unsigned NOT NULL,
            PRIMARY KEY  (bucket)
        ) $charset;");
    }

    /**
     * Decides for a new message whether it is sent now (null), queued (true) or refused (false).
     */
    public static function intercept(array $mail, array $message, bool $direct)
    {
        self::$bucket = 0;
        if ($direct) {
            return null;
        }
        // Emails of WordPress with reset links or sign-in data never wait. They do not use up the send limit either,
        // so nobody can hold back the other emails of the website by requesting them.
        if (!empty($message['urgent'])) {
            return null;
        }
        $settings = Settings::get();
        $limit = (int) $settings['rate'];
        $source = substr((string) $message['source'], 0, 100);
        $priority = self::priority($source, !empty($message['visitor']));
        $at_once = apply_filters('s_edv_mail_send_synchronously', false, $mail) === true;
        if ($at_once || !$settings['queue']) {
            // Behind a send limit a new email leaves room for the emails that already wait with the same or a higher priority.
            // While the maintenance task stands still nothing empties the queue, so new emails do not line up there.
            $ahead = !$at_once && $limit > 0 && Lifecycle::running() ? self::waiting_ahead($priority) : 0;
            if (self::reserve($limit, $settings['rate_period'], $ahead)) {
                return null;
            }
        }

        $problem = self::store($mail, $message, $source, $priority);
        if ($problem === '') {
            return true;
        }
        if ($problem === 's_edv_mail_queue_full') {
            return self::refuse_full($source, $mail);
        }
        // An email that cannot be stored, for example because of its size or a damaged table, cannot wait. With room in the
        // send limit it is sent at once and counted, without room it is refused, so the limit of the provider holds.
        if (self::reserve($limit, $settings['rate_period'])) {
            return null;
        }
        return self::refuse($problem, $problem === 's_edv_mail_limit'
            ? __('The email is too large to wait in the queue, and the send limit is used up. It was not sent.', 's-edv-mail')
            : __('The message could not be added to the queue.', 's-edv-mail'), $mail);
    }

    /**
     * Keeps back an email of a website that may be a test copy. While the question is open the email waits in the queue,
     * on a known copy it is refused. It never goes out from here, also when it cannot be stored.
     */
    public static function hold(array $mail, array $message): bool
    {
        if (SiteCopy::state() === 'unknown') {
            $source = substr((string) $message['source'], 0, 100);
            $problem = self::store($mail, $message, $source, self::priority($source, !empty($message['visitor'])));
            if ($problem === '') {
                return true;
            }
            if ($problem === 's_edv_mail_queue_full') {
                return self::refuse_full($source, $mail);
            }
        }
        return self::refuse('s_edv_mail_copy', SiteCopy::text(), $mail);
    }

    /**
     * Adds an email to the queue. Returns an empty string, or the error code of what kept it from being stored.
     */
    private static function store(array $mail, array $message, string $source, int $priority): string
    {
        $snapshot = Payload::capture($mail, $message);
        if (!$snapshot) {
            return 's_edv_mail_limit';
        }
        $payload = Vault::seal($snapshot);
        if ($payload === '') {
            return 's_edv_mail_queue';
        }
        if (self::waiting_from($source, $priority) >= self::source_limit()) {
            return 's_edv_mail_queue_full';
        }
        if (!self::insert($payload, $source, $priority, Shop::order($mail))) {
            update_option(self::STORAGE_ERROR, true, false);
            return 's_edv_mail_queue';
        }
        self::$added++;
        if (get_option(self::STORAGE_ERROR)) {
            delete_option(self::STORAGE_ERROR);
        }
        return '';
    }

    /**
     * Refuses an email because its sender already has too many emails waiting. Always returns false.
     */
    private static function refuse_full(string $source, array $mail): bool
    {
        /* translators: 1: name of the plugin or theme, 2: number of emails. */
        $text = __('The queue already holds %2$d waiting emails from “%1$s”. More emails from there are refused until some are sent.', 's-edv-mail');
        return self::refuse('s_edv_mail_queue_full', sprintf($text, $source !== '' ? $source : 'WordPress', self::source_limit()), $mail);
    }

    /**
     * Reports an email that is not accepted in the same way as a failed one. Always returns false, the result for
     * wp_mail().
     */
    public static function refuse(string $code, string $text, array $mail): bool
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reports the failure through the hook of WordPress core.
        do_action('wp_mail_failed', new \WP_Error($code, $text, $mail));
        return false;
    }

    /**
     * Emails of WordPress itself go first, then those of shop plugins, then all others.
     * Emails that visitors cause with comments or a registration wait with the others.
     */
    private static function priority(string $source, bool $visitor): int
    {
        $priority = (int) apply_filters('s_edv_mail_queue_priority', $visitor ? 0 : (self::PRIORITY_SOURCES[$source] ?? 0), $source, $visitor);
        return max(0, min(9, $priority));
    }

    /**
     * Most emails one plugin or theme may have waiting at the same time, so a flood from one form cannot fill the queue.
     */
    public static function source_limit(): int
    {
        return max(1, (int) apply_filters('s_edv_mail_queue_source_limit', self::SOURCE_LIMIT));
    }

    /**
     * Counted per priority, so a flood of comment emails cannot use up the room of the other emails of WordPress.
     */
    private static function waiting_from(string $source, int $priority): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND source = %s AND priority = %d",
            self::table(), $source, $priority
        ));
    }

    /**
     * Number of waiting emails with this priority or a higher one.
     */
    private static function waiting_ahead(int $priority): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND priority >= %d AND created_at > %s",
            self::table(), $priority, Log::cutoff()
        ));
    }

    /**
     * Adds an encrypted email to the queue. Returns false if the database refuses it.
     */
    private static function insert(string $payload, string $source, int $priority, int $order): bool
    {
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
            // created_at is the date of the original email and decides when the content is deleted,
            // queued_at is the moment the waiting began.
            return $wpdb->insert(self::table(), [
                'created_at' => Log::origin(), 'queued_at' => gmdate('Y-m-d H:i:s'), 'state' => 'queued',
                'source' => $source, 'priority' => $priority, 'order_id' => $order, 'payload' => $payload,
            ], ['%s', '%s', '%s', '%s', '%d', '%d', '%s']) !== false;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    /**
     * Counts one send against the limit of the current time window and remembers the window. $ahead sends of it stay free
     * for others. Returns false if the limit is used up or the count cannot be stored.
     */
    private static function reserve(int $limit, string $period, int $ahead = 0): bool
    {
        self::$bucket = 0;
        if ($limit <= 0) {
            return true;
        }
        global $wpdb;
        $start = match ($period) {
            'minute' => gmdate('Y-m-d H:i:00'),
            'day' => gmdate('Y-m-d 00:00:00'),
            'week' => gmdate('Y-m-d 00:00:00', time() - ((int) gmdate('N') - 1) * DAY_IN_SECONDS),
            'month' => gmdate('Y-m-01 00:00:00'),
            default => gmdate('Y-m-d H:00:00'),
        };
        $bucket = strtotime($start . ' UTC') * 10 + (int) array_search($period, array_keys(self::WINDOWS), true);
        $table = self::rate_table();
        if ($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (bucket, hits) VALUES (%d, 0)', $table, $bucket)) === false) {
            return false;
        }
        $counted = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET hits = hits + 1 WHERE bucket = %d AND hits + %d < %d',
            $table, $bucket, $ahead, $limit
        )) === 1;
        self::$bucket = $counted ? $bucket : 0;
        return $counted;
    }

    /**
     * Time window in which the email that intercept() just let through was counted, 0 if it was not counted.
     */
    public static function bucket(): int
    {
        return self::$bucket;
    }

    /**
     * Gives the place of a failed email back to the send limit, unless the server may have received it.
     */
    public static function settle(Mailer $mailer, string $failure): void
    {
        $unsent = self::untaken(self::attempts($mailer, $failure));
        if ($mailer->s_edv_mail_queued) {
            // For an email of the queue send_batch() knows the time window and gives the place back itself.
            self::$unsent = $unsent;
            self::$unclear = $failure === 'uncertain';
        } elseif ($unsent) {
            self::give_back($mailer->s_edv_mail_bucket);
        }
        $mailer->s_edv_mail_bucket = 0;
    }

    /**
     * Notes that an email of the queue was refused by this plugin before it reached the mailer.
     */
    public static function refused_unsent(): void
    {
        self::$unsent = true;
    }

    /**
     * Takes one send out of a time window. The count never falls below zero.
     */
    private static function give_back(int $bucket): void
    {
        global $wpdb;
        if ($bucket > 0) {
            $wpdb->query($wpdb->prepare('UPDATE %i SET hits = hits - 1 WHERE bucket = %d AND hits > 0', self::rate_table(), $bucket));
        }
    }

    /**
     * What went wrong on each way the email has taken, the last one first.
     */
    private static function attempts(Mailer $mailer, string $failure): array
    {
        $last = ['failure' => $failure] + $mailer->s_edv_mail_problem;
        return $mailer->s_edv_mail_fallback_used ? [$last, $mailer->s_edv_mail_first_problem] : [$last];
    }

    /**
     * True if it is certain for every attempt that no recipient gets the email. The mail function of the web server does not
     * tell whether it took the email.
     */
    private static function untaken(array $attempts): bool
    {
        foreach ($attempts as $problem) {
            if (!empty($problem['uncertain']) || !empty($problem['partial']) || ($problem['mailer'] ?? '') === Settings::WEBSERVER) {
                return false;
            }
        }
        return true;
    }

    /**
     * Called when sending failed. True if the email came from the queue, no server has taken it for anybody and at least one
     * could not be reached or refused it only for now. The email then waits for another attempt instead of being reported as
     * failed. In all other cases it is not repeated, so nobody gets it twice. An email that would wait too long is reported now.
     */
    public static function postpone(Mailer $mailer, string $failure): bool
    {
        // Another plugin may send an email of its own while this one is being reported. That one changes nothing here.
        if (!self::$repeatable || !$mailer->s_edv_mail_queued) {
            return false;
        }
        $attempts = self::attempts($mailer, $failure);
        $away = array_filter($attempts, [self::class, 'unreached']);
        $put_off = array_filter(array_diff_key($attempts, $away), static fn(array $problem): bool => !empty($problem['temporary']));
        if ($away === [] && $put_off === []) {
            return false;
        }
        self::$put_off = $put_off !== [];
        // No way is asked again before the time a mail service has named, so its pause also holds for the other way.
        self::$pause = max([self::$pause, ...array_column($attempts, 'retry_after')]);
        self::$postponed = self::untaken($attempts) && time() + self::$pause < self::$latest
            && (count($mailer->s_edv_mail_recipients()) > 1 || !self::unknown_address($attempts[0]));
        self::$waits_for = implode(',', array_unique(array_filter([$mailer->s_edv_mail_connection, $mailer->s_edv_mail_first_problem['connection'] ?? ''])));
        return self::$postponed;
    }

    /**
     * True if an attempt ended before the server took anything and may work later.
     */
    public static function unreached(array $problem): bool
    {
        return ($problem['failure'] ?? '') === 'connection' && (int) ($problem['code'] ?? 0) < 500
            && ($problem['reason'] ?? '') !== 'private' && empty($problem['uncertain']) && empty($problem['partial']);
    }

    /**
     * True if a server said clearly and for good that the recipient address does not exist. No other server can deliver to it
     * either. A 550 alone is not enough, it can also mean a block or a refused relay. A mail service says it in its own words.
     */
    public static function unknown_address(array $problem): bool
    {
        $code = (int) ($problem['code'] ?? 0);
        $status = (int) ($problem['status'] ?? 0);
        if (($problem['failure'] ?? '') !== 'recipient' || (($code < 500 || $code > 599) && ($status < 400 || $status > 499))) {
            return false;
        }
        $extended = (string) ($problem['extended'] ?? '');
        return $extended !== ''
            ? in_array($extended, ['5.1.1', '5.1.2', '5.1.3', '5.1.10'], true)
            : preg_match('/user unknown|unknown user|no such (?:user|mailbox|recipient)|(?:user|mailbox) not found|does not exist/i', (string) (($problem['detail'] ?? '') ?: ($problem['message'] ?? ''))) === 1;
    }

    /**
     * Remembers for the rest of the run that the server of a connection cannot be reached. The other emails for it are then
     * put off at once. The run gets the lost seconds back, so the emails of all other connections still have their turn.
     */
    public static function mark_unreachable(string $connection, array $problem, float $seconds): void
    {
        self::$unreachable[$connection] = $problem;
        $extra = min($seconds, self::$spare);
        self::$spare -= $extra;
        self::$deadline += $extra;
    }

    /**
     * The problem this run has already had with a connection, empty if there was none.
     */
    public static function unreachable(string $connection): array
    {
        return self::$unreachable[$connection] ?? [];
    }

    /**
     * Lets emails that wait for one of these connections go out with the next run. Called when its access data was changed.
     */
    public static function retry_now(array $connections): void
    {
        global $wpdb;
        foreach (Transfer::rehearsing() ? [] : $connections as $connection) {
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET attempts = 0, next_try = NULL WHERE state = 'queued' AND attempts > 0 AND FIND_IN_SET(%s, connection) > 0",
                self::table(), $connection
            ));
        }
    }

    /**
     * Longest time an email may wait. An email is not sent days late, for example after the maintenance
     * task stood still. Behind a send limit it may wait until the next time window has begun.
     */
    private static function longest_wait(array $settings): int
    {
        return self::MAX_AGE + ((int) $settings['rate'] > 0 ? self::WINDOWS[$settings['rate_period']] ?? HOUR_IN_SECONDS : 0);
    }

    /**
     * Stores settings with another send limit and keeps the end of the waiting time of all waiting emails where it was. So a
     * change neither revives an email that waited too long nor lets the others wait longer.
     */
    public static function keep_deadline(array $before, array $after, callable $store): void
    {
        $shift = self::longest_wait($before) - self::longest_wait($after);
        // The maintenance task may run in between. In this order it never sees an email as expired too early.
        if ($shift > 0) {
            self::shift_wait($shift);
        }
        $store();
        if ($shift < 0) {
            self::shift_wait($shift);
        }
    }

    /**
     * Moves the start of the waiting time of all unfinished emails by this many seconds.
     */
    private static function shift_wait(int $seconds): void
    {
        if (Transfer::rehearsing()) {
            return;
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE %i SET queued_at = DATE_ADD(queued_at, INTERVAL %d SECOND) WHERE state IN ('queued', 'sending')", self::table(), $seconds));
    }

    /**
     * Number of emails that may still be sent now but would be deleted unsent with a retention period of $days. -1 if the
     * database gives no answer.
     */
    public static function lost_with(int $days): int
    {
        global $wpdb;
        if ($days >= Settings::retention()) {
            return 0;
        }
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND created_at <= %s AND created_at > %s AND queued_at > %s",
            self::table(), gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS), Log::cutoff(), self::overdue()
        ));
        return $count === null ? -1 : (int) $count;
    }

    /**
     * Names the number of waiting emails a shorter retention period would delete.
     */
    public static function lost_text(int $lost): string
    {
        /* translators: %s: number of emails. */
        $text = _n('With the shorter storage time %s waiting email is deleted without being sent.', 'With the shorter storage time %s waiting emails are deleted without being sent.', $lost, 's-edv-mail');
        return sprintf($text, number_format_i18n($lost));
    }

    /**
     * Warning that waiting emails can reach their deletion date before the send limit lets them out, or an empty string.
     */
    public static function retention_warning(): string
    {
        $settings = Settings::get();
        $days = Settings::retention();
        $longest = self::longest_wait($settings);
        if ((int) $settings['rate'] <= 0 || $longest <= $days * DAY_IN_SECONDS) {
            return '';
        }
        return sprintf(
            /* translators: 1: number of days an email can wait, 2: number of days until deletion. */
            __('With this send limit an email can wait up to %1$d days, but it is deleted after %2$d days. An email that has not been sent by then is dropped and reported in the email log. Choose a longer storage time or a shorter period for the send limit.', 's-edv-mail'),
            (int) ceil($longest / DAY_IN_SECONDS), $days
        );
    }

    /**
     * Ends the waiting of emails that waited too long or whose content has reached its deletion date,
     * reports them in the log and removes rows past the retention period.
     */
    public static function purge(): void
    {
        global $wpdb;
        $table = self::table();
        self::close_interrupted();
        // An email past the retention period gets no entry of its own any more. The log then only names the number.
        $expired = self::close('queued', 'expired', self::overdue(), Log::cutoff(), 'queue_expired');
        if ($expired > 0) {
            /* translators: %d: number of emails. */
            $subject = _n('Queue: %d email waited too long and was not sent', 'Queue: %d emails waited too long and were not sent', $expired, 's-edv-mail');
            Log::record(['subject' => sprintf($subject, $expired)], 'queue_expired');
        }
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE created_at <= %s AND state <> 'sending'", $table, Log::cutoff()));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE bucket < %d', self::rate_table(), (time() - 32 * DAY_IN_SECONDS) * 10));
    }

    /**
     * Ends the waiting of all emails without sending them, because this website is a test copy.
     */
    public static function drop(): void
    {
        // The start of the waiting time can lie in the future after a change of the send limit.
        self::close('queued', 'expired', '9999-12-31 23:59:59', Log::cutoff(), 'copy');
    }

    /**
     * Reports emails whose sending was interrupted. They may have arrived, so they are not sent again.
     */
    private static function close_interrupted(): void
    {
        if (self::close('sending', 'uncertain', gmdate('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS), '1970-01-01 00:00:00', 'queue_uncertain') > 0) {
            Log::record(['subject' => __('Queue: result unclear after an interruption', 's-edv-mail')], 'queue_uncertain');
        }
    }

    /**
     * Time in UTC. An email that has been in the queue since then or longer has waited too long.
     */
    private static function overdue(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::longest_wait(Settings::get()));
    }

    /**
     * Ends emails that waited since $since or were created before $created and reports each one in the log with its
     * recipients and subject, but without its text. Returns how many could not be reported one by one.
     */
    private static function close(string $state, string $end, string $since, string $created, string $failure): int
    {
        global $wpdb;
        $unreported = 0;
        $last = 0;
        do {
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                'SELECT id, created_at, source FROM %i WHERE state = %s AND (%i <= %s OR created_at <= %s) AND id > %d ORDER BY id LIMIT %d',
                self::table(), $state, $state === 'sending' ? 'claimed_at' : 'queued_at', $since, $created, $last, self::BATCH
            ), ARRAY_A);
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                // Read one at a time, because an email with attachments can take several megabytes.
                $payload = (string) $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id = %d', self::table(), $last));
                // Two runs at the same time must not report an email twice.
                if ($wpdb->update(self::table(), ['state' => $end, 'payload' => '', 'order_id' => 0], ['id' => $last, 'state' => $state]) !== 1) {
                    continue;
                }
                $mail = Vault::open($payload);
                $reported = $mail !== null && Log::with_origin($row['created_at'], static function () use ($mail, $row, $failure): bool {
                    $mail = Payload::decode($mail);
                    Log::record([
                        'to' => $mail['to'] ?? [], 'subject' => $mail['subject'] ?? '', 'headers' => $mail['headers'] ?? [],
                        'attachments' => array_column(array_merge($mail['attachments'] ?? [], $mail['embeds'] ?? []), 'name'),
                    ], $failure, null, ['sensitive' => true, 'source' => $row['source'], 'former' => $mail['former'] ?? [], 'raised' => $mail['raised'] ?? []]);
                    return true;
                });
                $unreported += $reported ? 0 : 1;
            }
        } while (count($rows) === self::BATCH);
        return $unreported;
    }

    /**
     * Processes waiting messages. Called by the maintenance task once per minute.
     */
    public static function run(): void
    {
        self::close_interrupted();
        if (!Transport::active() || SiteCopy::held()) {
            return;
        }
        self::$unreachable = [];
        self::$deadline = microtime(true) + self::TIME_BUDGET;
        self::$spare = (float) MINUTE_IN_SECONDS;
        // With a send limit the run goes on until the limit or the time is used up, otherwise it sends one batch per minute.
        // Each batch is picked anew, so an email of WordPress that arrives meanwhile still goes first.
        do {
            $more = self::send_batch(self::next_batch()) && (int) Settings::get()['rate'] > 0;
        } while ($more);
        self::$unreachable = [];
    }

    /**
     * Sends the given waiting emails. Returns false when nothing was left to send, when the time or the send limit is used up
     * or when a server refused an email. So a wrong password does not run through the whole queue at once.
     */
    private static function send_batch(array $ids): bool
    {
        global $wpdb;
        $table = self::table();
        $settings = Settings::get();
        $worked = false;
        $refused = false;
        foreach ($ids as $id) {
            if (microtime(true) >= self::$deadline) {
                return false;
            }
            $now = gmdate('Y-m-d H:i:s');
            // Another run may have tried the email since this batch was picked. Its new pause counts here as well.
            if ($wpdb->query($wpdb->prepare(
                "UPDATE %i SET state = 'sending', claimed_at = %s WHERE id = %d AND state = 'queued' AND (next_try IS NULL OR next_try <= %s)",
                $table, $now, $id, $now
            )) !== 1) {
                continue;
            }
            // The limit is counted for the message this run really holds. Without room the message goes back and waits.
            if (!self::reserve((int) $settings['rate'], $settings['rate_period'])) {
                $wpdb->update($table, ['state' => 'queued', 'claimed_at' => null], ['id' => $id, 'state' => 'sending']);
                return false;
            }
            $bucket = self::$bucket;
            $worked = true;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT payload, created_at, queued_at, attempts FROM %i WHERE id = %d AND state = 'sending'",
                $table, $id
            ), ARRAY_A);
            $payload = $row ? Vault::open($row['payload']) : null;
            if ($payload) {
                $attempts = (int) $row['attempts'];
                self::$repeatable = isset(self::PAUSES[$attempts]);
                self::$pause = (self::PAUSES[$attempts] ?? 0) * MINUTE_IN_SECONDS;
                self::$latest = min(strtotime($row['queued_at'] . ' UTC') + self::longest_wait($settings), strtotime($row['created_at'] . ' UTC') + Settings::retention() * DAY_IN_SECONDS);
                self::$postponed = false;
                self::$unsent = false;
                self::$unclear = false;
                self::$put_off = false;
                try {
                    $sent = Log::with_origin($row['created_at'], static fn(): bool => Payload::send($payload, true));
                } finally {
                    self::$repeatable = false;
                }
                if (!$sent && (self::$postponed || self::$unsent)) {
                    self::give_back($bucket);
                }
                if (!$sent && self::$postponed) {
                    $wpdb->update($table, [
                        'state' => 'queued', 'attempts' => $attempts + 1,
                        'next_try' => gmdate('Y-m-d H:i:s', time() + self::$pause),
                        'connection' => self::$waits_for,
                    ], ['id' => $id, 'state' => 'sending']);
                    $refused = $refused || self::$put_off;
                    continue;
                }
                $refused = $refused || (!$sent && self::$unsent);
                $state = $sent ? 'sent' : (self::$unclear ? 'uncertain' : 'failed');
            } else {
                $state = 'failed';
                self::give_back($bucket);
                Log::record(['subject' => __('Queue: message could not be read', 's-edv-mail')], 'queue_error');
            }
            $wpdb->update($table, ['state' => $state, 'payload' => '', 'order_id' => 0], ['id' => $id, 'state' => 'sending']);
        }
        return $worked && !$refused;
    }

    /**
     * Picks the next emails: higher priority first, within one priority the senders take turns,
     * so the emails of one busy form do not hold back the others behind a send limit.
     */
    private static function next_batch(): array
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        // Every sender that waits is seen, however many emails another sender has waiting before it.
        $groups = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT priority, source FROM %i WHERE state = 'queued' AND created_at > %s AND queued_at > %s AND (next_try IS NULL OR next_try <= %s)
                GROUP BY priority, source ORDER BY priority DESC, MIN(id)",
            self::table(), Log::cutoff(), self::overdue(), $now
        ), ARRAY_A);
        $turns = [];
        foreach ($groups as $group) {
            $turns[(int) $group['priority']][(string) $group['source']] = [];
        }
        $ids = [];
        foreach ($turns as $priority => $sources) {
            if (count($ids) >= self::BATCH) {
                break;
            }
            $sources = self::by_turn($sources, $priority);
            foreach (array_keys($sources) as $source) {
                $sources[$source] = array_map('intval', $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM %i WHERE state = 'queued' AND priority = %d AND source = %s AND created_at > %s AND queued_at > %s
                        AND (next_try IS NULL OR next_try <= %s) ORDER BY id LIMIT %d",
                    self::table(), $priority, (string) $source, Log::cutoff(), self::overdue(), $now, self::BATCH
                )));
            }
            $sources = array_filter($sources);
            while ($sources !== [] && count($ids) < self::BATCH) {
                foreach (array_keys($sources) as $source) {
                    $ids[] = array_shift($sources[$source]);
                }
                $sources = array_filter($sources);
            }
        }
        return array_slice($ids, 0, self::BATCH);
    }

    /**
     * Puts the sender first that was served longest ago. Without this, a send limit that is smaller than
     * the number of senders would always serve the same ones.
     */
    private static function by_turn(array $sources, int $priority): array
    {
        if (count($sources) < 2) {
            return $sources;
        }
        global $wpdb;
        $served = array_column((array) $wpdb->get_results($wpdb->prepare(
            'SELECT source, MAX(claimed_at) AS served FROM %i WHERE priority = %d AND created_at > %s AND claimed_at IS NOT NULL GROUP BY source',
            self::table(), $priority, self::overdue()
        ), ARRAY_A), 'served', 'source');
        uksort($sources, static fn($a, $b): int => strcmp((string) ($served[$a] ?? ''), (string) ($served[$b] ?? '')));
        return $sources;
    }

    /**
     * Number of emails this request has added to the queue.
     */
    public static function added(): int
    {
        return self::$added;
    }

    /**
     * Number of all emails within the retention period that wait in the queue.
     */
    public static function waiting(): int
    {
        return self::waiting_ahead(0);
    }

    /**
     * Number of emails within the retention period that wait for another attempt.
     */
    public static function postponed(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND attempts > 0 AND created_at > %s",
            self::table(), Log::cutoff()
        ));
    }

    /**
     * Emails about an order that are not sent yet, with id, time, state, masked subject and recipients. The two texts
     * are empty where the content cannot be read.
     */
    public static function of_order(int $order): array
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, state FROM %i WHERE order_id = %d AND state IN ('queued', 'sending') AND created_at > %s ORDER BY id DESC",
            self::table(), $order, Log::cutoff()
        ), ARRAY_A);
        foreach ($rows as $index => $row) {
            // Read one at a time, because an email with attachments can take several megabytes.
            $mail = Vault::open((string) $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id = %d', self::table(), $row['id'])));
            $mail = $mail === null ? [] : Payload::decode($mail);
            $rows[$index] += ['subject' => Settings::mask((string) ($mail['subject'] ?? '')), 'recipients' => implode(', ', array_diff(Log::addresses($mail['to'] ?? []), Log::addresses($mail['raised'] ?? [])))];
        }
        return $rows;
    }

    /**
     * Number of emails by state within the retention period.
     */
    public static function counts(): array
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT state, COUNT(*) AS total FROM %i WHERE created_at > %s GROUP BY state',
            self::table(), Log::cutoff()
        ), ARRAY_A);
        return array_map('intval', array_column($rows, 'total', 'state'));
    }
}
