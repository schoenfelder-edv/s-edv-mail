<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Hooks into wp_mail(): takes over sending, logs the result and mutes selected core notifications.
 */
final class Transport
{
    public const STEPPED_ASIDE = 's_edv_mail_stepped_aside';

    /**
     * Core functions whose emails carry reset links or keys. Their text is never archived, and they skip
     * queue and send limit unless a visitor caused them by registering.
     */
    private const SENSITIVE = [
        'retrieve_password', 'wp_new_user_notification', 'wp_send_user_request', 'send_recovery_mode_email',
        'send_confirmation_on_profile_email', 'update_option_new_admin_email', 'update_network_option_new_admin_email',
        'wpmu_signup_user_notification', 'wpmu_signup_blog_notification', 'wpmu_welcome_notification',
        'wpmu_welcome_user_notification', 'wp_privacy_send_personal_data_export_email',
    ];

    /**
     * Core functions that send an email because a visitor wrote a comment or registered in a network. Such emails wait
     * behind the other emails of the website, so many of them cannot hold up the emails of a shop.
     */
    private const VISITOR = ['wp_notify_moderator', 'wp_notify_postauthor', 'newuser_notify_siteadmin', 'newblog_notify_siteadmin'];

    /**
     * Core screens that send such an email outside of a function.
     */
    private const SENSITIVE_FILES = ['wp-admin/user-new.php', 'wp-admin/ms-delete-site.php'];

    /**
     * Links of WordPress core, WooCommerce and Germanized for WooCommerce that sign in, confirm or hand out private data.
     * An email that carries one is never archived either, whoever sends it. Other plugins are recognised by the names of
     * the values in their links. A bare token= is not enough, newsletters use it to unsubscribe. The link of Germanized is known by the time
     * in front of its key, because WordPress itself uses activate=true on the plugins screen.
     */
    private const SENSITIVE_LINK = '~[?&;](?:action=(?:rp|resetpass|newaccount|confirmaction|enter_recovery_mode)|adminhash=|network_admin_hash=|newuseremail=|activate=\d+(?:%3A|:))'
        . '|[?&;](?:[a-z0-9]+[_-])*(?:(?:reset|login|signin|auth|access|magic|activation|confirm(?:ation)?|verif(?:y|ication))[_-](?:[a-z0-9]+[_-])*(?:token|key|code)|otp)=[^\s&"\'<>]{6,}'
        . '|[?&;]key=(?!wc_order_)[^\s&"\'<>]+&(?:amp;|#0?38;)?(?:id|login)='
        . '|wp-activate\.php\?key=|/newbloguser/|ms-delete-site\.php\?h=|/wp-personal-data-exports/~i';

    /**
     * Classification and origin of the message that is on its way through wp_mail().
     */
    private static array $message = ['sensitive' => true, 'urgent' => false, 'visitor' => false, 'source' => '', 'former' => [], 'raised' => [], 'test' => false, 'queued' => false];

    /**
     * True while WordPress sends the notice about a new registration to the administrator. That notice waits like the
     * comment emails, whatever its text: a visitor can write a link into the email address. The welcome email to the
     * new user stays urgent.
     */
    private static bool $registration_notice = false;

    /**
     * True while WordPress tells a user about a changed password, false for the notice about a changed address.
     */
    private static bool $password_notice = false;

    /**
     * Hooks the plugin into the sending of WordPress and turns off the notifications that are muted in the options.
     */
    public static function register(): void
    {
        add_filter('pre_wp_mail', [self::class, 'intercept'], PHP_INT_MAX, 2);
        add_filter('wp_mail_from', [self::class, 'from'], PHP_INT_MAX);
        add_filter('wp_mail_from_name', [self::class, 'from_name'], PHP_INT_MAX);
        add_action('phpmailer_init', [Payload::class, 'attach'], PHP_INT_MAX - 1);
        add_action('phpmailer_init', [self::class, 'configure'], PHP_INT_MAX);
        add_action('wp_mail_succeeded', [self::class, 'succeeded'], PHP_INT_MIN);
        add_action('wp_mail_failed', [self::class, 'failed'], PHP_INT_MIN);
        add_action('template_redirect', [Tracking::class, 'endpoint'], 0);
        add_action('s_edv_mail_tracking_withdrawn', [Tracking::class, 'withdrawn']);
        add_action('rest_api_init', [Delivery::class, 'register_route']);
        // WordPress and WooCommerce tell the administrator that a user has set a new password. The user is told either way.
        add_action('after_password_reset', static function (): void {
            if (Settings::get()['mute_password_change']) {
                remove_action('after_password_reset', 'wp_password_change_notification');
            }
        }, 0);
        add_filter('woocommerce_disable_password_change_notification', static fn($disabled) => $disabled || Settings::get()['mute_password_change']);
        add_filter('wp_new_user_notification_email_admin', [self::class, 'registration_notice'], PHP_INT_MAX);
        add_filter('password_change_email', [self::class, 'user_notice']);
        add_filter('email_change_email', [self::class, 'user_notice']);

        foreach ([
            'notify_post_author' => 'mute_comment_author',
            'notify_moderator' => 'mute_comment_moderator',
            'wp_send_new_user_notification_to_admin' => 'mute_new_user_admin',
        ] as $hook => $setting) {
            add_filter($hook, static fn($send) => $send && !Settings::get()[$setting]);
        }
        foreach ([
            'auto_plugin_update_send_email' => 'mute_plugin_updates',
            'auto_theme_update_send_email' => 'mute_theme_updates',
        ] as $hook => $setting) {
            add_filter($hook, static fn($send, $results = null) => $send && !(Settings::get()[$setting] && self::updated($results)), 10, 2);
        }
        add_filter(
            'auto_core_update_send_email',
            static fn($send, $type) => $send && ($type !== 'success' || !Settings::get()['mute_core_updates']),
            10,
            2
        );
    }

