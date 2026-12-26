<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Summarises the state of the mail delivery for the settings screen and for Site Health.
 */
final class Health
{
    private const RIVALS = [
        'wp-mail-smtp/wp_mail_smtp.php' => 'WP Mail SMTP',
        'wp-mail-smtp-pro/wp_mail_smtp.php' => 'WP Mail SMTP Pro',
        'post-smtp/postman-smtp.php' => 'Post SMTP',
        'fluent-smtp/fluent-smtp.php' => 'FluentSMTP',
        'easy-wp-smtp/easy-wp-smtp.php' => 'Easy WP SMTP',
    ];

    /**
     * Adds the check of this plugin to the Site Health screen of WordPress.
     */
    public static function register(): void
    {
        add_filter('site_status_tests', static function (array $tests): array {
            $tests['direct']['s_edv_mail'] = ['label' => 'Mail by Schönfelder EDV', 'test' => [self::class, 'site_status']];
            return $tests;
        });
    }

    /**
     * Other active plugins that also take over the mail delivery.
     */
    public static function rivals(): array
    {
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        return array_values(array_intersect_key(self::RIVALS, array_flip($active)));
    }

    /**
     * Whether the emails of WordPress bypass this plugin right now. Another plugin either defines wp_mail() itself,
     * or put its own mailer in place of the one of WordPress during a recent email. The latter only counts while
     * that mailer can still be loaded, so the notice ends as soon as the other plugin is deactivated or deleted.
     * A note about the other mailer that no longer counts is deleted here.
     */
    private static function mailer_replaced(): bool
    {
        // Both paths are resolved, because PHP names an included file by its real path and ABSPATH may lead through a link.
        $core = realpath(ABSPATH . WPINC . '/pluggable.php');
        if ($core !== false && function_exists('wp_mail') && realpath((string) (new \ReflectionFunction('wp_mail'))->getFileName()) !== $core) {
            return true;
        }
        $noted = get_option(Transport::STEPPED_ASIDE);
        if ($noted === false) {
            return false;
        }
        $mailer = is_array($noted) ? (string) ($noted['mailer'] ?? '') : '';
        // Only a valid class name reaches the autoloaders of other plugins.
        $valid = (bool) preg_match('/^\\\\?[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*(?:\\\\[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*)*$/', $mailer);
        if ($valid && (int) ($noted['time'] ?? 0) > time() - DAY_IN_SECONDS && class_exists($mailer)) {
            return true;
        }
        delete_option(Transport::STEPPED_ASIDE);
        return false;
    }

