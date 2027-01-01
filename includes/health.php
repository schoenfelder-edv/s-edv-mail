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
    /** Address of the developer for reports about the plugin. */
    private const REPORTS = 'marcel@schoenfelder-edv.de';

    private const RIVALS = [
        'wp-mail-smtp/wp_mail_smtp.php' => 'WP Mail SMTP',
        'wp-mail-smtp-pro/wp_mail_smtp.php' => 'WP Mail SMTP Pro',
        'post-smtp/postman-smtp.php' => 'Post SMTP',
        'fluent-smtp/fluent-smtp.php' => 'FluentSMTP',
        'easy-wp-smtp/easy-wp-smtp.php' => 'Easy WP SMTP',
        'suremails/suremails.php' => 'SureMail',
    ];
    private const DAYS = 7;

    /**
     * Failures of the last email after which the next ones fail as well.
     */
    private const OUTAGES = ['configuration', 'authentication', 'connection'];

    /**
     * Adds the check of this plugin and its settings without private data to the Site Health screen of WordPress, and the
     * notice about failing emails to the dashboard.
     */
    public static function register(): void
    {
        add_filter('site_status_tests', static function (array $tests): array {
            $tests['direct']['s_edv_mail'] = [
                'label' => 'Mail by Schönfelder EDV',
                'test' => [self::class, 'site_status'],
            ];
            return $tests;
        });
        add_filter('debug_information', static function (array $info): array {
            $info['s-edv-mail'] = ['label' => 'Mail by Schönfelder EDV', 'fields' => self::details()];
            return $info;
        });
        add_action('admin_notices', [self::class, 'notice']);
    }

    /**
     * Prints on the screens of the dashboard outside this plugin that the emails fail because of the setup, the sign-in or the
     * connection. Alerts by email may take the same way and not arrive.
     */
    public static function notice(): void
    {
        if (
            !Settings::enabled() ||
            SiteCopy::held() ||
            !current_user_can(Settings::capability()) ||
            Admin::current() !== ''
        ) {
            return;
        }
        $failing = self::failing(Log::latest());
        if (!in_array($failing['failure'] ?? '', self::OUTAGES, true)) {
            return;
        }
        ?>
        <div class="notice notice-error">
            <p>
                <strong>Mail by Schönfelder EDV:</strong>
                <?php /* translators: %s: what went wrong, for example “Sign-in failed”. */ echo esc_html(sprintf(__('Emails from this website are failing at the moment (%s).', 's-edv-mail'), Log::status_label($failing['failure']))); ?>
                <?php esc_html_e('Once the problem is fixed, send a test email. This notice then disappears.', 's-edv-mail'); ?>
            </p>
            <p><a class="button" href="<?php echo esc_url($failing['url']); ?>"><?php echo esc_html($failing['label']); ?></a></p>
        </div>
        <?php
    }

    /**
     * Settings for the information of Site Health, which people pass on when they ask for help. No addresses, no sign-in details.
     */
    private static function details(): array
    {
        $settings = Settings::get();
        $smtp = Settings::mailer() === Settings::SMTP;
        $sending = match (true) {
            !Settings::enabled() => __('Off', 's-edv-mail'),
            !Settings::ready() => Log::status_label('configuration'),
            default => __('On', 's-edv-mail'),
        };
        $values = [
            'version' => ['Version', VERSION],
            'sending' => [__('Sending', 's-edv-mail'), $sending],
            'method' => [__('Sending method', 's-edv-mail'), Settings::mailer()],
            'port' => [
                __('Port and encryption', 's-edv-mail'),
                $smtp ? $settings['port'] . ', ' . $settings['encryption'] : '-',
            ],
            'connections' => [__('Additional connections', 's-edv-mail'), (string) count(Connections::named())],
            'waiting' => [__('Waiting', 's-edv-mail'), (string) Queue::waiting()],
        ];
        return array_map(static fn(array $value): array => ['label' => $value[0], 'value' => $value[1]], $values);
    }

    /**
     * Link that opens a prepared email to the developer in the mail program of the user, so it also works while the website
     * cannot send. It holds versions and settings without addresses or sign-in details. $failure is the result of the email it is about.
     */
    public static function report_link(string $failure = ''): string
    {
        $lines = [
            __('What did you do, and what happened instead?', 's-edv-mail'),
            '',
            '',
            '',
            __('These details help to find the cause. They contain no addresses and no sign-in details:', 's-edv-mail'),
            'WordPress: ' . get_bloginfo('version'),
            'PHP: ' . PHP_VERSION,
        ];
        foreach (self::details() as $detail) {
            $lines[] = $detail['label'] . ': ' . $detail['value'];
        }
        if ($failure !== '') {
            $lines[] = __('Result', 's-edv-mail') . ': ' . Log::status_label($failure) . ' (' . $failure . ')';
        }
        $address =
            'mailto:' .
            self::REPORTS .
            '?subject=' .
            rawurlencode('Mail by Schönfelder EDV ' . VERSION . ': ' . __('Problem report', 's-edv-mail')) .
            '&body=' .
            rawurlencode(implode("\r\n", $lines));
        return '<a href="' . esc_url($address) . '">' . esc_html__('Report a problem', 's-edv-mail') . '</a>';
    }

    /**
     * Label and address of the link that explains an entry of the email log.
     */
    private static function reason(array $entry): array
    {
        return [
            'label' => __('Show the reason', 's-edv-mail'),
            'url' => admin_url('admin.php?page=s-edv-mail-log&entry=' . (int) $entry['id']),
        ];
    }

    /**
     * The part of delivery() for an incomplete setup and for $last, the entry from Log::latest(), if that email failed. The key
     * failure is the category. Empty if neither applies.
     */
    private static function failing(?array $last): array
    {
        // Without a complete setup every email is refused, whatever the log says.
        if (Settings::enabled() && !Settings::ready()) {
            return [
                'state' => 'bad',
                'failure' => 'configuration',
                'text' => Log::status_label('configuration'),
                'label' => __('Change the setup', 's-edv-mail'),
                'url' => admin_url('admin.php?page=s-edv-mail-setup'),
            ];
        }
        if ($last === null || in_array($last['resent'], ['sent', 'queued'], true)) {
            return [];
        }
        // A refused recipient says nothing about the sending itself, that email only counts as not sent.
        if (in_array($last['failure'], ['', 'recipient'], true)) {
            return [];
        }
        return [
            'state' => in_array($last['failure'], Log::UNCLEAR, true) ? 'warn' : 'bad',
            'failure' => $last['failure'],
            /* translators: %s: result of the last email, for example “Sign-in failed”. */
            'text' => sprintf(__('Last email: %s', 's-edv-mail'), Log::status_label($last['failure'])),
        ] + self::reason($last);
    }

    /**
     * How the sending goes while it is on: state (good, new until the main connection has an accepted email since its last
     * change, warn or bad), a sentence, and for a problem the label and address of a link to it, for a failed last email also its
     * category in failure. One accepted email does not hide the ones that failed before it.
     */
    public static function delivery(): array
    {
        $last = Log::latest();
        $failing = self::failing($last);
        if (Settings::ready() && SiteCopy::held()) {
            return [
                'state' => 'warn',
                'text' =>
                    SiteCopy::state() === 'copy'
                        ? __('Marked as a test copy, emails are stopped', 's-edv-mail')
                        : __('Emails are held back, possible test copy', 's-edv-mail'),
            ];
        }
        if ($failing !== []) {
            return $failing;
        }
        $postponed = Queue::postponed();
        if ($postponed > 0) {
            return [
                'state' => 'warn',
                'text' => sprintf(
                    /* translators: %s: number of emails. */
                    _n('%s email waits for another attempt', '%s emails wait for another attempt', $postponed, 's-edv-mail'),
                    number_format_i18n($postponed),
                ),
            ];
        }
        if ($last !== null && $last['fallback']) {
            return [
                'state' => 'warn',
                'text' => __('The last email went through the backup connection', 's-edv-mail'),
            ] + self::reason($last);
        }
        $failed = Log::open_failures(self::DAYS);
        if ($failed > 0) {
            return [
                'state' => 'warn',
                'text' => sprintf(
                    /* translators: %s: number of emails. */
                    _n('%s email of the last 7 days was not sent', '%s emails of the last 7 days were not sent', $failed, 's-edv-mail'),
                    number_format_i18n($failed),
                ),
                'label' => __('Show failed emails', 's-edv-mail'),
                'url' => admin_url('admin.php?page=s-edv-mail-log&status=open&days=' . self::DAYS),
            ];
        }
        // Without $last the log only knows tests of additional connections.
        if ($last === null || Log::last_accepted(Settings::get()['way_since']) === '') {
            return [
                'state' => 'new',
                'text' => __('Since its setup, the main connection has no accepted email in the log yet.', 's-edv-mail'),
            ];
        }
        return ['state' => 'good', 'text' => __('This website sends its emails', 's-edv-mail')];
    }

    /**
     * Other active plugins that also take over the mail delivery, their names by plugin file.
     */
    public static function rivals(): array
    {
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        return array_intersect_key(self::RIVALS, array_flip($active));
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
        if (
            $core !== false &&
            function_exists('wp_mail') &&
            realpath((string) (new \ReflectionFunction('wp_mail'))->getFileName()) !== $core
        ) {
            return true;
        }
        $noted = get_option(Transport::STEPPED_ASIDE);
        if ($noted === false) {
            return false;
        }
        $mailer = is_array($noted) ? (string) ($noted['mailer'] ?? '') : '';
        // Only a valid class name reaches the autoloaders of other plugins.
        $valid = (bool) preg_match(
            '/^\\\\?[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*(?:\\\\[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*)*$/',
            $mailer,
        );
        if ($valid && (int) ($noted['time'] ?? 0) > time() - DAY_IN_SECONDS && class_exists($mailer)) {
            return true;
        }
        delete_option(Transport::STEPPED_ASIDE);
        return false;
    }

    /**
     * Problems that keep emails from being sent, logged or reported. The one about other mail plugins has the key
     * rivals, the one about a changed encryption key the key renew.
     */
    public static function problems(): array
    {
        $problems = [];
        $rivals = self::rivals();
        if ($rivals) {
            $problems['rivals'] = sprintf(
                /* translators: %s: list of plugin names. */
                __('Another mail plugin is active: %s. Only one plugin should send emails. Deactivate the other one.', 's-edv-mail'),
                implode(', ', $rivals),
            );
        }
        $unreadable = Vault::key_invalid() ? [] : Vault::unreadable();
        $stopped = Settings::enabled() && !Settings::ready();
        if ($stopped && !in_array('main', $unreadable, true)) {
            $problems[] = __('Sending is turned on, but the connection is incomplete. Emails fail until the sending method, sender address and sign-in details are complete.', 's-edv-mail');
        }
        if (Vault::key_invalid()) {
            $problems[] = __('S_EDV_MAIL_KEY in wp-config.php is not a valid encryption key. It must be 32 random bytes in base64 notation. Until it is corrected, passwords and email content cannot be stored or read.', 's-edv-mail');
        } elseif (Vault::key_in_database()) {
            $problems[] = __('The WordPress keys of this website are stored in the database and not in wp-config.php. A copy of the database is then enough to read saved passwords and archived emails. Set the WordPress keys and salts, or S_EDV_MAIL_KEY, in wp-config.php.', 's-edv-mail');
        }
        if (Settings::password_unused()) {
            $problems[] = __('S_EDV_MAIL_PASSWORD in wp-config.php is not used. It is only sent to the server named by S_EDV_MAIL_HOST in wp-config.php or by the network defaults. Emails fail until the server matches or a password is saved.', 's-edv-mail');
        }
        if (Settings::api_key_unused()) {
            $problems[] = __('S_EDV_MAIL_API_KEY in wp-config.php is not used. On this website it is only sent to the mail service named by S_EDV_MAIL_API_SERVICE in wp-config.php. Without a matching service the saved key counts, and if no key is saved, emails fail.', 's-edv-mail');
        }
        if (!$rivals && self::mailer_replaced()) {
            $problems[] = __('Another plugin has replaced the mailer of WordPress. Emails that go through it are not sent or logged by Mail by Schönfelder EDV. Deactivate the other mail plugin.', 's-edv-mail');
        }
        $settings = Settings::get();
        if (
            Settings::enabled() &&
            Settings::mailer() === Settings::SMTP &&
            $settings['encryption'] === 'none' &&
            !Host::loopback((string) $settings['host'])
        ) {
            $problems[] = __('Emails travel to the SMTP server without encryption. Use this only for a mail relay inside your own network.', 's-edv-mail');
        }
        if ($unreadable) {
            $places = [
                'main' => __('Setup', 's-edv-mail'),
                'connections' => __('Connections (expert view)', 's-edv-mail'),
                'alerts' => __('Alerts', 's-edv-mail'),
            ];
            $problems['renew'] =
                sprintf(
                    /* translators: %s: names of the tabs with affected passwords. */
                    __('The encryption key of this website has changed. This happens when a backup is restored to another website or the keys in wp-config.php are replaced. Saved passwords, API keys and other sign-in details can no longer be read: %s.', 's-edv-mail'),
                    implode(', ', array_intersect_key($places, array_flip($unreadable))),
                ) .
                ' ' .
                ($stopped && in_array('main', $unreadable, true)
                    ? __('Emails fail until you enter them again.', 's-edv-mail')
                    : __('Enter them again, then everything works as before.', 's-edv-mail'));
        }
        // A connection whose password cannot be read comes back with it.
        $alert_problem = array_diff($unreadable, ['alerts']) === [] ? Alerts::connection_problem() : '';
        if ($alert_problem !== '') {
            $problems[] = $alert_problem;
        }
        $unusable = Settings::unusable_constants();
        if ($unusable) {
            $problems[] = sprintf(
                /* translators: %s: names of constants in wp-config.php. */
                __('The value of these constants in wp-config.php cannot be used: %s. Check the spelling and put the value in quotation marks. S_EDV_MAIL_HOST takes only the name of the server, S_EDV_MAIL_API_SERVICE the short name of a mail service such as brevo.', 's-edv-mail'),
                implode(', ', $unusable),
            );
        }
        if ((int) get_option(Lifecycle::SCHEMA) !== Lifecycle::VERSION) {
            $problems[] = __('The database tables could not be created or updated. Check the permissions of the database user.', 's-edv-mail');
        }
        if (get_option(Log::STORAGE_ERROR)) {
            $problems[] = __('The email log reported a database error. Entries can be missing or deleted late.', 's-edv-mail');
        }
        if (get_option(Queue::STORAGE_ERROR)) {
            $problems[] = __('The queue could not store an email. Emails are sent at once as long as the send limit allows it. Check the database.', 's-edv-mail');
        }
        $retention = Transport::active() ? Queue::retention_warning() : '';
        if ($retention !== '') {
            $problems[] = $retention;
        }
        $waiting = Settings::enabled() ? 0 : Queue::waiting();
        if ($waiting > 0) {
            $problems[] = sprintf(
                /* translators: %s: number of emails. */
                _n('Sending is off, but %s email still waits in the queue. It is only sent when sending is turned on again, and it is dropped when it has waited too long.', 'Sending is off, but %s emails still wait in the queue. They are only sent when sending is turned on again, and they are dropped when they have waited too long.', $waiting, 's-edv-mail'),
                number_format_i18n($waiting),
            );
        }
        $postponed = Transport::active() ? Queue::postponed() : 0;
        if ($postponed > 0) {
            $problems[] = sprintf(
                /* translators: %s: number of emails. */
                _n('The mail server or mail service could not be reached, or it refused the email for now. %s email waits in the queue for another attempt.', 'The mail server or mail service could not be reached, or it refused the emails for now. %s emails wait in the queue for another attempt.', $postponed, 's-edv-mail'),
                number_format_i18n($postponed),
            );
        }
        if (!wp_next_scheduled(CRON)) {
            $problems[] = __('The background task is not scheduled. Deactivate and activate the plugin to restore it.', 's-edv-mail');
        } elseif (
            (int) get_option(Lifecycle::HEARTBEAT) < time() - HOUR_IN_SECONDS &&
            ((defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) || Queue::waiting() > 0)
        ) {
            $problems[] = __('The background task has not run for more than an hour. Check the system cron of this website.', 's-edv-mail');
        }
        return $problems;
    }

    /**
     * Result for the Site Health screen. The latest failure of the last 24 hours is explained with the steps to take.
     */
    public static function site_status(): array
    {
        $copy = SiteCopy::state() === 'copy' ? SiteCopy::text() : '';
        $problems = Settings::enabled() ? array_merge(array_filter([SiteCopy::text()]), self::problems()) : [];
        $failure = Settings::enabled() ? Log::last_failure() : null;
        $result = [
            'label' => __('Emails are sent with Mail by Schönfelder EDV', 's-edv-mail'),
            'status' => 'good',
            'badge' => ['label' => __('Email', 's-edv-mail'), 'color' => 'blue'],
            'description' =>
                '<p>' .
                esc_html__('Mail by Schönfelder EDV hands the emails of this website to your mail server or mail service and keeps a log.', 's-edv-mail') .
                '</p>',
            'actions' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=s-edv-mail')),
                esc_html__('Open Mail by Schönfelder EDV', 's-edv-mail'),
            ),
            'test' => 's_edv_mail',
        ];
        if (!Settings::enabled()) {
            $result['status'] = 'recommended';
            $result['label'] = __('Mail by Schönfelder EDV is installed but sending is turned off', 's-edv-mail');
            $result['description'] =
                '<p>' .
                esc_html(
                    $copy !== ''
                        ? $copy
                        : __('This plugin does not send or log any emails at the moment. Set up a sending method and turn on sending.', 's-edv-mail'),
                ) .
                '</p>';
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
            $result['description'] .=
                '<p><strong>' .
                esc_html($help['title']) .
                '</strong></p><p>' .
                esc_html($help['text']) .
                '</p><ol><li>' .
                implode('</li><li>', array_map('esc_html', $help['steps'])) .
                '</li></ol>';
            $result['actions'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=s-edv-mail-log&entry=' . (int) $failure['id'])),
                esc_html__('Open the failed email in the log', 's-edv-mail'),
            );
        }
        return $result;
    }
}
