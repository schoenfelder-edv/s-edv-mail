<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The settings of a website, together with the network defaults and the values fixed in wp-config.php.
 */
final class Settings
{
    public const OPTION = 's_edv_mail_settings';
    public const NETWORK = 's_edv_mail_network_defaults';
    public const RETENTION = [7, 14, 30, 60, 90, 180, 365];
    public const MAX_NAME = 100;
    public const MAX_RATE = 100000;
    public const SMTP = 'smtp';
    public const WEBSERVER = 'webserver';
    public const ENCRYPTION = ['tls', 'ssl', 'none'];
    public const AUTH = ['password', 'none', 'google', 'microsoft'];
    public const ROUTE_TYPES = ['subject', 'body', 'source', 'sender', 'recipient', 'domain'];
    public const MUTED = [
        'mute_comment_author', 'mute_comment_moderator', 'mute_new_user_admin', 'mute_password_change',
        'mute_core_updates', 'mute_plugin_updates', 'mute_theme_updates',
    ];

    /**
     * Ports accepted where the person who saves the settings cannot change the code of the website.
     */
    public const MAIL_PORTS = [25, 465, 587, 2465, 2525, 2587];

    private const NETWORK_FIELDS = ['host', 'port', 'encryption', 'username', 'from'];

    /**
     * Mail servers of the providers whose accounts can sign in with OAuth.
     */
    public const OAUTH_HOSTS = [
        'google' => ['smtp.gmail.com'],
        'microsoft' => ['smtp.office365.com', 'smtp-mail.outlook.com'],
    ];

    /**
     * Every setting with its initial value. Only these keys are ever stored.
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'mailer' => self::SMTP,
            'api_key' => '',
            'api_secret' => '',
            'api_region' => '',
            'api_domain' => '',
            'host' => '',
            'port' => 587,
            'encryption' => 'tls',
            'auth' => 'password',
            'username' => '',
            'password' => '',
            'oauth_client_id' => '',
            'oauth_client_secret' => '',
            'oauth_tenant' => '',
            'oauth_refresh_token' => '',
            'from' => '',
            'from_name' => '',
            'force_from' => true,
            'force_from_name' => false,
            'backup' => '',
            'routes' => [],
            'store_body' => false,
            'store_files' => false,
            'retention' => 30,
            'queue' => false,
            'rate' => 0,
            'rate_period' => 'hour',
            'allow_forward' => false,
            'summary_to' => '',
            'tracking' => false,
            'mainwp' => false,
        ] + array_fill_keys(self::MUTED, false);
    }

    /**
     * The saved network settings, or an empty array if there is no network.
     */
    private static function network(): array
    {
        $network = is_multisite() ? get_site_option(self::NETWORK, []) : [];
        return is_array($network) ? $network : [];
    }

    /**
     * The network settings that serve as defaults for every website.
     */
    public static function network_defaults(): array
    {
        return array_intersect_key(self::network(), array_flip(self::NETWORK_FIELDS));
    }

    /**
     * In a network the plugin is managed by network administrators unless they hand it to the site administrators.
     */
    public static function delegated(): bool
    {
        return !empty(self::network()['site_admins']);
    }

    /**
     * Capability needed to open the screens and to change anything.
     */
    public static function capability(): string
    {
        return is_multisite() && !self::delegated() ? 'manage_network_options' : 'manage_options';
    }

    /**
     * True where the administrators of the website also control its code: a single website without locked file changes.
     */
    private static function self_managed(): bool
    {
        return !is_multisite() && !(defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS);
    }

    /**
     * True where the person who saves the settings is not the one who runs the server:
     * site administrators in a network, and websites with locked file changes.
     */
    public static function restricted(): bool
    {
        return (is_multisite() && self::delegated()) || (defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS);
    }

    /**
     * True where a saved mail server has to be on the internet: while restricted() applies, and in a network also after the
     * site administrators have lost the plugin again. The servers they chose are still saved then.
     */
    public static function internet_only(): bool
    {
        return self::restricted() || !empty(self::network()['delegated_before']);
    }

    /**
     * Only what is saved for this website.
     */
    private static function saved(): array
    {
        $saved = get_option(self::OPTION, []);
        return is_array($saved) ? $saved : [];
    }