    /**
     * Problems that keep emails from being sent, logged or reported.
     */
    public static function problems(): array
    {
        $problems = [];
        $rivals = self::rivals();
        if ($rivals) {
            /* translators: %s: list of plugin names. */
            $problems[] = sprintf(__('Another mail plugin is active: %s. Only one plugin should send the emails, deactivate the other one.', 's-edv-mail'), implode(', ', $rivals));
        }
        if (Settings::enabled() && !Settings::ready()) {
            $problems[] = __('Sending is turned on, but the connection is incomplete. Emails fail until server, sender address and sign-in data are complete.', 's-edv-mail');
        }
        if (Vault::key_invalid()) {
            $problems[] = __('S_EDV_MAIL_KEY in wp-config.php is not a valid key. It must be 32 random bytes in base64 notation. Until it is corrected, passwords and email content cannot be stored or read.', 's-edv-mail');
        } elseif (Vault::key_in_database()) {
            $problems[] = __('The keys of this website are stored in the database and not in wp-config.php. A copy of the database is then enough to read saved passwords and archived emails. Set the WordPress keys and salts, or S_EDV_MAIL_KEY, in wp-config.php.', 's-edv-mail');
        }
        if (Settings::password_unused()) {
            $problems[] = __('S_EDV_MAIL_PASSWORD in wp-config.php is not used. It is only sent to the server named by S_EDV_MAIL_HOST in wp-config.php or by the network defaults. Emails fail until the server matches or a password is saved.', 's-edv-mail');
        }
        if (Settings::api_key_unused()) {
            $problems[] = __('S_EDV_MAIL_API_KEY in wp-config.php is not used. On this website it is only sent to the mail service named by S_EDV_MAIL_API_SERVICE in wp-config.php. Without a matching service the saved key counts, and if no key is saved, emails fail.', 's-edv-mail');
        }
        if (!$rivals && self::mailer_replaced()) {
            $problems[] = __('Another plugin has replaced the mailer of WordPress. Its emails are not sent or logged by Mail by Schönfelder EDV. Deactivate the other mail plugin.', 's-edv-mail');
        }
        $settings = Settings::get();
        if (Settings::enabled() && Settings::mailer() === Settings::SMTP && $settings['encryption'] === 'none' && !Host::loopback((string) $settings['host'])) {
            $problems[] = __('Emails travel to the SMTP server without encryption. Use this only for a mail relay inside your own network.', 's-edv-mail');
        }
        $unreadable = Vault::key_invalid() ? [] : Vault::unreadable();
        if ($unreadable) {
            $places = ['main' => __('Setup', 's-edv-mail'), 'connections' => __('Connections', 's-edv-mail'), 'alerts' => __('Alerts', 's-edv-mail')];
            /* translators: %s: names of the tabs with affected passwords. */
            $problems[] = sprintf(__('The encryption key of this website has changed. Saved passwords and archived content can no longer be read. Enter the passwords and keys again in these tabs: %s.', 's-edv-mail'), implode(', ', array_intersect_key($places, array_flip($unreadable))));
        }
        if (Alerts::connection_problem() !== '') {
            $problems[] = Alerts::connection_problem();
        }
        if (Settings::unusable_constants()) {
            /* translators: %s: names of constants in wp-config.php. */
            $problems[] = sprintf(__('The value of these constants in wp-config.php cannot be used: %s. Check the spelling. S_EDV_MAIL_HOST takes only the name of the server, S_EDV_MAIL_API_SERVICE the short name of a mail service such as brevo.', 's-edv-mail'), implode(', ', Settings::unusable_constants()));
        }
        if ((int) get_option(Lifecycle::SCHEMA) !== Lifecycle::VERSION) {
            $problems[] = __('The database tables could not be created. Check the permissions of the database user.', 's-edv-mail');
        }
        if (get_option(Log::STORAGE_ERROR)) {
            $problems[] = __('The email log reported a database error. Entries can be missing or deleted late.', 's-edv-mail');
        }
        if (get_option(Queue::STORAGE_ERROR)) {
            $problems[] = __('The queue could not store an email. Emails are sent at once as long as the send limit allows it. Check the database.', 's-edv-mail');
        }
        if (Transport::active() && Queue::retention_warning() !== '') {
            $problems[] = Queue::retention_warning();
        }
        $waiting = Settings::enabled() ? 0 : Queue::waiting();
        if ($waiting > 0) {
            /* translators: %s: number of emails. */
            $problems[] = sprintf(_n('Sending is off, but %s email still waits in the queue. It is only sent when sending is turned on again, and it is dropped when it has waited too long.', 'Sending is off, but %s emails still wait in the queue. They are only sent when sending is turned on again, and they are dropped when they have waited too long.', $waiting, 's-edv-mail'), number_format_i18n($waiting));
        }
        $postponed = Transport::active() ? Queue::postponed() : 0;
        if ($postponed > 0) {
            /* translators: %s: number of emails. */
            $problems[] = sprintf(_n('The mail server could not be reached or refused for now. %s email waits in the queue for another attempt.', 'The mail server could not be reached or refused for now. %s emails wait in the queue for another attempt.', $postponed, 's-edv-mail'), number_format_i18n($postponed));
        }
        if (!wp_next_scheduled(CRON)) {
            $problems[] = __('The maintenance task is not scheduled. Deactivate and activate the plugin to restore it.', 's-edv-mail');
        } elseif ((int) get_option(Lifecycle::HEARTBEAT) < time() - HOUR_IN_SECONDS && ((defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) || Queue::waiting() > 0)) {
            $problems[] = __('The maintenance task has not run for more than an hour. Check the system cron of this website.', 's-edv-mail');
        }
        return $problems;
    }

    /**
     * Result for the Site Health screen. The latest failure of the last 24 hours is explained with the steps to take.
     */
    public static function site_status(): array
    {
        $copy = SiteCopy::state() === 'copy' ? SiteCopy::text() : '';
        $problems = Settings::enabled() ? array_merge(array_filter([SiteCopy::text()]), self::problems()) : self::problems();
        $failure = Settings::enabled() ? Log::last_failure() : null;
        $result = [
            'label' => __('Emails are sent with Mail by Schönfelder EDV', 's-edv-mail'),
            'status' => 'good',
            'badge' => ['label' => __('Email', 's-edv-mail'), 'color' => 'blue'],
            'description' => '<p>' . esc_html__('Mail by Schönfelder EDV hands the emails of this website to your mail server or mail service and keeps a log.', 's-edv-mail') . '</p>',
            'actions' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=s-edv-mail')),
                esc_html__('Open Mail by Schönfelder EDV', 's-edv-mail')
            ),
            'test' => 's_edv_mail',
        ];
        if (!Settings::enabled()) {
            $result['status'] = 'recommended';
            $result['label'] = __('Mail by Schönfelder EDV is installed but sending is turned off', 's-edv-mail');
            $result['description'] = '<p>' . esc_html($copy !== '' ? $copy : __('This plugin does not send or log any emails at the moment. Set up a sending method and turn on sending.', 's-edv-mail')) . '</p>';
        } elseif ($problems) {
            $result['status'] = 'critical';
            $result['label'] = __('Mail by Schönfelder EDV needs attention', 's-edv-mail');
            $result['description'] = '<p>' . implode('</p><p>', array_map('esc_html', $problems)) . '</p>';
        } elseif ($failure) {
            $result['status'] = 'recommended';
            $result['label'] = __('Emails failed in the last 24 hours', 's-edv-mail');
            $result['description'] = '';
        }
        if ($failure) {
            $help = Guidance::explain($failure['failure'], (array) (Log::details($failure)['problem'] ?? []));
            $result['description'] .= '<p><strong>' . esc_html($help['title']) . '</strong></p><p>' . esc_html($help['text'])
                . '</p><ol><li>' . implode('</li><li>', array_map('esc_html', $help['steps'])) . '</li></ol>';
            $result['actions'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=s-edv-mail-log&entry=' . (int) $failure['id'])),
                esc_html__('Open the failed email in the log', 's-edv-mail')
            );
        }
        return $result;
    }
}
