<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Screens for the main connection, additional connections, the backup connection and routing rules.
 */
final class SetupPage
{
    /**
     * Server data of common mail services, used to prefill the form.
     */
    public static function presets(): array
    {
        $data = wp_json_file_decode(dirname(__DIR__) . '/includes/presets.json', ['associative' => true]);
        return is_array($data['presets'] ?? null) ? $data['presets'] : [];
    }

    /**
     * Sending methods: SMTP, the mail services and the mail function of the web server.
     */
    private static function mailer_options(): array
    {
        $options = [Settings::SMTP => __('SMTP server (mailbox)', 's-edv-mail')];
        foreach (Providers::all() as $key => $service) {
            /* translators: %s: name of a mail service. */
            $options[$key] = sprintf(__('%s (mail service over HTTPS)', 's-edv-mail'), $service['label']);
        }
        $options[Settings::WEBSERVER] = __('Web server without SMTP (PHP mail), with log', 's-edv-mail');
        return $options;
    }

    /**
     * The additional connections saved in this plugin, offered as main connection.
     */
    private static function saved_options(): array
    {
        $options = [];
        $labels = Connections::labels();
        foreach (Connections::named() as $key => $item) {
            if (empty($item['operator'])) {
                /* translators: %s: name of a saved connection. */
                $options['saved:' . $key] = sprintf(__('Saved connection: %s', 's-edv-mail'), $labels[$key]);
            }
        }
        return $options;
    }

    /**
     * Fields for the sign-in details of a mail service. Rows that a service does not need are hidden by the script.
     */
    private static function service_fields(string $name, array $values, bool $fixed_key = false): void
    {
        $service = Providers::all()[$values['mailer'] ?? ''] ?? [];
        if ($fixed_key) {
            Fields::info(
                __('API key', 's-edv-mail'),
                __('Set in wp-config.php (S_EDV_MAIL_API_KEY)', 's-edv-mail'),
                'is-good',
                's-edv-mail-if-service',
            );
        } else {
            Fields::secret(
                $name . '[api_key]',
                __('API key', 's-edv-mail'),
                ($values['api_key'] ?? '') !== '' && $service !== [],
                [
                    'row' => 's-edv-mail-if-service',
                    'help' => 'service',
                    'description' => __('Stored encrypted in the database.', 's-edv-mail'),
                ],
            );
        }
        Fields::secret(
            $name . '[api_secret]',
            __('Secret key', 's-edv-mail'),
            ($values['api_secret'] ?? '') !== '' && !empty($service['secret']),
            [
                'row' => 's-edv-mail-if-secret',
            ],
        );
        Fields::text($name . '[api_domain]', __('Sending domain', 's-edv-mail'), $values['api_domain'] ?? '', [
            'row' => 's-edv-mail-if-domain',
            'placeholder' => 'mg.example.com',
            'description' => __('The domain you added and confirmed in your account at the mail service.', 's-edv-mail'),
        ]);
        Fields::select(
            $name . '[api_region]',
            __('Region', 's-edv-mail'),
            [
                '' => __('Standard', 's-edv-mail'),
                'eu' => __('European Union', 's-edv-mail'),
            ],
            $values['api_region'] ?? '',
            [
                'row' => 's-edv-mail-if-region',
                'description' => __('Choose the European Union only if your account or sending domain at the mail service was set up for it.', 's-edv-mail'),
            ],
        );
        Fields::note(
            __('Where to find the key', 's-edv-mail'),
            (string) ($service['hint'] ?? ''),
            's-edv-mail-if-service',
            's-edv-mail-note s-edv-mail-service-hint',
        );
    }

    /**
     * The ways to sign in at an SMTP server. Google and Microsoft are left out where WordPress lacks support for
     * OAuth.
     */
    private static function auth_options(): array
    {
        $options = [
            'password' => __('User name and password', 's-edv-mail'),
            'google' => __('Google account (OAuth 2.0)', 's-edv-mail'),
            'microsoft' => __('Microsoft account (OAuth 2.0)', 's-edv-mail'),
            'none' => __('No sign-in (local relay)', 's-edv-mail'),
        ];
        if (!Connections::oauth_available()) {
            unset($options['google'], $options['microsoft']);
        }
        return $options;
    }

