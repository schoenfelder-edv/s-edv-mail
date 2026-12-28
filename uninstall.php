<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Removes the tables, options, cached values and the scheduled task of the current site.
 */
function s_edv_mail_remove_site_data(): void
{
    global $wpdb;
    foreach (['log', 'queue', 'rate', 'tracking', 'delivery', 'blocked'] as $s_edv_mail_suffix) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 's_edv_mail_' . $s_edv_mail_suffix));
    }
    wp_clear_scheduled_hook('s_edv_mail_maintenance');
    foreach (
        [
            'settings',
            'connections',
            'alerts',
            'alert_state',
            'alert_lock',
            'schema',
            'heartbeat',
            'storage_error',
            'queue_error',
            'last_summary',
            'summary_attempt',
            'summary_failed',
            'delivery_token',
            'stepped_aside',
            'mailbox',
            'site',
            'websites',
            'log_cleanup',
            'released',
            'longest_wait',
        ] as $s_edv_mail_suffix
    ) {
        delete_option('s_edv_mail_' . $s_edv_mail_suffix);
    }
    // Cached values with a fixed name are removed through WordPress, so an object cache drops them as well.
    foreach (['token', 'token_refused', 'install_retry', 'dns_result'] as $s_edv_mail_suffix) {
        delete_transient('s_edv_mail_' . $s_edv_mail_suffix);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes the plugin's own cached values.
    $wpdb->query(
        $wpdb->prepare(
            'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
            $wpdb->options,
            $wpdb->esc_like('_transient_s_edv_mail_') . '%',
            $wpdb->esc_like('_transient_timeout_s_edv_mail_') . '%',
        ),
    );
}

// The view each user has chosen. Users belong to the whole network.
delete_metadata('user', 0, 's_edv_mail_view', '', true);

if (is_multisite()) {
    global $wpdb;
    $s_edv_mail_offset = 0;
    do {
        $s_edv_mail_sites = get_sites([
            'fields' => 'ids',
            'number' => 100,
            'offset' => $s_edv_mail_offset,
            'orderby' => 'id',
        ]);
        foreach ($s_edv_mail_sites as $s_edv_mail_site) {
            switch_to_blog((int) $s_edv_mail_site);
            try {
                s_edv_mail_remove_site_data();
            } finally {
                restore_current_blog();
            }
        }
        $s_edv_mail_offset += count($s_edv_mail_sites);
    } while (count($s_edv_mail_sites) === 100);
    foreach (get_networks(['fields' => 'ids', 'number' => 0]) as $s_edv_mail_network) {
        delete_network_option((int) $s_edv_mail_network, 's_edv_mail_network_defaults');
    }

    // Tables of websites that were deleted from the network while the plugin was not active there.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lists the plugin's own tables.
    $s_edv_mail_tables = (array) $wpdb->get_col(
        $wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($wpdb->base_prefix) . '%' . $wpdb->esc_like('s_edv_mail_') . '%',
        ),
    );
    $s_edv_mail_pattern =
        '/^' .
        preg_quote($wpdb->base_prefix, '/') .
        '(?:\d+_)?s_edv_mail_(?:log|queue|rate|tracking|delivery|blocked)$/D';
    foreach ($s_edv_mail_tables as $s_edv_mail_table) {
        if (is_string($s_edv_mail_table) && preg_match($s_edv_mail_pattern, $s_edv_mail_table)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $s_edv_mail_table));
        }
    }
} else {
    s_edv_mail_remove_site_data();
}
