<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The overview and the setup of the simple view. The setup leads through provider, sender, test email and alerts while an
 * email next to the questions fills in. The overview shows the state of sending, what is set up and the last emails. It also
 * holds the steps that both views share: the test email, the question about alerts and the backup connection.
 */
final class GuidePage
{
    /**
     * ID of the part of the screen with the current question.
     */
    public const NOW = 's-edv-mail-now';

    private const OTHER = 'smtp';
    private const STEPS = ['provider' => 1, 'sender' => 2, 'test' => 3, 'sent' => 3, 'missing' => 3, 'care' => 4];
    /**
     * Steps that the overview shows as well, in both views.
     */
    private const SHARED = ['test', 'sent', 'missing', 'care', 'backup'];
    private const TILES = ['ionos', 'strato', 'gmail', 'microsoft', 'hetzner', self::OTHER];
    /**
     * Providers by the end of the domain in an email address, or of the mail server that receives for this domain. An empty name
     * marks servers their customers run themselves.
     */
    private const DOMAINS = [
        'gmail.com' => 'gmail',
        'googlemail.com' => 'gmail',
        'google.com' => 'gmail',
        'outlook.com' => 'outlook',
        'hotmail.com' => 'outlook',
        'live.com' => 'outlook',
        'outlook.de' => 'outlook',
        'hotmail.de' => 'outlook',
        'live.de' => 'outlook',
        'mail.protection.outlook.com' => 'microsoft',
        'mx.microsoft' => 'microsoft',
        'gmx.de' => 'gmx',
        'gmx.net' => 'gmx',
        'gmx.at' => 'gmx',
        'gmx.ch' => 'gmx',
        'web.de' => 'webde',
        'icloud.com' => 'icloud',
        'me.com' => 'icloud',
        'yahoo.com' => 'yahoo',
        'yahoo.de' => 'yahoo',
        'kundenserver.de' => 'ionos',
        'ionos.de' => 'ionos',
        'rzone.de' => 'strato',
        'strato.de' => 'strato',
        'your-server.de' => 'hetzner',
        'clients.your-server.de' => '',
        'agenturserver.de' => 'mittwald',
        'ispgateway.de' => 'domainfactory',
        'udag.de' => 'united-domains',
        'webhosting.manitu.net' => 'manitu',
        'hostinger.com' => 'hostinger',
        'mail.hostpoint.ch' => 'hostpoint',
        'mta-gw.infomaniak.ch' => 'infomaniak',
        'mailbox.org' => 'mailbox',
        'messagingengine.com' => 'fastmail',
        'fastmail.com' => 'fastmail',
        'posteo.de' => 'posteo',
        'posteo.net' => 'posteo',
        'posteo.com' => 'posteo',
        'posteo.at' => 'posteo',
        'posteo.ch' => 'posteo',
        'zoho.eu' => 'zoho-eu',
        'zoho.com' => 'zoho',
    ];
    /**
     * Hosting providers where the server that receives for a domain also sends for it, by the end of its name.
     */
    private const SAME_SERVER = [
        'kasserver.com' => ['label' => 'All-Inkl', 'port' => 465, 'encryption' => 'ssl'],
        'goserver.host' => ['label' => 'webgo', 'port' => 587, 'encryption' => 'tls'],
    ];
    private const SIGN_IN = ['gmail' => 'google', 'microsoft' => 'microsoft', 'outlook' => 'microsoft'];
    /**
     * Providers that need a connected account, which only the main connection can have.
     */
    private const NO_BACKUP = ['microsoft', 'outlook'];
    /**
     * Results of a test email that point to the sign-in details.
     */
    private const FIXABLE = ['configuration', 'authentication', 'connection', 'sender', 'account'];
    /**
     * What a form shows for a provider without saved values.
     */
    private const BLANK = [
        'host' => '',
        'port' => 587,
        'encryption' => 'tls',
        'username' => '',
        'oauth_client_id' => '',
        'oauth_tenant' => '',
        'api_domain' => '',
        'api_region' => '',
    ];
    private const DAYS = 7;
    private const RECENT = 3;

    /**
     * Mail providers with SMTP. Services that the plugin reaches over HTTPS are only offered in that way.
     */
    private static function presets(): array
    {
        return array_diff_key(SetupPage::presets(), Providers::all(), ['mailgun-eu' => true]);
    }

    /**
     * Names of all providers to choose from, by their key.
     */
    private static function labels(): array
    {
        // The part behind the name, such as a second name, does not fit into the preview.
        $labels = array_map(
            static fn(array $preset): string => str_starts_with($preset['label'], 'Amazon')
                ? $preset['label']
                : explode(' / ', $preset['label'])[0],
            self::presets(),
        );
        return array_replace(
            $labels,
            ['gmail' => 'Google'],
            array_map(static fn(array $service): string => $service['label'], Providers::all()),
            [
                self::OTHER => __('Other provider', 's-edv-mail'),
                Settings::WEBSERVER => __('Web server', 's-edv-mail'),
            ],
        );
    }

    /**
     * Key of the provider these settings belong to, or an empty string if none is chosen yet.
     */
    private static function provider(array $settings): string
    {
        if ($settings['mailer'] !== Settings::SMTP) {
            return isset(self::labels()[$settings['mailer']]) ? $settings['mailer'] : '';
        }
        if ($settings['host'] === '') {
            return '';
        }
        $hosts = array_map(static fn(array $preset): string => $preset['host'], self::presets());
        return array_search($settings['host'], $hosts, true) ?: self::OTHER;
    }

    /**
     * Finds the provider of an email address by its domain, or by the mail server that receives for it. Returns its key in
     * provider. If the server is not the same for all customers of a hosting provider, the name of this provider and the data
     * of the server are added. Empty if nothing is known.
     */
    public static function detect(string $address): array
    {
        $domain = strtolower(substr((string) strrchr($address, '@'), 1));
        $own = self::known_domain($domain);
        if ($own !== '') {
            return ['provider' => $own];
        }
        foreach (DnsCheck::records($domain, DNS_MX) ?? [] as $record) {
            $server = strtolower((string) ($record['target'] ?? ''));
            $provider = self::known_domain($server);
            if ($provider !== '') {
                return ['provider' => $provider];
            }
            foreach (self::SAME_SERVER as $ending => $data) {
                if (str_ends_with($server, '.' . $ending)) {
                    return ['provider' => self::OTHER, 'host' => $server] + $data;
                }
            }
        }
        return [];
    }

    /**
     * What the form of the setup starts with for a new sender address: the address, and the server that detect() has found for
     * it. A user name that was the address so far follows it.
     */
    public static function draft(string $address, array $found): array
    {
        $settings = Settings::get();
        $server = self::server($found);
        return ['from' => $address] +
            ($server !== [] || $settings['username'] === $settings['from'] ? ['username' => $address] : []) +
            ($server !== [] ? ['mailer' => Settings::SMTP, 'auth' => 'password'] + $server : []);
    }

    /**
     * Provider for a host name that is or ends with one of the known domains. The longest match counts.
     */
    private static function known_domain(string $host): string
    {
        $found = '';
        foreach (array_keys(self::DOMAINS) as $domain) {
            if (str_ends_with('.' . $host, '.' . $domain) && strlen($domain) > strlen($found)) {
                $found = $domain;
            }
        }
        return self::DOMAINS[$found] ?? '';
    }

    /**
     * True if this provider gives out user names that are not the email address.
     */
    private static function own_name(string $provider): bool
    {
        return str_starts_with($provider, 'ses-');
    }

    /**
     * The saved settings with the sending method that is in effect.
     */
    private static function settings(): array
    {
        return ['mailer' => Settings::mailer()] + Settings::get();
    }

    /**
     * True if emails already go out through this provider and at least one was accepted since the main connection last changed
     * to another service, server or mailbox. Then the setup is no longer led through step by step.
     */
    public static function running(string $provider): bool
    {
        $settings = self::settings();
        return Transport::active() &&
            $provider === self::provider($settings) &&
            Log::last_accepted($settings['way_since']) !== '';
    }