    /**
     * Screen “Setup” of the expert view: sending method and sender in one form, then the account connection and the test email.
     * On a new setup the takeover from another plugin stands above and the guide without a mailbox below.
     */
    public static function setup(): void
    {
        $settings = Settings::get();
        $oauth = Settings::mailer() === Settings::SMTP && isset(Settings::OAUTH_HOSTS[$settings['auth']]);
        // After a refused form the fields show what was typed, everything else goes by the saved settings.
        $draft = Flash::take_form(get_current_user_id());
        if (!Settings::ready()) {
            self::takeover();
        }
        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'setup']);
        self::method($settings, $draft);
        self::sender(array_replace($settings, $draft), $draft !== []);
        submit_button(__('Save settings', 's-edv-mail'));
        echo '</form>';

        if ($oauth) {
            self::account($settings);
        }
        self::test_mail($oauth ? 4 : 3, $draft !== []);
        if (!Settings::ready()) {
            self::no_access();
        }
    }

    /**
     * Prints the card with the sending method and the fields it needs. $draft holds the entries of a refused form. A mail
     * service named in the address of the page is chosen in advance.
     */
    private static function method(array $settings, array $draft): void
    {
        $chosen = sanitize_key(Admin::query('service'));
        $form = array_replace($settings, $draft);
        $mailer = Providers::known($chosen) ? $chosen : $draft['mailer'] ?? Settings::mailer();
        // A saved password or key only counts for the server or service it was entered for.
        if ($form['host'] !== $settings['host']) {
            $form['password'] = '';
        }
        if ($form['auth'] !== $settings['auth']) {
            $form['oauth_client_secret'] = '';
        }
        if ($mailer !== Settings::mailer()) {
            $form['api_key'] = '';
            $form['api_secret'] = '';
        }
        Fields::card_open(
            __('Sending method', 's-edv-mail'),
            __('Choose how WordPress sends its emails: through the SMTP server of your mailbox, or through a mail service. A mail service sends over HTTPS and also works when the hosting provider blocks mail ports.', 's-edv-mail'),
            help: 'method',
            step: 1,
            id: 's-edv-mail-method',
        );
        ?>
        <table class="form-table s-edv-mail-method" role="presentation"><tbody>
            <?php
// On a new setup sending is meant to start with the first save, so the box starts ticked.
            Fields::checkbox(
                's_edv_mail[enabled]',
                __('Sending', 's-edv-mail'),
                __('Send all WordPress emails with the method below', 's-edv-mail'),
                $draft['enabled'] ?? $settings['enabled'] || !Settings::ready(),
                [
                'description' => __('When this is on, every WordPress email goes out through Mail by Schönfelder EDV. When it is off, WordPress sends email as it would without this plugin.', 's-edv-mail'),
                ],
            );
            Fields::select(
                's_edv_mail[mailer]',
                __('Send with', 's-edv-mail'),
                self::mailer_options() + self::saved_options(),
                $mailer,
            );
            Fields::note(
                __('Note', 's-edv-mail'),
                __('The main connection takes over the server and sign-in details of this saved connection. The current main connection stays as an additional connection if its sign-in details can be kept there. Your choice of the backup connection stays. If this saved connection is the backup connection, the backup connection is turned off.', 's-edv-mail'),
                's-edv-mail-if-saved',
            );
            Fields::note(
                __('Note', 's-edv-mail'),
                __('Emails leave through the mail function of the web server, as they do without this plugin. Log, queue and alerts work, but delivery is less reliable than with an SMTP server or a mail service.', 's-edv-mail'),
                's-edv-mail-if-webserver',
            );
            self::service_fields('s_edv_mail', ['mailer' => $mailer] + $form, Settings::fixed_api_key());
            self::server_fields($form);
            self::sign_in_fields($form);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the fields for the SMTP server of the main connection. A server from wp-config.php is only named.
     */
    private static function server_fields(array $form): void
    {
        if (Settings::fixed_host() === '') {
            $preset =
                ['' => __('Other server', 's-edv-mail')] +
                array_map(static fn(array $item): string => $item['label'], self::presets());
            ?>
            <tr class="s-edv-mail-if-smtp">
                <th scope="row"><label for="s-edv-mail-preset"><?php esc_html_e('Mail provider', 's-edv-mail'); ?></label></th>
                <td>
                    <?php Fields::options('', $preset, '', 's-edv-mail-preset'); ?>
                    <p class="description"><?php esc_html_e('Fills in server, port and encryption. Check the values against your provider’s settings.', 's-edv-mail'); ?></p>
                </td>
            </tr>
            <?php
            Fields::text('s_edv_mail[host]', __('SMTP server', 's-edv-mail'), $form['host'], [
            'row' => 's-edv-mail-if-smtp',
            'placeholder' => 'smtp.example.com',
            'description' => __('Many providers call it outgoing mail server.', 's-edv-mail'),
            ]);
        } else {
            Fields::info(
                __('SMTP server', 's-edv-mail'),
                /* translators: %s: host name of the mail server. */
                sprintf(__('%s, set in wp-config.php (S_EDV_MAIL_HOST)', 's-edv-mail'), Settings::fixed_host()),
                'is-good',
                's-edv-mail-if-smtp',
            );
        }
        Fields::port(
            's_edv_mail',
            $form['port'],
            $form['encryption'],
            's-edv-mail-if-smtp',
            Settings::ports() === [] ? '' : Settings::port_problem(),
        );
    }

    /**
     * Prints the fields for the sign-in at the SMTP server of the main connection. The script shows those of the chosen way.
     * User name and password from wp-config.php are only named.
     */
    private static function sign_in_fields(array $form): void
    {
        Fields::select(
            's_edv_mail[auth]',
            __('Sign-in', 's-edv-mail'),
            self::auth_options(),
            $form['auth'],
            ['row' => 's-edv-mail-if-smtp', 'help' => 'signin'] +
                (Connections::oauth_available()
                    ? []
                    : [
                        'description' => __('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail'),
                    ]),
        );
        if (Transport::active()) {
            Fields::note(
                __('Before you save', 's-edv-mail'),
                __('A new account or changed sign-in details turn sending off when you save, until you connect the account with “Connect account”. Until then WordPress sends its emails as it does without this plugin.', 's-edv-mail'),
                's-edv-mail-if-oauth',
                's-edv-mail-next is-warn',
            );
        }
        if (Settings::fixed_username() !== '') {
            Fields::info(
                __('User name', 's-edv-mail'),
                /* translators: %s: user name of the mailbox. */
                sprintf(__('%s, set in wp-config.php (S_EDV_MAIL_USERNAME)', 's-edv-mail'), Settings::fixed_username()),
                'is-good',
                's-edv-mail-if-user',
            );
        } else {
            Fields::text('s_edv_mail[username]', __('User name', 's-edv-mail'), $form['username'], [
                'row' => 's-edv-mail-if-user',
                'description' => __('Usually the full email address of the mailbox.', 's-edv-mail'),
            ]);
        }
        if (Settings::fixed_password()) {
            Fields::info(
                __('Password', 's-edv-mail'),
                __('Set in wp-config.php (S_EDV_MAIL_PASSWORD)', 's-edv-mail'),
                'is-good',
                's-edv-mail-if-password',
            );
        } else {
            Fields::secret('s_edv_mail[password]', __('Password', 's-edv-mail'), $form['password'] !== '', [
                'row' => 's-edv-mail-if-password',
                'description' => __('Stored encrypted in the database. Gmail and many other providers need an app password here, which you create in your account there.', 's-edv-mail'),
            ]);
        }
        Fields::text('s_edv_mail[oauth_client_id]', __('Client ID', 's-edv-mail'), $form['oauth_client_id'], [
            'row' => 's-edv-mail-if-oauth',
        ]);
        Fields::secret(
            's_edv_mail[oauth_client_secret]',
            __('Client secret', 's-edv-mail'),
            $form['oauth_client_secret'] !== '',
            ['row' => 's-edv-mail-if-oauth'],
        );
        Fields::text('s_edv_mail[oauth_tenant]', __('Tenant', 's-edv-mail'), $form['oauth_tenant'], [
            'row' => 's-edv-mail-if-microsoft',
            'placeholder' => 'common',
            'description' => __('Directory (tenant) ID of the Microsoft Entra app, or common, organizations, consumers.', 's-edv-mail'),
        ]);
        self::redirect_row(true, 's-edv-mail-if-oauth');
    }

    /**
     * Prints the table row with the address to which Google or Microsoft returns after the sign-in. $microsoft adds what only
     * Microsoft asks of it. $row is the CSS class with which the script shows and hides the row.
     */
    public static function redirect_row(bool $microsoft, string $row = ''): void
    {
        ?>
        <tr class="<?php echo esc_attr($row); ?>">
            <th scope="row"><?php esc_html_e('Redirect address', 's-edv-mail'); ?></th>
            <td>
                <code class="s-edv-mail-code"><?php echo esc_html(OAuthFlow::redirect_uri()); ?></code>
                <p class="description"><?php esc_html_e('Enter this address as a redirect URI in your own app at Google or Microsoft.', 's-edv-mail'); ?></p>
                <?php if ($microsoft && str_contains(OAuthFlow::redirect_uri(), '?')) : ?>
                    <p class="description s-edv-mail-if-microsoft"><strong><?php esc_html_e('Microsoft does not accept an address with a question mark for private accounts. First choose a structure other than “Plain” under Settings, Permalinks. The address then changes.', 's-edv-mail'); ?></strong></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Prints the card with the sender of the emails. What few websites need is folded up, its line shows what is set there.
     * $refused tells that the entries come from a refused form.
     */
    private static function sender(array $form, bool $refused): void
    {
        $suggested = $form['from'] === '';
        $more = array_filter([
            /* translators: %s: email address. */
            $form['reply_to'] !== '' ? sprintf(__('Replies to %s', 's-edv-mail'), $form['reply_to']) : '',
            /* translators: %s: email address. */
            $form['bcc'] !== '' ? sprintf(__('Copy to %s', 's-edv-mail'), $form['bcc']) : '',
            $form['bounce_to'] !== ''
/* translators: %s: email address. */
                ? sprintf(__('Undeliverable emails to %s', 's-edv-mail'), $form['bounce_to'])
                : '',
        ]);
        Fields::card_open(
            __('Sender', 's-edv-mail'),
            __('The address must be allowed to send through the mail server or mail service, otherwise the emails are rejected.', 's-edv-mail'),
            help: 'sender',
            step: 2,
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text(
                's_edv_mail[from]',
                __('Sender address', 's-edv-mail'),
                $suggested ? self::suggested_sender(Settings::get()) : $form['from'],
                ['type' => 'email', 'placeholder' => 'website@example.com'] +
                ($suggested
                ? [
                'description' => __('Suggested address. Check that your mail server or mail service may send with it.', 's-edv-mail'),
                'suggested' => true,
                ]
                : []),
            );
            Fields::checkbox(
                's_edv_mail[force_from]',
                '',
                __('Use this address for every email, even if a plugin sets another one', 's-edv-mail'),
                (bool) $form['force_from'],
            );
            Fields::text('s_edv_mail[from_name]', __('Sender name', 's-edv-mail'), $form['from_name']);
            Fields::checkbox(
                's_edv_mail[force_from_name]',
                '',
                __('Use this name for every email', 's-edv-mail'),
                (bool) $form['force_from_name'],
            );
            ?>
        </tbody></table>
        <details class="s-edv-mail-row"<?php echo $refused && $more !== [] ? ' open' : ''; ?>>
            <summary>
                <?php esc_html_e('More about the sender', 's-edv-mail'); ?>
                <span class="s-edv-mail-state"><?php echo esc_html($more === [] ? __('None', 's-edv-mail') : implode(' · ', $more)); ?></span>
            </summary>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::text('s_edv_mail[reply_to]', __('Reply address', 's-edv-mail'), $form['reply_to'], [
                'type' => 'email',
                'description' => __('Optional. Replies go to this address, unless the email already names another one.', 's-edv-mail'),
                ]);
                Fields::text('s_edv_mail[bcc]', __('Copy of every email', 's-edv-mail'), $form['bcc'], [
                'type' => 'email',
                'description' => __('Optional. This address gets a hidden copy (Bcc). Emails with sign-in links or keys and test emails are left out. Copies contain personal data, so only use an address of your own.', 's-edv-mail'),
                ]);
                Fields::text('s_edv_mail[bounce_to]', __('Address for undeliverable emails', 's-edv-mail'), $form['bounce_to'], [
                'type' => 'email',
                'description' => __('Optional, only for an SMTP server. Undeliverable emails return to this address (envelope sender). Many providers only accept the address of the mailbox. If it belongs to another domain than the sender, the SPF record has to be right there.', 's-edv-mail'),
                ]);
                ?>
            </tbody></table>
        </details>
        <?php
        Fields::card_close();
    }

    /**
     * Offers the connections of other mail plugins. Shown until the setup is complete.
     */
    public static function takeover(): void
    {
        foreach (Takeover::found() as $plugin => $data) {
            Fields::card_open(
                /* translators: %s: name of a mail plugin. */
                sprintf(__('Import from %s', 's-edv-mail'), $data['label']),
                __('This website already has a connection there. You can import it with one click and do not have to enter everything again.', 's-edv-mail'),
            );
            ?>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::info(
                    __('SMTP server', 's-edv-mail'),
                    $data['host'] . ':' . $data['port'] . ' · ' . Fields::encryption_options()[$data['encryption']],
                );
                Fields::info(
                    __('Sender address', 's-edv-mail'),
                    $data['from'] !== '' ? $data['from'] : __('missing', 's-edv-mail'),
                    $data['from'] !== '' ? '' : 'is-bad',
                );
                Fields::info(
                    __('Password', 's-edv-mail'),
                    [
                    'ready' => __('found, will be imported and stored encrypted', 's-edv-mail'),
                    'missing' => __('cannot be read, you enter it afterwards', 's-edv-mail'),
                    'none' => __('not needed', 's-edv-mail'),
                    ][$data['password']],
                    $data['password'] === 'missing' ? 'is-bad' : '',
                );
                ?>
            </tbody></table>
            <?php
            Fields::form_open('s_edv_mail_takeover', 's_edv_mail_takeover', ['plugin' => $plugin]);
            submit_button(__('Import this connection', 's-edv-mail'));
            echo '</form>';
            Fields::card_close();
        }
    }

    /**
     * Leads people without a mailbox for sending to a mail service, step by step. Closed at first, because most people have
     * their sign-in details at hand. The text names no direction, because the form stands above or on the next step.
     */
    public static function no_access(): void
    {
        $services = [
            'brevo' => 'https://www.brevo.com/',
            'mailjet' => 'https://www.mailjet.com/',
            'smtp2go' => 'https://www.smtp2go.com/',
            'resend' => 'https://resend.com/',
        ];
        $chosen = sanitize_key(Admin::query('service'));
        $anchor = '#' . (View::simple() ? GuidePage::NOW : 's-edv-mail-method');
        Fields::fold_open(
            __('No mailbox or no sign-in details?', 's-edv-mail'),
            __('With a mailbox for your own domain you already have SMTP access: choose its provider and sign in with its email address and password. Without a mailbox, a mail service sends for you. These four offer a free plan to start with. Check the limits on their websites. You sign the contract with the service, not with us.', 's-edv-mail'),
            '',
            isset($services[$chosen]),
            id: 's-edv-mail-no-access',
        );
        foreach ($services as $service => $address) {
            $data = Providers::all()[$service];
            ?>
            <details class="s-edv-mail-service"<?php echo $chosen === $service ? ' open' : ''; ?>>
                <summary><?php echo esc_html($data['label']); ?></summary>
                <ol class="s-edv-mail-steps">
                    <li>
                        <?php /* translators: %s: name of a mail service. */ echo esc_html(sprintf(__('Create an account at %s.', 's-edv-mail'), $data['label'])); ?>
                        <a href="<?php echo esc_url($address); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html((string) wp_parse_url($address, PHP_URL_HOST)); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 's-edv-mail'); ?></span></a>
                    </li>
                    <li><?php esc_html_e('Add the domain of your website there. The service shows DNS records, which you enter where you manage your domain, usually at your hosting provider. If you do not find the place, send the records to the support team of your hosting provider.', 's-edv-mail'); ?></li>
                    <li><?php echo esc_html($data['hint']); ?></li>
                    <li><?php esc_html_e('Choose the service here, paste the key into the form and save.', 's-edv-mail'); ?></li>
                </ol>
                <p><a class="button" href="<?php echo esc_url(Admin::url(Admin::SETUP, ['service' => $service]) . $anchor); ?>">
                    <?php /* translators: %s: name of a mail service. */ echo esc_html(sprintf(__('Set up %s', 's-edv-mail'), $data['label'])); ?>
                </a></p>
            </details>
            <?php
        }
        Fields::fold_close();
    }

    /**
     * What the last DNS check found, in a few words, and whether something has to be changed.
     */
    public static function dns_state(): array
    {
        $states = array_column(DnsCheck::last()['rows'] ?? [], 'state');
        return match (true) {
            $states === [] => [__('Not checked', 's-edv-mail'), false],
            in_array('critical', $states, true) => [__('Must be changed', 's-edv-mail'), true],
            in_array('bad', $states, true) => [__('Can be improved', 's-edv-mail'), false],
            in_array('open', $states, true) => [__('Could not be checked', 's-edv-mail'), false],
            array_diff($states, ['good']) === [] => [__('In order', 's-edv-mail'), false],
            default => [__('No problem found', 's-edv-mail'), false],
        };
    }

    /**
     * Prints the last DNS check of the sender domain and the button for a new one. The card is folded up unless there is
     * something to do. After a check the address of the page leads to it, which opens it as well.
     */
    public static function dns(): void
    {
        if (!Settings::ready()) {
            return;
        }
        $last = DnsCheck::last();
        [$state, $problem] = self::dns_state();
        Fields::fold_open(
            __('DNS records of the sender domain', 's-edv-mail'),
            __('These entries at your domain help receivers check where your emails come from. What cannot be judged from here is left out, for example DKIM if the name of the key is not known.', 's-edv-mail'),
            '',
            array_intersect(['critical', 'bad'], array_column($last['rows'] ?? [], 'state')) !== [],
            $state,
            's-edv-mail-dns',
            $problem,
        );
        $states = [
            'good' => [__('fine, nothing to do', 's-edv-mail'), 'is-good'],
            'bad' => [__('can be improved', 's-edv-mail'), 'is-warn'],
            'critical' => [__('must be changed', 's-edv-mail'), 'is-bad'],
            'found' => [__('found', 's-edv-mail'), 'is-off'],
            'open' => [__('no answer', 's-edv-mail'), 'is-off'],
        ];
        if ($last !== []) {
            ?>
            <table class="form-table" role="presentation"><tbody>
                <?php foreach ($last['rows'] as $row) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($row['name']); ?></th>
                        <td>
                            <span class="s-edv-mail-badge <?php echo esc_attr($states[$row['state']][1]); ?>"><?php echo esc_html($states[$row['state']][0]); ?></span>
                            <p class="description"><?php echo esc_html($row['text']); ?></p>
                            <?php foreach ($row['entries'] ?? [] as $entry) : ?>
                                <p><code class="s-edv-mail-code"><?php echo esc_html($entry); ?></code></p>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table>
            <p class="description">
                <?php /* translators: 1: domain name, 2: date and time. */ echo esc_html(sprintf(__('Checked: %1$s, %2$s', 's-edv-mail'), $last['domain'], Admin::time(gmdate('Y-m-d H:i:s', (int) $last['time'])))); ?>
            </p>
            <?php
        }
        Fields::form_open('s_edv_mail_dns', 's_edv_mail_dns');
        submit_button(
            $last === [] ? __('Check DNS records', 's-edv-mail') : __('Check again', 's-edv-mail'),
            'secondary',
            'submit',
            false,
        );
        echo '</form>';
        Fields::fold_close();
    }

    /**
     * Sender address offered on a new setup: the mailbox when the user name is an address, otherwise the address
     * WordPress itself uses for the domain of the website, and the address of the administrator where the website has no domain.
     */
    private static function suggested_sender(array $settings): string
    {
        if (Settings::mailer() === Settings::SMTP && is_email($settings['username'])) {
            return $settings['username'];
        }
        $sender = Payload::default_sender();
        return is_email($sender) ? $sender : (string) get_option('admin_email');
    }

    /**
     * Prints the card that connects or disconnects the Google or Microsoft account.
     */
    private static function account(array $settings): void
    {
        $connected = $settings['oauth_refresh_token'] !== '';
        Fields::card_open(
            __('Account connection', 's-edv-mail'),
            help: $settings['auth'] === 'google' ? 'google' : 'microsoft',
            step: 3,
        );
        if (!Connections::oauth_available()) {
            echo '<p>' .
                esc_html__('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail') .
                '</p>';
            Fields::card_close();
            return;
        }
        ?>
        <p>
            <span class="s-edv-mail-badge <?php echo $connected ? 'is-good' : 'is-bad'; ?>">
                <?php echo esc_html($connected ? __('Connected', 's-edv-mail') : __('Not connected', 's-edv-mail')); ?>
            </span>
            <?php
            if ($connected) {
                esc_html_e('This website can send with the connected account.', 's-edv-mail');
            } elseif (Settings::oauth(false) !== []) {
                esc_html_e('Client ID and client secret are saved. Now connect the account. You sign in at the provider and return to this page.', 's-edv-mail');
            } elseif ($settings['auth'] === 'microsoft') {
                esc_html_e('Save client ID, client secret and tenant first, then connect the account. You sign in at the provider and return to this page.', 's-edv-mail');
            } else {
                esc_html_e('Save client ID and client secret first, then connect the account. You sign in at the provider and return to this page.', 's-edv-mail');
            }
            ?>
        </p>
        <?php
        Fields::form_open('s_edv_mail_oauth', 's_edv_mail_oauth', ['operation' => $connected ? 'disconnect' : 'connect']);
        if (!$connected) {
            echo '<p><label><input type="checkbox" name="turn_on" value="1" checked> ' .
                esc_html__('Turn on sending as soon as the account is connected', 's-edv-mail') .
                '</label></p>';
        }
        submit_button(
            $connected ? __('Disconnect account', 's-edv-mail') : __('Connect account', 's-edv-mail'),
            $connected ? 'secondary' : 'primary',
            'submit',
            false,
        );
        echo '</form>';
        Fields::card_close();
    }

    /**
     * Prints the card for the test email. $step is the number shown in front of its title, $changed tells that the form
     * above holds entries that are not saved.
     */
    private static function test_mail(int $step, bool $changed): void
    {
        Fields::card_open(
            __('Test email', 's-edv-mail'),
            __('Sends one email with the saved settings and shows step by step how far it got. The result also appears in the email log.', 's-edv-mail'),
            help: 'test',
            step: $step,
            id: 's-edv-mail-test',
        );
        Admin::notices('test');
        $active = Transport::active();
        if (!$active) {
            $waiting = Settings::ready()
                ? __('Sending is off. Turn on “Sending” in step 1 and save, then send a test email here.', 's-edv-mail')
                : __('First complete the steps above and save them. Then send a test email here.', 's-edv-mail');
            echo '<p class="s-edv-mail-next">' . esc_html($waiting) . '</p>';
        }
        ?>
        <div class="s-edv-mail-unsaved" role="status"<?php echo $changed ? ' data-changed="1"' : ''; ?> data-text="<?php esc_attr_e('You changed settings above. Save them first. The test email uses the saved settings.', 's-edv-mail'); ?>"></div>
        <?php
        Fields::form_open('s_edv_mail_test_mail', 's_edv_mail_test_mail');
        GuidePage::recipient_field();
        submit_button(
            __('Send test email', 's-edv-mail'),
            $active ? 'primary' : 'secondary',
            'submit',
            false,
            ['id' => 's-edv-mail-test-send'] + ($active ? [] : ['disabled' => 'disabled']),
        );
        echo '</form>';
        Fields::card_close();
    }

    /**
     * Screen “Connections”: the list of connections and, as soon as there is a second one, the backup connection, the routing
     * rules and the forms to try both. One button saves everything.
     */
    public static function connections(): void
    {
        $settings = Settings::get();
        $rules = array_filter((array) $settings['routes'], 'is_array');
        $targets = self::targets([...array_column($rules, 'connection'), $settings['backup']]);
        $others = array_diff_key($targets, [Connections::PRIMARY => true]);

        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'connections']);
        self::connection_list($settings, $rules);
        // Without a field for them the backup connection and the rules would be deleted with the next save.
        if ($others !== [] || $rules !== []) {
            self::backup($others, $settings['backup']);
            self::rules($rules, $targets);
        } else {
            echo '<p class="s-edv-mail-next">' .
                esc_html__('The backup connection and the routing rules appear here as soon as there is a second connection.', 's-edv-mail') .
                '</p>';
        }
        submit_button(__('Save connections', 's-edv-mail'));
        echo '</form>';

        $testable = array_diff_key(Connections::labels(), [Connections::PRIMARY => true]);
        $via = sanitize_key(Admin::query('via'));
        $via = isset($testable[$via]) ? $via : '';
        if ($rules === [] && $via === '') {
            // Without the cards below the result of their forms stands here.
            Admin::notices('route');
        }
        if ($rules !== []) {
            self::try_route($via === '');
        }
        if ($testable !== []) {
            self::try_connection($testable, $via);
        }
    }

    /**
     * The connections a rule or the backup connection may name, by key. One of the saved choices in $chosen that does not exist
     * at the moment stays among them, so that saving the form keeps it.
     */
    private static function targets(array $chosen): array
    {
        $targets = Connections::choices();
        foreach (array_diff(array_filter($chosen), array_keys($targets)) as $key) {
            /* translators: %s: key of a connection that does not exist any more. */
            $targets[$key] = sprintf(__('%s (no longer available)', 's-edv-mail'), $key);
        }
        return $targets;
    }

    /**
     * Prints the list of connections: the main one with the way to its setup, a folded line for each additional one and the
     * form that adds one, which comes back filled in after it was refused.
     */
    private static function connection_list(array $settings, array $rules): void
    {
        $user = get_current_user_id();
        $refused = (array) (get_transient(Actions::REFUSED . $user) ?: []);
        delete_transient(Actions::REFUSED . $user);
        $stored = array_filter(Connections::stored(), 'is_array');
        $usable = Connections::all();
        $main = $usable[Connections::PRIMARY];
        $used = array_count_values(array_column($rules, 'connection'));

        Fields::card_open(
            __('Connections', 's-edv-mail'),
            __('More SMTP servers or mail services for the backup connection, for routing rules and for alert emails.', 's-edv-mail'),
        );
        ?>
        <div class="s-edv-mail-row s-edv-mail-fixed">
            <?php echo esc_html($main['label']); ?>
            <a href="<?php echo esc_url(Admin::url(Admin::SETUP)); ?>"><?php esc_html_e('Change the setup', 's-edv-mail'); ?></a>
            <span class="s-edv-mail-state"><?php echo esc_html(Settings::ready() ? self::summary(['from' => $settings['from']] + $main) : __('Not set up yet', 's-edv-mail')); ?></span>
        </div>
        <?php
        foreach ($stored as $key => $item) {
            self::saved_connection((string) $key, $item, isset($usable[$key]), $used[$key] ?? 0);
        }
        ?>
        <details class="s-edv-mail-row"<?php echo $refused !== [] || $stored === [] ? ' open' : ''; ?>>
            <summary><?php esc_html_e('Add a connection', 's-edv-mail'); ?></summary>
            <table class="form-table s-edv-mail-connection" role="presentation"><tbody>
                <?php
                self::connection_fields('s_edv_mail[new]', $refused);
                Fields::checkbox(
                    's_edv_mail[new][backup]',
                    __('Backup connection', 's-edv-mail'),
                    __('Use as backup connection', 's-edv-mail'),
                    $refused !== [] ? !empty($refused['backup']) : $settings['backup'] === '',
                    [
                    'description' => __('If the main connection fails, the emails go out through this one.', 's-edv-mail'),
                    ],
                );
                ?>
            </tbody></table>
        </details>
        <?php
        Fields::card_close();
    }

    /**
     * Server or mail service of a connection and its sender address in one line.
     */
    private static function summary(array $item): string
    {
        $server = match ($item['mailer'] ?? Settings::SMTP) {
            Settings::SMTP => (string) ($item['host'] ?? ''),
            Settings::WEBSERVER => Connections::webserver_label(),
            default => (string) (Providers::all()[$item['mailer']]['label'] ?? $item['mailer']),
        };
        return implode(' · ', array_filter([$server, (string) ($item['from'] ?? '')]));
    }

    /**
     * Prints the folded line of the additional connection stored under $key, with what it is used for, and its fields. $rules is
     * the number of rules that lead to it.
     */
    private static function saved_connection(string $key, array $item, bool $usable, int $rules): void
    {
        $label = Connections::labels()[$key] ?? (string) ($item['label'] ?? $key);
        $marks = array_filter([
            Settings::get()['backup'] === $key ? __('Backup connection', 's-edv-mail') : '',
            /* translators: %s: number of routing rules. */
            $rules > 0 ? sprintf(_n('%s rule', '%s rules', $rules, 's-edv-mail'), number_format_i18n($rules)) : '',
            (Alerts::config()['email']['connection'] ?? '') === $key ? __('Alerts', 's-edv-mail') : '',
        ]);
        $dependents = Connections::dependents($key);
        $name = 's_edv_mail[connections][' . $key . ']';
        ?>
        <details class="s-edv-mail-row">
            <summary>
                <span class="s-edv-mail-marked">
                    <?php echo esc_html($label); ?>
                    <?php foreach ($marks as $mark) : ?>
                        <span class="s-edv-mail-badge is-off"><?php echo esc_html($mark); ?></span>
                    <?php endforeach; ?>
                </span>
                <span class="s-edv-mail-state<?php echo $usable ? '' : ' is-bad'; ?>"><?php echo esc_html($usable ? self::summary($item) : __('Not usable, check the sign-in details', 's-edv-mail')); ?></span>
            </summary>
            <table class="form-table s-edv-mail-connection" role="presentation"><tbody>
                <?php
                self::connection_fields($name, $item);
                Fields::checkbox(
                    $name . '[delete]',
                    __('Remove', 's-edv-mail'),
                    __('Delete this connection when saving', 's-edv-mail'),
                    false,
                    [
                    'class' => 's-edv-mail-remove',
                    'question' => implode(' ', [
                    /* translators: %s: name of a connection. */
                    sprintf(__('Delete the connection “%s” with its sign-in details when saving?', 's-edv-mail'), $label),
                    ...$dependents,
                    ]),
                    'description' => implode(' ', $dependents),
                    ],
                );
                ?>
            </tbody></table>
        </details>
        <?php
    }

    /**
     * Prints the fields of an additional connection. $name is the beginning of their names, $item holds the values.
     */
    private static function connection_fields(string $name, array $item): void
    {
        Fields::text($name . '[label]', __('Name', 's-edv-mail'), $item['label'] ?? '', [
            'placeholder' => __('Backup server', 's-edv-mail'),
        ]);
        Fields::select(
            $name . '[mailer]',
            __('Send with', 's-edv-mail'),
            self::mailer_options(),
            $item['mailer'] ?? Settings::SMTP,
        );
        self::service_fields($name, $item);
        Fields::text($name . '[host]', __('SMTP server', 's-edv-mail'), $item['host'] ?? '', [
            'row' => 's-edv-mail-if-smtp',
            'placeholder' => 'smtp.example.com',
        ]);
        Fields::port($name, $item['port'] ?? 587, $item['encryption'] ?? 'tls', 's-edv-mail-if-smtp');
        Fields::select(
            $name . '[auth]',
            __('Sign-in', 's-edv-mail'),
            [
                'password' => __('User name and password', 's-edv-mail'),
                'none' => __('No sign-in (local relay)', 's-edv-mail'),
            ],
            $item['auth'] ?? 'password',
            ['row' => 's-edv-mail-if-smtp'],
        );
        Fields::text($name . '[username]', __('User name', 's-edv-mail'), $item['username'] ?? '', [
            'row' => 's-edv-mail-if-user',
        ]);
        Fields::secret($name . '[password]', __('Password', 's-edv-mail'), ($item['password'] ?? '') !== '', [
            'row' => 's-edv-mail-if-password',
        ]);
        Fields::text($name . '[from]', __('Sender address', 's-edv-mail'), $item['from'] ?? '', [
            'type' => 'email',
            'description' => __('Optional. Fill it in only if this connection needs a different sender address from the main connection.', 's-edv-mail'),
        ]);
    }

    /**
     * Prints the card that chooses the backup connection among $others, the names of the connections by key.
     */
    private static function backup(array $others, string $chosen): void
    {
        Fields::card_open(
            __('Backup connection', 's-edv-mail'),
            __('If sending fails before the email was handed over, for example because the server cannot be reached, refuses the sign-in or rejects the sender, the email goes out through the backup connection. If the server may have accepted the email already, there is no second attempt, so no email is sent twice.', 's-edv-mail'),
            help: 'backup',
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php Fields::select('s_edv_mail[backup]', __('Backup connection', 's-edv-mail'), ['' => __('Off', 's-edv-mail')] + $others, $chosen); ?>
        </tbody></table>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the card with the saved routing rules and one empty row. The script adds more rows from the template, without it
     * every save brings the next one.
     */
    private static function rules(array $rules, array $targets): void
    {
        $hints =
            ['' => ['hint' => __('Choose a condition first.', 's-edv-mail'), 'example' => '']] +
            Connections::rule_types();
        $empty = ['type' => '', 'pattern' => '', 'connection' => Connections::PRIMARY];
        Fields::card_open(
            __('Routing rules', 's-edv-mail'),
            __('The first matching rule decides which connection sends an email. Without a match the main connection is used. The email log shows for every email which rule matched.', 's-edv-mail'),
            help: 'routes',
        );
        ?>
        <datalist id="s-edv-mail-sources">
            <?php foreach (Connections::sources() as $folder => $name) : ?>
                <option value="<?php echo esc_attr((string) $folder); ?>" label="<?php echo esc_attr($name); ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <table class="widefat striped s-edv-mail-rules" data-hints="<?php echo esc_attr((string) wp_json_encode($hints)); ?>">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Condition', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Value', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Send through', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
                <?php
                foreach ([...$rules, $empty] as $index => $rule) {
                    self::rule((string) $index, $rule, $targets, $hints);
                }
                ?>
            </tbody>
        </table>
        <template id="s-edv-mail-rule-template"><?php self::rule('__index__', $empty, $targets, $hints); ?></template>
        <p class="hide-if-no-js"><button type="button" class="button" id="s-edv-mail-rule-add"><?php esc_html_e('Add a rule', 's-edv-mail'); ?></button></p>
        <p class="description"><?php esc_html_e('To remove a rule, clear its value. Empty rows are ignored.', 's-edv-mail'); ?></p>
        <?php
        Fields::card_close();
    }

    /**
     * Prints one row of the routing rules. $index is its number in the field names, $hints explain the conditions.
     */
    private static function rule(string $index, array $rule, array $targets, array $hints): void
    {
        $types =
            ['' => __('Choose a condition', 's-edv-mail')] +
            array_map(static fn(array $type): string => $type['label'], Connections::rule_types());
        $type = isset($hints[$rule['type'] ?? '']) ? (string) $rule['type'] : '';
        $pattern = (string) ($rule['pattern'] ?? '');
        $problem = $pattern !== '' ? Connections::rule_problem($rule) : '';
        $name = 's_edv_mail[routes][' . $index . ']';
        $hint_id = 's-edv-mail-rule-hint-' . $index;
        $problem_id = 's-edv-mail-rule-problem-' . $index;
        ?>
        <tr>
            <td data-label="<?php esc_attr_e('Condition', 's-edv-mail'); ?>"><?php Fields::options($name . '[type]', $types, $type, '', __('Condition', 's-edv-mail'), 's-edv-mail-rule-type'); ?></td>
            <td data-label="<?php esc_attr_e('Value', 's-edv-mail'); ?>">
                <input class="regular-text s-edv-mail-rule-value" type="text" name="<?php echo esc_attr($name . '[pattern]'); ?>" value="<?php echo esc_textarea($pattern); // esc_attr() would leave entities in the value as they are. ?>" placeholder="<?php echo esc_attr($hints[$type]['example']); ?>" aria-label="<?php esc_attr_e('Value', 's-edv-mail'); ?>" aria-describedby="<?php echo esc_attr($problem !== '' ? $problem_id . ' ' . $hint_id : $hint_id); ?>" autocomplete="off"<?php echo $type === 'source' ? ' list="s-edv-mail-sources"' : ''; ?>>
                <p class="description s-edv-mail-rule-hint" id="<?php echo esc_attr($hint_id); ?>"><?php echo esc_html($hints[$type]['hint']); ?></p>
                <?php if ($problem !== '') : ?>
                    <p class="s-edv-mail-rule-problem" id="<?php echo esc_attr($problem_id); ?>"><?php echo esc_html($problem); ?></p>
                <?php endif; ?>
            </td>
            <td data-label="<?php esc_attr_e('Send through', 's-edv-mail'); ?>">
                <?php Fields::options($name . '[connection]', $targets, $rule['connection'] ?? Connections::PRIMARY, '', __('Send through', 's-edv-mail')); ?>
                <button type="button" class="button-link hide-if-no-js s-edv-mail-rule-up"><?php esc_html_e('Move up', 's-edv-mail'); ?></button>
            </td>
        </tr>
        <?php
    }

    /**
     * Prints the card that tells which way an email would take, without sending it. After a try it is open. $notices tells
     * whether the notices of this screen belong to it.
     */
    private static function try_route(bool $notices): void
    {
        $user = get_current_user_id();
        $tried = (array) (get_transient(Actions::TRIED . $user) ?: []);
        delete_transient(Actions::TRIED . $user);
        Fields::fold_open(
            __('Try the rules', 's-edv-mail'),
            __('Shows which connection an email would take with the saved rules. Nothing is sent. Rules about the message text cannot be tried here.', 's-edv-mail'),
            '',
            $tried !== [],
            id: 's-edv-mail-route',
        );
        if ($notices) {
            Admin::notices('route');
        }
        Fields::form_open('s_edv_mail_route', 's_edv_mail_route');
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('to', __('Recipient', 's-edv-mail'), $tried['to'] ?? '', ['type' => 'email']);
            Fields::text('subject', __('Subject', 's-edv-mail'), $tried['subject'] ?? '');
            Fields::text('from', __('Sender address', 's-edv-mail'), $tried['from'] ?? '', ['type' => 'email']);
            Fields::select(
                'source',
                __('Sending plugin or theme', 's-edv-mail'),
                ['' => __('Any', 's-edv-mail')] + Connections::sources(),
                $tried['source'] ?? '',
            );
            ?>
        </tbody></table>
        <?php
        submit_button(__('Show connection', 's-edv-mail'), 'secondary', 'submit', false);
        echo '</form>';
        Fields::fold_close();
    }

    /**
     * Prints the card that sends a test email through one of the additional connections. $labels are their names by key, $via
     * is the one that was just added or tested. With it the card is open and shows the notices of this screen.
     */
    private static function try_connection(array $labels, string $via): void
    {
        Fields::fold_open(
            __('Test an additional connection', 's-edv-mail'),
            __('Sends one email through this connection with its saved settings, so you know it works before you need it.', 's-edv-mail'),
            '',
            $via !== '',
            id: 's-edv-mail-try',
        );
        if ($via !== '') {
            Admin::notices('route');
        }
        Fields::form_open('s_edv_mail_test_mail', 's_edv_mail_test_mail');
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::select('via', __('Connection', 's-edv-mail'), $labels, $via);
// The card above has a field with the same name.
            Fields::text('to', __('Send the test email to', 's-edv-mail'), GuidePage::recipient(), [
            'type' => 'email',
            'required' => true,
            'id' => 's-edv-mail-via-to',
            ]);
            ?>
        </tbody></table>
        <?php
        submit_button(__('Send test email', 's-edv-mail'), 'secondary', 'submit', false);
        echo '</form>';
        Fields::fold_close();
    }
}
