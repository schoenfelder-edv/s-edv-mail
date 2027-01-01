<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Handles every form of the settings screens. Each handler checks permission and nonce first. Only the return from the
 * sign-in with Google or Microsoft has no nonce, it is checked by its state value and a cookie.
 */
final class Actions
{
    public const TOKEN_ONCE = 's_edv_mail_token_once_';
    public const TEST_TO = 's_edv_mail_test_to_';
    public const TRIED = 's_edv_mail_tried_';
    public const REFUSED = 's_edv_mail_refused_';
    public const TESTED = 's_edv_mail_tested_';
    public const BACKUP = 's_edv_mail_backup_';
    public const TYPED = 's_edv_mail_typed_';
    public const CARE = 's_edv_mail_care_';

    private const BULK_RESEND_LIMIT = 10;

    /**
     * Passwords, keys and tokens. They only lose control characters and never come back into a form.
     */
    private const SECRETS = [
        ...Connections::SECRETS,
        'oauth_client_secret',
        'webhook_token',
        'sms_token',
        'telegram_token',
    ];

    /**
     * Hooks the form handlers into admin-post.php and the network form into the network dashboard.
     */
    public static function register(): void
    {
        foreach (
            [
                'save',
                'test_mail',
                'test_alert',
                'oauth',
                'oauth_return',
                'entry',
                'bulk',
                'csv',
                'token',
                'export',
                'import',
                'site',
                'release',
                'dns',
                'takeover',
                'view',
                'detect',
                'backup',
                'route',
                'rivals',
                'clear',
                'renew',
            ] as $action
        ) {
            add_action('admin_post_s_edv_mail_' . $action, [self::class, $action]);
        }
        add_action('network_admin_edit_s_edv_mail_network', [self::class, 'network']);
    }

    /**
     * Ends the request unless the user may manage the plugin and the nonce of the form is valid.
     */
    private static function guard(string $nonce): void
    {
        Admin::authorize();
        check_admin_referer($nonce);
    }

    /**
     * A single line of text from the submitted form, or an empty string if the field is missing.
     */
    private static function text(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every handler verifies its nonce, entry() needs two of these values to build it.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }

    /**
     * A group of submitted fields, each sanitized by its kind. The class that stores them also validates every value.
     */
    private static function fields(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every handler verifies its nonce first, sanitize() cleans every field.
        return isset($_POST[$key]) && is_array($_POST[$key]) ? self::sanitize(wp_unslash($_POST[$key])) : [];
    }