    /**
     * Turns the few fields of the guide into the fields of the whole setup form. What the guide does not ask for keeps its
     * saved value, another provider brings its own server data. Saving in the guide turns sending on.
     */
    public static function input(array $fields): array
    {
        $settings = self::settings();
        $provider = sanitize_key(Settings::clean_line($fields['provider'] ?? ''));
        $input = array_intersect_key(
            $settings,
            array_flip([
                'mailer',
                'host',
                'port',
                'encryption',
                'auth',
                'username',
                'from',
                'from_name',
                'force_from',
                'force_from_name',
                'oauth_client_id',
                'oauth_tenant',
                'api_domain',
                'api_region',
            ]),
        );
        $same = $provider === self::provider($settings);
        if (!$same && isset(self::labels()[$provider])) {
            $input = array_replace(
                $input,
                [
                    'mailer' =>
                        isset(Providers::all()[$provider]) || $provider === Settings::WEBSERVER
                            ? $provider
                            : Settings::SMTP,
                    'auth' => 'password',
                    'username' => '',
                ],
                self::server(self::presets()[$provider] ?? []),
            );
        }
        // Without a user name of its own the mailbox signs in with its address. A connected account keeps its name, and
        // Amazon SES always gives out one.
        $follows = isset($fields['username'])
            ? Settings::clean_line($fields['username']) === ''
            : $settings['oauth_refresh_token'] === '';
        $input = array_replace($input, array_diff_key($fields, ['provider' => true]), ['enabled' => true]);
        if ($same && $follows && self::keeps_mailbox($fields, $settings)) {
            $input['username'] = $settings['username'];
        } elseif (isset($fields['from']) && ($follows || $input['username'] === '') && !self::own_name($provider)) {
            $input['username'] = $fields['from'];
        }
        return $input;
    }

    /**
     * True if a new sender address is only another name of the mailbox in use: the mailbox has signed in at the same server so
     * far, also if the log is empty by now, its sign-in details are still stored, and no new password was entered. After a
     * refused sign-in or without a connected account the user name follows the address instead.
     */
    private static function keeps_mailbox(array $fields, array $settings): bool
    {
        return $settings['username'] !== '' &&
            $settings['username'] === $settings['from'] &&
            Settings::secret($fields['password'] ?? '') === '' &&
            strtolower(Settings::clean_line($fields['host'] ?? $settings['host'])) === $settings['host'] &&
            Settings::ready() &&
            ($fields['auth'] ?? $settings['auth']) === $settings['auth'] &&
            // Version 1.0 did not note the mailbox yet, so there an accepted email has to do.
            get_option(Transport::MAILBOX, Log::last_accepted() !== '' ? $settings['username'] : '') ===
                $settings['username'] &&
            !self::sign_in_refused();
    }

    /**
     * True if the last email failed at the sign-in of the main connection.
     */
    private static function sign_in_refused(): bool
    {
        $last = Log::latest();
        if (($last['failure'] ?? '') !== 'authentication') {
            return false;
        }
        $connection = Log::details((array) Log::entry((int) $last['id']))['connection'] ?? '';
        return in_array($connection, ['', Connections::PRIMARY], true);
    }

    /**
     * Only the server, the port and the encryption of these values.
     */
    private static function server(array $values): array
    {
        return array_intersect_key($values, ['host' => true, 'port' => true, 'encryption' => true]);
    }

    /**
     * Shows the step that was asked for, or the first one that is still open. Once sending works that is the sender.
     */
    public static function render(): void
    {
        $settings = self::settings();
        // What was typed must not get lost with a refused form.
        $draft = Flash::take_form(get_current_user_id());
        $asked = Admin::query('step');
        $chosen = sanitize_key(Admin::query('provider') ?: Admin::query('service'));
        // While sending is off, the setup also stands in place of the step for the backup connection, which names another provider.
        $chosen = isset(self::labels()[$chosen]) && $asked !== 'backup' ? $chosen : '';
        $typed = get_transient(Actions::TYPED . get_current_user_id()) ?: [];
        if ($chosen === '' && $asked !== 'provider' && $draft === []) {
            // Whoever opens the setup anew has dropped what was typed for another provider.
            delete_transient(Actions::TYPED . get_current_user_id());
        }
        if (
            $settings['oauth_refresh_token'] !== '' &&
            $chosen === self::provider($settings) &&
            self::sign_in($chosen, $settings) === $settings['auth']
        ) {
            // The connected account only counts for the user name it signed in with.
            unset($typed['username']);
        }
        $form = array_replace($settings, $chosen !== '' ? array_filter($typed) : [], $draft);
        $provider = $chosen !== '' ? $chosen : self::provider($form);
        $step = match (true) {
            $provider === '' || $asked === 'provider' => 'provider',
            $draft !== [] || $asked === 'sender' || $chosen !== '' || !Transport::active() => 'sender',
            in_array($asked, ['test', 'sent', 'missing', 'care'], true) => $asked,
            default => 'sender',
        };
        $testing = self::STEPS[$step] === 3;
        $running = self::running($provider);
        // An account that was only connected again is tested on the overview, like every change of a setup that works.
        $renewed =
            $running &&
            $step === 'test' &&
            isset(Settings::OAUTH_HOSTS[self::sign_in($provider, $settings)]) &&
            self::tested() === [];
        if ($step === 'provider' && !Settings::ready()) {
            SetupPage::takeover();
        }
        ?>
        <div class="s-edv-mail-guide" data-step="<?php echo esc_attr($step); ?>">
            <section class="s-edv-mail-ask" id="<?php echo esc_attr(self::NOW); ?>">
                <?php
                if (!$renewed && ($step !== 'sender' || !$running)) {
                    self::progress(self::STEPS[$step]);
                }
                match ($step) {
                    'provider' => self::choose($provider, $draft['from'] ?? ($typed['from'] ?? '')),
                    'sender' => self::sender(
                        $settings,
                        $form,
                        $provider,
                        $draft === [] && $chosen === '' && Settings::ready() && !Settings::enabled(),
                    ),
                    default => self::shared($step, $renewed ? Admin::OVERVIEW : Admin::SETUP, true),
                };
        ?>
            </section>
            <?php self::side($form, self::via($form, $provider), $testing || self::result($step) !== [] ? self::recipient() : '', self::result($step)); ?>
        </div>
        <?php
        if ($step === 'provider') {
            SetupPage::no_access();
            self::moving();
        }
    }

    /**
     * Prints one of the steps that the setup and the overview have in common. $page is the screen it stands on, and $setup
     * tells that the test belongs to a setup, which then goes on to the question about alerts. Only an accepted
     * test has something to ask about, after any other one the way back in the browser leads to its form as well.
     */
    private static function shared(string $step, string $page, bool $setup): void
    {
        match (true) {
            $step === 'care' => self::care($page, $setup),
            $step === 'test', (self::tested()['failure'] ?? '') !== '' => self::test($page, $setup),
            $step === 'sent' => self::sent($page, $setup),
            default => self::missing($page, $setup),
        };
    }

    /**
     * True if the overview shows one of the steps instead of its cards.
     */
    public static function on_overview(): bool
    {
        return in_array(Admin::query('step'), self::SHARED, true);
    }

    /**
     * Address of a step on the screen $page. The overview also has to know whether it belongs to a setup.
     */
    public static function step_url(string $page, string $step, bool $setup = false): string
    {
        return Admin::url($page, ['step' => $step] + ($setup && $page === Admin::OVERVIEW ? ['setup' => '1'] : [])) .
            '#' .
            self::NOW;
    }

    /**
     * The address suggested for the test email: the one of the last test, or the address of the user.
     */
    public static function recipient(): string
    {
        $to = (string) get_transient(Actions::TEST_TO . get_current_user_id());
        return $to !== '' ? $to : wp_get_current_user()->user_email;
    }

    /**
     * Prints the field for the address that gets the test email.
     */
    public static function recipient_field(): void
    {
        ?>
        <label class="s-edv-mail-label" for="s-edv-mail-test-to"><?php esc_html_e('Send the test email to', 's-edv-mail'); ?></label>
        <input class="regular-text" id="s-edv-mail-test-to" name="to" type="email" required value="<?php echo esc_attr(self::recipient()); ?>">
        <?php
    }

    /**
     * Entry of the log for the last test email of this user with the saved settings, or an empty array.
     */
    private static function tested(): array
    {
        $id = (int) get_transient(Actions::TESTED . get_current_user_id());
        return $id > 0 ? Log::entry($id) ?? [] : [];
    }

