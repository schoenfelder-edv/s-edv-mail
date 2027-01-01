<?php

/**
 * Plugin Name:       Schönfelder EDV Mail – SMTP & Email Log
 * Plugin URI:        https://github.com/schoenfelder-edv/s-edv-mail
 * Description:       Professional SMTP, email logging and delivery monitoring for WordPress, with mail services, backup connection, queue, alerts and plain help when something fails. Free, no Pro version.
 * Version:           1.1.3
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Schönfelder EDV
 * Author URI:        https://schoenfelder-edv.de/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       s-edv-mail
 * Domain Path:       /languages
 *
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

const VERSION = '1.1.3';
const PLUGIN_FILE = __FILE__;
const CRON = 's_edv_mail_maintenance';
const INTERVAL = 's_edv_mail_minute';
const REST_NAMESPACE = 's-edv-mail/v1';

foreach (
    [
        'vault',
        'flash',
        'settings',
        'host',
        'providers',
        'connections',
        'oauth-flow',
        'payload',
        'log',
        'blocked',
        'queue',
        'tracking',
        'delivery',
        'reports',
        'mail-template',
        'report-mail',
        'alerts',
        'transfer',
        'guidance',
        'testmail',
        'privacy',
        'health',
        'site-copy',
        'dns-check',
        'takeover',
        'shop',
        'overview',
        'remote-child',
        'remote-dashboard',
        'lifecycle',
        'transport',
    ] as $s_edv_mail_module
) {
    require_once __DIR__ . '/includes/' . $s_edv_mail_module . '.php';
}
unset($s_edv_mail_module);

register_activation_hook(__FILE__, [Lifecycle::class, 'activate']);
register_deactivation_hook(__FILE__, [Lifecycle::class, 'deactivate']);

// A language without a translation of its own, such as German (Austria), uses the included one of the same language.
add_filter(
    'load_textdomain_mofile',
    static function ($file, $domain) {
        if (
            $domain !== 's-edv-mail' ||
            is_readable((string) $file) ||
            preg_match('/-([a-z]{2})(?:_\w+)?\.mo$/D', (string) $file, $found) !== 1
        ) {
            return $file;
        }
        $locale =
            ['de' => 'de_DE', 'fr' => 'fr_FR', 'es' => 'es_ES', 'it' => 'it_IT', 'nl' => 'nl_NL'][$found[1]] ?? '';
        return $locale !== '' ? __DIR__ . '/languages/s-edv-mail-' . $locale . '.mo' : $file;
    },
    10,
    2,
);

// The translations ship with the plugin, so WordPress has to be pointed to its languages folder.
// The first texts are needed when the tables are checked on init, so this comes before.
add_action(
    'init',
    static function (): void {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- loads the bundled translations.
        load_plugin_textdomain('s-edv-mail', false, dirname(plugin_basename(__FILE__)) . '/languages');
    },
    -1,
);

Lifecycle::register();
Transport::register();
OAuthFlow::register();
Privacy::register();
Health::register();
DnsCheck::register();
Shop::register();
Overview::register();
RemoteChild::register();
if (is_admin()) {
    RemoteDashboard::register();
}

if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/cli.php';
    \WP_CLI::add_command('s-edv-mail', Cli::class);
}

if (is_admin()) {
    foreach (
        ['admin', 'view', 'help', 'fields', 'actions', 'pages-setup', 'pages-guide', 'pages-renew', 'pages-log', 'pages-options'] as $s_edv_mail_module
    ) {
        require_once __DIR__ . '/admin/' . $s_edv_mail_module . '.php';
    }
    unset($s_edv_mail_module);
    Admin::register();
    SiteCopy::register();
}
