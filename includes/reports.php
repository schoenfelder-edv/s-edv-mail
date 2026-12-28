<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reports read the plugin's own tables.

/**
 * The figures for the reports screen and the weekly report.
 */
final class Reports
{
    private const LAST_SUMMARY = 's_edv_mail_last_summary';

    private const ATTEMPT = 's_edv_mail_summary_attempt';

    /**
     * Week and log entry of the latest attempt that failed.
     */
    private const FAILED = 's_edv_mail_summary_failed';

    /**
     * Start of a period, not longer than the storage time. With $whole_days it begins at midnight UTC of its first day,
     * like the chart. The result is the last second before it, because the queries ask for later times only.
     */
    private static function since(int $days, bool $whole_days): string
    {
        $days = min(Settings::retention(), max(1, $days));
        return $whole_days
            ? gmdate(
                'Y-m-d H:i:s',
                (int) strtotime(gmdate('Y-m-d', time() - ($days - 1) * DAY_IN_SECONDS) . ' UTC') - 1,
            )
            : gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    }

    /**
     * Totals by result, from the number of emails for each failure. The email log decides what counts as failed, unclear or held
     * back.
     */
    private static function results(array $numbers): array
    {
        $sum = static fn(array $failures): int => (int) array_sum(array_intersect_key($numbers, array_flip($failures)));
        $all = (int) array_sum($numbers);
        $accepted = $sum(['']);
        $unclear = $sum(Log::UNCLEAR);
        return [
            'attempts' => $all,
            'accepted' => $accepted,
            'failed' => $all - $accepted - $unclear - $sum(Log::HELD),
            'unclear' => $unclear,
            'copy' => $sum(['copy']),
            'blocked' => $sum(['blocked']),
        ];
    }