    /**
     * Entry of the log that the email next to a step shows: the last test. The form for a new test only shows a failed one.
     */
    private static function result(string $step): array
    {
        $tested = in_array($step, ['test', 'sent', 'missing', 'care'], true) ? self::tested() : [];
        return $step === 'test' && ($tested['failure'] ?? '') === '' ? [] : $tested;
    }

    /**
     * Prints the email next to the question, as recipients see it. $via is the way it takes, $last the entry of the log with
     * its result.
     */
    private static function side(array $form, string $via, string $to, array $last): void
    {
        ?>
        <div class="s-edv-mail-side">
            <div class="s-edv-mail-side-in">
                <?php
                self::preview(
                    [
                    'name' => $form['from_name'],
                    'from' => $form['from'],
                    'to' => $to,
                    'subject' => __('Test email', 's-edv-mail'),
                    ],
                    $via,
                    $last,
                );
                ?>
                <p><?php esc_html_e('This is how recipients see the sender.', 's-edv-mail'); ?></p>
            </div>
        </div>
        <?php
    }

    /**
     * Prints how far the setup, or the assistant with this number of steps, is, as a text and as a bar below it.
     */
    public static function progress(int $step, int $steps = 4): void
    {
        echo '<p class="s-edv-mail-count">' .
            /* translators: 1: number of the current step, 2: number of all steps. */
            esc_html(sprintf(__('Step %1$d of %2$d', 's-edv-mail'), $step, $steps)) .
            '</p>';
        echo '<div class="s-edv-mail-progress" aria-hidden="true">';
        for ($i = 1; $i <= $steps; ++$i) {
            echo '<span' . ($i <= $step ? ' class="is-done"' : '') . '></span>';
        }
        echo '</div>';
    }

    /**
     * Prints the question of the current step with its explanation and the notices that belong to it.
     */
    public static function question(string $title, string $text, string $help = ''): void
    {
        ?>
        <div class="s-edv-mail-head">
            <h2 tabindex="-1"><?php echo esc_html($title); ?></h2>
            <?php Help::button($help); ?>
        </div>
        <p class="s-edv-mail-intro"><?php echo esc_html($text); ?></p>
        <?php
        Admin::notices('test');
    }