    /**
     * The saved settings over the network defaults and the initial values, without anything from wp-config.php.
     */
    public static function stored(): array
    {
        return array_replace(self::defaults(), self::network_defaults(), self::saved());
    }

    /**
     * The settings in effect. Saved values take precedence over the network defaults, and server and user name from
     * wp-config.php over both. Secrets stay encrypted.
     */
    public static function get(): array
    {
        $settings = self::stored();
        if ($settings['from_name'] === '') {
            $settings['from_name'] = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        }
        if (self::fixed_host() !== '') {
            // A password saved for another server must not go to the one from wp-config.php.
            $settings['password'] = $settings['host'] === self::fixed_host() ? $settings['password'] : '';
            $settings['host'] = self::fixed_host();
            // The setting "no encryption" of a local server must not send a password to another one in plain text.
            if ($settings['encryption'] === 'none' && $settings['auth'] !== 'none' && !Host::loopback($settings['host'])) {
                $settings['encryption'] = 'tls';
            }
        }
        if (self::fixed_username() !== '') {
            $settings['username'] = self::fixed_username();
        }
        return $settings;
    }

    /**
     * True if sending through the plugin is turned on. A website of the network that another website switches to counts only if
     * the plugin is active there. Otherwise nothing would work off its queue.
     */
    public static function enabled(): bool
    {
        return self::get()['enabled'] && self::active_here();
    }

    /**
     * False while WordPress is switched to a website of the network on which the plugin is not active.
     */
    public static function active_here(): bool
    {
        if (!is_multisite() || !ms_is_switched()) {
            return true;
        }
        $plugin = plugin_basename(PLUGIN_FILE);
        $network = (array) get_network_option((int) get_site()?->network_id, 'active_sitewide_plugins', []);
        return isset($network[$plugin]) || in_array($plugin, (array) get_option('active_plugins', []), true);
    }

    /**
     * Number of days until log entries are deleted.
     */
    public static function retention(): int
    {
        $days = (int) self::get()['retention'];
        return in_array($days, self::RETENTION, true) ? $days : 30;
    }

    /**
     * Text of a constant from wp-config.php, or an empty string.
     */
    private static function from_config(string $name): string
    {
        $value = defined($name) ? constant($name) : '';
        return is_string($value) ? $value : '';
    }

    /**
     * S_EDV_MAIL_HOST in wp-config.php binds the main connection, and with it S_EDV_MAIL_PASSWORD, to one server.
     * Returns an empty string if it is missing or no valid host.
     */
    public static function fixed_host(): string
    {
        $host = strtolower(self::clean_line(self::from_config('S_EDV_MAIL_HOST')));
        return Host::valid($host) ? $host : '';
    }

    /**
     * S_EDV_MAIL_USERNAME in wp-config.php fixes the user name of the main connection, so the password
     * from wp-config.php is only used for the account the operator named.
     */
    public static function fixed_username(): string
    {
        return self::clean_line(self::from_config('S_EDV_MAIL_USERNAME'));
    }

    /**
     * The password from wp-config.php belongs to the operator of the server. Where other people
     * save the settings, it is only sent to the server the operator named: S_EDV_MAIL_HOST,
     * or the server of the network defaults.
     */
    private static function password_bound_to(string $host): bool
    {
        if (self::from_config('S_EDV_MAIL_PASSWORD') === '') {
            return false;
        }
        if (self::self_managed()) {
            return true;
        }
        $named = self::fixed_host() !== '' ? self::fixed_host() : (string) (self::network()['host'] ?? '');
        return $named !== '' && $named === $host;
    }

    /**
     * True if the main connection uses the password from wp-config.php.
     */
    public static function fixed_password(): bool
    {
        return self::password_bound_to((string) self::get()['host']);
    }

    /**
     * True if wp-config.php holds a password that the main connection would need, but that is not used
     * because the server was not named by the operator.
     */
    public static function password_unused(): bool
    {
        $settings = self::get();
        return self::from_config('S_EDV_MAIL_PASSWORD') !== '' && !self::fixed_password()
            && self::mailer() === self::SMTP && $settings['auth'] === 'password' && $settings['password'] === '';
    }

