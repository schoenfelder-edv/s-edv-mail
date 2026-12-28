<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Creates the tables, schedules the background task and runs it.
 */
final class Lifecycle
{
    public const SCHEMA = 's_edv_mail_schema';
    public const HEARTBEAT = 's_edv_mail_heartbeat';
    public const VERSION = 4;

    /**
     * Table names of a website without the prefix.
     */
    public const TABLES = [
        's_edv_mail_log',
        's_edv_mail_queue',
        's_edv_mail_rate',
        's_edv_mail_tracking',
        's_edv_mail_delivery',
        's_edv_mail_blocked',
    ];

    private const RETRY = 's_edv_mail_install_retry';

    /**
     * Hooks the background task and the set-up and removal of single websites into WordPress.
     */
    public static function register(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules[INTERVAL] = [
                'interval' => MINUTE_IN_SECONDS,
                // Other plugins can ask for the intervals before WordPress loads translations.
                'display' => did_action('init')
                    ? __('Every minute (Mail by Schönfelder EDV)', 's-edv-mail')
                    : 'Every minute (Mail by Schönfelder EDV)',
            ];
            return $schedules;
        });
        add_action(CRON, [self::class, 'maintain']);
        add_action('init', [self::class, 'ensure'], 0);
        add_action('wp_initialize_site', [self::class, 'new_site'], 200);
        add_filter('wpmu_drop_tables', [self::class, 'site_tables'], 10, 2);
    }

    /**
     * A website that is deleted from the network takes its email log, archive and queue with it.
     */
    public static function site_tables($tables, $site_id = 0)
    {
        global $wpdb;
        $prefix = $wpdb->get_blog_prefix((int) $site_id);
        foreach (self::TABLES as $name) {
            $tables[] = $prefix . $name;
        }
        return $tables;
    }

    /**
     * Deletes everything that is older than the storage time and ends the waiting of emails that waited too long.
     */
    public static function purge(): void
    {
        if (Transfer::rehearsing()) {
            return;
        }
        Log::purge();
        Tracking::purge();
        Delivery::purge();
        Blocked::purge();
        Queue::purge();
    }

    /**
     * True while the background task keeps its rhythm of one minute.
     */
    public static function running(): bool
    {
        return (int) get_option(self::HEARTBEAT) > time() - 5 * MINUTE_IN_SECONDS;
    }

    /**
     * The background task that runs every minute: deletes old data, sends alerts, works through the queue and sends
     * the weekly report. A website that may be a test copy only deletes old data.
     */
    public static function maintain(): void
    {
        update_option(self::HEARTBEAT, time(), false);
        self::purge();
        Log::clean_up();
        if (SiteCopy::held()) {
            return;
        }
        Alerts::flush();
        Queue::run();
        Reports::weekly();
    }

    /**
     * Runs a task on every website of the current network, or once if there is no network.
     */
    public static function sites(callable $task): void
    {
        if (!is_multisite()) {
            $task();
            return;
        }
        $offset = 0;
        do {
            $ids = get_sites([
                'fields' => 'ids',
                'network_id' => get_current_network_id(),
                'number' => 100,
                'offset' => $offset,
                'orderby' => 'id',
            ]);
            foreach ($ids as $id) {
                switch_to_blog((int) $id);
                try {
                    $task();
                } finally {
                    restore_current_blog();
                }
            }
            $offset += count($ids);
        } while (count($ids) === 100);
    }

    /**
     * Creates the tables, schedules the background task and may save the current address as the live one. In a network,
     * tables that an earlier website with the same number left behind are deleted first, together with their content.
     * If a table or the newest column of the log is still missing afterwards, the next attempt follows after five minutes.
     */
    public static function install(): void
    {
        global $wpdb;
        // In a network, tables without any setting of this website were left by an earlier website
        // with the same number. A website never starts with the emails of another one.
        if (is_multisite() && get_option(self::SCHEMA) === false && get_option(Settings::OPTION) === false) {
            foreach (self::TABLES as $name) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes leftover tables of the plugin before they are created again.
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $name));
            }
        }
        self::tables(true);
        $completed = Queue::complete_ends();
        $missing = array_filter(self::TABLES, static fn(string $name): bool => !Log::exists($wpdb->prefix . $name));
        $lacking = array_filter(self::tables(false), static fn($text): bool => str_starts_with($text, 'Added column'));
        if (!$completed || $missing !== [] || $lacking !== []) {
            set_transient(self::RETRY, true, 5 * MINUTE_IN_SECONDS);
            return;
        }
        delete_transient(self::RETRY);
        SiteCopy::adopt_trusted();
        if ((int) get_option(self::SCHEMA) === 1) {
            update_option(Log::CLEANUP, 0, false);
        }
        // The number is read with every page view, so it is loaded together with the other options of WordPress.
        update_option(self::SCHEMA, self::VERSION, true);
        if (!wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, INTERVAL, CRON);
            // The time until the first run counts from now.
            update_option(self::HEARTBEAT, time(), false);
        }
    }

    /**
     * Brings all tables up to date, or without $change only finds out what they lack. Returns the lists of dbDelta().
     */
    private static function tables(bool $change): array
    {
        return Log::install($change) +
            Queue::install($change) +
            Tracking::install($change) +
            Delivery::install($change) +
            Blocked::install($change);
    }

    /**
     * Sets up the plugin on this website, or on all websites if it is activated for the network.
     * With WP-CLI the value can be null, which means this website only.
     */
    public static function activate(?bool $network): void
    {
        $network ? self::sites([self::class, 'install']) : self::install();
    }

    /**
     * Stops the background task. Settings and the email log stay.
     */
    public static function deactivate(bool $network): void
    {
        $clear = static fn() => wp_clear_scheduled_hook(CRON);
        $network ? self::sites($clear) : $clear();
    }

    /**
     * Brings the tables up to date and repairs a missing schedule, for example after a network activation. In the admin
     * area it also deletes old entries if the background task has not run for a day.
     */
    public static function ensure(): void
    {
        if ((int) get_option(self::SCHEMA) !== self::VERSION) {
            if (!get_transient(self::RETRY)) {
                self::install();
            }
        } elseif (is_admin() && !wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, INTERVAL, CRON);
        } elseif (is_admin() && (int) get_option(self::HEARTBEAT) < time() - DAY_IN_SECONDS) {
            // Old entries are deleted even while the background task stands still.
            update_option(self::HEARTBEAT, time() - DAY_IN_SECONDS + HOUR_IN_SECONDS, false);
            self::purge();
        }
    }

    /**
     * Sets up a new website of the network if the plugin is active for the whole network.
     */
    public static function new_site(\WP_Site $site): void
    {
        $active = get_network_option((int) $site->network_id, 'active_sitewide_plugins', []);
        if (!isset($active[plugin_basename(PLUGIN_FILE)])) {
            return;
        }
        switch_to_blog((int) $site->blog_id);
        try {
            self::install();
        } finally {
            restore_current_blog();
        }
    }
}