    /**
     * Prints a quiet link to an earlier step or screen.
     */
    public static function back(string $url, string $label): void
    {
        echo '<a class="s-edv-mail-back" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /**
     * Prints buttons for these providers, which send the form around them. $chosen is the one in use.
     */
    private static function tiles(array $providers, string $chosen): void
    {
        $labels = self::labels();
        ?>
        <ul class="s-edv-mail-providers">
            <?php foreach ($providers as $provider) : ?>
                <li><button type="submit" name="provider" value="<?php echo esc_attr($provider); ?>" formnovalidate<?php echo $provider === $chosen ? ' aria-current="true"' : ''; ?>>
                    <span class="s-edv-mail-initial" aria-hidden="true"><?php echo esc_html($provider === self::OTHER ? '…' : self::initial($labels[$provider])); ?></span>
                    <?php echo esc_html($labels[$provider]); ?>
                </button></li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    /**
     * Prints the common providers as tiles and all others folded away. $chosen is the one in use.
     */
    private static function providers(array $tiles, array $others, string $chosen): void
    {
        self::tiles($tiles, $chosen);
        ?>
        <details class="s-edv-mail-more"<?php echo in_array($chosen, $others, true) ? ' open' : ''; ?>>
            <summary><?php esc_html_e('All providers and mail services', 's-edv-mail'); ?></summary>
            <?php self::tiles($others, $chosen); ?>
        </details>
        <?php
    }

    /**
     * First letter of a name. The styles show it in upper case.
     */
    private static function initial(string $name): string
    {
        return mb_substr($name, 0, 1);
    }

    /**
     * Keys of the providers that are not among the tiles, first those with a mailbox and then the mail services.
     */
    private static function others(): array
    {
        return array_merge(array_diff(array_keys(self::presets()), self::TILES), array_keys(Providers::all()));
    }

    /**
     * Prints the step “Provider”: a field that finds it by the email address, then the common ones, all others folded away. A
     * typed address goes along with every button.
     */
    private static function choose(string $chosen, string $address): void
    {
        self::question(
            __('Who hosts your email?', 's-edv-mail'),
            __('Enter the email address of the sender or choose the provider. The plugin fills in server and port.', 's-edv-mail'),
            'method',
        );
        Fields::form_open('s_edv_mail_detect', 's_edv_mail_detect');
        ?>
            <label class="s-edv-mail-label" for="s-edv-mail-address"><?php esc_html_e('Sender email address', 's-edv-mail'); ?></label>
            <input class="regular-text" id="s-edv-mail-address" name="address" type="email" required placeholder="website@example.com" value="<?php echo esc_attr($address); ?>">
            <?php
// The first button of a form is the one that the Enter key presses.
            submit_button(__('Find provider', 's-edv-mail'), 'primary', 'submit', false);
            self::providers(self::TILES, self::others(), $chosen);
            ?>
        </form>
        <?php
    }

    /**
     * Prints the folded card with the import of a settings file from another website. After a refused file the address leads to
     * its field, which opens the card.
     */
    private static function moving(): void
    {
        Fields::fold_open(
            __('Import the settings from another website', 's-edv-mail'),
            __('On the other website, export the settings in the “Options” tab. Choose the file here.', 's-edv-mail'),
            'transfer',
            absint(Admin::query('lost')) > 0,
        );
        echo '<div class="s-edv-mail-way">';
        OptionsPage::import_form(Admin::SETUP);
        echo '</div>';
        Fields::fold_close();
    }

    /**
     * How the website signs in at this provider: the way asked for in the address, the saved one, or the one to start with.
     * Empty for a mail service and the web server. Google starts with an app password, because its account needs an app of
     * one's own. Microsoft no longer accepts passwords.
     */
    private static function sign_in(string $provider, array $form): string
    {
        if (isset(Providers::all()[$provider]) || $provider === Settings::WEBSERVER) {
            return '';
        }
        $offered = self::account($provider);
        $asked = Admin::query('auth');
        return match (true) {
            $asked !== '' && in_array($asked, ['password', $offered], true) => $asked,
            $provider === self::provider($form) => $form['auth'],
            $offered === 'microsoft' => 'microsoft',
            default => 'password',
        };
    }

    /**
     * The account a provider can be connected with, google or microsoft. Empty if there is none or WordPress is too old.
     */
    private static function account(string $provider): string
    {
        return Connections::oauth_available() ? self::SIGN_IN[$provider] ?? '' : '';
    }

    /**
     * Prints the step “Sender” with the sign-in details this provider needs. While sending works with it, the same form
     * changes the mailbox and the sender. $off tells that everything is saved and only sending is turned off.
     */
    private static function sender(array $settings, array $form, string $provider, bool $off): void
    {
        $auth = self::sign_in($provider, $form);
        $oauth = isset(Settings::OAUTH_HOSTS[$auth]);
        // Everything saved belongs to the provider it was entered for.
        $same = $provider === self::provider($settings);
        $connected = $oauth && $same && $auth === $settings['auth'] && Settings::ready();
        $running = self::running($provider);
        if ($provider !== self::provider($form)) {
            $form = array_replace($form, self::BLANK);
        }
        self::sender_question($provider, $auth, $running && (!$oauth || $connected));
        $hidden = ['section' => 'setup', 'guided' => '1', 's_edv_mail[provider]' => $provider];
        if ($off) {
            Fields::form_open('s_edv_mail_save', 's_edv_mail_save', $hidden);
            // A test copy sends nothing while sending is off either. The notice above says so.
            if (SiteCopy::state() !== 'copy') {
                echo '<p class="s-edv-mail-next is-warn">' .
                    esc_html__('Everything is saved, but sending is off. WordPress still sends its emails without this plugin.', 's-edv-mail') .
                    '</p>';
            }
            submit_button(__('Turn on sending', 's-edv-mail'), 'primary', 'submit', false);
            echo '</form>';
        }
        Fields::form_open(
            's_edv_mail_save',
            's_edv_mail_save',
            $hidden + ($auth !== '' ? ['s_edv_mail[auth]' => $auth] : []) + ($oauth ? ['connect' => '1'] : []),
        );
        if ($oauth && Transport::active()) {
            echo '<p class="s-edv-mail-next is-warn">' .
                esc_html(
                    $connected
                        ? __('If you change the details of your app, such as the client ID or the client secret, saving turns sending off until the account is connected again. Until then WordPress sends its emails as it does without this plugin.', 's-edv-mail')
                        : __('Saving turns the current sending off. After the sign-in at the provider it is on again. Until then WordPress sends its emails as it does without this plugin.', 's-edv-mail'),
                ) .
                '</p>';
        }
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php self::sender_fields($settings, $form, $provider, $auth, $same); ?>
        </tbody></table>
        <div class="s-edv-mail-buttons">
            <?php
            submit_button(
                match (true) {
                    $oauth && !$connected => __('Save and connect account', 's-edv-mail'),
                    $running => __('Save', 's-edv-mail'),
                    default => __('Save and continue', 's-edv-mail'),
                },
                'primary',
                'submit',
                false,
            );
            if ($running) {
                echo '<a class="button" href="' .
                    esc_url(self::step_url(Admin::OVERVIEW, 'test')) .
                    '">' .
                    esc_html__('Send test email', 's-edv-mail') .
                    '</a>';
            }
            if (Settings::fixed_host() === '') {
                self::back(
                    self::step_url(Admin::SETUP, 'provider'),
                    $same ? __('Change provider', 's-edv-mail') : __('Back', 's-edv-mail'),
                );
            }
            self::other_sign_in($provider, $auth);
            ?>
        </div>
        </form>
        <?php
        self::sender_actions($connected, $same && Settings::enabled());
    }

    /**
     * Prints the title of the step “Sender” with its explanation. $running tells that emails already go out this way.
     */
    private static function sender_question(string $provider, string $auth, bool $running): void
    {
        $service = Providers::all()[$provider] ?? null;
        $oauth = isset(Settings::OAUTH_HOSTS[$auth]);
        self::question(
            match (true) {
                $provider === Settings::WEBSERVER => __('Who is the sender?', 's-edv-mail'),
                $running && $service !== null => __('Mail service and sender', 's-edv-mail'),
                $running => __('Mailbox and sender', 's-edv-mail'),
                $provider === self::OTHER => __('Connect your mail server', 's-edv-mail'),
                /* translators: %s: name of a mail provider or mail service. */
                default => sprintf(__('Connect %s', 's-edv-mail'), self::labels()[$provider]),
            },
            match (true) {
                $running => sprintf(
                    /* translators: %s: name of a mail provider, mail service or mail server. */
                    __('Your emails go out through %s. Changes take effect when you save.', 's-edv-mail'),
                    self::via(self::settings(), $provider),
                ),
                $oauth => __('The provider asks for an app of your own. The help next to the title shows every step.', 's-edv-mail'),
                $service !== null => $service['hint'],
                default => __('The emails of your website show this address as the sender.', 's-edv-mail'),
            },
            match (true) {
                $oauth => $auth,
                $service !== null => 'service',
                default => 'sender',
            },
        );
    }

    /**
     * Prints the fields of the step “Sender”. $same tells that the saved values belong to this provider.
     */
    private static function sender_fields(
        array $settings,
        array $form,
        string $provider,
        string $auth,
        bool $same,
    ): void {
        $service = Providers::all()[$provider] ?? null;
        $named = $provider === self::OTHER && Settings::fixed_host() === '';
        if ($named) {
            self::server_fields($form);
        }
        if (isset(Settings::OAUTH_HOSTS[$auth])) {
            self::app_fields(
                $form,
                $auth,
                $same && $settings['auth'] === $auth ? $settings['oauth_client_secret'] : '',
            );
        }
        Fields::text('s_edv_mail[from]', __('Email address', 's-edv-mail'), $form['from'], [
            'type' => 'email',
            'required' => true,
            'placeholder' => 'website@example.com',
        ]);
        $password = $auth === 'password';
        $connected = !$password && $same && $settings['oauth_refresh_token'] !== '';
        $asks_name = !in_array($auth, ['', 'none'], true) && Settings::fixed_username() === '';
        // With a known provider hardly anybody needs the user name, so it comes last and folded away there.
        $name_first = $provider === self::OTHER || self::own_name($provider);
        if ($asks_name && $name_first) {
            self::user_name($provider, $form, $connected);
        }
        if ($password) {
            $host = $named ? $form['host'] : self::presets()[$provider]['host'] ?? $settings['host'];
            self::password(
                $provider,
                $same && $form['host'] === $settings['host'] ? $settings['password'] : '',
                Settings::password_bound_to($host),
            );
        }
        if ($service !== null) {
            self::service($service, $form, $same ? $settings : [], Settings::api_key_bound_to($provider));
        }
        Fields::text('s_edv_mail[from_name]', __('Sender name', 's-edv-mail'), $form['from_name']);
        if ($asks_name && !$name_first) {
            ?>
            <tr><td>
                <details class="s-edv-mail-more"<?php echo $connected || self::needs_name($provider, $form) ? ' open' : ''; ?>>
                    <summary><?php esc_html_e('User name (optional)', 's-edv-mail'); ?></summary>
                    <table class="form-table" role="presentation"><tbody>
                        <?php self::user_name($provider, $form, $connected); ?>
                    </tbody></table>
                </details>
            </td></tr>
            <?php
        }
    }

    /**
     * True if the user name of a known provider should be in view: the provider often gives out one of its own, another one
     * than the email address was entered, or the last test failed at the sign-in.
     */
    private static function needs_name(string $provider, array $form): bool
    {
        return in_array($provider, ['mittwald', 'mailbox'], true) ||
            !in_array($form['username'], ['', $form['from']], true) ||
            (self::tested()['failure'] ?? '') === 'authentication';
    }

    /**
     * Prints the server of a provider that the plugin does not know.
     */
    private static function server_fields(array $form): void
    {
        Fields::text('s_edv_mail[host]', __('SMTP server', 's-edv-mail'), $form['host'], [
            'placeholder' => 'smtp.example.com',
            'required' => true,
            'description' => __('Many providers call it outgoing mail server.', 's-edv-mail'),
        ]);
        Fields::port('s_edv_mail', $form['port'], $form['encryption']);
    }

    /**
     * Prints the fields of the app that a Google or Microsoft account is connected with. $saved is its stored
     * secret.
     */
    private static function app_fields(array $form, string $auth, string $saved): void
    {
        SetupPage::redirect_row($auth === 'microsoft');
        Fields::text('s_edv_mail[oauth_client_id]', __('Client ID', 's-edv-mail'), $form['oauth_client_id'], [
            'required' => true,
        ]);
        Fields::secret('s_edv_mail[oauth_client_secret]', __('Client secret', 's-edv-mail'), $saved, [
            'required' => Vault::unlock($saved) === '',
        ]);
        if ($auth === 'microsoft') {
            Fields::text('s_edv_mail[oauth_tenant]', __('Tenant', 's-edv-mail'), $form['oauth_tenant'], [
                'placeholder' => 'common',
                'description' => __('Directory (tenant) ID of the Microsoft Entra app, or common, organizations, consumers.', 's-edv-mail'),
            ]);
        }
    }

    /**
     * Prints the user name of a mailbox. It is optional, because it is usually the email address, except where the provider
     * gives out its own. For an account that is already connected it is always shown, because the connection only holds for
     * this name. So it does not change along with the sender address.
     */
    private static function user_name(string $provider, array $form, bool $connected = false): void
    {
        $own = self::own_name($provider);
        Fields::text(
            's_edv_mail[username]',
            $own ? __('User name', 's-edv-mail') : __('User name (optional)', 's-edv-mail'),
            $connected || $form['username'] !== $form['from'] ? $form['username'] : '',
            $own
                ? ['required' => true]
                : [
                    'description' => match ($provider) {
                        'mittwald' => __('Only needed if your address is not an alias of the mailbox. Then enter the number of the mailbox, for example p100001p1.', 's-edv-mail'),
                        'mailbox' => __('If the address belongs to your own domain, enter the main address of your account here.', 's-edv-mail'),
                        default => __('Only needed if it is not the email address.', 's-edv-mail'),
                    },
                ],
        );
    }

    /**
     * Prints the password of a mailbox with a hint which one this provider means. $saved is the one stored for its
     * server, $fixed that wp-config.php holds it.
     */
    private static function password(string $provider, string $saved, bool $fixed): void
    {
        if ($fixed) {
            Fields::info(
                __('Password', 's-edv-mail'),
                __('Set in wp-config.php (S_EDV_MAIL_PASSWORD)', 's-edv-mail'),
                'is-good',
            );
            return;
        }
        Fields::secret('s_edv_mail[password]', __('Password', 's-edv-mail'), $saved, [
            'required' => Vault::unlock($saved) === '',
            'description' => match (true) {
                $provider === 'gmail' => __('Google needs an app password. You create it in your Google account under “Security”. Two-step verification has to be on for this.', 's-edv-mail'),
                $provider === 'ionos', $provider === 'strato' => __('Enter the password of the mailbox, not the one for your customer account.', 's-edv-mail'),
                $provider === 'posteo' => __('Posteo needs an app password, which you create in the settings of your account.', 's-edv-mail'),
                self::own_name($provider) => __('The user name and password are the “SMTP credentials” from the Amazon SES console.', 's-edv-mail'),
                isset(self::SIGN_IN[$provider]) && !Connections::oauth_available() => __('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail'),
                default => __('Stored encrypted in the database. Many providers need an app password here, which you create in your account there.', 's-edv-mail'),
            },
        ]);
    }

    /**
     * Prints the sign-in details of a mail service. $saved holds the stored ones, $fixed tells that wp-config.php holds the key.
     */
    private static function service(array $service, array $form, array $saved, bool $fixed): void
    {
        if ($fixed) {
            Fields::info(
                __('API key', 's-edv-mail'),
                __('Set in wp-config.php (S_EDV_MAIL_API_KEY)', 's-edv-mail'),
                'is-good',
            );
        } else {
            Fields::secret('s_edv_mail[api_key]', __('API key', 's-edv-mail'), $saved['api_key'] ?? '', [
                'required' => Vault::unlock($saved['api_key'] ?? '') === '',
                'description' => __('Stored encrypted in the database.', 's-edv-mail'),
            ]);
        }
        if ($service['secret']) {
            Fields::secret(
                's_edv_mail[api_secret]',
                __('Secret key', 's-edv-mail'),
                $saved['api_secret'] ?? '',
                ['required' => Vault::unlock($saved['api_secret'] ?? '') === ''],
            );
        }
        if ($service['domain']) {
            Fields::text('s_edv_mail[api_domain]', __('Sending domain', 's-edv-mail'), $form['api_domain'], [
                'placeholder' => 'mg.example.com',
                'required' => true,
                'description' => __('The domain you added and confirmed in your account at the mail service.', 's-edv-mail'),
            ]);
        }
        if ($service['regions']) {
            Fields::select(
                's_edv_mail[api_region]',
                __('Region', 's-edv-mail'),
                [
                    '' => __('Standard', 's-edv-mail'),
                    'eu' => __('European Union', 's-edv-mail'),
                ],
                $form['api_region'],
                [
                    'description' => __('Choose the European Union only if your account or sending domain at the mail service was set up for it.', 's-edv-mail'),
                ],
            );
        }
    }

    /**
     * Prints the link to the other way of signing in at this provider, if there is one.
     */
    private static function other_sign_in(string $provider, string $auth): void
    {
        $account = self::account($provider);
        [$other, $label] = match (true) {
            $auth === 'google' => ['password', __('Use an app password instead', 's-edv-mail')],
            $auth === 'none' => ['password', __('Sign in with user name and password', 's-edv-mail')],
            $auth === 'password' && $account === 'google' => [
                'google',
                __('Connect a Google account instead (needs an app of your own)', 's-edv-mail'),
            ],
            $auth === 'password' && $account !== '' => [$account, __('Connect an account instead', 's-edv-mail')],
            default => ['', ''],
        };
        if ($other !== '') {
            echo '<a href="' .
                esc_url(Admin::url(Admin::SETUP, ['provider' => $provider, 'auth' => $other]) . '#' . self::NOW) .
                '">' .
                esc_html($label) .
                '</a>';
        }
    }

    /**
     * Prints the actions below the step “Sender”: connecting an account again, and turning sending off.
     */
    private static function sender_actions(bool $connected, bool $enabled): void
    {
        if ($connected) {
            Fields::form_open('s_edv_mail_oauth', 's_edv_mail_oauth', ['operation' => 'connect']);
            echo '<p>' .
                esc_html__('If the provider refuses the sign-in, connect the account again.', 's-edv-mail') .
                '</p>';
            submit_button(__('Connect account again', 's-edv-mail'), 'secondary', 'submit', false);
            echo '</form>';
        }
        if ($enabled) {
            Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'off']);
            // On a test copy WordPress does not take over: the plugin goes on stopping and logging the emails.
            $question = [];
            if (SiteCopy::state() !== 'copy') {
                echo '<p>' .
                    esc_html__('Sending can be turned off at any time. The settings stay saved, and WordPress then sends its emails without this plugin.', 's-edv-mail') .
                    '</p>';
                $question = [
                    'data-confirm' => __('Turn off sending? WordPress then sends its emails without this plugin, and they no longer appear in the email log.', 's-edv-mail'),
                ];
            }
            submit_button(__('Turn off sending', 's-edv-mail'), 'secondary', 'submit', false, $question);
            echo '</form>';
        }
    }

