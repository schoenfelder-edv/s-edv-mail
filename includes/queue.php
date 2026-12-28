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
    private const PRIORITY_SOURCES = [
        'WordPress' => 2,
        'woocommerce' => 1,
        'easy-digital-downloads' => 1,
        'surecart' => 1,
    ];
    private const TIME_BUDGET = 25;
    private const MAX_AGE = 3 * DAY_IN_SECONDS;
    private const LONGEST_WAIT = 's_edv_mail_longest_wait';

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
     * State of the current run: connections that could not be reached or refused the sign-in, its end and the time kept free
     * for a slow server.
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
     * Creates both tables or brings them up to date. Without $change it only names what is missing. Returns the list of dbDelta().
     */
    public static function install(bool $change = true): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $rate = self::rate_table();
        $charset = $wpdb->get_charset_collate();
        $waiting = dbDelta(
            "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            queued_at datetime NOT NULL,
            expires_at datetime DEFAULT NULL,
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
        ) $charset;",
            $change,
        );
        $counts = dbDelta(
            "CREATE TABLE $rate (
            bucket bigint(20) unsigned NOT NULL,
            hits int(10) unsigned NOT NULL,
            PRIMARY KEY  (bucket)
        ) $charset;",
            $change,
        );
        return $waiting + $counts;
    }

    /**
     * Fixes the end of the waiting for emails that version 1.0 has added to the queue. It depends on the send limit, so this
     * comes before every change of the settings. While the column for it is missing, the longest wait of the settings before
     * the first change is kept for later. False if the database refused what is needed, so the settings must not change yet.
     */
    public static function complete_ends(): bool
    {
        global $wpdb;
        $kept = Settings::read(static fn(): int => (int) get_option(self::LONGEST_WAIT));
        if ($kept === false) {
            return false;
        }
        $longest = $kept ?: self::longest_wait(Settings::get());
        // An email that is being sent can come back to the queue.
        $done = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET expires_at = DATE_ADD(queued_at, INTERVAL %d SECOND) WHERE state IN ('queued', 'sending') AND expires_at IS NULL",
                self::table(),
                $longest,
            ),
        );
        if ($done !== false) {
            if ($kept > 0) {
                delete_option(self::LONGEST_WAIT);
            }
            return true;
        }
        if (!Log::exists(self::table())) {
            return $wpdb->last_error === '';
        }
        $column = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', self::table(), 'expires_at'));
        if ($column !== null || $wpdb->last_error !== '') {
            return false;
        }
        // Where the update of the table has failed the settings can still be changed, above all to turn sending off.
        return $kept > 0 || update_option(self::LONGEST_WAIT, $longest, false);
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
        // Emails of WordPress with reset links or sign-in details never wait. They do not use up the send limit either,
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
            // While the background task stands still nothing empties the queue, so new emails do not line up there.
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
        return self::refuse(
            $problem,
            $problem === 's_edv_mail_limit'
                ? __('The email is too large to wait in the queue, and the send limit is used up. It was not sent.', 's-edv-mail')
                : __('The email could not be added to the queue.', 's-edv-mail'),
            $mail,
        );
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
        $waiting = self::waiting_from($source, $priority);
        if ($waiting === null) {
            update_option(self::STORAGE_ERROR, true, false);
            return 's_edv_mail_queue';
        }
        if ($waiting >= self::source_limit()) {
            return 's_edv_mail_queue_full';
        }
        if (!self::insert($payload, $source, $priority, Shop::order($mail))) {
            update_option(self::STORAGE_ERROR, true, false);
            return 's_edv_mail_queue';
        }
        Log::note_queued();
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
        return self::refuse(
            's_edv_mail_queue_full',
            sprintf($text, $source !== '' ? $source : 'WordPress', self::source_limit()),
            $mail,
        );
    }

    /**
     * Reports an email that is not accepted in the same way as a failed one, so recipients, headers and files are lists as in
     * WordPress. Always returns false, the result for wp_mail().
     */
    public static function refuse(string $code, string $text, array $mail): bool
    {
        $lists = [
            'to' => is_array($mail['to'] ?? '') ? $mail['to'] : explode(',', (string) ($mail['to'] ?? '')),
            'headers' => array_filter(Payload::header_lines($mail['headers'] ?? [])),
            'attachments' => Payload::paths($mail['attachments'] ?? []),
            'embeds' => Payload::paths($mail['embeds'] ?? []),
        ];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reports the failure through the hook of WordPress core.
        do_action('wp_mail_failed', new \WP_Error($code, $text, $lists + $mail));
        return false;
    }

    /**
     * Emails of WordPress itself go first, then those of shop plugins, then all others.
     * Emails that visitors cause with comments or a registration wait with the others.
     */
    private static function priority(string $source, bool $visitor): int
    {
        $priority = (int) apply_filters(
            's_edv_mail_queue_priority',
            $visitor ? 0 : self::PRIORITY_SOURCES[$source] ?? 0,
            $source,
            $visitor,
        );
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
     * Counted per priority, so a flood of comment emails cannot use up the room of the other emails of WordPress. Null if the
     * database gives no answer.
     */
    private static function waiting_from(string $source, int $priority): ?int
    {
        global $wpdb;
        $number = Settings::read(
            static fn() => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND source = %s AND priority = %d",
                    self::table(),
                    $source,
                    $priority,
                ),
            ),
        );
        return $number === false ? null : (int) $number;
    }

    /**
     * Number of waiting emails with this priority or a higher one. If the database gives no answer it is 0, and the error is
     * still in $wpdb->last_error.
     */
    private static function waiting_ahead(int $priority): int
    {
        global $wpdb;
        return (int) Settings::read(
            static fn() => $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND priority >= %d AND created_at > %s",
                    self::table(),
                    $priority,
                    Log::cutoff(),
                ),
            ),
        );
    }

    /**
     * Adds an encrypted email to the queue. Returns false if the database refuses it.
     */
    private static function insert(string $payload, string $source, int $priority, int $order): bool
    {
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
            // created_at is the date of the original email and decides when the content is deleted, queued_at is the moment
            // the waiting began. The end of the waiting is fixed here, so no later change of the send limit moves it.
            return $wpdb->insert(
                self::table(),
                [
                    'created_at' => Log::origin(),
                    'queued_at' => gmdate('Y-m-d H:i:s'),
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + self::longest_wait(Settings::get())),
                    'state' => 'queued',
                    'source' => $source,
                    'priority' => $priority,
                    'order_id' => $order,
                    'payload' => $payload,
                ],
                ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'],
            ) !== false;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    /**
     * Number of the current time window of a send limit: its start in seconds since 1970, followed by one digit for the period.
     */
    private static function window(string $period): int
    {
        $start = match ($period) {
            'minute' => gmdate('Y-m-d H:i:00'),
            'day' => gmdate('Y-m-d 00:00:00'),
            'week' => gmdate('Y-m-d 00:00:00', time() - ((int) gmdate('N') - 1) * DAY_IN_SECONDS),
            'month' => gmdate('Y-m-01 00:00:00'),
            default => gmdate('Y-m-d H:00:00'),
        };
        return strtotime($start . ' UTC') * 10 + (int) array_search($period, array_keys(self::WINDOWS), true);
    }

    /**
     * How far the send limit is used and when the waiting emails are sent if no new ones arrive: used, limit, next (start of
     * the next time window), done (time of the last waiting email) and late (whether one of them waits too long until its turn
     * or reaches its deletion date). Empty without a send limit.
     */
    public static function forecast(): array
    {
        global $wpdb;
        $settings = Settings::get();
        $limit = (int) $settings['rate'];
        if ($limit <= 0) {
            return [];
        }
        $bucket = self::window($settings['rate_period']);
        $used = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT hits FROM %i WHERE bucket = %d', self::rate_table(), $bucket),
        );
        $length = self::WINDOWS[$settings['rate_period']] ?? HOUR_IN_SECONDS;
        $start = intdiv($bucket, 10);
        $next =
            $settings['rate_period'] === 'month'
                ? (int) strtotime(gmdate('Y-m-01', $start + $length) . ' UTC')
                : $start + $length;
        $waiting = [];
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT expires_at, created_at, next_try, priority, source FROM %i WHERE state = 'queued' ORDER BY priority DESC, id",
                self::table(),
            ),
            ARRAY_A,
        );
        foreach ($rows as $row) {
            $waiting[(int) $row['priority']][$row['source']][] = [
                'try' => $row['next_try'] ? strtotime($row['next_try'] . ' UTC') : 0,
                'latest' => self::latest((string) $row['expires_at'], $row['created_at']),
            ];
        }
        $order = [];
        foreach ($waiting as $priority => $sources) {
            $order = [...$order, ...self::alternate(self::by_turn($sources, $priority))];
        }
        [$done, $late] = self::play($order, max(0, $limit - $used), $limit, $next, $length);
        return [
            'used' => $used,
            'limit' => $limit,
            'next' => $next,
            'done' => $done,
            'late' => $late,
        ];
    }

    /**
     * Plays through how the emails, given in the order of their turns, go out from now on: $free of them in this time window
     * and $limit in each one from $next on. Returns the time of the last one and whether one of them is not sent in time.
     */
    private static function play(array $order, int $free, int $limit, int $next, int $length): array
    {
        $time = time();
        $done = $time;
        $late = false;
        // Emails that are put off join the others at their next try, so they are sorted by it.
        $later = $order;
        uasort($later, static fn(array $one, array $other): int => $one['try'] <=> $other['try']);
        $due = new \SplMinHeap();
        while ($later !== [] || !$due->isEmpty()) {
            if ($due->isEmpty()) {
                $time = max($time, reset($later)['try']);
            }
            if ($free === 0) {
                $time = max($time, $next);
            }
            if ($time >= $next) {
                $next += (intdiv($time - $next, $length) + 1) * $length;
                $free = $limit;
            }
            while ($later !== [] && reset($later)['try'] <= $time) {
                $due->insert(array_key_first($later));
                unset($later[array_key_first($later)]);
            }
            if ($time >= $order[$due->extract()]['latest']) {
                // It does not take a place of the limit any more.
                $late = true;
                continue;
            }
            $done = $time;
            $free--;
        }
        return [$done, $late];
    }

    /**
     * Time from which an email with these times is not sent any more: it has waited too long or reached its deletion date.
     */
    private static function latest(string $expires, string $created): int
    {
        $deleted = strtotime($created . ' UTC') + Settings::retention() * DAY_IN_SECONDS;
        return $expires !== '' ? min(strtotime($expires . ' UTC'), $deleted) : $deleted;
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
        $bucket = self::window($period);
        $table = self::rate_table();
        if (
            $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (bucket, hits) VALUES (%d, 0)', $table, $bucket)) ===
            false
        ) {
            return false;
        }
        $counted =
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET hits = hits + 1 WHERE bucket = %d AND hits + %d < %d',
                    $table,
                    $bucket,
                    $ahead,
                    $limit,
                ),
            ) === 1;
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
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET hits = hits - 1 WHERE bucket = %d AND hits > 0',
                    self::rate_table(),
                    $bucket,
                ),
            );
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
            if (
                !empty($problem['uncertain']) ||
                !empty($problem['partial']) ||
                ($problem['mailer'] ?? '') === Settings::WEBSERVER
            ) {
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
        $put_off = array_filter(
            array_diff_key($attempts, $away),
            static fn(array $problem): bool => !empty($problem['temporary']),
        );
        if ($away === [] && $put_off === []) {
            return false;
        }
        self::$put_off = $put_off !== [];
        // No way is asked again before the time a mail service has named, so its pause also holds for the other way.
        self::$pause = max([self::$pause, ...array_column($attempts, 'retry_after')]);
        self::$postponed =
            self::untaken($attempts) &&
            time() + self::$pause < self::$latest &&
            ($mailer->s_edv_mail_several() || !self::unknown_address($attempts[0]));
        self::$waits_for = implode(
            ',',
            array_unique(
                array_filter([$mailer->s_edv_mail_connection, $mailer->s_edv_mail_first_problem['connection'] ?? '']),
            ),
        );
        return self::$postponed;
    }

    /**
     * True if an attempt ended before the server took anything and may work later. A server that answered at first and then
     * no more was reached.
     */
    public static function unreached(array $problem): bool
    {
        return ($problem['failure'] ?? '') === 'connection' &&
            (int) ($problem['code'] ?? 0) < 500 &&
            !in_array($problem['reason'] ?? '', ['private', 'silent'], true) &&
            empty($problem['uncertain']) &&
            empty($problem['partial']);
    }

    /**
     * True if a server said clearly and for good that the recipient address does not exist. No other server can deliver to it
     * either. A 550 alone is not enough, it can also mean a block or a refused relay. A mail service says it in its own words.
     */
    public static function unknown_address(array $problem): bool
    {
        $code = (int) ($problem['code'] ?? 0);
        $status = (int) ($problem['status'] ?? 0);
        if (
            ($problem['failure'] ?? '') !== 'recipient' ||
            (($code < 500 || $code > 599) && ($status < 400 || $status > 499))
        ) {
            return false;
        }
        $extended = (string) ($problem['extended'] ?? '');
        return $extended !== ''
            ? in_array($extended, ['5.1.1', '5.1.2', '5.1.3', '5.1.10'], true)
            : preg_match(
                '/user unknown|unknown user|no such (?:user|mailbox|recipient)|(?:user|mailbox) not found|does not exist/i',
                (string) ($problem['detail'] ?? '' ?: $problem['message'] ?? ''),
            ) === 1;
    }

    /**
     * Remembers for the rest of the run that a connection does not work: its server cannot be reached, refuses the sign-in or
     * hangs up before it is asked to take an email. The other emails for it are then put off without another try. For a
     * refused sign-in the problem has to be marked as temporary, or they fail instead. The run gets the lost seconds back, so
     * the emails of all other connections still have their turn.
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
     * Lets emails that wait for one of these connections go out with the next run. Called when its sign-in details was changed.
     * False if the database refused it.
     */
    public static function retry_now(array $connections): bool
    {
        global $wpdb;
        $done = true;
        foreach (Transfer::rehearsing() ? [] : $connections as $connection) {
            $result = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i SET attempts = 0, next_try = NULL WHERE state = 'queued' AND attempts > 0 AND FIND_IN_SET(%s, connection) > 0",
                    self::table(),
                    $connection,
                ),
            );
            $done = $done && $result !== false;
        }
        return $done;
    }

    /**
     * Longest time an email may wait. An email is not sent days late, for example after the maintenance
     * task stood still. Behind a send limit it may wait until the next time window has begun.
     */
    private static function longest_wait(array $settings): int
    {
        return self::MAX_AGE +
            ((int) $settings['rate'] > 0 ? self::WINDOWS[$settings['rate_period']] ?? HOUR_IN_SECONDS : 0);
    }

    /**
     * Number of emails that may still be sent now but would be deleted unsent with a storage time of $days. -1 if the
     * database gives no answer.
     */
    public static function lost_with(int $days): int
    {
        global $wpdb;
        if ($days >= Settings::retention()) {
            return 0;
        }
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND created_at <= %s AND created_at > %s AND expires_at > %s",
                self::table(),
                gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS),
                Log::cutoff(),
                gmdate('Y-m-d H:i:s'),
            ),
        );
        return $count === null ? -1 : (int) $count;
    }

    /**
     * Names the number of waiting emails a shorter storage time would delete.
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
            (int) ceil($longest / DAY_IN_SECONDS),
            $days,
        );
    }

    /**
     * Reports emails whose sending was interrupted, ends the waiting of emails that waited too long or whose content has
     * reached its deletion date and reports them as well. Then removes rows past the storage time and old counts of the
     * send limit.
     */
    public static function purge(): void
    {
        global $wpdb;
        $table = self::table();
        self::close_interrupted();
        // An email past the storage time gets no entry of its own any more. The log then only names the number.
        $expired = self::close('queued', 'expired', gmdate('Y-m-d H:i:s'), Log::cutoff(), 'queue_expired');
        if ($expired > 0) {
            /* translators: %d: number of emails. */
            $subject = _n('Queue: %d email waited too long and was not sent', 'Queue: %d emails waited too long and were not sent', $expired, 's-edv-mail');
            Log::record(['subject' => sprintf($subject, $expired)], 'queue_expired');
        }
        $wpdb->query(
            // Waiting emails past the storage time were closed above. One that could not be is reported by the next run.
            $wpdb->prepare(
                "DELETE FROM %i WHERE created_at <= %s AND state NOT IN ('queued', 'sending')",
                $table,
                Log::cutoff(),
            ),
        );
        $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE bucket < %d', self::rate_table(), (time() - 32 * DAY_IN_SECONDS) * 10),
        );
    }

    /**
     * Ends the waiting of all emails without sending them, because this website is a test copy. False if some still wait.
     */
    public static function drop(): bool
    {
        global $wpdb;
        self::close('queued', 'expired', '9999-12-31 23:59:59', Log::cutoff(), 'copy');
        return $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'queued'", self::table())) === '0';
    }

    /**
     * Reports emails whose sending was interrupted. They may have arrived, so they are not sent again.
     */
    private static function close_interrupted(): void
    {
        if (
            self::close(
                'sending',
                'uncertain',
                gmdate('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS),
                '1970-01-01 00:00:00',
                'queue_uncertain',
            ) > 0
        ) {
            Log::record(
                ['subject' => __('Queue: result unclear after an interruption', 's-edv-mail')],
                'queue_uncertain',
            );
        }
    }

    /**
     * Ends emails whose waiting is over at $time, or in the state sending those that began before it, and all that were
     * created before $created. Reports each one in the log with its
     * recipients and subject, but without its text. The failed entries such an email repeats are open again then, unless
     * the email may have arrived. Returns how many could not be reported one by one.
     */
    private static function close(string $state, string $end, string $time, string $created, string $failure): int
    {
        global $wpdb;
        self::complete_ends();
        $unreported = 0;
        $last = 0;
        do {
            $rows = (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, created_at, source FROM %i WHERE state = %s AND (%i <= %s OR created_at <= %s) AND id > %d ORDER BY id LIMIT %d',
                    self::table(),
                    $state,
                    $state === 'sending' ? 'claimed_at' : 'expires_at',
                    $time,
                    $created,
                    $last,
                    self::BATCH,
                ),
                ARRAY_A,
            );
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                // Read one at a time, because an email with attachments can take several megabytes.
                $payload = $wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id = %d', self::table(), $last));
                if ($payload === null) {
                    continue;
                }
                // Two runs at the same time must not report an email twice.
                if (
                    $wpdb->update(
                        self::table(),
                        ['state' => $end, 'payload' => '', 'order_id' => 0],
                        ['id' => $last, 'state' => $state],
                    ) !== 1
                ) {
                    continue;
                }
                $mail = Vault::open($payload);
                $reported =
                    $mail !== null &&
                    Log::with_origin($row['created_at'], static function () use ($mail, $row, $failure): bool {
                        $mail = Payload::decode($mail);
                        return Log::record(
                            [
                                'to' => $mail['to'] ?? [],
                                'subject' => $mail['subject'] ?? '',
                                'headers' => $mail['headers'] ?? [],
                                'attachments' => array_column(
                                    array_merge($mail['attachments'] ?? [], $mail['embeds'] ?? []),
                                    'name',
                                ),
                            ],
                            $failure,
                            null,
                            [
                                'sensitive' => true,
                                'source' => $row['source'],
                                'former' => $mail['former'] ?? [],
                                'raised' => $mail['raised'] ?? [],
                                // After an interruption only the earlier entry has the content, so it stays as it is.
                                'repeats' => $failure === 'queue_uncertain' ? [] : (array) ($mail['repeats'] ?? []),
                            ],
                        );
                    });
                $unreported += $reported ? 0 : 1;
            }
        } while (count($rows) === self::BATCH);
        return $unreported;
    }

    /**
     * True while no waiting email goes out: sending is off, the website is or may be a test copy, or the key is not valid.
     */
    public static function paused(): bool
    {
        // Without a valid key every waiting email would count as unreadable and lose its content. They wait until it is corrected.
        return !Transport::active() || SiteCopy::held() || Vault::key_invalid();
    }

    /**
     * Processes waiting messages. Called by the background task once per minute, after purge().
     */
    public static function run(): void
    {
        if (self::paused()) {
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
     * or when a server refused an email. After a refused sign-in the other emails of that connection are only put off, so a
     * wrong password neither runs through the whole queue nor costs their content.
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
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT payload, created_at, expires_at, attempts FROM %i WHERE id = %d AND state = 'queued'",
                    $table,
                    $id,
                ),
                ARRAY_A,
            );
            if (!$row && $wpdb->last_error === '') {
                continue;
            }
            // Until everything needed for sending is there the email stays in the queue, so a problem of the database costs nothing.
            if (!$row || !self::reserve((int) $settings['rate'], $settings['rate_period'])) {
                return false;
            }
            $bucket = self::$bucket;
            $now = gmdate('Y-m-d H:i:s');
            // Another run may have tried the email meanwhile, or its waiting has ended since this batch was picked.
            $claimed = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i SET state = 'sending', claimed_at = %s WHERE id = %d AND state = 'queued' AND attempts = %d
                    AND created_at > %s AND expires_at > %s AND (next_try IS NULL OR next_try <= %s)",
                    $table,
                    $now,
                    $id,
                    (int) $row['attempts'],
                    Log::cutoff(),
                    $now,
                    $now,
                ),
            );
            if ($claimed !== 1) {
                self::give_back($bucket);
                if ($claimed === false) {
                    return false;
                }
                continue;
            }
            $worked = true;
            $payload = Vault::open($row['payload']);
            if ($payload) {
                $attempts = (int) $row['attempts'];
                self::$repeatable = isset(self::PAUSES[$attempts]);
                self::$pause = (self::PAUSES[$attempts] ?? 0) * MINUTE_IN_SECONDS;
                self::$latest = self::latest((string) $row['expires_at'], $row['created_at']);
                self::$postponed = false;
                self::$unsent = false;
                self::$unclear = false;
                self::$put_off = false;
                try {
                    $sent = Log::with_origin(
                        $row['created_at'],
                        static fn(): bool => Payload::send($payload, true, queued: true),
                    );
                } finally {
                    self::$repeatable = false;
                }
                if (!$sent && (self::$postponed || self::$unsent)) {
                    self::give_back($bucket);
                }
                if (!$sent && self::$postponed) {
                    self::conclude($id, [
                        'state' => 'queued',
                        'attempts' => $attempts + 1,
                        'next_try' => gmdate('Y-m-d H:i:s', time() + self::$pause),
                        'connection' => self::$waits_for,
                    ]);
                    $refused = $refused || self::$put_off;
                    continue;
                }
                $refused = $refused || (!$sent && self::$unsent);
                $state = $sent ? 'sent' : (self::$unclear ? 'uncertain' : 'failed');
            } else {
                $state = 'failed';
                self::give_back($bucket);
                Log::record(['subject' => __('Queue: email could not be read', 's-edv-mail')], 'queue_error');
            }
            self::conclude($id, ['state' => $state, 'payload' => '', 'order_id' => 0]);
        }
        return $worked && !$refused;
    }

    /**
     * Stores what came of an email this run has tried to send. A refused change is tried again after a moment: without it the
     * result would count as unclear later, although it is known now.
     */
    private static function conclude(int $id, array $changes): void
    {
        global $wpdb;
        foreach ([1, 3, 0] as $pause) {
            if ($wpdb->update(self::table(), $changes, ['id' => $id, 'state' => 'sending']) !== false) {
                return;
            }
            sleep($pause);
        }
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
        $groups = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT priority, source FROM %i WHERE state = 'queued' AND created_at > %s AND expires_at > %s AND (next_try IS NULL OR next_try <= %s)
                GROUP BY priority, source ORDER BY priority DESC, MIN(id)",
                self::table(),
                Log::cutoff(),
                $now,
                $now,
            ),
            ARRAY_A,
        );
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
                $sources[$source] = array_map(
                    'intval',
                    $wpdb->get_col(
                        $wpdb->prepare(
                            "SELECT id FROM %i WHERE state = 'queued' AND priority = %d AND source = %s AND created_at > %s AND expires_at > %s
                        AND (next_try IS NULL OR next_try <= %s) ORDER BY id LIMIT %d",
                            self::table(),
                            $priority,
                            (string) $source,
                            Log::cutoff(),
                            $now,
                            $now,
                            self::BATCH,
                        ),
                    ),
                );
            }
            $ids = [...$ids, ...self::alternate($sources)];
        }
        return array_slice($ids, 0, self::BATCH);
    }

    /**
     * The emails of several senders in one list, in which the senders take turns.
     */
    private static function alternate(array $sources): array
    {
        $order = [];
        while (($sources = array_filter($sources)) !== []) {
            foreach (array_keys($sources) as $source) {
                $order[] = array_shift($sources[$source]);
            }
        }
        return $order;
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
        $served = array_column(
            (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT source, MAX(claimed_at) AS served FROM %i WHERE priority = %d AND created_at > %s AND claimed_at IS NOT NULL GROUP BY source',
                    self::table(),
                    $priority,
                    gmdate('Y-m-d H:i:s', time() - self::longest_wait(Settings::get())),
                ),
                ARRAY_A,
            ),
            'served',
            'source',
        );
        uksort($sources, static fn($a, $b): int => strcmp((string) ($served[$a] ?? ''), (string) ($served[$b] ?? '')));
        return $sources;
    }

    /**
     * Number of all emails within the storage time that wait in the queue.
     */
    public static function waiting(): int
    {
        return self::waiting_ahead(0);
    }

    /**
     * Number of emails within the storage time that wait for another attempt.
     */
    public static function postponed(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE state = 'queued' AND attempts > 0 AND created_at > %s",
                self::table(),
                Log::cutoff(),
            ),
        );
    }

    /**
     * Emails about an order that are not sent yet, with id, time, state and the columns of with_content(). Null if the database
     * gives no answer.
     */
    public static function of_order(int $order): ?array
    {
        global $wpdb;
        $rows = Settings::read(
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at, state FROM %i WHERE order_id = %d AND state IN ('queued', 'sending') AND created_at > %s ORDER BY id DESC",
                    self::table(),
                    $order,
                    Log::cutoff(),
                ),
                ARRAY_A,
            ),
        );
        return is_array($rows) ? self::with_content($rows) : null;
    }

    /**
     * The next waiting emails in the order in which they go out, at most $limit and never more than one batch, with id, time of
     * creation and the columns of with_content(). Those that wait for another attempt come last, the earliest one first.
     */
    public static function upcoming(int $limit): array
    {
        global $wpdb;
        $limit = min($limit, self::BATCH);
        $ids = array_slice(self::next_batch(), 0, $limit);
        if (count($ids) < $limit) {
            array_push(
                $ids,
                ...$wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT id FROM %i WHERE state = 'queued' AND next_try > %s AND created_at > %s AND expires_at > %s ORDER BY next_try, id LIMIT %d",
                        self::table(),
                        gmdate('Y-m-d H:i:s'),
                        Log::cutoff(),
                        gmdate('Y-m-d H:i:s'),
                        $limit - count($ids),
                    ),
                ),
            );
        }
        $list = implode(',', $ids);
        return self::with_content(
            (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at FROM %i WHERE state = 'queued' AND FIND_IN_SET(id, %s) > 0 ORDER BY FIND_IN_SET(id, %s)",
                    self::table(),
                    $list,
                    $list,
                ),
                ARRAY_A,
            ),
        );
    }

    /**
     * Adds to rows of the queue whether the content is readable, the masked subject and the recipients. Both texts are empty
     * where it is not, and also where the email has no subject or no direct recipient.
     */
    private static function with_content(array $rows): array
    {
        global $wpdb;
        foreach ($rows as $index => $row) {
            // Read one at a time, because an email with attachments can take several megabytes.
            $mail = Vault::open(
                (string) $wpdb->get_var(
                    $wpdb->prepare('SELECT payload FROM %i WHERE id = %d', self::table(), $row['id']),
                ),
            );
            $rows[$index]['readable'] = $mail !== null;
            $mail = $mail === null ? [] : Payload::decode($mail);
            $rows[$index] += [
                'subject' => Settings::mask((string) ($mail['subject'] ?? '')),
                'recipients' => implode(
                    ', ',
                    array_diff(Log::addresses($mail['to'] ?? []), Log::addresses($mail['raised'] ?? [])),
                ),
            ];
        }
        return $rows;
    }

    /**
     * Number of emails by state within the storage time.
     */
    public static function counts(): array
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT state, COUNT(*) AS total FROM %i WHERE created_at > %s GROUP BY state',
                self::table(),
                Log::cutoff(),
            ),
            ARRAY_A,
        );
        return array_map('intval', array_column($rows, 'total', 'state'));
    }
}