    /**
     * True if emails go out through the plugin: sending is turned on and completely set up.
     */
    public static function active(): bool
    {
        return Settings::enabled() && Settings::ready();
    }

    /**
     * An update notice is only muted if every update in it worked. Failed updates are always reported.
     */
    private static function updated($results): bool
    {
        if (!is_array($results) || $results === []) {
            return false;
        }
        foreach ($results as $item) {
            if (!is_object($item) || ($item->result ?? null) !== true) {
                return false;
            }
        }
        return true;
    }

    /**
     * Decides before wp_mail() runs whether the message is sent now, queued or refused. Null lets wp_mail() go on, true
     * stands for a queued and false for a refused email. A marked test copy is protected even while sending through the plugin
     * is off, because WordPress would write to the real customers then. Prepares the shared mailer for the message, and notes in an option
     * when the mailer of another plugin is in the way.
     */
    public static function intercept($result, $mail)
    {
        global $phpmailer;
        // The mailer is shared by all emails of a request, also across the websites of a network.
        // Nothing of an earlier message may be left in it when this one is not handled here.
        if ($phpmailer instanceof Mailer) {
            $phpmailer->s_edv_mail_handling = false;
            $phpmailer->s_edv_mail_release();
        }
        $copy = SiteCopy::state() === 'copy';
        if ($result !== null || !is_array($mail) || (!Settings::enabled() && !$copy)) {
            self::$registration_notice = false;
            return $result;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- finds the plugin or theme that sends the email.
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24);
        $carried = Payload::carried($mail);
        $functions = array_column($trace, 'function');
        // From inside wp_mail() other plugins can send an email of their own or the notice again. Those wait too and leave the mark for the notice.
        $position = array_search('wp_new_user_notification', $functions, true);
        $registration = self::$registration_notice && $position !== false;
        self::$registration_notice = $registration && count(array_keys(array_slice($functions, 0, (int) $position), 'wp_mail', true)) > 1;
        // The classification is made first and travels with the message, so it also holds for emails that fail before the mailer exists.
        self::$message = [
            'urgent' => !$registration && self::urgent($trace, $mail),
            'visitor' => $registration || array_intersect($functions, self::VISITOR) !== [],
            'source' => $carried['source'] !== '' ? $carried['source'] : self::source($trace),
            'former' => $carried['former'],
            'raised' => $carried['raised'],
            'test' => $carried['test'],
            'queued' => $carried['direct'] && !$carried['test'],
        ];
        self::$message['sensitive'] = self::$message['urgent'] || self::private_link($mail);
        if ($copy && !$carried['test'] && !self::recovery($trace, $mail)) {
            // The text can belong to a real customer, so a copy does not archive it either.
            self::$message['sensitive'] = true;
            return Queue::hold($mail, self::$message);
        }
        if (!Settings::enabled()) {
            return $result;
        }
        if (!Settings::ready()) {
            return Queue::refuse('s_edv_mail_config', __('The sending method is not completely set up.', 's-edv-mail'), $mail);
        }
        if (!self::$message['urgent'] && !$carried['test']) {
            if (Blocked::all($mail)) {
                return Queue::refuse('s_edv_mail_blocked', __('The recipient is blocked, because a mail service has reported that the address does not exist. The email was not sent.', 's-edv-mail'), $mail);
            }
            // Before the mailer is checked, so an email of a copy does not leave through another plugin either.
            if (SiteCopy::held()) {
                return Queue::hold($mail, self::$message);
            }
        }
        if (!Connections::ensure_mailer()) {
            // The class of the other mailer is noted, so the notice can end as soon as that plugin is no longer loaded.
            $noted = get_option(self::STEPPED_ASIDE);
            if (!is_array($noted) || (int) ($noted['time'] ?? 0) < time() - HOUR_IN_SECONDS) {
                update_option(self::STEPPED_ASIDE, ['time' => time(), 'mailer' => get_class($phpmailer)], false);
            }
            return $result;
        }
        if (get_option(self::STEPPED_ASIDE) !== false) {
            delete_option(self::STEPPED_ASIDE);
        }
        $phpmailer->s_edv_mail_reset();
        $phpmailer->s_edv_mail_sensitive = self::$message['sensitive'];
        $phpmailer->s_edv_mail_source = self::$message['source'];
        $phpmailer->s_edv_mail_former = self::$message['former'];
        $phpmailer->s_edv_mail_raised = self::$message['raised'];
        $phpmailer->s_edv_mail_test = $carried['test'];
        // Only the queue sends past the send limit without being a test.
        $phpmailer->s_edv_mail_queued = self::$message['queued'];

        $decision = Queue::intercept($mail, self::$message, $carried['direct']);
        $phpmailer->s_edv_mail_bucket = $decision === null && !$carried['direct'] ? Queue::bucket() : 0;
        $phpmailer->s_edv_mail_handling = $decision === null;
        return $decision;
    }