    /**
     * True if the last test failed at the sign-in details. Then the step “Test” has a button of its own that leads to them.
     */
    public static function fixable(): bool
    {
        return in_array(self::tested()['failure'] ?? '', self::FIXABLE, true);
    }

    /**
     * Prints the form for the test email. After a test that failed at the sign-in details they come first, because another
     * test without a correction ends the same way.
     */
    private static function test(string $page, bool $setup): void
    {
        $fixable = self::fixable();
        self::question(
            __('Where should the test email go?', 's-edv-mail'),
            __('A test email shows whether emails really arrive.', 's-edv-mail'),
            'test',
        );
        if ($fixable) {
            echo '<div class="s-edv-mail-buttons"><a class="button button-primary" href="' .
                esc_url(Admin::place('setup')[0]) .
                '">' .
                esc_html__('Change the sign-in details', 's-edv-mail') .
                '</a></div>';
        }
        Fields::form_open('s_edv_mail_test_mail', 's_edv_mail_test_mail', [
            'page' => $page,
            'setup' => $setup ? '1' : '',
        ]);
        self::recipient_field();
        ?>
            <div class="s-edv-mail-buttons">
                <?php
                if ($fixable) {
                    submit_button(__('Send another test', 's-edv-mail'), 'secondary', 'submit', false);
                } else {
                    submit_button(__('Send test email', 's-edv-mail'), 'primary', 'submit', false);
                }
                self::back(
                    $page === Admin::OVERVIEW ? Admin::url(Admin::OVERVIEW) : self::step_url(Admin::SETUP, 'sender'),
                    __('Back', 's-edv-mail'),
                );
                ?>
            </div>
        </form>
        <?php
    }

    /**
     * Where a confirmed test leads: in a setup to the question about alerts as long as nobody gets any, otherwise to the
     * overview.
     */
    private static function arrived(string $page, bool $setup): string
    {
        return $setup && Alerts::channels() === [] ? self::step_url($page, 'care', true) : Admin::url(Admin::OVERVIEW);
    }

    /**
     * Prints the question whether the accepted test email arrived.
     */
    private static function sent(string $page, bool $setup): void
    {
        self::question(
            __('Did it arrive?', 's-edv-mail'),
            __('Check the inbox and the spam folder. It can take a few minutes.', 's-edv-mail'),
            'test',
        );
        ?>
        <div class="s-edv-mail-buttons">
            <a class="button button-primary" href="<?php echo esc_url(self::arrived($page, $setup)); ?>"><?php esc_html_e('Yes, it arrived', 's-edv-mail'); ?></a>
            <a class="button" href="<?php echo esc_url(self::step_url($page, 'missing', $setup)); ?>"><?php esc_html_e('No, what now?', 's-edv-mail'); ?></a>
        </div>
        <?php
    }