    /**
     * Removes markup and control characters from every field, also from the groups inside. Secrets only lose control characters,
     * and so do the texts of routing rules, because a rule can look for markup in the message. Only names of senders and
     * connections go through sanitize_text_field(). It deletes text in angle brackets and a percent sign with two hexadecimal
     * digits after it, which would turn an invalid address or number into another one.
     */
    private static function sanitize(array $fields): array
    {
        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                $fields[$name] = self::sanitize($value);
                continue;
            }
            $line = Settings::clean_line($value);
            $fields[$name] = match (true) {
                in_array($name, self::SECRETS, true) => Settings::secret($value),
                $name === 'pattern' => $line,
                in_array($name, ['label', 'from_name'], true) => sanitize_text_field($line),
                // A sign-in name can contain a bracket. Only one that would open a tag is removed, with its counterpart.
                $name === 'username' => preg_replace('~<+([a-z/!?][^<>]*)>?~i', '$1', $line),
                // A copied address can stand in brackets. Any other bracket is replaced, so that the value is refused.
                default => strtr(preg_replace('/^<([^<>\s][^<>]*)>$/', '$1', $line), '<>', '[]'),
            };
        }
        return $fields;
    }

    /**
     * The passphrase of a settings file is used as typed, so it is read without the changes sanitize_text_field() makes.
     */
    private static function passphrase(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by guard(), the value is only used to derive a key.
        $typed = wp_unslash($_POST['passphrase'] ?? '');
        return is_string($typed) ? Settings::secret($typed) : '';
    }

    /**
     * Redirects to a screen of the plugin and ends the request.
     */
    private static function back(string $page, array $args = [], string $anchor = ''): void
    {
        Flash::show_on(Admin::url($page, $args) . ($anchor !== '' ? '#' . $anchor : ''));
    }

    /**
     * Returns to the screen a form was used on, with what was open there according to Admin::position(). An unknown screen leads
     * to the first one. $anchor names the element to go on from.
     */
    private static function back_to_position(string $anchor = ''): void
    {
        $page = sanitize_key(self::text('page'));
        self::back(
            isset(Admin::pages()[$page]) ? $page : Admin::OVERVIEW,
            Admin::position(static fn(string $key): string => self::text($key)),
            $anchor,
        );
    }

    /**
     * Stores the chosen view and returns to the screen the switch was used on. From a screen that only the expert view shows,
     * the simple view leads to the overview. The setup of the expert view has no steps, so the test email and the
     * question about alerts continue on the overview.
     */
    public static function view(): void
    {
        self::guard('s_edv_mail_view');
        $expert = self::text('view') === 'expert';
        View::choose($expert);
        if (!$expert && isset(Admin::EXPERT[sanitize_key(self::text('page'))])) {
            Admin::notice(
                'info',
                __('Simple view: connections and reports are hidden, and their settings stay in effect.', 's-edv-mail'),
            );
            self::back(Admin::OVERVIEW);
        }
        $step = sanitize_key(self::text('step'));
        if (
            $expert &&
            self::text('page') === Admin::SETUP &&
            Transport::active() &&
            in_array($step, ['test', 'sent', 'missing', 'care'], true)
        ) {
            self::back(Admin::OVERVIEW, ['step' => $step, 'setup' => '1'], GuidePage::NOW);
        }
        self::back_to_position('s-edv-mail-view');
    }

    /**
     * Goes on to a step on the screen the form was used on. On the overview the field “setup” tells that it belongs to a setup.
     */
    private static function to_step(string $step): void
    {
        $overview = self::text('page') === Admin::OVERVIEW;
        self::back(
            $overview ? Admin::OVERVIEW : Admin::SETUP,
            array_filter([
                'step' => $step,
                'setup' => $overview ? absint(self::text('setup')) : 0,
            ]),
            GuidePage::NOW,
        );
    }

    /**
     * Goes on after a test email: with the step sent to the question whether it arrived, with the step test back to the form.
     * The overview and the simple view of the setup have both steps. The expert view of the setup keeps its form, and its
     * accepted tests lead to the question on the overview.
     */
    private static function back_to_test(string $step): void
    {
        if (self::text('page') === Admin::OVERVIEW || View::simple()) {
            self::to_step($step);
        }
        if ($step === 'sent') {
            self::back(Admin::OVERVIEW, ['step' => $step, 'setup' => '1'], GuidePage::NOW);
        }
        self::back(Admin::SETUP, [], 's-edv-mail-test');
    }

    /**
     * Saves the form named in the field “section” and shows every problem as a notice.
     */
    public static function save(): void
    {
        self::guard('s_edv_mail_save');
        $input = self::fields('s_edv_mail');
        $args = [];
        switch (self::text('section')) {
            case 'setup':
                self::setup($input);
                return;
            case 'connections':
                self::connections($input);
                return;
            case 'alerts':
                $page = Admin::ALERTS;
                $problems = Alerts::save($input);
                if (isset($input['summary_to'])) {
                    $problems = array_merge(
                        $problems,
                        Settings::save_summary(Settings::clean_line($input['summary_to'])),
                    );
                }
                break;
            case 'options':
                $page = Admin::OPTIONS;
                $problems = Settings::save_options($input);
                $days = absint(Settings::clean_line($input['retention'] ?? ''));
                if (Queue::lost_with($days) > 0) {
                    // Emails are still waiting, so the form asks for the confirmation with the time that was chosen.
                    $args = ['shorten' => $days];
                }
                break;
            case 'care':
                self::care();
                return;
            case 'off':
                $off = Settings::update(['enabled' => false]);
                Admin::notice(
                    $off ? 'info' : 'error',
                    $off ? __('Sending is off. The settings are still saved.', 's-edv-mail') : Settings::not_stored(),
                    [],
                    'test',
                );
                self::back(Admin::SETUP);
                return;
            default:
                wp_die(esc_html__('Unknown form.', 's-edv-mail'), '', ['response' => 400]);
        }
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem);
        }
        if (!$problems) {
            Admin::notice('success', __('Settings saved.', 's-edv-mail'));
        }
        self::back($page, $args);
    }

    /**
     * Stores the sending method and the sender. The short form of the simple view is completed first, and for a Google or
     * Microsoft account it leads on to the sign-in. Entries that were refused come back into the form.
     */
    private static function setup(array $input): void
    {
        $running = false;
        if (self::text('guided') !== '') {
            $running = GuidePage::running(sanitize_key(Settings::clean_line($input['provider'] ?? '')));
            $input = GuidePage::input($input);
        }
        $before = self::way();
        $mailer = Settings::clean_line($input['mailer'] ?? '');
        $problems = str_starts_with($mailer, 'saved:')
            ? Connections::promote(sanitize_key(substr($mailer, 6)), $input)
            : Settings::save_setup($input);
        if (Connections::$promoted !== []) {
            ['main' => $main, 'kept' => $kept, 'backup_off' => $backup_off, 'rules' => $rules] = Connections::$promoted;
            Admin::notice(
                'info',
                $kept === ''
                /* translators: %s: name of the new main connection. */
                    ? sprintf(__('“%s” is now the main connection.', 's-edv-mail'), $main)
                    : sprintf(
                        /* translators: 1: name of the new main connection, 2: name of the former main connection. */
                        __('“%1$s” is now the main connection. The former main connection stays as “%2$s”.', 's-edv-mail'),
                        $main,
                        $kept,
                    ),
            );
            if ($backup_off) {
                Admin::notice(
                    'info',
                    __('The backup connection is now off, because it became the main connection. Choose another one in the “Connections” tab (expert view) if you want one.', 's-edv-mail'),
                );
            }
            if ($rules > 0) {
                Admin::notice(
                    'info',
                    sprintf(
                        /* translators: 1: number of rules, 2: name of the new main connection. */
                        _n('%1$s routing rule leads to the main connection and now sends through “%2$s”. Check it in the “Connections” tab (expert view).', '%1$s routing rules lead to the main connection and now send through “%2$s”. Check them in the “Connections” tab (expert view).', $rules, 's-edv-mail'),
                        number_format_i18n($rules),
                        $main,
                    ),
                );
            }
        }
        if (!Settings::$refused) {
            delete_transient(self::TYPED . get_current_user_id());
        }
        if (Settings::$refused) {
            Admin::notice(
                'error',
                __('Nothing was saved. Correct the points below and save again. Your entries are still in the form. Only new passwords and keys have to be entered again.', 's-edv-mail'),
            );
            Flash::keep_form(get_current_user_id(), $input);
        } elseif (self::text('connect') !== '' && !Settings::ready()) {
            self::connect(!empty($input['enabled']));
        }
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem);
        }
        if ($problems) {
            self::back(Admin::SETUP);
        }
        $changed = $before !== self::way();
        if ($changed) {
            // The result of a test only counts for the settings it was sent with.
            delete_transient(self::TESTED . get_current_user_id());
        }
        self::after_setup($running, $changed);
    }

    /**
     * What decides whether an email gets through: the main connection with its sign-in, and the sender address.
     */
    private static function way(): array
    {
        return [Connections::access()[Connections::PRIMARY], Settings::get()['from']];
    }

    /**
     * Goes on after a setup without problems: to the test email while sending is on, which is where its message stands,
     * otherwise back to the setup with the reason why nothing is sent this way yet. $running tells that emails already went
     * out this way. Then a test is only needed after a change of the connection or the sender address, and it stands on the
     * overview, because this is no first setup.
     */
    private static function after_setup(bool $running, bool $changed): void
    {
        if ($running && !$changed && Transport::active()) {
            Admin::notice('success', __('Settings saved.', 's-edv-mail'));
            self::back(Admin::OVERVIEW);
        }
        $saved = Settings::get();
        if (
            Settings::mailer() === Settings::SMTP &&
            in_array([(int) $saved['port'], $saved['encryption']], [[465, 'tls'], [587, 'ssl']], true)
        ) {
            Admin::notice(
                'warning',
                __('This port and this encryption do not usually fit together: port 465 goes with SSL/TLS and port 587 with STARTTLS. If the test email arrives, your provider uses it this way and you can ignore this.', 's-edv-mail'),
                [],
                'test',
            );
        }
        if ($running && Transport::active()) {
            Admin::notice(
                'success',
                __('Settings saved. Now send a test email to check that sending works.', 's-edv-mail'),
                [],
                'test',
            );
            self::back(Admin::OVERVIEW, ['step' => 'test', 'setup' => '1'], GuidePage::NOW);
        }
        if (Transport::active()) {
            Admin::notice(
                'success',
                View::simple()
                    ? __('Settings saved.', 's-edv-mail')
                    : __('Settings saved. Now send a test email to check that sending works.', 's-edv-mail'),
                [],
                'test',
            );
            self::back_to_test('test');
        }
        Admin::notice(
            'info',
            SiteCopy::state() === 'copy'
                ? __('Settings saved.', 's-edv-mail') . ' ' . SiteCopy::text()
                : __('Settings saved. Sending is off, so WordPress still sends its emails as it does without this plugin. Turn on “Sending” to use Mail by Schönfelder EDV.', 's-edv-mail'),
        );
        self::back(Admin::SETUP);
    }

    /**
     * Stores the connections, the backup connection and the routing rules. A refused new connection comes back into its form,
     * without its password or key. After a new one was added the page opens at the test for it.
     */
    private static function connections(array $input): void
    {
        $before = Connections::stored();
        $problems = Connections::save($input);
        if (Connections::$rejected !== []) {
            set_transient(self::REFUSED . get_current_user_id(), Connections::$rejected, 5 * MINUTE_IN_SECONDS);
        }
        foreach ([...$problems, ...Connections::$hints] as $problem) {
            Admin::notice('warning', $problem);
        }
        $added = (string) array_key_first(array_diff_key(Connections::stored(), $before));
        if (!$problems && $added !== '' && Transport::active()) {
            Admin::notice(
                'success',
                sprintf(
                    /* translators: %s: name of a connection. */
                    __('Settings saved. A test email now shows whether “%s” works.', 's-edv-mail'),
                    Connections::choices()[$added],
                ),
                [],
                'route',
            );
            self::back(Admin::CONNECTIONS, ['via' => $added], 's-edv-mail-try');
        }
        if (!$problems) {
            Admin::notice('success', __('Settings saved.', 's-edv-mail'));
        }
        self::back(Admin::CONNECTIONS);
    }

    /**
     * Stores the sign-in details of one step of the assistant for a changed encryption key and goes on: to the next place, to the
     * sign-in of an account, and at the end to the test email. What is still missing keeps the step open.
     */
    public static function renew(): void
    {
        self::guard('s_edv_mail_renew');
        $place = sanitize_key(self::text('place'));
        $carried = self::text('steps');
        $account = $place === 'main' && in_array('oauth_refresh_token', Vault::unreadable_secrets()['main'], true);
        $problems = RenewPage::save($place, self::fields('s_edv_mail'));
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem, [], 'test');
        }
        $left = Vault::unreadable_secrets()[$place] ?? [];
        if ($account && $left === ['oauth_refresh_token'] && $problems === []) {
            self::connect(Settings::enabled());
        }
        if ($left !== []) {
            if ($problems === []) {
                Admin::notice(
                    'warning',
                    __('Something is still missing here. Enter it, remove it or go on without it.', 's-edv-mail'),
                    [],
                    'test',
                );
            }
            Flash::show_on(RenewPage::url($place, $carried));
        }
        // A result from before says nothing about the new sign-in details.
        delete_transient(self::TESTED . get_current_user_id());
        $next = RenewPage::next($place, $carried);
        if ($next !== '') {
            Flash::show_on(RenewPage::url($next, $carried));
        }
        if (Vault::unreadable() === []) {
            Admin::notice(
                'success',
                Transport::active()
                    ? __('All sign-in details can be read again. Now send a test email to check that sending works.', 's-edv-mail')
                    : __('All sign-in details can be read again.', 's-edv-mail'),
                [],
                'test',
            );
        }
        if (Transport::active()) {
            self::back(Admin::OVERVIEW, ['step' => 'test'], GuidePage::NOW);
        }
        self::back(Admin::SETUP);
    }

    /**
     * Stores who gets alerts and whether failed emails are kept, the last question of a setup. A setup can also end without
     * alerts, the choice about failed emails counts all the same. After a refused address the form shows what was entered.
     */
    private static function care(): void
    {
        $alert = self::text('without_alert') === '';
        $problems = [];
        $keep = self::text('keep_failed') !== '';
        $stored = Settings::together(static function () use ($alert, $keep, &$problems): bool {
            $problems = $alert ? Alerts::report_to(self::text('alert_to')) : [];
            return $problems === [] && Settings::keep_failed($keep);
        }, true);
        if (!$stored && (!$problems || Settings::$partial)) {
            $problems = [Settings::not_stored()];
        }
        foreach ($problems as $problem) {
            Admin::notice('error', $problem, [], 'test');
        }
        if ($problems) {
            $entered = ['to' => mb_substr(self::text('alert_to'), 0, 320), 'keep' => $keep];
            set_transient(self::CARE . get_current_user_id(), $entered, 5 * MINUTE_IN_SECONDS);
            self::to_step('care');
        }
        delete_transient(self::CARE . get_current_user_id());
        Admin::notice(
            'success',
            match (true) {
                !$alert && Alerts::channels() === [] => __('The setup is complete. You can turn on alerts at any time in the “Alerts” tab.', 's-edv-mail'),
                self::text('setup') !== '' => __('Alerts are on. The setup is complete.', 's-edv-mail'),
                default => __('Alerts are on.', 's-edv-mail'),
            },
        );
        self::back(Admin::OVERVIEW);
    }

    /**
     * Opens the setup for the provider of a tile, or for the one that belongs to the email address. The email address does not
     * stand in the address of the page. It is kept, so it survives a typing mistake, another way to sign in and a reload.
     */
    public static function detect(): void
    {
        self::guard('s_edv_mail_detect');
        $address = self::text('address');
        self::keep_typed(['from' => mb_substr($address, 0, 320)]);
        $found = ['provider' => sanitize_key(self::text('provider'))];
        if ($found['provider'] === '') {
            if (!is_email($address)) {
                Admin::notice('error', __('Enter one valid email address.', 's-edv-mail'), [], 'test');
                self::back(Admin::SETUP, ['step' => 'provider'], GuidePage::NOW);
            }
            $found = GuidePage::detect($address);
            if (isset($found['label'])) {
                Admin::notice(
                    'success',
                    /* translators: %s: name of a hosting provider. */
                    sprintf(__('Found: %s. The server is already filled in.', 's-edv-mail'), $found['label']),
                    [],
                    'test',
                );
            } elseif ($found === []) {
                Admin::notice(
                    'info',
                    __('The provider of this address is not known here. Enter its mail server, or go back and choose the provider from the list.', 's-edv-mail'),
                    [],
                    'test',
                );
            }
        }
        if ($address !== '') {
            self::keep_typed(GuidePage::draft(mb_substr($address, 0, 320), $found));
        }
        self::back(Admin::SETUP, ['provider' => $found['provider'] ?? 'smtp'], GuidePage::NOW);
    }

    /**
     * Keeps what the first step of the setup already knows for five minutes, so the user does not type it again.
     */
    private static function keep_typed(array $fields): void
    {
        set_transient(self::TYPED . get_current_user_id(), $fields, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Stores the backup connection of the short form and sends a test email through it alone. A connection that fails this test
     * is not kept, so nobody relies on it in an outage. Then the former choice stays, also if it cannot be used at the moment.
     */
    public static function backup(): void
    {
        self::guard('s_edv_mail_backup');
        $row = GuidePage::backup_row(self::fields('s_edv_mail'));
        $to = self::text('to');
        set_transient(self::TEST_TO . get_current_user_id(), mb_substr($to, 0, 320), DAY_IN_SECONDS);
        if (GuidePage::has_backup()) {
            Admin::notice(
                'info',
                __('There already is a backup connection. Change it in the “Connections” tab (expert view).', 's-edv-mail'),
                [],
                'test',
            );
            self::back(Admin::OVERVIEW, ['step' => 'backup'], GuidePage::NOW);
        }
        $former = Settings::get()['backup'];
        $errors = array_filter([TestMail::obstacle($to)]);
        $key = $errors === [] ? Connections::add_backup($row, $errors) : '';
        if ($key === '') {
            foreach ($errors as $error) {
                Admin::notice('error', $error, [], 'test');
            }
            self::back_to_backup($row);
        }
        $result = TestMail::send($to, $key);
        // The form for the correction stands on the same screen, so the help does not lead to another one.
        $help = ['place' => ''] + self::help_to_keep($result['help']);
        if (!$result['sent'] && $result['result'] !== 'unclear') {
            $removed = Settings::together(static function () use ($key, $former): bool {
                // Somebody else can have chosen another one while the email was sent.
                $chosen = Settings::get()['backup'];
                Connections::save([
                    'connections' => [$key => ['delete' => '1']],
                    'routes' => Settings::get()['routes'],
                ]);
                return !isset(Connections::stored()[$key]) &&
                    Settings::update(['backup' => $chosen === $key ? $former : $chosen]);
            }, true);
            Admin::notice(
                'error',
                $result['message'] .
                    ' ' .
                    ($removed
                        ? __('The backup connection was not saved. Correct the entries and enter the password or key again.', 's-edv-mail')
                        : __('The database could not remove the backup connection again. Delete it in the “Connections” tab (expert view).', 's-edv-mail')),
                $help,
                'test',
            );
            if (!$removed) {
                self::back(Admin::OVERVIEW, ['step' => 'backup'], GuidePage::NOW);
            }
            self::back_to_backup($row);
        }
        Admin::notice($result['sent'] ? 'success' : 'warning', $result['message'], $help, 'test');
        self::back(Admin::OVERVIEW, ['step' => 'backup'], GuidePage::NOW);
    }

    /**
     * Returns to the short form for the backup connection with what was typed, without its password or key.
     */
    private static function back_to_backup(array $row): void
    {
        set_transient(
            self::BACKUP . get_current_user_id(),
            array_map(
                static fn($value): string => mb_substr(Settings::clean_line($value), 0, 320),
                array_diff_key($row, array_flip(Connections::SECRETS)),
            ),
            5 * MINUTE_IN_SECONDS,
        );
        self::back(
            Admin::OVERVIEW,
            array_filter([
                'step' => 'backup',
                'provider' => GuidePage::backup_provider(
                    Settings::clean_line(self::fields('s_edv_mail')['provider'] ?? ''),
                ),
            ]),
            GuidePage::NOW,
        );
    }

    /**
     * Shows which connection an email with the entered data would take, next to the form that keeps this data. Nothing is sent.
     */
    public static function route(): void
    {
        self::guard('s_edv_mail_route');
        $email = [
            'to' => self::text('to'),
            'subject' => self::text('subject'),
            'from' => self::text('from'),
            'source' => self::text('source'),
        ];
        $way = Connections::preview(...array_values($email));
        set_transient(self::TRIED . get_current_user_id(), $email, MINUTE_IN_SECONDS);
        $reason = $way['rule'] !== [] ? Connections::rule_summary($way['rule']) : __('no rule matched', 's-edv-mail');
        Admin::notice(
            'info',
            /* translators: 1: name of a connection, 2: the reason, for example “no rule matched”. */
            sprintf(__('This email would go through “%1$s”: %2$s.', 's-edv-mail'), $way['connection'], $reason),
            [],
            'route',
        );
        self::back(Admin::CONNECTIONS, [], 's-edv-mail-route');
    }

    /**
     * Deactivates the other mail plugins on this website. Plugins that are active in the whole network stay on. It goes on where
     * the button was used.
     */
    public static function rivals(): void
    {
        self::guard('s_edv_mail_rivals');
        if (!current_user_can('deactivate_plugins')) {
            wp_die(esc_html__('You are not allowed to deactivate plugins.', 's-edv-mail'), '', ['response' => 403]);
        }
        $rivals = Admin::deactivatable_rivals();
        deactivate_plugins(array_keys($rivals));
        if ($rivals !== []) {
            Admin::notice(
                'success',
                /* translators: %s: names of plugins. */
                sprintf(__('Deactivated: %s. No settings were deleted.', 's-edv-mail'), implode(', ', $rivals)),
            );
        }
        self::back_to_position();
    }

    /**
     * Deletes all entries of the email log, or only the archived texts and files in them.
     */
    public static function clear(): void
    {
        self::guard('s_edv_mail_clear');
        $entries = self::text('what') === 'entries';
        $done = $entries ? Log::clear() : Log::clear_content();
        Admin::notice(
            $done ? 'success' : 'warning',
            match (true) {
                !$done => __('Not everything could be deleted yet. Click the button again.', 's-edv-mail'),
                $entries => __('The email log is empty.', 's-edv-mail'),
                default => __('The archived texts and attachments were deleted. The entries stay.', 's-edv-mail'),
            },
        );
        // If something is left the button is needed again, so its card opens.
        self::back(Admin::LOG, [], $done ? '' : 's-edv-mail-clear');
    }

    /**
     * The explanation of a test as it is kept until the next screen shows it. The raw answer of a server is kept only for the
     * people who run the installation.
     */
    private static function help_to_keep(array $help): array
    {
        return is_multisite() && !current_user_can('manage_network_options')
            ? array_diff_key($help, ['technical' => true])
            : $help;
    }

    /**
     * Sends the test email of an additional connection and shows its result next to the form for it on the screen with the
     * connections.
     */
    private static function test_connection(string $to, string $via): void
    {
        if (!isset(Connections::labels()[$via])) {
            Admin::notice('error', __('There is no connection with this name.', 's-edv-mail'));
            self::back(Admin::CONNECTIONS);
        }
        $obstacle = TestMail::obstacle($to);
        $result =
            $obstacle === '' ? TestMail::send($to, $via) : ['sent' => false, 'message' => $obstacle, 'help' => []];
        if (self::text('page') === Admin::OVERVIEW) {
            Admin::notice(
                $result['sent'] ? 'success' : 'error',
                $result['message'],
                self::help_to_keep($result['help']),
                'test',
            );
            self::back(Admin::OVERVIEW, ['step' => 'backup'], GuidePage::NOW);
        }
        Admin::notice(
            $result['sent'] ? 'success' : 'error',
            $result['message'],
            self::help_to_keep($result['help']),
            'route',
        );
        self::back(Admin::CONNECTIONS, ['via' => $via], 's-edv-mail-try');
    }

    /**
     * Sends the test email. After an accepted one the question follows whether it arrived, a failure is explained next to the
     * form. The address stays in the form for a day. In a network only its administrators see the raw answer of the server.
     * With the name of an additional connection that one is tested instead.
     */
    public static function test_mail(): void
    {
        self::guard('s_edv_mail_test_mail');
        $to = self::text('to');
        set_transient(self::TEST_TO . get_current_user_id(), mb_substr($to, 0, 320), DAY_IN_SECONDS);
        if (self::text('via') !== '') {
            self::test_connection($to, sanitize_key(self::text('via')));
        }
        $obstacle = TestMail::obstacle($to);
        if ($obstacle !== '') {
            Admin::notice('error', $obstacle, [], 'test');
            self::back_to_test('test');
        }
        $result = TestMail::send($to);
        set_transient(self::TESTED . get_current_user_id(), $result['entry'], DAY_IN_SECONDS);
        if ($result['sent']) {
            DnsCheck::run();
            self::back_to_test('sent');
        }
        $help = self::help_to_keep($result['help']);
        if (
            $help['place'] === 'setup' &&
            GuidePage::fixable() &&
            (View::simple() || self::text('page') === Admin::OVERVIEW)
        ) {
            // The step itself has the button to the sign-in details.
            $help['place'] = '';
        }
        Admin::notice('error', $result['message'], $help, 'test');
        self::back_to_test('test');
    }

    /**
     * Sends a test message through one alert channel and shows the result.
     */
    public static function test_alert(): void
    {
        self::guard('s_edv_mail_test_alert');
        $channel = sanitize_key(self::text('channel'));
        if (!isset(Alerts::labels()[$channel])) {
            Admin::notice('error', __('This alert channel does not exist.', 's-edv-mail'));
            self::back(Admin::ALERTS);
        }
        $result = Alerts::test($channel);
        $label = Alerts::labels()[$channel];
        Admin::notice($result === 'delivered' ? 'success' : 'error', $label . ': ' . Alerts::result_label($result));
        self::back(Admin::ALERTS);
    }

    /**
     * Starts the sign-in at Google or Microsoft, or disconnects the account.
     */
    public static function oauth(): void
    {
        self::guard('s_edv_mail_oauth');
        if (self::text('operation') === 'disconnect') {
            $done = OAuthFlow::disconnect();
            Admin::notice(
                $done ? 'success' : 'error',
                $done
                    ? __('The account is disconnected. Sending is turned off.', 's-edv-mail')
                    : Settings::not_stored(),
            );
            self::back(Admin::SETUP);
        }
        self::connect(self::text('turn_on') !== '');
    }

    /**
     * Sends the browser to the sign-in at Google or Microsoft with the saved client data and ends the request. With $turn_on
     * sending is turned on once the account is connected.
     */
    private static function connect(bool $turn_on): void
    {
        if (Settings::sealing_problem() !== '') {
            Admin::notice('error', Settings::sealing_problem());
            self::back(Admin::SETUP);
        }
        $start = Connections::oauth_available() ? OAuthFlow::start($turn_on) : [];
        if ($start === []) {
            Admin::notice(
                'error',
                Settings::get()['auth'] === 'microsoft'
                    ? __('Save the client ID, the client secret and the tenant first.', 's-edv-mail')
                    : __('Save the client ID and the client secret first.', 's-edv-mail'),
            );
            self::back(Admin::SETUP);
        }
        // A result from before this sign-in says nothing about the new connection.
        delete_transient(self::TESTED . get_current_user_id());
        OAuthFlow::bind_browser($start['browser']);
        add_filter('allowed_redirect_hosts', static fn(array $hosts): array => array_merge($hosts, OAuthFlow::hosts()));
        wp_safe_redirect($start['url']);
        exit;
    }

    /**
     * Completes a sign-in that came back on the address of the website, where the cookie of the dashboard is not sent.
     */
    public static function oauth_return(): void
    {
        Admin::authorize();
        // The request carries no nonce. It is authorised by the single-use state value and the cookie of the browser
        // that started the sign-in.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- see the comment above.
        $state =
            isset($_GET['state']) && is_string($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $code = isset($_GET['code']) && is_string($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $error = isset($_GET['error']) && is_string($_GET['error']) ? sanitize_key(wp_unslash($_GET['error'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $step = OAuthFlow::complete($state, $code, $error);
        if ($step === '') {
            Admin::notice('error', OAuthFlow::expired());
        }
        self::back(Admin::SETUP, array_filter(['step' => $step]));
    }

    /**
     * Sends a logged email again. The copy can have another sender and other recipients, so it carries all addresses of the
     * entry along for requests for erasure. A sender from the settings is the one of today, because a refused one may have been
     * corrected since. Returns a key of Log::resend_messages() in result and the number of the new log entry or 0 in entry.
     */
    private static function resend(array $entry, ?array $data): array
    {
        if (empty($data['replayable'])) {
            return ['result' => 'empty', 'entry' => 0];
        }
        if (!Transport::active()) {
            return ['result' => 'off', 'entry' => 0];
        }
        $details = Log::details($entry);
        $data['former'] = array_merge(
            ...array_map(static fn(string $field): array => Log::addresses($details[$field] ?? []), [
                'from',
                'to',
                'cc',
                'bcc',
                'reply_to',
                'former',
                'blocked',
            ]),
        );
        // A copy that became the main recipient is still no direct recipient. Entries of version 1.0.0 do not say whether that
        // happened, so with a blocked recipient all of theirs count as copies.
        $data['raised'] ??= Log::addresses(
            $details['raised'] ?? (empty($details['blocked']) ? [] : $details['to'] ?? []),
        );
        if (isset($data['usual_sender'])) {
            $data['headers'] = Payload::renew_sender($data['headers'], $data['usual_sender']);
        }
        return Log::watch(
            static fn(): bool => Log::with_origin($entry['created_at'], static fn(): bool => Payload::send($data)),
        );
    }

    /**
     * Sends a file to the browser and ends the request.
     */
    private static function download(string $name, string $bytes): void
    {
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download, sent as an attachment.
        echo $bytes;
        exit;
    }

    /**
     * The archived email for a new recipient. The copy must not reach the former Cc, Bcc or Reply-To addresses.
     */
    private static function redirected(array $data, string $recipient): array
    {
        $data['to'] = [$recipient];
        $data['raised'] = [];
        $data['headers'] = array_values(
            array_filter(
                (array) $data['headers'],
                static fn($header): bool => is_string($header) && str_starts_with($header, 'Content-Type:'),
            ),
        );
        return $data;
    }

    /**
     * What the list of the email log showed before this form, so the way back leads there.
     */
    private static function log_view(): array
    {
        return LogPage::view(static fn(string $key): string => self::text($key));
    }

    /**
     * Sends an email to its recipients again, notes that in its entry and returns the result as resend() does. If it fails
     * once more, the log itself notes that with the new entry. The entry is reserved before, so of two requests only one sends.
     */
    private static function repeat(array $entry, ?array $data): array
    {
        if (!Log::claim($entry)) {
            return ['result' => 'busy', 'entry' => 0];
        }
        if (!Reports::reserve((int) $entry['id'])) {
            Log::release($entry);
            return ['result' => 'busy', 'entry' => 0];
        }
        $outcome = self::resend($entry, $data ? ['repeats' => [(int) $entry['id']]] + $data : null);
        if ($outcome['result'] === 'sent' || $outcome['result'] === 'queued') {
            Log::note_resent((int) $entry['id'], $outcome['result']);
        }
        // An accepted email has no note about sending it again. A failed one keeps the reservation if it may have arrived.
        if ($entry['failure'] === '' || in_array($outcome['result'], ['failed', 'empty', 'off'], true)) {
            Log::release($entry);
            // With a new entry the log has done that already, and somebody can have sent that one again since.
            if ($outcome['entry'] === 0) {
                Reports::reopen((int) $entry['id'], (int) $entry['id']);
            }
        }
        return $outcome;
    }

    /**
     * Sends the email of an entry again (resend), to a corrected address (correct) or as a copy to another one (forward) and
     * says what became of it. $data is the archived email, or null if the log has none. Returns the number of the new log entry
     * if it failed once more, otherwise 0.
     */
    private static function send_entry(array $entry, ?array $data, string $operation): int
    {
        $recipient = self::text($operation . '_to');
        $refusal = match (true) {
            !Transport::active() => Log::resend_messages()['off'],
            $operation === 'resend' && Log::superseded(Log::details($entry)) => __('This action is not available for the entry.', 's-edv-mail'),
            $operation === 'resend' => '',
            $operation === 'forward' && !Settings::get()['allow_forward'] => __('Forwarding is turned off. Allow it in the “Options” tab under “Email log and archive”.', 's-edv-mail'),
            $recipient === '' => __('Enter the email address of the new recipient.', 's-edv-mail'),
            !is_email($recipient) => __('Enter one valid email address as the new recipient.', 's-edv-mail'),
            $operation === 'correct' && !Log::correctable($entry) => __('This action is not available for the entry.', 's-edv-mail'),
            default => '',
        };
        if ($refusal !== '') {
            Admin::notice('error', $refusal);
            return 0;
        }
        $outcome =
            $operation === 'forward'
                ? self::resend($entry, $data ? self::redirected($data, $recipient) : null)
                : self::repeat($entry, $data && $operation === 'correct' ? ['to' => [$recipient]] + $data : $data);
        $done = in_array($outcome['result'], ['sent', 'queued'], true);
        Admin::notice(
            $done ? 'success' : 'error',
            $operation === 'forward' && $outcome['result'] === 'sent'
                ? __('The copy was sent and accepted. Only the inbox can tell you whether it arrived.', 's-edv-mail')
                : Log::resend_messages()[$outcome['result']],
        );
        return $done ? 0 : $outcome['entry'];
    }

    /**
     * Handles the buttons of one log entry: delete, keep the content of failed emails from now on, send again, send to a
     * corrected address, forward and the downloads. The nonce only fits this entry and this operation.
     */
    public static function entry(): void
    {
        global $wpdb;
        Admin::authorize();
        $id = absint(self::text('entry'));
        $operation = sanitize_key(self::text('operation'));
        check_admin_referer('s-edv-mail-entry-' . $id . '-' . $operation);
        $entry = Log::entry($id);
        if (!$entry) {
            Admin::notice(
                'error',
                $wpdb->last_error !== ''
                    ? Log::unreadable()
                    : __('The log entry has expired or does not exist.', 's-edv-mail'),
            );
            self::back(Admin::LOG, self::log_view());
        }
        if ($operation === 'delete') {
            $deleted = Log::delete($id);
            Admin::notice(
                $deleted ? 'success' : 'error',
                $deleted
                    ? __('The log entry was deleted.', 's-edv-mail')
                    : __('The log entry could not be deleted.', 's-edv-mail'),
            );
            self::back(Admin::LOG, self::log_view());
        }
        if ($operation === 'keep') {
            $kept = Settings::keep_failed(true);
            Admin::notice(
                $kept ? 'success' : 'error',
                $kept
                    ? __('From now on the content of failed emails is kept encrypted, so they can be sent again.', 's-edv-mail')
                    : Settings::not_stored(),
            );
            self::back(Admin::LOG, ['entry' => $id] + self::log_view());
        }

        $details = Log::details($entry);
        $data = Vault::open((string) ($details['sealed'] ?? ''));
        if (in_array($operation, ['resend', 'correct', 'forward'], true)) {
            // A failed attempt has an entry of its own. It names the reason and offers to send the email again.
            $failed = self::send_entry($entry, $data, $operation);
            self::back(Admin::LOG, ['entry' => $failed ?: $id] + self::log_view());
        }
        if ($operation === 'eml' && !empty($data['replayable'])) {
            $message = Payload::eml($data, (string) ($details['from'] ?? ''), Log::sent_time($entry));
            if ($message !== null) {
                self::download('s-edv-mail-email-' . $id . '.eml', $message);
            }
        }
        if ($operation === 'download' && $data) {
            $files = array_merge((array) $data['attachments'], (array) $data['embeds']);
            $file = $files[absint(self::text('file'))] ?? null;
            $bytes = $file ? base64_decode((string) $file['data'], true) : false;
            if (is_string($bytes)) {
                self::download(sanitize_file_name((string) $file['name']) ?: 'attachment.bin', $bytes);
            }
        }
        Admin::notice('error', __('This action is not available for the entry.', 's-edv-mail'));
        self::back(Admin::LOG, ['entry' => $id] + self::log_view());
    }

    /**
     * Sends the entries selected in the email log again or deletes them, then returns to the same view of the list.
     */
    public static function bulk(): void
    {
        self::guard('s_edv_mail_bulk');
        $ids = array_values(
            array_unique(array_filter(array_map('absint', array_filter(self::fields('entries'), 'is_scalar')))),
        );
        $operation = sanitize_key(self::text('operation'));
        $refusal = match (true) {
            $ids === [] => __('Select at least one entry in the list.', 's-edv-mail'),
            !in_array($operation, ['resend', 'delete'], true) => __('Choose an action for the selected entries.', 's-edv-mail'),
            $operation === 'delete' => '',
            count($ids) > self::BULK_RESEND_LIMIT => sprintf(
                /* translators: %d: maximum number of emails. */
                __('You can send at most %d emails again in one step.', 's-edv-mail'),
                self::BULK_RESEND_LIMIT,
            ),
            !Transport::active() => __('Nothing was sent again, because sending is off.', 's-edv-mail'),
            default => '',
        };
        if ($refusal !== '') {
            Admin::notice('error', $refusal);
        } elseif ($operation === 'delete') {
            $deleted = count(array_filter(array_slice($ids, 0, Log::PER_PAGE), [Log::class, 'delete']));
            $skipped = count($ids) - $deleted;
            Admin::notice(
                $skipped === 0 ? 'success' : 'warning',
                /* translators: 1: number of deleted entries, 2: number of skipped entries. */
                sprintf(__('Deleted: %1$d. Skipped: %2$d.', 's-edv-mail'), $deleted, $skipped),
            );
        } else {
            self::repeat_all($ids);
        }
        self::back(Admin::LOG, self::log_view());
    }

    /**
     * Sends the emails of these entries again and says how many had which result. One that was sent again before, that another
     * request is sending or that some of its recipients already have is left out, so nobody gets it twice.
     */
    private static function repeat_all(array $ids): void
    {
        global $wpdb;
        $counts = array_fill_keys(['sent', 'queued', 'again', 'busy', 'partly', 'empty', 'unclear', 'failed'], 0);
        foreach ($ids as $id) {
            $entry = Log::entry($id);
            $details = $entry ? Log::details($entry) : [];
            $counts[
            match (true) {
                !$entry => $wpdb->last_error !== '' ? 'busy' : 'empty',
                !empty($details['resent']) => 'again',
                Log::partly_accepted($entry) => 'partly',
                default => self::repeat($entry, Vault::open((string) ($details['sealed'] ?? '')))['result'],
            }
            ]++;
        }
        $texts = [
            /* translators: %d: number of emails. */
            'sent' => __('Accepted again: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'queued' => __('Waiting in the queue: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'again' => __('Already sent again earlier, so left out: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'busy' => __('Another request is sending it or the database gave no answer, so left out: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'partly' => __('Already accepted for some of the recipients, so left out: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'empty' => __('Not sent, because the log has no complete, readable copy of the content: %d.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'unclear' => __('Result unclear: %d. Ask these recipients before you send once more.', 's-edv-mail'),
            /* translators: %d: number of emails. */
            'failed' => __('Not accepted: %d.', 's-edv-mail'),
        ];
        $counts = array_filter($counts);
        Admin::notice(
            array_diff_key($counts, ['sent' => 0, 'queued' => 0]) === [] ? 'success' : 'warning',
            implode(
                ' ',
                array_map(
                    static fn(string $result, int $count): string => sprintf($texts[$result], $count),
                    array_keys($counts),
                    $counts,
                ),
            ),
            isset($counts['empty']) && !Settings::get()['store_body'] ? ['place' => 'archive'] : [],
        );
    }

    /**
     * Sends the encrypted settings file to the browser.
     */
    public static function export(): void
    {
        self::guard('s_edv_mail_export');
        $passphrase = self::passphrase();
        $problem =
            Transfer::export_problem() !== '' ? Transfer::export_problem() : Transfer::passphrase_problem($passphrase);
        $file = $problem === '' ? Transfer::export($passphrase) : '';
        if ($file === '') {
            Admin::notice(
                'error',
                $problem !== '' ? $problem : __('The settings file could not be created.', 's-edv-mail'),
            );
            self::back(Admin::OPTIONS, [], 's-edv-mail-transfer');
        }
        nocache_headers();
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="s-edv-mail-settings.json"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download, the content is JSON with encrypted data.
        echo $file;
        exit;
    }

    /**
     * Imports an uploaded settings file. A file that is refused changes nothing, and the form it came from opens again.
     */
    public static function import(): void
    {
        self::guard('s_edv_mail_import');
        $page = self::text('page') === Admin::SETUP ? Admin::SETUP : Admin::OPTIONS;
        // In the setup the form stands on the first step only.
        $args = $page === Admin::SETUP ? ['step' => 'provider'] : [];
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by guard(), the upload is only read and its content is validated by Transfer::import().
        $upload = isset($_FILES['settings_file']) && is_array($_FILES['settings_file']) ? $_FILES['settings_file'] : [];
        $path = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        // phpcs:enable
        $size = $path !== '' && is_uploaded_file($path) ? (int) filesize($path) : 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the uploaded file from the temporary folder of PHP.
        $content = $size > 0 && $size <= Transfer::MAX_BYTES ? file_get_contents($path) : false;
        if (Settings::sealing_problem() !== '') {
            Admin::notice('error', Settings::sealing_problem());
            self::back($page, $args, 's-edv-mail-settings-file');
        }
        $passphrase = self::passphrase();
        $refusal = match (true) {
            in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $size > Transfer::MAX_BYTES => __('The file is too large to be a settings file of Mail by Schönfelder EDV.', 's-edv-mail'),
            $error === UPLOAD_ERR_NO_FILE => __('Choose the settings file first.', 's-edv-mail'),
            $error !== UPLOAD_ERR_OK || $path === '' => __('The file could not be uploaded. Try again.', 's-edv-mail'),
            !is_string($content) || !Transfer::recognizes($content) => __('This file is not a settings file of Mail by Schönfelder EDV.', 's-edv-mail'),
            $passphrase === '' => __('Enter the passphrase that was chosen for the export.', 's-edv-mail'),
            default => '',
        };
        $result =
            $refusal === ''
                ? Transfer::import($content, $passphrase, absint(self::text('lost')))
                : ['state' => 'unreadable'];
        if ($result['state'] === 'unreadable') {
            Admin::notice(
                'error',
                ($refusal !== ''
                    ? $refusal
                    : __('The passphrase does not fit this file, or the file was changed after the export.', 's-edv-mail')) .
                    ' ' .
                    __('Nothing was changed.', 's-edv-mail'),
            );
            self::back($page, $args, 's-edv-mail-settings-file');
        }
        if ($result['state'] === 'refused') {
            Admin::notice(
                'error',
                __('The settings file was not imported. Nothing was changed. These points do not fit this website:', 's-edv-mail'),
            );
            foreach (array_slice($result['problems'], 0, 50) as $problem) {
                Admin::notice('warning', $problem);
            }
            self::back($page, $args, 's-edv-mail-settings-file');
        }
        if ($result['state'] === 'confirm') {
            Admin::notice(
                'warning',
                Queue::lost_text($result['lost']) .
                    ' ' .
                    __('Nothing was changed yet. To import the file anyway, choose it again and confirm the deletion.', 's-edv-mail'),
            );
            self::back($page, $args + ['lost' => $result['lost']], 's-edv-mail-settings-file');
        }
        if ($result['state'] !== 'done') {
            Admin::notice(
                'error',
                $result['state'] === 'failed'
                    ? __('The import was interrupted. The former settings were restored.', 's-edv-mail')
                    : __('The import was interrupted and the former settings could not be restored completely. Check all tabs before you turn on sending.', 's-edv-mail'),
            );
            self::back($page, $args, 's-edv-mail-settings-file');
        }
        Admin::notice(
            'success',
            SiteCopy::state() === 'copy'
                ? __('The settings were imported. Sending through Mail by Schönfelder EDV is off. Check the connection, turn sending on and send a test email.', 's-edv-mail')
                : __('The settings were imported. Sending through Mail by Schönfelder EDV is off. Until you turn it on again, WordPress sends its emails on its own, as without this plugin. Check the connection, turn sending on and send a test email.', 's-edv-mail'),
        );
        if (Queue::retention_warning() !== '') {
            Admin::notice('warning', Queue::retention_warning());
        }
        if (Settings::oauth(false) !== [] && Settings::oauth() === []) {
            Admin::notice(
                'warning',
                __('This website is not connected to the Google or Microsoft account yet. Connect the account below. Each connection only works for one website.', 's-edv-mail'),
            );
        }
        foreach ($result['notes'] as $note) {
            Admin::notice('warning', $note);
        }
        self::back(Admin::SETUP);
    }

    /**
     * Sends the email log with the current filter and search as a CSV file. It is read in steps of 200 entries, and the download
     * only begins once all of them are there, because nobody notices the missing end of a file.
     */
    public static function csv(): void
    {
        self::guard('s_edv_mail_csv');
        $filter = LogPage::filter(self::log_view());
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a temporary stream of PHP, no file of the website.
        $file = fopen('php://temp', 'w+b');
        $titles = [
            __('Time', 's-edv-mail'),
            __('Log number', 's-edv-mail'),
            __('Status', 's-edv-mail'),
            __('Recipients', 's-edv-mail'),
            __('Subject', 's-edv-mail'),
        ];
        // Excel recognises UTF-8 only by this mark at the beginning.
        $lines = "\xEF\xBB\xBF" . self::csv_line($titles);
        $cursor = PHP_INT_MAX;
        do {
            $rows = Log::export_rows($cursor, $filter);
            if ($rows === null) {
                Admin::notice('error', Log::unreadable());
                self::back(Admin::LOG, self::log_view());
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $lines .= self::csv_line(self::csv_cells($row));
            }
            // A long file is kept on the disk of the server meanwhile, and that can be full.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a temporary stream of PHP, no file of the website.
            if (fwrite($file, $lines) !== strlen($lines)) {
                Admin::notice(
                    'error',
                    __('The CSV file could not be created, because the server has no room for temporary files.', 's-edv-mail'),
                );
                self::back(Admin::LOG, self::log_view());
            }
            $lines = '';
        } while (count($rows) === Log::EXPORT_BATCH);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="s-edv-mail-email-log.csv"');
        rewind($file);
        fpassthru($file);
        exit;
    }

    /**
     * The cells of the CSV file for one entry. The time is that of the website, as in the list.
     */
    private static function csv_cells(array $row): array
    {
        return [
            get_date_from_gmt(Log::sent_time($row)),
            (int) $row['id'],
            Log::status_label($row['failure']),
            self::cell(Log::direct_recipients($row)),
            self::cell($row['subject']),
        ];
    }

    /**
     * Spreadsheet programs run cells that start with a formula character. Depending on the program a cell
     * can also start after a separator or a line break inside the value. Line breaks and control characters
     * are therefore removed, and an apostrophe is put in front of every formula character at such a place.
     */
    private static function cell(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));
        return (string) preg_replace('/(^|[;,|])([\s"]*)(?=[=+@-])/', "$1$2'", $value);
    }

    /**
     * One line of the CSV file with quoted cells. Values taken from an email have to pass cell() first.
     */
    private static function csv_line(array $cells): string
    {
        return implode(
            ';',
            array_map(static fn($cell): string => '"' . str_replace('"', '""', (string) $cell) . '"', $cells),
        ) . "\r\n";
    }

    /**
     * Creates or removes the access token for delivery feedback. A new token is kept encrypted for two minutes, so the
     * options screen can show it once.
     */
    public static function token(): void
    {
        self::guard('s_edv_mail_token');
        if (self::text('operation') === 'revoke') {
            $done = Delivery::revoke();
            Admin::notice(
                $done ? 'success' : 'error',
                $done
                    ? __('The access token was removed. Delivery feedback is turned off.', 's-edv-mail')
                    : Settings::not_stored(),
            );
        } elseif (Settings::sealing_problem() !== '') {
            // A new token replaces the old one at once, so it is only created when it can be shown afterwards.
            Admin::notice('error', Settings::sealing_problem());
        } else {
            $token = Delivery::generate();
            $shown =
                $token !== '' &&
                set_transient(self::TOKEN_ONCE . get_current_user_id(), Vault::lock($token), 2 * MINUTE_IN_SECONDS);
            if (!$shown) {
                Admin::notice(
                    'error',
                    __('The new access token could not be stored or shown. Create another one.', 's-edv-mail'),
                );
            }
        }
        self::back(Admin::OPTIONS, [], 's-edv-mail-delivery');
    }

    /**
     * Checks the DNS records of the sender domain. The result stands in its card.
     */
    public static function dns(): void
    {
        self::guard('s_edv_mail_dns');
        if (DnsCheck::run() === []) {
            Admin::notice(
                'warning',
                __('The domain of the sender address has no public DNS records that could be checked.', 's-edv-mail'),
            );
        }
        self::back(Admin::OVERVIEW, [], 's-edv-mail-dns');
    }

    /**
     * Takes over the connection of another mail plugin. The form only names the plugin, its data is read again here.
     */
    public static function takeover(): void
    {
        self::guard('s_edv_mail_takeover');
        $plugin = sanitize_key(self::text('plugin'));
        $found = Takeover::found()[$plugin] ?? null;
        $problems = Takeover::take($plugin);
        if (
            $found !== null &&
            $found['password'] === 'missing' &&
            $found['from'] !== '' &&
            !Settings::ready() &&
            Settings::get()['host'] === $found['host']
        ) {
            $problems = [
                sprintf(
                    /* translators: %s: name of a mail plugin. */
                    __('Server and sender were imported from %s. Its password cannot be read, so enter it below and save.', 's-edv-mail'),
                    $found['label'],
                ),
            ];
        }
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem);
        }
        if ($problems) {
            self::back(Admin::SETUP);
        }
        Admin::notice(
            'success',
            sprintf(
                /* translators: %s: name of a mail plugin. */
                __('The connection was imported from %s. If the other plugin is still active, deactivate it first with the button above. Its settings are kept. Then send a test email.', 's-edv-mail'),
                $found['label'],
            ),
            [],
            'test',
        );
        self::back_to_test('test');
    }

    /**
     * Stores the answer whether this website is a test copy. A copy drops its waiting emails, so their number has to be
     * the one the user has seen.
     */
    public static function site(): void
    {
        self::guard('s_edv_mail_site');
        $answer = self::text('answer');
        if (!in_array($answer, ['copy', 'live'], true)) {
            wp_die(esc_html__('Unknown form.', 's-edv-mail'), '', ['response' => 400]);
        }
        global $wpdb;
        $waiting = $answer === 'copy' ? Queue::waiting() : 0;
        if ($answer === 'copy' && $wpdb->last_error !== '') {
            Admin::notice('error', __('The answer could not be stored completely. Please answer again.', 's-edv-mail'));
            self::back(Admin::OVERVIEW);
        }
        if ($waiting > 0 && absint(self::text('confirmed')) !== $waiting) {
            Admin::notice(
                'warning',
                sprintf(
                    /* translators: %s: number of emails. */
                    _n('The number of waiting emails has changed. %s email would be deleted without being sent. Nothing was changed yet. Please confirm again.', 'The number of waiting emails has changed. %s emails would be deleted without being sent. Nothing was changed yet. Please confirm again.', $waiting, 's-edv-mail'),
                    number_format_i18n($waiting),
                ),
            );
            self::back(Admin::OVERVIEW);
        }
        if (!SiteCopy::answer($answer === 'copy')) {
            Admin::notice('error', __('The answer could not be stored completely. Please answer again.', 's-edv-mail'));
            self::back(Admin::OVERVIEW);
        }
        $text = match (true) {
            $answer === 'copy' => __('This website is now marked as a test copy.', 's-edv-mail'),
            !Settings::enabled() => __('This website is marked as the live website. Sending is off, so waiting emails stay in the queue.', 's-edv-mail'),
            default => __('This website sends emails again. Waiting emails that are not too old go out with the next runs of the background task, within the send limit.', 's-edv-mail'),
        };
        if ($waiting > 0) {
            $text .=
                ' ' .
                sprintf(
                    /* translators: %s: number of emails. */
                    _n('%s waiting email was deleted without being sent.', '%s waiting emails were deleted without being sent.', $waiting, 's-edv-mail'),
                    number_format_i18n($waiting),
                );
        }
        Admin::notice('success', $text);
        self::back(Admin::OVERVIEW);
    }

    /**
     * Releases a blocked address.
     */
    public static function release(): void
    {
        self::guard('s_edv_mail_release');
        $released = Blocked::release(absint(self::text('blocked')));
        Admin::notice(
            $released ? 'success' : 'error',
            $released
                ? __('The address was released and gets emails again.', 's-edv-mail')
                : __('The address could not be released.', 's-edv-mail'),
        );
        self::back(
            Admin::LOG,
            array_filter(['blocked' => absint(self::text('blocked_page'))]) + self::log_view(),
            's-edv-mail-blocked',
        );
    }

    /**
     * Saves the network defaults. Only network administrators may do this.
     */
    public static function network(): void
    {
        if (!current_user_can('manage_network_options')) {
            wp_die(esc_html__('You are not allowed to manage the network settings.', 's-edv-mail'), '', [
                'response' => 403,
            ]);
        }
        check_admin_referer('s_edv_mail_network');
        $problems = Settings::save_network(self::fields('s_edv_mail'));
        foreach ($problems as $problem) {
            Admin::notice('error', $problem);
        }
        if (!$problems) {
            Admin::notice('success', __('Network defaults saved.', 's-edv-mail'));
        }
        Flash::show_on(network_admin_url('settings.php?page=' . Admin::SETUP));
    }
}