    /**
     * S_EDV_MAIL_PASSWORD in wp-config.php takes precedence over the saved password.
     */
    public static function password(): string
    {
        return self::fixed_password() ? self::from_config('S_EDV_MAIL_PASSWORD') : Vault::unlock((string) self::get()['password']);
    }

    /**
     * Sending method of the main connection: SMTP, a mail service or the mail function of the web server.
     */
    public static function mailer(): string
    {
        $mailer = (string) self::get()['mailer'];
        return $mailer === self::WEBSERVER || Providers::known($mailer) ? $mailer : self::SMTP;
    }

    /**
     * S_EDV_MAIL_API_SERVICE in wp-config.php names the mail service the key from wp-config.php belongs to.
     */
    public static function fixed_service(): string
    {
        $service = strtolower(self::clean_line(self::from_config('S_EDV_MAIL_API_SERVICE')));
        return Providers::known($service) ? $service : '';
    }

    /**
     * The key from wp-config.php belongs to the operator of the server and is only sent to the service the
     * operator named. Only on a self-managed website may the name be missing: the key then goes to the chosen
     * service. In a network it may not, because the service can date from a time when others saved the settings.
     */
    private static function api_key_bound_to(string $service): bool
    {
        if (self::from_config('S_EDV_MAIL_API_KEY') === '') {
            return false;
        }
        if (self::from_config('S_EDV_MAIL_API_SERVICE') !== '') {
            return self::fixed_service() === $service;
        }
        return self::self_managed();
    }

    /**
     * True if the key from wp-config.php is used for the main connection.
     */
    public static function fixed_api_key(): bool
    {
        return self::api_key_bound_to(self::mailer());
    }

    /**
     * Constants in wp-config.php whose value cannot be used, for example because of a typing error.
     */
    public static function unusable_constants(): array
    {
        return array_keys(array_filter([
            'S_EDV_MAIL_HOST' => self::from_config('S_EDV_MAIL_HOST') !== '' && self::fixed_host() === '',
            'S_EDV_MAIL_API_SERVICE' => self::from_config('S_EDV_MAIL_API_SERVICE') !== '' && self::fixed_service() === '',
        ]));
    }

    /**
     * Name of the constant in wp-config.php that would replace data of a saved connection if it became the main connection,
     * or an empty string. Where other people save the settings, a password or key from wp-config.php always counts as different:
     * the answer must not tell whether a guess is right.
     */
    public static function overriding_constant(array $connection): string
    {
        $signs_in = ($connection['auth'] ?? '') === 'password';
        $replaces = static fn(string $constant, string $saved): bool => self::restricted() || self::from_config($constant) !== $saved;
        if ($connection['mailer'] === self::SMTP) {
            return match (true) {
                self::fixed_host() !== '' && self::fixed_host() !== $connection['host'] => 'S_EDV_MAIL_HOST',
                $signs_in && self::fixed_username() !== '' && self::fixed_username() !== $connection['username'] => 'S_EDV_MAIL_USERNAME',
                $signs_in && self::password_bound_to($connection['host']) && $replaces('S_EDV_MAIL_PASSWORD', $connection['password']) => 'S_EDV_MAIL_PASSWORD',
                default => '',
            };
        }
        return $connection['mailer'] !== self::WEBSERVER && self::api_key_bound_to($connection['mailer'])
            && $replaces('S_EDV_MAIL_API_KEY', $connection['api']['key']) ? 'S_EDV_MAIL_API_KEY' : '';
    }

    /**
     * True if the main connection uses a mail service and wp-config.php holds a key that is not used for it,
     * because the operator did not name the service.
     */
    public static function api_key_unused(): bool
    {
        return self::from_config('S_EDV_MAIL_API_KEY') !== '' && !self::fixed_api_key()
            && Providers::known(self::mailer());
    }

    /**
     * Access data of the mail service of the main connection. S_EDV_MAIL_API_KEY in wp-config.php takes precedence.
     */
    public static function api(): array
    {
        $settings = self::get();
        return [
            'provider' => self::mailer(),
            'key' => self::fixed_api_key() ? self::from_config('S_EDV_MAIL_API_KEY') : Vault::unlock((string) $settings['api_key']),
            'secret' => Vault::unlock((string) $settings['api_secret']),
            'region' => (string) $settings['api_region'],
            'domain' => (string) $settings['api_domain'],
        ];
    }