    /**
     * Prints what to do about an accepted test email that did not arrive.
     */
    private static function missing(string $page, bool $setup): void
    {
        $states = array_column(DnsCheck::last()['rows'] ?? [], 'state');
        $dns = Admin::place('dns');
        self::question(
            __('The email is missing', 's-edv-mail'),
            __('The mail server or mail service accepted it. It can still be on its way, or it was filtered out afterwards.', 's-edv-mail'),
            'test',
        );
        ?>
        <ol class="s-edv-mail-steps">
            <li><?php esc_html_e('Check your spam folder and wait ten minutes.', 's-edv-mail'); ?></li>
            <li><?php /* translators: %s: email address. */ echo esc_html(sprintf(__('Check the address for typos: %s', 's-edv-mail'), self::recipient())); ?></li>
            <li>
                <?php
                echo esc_html(
                    match (true) {
                        array_intersect(['critical', 'bad'], $states) !== [] => __('The DNS records of the sender domain have a problem. Receiving servers may filter your emails out because of it.', 's-edv-mail'),
                        $states === [] || in_array('open', $states, true) => __('Check the DNS records of the sender domain. If an entry can be improved, receiving servers may filter your emails out.', 's-edv-mail'),
                        default => __('The check found no problem in the DNS records, so they are probably not the reason.', 's-edv-mail'),
                    },
                );
                ?>
                <a href="<?php echo esc_url($dns[0]); ?>"><?php echo esc_html($dns[1]); ?></a>
            </li>
            <li><?php esc_html_e('Send the test to an address at another provider. If it arrives there, the provider of the first address probably filters your emails out.', 's-edv-mail'); ?></li>
        </ol>
        <div class="s-edv-mail-buttons">
            <a class="button button-primary" href="<?php echo esc_url(self::step_url($page, 'test', $setup)); ?>"><?php esc_html_e('Send another test', 's-edv-mail'); ?></a>
            <a class="button" href="<?php echo esc_url(self::arrived($page, $setup)); ?>"><?php esc_html_e('Yes, it arrived', 's-edv-mail'); ?></a>
            <?php
            if ($setup) {
                self::back(self::arrived($page, $setup), __('Continue without confirmation', 's-edv-mail'));
            }
            ?>
        </div>
        <?php
    }