    /**
     * Marks the next email of WordPress as the notice about a new registration. Its text and recipients do not count,
     * because other plugins may still change them.
     */
    public static function registration_notice($email)
    {
        self::$registration_notice = true;
        return $email;
    }

    /**
     * Notes which of its two notices to a user WordPress sends next. The one about a changed address waits like other emails:
     * whoever makes the addresses on a test copy unrecognizable would otherwise write to every real customer.
     */
    public static function user_notice($email)
    {
        self::$password_notice = current_filter() === 'password_change_email';
        return $email;
    }

    /**
     * True for emails with reset links, keys or sign-in data, known by the core function or screen that sends
     * them or because another plugin marks its own email through the filter. They skip queue and send limit.
     * The text of the email does not count here: a visitor can write such a link into a contact form.
     */
    private static function urgent(array $trace, array $mail): bool
    {
        $functions = array_column($trace, 'function');
        if (array_intersect($functions, self::SENSITIVE)) {
            return true;
        }
        // Tells users that their password has changed. Emails other plugins send at that moment do not count.
        if (self::$password_notice && ($functions[(int) array_search('wp_mail', $functions, true) + 1] ?? '') === 'wp_update_user') {
            return true;
        }
        foreach ($trace as $frame) {
            if (($frame['function'] ?? '') !== 'wp_mail' || !isset($frame['file'])) {
                continue;
            }
            $file = wp_normalize_path($frame['file']);
            foreach (self::SENSITIVE_FILES as $screen) {
                if (str_ends_with($file, '/' . $screen)) {
                    return true;
                }
            }
        }
        return (bool) apply_filters('s_edv_mail_sensitive_mail', false, $mail);
    }

    /**
     * True for the email of WordPress for a new password if it only reaches people who manage the plugin.
     */
    private static function recovery(array $trace, array $mail): bool
    {
        $to = Log::addresses($mail['to'] ?? []);
        // Only the function of WordPress counts, not a method of the same name in another plugin.
        $core = array_filter($trace, static fn(array $frame): bool => ($frame['function'] ?? '') === 'retrieve_password' && !isset($frame['class']));
        if ($core === [] || $to === [] || Log::header_addresses($mail, 'Cc') !== [] || Log::header_addresses($mail, 'Bcc') !== []) {
            return false;
        }
        foreach ($to as $address) {
            $user = get_user_by('email', $address);
            if (!$user || !user_can($user, Settings::capability())) {
                return false;
            }
        }
        return true;
    }

    /**
     * True if the text, the subject or a header of an email carries a link that signs in, confirms or hands out private data,
     * or the subject a one-time code.
     */
    public static function private_link(array $mail): bool
    {
        $subject = Settings::readable((string) ($mail['subject'] ?? ''));
        $texts = [$mail['message'] ?? '', $subject];
        foreach (Payload::header_lines($mail['headers'] ?? []) as $name => $line) {
            // The link to unsubscribe from a newsletter carries a key as well, but signs nobody in.
            if (is_string($line) && !str_starts_with(strtolower(is_string($name) ? $name : $line), 'list-unsubscribe')) {
                $texts[] = $line;
            }
        }
        return Settings::mask($subject) !== $subject || preg_match(self::SENSITIVE_LINK, implode("\n", array_filter($texts, 'is_string'))) !== 0;
    }