    /**
     * Returns the OAuth configuration of the main connection, with or without a refresh token.
     */
    public static function oauth(bool $connected = true): array
    {
        $settings = self::get();
        $provider = $settings['auth'];
        if (!isset(self::OAUTH_HOSTS[$provider]) || !in_array($settings['host'], self::OAUTH_HOSTS[$provider], true)) {
            return [];
        }
        $config = [
            'provider' => $provider,
            'client_id' => $settings['oauth_client_id'],
            'client_secret' => Vault::unlock($settings['oauth_client_secret']),
            'tenant' => $provider === 'microsoft' ? $settings['oauth_tenant'] : '',
            'username' => $settings['username'],
            'refresh_token' => Vault::unlock($settings['oauth_refresh_token']),
        ];
        if ($config['client_id'] === '' || $config['client_secret'] === ''
            || ($provider === 'microsoft' && !self::valid_tenant($config['tenant']))
            || ($connected && $config['refresh_token'] === '')) {
            return [];
        }
        return $config;
    }

    /**
     * True if the data of the main connection is complete, whether or not sending is turned on.
     */
    public static function ready(): bool
    {
        $settings = self::get();
        $mailer = self::mailer();
        if (!is_email($settings['from'])) {
            return false;
        }
        if ($mailer === self::WEBSERVER) {
            return true;
        }
        if ($mailer !== self::SMTP) {
            return Providers::complete(self::api());
        }
        if ($settings['host'] === '') {
            return false;
        }
        if ($settings['auth'] === 'none') {
            return true;
        }
        if ($settings['username'] === '') {
            return false;
        }
        return $settings['auth'] === 'password'
            ? self::password() !== ''
            : Connections::oauth_available() && self::oauth() !== [];
    }

    /**
     * Ports a connection may use. Without a list every port is accepted.
     */
    public static function ports(): array
    {
        $ports = apply_filters('s_edv_mail_ports', self::restricted() ? self::MAIL_PORTS : [], get_current_blog_id());
        return array_values(array_unique(array_map('intval', is_array($ports) ? $ports : self::MAIL_PORTS)));
    }