    /**
     * Prints the question who hears about a failed email. It suggests the saved address or the one of the user, but not the one
     * of the last test, which can belong to a customer. A setup can be finished without alerts, the box below counts either way.
     * After a refused address the form shows what was entered.
     */
    private static function care(string $page, bool $setup): void
    {
        $entered = get_transient(Actions::CARE . get_current_user_id());
        delete_transient(Actions::CARE . get_current_user_id());
        $to = (string) ($entered['to'] ?? (Alerts::config()['email']['to'] ?? ''));
        // Without a kept copy a failed email cannot be sent again, so the setup suggests it.
        $suggested = $setup || Settings::get()['keep_failed'];
        $keep = $entered['keep'] ?? $suggested;
        self::question(
            __('Who should know when an email fails?', 's-edv-mail'),
            __('Nobody notices a missing email on their own. This address gets a message with the reason.', 's-edv-mail'),
            'alerts',
        );
        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', [
            'section' => 'care',
            'page' => $page,
            'setup' => $setup ? '1' : '',
        ]);
        ?>
            <label class="s-edv-mail-label" for="s-edv-mail-alert-to"><?php esc_html_e('Send alerts to', 's-edv-mail'); ?></label>
            <input class="regular-text" id="s-edv-mail-alert-to" name="alert_to" type="email" required value="<?php echo esc_attr($to !== '' ? $to : wp_get_current_user()->user_email); ?>">
            <?php if (!self::has_backup() && array_diff_key(Alerts::channels(), ['email' => '']) === []) : ?>
                <p class="description"><?php esc_html_e('If the mail server itself has a problem, this message does not arrive either. WordPress then shows the problem in the dashboard after you sign in.', 's-edv-mail'); ?></p>
            <?php endif; ?>
            <p><label><input type="checkbox" name="keep_failed" value="1"<?php checked($keep); ?>> <?php esc_html_e('Keep the content of failed emails encrypted, so they can be sent again', 's-edv-mail'); ?></label></p>
            <div class="s-edv-mail-buttons">
                <?php
                submit_button(__('Turn on alerts', 's-edv-mail'), 'primary', 'submit', false);
                if ($setup) {
                    submit_button(__('Finish without alerts', 's-edv-mail'), 'secondary', 'without_alert', false, [
                        'formnovalidate' => 'formnovalidate',
                    ]);
                } else {
                    self::back(Admin::url(Admin::OVERVIEW), __('Back', 's-edv-mail'));
                }
                ?>
            </div>
        </form>
        <?php
    }

    /**
     * True if a usable backup connection is chosen.
     */
    public static function has_backup(): bool
    {
        return isset(Connections::labels()[Settings::get()['backup']]);
    }

    /**
     * True if alerts only go out by email through the main connection and no backup connection steps in. Then nobody hears about
     * an outage of the main connection.
     */
    public static function alert_needs_main(): bool
    {
        return !self::has_backup() &&
            array_keys(Alerts::channels()) === ['email'] &&
            Alerts::config()['email']['connection'] === Connections::PRIMARY;
    }

    /**
     * Prints the step “Backup connection”: the choice of a provider, the short form for it, or the connection that is already
     * there. A connection cannot use a Google or Microsoft account, so there is no tile for Microsoft.
     */
    private static function backup(string $provider): void
    {
        if (self::has_backup()) {
            self::backup_ready(Settings::get()['backup']);
            return;
        }
        if ($provider !== '') {
            self::backup_form($provider);
            return;
        }
        self::question(
            __('How should emails go out if the main connection fails?', 's-edv-mail'),
            __('Choose another provider if you can. Then an outage does not stop both.', 's-edv-mail'),
        );
        ?>
        <form action="<?php echo esc_url(admin_url('admin.php') . '#' . self::NOW); ?>" method="get">
            <input type="hidden" name="page" value="<?php echo esc_attr(Admin::OVERVIEW); ?>">
            <input type="hidden" name="step" value="backup">
            <?php self::providers(array_diff(self::TILES, self::NO_BACKUP), array_diff(self::others(), self::NO_BACKUP), ''); ?>
        </form>
        <div class="s-edv-mail-buttons"><?php self::back(Admin::url(Admin::OVERVIEW), __('Back', 's-edv-mail')); ?></div>
        <?php
    }

    /**
     * The provider chosen for the backup connection, or an empty string if there is none or a connection cannot use it.
     */
    public static function backup_provider(string $provider): string
    {
        $provider = sanitize_key($provider);
        return $provider !== Settings::WEBSERVER &&
            isset(self::labels()[$provider]) &&
            !in_array($provider, self::NO_BACKUP, true)
            ? $provider
            : '';
    }

    /**
     * Prints the short form for the backup connection. After a refusal it shows what was typed.
     */
    private static function backup_form(string $provider): void
    {
        $draft = get_transient(Actions::BACKUP . get_current_user_id());
        delete_transient(Actions::BACKUP . get_current_user_id());
        $service = Providers::all()[$provider] ?? null;
        $form =
            (is_array($draft) ? $draft : []) + ['from' => $service !== null ? Settings::get()['from'] : ''] +
            self::BLANK;
        self::question(
            $provider === self::OTHER
                ? __('Connect the second mail server', 's-edv-mail')
            /* translators: %s: name of a mail provider or mail service. */
                : sprintf(__('Connect %s as backup', 's-edv-mail'), self::labels()[$provider]),
            $service['hint'] ??
                __('Emails that go out this way carry the address of this mailbox as sender.', 's-edv-mail'),
        );
        Fields::form_open('s_edv_mail_backup', 's_edv_mail_backup', ['s_edv_mail[provider]' => $provider]);
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            if ($provider === self::OTHER) {
                self::server_fields($form);
            }
            Fields::text(
                's_edv_mail[from]',
                $service !== null ? __('Sender address', 's-edv-mail') : __('Email address', 's-edv-mail'),
                $form['from'],
                ['type' => 'email', 'required' => true, 'placeholder' => 'website@example.com'],
            );
            if ($service !== null) {
                self::service($service, $form, [], false);
            } elseif (self::own_name($provider)) {
                self::user_name($provider, $form);
                self::password($provider, '', false);
            } else {
                self::password($provider, '', false);
                self::user_name($provider, $form);
            }
            Fields::text('to', __('Send the test email to', 's-edv-mail'), self::recipient(), [
            'type' => 'email',
            'required' => true,
            'id' => 's-edv-mail-test-to',
            ]);
            ?>
        </tbody></table>
        <div class="s-edv-mail-buttons">
            <?php
            submit_button(__('Save and test', 's-edv-mail'), 'primary', 'submit', false);
            self::back(self::step_url(Admin::OVERVIEW, 'backup'), __('Back', 's-edv-mail'));
            ?>
        </div>
        </form>
        <?php
    }

    /**
     * Prints the backup connection that is in use, with a test email through it alone.
     */
    private static function backup_ready(string $key): void
    {
        $connections = Admin::place('connections');
        self::question(
            __('Your backup connection', 's-edv-mail'),
            sprintf(
                /* translators: %s: name of a connection. */
                __('“%s” takes over if the main connection fails. The test email only uses this connection.', 's-edv-mail'),
                Connections::labels()[$key],
            ),
        );
        Fields::form_open('s_edv_mail_test_mail', 's_edv_mail_test_mail', ['page' => Admin::OVERVIEW, 'via' => $key]);
        self::recipient_field();
        ?>
            <div class="s-edv-mail-buttons">
                <?php submit_button(__('Send test email', 's-edv-mail'), 'primary', 'submit', false); ?>
                <a href="<?php echo esc_url($connections[0]); ?>"><?php echo esc_html($connections[1]); ?></a>
                <?php self::back(Admin::url(Admin::OVERVIEW), __('To the overview', 's-edv-mail')); ?>
            </div>
        </form>
        <?php
    }

    /**
     * Sender address and name of the way that the email next to the step “Backup connection” shows.
     */
    private static function backup_side(string $provider, array $settings): array
    {
        if (self::has_backup()) {
            $connection = Connections::all()[$settings['backup']];
            return [$connection['from'] !== '' ? $connection['from'] : $settings['from'], $connection['label']];
        }
        return match (true) {
            $provider === '' || isset(Providers::all()[$provider]) => [
                $settings['from'],
                self::labels()[$provider] ?? '',
            ],
            $provider === self::OTHER => ['', 'SMTP'],
            default => ['', self::labels()[$provider]],
        };
    }

    /**
     * Turns the short form for the backup connection into the fields of an additional connection. The provider brings its own
     * server data, only another server is taken from the form.
     */
    public static function backup_row(array $fields): array
    {
        $provider = self::backup_provider(Settings::clean_line($fields['provider'] ?? ''));
        $service = isset(Providers::all()[$provider]);
        $row = array_intersect_key(
            $fields,
            array_flip(['from', 'username', 'password', 'api_key', 'api_secret', 'api_domain', 'api_region']),
        );
        if (Settings::clean_line($row['username'] ?? '') === '' && !self::own_name($provider)) {
            $row['username'] = $row['from'] ?? '';
        }
        return $row + [
                'label' => $provider === self::OTHER || $provider === '' ? '' : self::labels()[$provider],
                'mailer' => $service ? $provider : Settings::SMTP,
                'auth' => 'password',
            ] +
            self::server($provider === self::OTHER ? $fields : self::presets()[$provider] ?? []);
    }

    /**
     * Name of the way an email takes: the provider, or for any other one its server as soon as that is known.
     */
    private static function via(array $settings, string $provider): string
    {
        if ($provider !== self::OTHER) {
            return self::labels()[$provider] ?? '';
        }
        return self::provider($settings) === self::OTHER ? $settings['host'] : 'SMTP';
    }

    /**
     * Prints an email as a mailbox shows it. $email holds what is known so far, an empty field shows what is still open. The
     * last line tells with $via which way it goes, or for the entry $sent of the log its result.
     */
    private static function preview(array $email, string $via, array $sent): void
    {
        [$class, $text] = match (true) {
            $sent !== [] => [' ' . LogPage::tone($sent['failure']), Log::status_label($sent['failure'])],
            $via === '' => ['', __('Not chosen yet', 's-edv-mail')],
            /* translators: %s: name of a mail provider or mail service. */
            default => ['', sprintf(__('goes via %s', 's-edv-mail'), $via)],
        };
        ?>
        <div class="s-edv-mail-stack">
            <div class="s-edv-mail-preview-card" role="group" aria-label="<?php esc_attr_e('Preview of the email', 's-edv-mail'); ?>">
                <div class="s-edv-mail-person">
                    <span class="s-edv-mail-initial" data-letter="initial" aria-hidden="true"><?php echo esc_html(self::initial($email['name'])); ?></span>
                    <div>
                        <strong data-letter="name"><?php echo esc_html($email['name']); ?></strong>
                        <small data-letter="from" data-empty="<?php esc_attr_e('No sender yet', 's-edv-mail'); ?>"><?php echo esc_html($email['from']); ?></small>
                    </div>
                </div>
                <p class="s-edv-mail-subject"><?php echo esc_html(LogPage::subject($email)); ?></p>
                <small class="s-edv-mail-clamp"><?php esc_html_e('To', 's-edv-mail'); ?> <span data-letter="to" data-empty="<?php esc_attr_e('No recipient yet', 's-edv-mail'); ?>"><?php echo esc_html($email['to']); ?></span></small>
                <div class="s-edv-mail-lines" aria-hidden="true"><span></span><span></span></div>
                <div class="s-edv-mail-result<?php echo esc_attr($class); ?>">
                    <span><?php echo esc_html($text); ?></span>
                    <?php if ($sent !== []) : ?>
                        <time><?php echo esc_html(self::short_time(Log::sent_time($sent))); ?></time>
                    <?php endif; ?>
                    <span class="s-edv-mail-sending" aria-hidden="true"><?php esc_html_e('Sending …', 's-edv-mail'); ?></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * The time of day of a UTC time from today, otherwise its date.
     */
    private static function short_time(string $utc): string
    {
        $time = (int) strtotime($utc . ' UTC');
        return (string) wp_date(
            wp_date('Ymd', $time) === wp_date('Ymd') ? Settings::time_format() : Settings::date_format(),
            $time,
        );
    }

    /**
     * Prints the state of sending with the last email, the numbers of the last days, what is set up, the latest entries of the
     * log and the DNS records. The steps for a test email, alerts and the backup connection take the place of all this.
     */
    public static function overview(): void
    {
        $settings = self::settings();
        if (self::on_overview()) {
            self::overview_step(Admin::query('step'), $settings);
            return;
        }
        $rows = Log::rows(1, [], self::RECENT);
        // The sentence next to the email is about the same entry. The newest one can be a test of another connection.
        self::hero($settings, Log::latest() ?? ($rows[0] ?? []));
        self::numbers();
        self::glance($settings);
        if ($rows !== []) {
            self::recent($rows);
        }
        SetupPage::dns();
    }

    /**
     * Prints one step on the overview. A test email that belongs to a setup goes on to the question about alerts there.
     */
    private static function overview_step(string $step, array $settings): void
    {
        $provider = self::backup_provider(Admin::query('provider'));
        [$from, $via] =
            $step === 'backup'
                ? self::backup_side($provider, $settings)
                : [$settings['from'], self::via($settings, self::provider($settings))];
        ?>
        <div class="s-edv-mail-guide" data-step="<?php echo esc_attr($step); ?>">
            <section class="s-edv-mail-ask" id="<?php echo esc_attr(self::NOW); ?>">
                <?php $step === 'backup' ? self::backup($provider) : self::shared($step, Admin::OVERVIEW, Admin::query('setup') !== ''); ?>
            </section>
            <?php self::side(['from' => $from] + $settings, $via, $step === 'care' && self::result($step) === [] ? '' : self::recipient(), self::result($step)); ?>
        </div>
        <?php
    }

    /**
     * Prints the state of sending in one sentence next to the last email. If something has to be done, its button comes first.
     * Until an email was accepted the test belongs to the setup, so an interrupted one goes on to the question about alerts.
     * An email that was accepted before the main connection changed gives way to a preview of the test email.
     */
    private static function hero(array $settings, array $last): void
    {
        $delivery = Health::delivery();
        $problem = isset($delivery['url']);
        $empty = $last === [];
        if (!$empty && $last['failure'] === '' && Log::sent_time($last) < $settings['way_since']) {
            $last = [];
        }
        ?>
        <section class="s-edv-mail-hero">
            <div>
                <h2><?php echo esc_html($delivery['text']); ?></h2>
                <?php if ($delivery['state'] === 'new') : ?>
                    <p><?php esc_html_e('A test email shows whether emails really arrive.', 's-edv-mail'); ?></p>
                <?php endif; ?>
                <p><?php echo esc_html($settings['from_name'] . ', ' . $settings['from']); ?></p>
                <div class="s-edv-mail-buttons">
                    <?php if ($problem) : ?>
                        <a class="button button-primary" href="<?php echo esc_url($delivery['url']); ?>"><?php echo esc_html($delivery['label']); ?></a>
                    <?php endif; ?>
                    <a class="button<?php echo $problem ? '' : ' button-primary'; ?>" href="<?php echo esc_url(self::step_url(Admin::OVERVIEW, 'test', $delivery['state'] === 'new')); ?>"><?php esc_html_e('Send test email', 's-edv-mail'); ?></a>
                    <?php if (!$problem) : ?>
                        <a class="button" href="<?php echo esc_url(Admin::place('setup')[0]); ?>"><?php esc_html_e('Change the setup', 's-edv-mail'); ?></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            self::preview(
                [
                'name' => $settings['from_name'],
                'from' => $settings['from'],
                'to' => (string) ($last['recipients'] ?? ''),
                'subject' =>
                $last['subject'] ?? ($empty ? __('The email log is empty.', 's-edv-mail') : __('Test email', 's-edv-mail')),
                ],
                self::via($settings, self::provider($settings)),
                $last,
            );
            ?>
        </section>
        <?php
    }

    /**
     * Prints the numbers of the last days and the state of the DNS records.
     */
    private static function numbers(): void
    {
        $accepted = Log::accepted(self::DAYS);
        $open = Log::open_failures(self::DAYS);
        [$dns, $critical] = SetupPage::dns_state();
        ?>
        <div class="s-edv-mail-tiles">
            <div class="s-edv-mail-tile"><strong><?php echo esc_html(number_format_i18n($accepted)); ?></strong><span><?php esc_html_e('accepted in the last 7 days', 's-edv-mail'); ?></span></div>
            <a class="s-edv-mail-tile<?php echo $open > 0 ? ' is-bad' : ''; ?>" href="<?php echo esc_url(Admin::url(Admin::LOG, ['status' => 'open', 'days' => self::DAYS])); ?>"><strong><?php echo esc_html(number_format_i18n($open)); ?></strong><span><?php esc_html_e('not sent in the last 7 days', 's-edv-mail'); ?></span></a>
            <a class="s-edv-mail-tile is-text<?php echo $critical ? ' is-bad' : ''; ?>" href="#s-edv-mail-dns"><strong><?php echo esc_html($dns); ?></strong><span><?php esc_html_e('DNS records', 's-edv-mail'); ?></span></a>
        </div>
        <?php
    }

    /**
     * Prints what is set up, one row for each part with its state and a link to change it.
     */
    private static function glance(array $settings): void
    {
        $rows = array_filter([
            __('Sends through', 's-edv-mail') => [
                self::via($settings, self::provider($settings)) . ', ' . $settings['from'],
                Admin::place('setup')[0],
                true,
            ],
            __('Alerts', 's-edv-mail') => self::glance_alerts(),
            __('Backup connection', 's-edv-mail') => self::glance_backup($settings),
            __('Routing rules', 's-edv-mail') => self::glance_rules($settings),
            __('Send limit', 's-edv-mail') =>
                $settings['rate'] > 0
                    ? [
                        sprintf(
                            /* translators: 1: number of emails, 2: period, for example “hour”. */
                            __('%1$s per %2$s', 's-edv-mail'),
                            number_format_i18n($settings['rate']),
                            Queue::periods()[$settings['rate_period']],
                        ),
                        Admin::place('limit')[0],
                        true,
                    ]
                    : [],
        ]);
        Fields::card_open(__('At a glance', 's-edv-mail'));
        ?>
        <table class="s-edv-mail-glance"><tbody>
            <?php foreach ($rows as $name => [$text, $url, $exists]) : ?>
                <tr>
                    <th scope="row"><?php echo esc_html($name); ?></th>
                    <td><?php echo esc_html($text); ?></td>
                    <td><a href="<?php echo esc_url($url); ?>"><?php $exists ? esc_html_e('Change', 's-edv-mail') : esc_html_e('Set up', 's-edv-mail'); ?><span class="screen-reader-text">: <?php echo esc_html($name); ?></span></a></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
        Fields::card_close();
    }

    /**
     * Who hears about a failed email, with the address to change it and whether anybody does.
     */
    private static function glance_alerts(): array
    {
        $channels = array_intersect_key(Alerts::labels(), Alerts::channels());
        if ($channels === []) {
            return [
                __('Nobody is told when an email fails.', 's-edv-mail'),
                self::step_url(Admin::OVERVIEW, 'care'),
                false,
            ];
        }
        if (isset($channels['email'])) {
            $channels['email'] = Alerts::config()['email']['to'];
        }
        return [implode(', ', $channels), Admin::place('alerts')[0], true];
    }

    /**
     * What happens when the main connection fails, with the address to change it and whether a backup connection exists.
     */
    private static function glance_backup(array $settings): array
    {
        if (self::has_backup()) {
            return [
                sprintf(
                    /* translators: %s: name of a connection. */
                    __('“%s” takes over if the main connection fails.', 's-edv-mail'),
                    Connections::labels()[$settings['backup']],
                ),
                self::step_url(Admin::OVERVIEW, 'backup'),
                true,
            ];
        }
        $choices = Connections::choices();
        if (isset($choices[$settings['backup']])) {
            return [$choices[$settings['backup']], Admin::place('connections')[0], true];
        }
        $text = $settings['queue']
            ? __('None. If your mail provider has an outage, emails wait for another attempt.', 's-edv-mail')
            : __('None. If your mail provider has an outage, emails are not sent.', 's-edv-mail');
        if (self::alert_needs_main()) {
            $text .= ' ' . __('An alert by email does not arrive then either.', 's-edv-mail');
        }
        return [$text, self::step_url(Admin::OVERVIEW, 'backup'), false];
    }

    /**
     * How many routing rules are active, with the address to change them. Empty if there are none.
     */
    private static function glance_rules(array $settings): array
    {
        $rules = count(array_filter((array) $settings['routes'], 'is_array'));
        return $rules === 0
            ? []
            : [
                sprintf(
                    /* translators: %s: number of rules. */
                    _n('%s rule sends certain emails another way. The test email does not use it.', '%s rules send certain emails another way. The test email does not use them.', $rules, 's-edv-mail'),
                    number_format_i18n($rules),
                ),
                Admin::place('connections')[0],
                true,
            ];
    }

    /**
     * Prints the latest entries of the log.
     */
    private static function recent(array $rows): void
    {
        ?>
        <section class="s-edv-mail-card s-edv-mail-recent">
            <h2><?php esc_html_e('Recent emails', 's-edv-mail'); ?></h2>
            <ul>
                <?php foreach ($rows as $row) : ?>
                    <?php $tone = LogPage::tone($row['failure']); ?>
                    <li<?php echo $tone === 'is-bad' ? ' class="is-bad"' : ''; ?>>
                        <span class="s-edv-mail-initial" aria-hidden="true"><?php echo esc_html(self::initial($row['recipients'])); ?></span>
                        <div>
                            <a href="<?php echo esc_url(Admin::url(Admin::LOG, ['entry' => (int) $row['id']])); ?>"><?php echo esc_html(LogPage::subject($row)); ?></a>
                            <small class="s-edv-mail-clamp"><?php echo esc_html($row['recipients']); ?></small>
                        </div>
                        <time><?php echo esc_html(self::short_time(Log::sent_time($row))); ?></time>
                        <span class="s-edv-mail-badge <?php echo esc_attr($tone); ?>"><?php echo esc_html(Log::status_label($row['failure'])); ?></span>
                        <?php LogPage::open($row); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }
}