    /**
     * Totals of a period: emails, results, delivery feedback, opens and clicks. An unclear result and an email that was held
     * back on purpose are no failures and are counted on their own. Without $whole_days, for the weekly report,
     * the time of sending and of the feedback counts, so a late bounce or an email that waited is not left out. Null if the
     * database does not give all of them, because a zero would look like a result.
     */
    public static function totals(int $days, bool $whole_days = true): ?array
    {
        global $wpdb;
        $from = self::since($days, $whole_days);
        // Two conditions instead of one expression for both, so the database can use the index of created_at for whole days.
        $log = Settings::read(
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT failure, COUNT(*) AS number FROM %i
             WHERE (%d = 1 AND created_at > %s) OR (%d = 0 AND COALESCE(sent_at, created_at) > %s) GROUP BY failure',
                    Log::table(),
                    (int) $whole_days,
                    $from,
                    (int) $whole_days,
                    $from,
                ),
                ARRAY_A,
            ),
        );
        $events = Settings::read(
            static fn() => $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT COUNT(*) AS measured, COALESCE(SUM(opened), 0) AS opened, COALESCE(SUM(clicked), 0) AS clicked
             FROM %i WHERE created_at > %s',
                    Tracking::table(),
                    $from,
                ),
                ARRAY_A,
            ),
        );
        $delivery = Settings::read(
            static fn() => $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COALESCE(SUM(CASE WHEN state = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered,
             COALESCE(SUM(CASE WHEN state = 'bounced' THEN 1 ELSE 0 END), 0) AS bounced,
             COALESCE(SUM(CASE WHEN state = 'deferred' THEN 1 ELSE 0 END), 0) AS deferred
             FROM %i WHERE (%d = 1 AND created_at > %s) OR (%d = 0 AND COALESCE(event_at, created_at) > %s)",
                    Delivery::table(),
                    (int) $whole_days,
                    $from,
                    (int) $whole_days,
                    $from,
                ),
                ARRAY_A,
            ),
        );
        if (!is_array($log) || !is_array($events) || !is_array($delivery)) {
            return null;
        }
        return self::results(array_column($log, 'number', 'failure')) + array_map('intval', $events + $delivery);
    }

    /**
     * The less common results that occurred in these totals, as label => number: unclear, held back and delayed emails.
     */
    public static function others(array $totals): array
    {
        return array_filter([
            Log::status_label('uncertain') => $totals['unclear'],
            Log::status_label('copy') => $totals['copy'],
            Log::status_label('blocked') => $totals['blocked'],
            Delivery::state_label('deferred') => $totals['deferred'],
        ]);
    }

    /**
     * Text in place of numbers that the database did not give.
     */
    public static function unreadable(): string
    {
        return __('The numbers are not available right now, because the database gave no answer. Load the page again later.', 's-edv-mail');
    }

    /**
     * Accepted and failed messages per UTC day, oldest day first and without gaps. Null if the database gives no answer.
     */
    public static function daily(int $days): ?array
    {
        global $wpdb;
        $days = min(Settings::retention(), max(1, $days));
        $rows = Settings::read(
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT DATE(created_at) AS day, failure, COUNT(*) AS number FROM %i WHERE created_at > %s GROUP BY DATE(created_at), failure',
                    Log::table(),
                    self::since($days, true),
                ),
                ARRAY_A,
            ),
        );
        if (!is_array($rows)) {
            return null;
        }
        $found = [];
        foreach ($rows as $row) {
            $found[$row['day']][$row['failure']] = $row['number'];
        }
        $series = [];
        for ($offset = $days - 1; $offset >= 0; --$offset) {
            $day = gmdate('Y-m-d', time() - $offset * DAY_IN_SECONDS);
            $series[] =
                ['day' => $day] +
                array_intersect_key(self::results($found[$day] ?? []), ['accepted' => true, 'failed' => true]);
        }
        return $series;
    }

    /**
     * Opens and clicks by subject, for the 25 subjects with the most measured emails.
     */
    public static function campaigns(int $days): array
    {
        global $wpdb;
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT logs.subject, COUNT(*) AS measured, SUM(events.opened) AS opened, SUM(events.clicked) AS clicked
             FROM %i events INNER JOIN %i logs ON logs.id = events.id
             WHERE events.created_at > %s AND logs.subject <> '' GROUP BY logs.subject
             ORDER BY measured DESC, logs.subject ASC LIMIT 25",
                Tracking::table(),
                Log::table(),
                self::since($days, true),
            ),
            ARRAY_A,
        );
    }

    /**
     * Sends the weekly summary on Mondays. It never waits in the queue, so its result is known at once: only a report that
     * nobody has taken is tried again, an unclear one is not. A week that is done stays done, whatever is deleted from the email
     * log. After a refusal its entry tells whether somebody has already sent the report again from there. The entry of a failed
     * attempt is replaced by that of the next one, so the overview counts one report and not every attempt.
     */
    public static function weekly(): void
    {
        global $wpdb;
        $to = Settings::get()['summary_to'];
        $week = wp_date('o-W');
        if (wp_date('N') !== '1' || !Transport::active() || !is_email($to)) {
            return;
        }
        // false stands for a missing answer, an empty text for no report so far.
        $previous = self::fresh(self::LAST_SUMMARY, '');
        if ($previous === false || $previous === $week) {
            return;
        }
        // A report that cannot be sent is tried again once an hour, not with every run of the background task.
        if ((int) get_option(self::ATTEMPT) > time() - HOUR_IN_SECONDS) {
            return;
        }
        if (!update_option(self::ATTEMPT, time(), false)) {
            return;
        }
        $totals = self::totals(7, false);
        $failed = self::failed();
        if ($totals === null || $failed === null) {
            return;
        }
        $earlier = $failed !== [] ? Log::entry(end($failed)) : null;
        // The entry may be missing because it was deleted, but not because the database gave no answer.
        if ($failed !== [] && $wpdb->last_error !== '') {
            return;
        }
        if ($earlier && !Log::claim($earlier)) {
            return;
        }
        // Noted before sending: a run that breaks off must not send the report twice. Only one run can change the note, and
        // without it the report waits for the next attempt.
        if (!update_option(self::LAST_SUMMARY, $week, false)) {
            if ($earlier) {
                Log::release($earlier);
            }
            return;
        }
        $report = Log::watch(static fn(): bool => Payload::send(ReportMail::build($to, $totals), true));
        if ($earlier && ($report['sent'] || $report['entry'] > 0)) {
            Log::note_resent((int) $earlier['id'], 'replaced');
        } elseif ($earlier && $report['result'] === 'failed') {
            Log::release($earlier);
        }
        if ($report['result'] !== 'failed') {
            self::forget();
            return;
        }
        // Meanwhile somebody can have sent an earlier attempt again from the log, which may have arrived or wait.
        if (self::failed() !== $failed) {
            return;
        }
        // Without the number of its entry nobody would notice that the report was sent again from the log. Then rather none.
        if ($report['entry'] > 0) {
            if (!self::note($report['entry'])) {
                return;
            }
            // Somebody can have sent it again from the log before its number was stored.
            $entry = self::newest($report['entry']);
            if (!$entry || !self::note((int) $entry['id']) || !self::insist(static fn(): bool => Log::claim($entry))) {
                return;
            }
        }
        self::insist(static fn(): bool => update_option(self::LAST_SUMMARY, $previous, false));
        if ($report['entry'] > 0) {
            Log::release($entry);
        }
    }

    /**
     * An option as the database holds it, because another request can have changed it since this one or a shared cache has
     * read it. False if the database gives no answer.
     */
    private static function fresh(string $option, string|array $default): mixed
    {
        return Settings::read(static function () use ($option, $default) {
            // After a refused query WordPress keeps every option among those it loads on each page.
            foreach ([$option, 'alloptions', 'notoptions'] as $name) {
                wp_cache_delete($name, 'options');
            }
            return get_option($option, $default);
        });
    }

    /**
     * Numbers of the log entries of all failed attempts to send the report of this week, the latest one last. Empty if there
     * are none or another attempt was accepted or may have arrived. Null if the database gives no answer.
     */
    private static function failed(): ?array
    {
        $failed = self::fresh(self::FAILED, []);
        if ($failed === false) {
            return null;
        }
        return ($failed['week'] ?? '') === wp_date('o-W') ? $failed['entries'] ?? [] : [];
    }

    /**
     * Adds the log entry of another failed attempt to those of this week. The earlier ones stay, because they can be sent
     * again once a later one was deleted. False if the number could not be stored.
     */
    private static function note(int $entry): bool
    {
        $failed = self::failed();
        if ($failed === null || in_array($entry, $failed, true)) {
            return $failed !== null;
        }
        $note = ['week' => wp_date('o-W'), 'entries' => [...$failed, $entry]];
        return self::insist(static fn(): bool => update_option(self::FAILED, $note, false));
    }

    /**
     * The log entry of the latest attempt that began with this one, if all of them were refused. Null if one was accepted, may
     * have arrived, waits or is under way, or if its entry is missing.
     */
    private static function newest(int $id): ?array
    {
        while ($entry = Log::entry($id)) {
            $resent = Log::details($entry)['resent'] ?? [];
            if ($resent === []) {
                return in_array($entry['failure'], Log::UNCLEAR, true) ? null : $entry;
            }
            $id = $resent['result'] === 'replaced' ? (int) $resent['entry'] : 0;
        }
        return null;
    }

    /**
     * Runs $store, which stores or deletes a note, and once more if the database refuses it. False if it refused both or
     * nothing had to be changed.
     */
    private static function insist(callable $store): bool
    {
        for ($try = 0; $try < 2; $try++) {
            if ($store()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Forgets the failed attempts, because the report was accepted or may have arrived. False if the database refused it or
     * there were none.
     */
    private static function forget(): bool
    {
        return self::insist(static fn(): bool => delete_option(self::FAILED));
    }

    /**
     * Counts the week as done before a failed report is sent again from the log, so no other one goes out meanwhile, whatever
     * becomes of the entry. If the week was done already, another attempt waits or is under way. Then the week stays done for
     * good. False if the entry must not be sent now, because the background task may be sending the report at this moment or one
     * of the notes could not be changed. For an entry that is no failed report of this week there is nothing to do.
     */
    public static function reserve(int $entry): bool
    {
        $failed = self::failed();
        if ($failed === null || !in_array($entry, $failed, true)) {
            return $failed !== null;
        }
        $week = wp_date('o-W');
        if (self::fresh(self::LAST_SUMMARY, '') === $week) {
            $attempt = self::fresh(self::ATTEMPT, '');
            return $attempt !== false && (int) $attempt < time() - 15 * MINUTE_IN_SECONDS && self::forget();
        }
        return self::insist(static fn(): bool => update_option(self::LAST_SUMMARY, $week, false));
    }

    /**
     * Lets the report of this week go out again, because the attempt to send its failed entry from the log was refused as well.
     * $newest is the entry that attempt has left. If its number cannot be stored, or somebody has already sent it again, the
     * week stays done.
     */
    public static function reopen(int $entry, int $newest): void
    {
        if (
            in_array($entry, self::failed() ?? [], true) &&
            self::note($newest) &&
            ($newest === $entry || self::newest($newest))
        ) {
            self::insist(static fn(): bool => delete_option(self::LAST_SUMMARY));
        }
    }

    /**
     * Ends the search for another attempt once a failed report was sent again from the log and was accepted or may have arrived.
     */
    public static function settle(int $entry): void
    {
        if (in_array($entry, self::failed() ?? [], true)) {
            self::forget();
        }
    }
}