    /**
     * Returns the port as a number, or false if it is no port or not accepted on this website.
     * $kept is the port a connection already uses for the same server. It stays valid, so a connection
     * that was saved before the list applied can still be edited.
     */
    public static function port($value, int $kept = 0)
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $ports = self::ports();
        return $port !== false && ($ports === [] || $port === $kept || in_array($port, $ports, true)) ? $port : false;
    }

    /**
     * Message for a port that is not accepted.
     */
    public static function port_problem(): string
    {
        $ports = self::ports();
        return $ports === []
            ? __('The port must be a number between 1 and 65535.', 's-edv-mail')
            /* translators: %s: list of port numbers. */
            : sprintf(__('This website accepts only these ports for mail servers: %s.', 's-edv-mail'), implode(', ', $ports));
    }

    /**
     * Passwords and keys are only saved encrypted. With an unusable S_EDV_MAIL_KEY nothing can be encrypted,
     * so nothing is saved or created instead of replacing the saved values with empty ones. Returns the message for this
     * case, otherwise an empty string.
     */
    public static function sealing_problem(): string
    {
        return Vault::key_invalid()
            ? __('S_EDV_MAIL_KEY in wp-config.php is not a valid key, so passwords and keys cannot be encrypted. Nothing was changed. Correct the key and try again.', 's-edv-mail')
            : '';
    }

    /**
     * True for a Microsoft tenant: one of the general names or an ID.
     */
    public static function valid_tenant(string $tenant): bool
    {
        return in_array($tenant, ['common', 'organizations', 'consumers'], true)
            || preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di', $tenant) === 1;
    }

    /**
     * Text without control characters and without spaces around it. Anything but a single value becomes an empty
     * string.
     */
    public static function clean_line($value): string
    {
        return is_scalar($value) ? trim(preg_replace('/[\x00-\x1f\x7f]/', '', (string) $value)) : '';
    }

    /**
     * Hides recognizable secrets in a text for the log: secret values in links, passwords, keys and one-time codes.
     * A text in another character set is converted first, because the patterns cannot read it otherwise.
     */
    public static function mask(string $text): string
    {
        $named = '(?:one[ -]?time|log[ -]?in|sign[ -]?in|security|verification|confirmation|authentication|access|activation)[ -]?(?:code|pin|passcode|password)'
            . '|(?:einmal|anmelde|login|sicherheits|bestätigungs|verifizierungs|zugangs|aktivierungs)[ -]?(?:code|pin|passwort|kennwort)'
            . '|(?:code|código|codice) d[ei] (?:vérification|connexion|confirmation|sécurité|verificación|confirmación|acceso|seguridad|verifica|conferma|accesso|sicurezza)'
            . '|(?:verificatie|inlog|beveiligings|bevestigings|toegangs)code|otp|tan|pin|passcode';
        $code = '(?=[A-Z0-9-]*\d)[A-Z0-9][A-Z0-9-]{3,11}\b';
        return preg_replace([
            // An encoded word that readable() could not decode.
            '~=\?[^?\s]+\?[bq]\?[^?]*\?=~i',
            '~([?&;](?:[a-z0-9]+[_-])*(?:key|token|code|hash|otp|password|secret|signature|plt)=)[^\s&"\'<>]{4,}~i',
            '~\b((?:password|passwort|kennwort|api[ _-]?key|client[ _-]?secret|access[ _-]?token)\s*[:=]\s*)\S+~iu',
            '~\b((?:bearer|basic)\s+)[a-z0-9+/_.=-]{16,}~i',
            '~\b((?:' . $named . ')(?:\s+(?:is|ist|lautet|est|es|è))?\s*[:=#–-]?\s*)' . $code . '~iu',
            '~\b\d{4,8}(?=\s+(?:is|ist)\s+(?:your|the|ihr|dein|der)\s+(?:\S+\s+){0,3}?\S*(?:code|pin|passcode|password|passwort)\b)~iu',
        ], ['***', '$1***', '$1***', '$1***', '$1***', '***'], self::readable($text)) ?? '***';
    }

    /**
     * The text in valid UTF-8. Anything else is read as Windows-1252, the usual character set of older plugins. A subject that
     * its plugin has already encoded for the header of an email is decoded, as every mail program does.
     */
    public static function readable(string $text): string
    {
        if (str_contains($text, '=?') && function_exists('mb_decode_mimeheader')) {
            // Only the encoded words, because the decoder would damage umlauts next to them. Spaces between two of them do not count.
            // Older PHP versions leave the underscores that stand for spaces.
            $word = '=\?[^?\s]+\?[bq]\?[^?]*\?=';
            $text = preg_replace_callback("/$word(?:\s+$word)*/i", static fn(array $words): string => mb_decode_mimeheader(
                (string) preg_replace_callback('/\?q\?[^?]*\?=/i', static fn(array $quoted): string => str_replace('_', '=20', $quoted[0]), $words[0])
            ), $text) ?? $text;
        }
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        return function_exists('mb_convert_encoding') ? (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252') : self::utf8($text, PHP_INT_MAX);
    }

    /**
     * Valid UTF-8 of at most $max bytes. Unreadable bytes are replaced, a character is never cut in half.
     */
    public static function utf8(string $text, int $max): string
    {
        $valid = static fn(string $value, int $mode): string => (string) json_decode((string) wp_json_encode($value, $mode));
        return $valid(substr($valid($text, JSON_INVALID_UTF8_SUBSTITUTE), 0, $max), JSON_INVALID_UTF8_IGNORE);
    }

    /**
     * A typed password or key without control characters. Unlike in clean_line(), spaces around it stay, because they
     * can be part of it.
     */
    public static function secret($value): string
    {
        return is_scalar($value) ? preg_replace('/[\x00-\x1f\x7f]/', '', (string) $value) : '';
    }

    /**
     * Changes single settings and leaves all others as they are stored at this moment. What was never stored stays out,
     * so the network defaults still reach it when they change later.
     */
    public static function update(array $changes): void
    {
        // A long request, such as the maintenance task, must not write back what it read before somebody saved the settings.
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        update_option(self::OPTION, array_intersect_key(array_replace(self::saved(), $changes), self::defaults()));
    }

    /**
     * True if the last save_setup() or Connections::promote() of this request stored nothing because of a problem in the
     * entered data.
     */
    public static bool $refused = false;

    /**
     * Validates and stores the main connection. Returns the list of problems found. With a problem in the entered data
     * nothing is stored and $refused is set. If only the setup is still incomplete, the data is stored and sending stays off.
     * Data from a settings file may name another server without bringing its password. The saved one is dropped then.
     * Changed access data lets postponed emails go out with the next run, and the access of an account that is no longer used
     * is forgotten.
     */
    public static function save_setup(array $input, bool $imported = false): array
    {
        self::$refused = true;
        if (self::sealing_problem() !== '') {
            return [self::sealing_problem()];
        }
        $current = self::get();
        $before = Connections::access();
        $errors = [];
        $mailer = self::clean_line($input['mailer'] ?? self::SMTP);
        $from = self::clean_line($input['from'] ?? '');
        if ($mailer !== self::SMTP && $mailer !== self::WEBSERVER && !Providers::known($mailer)) {
            return [__('Choose a valid sending method.', 's-edv-mail')];
        }
        if ($from !== '' && !is_email($from)) {
            $errors[] = __('The sender address is not a valid email address.', 's-edv-mail');
        }
        $from_name = sanitize_text_field((string) ($input['from_name'] ?? ''));
        // The name of the website is not stored, so it follows when the website is renamed.
        if ($from_name === sanitize_text_field(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES))) {
            $from_name = '';
        }
        if (mb_strlen($from_name) > self::MAX_NAME) {
            /* translators: %d: number of characters. */
            $errors[] = sprintf(__('The sender name can have at most %d characters.', 's-edv-mail'), self::MAX_NAME);
        }
        $changes = [
            'mailer' => $mailer,
            'from' => $from,
            'from_name' => $from_name,
            'force_from' => !empty($input['force_from']),
            'force_from_name' => !empty($input['force_from_name']),
        ];
        if ($mailer === self::SMTP) {
            $changes += self::smtp_changes($input, $current, $imported, $errors);
        } elseif ($mailer !== self::WEBSERVER) {
            $changes += Providers::changes($mailer, $input, $mailer === $current['mailer'] ? $current : [], $errors);
        }
        if ($errors) {
            return $errors;
        }
        self::$refused = false;

        // Access data of a sending method that is no longer used does not stay behind.
        if ($mailer !== self::SMTP) {
            $changes += array_fill_keys(['password', 'oauth_client_secret', 'oauth_refresh_token'], '');
        }
        if ($mailer === self::SMTP || $mailer === self::WEBSERVER) {
            $changes += array_fill_keys(['api_key', 'api_secret'], '');
        }
        if ($current['oauth_refresh_token'] !== '' && ($changes['oauth_refresh_token'] ?? $current['oauth_refresh_token']) === '') {
            OAuthFlow::forget();
        }

        // Sending that is already on stays on while the new data is stored, so no email of another request slips past the plugin.
        $changes['enabled'] = !empty($input['enabled']) && $current['enabled'];
        self::update($changes);
        if (!empty($input['enabled'])) {
            $ready = self::ready();
            if ($ready !== $changes['enabled']) {
                self::update(['enabled' => $ready]);
            }
            if ($ready) {
                Connections::retry_changed($before);
                return $errors;
            }
            if ($mailer === self::SMTP && isset(self::OAUTH_HOSTS[$changes['auth']])) {
                $errors[] = __('The settings are saved. Sending stays off until the account is connected.', 's-edv-mail');
            } elseif ($mailer === self::SMTP) {
                $errors[] = __('The settings are saved. Sending stays off until server, sender address and sign-in data are complete.', 's-edv-mail');
            } else {
                $errors[] = __('The settings are saved. Sending stays off until the sender address and the access data of the mail service are complete.', 's-edv-mail');
            }
        }
        return $errors;
    }

    /**
     * Checks the SMTP fields of the main connection and returns the values to store. Adds the problems found to $errors,
     * and with any problem the caller stores nothing.
     */
    private static function smtp_changes(array $input, array $current, bool $imported, array &$errors): array
    {
        $host = self::fixed_host() !== '' ? self::fixed_host() : strtolower(self::clean_line($input['host'] ?? ''));
        $port = self::port($input['port'] ?? null, self::mailer() === self::SMTP && $host === $current['host'] ? (int) $current['port'] : 0);
        $encryption = self::clean_line($input['encryption'] ?? '');
        $auth = self::clean_line($input['auth'] ?? '');
        $tenant = strtolower(self::clean_line($input['oauth_tenant'] ?? ''));
        $client_id = self::clean_line($input['oauth_client_id'] ?? '');

        if ($host !== '' && !Host::valid($host)) {
            $errors[] = filter_var($host, FILTER_VALIDATE_IP) !== false
                /* translators: %s: address of the mail server. */
                ? sprintf(__('“%s” is a reserved address and cannot be a mail server.', 's-edv-mail'), $host)
                : __('The SMTP server is not a valid host name.', 's-edv-mail');
        } elseif ($host !== $current['host'] && !Host::allowed($host)) {
            $errors[] = Host::problem($host)[1];
        }
        if ($port === false) {
            $errors[] = self::port_problem();
        }
        if (!in_array($encryption, self::ENCRYPTION, true) || !in_array($auth, self::AUTH, true)) {
            $errors[] = __('Choose a valid encryption and sign-in method.', 's-edv-mail');
        }
        if ($errors) {
            return [];
        }
        if ($encryption === 'none' && $auth !== 'none' && !Host::loopback($host)) {
            $errors[] = __('Without encryption the sign-in data would travel in plain text. Choose STARTTLS or SSL/TLS, or turn off the sign-in for a local relay.', 's-edv-mail');
        } elseif (isset(self::OAUTH_HOSTS[$auth]) && !Connections::oauth_available()) {
            $errors[] = __('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail');
        } elseif (isset(self::OAUTH_HOSTS[$auth]) && !in_array($host, self::OAUTH_HOSTS[$auth], true)) {
            $errors[] = sprintf(
                /* translators: %s: list of host names. */
                __('This sign-in method only works with the server %s.', 's-edv-mail'),
                implode(' / ', self::OAUTH_HOSTS[$auth])
            );
        } elseif ($auth === 'microsoft' && $tenant !== '' && !self::valid_tenant($tenant)) {
            $errors[] = __('The tenant must be a directory ID or one of common, organizations, consumers.', 's-edv-mail');
        } elseif ($auth === 'microsoft' && $tenant === '' && $client_id !== '') {
            $errors[] = __('Enter the tenant for the Microsoft account: the directory ID of the app, organizations for work accounts or consumers for Outlook.com accounts.', 's-edv-mail');
        }
        if ($errors) {
            return [];
        }

        $changes = [
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'auth' => $auth,
            'username' => self::fixed_username() !== '' ? self::fixed_username() : self::clean_line($input['username'] ?? ''),
            'oauth_client_id' => $client_id,
            'oauth_tenant' => $tenant,
        ];
        $password = self::secret($input['password'] ?? '');
        $saved = self::stored();
        if ($auth !== 'password' || ($imported && self::fixed_host() !== '' && $host !== strtolower(self::clean_line($input['host'] ?? '')))) {
            // The password of an imported file belongs to the server the file names, not to the one from wp-config.php.
            $changes['password'] = '';
        } elseif ($password !== '') {
            $changes['password'] = Vault::lock($password);
        } elseif ($saved['password'] !== '' && $host !== '' && $host !== $saved['host']) {
            // A saved password belongs to the server it was entered for.
            if (!$imported && !self::password_bound_to($host)) {
                $errors[] = __('The SMTP server has changed. Enter the password again, so it is only sent to the server you entered it for.', 's-edv-mail');
                return [];
            }
            $changes['password'] = '';
        }
        $secret = self::secret($input['oauth_client_secret'] ?? '');
        if (!isset(self::OAUTH_HOSTS[$auth])) {
            $changes['oauth_client_id'] = '';
            $changes['oauth_client_secret'] = '';
            $changes['oauth_tenant'] = '';
            $changes['oauth_refresh_token'] = '';
        } else {
            if ($secret !== '') {
                $changes['oauth_client_secret'] = Vault::lock($secret);
            } elseif ($auth !== $current['auth']) {
                $changes['oauth_client_secret'] = '';
            }
            $new_secret = $secret !== '' && $secret !== Vault::unlock((string) $current['oauth_client_secret']);
            $account_changed = $auth !== $current['auth'] || $client_id !== $current['oauth_client_id']
                || $tenant !== $current['oauth_tenant'] || $new_secret || $host !== $current['host'];
            if ($account_changed) {
                $changes['oauth_refresh_token'] = '';
            }
        }
        return $changes;
    }

    /**
     * Validates and stores archive, queue, report and notification options. Returns the list of problems found. An invalid
     * report address, send limit or retention period keeps the saved value, an unknown time window becomes an hour. A changed
     * retention period deletes old entries at once. If that would delete emails that still wait, the period only changes when
     * retention_confirmed holds their exact number.
     */
    public static function save_options(array $input): array
    {
        $errors = [];
        $current = self::get();
        $summary = self::clean_line($input['summary_to'] ?? '');
        if ($summary !== '' && !is_email($summary)) {
            $errors[] = __('The address for the weekly report is not a valid email address.', 's-edv-mail');
            $summary = $current['summary_to'];
        }
        $rate = filter_var($input['rate'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_RATE]]);
        if ($rate === false) {
            /* translators: %d: highest number. */
            $errors[] = sprintf(__('The send limit must be a whole number between 0 and %d. The previous value was kept.', 's-edv-mail'), self::MAX_RATE);
            $rate = (int) $current['rate'];
        }
        $retention = (int) ($input['retention'] ?? 0);
        $retention = in_array($retention, self::RETENTION, true) ? $retention : self::retention();
        $lost = Queue::lost_with($retention);
        if ($lost < 0) {
            $errors[] = __('The storage time was not changed, because the number of waiting emails could not be read. Check the database.', 's-edv-mail');
            $retention = self::retention();
        } elseif ($lost > 0 && (string) ($input['retention_confirmed'] ?? '') !== (string) $lost) {
            $errors[] = Queue::lost_text($lost) . ' ' . __('The storage time was not changed. To shorten it, choose it again and confirm the number.', 's-edv-mail');
            $retention = self::retention();
        }
        $period = self::clean_line($input['rate_period'] ?? '');
        $changes = [
            'store_body' => !empty($input['store_body']),
            'store_files' => !empty($input['store_files']),
            'retention' => $retention,
            'queue' => !empty($input['queue']),
            'rate' => $rate,
            'rate_period' => isset(Queue::periods()[$period]) ? $period : 'hour',
            'allow_forward' => !empty($input['allow_forward']),
            'summary_to' => $summary,
            'tracking' => !empty($input['tracking']),
            'mainwp' => !empty($input['mainwp']),
        ];
        foreach (self::MUTED as $key) {
            $changes[$key] = !empty($input[$key]);
        }
        Queue::keep_deadline($current, $changes, static fn() => self::update($changes));
        if ($changes['retention'] !== (int) $current['retention']) {
            Lifecycle::purge();
        }
        return $errors;
    }

    /**
     * Validates and stores the network defaults. Returns the problems, and with any problem nothing is stored.
     */
    public static function save_network(array $input): array
    {
        $host = strtolower(self::clean_line($input['host'] ?? ''));
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $encryption = self::clean_line($input['encryption'] ?? '');
        $from = self::clean_line($input['from'] ?? '');
        if (($host !== '' && !Host::valid($host)) || $port === false
            || !in_array($encryption, self::ENCRYPTION, true) || ($from !== '' && !is_email($from))) {
            return [__('Check server, port, encryption and sender address.', 's-edv-mail')];
        }
        if ($encryption === 'none' && self::clean_line($input['username'] ?? '') !== '' && !Host::loopback($host)) {
            return [__('Without encryption the sign-in data would travel in plain text. Choose STARTTLS or SSL/TLS, or leave the user name empty for a local relay.', 's-edv-mail')];
        }
        update_site_option(self::NETWORK, [
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'username' => self::clean_line($input['username'] ?? ''),
            'from' => $from,
            'site_admins' => !empty($input['site_admins']),
            'delegated_before' => self::delegated() || !empty(self::network()['delegated_before']),
        ]);
        return [];
    }
}
