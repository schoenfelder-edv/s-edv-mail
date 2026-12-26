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
    public const LAST_SUMMARY = 's_edv_mail_last_summary';

    private const ATTEMPT = 's_edv_mail_summary_attempt';

    /**
     * Start of a period, not longer than the retention period. With $whole_days it begins at midnight UTC of its first day,
     * like the chart. The result is the last second before it, because the queries ask for later times only.
     */
    private static function since(int $days, bool $whole_days): string
    {
        $days = min(Settings::retention(), max(1, $days));
        return $whole_days
            ? gmdate('Y-m-d H:i:s', (int) strtotime(gmdate('Y-m-d', time() - ($days - 1) * DAY_IN_SECONDS) . ' UTC') - 1)
            : gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    }

    /**
     * Totals of a period: emails, results, delivery feedback, opens and clicks. An unclear result and an email that was held
     * back on purpose are no failures and are counted on their own. Without $whole_days, for the weekly report,
     * the time of sending and of the feedback counts, so a late bounce or an email that waited is not left out.
     */
    public static function totals(int $days, bool $whole_days = true): array
    {
        global $wpdb;
        $from = self::since($days, $whole_days);
        $log = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS attempts, COALESCE(SUM(CASE WHEN failure = '' THEN 1 ELSE 0 END), 0) AS accepted,
             COALESCE(SUM(CASE WHEN failure NOT IN ('', 'uncertain', 'queue_uncertain', 'copy', 'blocked') THEN 1 ELSE 0 END), 0) AS failed,
             COALESCE(SUM(CASE WHEN failure IN ('uncertain', 'queue_uncertain') THEN 1 ELSE 0 END), 0) AS unclear,
             COALESCE(SUM(CASE WHEN failure = 'copy' THEN 1 ELSE 0 END), 0) AS copy,
             COALESCE(SUM(CASE WHEN failure = 'blocked' THEN 1 ELSE 0 END), 0) AS blocked
             FROM %i WHERE CASE WHEN %d = 1 THEN created_at ELSE COALESCE(sent_at, created_at) END > %s",
            Log::table(), $whole_days ? 1 : 0, $from
        ), ARRAY_A);
        $events = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS measured, COALESCE(SUM(opened), 0) AS opened, COALESCE(SUM(clicked), 0) AS clicked
             FROM %i WHERE created_at > %s',
            Tracking::table(), $from
        ), ARRAY_A);
        $delivery = $wpdb->get_row($wpdb->prepare(
            "SELECT COALESCE(SUM(CASE WHEN state = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered,
             COALESCE(SUM(CASE WHEN state = 'bounced' THEN 1 ELSE 0 END), 0) AS bounced,
             COALESCE(SUM(CASE WHEN state = 'deferred' THEN 1 ELSE 0 END), 0) AS deferred
             FROM %i WHERE CASE WHEN %d = 1 THEN created_at ELSE COALESCE(event_at, created_at) END > %s",
            Delivery::table(), $whole_days ? 1 : 0, $from
        ), ARRAY_A);
        return array_map('intval', (array) $log + (array) $events + (array) $delivery) + [
            'attempts' => 0, 'accepted' => 0, 'failed' => 0, 'unclear' => 0, 'copy' => 0, 'blocked' => 0, 'measured' => 0,
            'opened' => 0, 'clicked' => 0, 'delivered' => 0, 'bounced' => 0, 'deferred' => 0,
        ];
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
     * Accepted and failed messages per UTC day, oldest day first and without gaps.
     */
    public static function daily(int $days): array
    {
        global $wpdb;
        $days = min(Settings::retention(), max(1, $days));
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(created_at) AS day, SUM(CASE WHEN failure = '' THEN 1 ELSE 0 END) AS accepted,
             SUM(CASE WHEN failure NOT IN ('', 'uncertain', 'queue_uncertain', 'copy', 'blocked') THEN 1 ELSE 0 END) AS failed
             FROM %i WHERE created_at > %s GROUP BY DATE(created_at)",
            Log::table(), self::since($days, true)
        ), ARRAY_A);
        $found = array_column($rows, null, 'day');
        $series = [];
        for ($offset = $days - 1; $offset >= 0; --$offset) {
            $day = gmdate('Y-m-d', time() - $offset * DAY_IN_SECONDS);
            $series[] = [
                'day' => $day,
                'accepted' => (int) ($found[$day]['accepted'] ?? 0),
                'failed' => (int) ($found[$day]['failed'] ?? 0),
            ];
        }
        return $series;
    }

    /**
     * Opens and clicks by subject, for the 25 subjects with the most measured emails.
     */
    public static function campaigns(int $days): array
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT logs.subject, COUNT(*) AS measured, SUM(events.opened) AS opened, SUM(events.clicked) AS clicked
             FROM %i events INNER JOIN %i logs ON logs.id = events.id
             WHERE events.created_at > %s AND logs.subject <> '' GROUP BY logs.subject
             ORDER BY measured DESC, logs.subject ASC LIMIT 25",
            Tracking::table(), Log::table(), self::since($days, true)
        ), ARRAY_A);
    }

    /**
     * Sends the weekly summary on Mondays, once per week.
     */
    public static function weekly(): void
    {
        $to = Settings::get()['summary_to'];
        $week = wp_date('o-W');
        if (wp_date('N') !== '1' || !Transport::active() || !is_email($to) || get_option(self::LAST_SUMMARY) === $week) {
            return;
        }
        // A report that cannot be sent is tried again once an hour, not with every run of the maintenance task.
        if ((int) get_option(self::ATTEMPT) > time() - HOUR_IN_SECONDS) {
            return;
        }
        update_option(self::ATTEMPT, time(), false);
        $totals = self::totals(7, false);
        $lines = [
            /* translators: %s: address of the website. */
            sprintf(__('Website: %s', 's-edv-mail'), home_url('/')),
            '',
            __('Emails of the last seven days', 's-edv-mail'),
            /* translators: %d: number of emails. */
            sprintf(__('Accepted: %d', 's-edv-mail'), $totals['accepted']),
            /* translators: %d: number of emails. */
            sprintf(__('Failed: %d', 's-edv-mail'), $totals['failed']),
            /* translators: %d: number of emails. */
            sprintf(__('Delivery confirmed: %d', 's-edv-mail'), $totals['delivered']),
            /* translators: %d: number of emails. */
            sprintf(__('Undeliverable: %d', 's-edv-mail'), $totals['bounced']),
        ];
        foreach (self::others($totals) as $label => $number) {
            $lines[] = $label . ': ' . $number;
        }
        if ($totals['measured'] > 0) {
            /* translators: 1: measured emails, 2: emails with an open signal, 3: emails with a click signal. */
            $lines[] = sprintf(__('Measured: %1$d, opened: %2$d, clicked: %3$d', 's-edv-mail'), $totals['measured'], $totals['opened'], $totals['clicked']);
        }
        $previous = get_option(self::LAST_SUMMARY, '');
        // Noted before sending: a run that breaks off must not send the report twice.
        update_option(self::LAST_SUMMARY, $week, false);
        if (!wp_mail($to, __('Mail by Schönfelder EDV weekly report', 's-edv-mail'), implode("\n", $lines)) && !self::unclear()) {
            update_option(self::LAST_SUMMARY, $previous, false);
        }
    }

    /**
     * True if the server may have taken the last email although it was not confirmed.
     */
    private static function unclear(): bool
    {
        global $phpmailer;
        return $phpmailer instanceof Mailer && !empty($phpmailer->s_edv_mail_problem['uncertain']);
    }
}