    /**
     * Name of the plugin or theme folder that called wp_mail(), or of the file if a plugin has no folder.
     */
    private static function source(array $trace): string
    {
        foreach ($trace as $frame) {
            if (($frame['function'] ?? '') !== 'wp_mail' || !isset($frame['file'])) {
                continue;
            }
            // WordPress knows the real folders behind linked plugins.
            $relative = plugin_basename($frame['file']);
            $location = wp_normalize_path($frame['file']);
            $themes = trailingslashit(wp_normalize_path(get_theme_root()));
            if ($relative === trim($location, '/')) {
                $relative = str_starts_with($location, $themes) ? substr($location, strlen($themes)) : '';
            }
            if ($relative !== '') {
                return str_contains($relative, '/') ? (string) strtok($relative, '/') : basename($relative, '.php');
            }
            return 'WordPress';
        }
        return '';
    }

    /**
     * True if nobody chose a sender. WordPress then uses its own address, which begins with wordpress@.
     */
    private static function default_sender(string $from): bool
    {
        return $from === '' || str_starts_with(strtolower($from), 'wordpress@');
    }

    /**
     * Sender address for the filter of WordPress. An address chosen by another plugin stays unless the settings
     * replace it.
     */
    public static function from($from)
    {
        $settings = Settings::get();
        return self::active() && ($settings['force_from'] || self::default_sender((string) $from)) ? $settings['from'] : $from;
    }

    /**
     * Sender name for the filter of WordPress. A name chosen by another plugin stays unless the settings replace it.
     */
    public static function from_name($name)
    {
        $settings = Settings::get();
        return self::active() && ($settings['force_from_name'] || $name === 'WordPress' || $name === '') ? $settings['from_name'] : $name;
    }

    /**
     * Prepares the mailer for a message that intercept() has taken over. A mailer of another plugin is left alone.
     */
    public static function configure($mailer): void
    {
        if (!$mailer instanceof Mailer || !$mailer->s_edv_mail_handling) {
            return;
        }
        if (!self::$message['urgent'] && !$mailer->s_edv_mail_test) {
            $mailer->s_edv_mail_leave_out_blocked();
        }
        $mailer->s_edv_mail_from = (string) $mailer->From;
        $mailer->s_edv_mail_from_name = (string) $mailer->FromName;
        Connections::configure($mailer);
        $mailer->s_edv_mail_configured = true;
        $mailer->s_edv_mail_original_body = (string) $mailer->Body;
        Tracking::decorate($mailer);
    }

    /**
     * Records an accepted email in the log and takes its connection out of the mailer.
     */
    public static function succeeded($mail): void
    {
        global $phpmailer;
        if (!$phpmailer instanceof Mailer || !$phpmailer->s_edv_mail_handling || !$phpmailer->s_edv_mail_configured) {
            return;
        }
        $phpmailer->s_edv_mail_handling = false;
        Log::record((array) $mail, '', $phpmailer);
        $phpmailer->s_edv_mail_release();
    }

    /**
     * Records a failed email in the log, unless the queue tries it again later.
     */
    public static function failed($error): void
    {
        global $phpmailer;
        if (!$error instanceof \WP_Error) {
            return;
        }
        $data = (array) $error->get_error_data();
        if (isset(Log::OWN_FAILURES[$error->get_error_code()])) {
            if (self::$message['queued']) {
                Queue::refused_unsent();
            }
            Log::record($data, Log::failure_category($error), null, self::$message);
            return;
        }
        if (!$phpmailer instanceof Mailer || !$phpmailer->s_edv_mail_handling) {
            return;
        }
        $phpmailer->s_edv_mail_handling = false;
        $failure = Log::failure_category($error, $phpmailer);
        Queue::settle($phpmailer, $failure);
        if (Queue::postpone($phpmailer, $failure)) {
            $phpmailer->s_edv_mail_release();
            return;
        }
        $configured = $phpmailer->s_edv_mail_configured ? $phpmailer : null;
        Log::record($data, $failure, $configured, [
            'sensitive' => $phpmailer->s_edv_mail_sensitive,
            'source' => $phpmailer->s_edv_mail_source,
            'former' => $phpmailer->s_edv_mail_former,
            'raised' => $phpmailer->s_edv_mail_raised,
            'test' => $phpmailer->s_edv_mail_test,
        ]);
        $phpmailer->s_edv_mail_release();
    }
}
