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
    private const EMPTY_RULES = 3;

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
        $options = [Settings::SMTP => __('SMTP server (mailbox or mail provider)', 's-edv-mail')];
        foreach (Providers::all() as $key => $service) {
            /* translators: %s: name of a mail service. */
            $options[$key] = sprintf(__('%s (mail service over HTTPS)', 's-edv-mail'), $service['label']);
        }
        $options[Settings::WEBSERVER] = __('Web server without SMTP (PHP mail), with log', 's-edv-mail');
        return $options;
    }

    /**
     * Connections saved under “Additional connections”, offered as main connection.
     */
    private static function saved_options(): array
    {
        $options = [];
        foreach (Connections::named() as $key => $item) {
            if (empty($item['operator'])) {
                /* translators: %s: name of a saved connection. */
                $options['saved:' . $key] = sprintf(__('Saved connection: %s', 's-edv-mail'), $item['label']);
            }
        }
        return $options;
    }

    /**
     * Fields for the access data of a mail service. Rows that a service does not need are hidden by the script.
     */
    private static function service_fields(string $name, array $values, bool $fixed_key = false): void
    {
        $service = Providers::all()[$values['mailer'] ?? ''] ?? [];
        if ($fixed_key) {
            Fields::info(__('API key', 's-edv-mail'), __('Set in wp-config.php (S_EDV_MAIL_API_KEY)', 's-edv-mail'), 'is-good', 's-edv-mail-if-service');
        } else {
            Fields::secret($name . '[api_key]', __('API key', 's-edv-mail'), ($values['api_key'] ?? '') !== '' && $service !== [], [
                'row' => 's-edv-mail-if-service',
                'help' => 'service',
                'description' => __('Stored encrypted in the database.', 's-edv-mail'),
            ]);
        }
        Fields::secret($name . '[api_secret]', __('Secret key', 's-edv-mail'), ($values['api_secret'] ?? '') !== '' && !empty($service['secret']), [
            'row' => 's-edv-mail-if-secret',
        ]);
        Fields::text($name . '[api_domain]', __('Sending domain', 's-edv-mail'), $values['api_domain'] ?? '', [
            'row' => 's-edv-mail-if-domain',
            'placeholder' => 'mg.example.com',
            'description' => __('The domain you added and confirmed in your account at the mail service.', 's-edv-mail'),
        ]);
        Fields::select($name . '[api_region]', __('Region', 's-edv-mail'), [
            '' => __('Standard', 's-edv-mail'),
            'eu' => __('European Union', 's-edv-mail'),
        ], $values['api_region'] ?? '', [
            'row' => 's-edv-mail-if-region',
            'description' => __('Choose the European Union only if your account or sending domain at the mail service was set up for it.', 's-edv-mail'),
        ]);
        Fields::note(__('Where to find the key', 's-edv-mail'), (string) ($service['hint'] ?? ''), 's-edv-mail-if-service', 's-edv-mail-note s-edv-mail-service-hint');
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
     * Screen “Setup”: sending method, sender, account connection and test email, on a new setup also the takeover from
     * another plugin and the guide without SMTP access, later the check of the DNS entries.
     */
    public static function setup(): void
    {
        $settings = Settings::get();
        $oauth = Settings::mailer() === Settings::SMTP && isset(Settings::OAUTH_HOSTS[$settings['auth']]);
        $fixed_password = Settings::fixed_password();
        $preset = ['' => __('Other server', 's-edv-mail')] + array_map(static fn(array $item): string => $item['label'], self::presets());

        $chosen = sanitize_key(Admin::query('service'));
        // After a refused form the fields show what was typed, everything else goes by the saved settings.
        $draft = Flash::take_form(get_current_user_id());
        $form = array_replace($settings, $draft);
        $mailer = $draft['mailer'] ?? Settings::mailer();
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
        if (!Settings::ready()) {
            self::takeover();
            self::no_access();
        }
        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'setup']);
        Fields::card_open(
            __('Sending method', 's-edv-mail'),
            __('Choose how WordPress sends its emails: through the SMTP server of your mailbox, or through a mail service. A mail service sends over HTTPS and also works when the hosting company blocks mail ports.', 's-edv-mail'),
            help: 'method',
            step: 1,
            id: 's-edv-mail-method'
        );
        ?>
        <table class="form-table s-edv-mail-method" role="presentation"><tbody>
            <?php
            // On a new setup sending is meant to start with the first save, so the box starts ticked.
            Fields::checkbox('s_edv_mail[enabled]', __('Sending', 's-edv-mail'), __('Send all WordPress emails with the method below', 's-edv-mail'), $draft['enabled'] ?? ($settings['enabled'] || !Settings::ready()), [
                'description' => __('When this is on, every WordPress email goes out through Mail by Schönfelder EDV. When it is off, WordPress sends email as it would without this plugin.', 's-edv-mail'),
            ]);
            Fields::select('s_edv_mail[mailer]', __('Send with', 's-edv-mail'), self::mailer_options() + self::saved_options(), Providers::known($chosen) ? $chosen : $mailer);
            Fields::note(
                __('Note', 's-edv-mail'),
                __('The main connection takes over the server and access data of this saved connection. The current main connection stays as an additional connection if its access data can be kept there. Your choice of the backup connection stays. If this saved connection is the backup connection, the backup connection is turned off.', 's-edv-mail'),
                's-edv-mail-if-saved'
            );
            Fields::note(
                __('Note', 's-edv-mail'),
                __('Emails leave through the mail function of the web server, as they do without this plugin. Log, queue and alerts work, but delivery is less reliable than with an SMTP server or a mail service.', 's-edv-mail'),
                's-edv-mail-if-webserver'
            );
            self::service_fields('s_edv_mail', ['mailer' => $mailer] + $form, Settings::fixed_api_key());
            ?>
            <?php if (Settings::fixed_host() === '') : ?>
            <tr class="s-edv-mail-if-smtp">
                <th scope="row"><label for="s-edv-mail-preset"><?php esc_html_e('Mail provider', 's-edv-mail'); ?></label></th>
                <td>
                    <?php Fields::options('', $preset, '', 's-edv-mail-preset'); ?>
                    <p class="description"><?php esc_html_e('Fills in server, port and encryption. Check the values against your provider’s settings.', 's-edv-mail'); ?></p>
                </td>
            </tr>
                <?php
                Fields::text('s_edv_mail[host]', __('SMTP server', 's-edv-mail'), $form['host'], ['row' => 's-edv-mail-if-smtp', 'placeholder' => 'smtp.example.com', 'description' => __('Many providers call it outgoing mail server.', 's-edv-mail')]);
            else :
                /* translators: %s: host name of the mail server. */
                Fields::info(__('SMTP server', 's-edv-mail'), sprintf(__('%s, set in wp-config.php (S_EDV_MAIL_HOST)', 's-edv-mail'), Settings::fixed_host()), 'is-good', 's-edv-mail-if-smtp');
            endif;
            Fields::port('s_edv_mail', $form['port'], $form['encryption'], 's-edv-mail-if-smtp', Settings::ports() === [] ? '' : Settings::port_problem());
            Fields::select('s_edv_mail[auth]', __('Sign-in', 's-edv-mail'), self::auth_options(), $form['auth'], ['row' => 's-edv-mail-if-smtp', 'help' => 'signin'] + (Connections::oauth_available() ? [] : [
                'description' => __('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail'),
            ]));
            if (Transport::active()) {
                Fields::note(
                    __('Before you save', 's-edv-mail'),
                    __('A new account or changed access data turns sending off when you save, until you click “Connect account”. Until then WordPress sends its emails as it does without this plugin.', 's-edv-mail'),
                    's-edv-mail-if-oauth',
                    's-edv-mail-next'
                );
            }
            if (Settings::fixed_username() !== '') {
                /* translators: %s: user name of the mailbox. */
                Fields::info(__('User name', 's-edv-mail'), sprintf(__('%s, set in wp-config.php (S_EDV_MAIL_USERNAME)', 's-edv-mail'), Settings::fixed_username()), 'is-good', 's-edv-mail-if-user');
            } else {
                Fields::text('s_edv_mail[username]', __('User name', 's-edv-mail'), $form['username'], [
                    'row' => 's-edv-mail-if-user',
                    'description' => __('Usually the full email address of the mailbox.', 's-edv-mail'),
                ]);
            }
            if ($fixed_password) {
                Fields::info(__('Password', 's-edv-mail'), __('Set in wp-config.php (S_EDV_MAIL_PASSWORD)', 's-edv-mail'), 'is-good', 's-edv-mail-if-password');
            } else {
                Fields::secret('s_edv_mail[password]', __('Password', 's-edv-mail'), $form['password'] !== '', [
                    'row' => 's-edv-mail-if-password',
                    'description' => __('Stored encrypted in the database. Gmail and many other providers need an app password here, which you create in your account there.', 's-edv-mail'),
                ]);
            }
            Fields::text('s_edv_mail[oauth_client_id]', __('Client ID', 's-edv-mail'), $form['oauth_client_id'], ['row' => 's-edv-mail-if-oauth']);
            Fields::secret('s_edv_mail[oauth_client_secret]', __('Client secret', 's-edv-mail'), $form['oauth_client_secret'] !== '', ['row' => 's-edv-mail-if-oauth']);
            Fields::text('s_edv_mail[oauth_tenant]', __('Tenant', 's-edv-mail'), $form['oauth_tenant'], [
                'row' => 's-edv-mail-if-microsoft',
                'placeholder' => 'common',
                'description' => __('Directory (tenant) ID of the Microsoft Entra app, or common, organizations, consumers.', 's-edv-mail'),
            ]);
            ?>
            <tr class="s-edv-mail-if-oauth">
                <th scope="row"><?php esc_html_e('Redirect address', 's-edv-mail'); ?></th>
                <td>
                    <code class="s-edv-mail-code"><?php echo esc_html(OAuthFlow::redirect_uri()); ?></code>
                    <p class="description"><?php esc_html_e('Enter this address as an authorized redirect URI in the OAuth client of your Google or Microsoft account.', 's-edv-mail'); ?></p>
                    <?php if (str_contains(OAuthFlow::redirect_uri(), '?')) : ?>
                        <p class="description"><strong><?php esc_html_e('Microsoft does not accept an address with a question mark for private accounts. First choose a structure other than “Plain” under Settings, Permalinks. The address then changes.', 's-edv-mail'); ?></strong></p>
                    <?php endif; ?>
                </td>
            </tr>
        </tbody></table>
        <?php
        Fields::card_close();
        Fields::card_open(
            __('Sender', 's-edv-mail'),
            __('The address must be allowed to send through the mail server or mail service, otherwise the emails are rejected.', 's-edv-mail'),
            help: 'sender',
            step: 2
        );
        $suggested = $form['from'] === '';
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[from]', __('Sender address', 's-edv-mail'), $suggested ? self::suggested_sender($settings) : $form['from'], ['type' => 'email', 'placeholder' => 'website@example.com'] + ($suggested ? [
                'description' => __('Suggested address. Check that your mail server or mail service may send with it.', 's-edv-mail'),
                'suggested' => true,
            ] : []));
            Fields::checkbox('s_edv_mail[force_from]', '', __('Use this address for every email, even if a plugin sets another one', 's-edv-mail'), (bool) $form['force_from']);
            Fields::text('s_edv_mail[from_name]', __('Sender name', 's-edv-mail'), $form['from_name']);
            Fields::checkbox('s_edv_mail[force_from_name]', '', __('Use this name for every email', 's-edv-mail'), (bool) $form['force_from_name']);
            ?>
        </tbody></table>
        <?php
        submit_button(__('Save settings', 's-edv-mail'));
        Fields::card_close();
        echo '</form>';

        if ($oauth) {
            self::account($settings);
        }
        self::test_mail($oauth ? 4 : 3, $draft !== []);
        self::dns();
    }

    /**
     * Offers the connections of other mail plugins. Shown until the setup is complete.
     */
    private static function takeover(): void
    {
        foreach (Takeover::found() as $plugin => $data) {
            Fields::card_open(
                /* translators: %s: name of a mail plugin. */
                sprintf(__('Take over from %s', 's-edv-mail'), $data['label']),
                __('This website already has a connection there. You can take it over with one click and do not have to enter anything again.', 's-edv-mail')
            );
            ?>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::info(__('SMTP server', 's-edv-mail'), $data['host'] . ':' . $data['port'] . ' · ' . Fields::encryption_options()[$data['encryption']], 'is-good');
                Fields::info(__('Sender address', 's-edv-mail'), $data['from'] !== '' ? $data['from'] : __('missing', 's-edv-mail'), $data['from'] !== '' ? 'is-good' : 'is-bad');
                Fields::info(__('Password', 's-edv-mail'), [
                    'ready' => __('found, is taken over encrypted', 's-edv-mail'),
                    'missing' => __('cannot be read, you enter it afterwards', 's-edv-mail'),
                    'none' => __('not needed', 's-edv-mail'),
                ][$data['password']], $data['password'] === 'missing' ? 'is-bad' : 'is-good');
                ?>
            </tbody></table>
            <?php
            Fields::form_open('s_edv_mail_takeover', 's_edv_mail_takeover', ['plugin' => $plugin]);
            submit_button(__('Take over this connection', 's-edv-mail'));
            echo '</form>';
            Fields::card_close();
        }
    }

    /**
     * Leads people without a mailbox for sending to a mail service, step by step. Closed at first, because most people have
     * their access data at hand.
     */
    private static function no_access(): void
    {
        $services = [
            'brevo' => 'https://www.brevo.com/',
            'mailjet' => 'https://www.mailjet.com/',
            'smtp2go' => 'https://www.smtp2go.com/',
            'resend' => 'https://resend.com/',
        ];
        $chosen = sanitize_key(Admin::query('service'));
        ?>
        <details class="s-edv-mail-card" id="s-edv-mail-no-access"<?php echo isset($services[$chosen]) ? ' open' : ''; ?>>
            <summary><?php esc_html_e('No SMTP access?', 's-edv-mail'); ?></summary>
            <p class="s-edv-mail-intro"><?php esc_html_e('If you have a mailbox for your domain, you already have SMTP access: use its email address and password below. Without a mailbox, a mail service sends for you. These four offer a free plan to start with. Check the limits on their websites. You sign the contract with the service, not with us.', 's-edv-mail'); ?></p>
        <?php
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
                    <li><?php esc_html_e('Add the domain of your website there. The service shows DNS records, which you enter where you manage your domain, usually at your hosting company. If you do not find the place, send the entries to its support.', 's-edv-mail'); ?></li>
                    <li><?php echo esc_html($data['hint']); ?></li>
                    <li><?php esc_html_e('Choose the service here, paste the key into the form below and save.', 's-edv-mail'); ?></li>
                </ol>
                <p><a class="button" href="<?php echo esc_url(Admin::url(Admin::SETUP, ['service' => $service]) . '#s-edv-mail-method'); ?>">
                    <?php /* translators: %s: name of a mail service. */ echo esc_html(sprintf(__('Set up %s', 's-edv-mail'), $data['label'])); ?>
                </a></p>
            </details>
            <?php
        }
        echo '</details>';
    }

    /**
     * Prints the last DNS check of the sender domain and the button for a new one.
     */
    private static function dns(): void
    {
        if (!Settings::ready()) {
            return;
        }
        $last = DnsCheck::last();
        Fields::card_open(
            __('DNS records of the sender domain', 's-edv-mail'),
            __('These entries at your domain help receivers check where your emails come from. What cannot be judged from here is left out, for example DKIM if the name of the key is not known.', 's-edv-mail'),
            id: 's-edv-mail-dns'
        );
        $states = [
            'good' => [__('fine, nothing to do', 's-edv-mail'), 'is-good'],
            'bad' => [__('needs attention', 's-edv-mail'), 'is-bad'],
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
        submit_button($last === [] ? __('Check DNS records', 's-edv-mail') : __('Check again', 's-edv-mail'), 'secondary', 'submit', false);
        echo '</form>';
        Fields::card_close();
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
        Fields::card_open(__('Account connection', 's-edv-mail'), help: $settings['auth'] === 'google' ? 'google' : 'microsoft', step: 3);
        if (!Connections::oauth_available()) {
            echo '<p>' . esc_html__('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail') . '</p>';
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
                esc_html_e('This website sends with the connected account.', 's-edv-mail');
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
        submit_button($connected ? __('Disconnect account', 's-edv-mail') : __('Connect account', 's-edv-mail'), $connected ? 'secondary' : 'primary', 'submit', false);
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
            id: 's-edv-mail-test'
        );
        Admin::notices('test');
        $to = (string) get_transient(Actions::TEST_TO . get_current_user_id());
        $active = Transport::active();
        if (!$active) {
            $waiting = Settings::ready()
                ? __('Sending is off. Turn on “Sending” in step 1 and save, then send a test email here.', 's-edv-mail')
                : __('First complete the steps above and save them. Then send a test email here.', 's-edv-mail');
            echo '<p class="s-edv-mail-next">' . esc_html($waiting) . '</p>';
        }
        ?>
        <div class="s-edv-mail-unsaved" role="status"<?php echo $changed ? ' data-changed="1"' : ''; ?> data-text="<?php esc_attr_e('You changed settings above. Save them first, the test email uses the saved settings.', 's-edv-mail'); ?>"></div>
        <?php
        Fields::form_open('s_edv_mail_test_mail', 's_edv_mail_test_mail');
        ?>
            <label class="s-edv-mail-label" for="s-edv-mail-test-to"><?php esc_html_e('Recipient of the test email', 's-edv-mail'); ?></label>
            <input class="regular-text" id="s-edv-mail-test-to" name="to" type="email" required value="<?php echo esc_attr($to !== '' ? $to : wp_get_current_user()->user_email); ?>">
            <?php submit_button(__('Send test email', 's-edv-mail'), $active ? 'primary' : 'secondary', 'submit', false, $active ? ['id' => 's-edv-mail-test-send'] : ['id' => 's-edv-mail-test-send', 'disabled' => 'disabled']); ?>
        </form>
        <?php
        Fields::card_close();
    }

    /**
     * Screen “Connections”: additional connections, backup connection and routing rules.
     */
    public static function connections(): void
    {
        $settings = Settings::get();
        $stored = Connections::stored();
        $labels = Connections::choices();
        $conditions = Connections::rule_types();
        $types = ['' => __('Choose a condition', 's-edv-mail')] + array_map(static fn(array $type): string => $type['label'], $conditions);

        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'connections']);
        Fields::card_open(
            __('Additional connections', 's-edv-mail'),
            __('More SMTP servers or mail services for the backup connection, for routing rules and for alert emails.', 's-edv-mail')
        );
        foreach ($stored as $key => $item) {
            if (is_array($item)) {
                self::connection('s_edv_mail[connections][' . $key . ']', $item, true);
            }
        }
        self::connection('s_edv_mail[new]', [], false);
        Fields::card_close();

        Fields::card_open(
            __('Backup connection', 's-edv-mail'),
            __('If sending fails before the email was handed over, for example because the server cannot be reached, refuses the sign-in or rejects the sender, the email goes out through the backup connection. Once the message was handed over, there is no second attempt, so no email is sent twice.', 's-edv-mail'),
            help: 'backup'
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::select(
                's_edv_mail[backup]',
                __('Backup connection', 's-edv-mail'),
                ['' => __('Off', 's-edv-mail')] + array_diff_key($labels, [Connections::PRIMARY => true]),
                $settings['backup']
            );
            ?>
        </tbody></table>
        <?php
        submit_button(__('Save connections', 's-edv-mail'), 'primary', 'submit', true, ['id' => 's-edv-mail-save-backup']);
        Fields::card_close();

        Fields::card_open(
            __('Routing rules', 's-edv-mail'),
            __('The first matching rule decides which connection sends an email. Without a match the main connection is used. The email log shows for every email which rule matched.', 's-edv-mail'),
            help: 'routes'
        );
        $rules = array_merge((array) $settings['routes'], array_fill(0, self::EMPTY_RULES, ['type' => '', 'pattern' => '', 'connection' => Connections::PRIMARY]));
        $hints = ['' => ['hint' => __('Choose what the rule checks.', 's-edv-mail'), 'example' => '']] + $conditions;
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
            foreach ($rules as $index => $rule) :
                $type = isset($hints[$rule['type'] ?? '']) ? (string) $rule['type'] : '';
                $problem = ($rule['pattern'] ?? '') !== '' ? Connections::rule_problem($rule) : '';
                $hint_id = 's-edv-mail-rule-hint-' . $index;
                ?>
                <tr>
                    <td><?php Fields::options('s_edv_mail[routes][' . $index . '][type]', $types, $type, '', __('Condition', 's-edv-mail'), 's-edv-mail-rule-type'); ?></td>
                    <td>
                        <input class="regular-text s-edv-mail-rule-value" type="text" name="<?php echo esc_attr('s_edv_mail[routes][' . $index . '][pattern]'); ?>" value="<?php echo esc_textarea((string) ($rule['pattern'] ?? '')); ?>" placeholder="<?php echo esc_attr($hints[$type]['example']); ?>" aria-label="<?php esc_attr_e('Value', 's-edv-mail'); ?>" aria-describedby="<?php echo esc_attr($hint_id); ?>" autocomplete="off"<?php echo $type === 'source' ? ' list="s-edv-mail-sources"' : ''; ?>>
                        <p class="description s-edv-mail-rule-hint" id="<?php echo esc_attr($hint_id); ?>"><?php echo esc_html($hints[$type]['hint']); ?></p>
                        <?php if ($problem !== '') : ?>
                            <p class="s-edv-mail-rule-problem"><?php echo esc_html($problem); ?></p>
                        <?php endif; ?>
                    </td>
                    <td><?php Fields::options('s_edv_mail[routes][' . $index . '][connection]', $labels, $rule['connection'] ?? Connections::PRIMARY, '', __('Send through', 's-edv-mail')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description"><?php esc_html_e('Leave the value empty to remove a rule. Empty rows are ignored.', 's-edv-mail'); ?></p>
        <?php
        submit_button(__('Save connections', 's-edv-mail'));
        Fields::card_close();
        echo '</form>';
    }

    /**
     * Prints the fields of one additional connection. $name is the common beginning of the field names, $existing is
     * false for the empty form that adds a new one.
     */
    private static function connection(string $name, array $item, bool $existing): void
    {
        ?>
        <fieldset class="s-edv-mail-connection">
            <legend><?php echo esc_html($existing ? (string) ($item['label'] ?? '') : __('Add a connection', 's-edv-mail')); ?></legend>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::text($name . '[label]', __('Name', 's-edv-mail'), $item['label'] ?? '', ['placeholder' => __('Backup server', 's-edv-mail')]);
                Fields::select($name . '[mailer]', __('Send with', 's-edv-mail'), self::mailer_options(), $item['mailer'] ?? Settings::SMTP);
                self::service_fields($name, $item);
                Fields::text($name . '[host]', __('SMTP server', 's-edv-mail'), $item['host'] ?? '', ['row' => 's-edv-mail-if-smtp', 'placeholder' => 'smtp.example.com']);
                Fields::port($name, $item['port'] ?? 587, $item['encryption'] ?? 'tls', 's-edv-mail-if-smtp');
                Fields::select($name . '[auth]', __('Sign-in', 's-edv-mail'), [
                    'password' => __('User name and password', 's-edv-mail'),
                    'none' => __('No sign-in (local relay)', 's-edv-mail'),
                ], $item['auth'] ?? 'password', ['row' => 's-edv-mail-if-smtp']);
                Fields::text($name . '[username]', __('User name', 's-edv-mail'), $item['username'] ?? '', ['row' => 's-edv-mail-if-user']);
                Fields::secret($name . '[password]', __('Password', 's-edv-mail'), ($item['password'] ?? '') !== '', ['row' => 's-edv-mail-if-password']);
                Fields::text($name . '[from]', __('Sender address', 's-edv-mail'), $item['from'] ?? '', [
                    'type' => 'email',
                    'description' => __('Optional. Use it if this connection only accepts another sender address than the main connection.', 's-edv-mail'),
                ]);
                if ($existing) {
                    Fields::checkbox($name . '[delete]', __('Remove', 's-edv-mail'), __('Delete this connection when saving', 's-edv-mail'), false);
                }
                ?>
            </tbody></table>
        </fieldset>
        <?php
    }
}
