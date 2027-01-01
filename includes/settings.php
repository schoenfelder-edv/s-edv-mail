<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the settings are locked and read without a cache in between.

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
        'mute_comment_author',
        'mute_comment_moderator',
        'mute_new_user_admin',
        'mute_password_change',
        'mute_core_updates',
        'mute_plugin_updates',
        'mute_theme_updates',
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
     * Every setting with its initial value. Only these keys are ever stored. In way_since save_setup() notes the UTC time of
     * the last change of sending method, server or user name. It is empty while no such change is known.
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'mailer' => self::SMTP,
            'way_since' => '',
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
            'reply_to' => '',
            'bcc' => '',
            'bounce_to' => '',
            'backup' => '',
            'routes' => [],
            'store_body' => false,
            'store_files' => false,
            'keep_failed' => false,
            'hide_subject' => false,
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
        $saved = self::current(self::OPTION);
        return is_array($saved) ? $saved : [];
    }

    /**
     * Format for a date on the website. WordPress stores the English format when it is installed in English and keeps it
     * after a change of language. Then the format that is common in the current language counts.
     */
    public static function date_format(): string
    {
        $format = (string) get_option('date_format');
        /* translators: date format for PHP, see https://www.php.net/manual/datetime.format.php */
        return $format === 'F j, Y' ? __('F j, Y', 's-edv-mail') : $format;
    }

    /**
     * Format for a time of day on the website, chosen like the one for a date.
     */
    public static function time_format(): string
    {
        $format = (string) get_option('time_format');
        /* translators: time format for PHP, see https://www.php.net/manual/datetime.format.php */
        return $format === 'g:i a' ? __('g:i a', 's-edv-mail') : $format;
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
            $settings['from_name'] = trim(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
        }
        if (self::fixed_host() !== '') {
            // A password saved for another server must not go to the one from wp-config.php.
            $settings['password'] = $settings['host'] === self::fixed_host() ? $settings['password'] : '';
            $settings['host'] = self::fixed_host();
            // The setting "no encryption" of a local server must not send a password to another one in plain text.
            if (
                $settings['encryption'] === 'none' &&
                $settings['auth'] !== 'none' &&
                !Host::loopback($settings['host'])
            ) {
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
     * or the server of the network defaults. True if it applies to this host.
     */
    public static function password_bound_to(string $host): bool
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
        return self::from_config('S_EDV_MAIL_PASSWORD') !== '' &&
            !self::fixed_password() &&
            self::mailer() === self::SMTP &&
            $settings['auth'] === 'password' &&
            $settings['password'] === '';
    }

    /**
     * S_EDV_MAIL_PASSWORD in wp-config.php takes precedence over the saved password.
     */
    public static function password(): string
    {
        return self::fixed_password()
            ? self::from_config('S_EDV_MAIL_PASSWORD')
            : Vault::unlock((string) self::get()['password']);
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
     * True if it applies to this service.
     */
    public static function api_key_bound_to(string $service): bool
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
     * Constants in wp-config.php whose value cannot be used, for example because of a typing error or missing quotation marks.
     */
    public static function unusable_constants(): array
    {
        $no_text = static fn(string $name): bool => defined($name) &&
            !empty(constant($name)) &&
            !is_string(constant($name));
        return array_keys(
            array_filter([
                'S_EDV_MAIL_HOST' =>
                    $no_text('S_EDV_MAIL_HOST') ||
                    (self::from_config('S_EDV_MAIL_HOST') !== '' && self::fixed_host() === ''),
                'S_EDV_MAIL_USERNAME' => $no_text('S_EDV_MAIL_USERNAME'),
                'S_EDV_MAIL_PASSWORD' => $no_text('S_EDV_MAIL_PASSWORD'),
                'S_EDV_MAIL_API_SERVICE' =>
                    $no_text('S_EDV_MAIL_API_SERVICE') ||
                    (self::from_config('S_EDV_MAIL_API_SERVICE') !== '' && self::fixed_service() === ''),
                'S_EDV_MAIL_API_KEY' => $no_text('S_EDV_MAIL_API_KEY'),
            ]),
        );
    }

    /**
     * Name of the constant in wp-config.php that would replace data of a saved connection if it became the main connection,
     * or an empty string. Where other people save the settings, a password or key from wp-config.php always counts as different:
     * the answer must not tell whether a guess is right.
     */
    public static function overriding_constant(array $connection): string
    {
        $signs_in = ($connection['auth'] ?? '') === 'password';
        $replaces = static fn(string $constant, string $saved): bool => self::restricted() ||
            self::from_config($constant) !== $saved;
        if ($connection['mailer'] === self::SMTP) {
            return match (true) {
                self::fixed_host() !== '' && self::fixed_host() !== $connection['host'] => 'S_EDV_MAIL_HOST',
                $signs_in && self::fixed_username() !== '' && self::fixed_username() !== $connection['username']
                    => 'S_EDV_MAIL_USERNAME',
                $signs_in &&
                    self::password_bound_to($connection['host']) &&
                    $replaces('S_EDV_MAIL_PASSWORD', $connection['password'])
                    => 'S_EDV_MAIL_PASSWORD',
                default => '',
            };
        }
        return $connection['mailer'] !== self::WEBSERVER &&
            self::api_key_bound_to($connection['mailer']) &&
            $replaces('S_EDV_MAIL_API_KEY', $connection['api']['key'])
            ? 'S_EDV_MAIL_API_KEY'
            : '';
    }

    /**
     * True if the main connection uses a mail service and wp-config.php holds a key that is not used for it,
     * because the operator did not name the service.
     */
    public static function api_key_unused(): bool
    {
        return self::from_config('S_EDV_MAIL_API_KEY') !== '' &&
            !self::fixed_api_key() &&
            Providers::known(self::mailer());
    }

    /**
     * Access data of the mail service of the main connection. S_EDV_MAIL_API_KEY in wp-config.php takes precedence.
     */
    public static function api(): array
    {
        $settings = self::get();
        return [
            'provider' => self::mailer(),
            'key' => self::fixed_api_key()
                ? self::from_config('S_EDV_MAIL_API_KEY')
                : Vault::unlock((string) $settings['api_key']),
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
        if (
            $config['client_id'] === '' ||
            $config['client_secret'] === '' ||
            ($provider === 'microsoft' && !self::valid_tenant($config['tenant'])) ||
            ($connected && $config['refresh_token'] === '')
        ) {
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
     * True if the main connection would be complete with these changes. Nothing is stored for it.
     */
    private static function ready_with(array $changes): bool
    {
        $changed = array_replace(self::saved(), $changes);
        $preview = static fn(): array => $changed;
        // The preview says nothing about the database, so together() must not compare it.
        $seen = self::$seen;
        add_filter('pre_option_' . self::OPTION, $preview, PHP_INT_MAX);
        try {
            return self::ready();
        } finally {
            remove_filter('pre_option_' . self::OPTION, $preview, PHP_INT_MAX);
            self::$seen = $seen;
        }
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
            : sprintf(
                /* translators: %s: list of port numbers. */
                __('This website accepts only these ports for mail servers: %s.', 's-edv-mail'),
                implode(', ', $ports),
            );
    }

    /**
     * Passwords and keys are only saved encrypted. With an unusable S_EDV_MAIL_KEY nothing can be encrypted,
     * so nothing is saved or created instead of replacing the saved values with empty ones. Returns the message for this
     * case, otherwise an empty string.
     */
    public static function sealing_problem(): string
    {
        return Vault::key_invalid()
            ? __('S_EDV_MAIL_KEY in wp-config.php is not a valid encryption key, so passwords and keys cannot be encrypted. Nothing was changed. Correct the encryption key and try again.', 's-edv-mail')
            : '';
    }

    /**
     * True for a Microsoft tenant: one of the general names or an ID.
     */
    public static function valid_tenant(string $tenant): bool
    {
        return in_array($tenant, ['common', 'organizations', 'consumers'], true) ||
            preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di', $tenant) === 1;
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
        $named =
            '(?:one[ -]?time|log[ -]?in|sign[ -]?in|security|verification|confirmation|authentication|access|activation)[ -]?(?:code|pin|passcode|password)' .
            '|(?:einmal|anmelde|login|sicherheits|bestätigungs|verifizierungs|zugangs|aktivierungs)[ -]?(?:code|pin|passwort|kennwort)' .
            '|(?:code|código|codice) d[ei] (?:vérification|connexion|confirmation|sécurité|verificación|confirmación|acceso|seguridad|verifica|conferma|accesso|sicurezza)' .
            '|(?:verificatie|inlog|beveiligings|bevestigings|toegangs)code|otp|tan|pin|passcode';
        $code = '(?=[A-Z0-9-]*\d)[A-Z0-9][A-Z0-9-]{3,11}\b';
        return preg_replace(
            [
                // An encoded word that readable() could not decode.
                '~=\?[^?\s]+\?[bq]\?[^?]*\?=~i',
                '~([?&;](?:[a-z0-9]+[_-])*(?:key|token|code|hash|otp|password|secret|signature|plt)=)[^\s&"\'<>]{4,}~i',
                '~\b((?:password|passwort|kennwort|api[ _-]?key|client[ _-]?secret|access[ _-]?token)\s*[:=]\s*)\S+~iu',
                '~\b((?:bearer|basic)\s+)[a-z0-9+/_.=-]{16,}~i',
                // No letter may follow the name, so words such as “Tanzkurs” or “Pinguin” stay as they are.
                '~\b((?:' . $named . ')(?!\p{L})(?:\s+(?:is|ist|lautet|est|es|è))?\s*[:=#–-]?\s*)' . $code . '~iu',
                // Only digits, because “your code” also announces vouchers.
                '~\b((?:your|ihr|dein)\s+code(?:\s+(?:is|ist|lautet))?\s*[:=]?\s*)\d{4,8}\b~iu',
                '~\b\d{4,8}(?=\s+(?:is|ist)\s+(?:your|the|ihr|dein|der)\s+(?:\S+\s+){0,3}?\S*(?:code|pin|passcode|password|passwort)\b)~iu',
            ],
            ['***', '$1***', '$1***', '$1***', '$1***', '$1***', '***'],
            self::readable($text),
        ) ?? '***';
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
            $text =
                preg_replace_callback(
                    "/$word(?:\s+$word)*/i",
                    static fn(array $words): string => mb_decode_mimeheader(
                        (string) preg_replace_callback(
                            '/\?q\?[^?]*\?=/i',
                            static fn(array $quoted): string => str_replace('_', '=20', $quoted[0]),
                            $words[0],
                        ),
                    ),
                    $text,
                ) ?? $text;
        }
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        return function_exists('mb_convert_encoding')
            ? (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252')
            : self::utf8($text, PHP_INT_MAX);
    }

    /**
     * Valid UTF-8 of at most $max bytes. Unreadable bytes are replaced, a character is never cut in half.
     */
    public static function utf8(string $text, int $max): string
    {
        $valid = static fn(string $value, int $mode): string => (string) json_decode(
            (string) wp_json_encode($value, $mode),
        );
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
     * so the network defaults still reach it when they change later. False if the database did not store them or another
     * request could have changed them at the same moment.
     */
    public static function update(array $changes): bool
    {
        // A long request, such as the background task, must not write back what it read before somebody saved the settings.
        // Another request cannot store the settings between reading and writing here.
        return self::together(static function () use ($changes): bool {
            return self::store(
                self::OPTION,
                array_intersect_key(array_replace(self::saved(), $changes), self::defaults()),
            );
        }, true);
    }

    /**
     * Runs one query that reads or changes nothing the second time, and once more if the database refuses it. Returns false if it refused both, so nobody takes a
     * missing answer for an empty one.
     */
    public static function read(callable $query)
    {
        global $wpdb;
        for ($try = 0; $try < 2; $try++) {
            $wpdb->last_error = '';
            $answer = $query();
            if ($wpdb->last_error === '') {
                return $answer;
            }
            // WordPress takes an option for missing now, with a shared cache also in the next request.
            wp_cache_delete('notoptions', 'options');
        }
        return false;
    }

    /**
     * Waits until no other request changes the settings. Returns 1 if this one may, 0 if the other one takes too long or nothing
     * would keep it away, and an empty string if there is no such lock but the table locks the row of the settings.
     */
    private static function lock(): string
    {
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        $lock = self::read(static fn() => $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', self::lock_name())));
        $wpdb->suppress_errors($previous);
        return $lock === false || $lock === null ? (self::locks_rows() ? '' : '0') : (string) $lock;
    }

    /**
     * True if the table of the options locks single rows, so that SELECT FOR UPDATE keeps other requests away.
     */
    private static function locks_rows(): bool
    {
        global $wpdb;
        $table = self::read(
            static fn() => $wpdb->get_row(
                $wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->options)),
                ARRAY_A,
            ),
        );
        return strcasecmp((string) ($table['Engine'] ?? ''), 'InnoDB') === 0;
    }

    /**
     * Lets the next request change the settings. $lock is what lock() has returned.
     */
    private static function unlock(string $lock): void
    {
        global $wpdb;
        if ($lock === '1') {
            self::read(static fn() => $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name())));
        }
    }

    /**
     * Name of the lock. All websites of a database server share these names.
     */
    private static function lock_name(): string
    {
        global $wpdb;
        return 's_edv_mail_' . md5(DB_NAME . '.' . $wpdb->options);
    }

    /**
     * Changes single settings with one statement, if $valid accepts the stored ones and nobody else stores any meanwhile.
     * Unlike update() it starts no transaction, so it can run while an email is sent inside the transaction of another
     * plugin.
     */
    public static function exchange(array $changes, callable $valid): bool
    {
        // The condition of the statement is enough here. The lock keeps this change from being overwritten by update().
        $lock = self::lock();
        if ($lock === '0' && !self::locks_rows()) {
            return false;
        }
        try {
            return self::exchange_now($changes, $valid);
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * Does the work of exchange().
     */
    private static function exchange_now(array $changes, callable $valid): bool
    {
        global $wpdb;
        // FOR UPDATE makes the database show the newest settings, also inside an older transaction. The checksum is built by the
        // database, because the table can store letters in another encoding.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT option_value, SHA2(option_value, 256) AS checksum FROM %i WHERE option_name = %s FOR UPDATE',
                $wpdb->options,
                self::OPTION,
            ),
            ARRAY_A,
        );
        $settings = maybe_unserialize($row['option_value'] ?? '');
        if (!is_array($settings) || !$valid($settings)) {
            return false;
        }
        $done = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET option_value = %s WHERE option_name = %s AND SHA2(option_value, 256) = %s',
                $wpdb->options,
                serialize(array_replace($settings, $changes)),
                self::OPTION,
                $row['checksum'],
            ),
        );
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        return $done === 1;
    }

    /**
     * Stores an option, or deletes it with the value false, and reads it back, because WordPress reports an unchanged value
     * like a failure. True if the option has this value now.
     */
    public static function store(string $option, array|bool $value): bool
    {
        // Until the update of the tables is done the emails that wait get their end from the settings of now.
        if (
            $option === self::OPTION &&
            (int) get_option(Lifecycle::SCHEMA) !== Lifecycle::VERSION &&
            !Queue::complete_ends()
        ) {
            return false;
        }
        self::$written[$option] = $value;
        // Only the settings are needed on every page.
        $value === false
            ? delete_option($option)
            : update_option($option, $value, $option === self::OPTION ? null : false);
        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');
        if (get_option($option) !== $value) {
            return false;
        }
        if (self::$together) {
            self::$held[$option] = $value;
        }
        return true;
    }

    /**
     * An option in RELATED. During together() it is the value read under the lock, or the one stored since, because a refused
     * query in the middle of a change would look like an option that is gone. Outside of it such a query is repeated, and
     * together() compares what somebody has entered with the database before it stores a change that may build on it.
     */
    public static function current(string $option): mixed
    {
        global $wpdb;
        $value = self::$held[$option] ?? get_option($option);
        $error = $wpdb->last_error;
        if ($value === false && $error !== '') {
            // WordPress takes the option for missing now, with a shared cache also in the next request.
            wp_cache_delete('notoptions', 'options');
            $value = self::read(static fn(): array => [get_option($option)])[0] ?? false;
            // The error can belong to an earlier query whose caller still looks for it.
            $wpdb->last_error = $error;
        }
        $blog = get_current_blog_id();
        // What an import only tries out says nothing about the database.
        if (
            self::$held === [] &&
            !Transfer::rehearsing() &&
            !in_array($value, self::$seen[$blog][$option] ?? [], true)
        ) {
            self::$seen[$blog][$option][] = $value;
        }
        return $value === false ? [] : $value;
    }

    /**
     * Makes changes that belong together: if $change returns false or breaks off, all of them are taken back. A table without
     * transactions gets its earlier options back one by one, which can fail and is then named by not_stored(). Inside another
     * call it belongs to that one. Changes of other tables than the settings go last in $change, because only a transaction can
     * take them back. Only one request at a time gets this far: without a lock of the database or of the table nothing is
     * stored. The same holds if something is not as current() has given it since the last call, because another request has
     * changed it or the database gave no answer, unless $current says that $change reads everything itself.
     */
    public static function together(callable $change, bool $current = false): bool
    {
        // An import first tries its changes in memory.
        if (self::$together || Transfer::rehearsing()) {
            return $change();
        }
        self::$partial = false;
        self::$outdated = false;
        self::$written = [];
        $seen = self::$seen[get_current_blog_id()] ?? [];
        unset(self::$seen[get_current_blog_id()]);
        $before = [];
        $done = false;
        // Tables without transactions have no row locks either.
        $lock = self::lock();
        if ($lock === '0') {
            self::$outdated = true;
            return false;
        }
        try {
            $done = self::transaction(static function () use ($change, $current, $seen, &$before): bool {
                global $wpdb;
                $locked = $wpdb->query(
                    $wpdb->prepare(
                        'SELECT option_id FROM %i WHERE option_name = %s FOR UPDATE',
                        $wpdb->options,
                        self::OPTION,
                    ),
                );
                $stored = self::related();
                $before = $stored ?? [];
                // Without an answer $change would take what is stored for empty and overwrite it.
                self::$outdated = $stored === null || (!$current && self::changed($seen, $stored));
                if ($locked === false || self::$outdated) {
                    return false;
                }
                self::$together = true;
                self::$held = $before;
                return $change() && self::still_written();
            });
        } finally {
            self::$together = false;
            self::$held = [];
            if (!$done) {
                self::$partial = !self::take_back($before);
            }
            self::refresh();
            self::unlock($lock);
        }
        return $done;
    }

    /**
     * Runs $change as a whole: if it returns false or breaks off, the database takes everything back, unless a table knows no
     * transactions. True only if all of it is stored. If the answer to COMMIT gets lost the result is false, although the change
     * may be stored. WordPress opens a new connection when the old one breaks and repeats just the last query, so what came
     * before is lost then without an error. Its handle tells that without another query, which could fail as well.
     */
    public static function transaction(callable $change): bool
    {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        self::$handle = $wpdb->dbh;
        $done = false;
        try {
            $done = $change() && $wpdb->query('COMMIT') !== false;
        } finally {
            if (!$done) {
                $wpdb->query('ROLLBACK');
            }
        }
        return $done && self::unbroken();
    }

    /**
     * True if the connection to the database is still the one on which the last transaction began. On another one a change could
     * not be taken back.
     */
    public static function unbroken(): bool
    {
        global $wpdb;
        return $wpdb->dbh === self::$handle;
    }

    /**
     * The options in RELATED, as the database holds them now. They do not come from the cache, because another request can put
     * former values there at any moment. Filters of the website change them as in get_option(). Null if the database gives no
     * answer.
     */
    private static function related(): ?array
    {
        global $wpdb;
        foreach ([...self::RELATED, 'alloptions', 'notoptions'] as $name) {
            wp_cache_delete($name, 'options');
        }
        $rows = self::read(
            static fn() => $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT option_name, option_value FROM %i WHERE option_name IN (%s, %s, %s, %s)',
                    $wpdb->options,
                    self::OPTION,
                    Connections::OPTION,
                    Alerts::OPTION,
                    Alerts::STATE,
                ),
            ),
        );
        if (!is_array($rows)) {
            return null;
        }
        $values = [];
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the filters of WordPress for these options.
        foreach ($rows as $row) {
            $values[$row->option_name] = apply_filters(
                "option_$row->option_name",
                maybe_unserialize($row->option_value),
                $row->option_name,
            );
        }
        foreach (array_diff(self::RELATED, array_keys($values)) as $name) {
            // As in WordPress false stands for an option that does not exist, unless the website has a default for it.
            $values[$name] = apply_filters("default_option_$name", false, $name, false);
        }
        foreach ($values as $name => $value) {
            $fixed = apply_filters("pre_option_$name", false, $name, false);
            $fixed = apply_filters('pre_option', $fixed, $name, false);
            self::$fixed[$name] = $fixed !== false;
            $values[$name] = $fixed === false ? $value : $fixed;
        }
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
        return $values;
    }

    /**
     * Lets WordPress put the current values into the cache again. Another request has read the former ones until now and may put
     * them into a shared cache first, so they are compared with the database.
     */
    private static function refresh(): void
    {
        for ($try = 0; $try < 5; $try++) {
            $stored = self::related();
            // WordPress returns what it has read, even if the cache kept a former value. The second time shows that.
            array_map('get_option', self::RELATED);
            if ($stored !== null && $stored === array_combine(self::RELATED, array_map('get_option', self::RELATED))) {
                return;
            }
        }
    }

    /**
     * True if an option that somebody has entered differs from any value that current() has given. One from the code of the
     * website is none that another request could change, and an encrypted one differs each time.
     */
    private static function changed(array $seen, array $stored): bool
    {
        foreach ([self::OPTION, Connections::OPTION, Alerts::OPTION] as $name) {
            foreach (self::$fixed[$name] ? [] : $seen[$name] ?? [] as $value) {
                if ($value !== $stored[$name]) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * True if every option still has the value that store() has written. After a lost connection an earlier change can be gone
     * while a later one is there.
     */
    private static function still_written(): bool
    {
        $now = self::related();
        if ($now === null) {
            return false;
        }
        foreach (self::$written as $name => $value) {
            if ($now[$name] !== $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Restores what a rollback has left behind, because the table knows no transactions or another plugin ended this one early.
     * What another request has stored since stays. Returns whether nothing of the change is left.
     */
    private static function take_back(array $before): bool
    {
        if (self::$written === []) {
            return true;
        }
        $done = true;
        $now = self::related();
        if ($now === null) {
            return false;
        }
        foreach (self::$written as $name => $value) {
            if ($now[$name] === $value && $value !== $before[$name]) {
                $done = self::store($name, $before[$name]) && $done;
            }
        }
        return $done;
    }

    /**
     * Text for a form whose data the database did not take.
     */
    public static function not_stored(): string
    {
        if (self::$outdated) {
            return __('Nothing was changed, because the settings have changed in the meantime or could not be read. Check them and save again.', 's-edv-mail');
        }
        return self::$partial
            ? __('The database stored only a part of the change. Check the settings and save them again.', 's-edv-mail')
            : __('Nothing was changed, because the database did not store the settings. Try again.', 's-edv-mail');
    }

    /**
     * True if the last save_setup() or Connections::promote() of this request stored nothing because of a problem in the
     * entered data or because the database refused it.
     */
    public static bool $refused = false;

    /**
     * The options that are changed together.
     */
    private const RELATED = [self::OPTION, Connections::OPTION, Alerts::OPTION, Alerts::STATE];

    private static bool $together = false;

    /**
     * The options in RELATED as they are during together(), otherwise empty.
     */
    private static array $held = [];

    /**
     * What current() has given since the last together(), by website and option.
     */
    private static array $seen = [];

    /**
     * The connection to the database on which the last transaction began.
     */
    private static mixed $handle = null;

    /**
     * The options in RELATED whose value came from the code of the website when they were read last.
     */
    private static array $fixed = [];

    /**
     * True if the last together() stored nothing, because the settings had changed meanwhile or could not be read.
     */
    private static bool $outdated = false;

    /**
     * What store() has written last, by the name of the option.
     */
    private static array $written = [];

    /**
     * True if the last together() failed and could not take everything back.
     */
    public static bool $partial = false;

    /**
     * Validates and stores the main connection. Returns the list of problems found. With a problem in the entered data
     * nothing is stored and $refused is set. The same holds for incomplete data while sending is on, because it would stop.
     * Only an account at Google or Microsoft has to be saved before it can be connected. If sending is off and the setup is still
     * incomplete, the data is stored and sending stays off.
     * Data from a settings file or another plugin may name another server or mailbox without bringing its password. The saved
     * one is dropped then. The time of a change of sending method, server or user name is stored in way_since.
     * Changed sign-in details lets postponed emails go out with the next run, and the access of an account that is no longer used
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
        if ($mailer !== self::SMTP && $mailer !== self::WEBSERVER && !Providers::known($mailer)) {
            return [__('Choose a valid sending method.', 's-edv-mail')];
        }
        $changes = ['mailer' => $mailer] + self::sender_changes($input, $current, $errors);
        if ($mailer === self::SMTP) {
            $changes += self::smtp_changes($input, $current, $imported, $errors);
        } elseif ($mailer !== self::WEBSERVER) {
            $same = $mailer === $current['mailer'] && (!$imported || Providers::same_domain($input, $current));
            $changes += Providers::changes($mailer, $input, $same ? $current : [], $errors);
        }
        if ($errors) {
            return $errors;
        }

        // Access data of a sending method that is no longer used does not stay behind.
        if ($mailer !== self::SMTP) {
            $changes += array_fill_keys(['password', 'oauth_client_secret', 'oauth_refresh_token'], '');
        }
        if ($mailer === self::SMTP || $mailer === self::WEBSERVER) {
            $changes += array_fill_keys(['api_key', 'api_secret'], '');
        }
        $oauth = $mailer === self::SMTP && isset(self::OAUTH_HOSTS[$changes['auth']]);
        if (
            !empty($input['enabled']) &&
            self::enabled() &&
            !$imported &&
            !$oauth &&
            self::ready() &&
            !self::ready_with($changes)
        ) {
            return [
                Providers::known($mailer)
                    ? __('Nothing was changed, and sending goes on as before. Enter the sender address and the sign-in details of the mail service, then save again.', 's-edv-mail')
                    : __('Nothing was changed, and sending goes on as before. Enter server, sender address and sign-in details, then save again.', 's-edv-mail'),
            ];
        }
        self::$refused = false;
        if (
            $current['oauth_refresh_token'] !== '' &&
            ($changes['oauth_refresh_token'] ?? $current['oauth_refresh_token']) === ''
        ) {
            OAuthFlow::forget();
        }

        $way = array_intersect_key($changes, ['mailer' => '', 'host' => '', 'username' => '']);
        if (array_diff_assoc($way, $current) !== []) {
            $changes['way_since'] = gmdate('Y-m-d H:i:s');
        }

        // Sending that is already on stays on while the new data is stored, so no email of another request slips past the plugin.
        $changes['enabled'] = !empty($input['enabled']) && $current['enabled'];
        $wanted = !empty($input['enabled']);
        $ready = false;
        $stored = self::together(static function () use ($changes, $wanted, $before, &$ready): bool {
            if (!self::update($changes)) {
                return false;
            }
            $ready = $wanted && self::ready();
            return ($ready === $changes['enabled'] || self::update(['enabled' => $ready])) &&
                (!$ready || Connections::retry_changed($before));
        });
        if (!$stored) {
            self::$refused = true;
            return [self::not_stored()];
        }
        if ($wanted && !$ready) {
            if ($oauth) {
                $errors[] = __('The settings are saved. Sending stays off until the account is connected.', 's-edv-mail');
            } elseif ($mailer === self::SMTP) {
                $errors[] = __('The settings are saved. Sending stays off until server, sender address and sign-in details are complete.', 's-edv-mail');
            } else {
                $errors[] = __('The settings are saved. Sending stays off until the sender address and the sign-in details of the mail service are complete.', 's-edv-mail');
            }
        }
        return $errors;
    }

    /**
     * Checks the sender, the reply address, the copy and the address for bounces and returns the values to store. Adds the
     * problems found to $errors, and with any problem the caller stores nothing.
     */
    private static function sender_changes(array $input, array $current, array &$errors): array
    {
        $from = self::clean_line($input['from'] ?? '');
        if ($from !== '' && !is_email($from)) {
            $errors[] = __('The sender address is not a valid email address.', 's-edv-mail');
        }
        $further = [];
        foreach (
            [
                'reply_to' => __('Reply address', 's-edv-mail'),
                'bcc' => __('Copy of every email', 's-edv-mail'),
                'bounce_to' => __('Address for undeliverable emails', 's-edv-mail'),
            ] as $name => $label
        ) {
            // The guide does not show these fields, so a missing one keeps its value.
            $further[$name] = isset($input[$name]) ? self::clean_line($input[$name]) : (string) $current[$name];
            if ($further[$name] !== '' && !is_email($further[$name])) {
                $errors[] = sprintf(
                    /* translators: %s: name of a field. */
                    __('%s: enter one valid email address or leave the field empty.', 's-edv-mail'),
                    $label,
                );
            }
        }
        $from_name = sanitize_text_field(self::clean_line($input['from_name'] ?? ''));
        // The name of the website is not stored, so it follows when the website is renamed.
        if ($from_name === sanitize_text_field(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES))) {
            $from_name = '';
        }
        if (mb_strlen($from_name) > self::MAX_NAME) {
            /* translators: %d: number of characters. */
            $errors[] = sprintf(__('The sender name can have at most %d characters.', 's-edv-mail'), self::MAX_NAME);
        }
        return [
            'from' => $from,
            'from_name' => $from_name,
            'force_from' => !empty($input['force_from']),
            'force_from_name' => !empty($input['force_from_name']),
        ] + $further;
    }

    /**
     * Checks the SMTP fields of the main connection and returns the values to store. Adds the problems found to $errors,
     * and with any problem the caller stores nothing.
     */
    private static function smtp_changes(array $input, array $current, bool $imported, array &$errors): array
    {
        $host = self::fixed_host() !== '' ? self::fixed_host() : Host::ascii(self::clean_line($input['host'] ?? ''));
        $port = self::port(
            $input['port'] ?? null,
            self::mailer() === self::SMTP && $host === $current['host'] ? (int) $current['port'] : 0,
        );
        $encryption = self::clean_line($input['encryption'] ?? '');
        $auth = self::clean_line($input['auth'] ?? '');
        $tenant = strtolower(self::clean_line($input['oauth_tenant'] ?? ''));
        $client_id = self::clean_line($input['oauth_client_id'] ?? '');

        if ($host !== '' && !Host::valid($host)) {
            $errors[] =
                filter_var($host, FILTER_VALIDATE_IP) !== false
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
            $errors[] = __('Without encryption the sign-in details would travel in plain text. Choose STARTTLS or SSL/TLS, or turn off the sign-in for a local relay.', 's-edv-mail');
        } elseif (isset(self::OAUTH_HOSTS[$auth]) && !Connections::oauth_available()) {
            $errors[] = __('Signing in with a Google or Microsoft account needs WordPress 6.9 or newer.', 's-edv-mail');
        } elseif (isset(self::OAUTH_HOSTS[$auth]) && !in_array($host, self::OAUTH_HOSTS[$auth], true)) {
            $errors[] = sprintf(
                /* translators: %s: list of host names. */
                __('This sign-in method only works with the server %s.', 's-edv-mail'),
                implode(' / ', self::OAUTH_HOSTS[$auth]),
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
            'username' =>
                self::fixed_username() !== '' ? self::fixed_username() : self::clean_line($input['username'] ?? ''),
            'oauth_client_id' => $client_id,
            'oauth_tenant' => $tenant,
        ];
        $password = self::secret($input['password'] ?? '');
        $saved = self::stored();
        if (
            $auth !== 'password' ||
            ($imported && self::fixed_host() !== '' && $host !== strtolower(self::clean_line($input['host'] ?? '')))
        ) {
            // The password of an imported file belongs to the server the file names, not to the one from wp-config.php.
            $changes['password'] = '';
        } elseif ($password !== '') {
            $changes['password'] = Vault::lock($password);
        } elseif ($imported && strcasecmp($changes['username'], (string) $current['username']) !== 0) {
            // A saved password belongs to the mailbox it was entered for.
            $changes['password'] = '';
        } elseif ($saved['password'] !== '' && $host !== '' && $host !== $saved['host']) {
            // A saved password belongs to the server it was entered for.
            if (!$imported && !self::password_bound_to($host)) {
                $errors[] = __('The SMTP server has changed. Enter the password again, so it is only sent to the server you entered it for.', 's-edv-mail');
                return [];
            }
            $changes['password'] = '';
        }
        return array_replace(
            $changes,
            self::oauth_changes($changes, self::secret($input['oauth_client_secret'] ?? ''), $current, $imported),
        );
    }

    /**
     * What a save changes in the stored data of a Google or Microsoft account. $changes are the checked SMTP values to store and
     * $secret the entered client secret, empty to keep the saved one. Another account, app or server ends the connection. Any
     * other sign-in method clears all four values. An imported file without a secret keeps the saved one only for the same app.
     */
    private static function oauth_changes(
        array $changes,
        #[\SensitiveParameter] string $secret,
        array $current,
        bool $imported,
    ): array {
        if (!isset(self::OAUTH_HOSTS[$changes['auth']])) {
            return array_fill_keys(
                ['oauth_client_id', 'oauth_client_secret', 'oauth_tenant', 'oauth_refresh_token'],
                '',
            );
        }
        $account = [];
        if ($secret !== '') {
            $account['oauth_client_secret'] = Vault::lock($secret);
        } elseif (
            $changes['auth'] !== $current['auth'] ||
            ($imported && $changes['oauth_client_id'] !== $current['oauth_client_id'])
        ) {
            $account['oauth_client_secret'] = '';
        }
        $new_secret = $secret !== '' && $secret !== Vault::unlock((string) $current['oauth_client_secret']);
        if (
            $new_secret ||
            $changes['auth'] !== $current['auth'] ||
            $changes['host'] !== $current['host'] ||
            $changes['oauth_client_id'] !== $current['oauth_client_id'] ||
            $changes['oauth_tenant'] !== $current['oauth_tenant'] ||
            strcasecmp($changes['username'], (string) $current['username']) !== 0
        ) {
            $account['oauth_refresh_token'] = '';
        }
        return $account;
    }

    /**
     * The entered passwords and keys among $names, encrypted. What was left empty is not among them.
     */
    public static function resealed(#[\SensitiveParameter] array $input, array $names): array
    {
        $sealed = [];
        foreach ($names as $name) {
            $secret = self::secret($input[$name] ?? '');
            $sealed[$name] = Vault::lock($name === 'password' ? $secret : trim($secret));
        }
        return array_filter($sealed);
    }

    /**
     * Stores passwords and keys of the main connection that were entered again after a change of the encryption key. Everything
     * else stays as it is, also whether sending is on. An account has to be connected again. Returns the list of problems.
     */
    public static function renew(#[\SensitiveParameter] array $input): array
    {
        if (self::sealing_problem() !== '') {
            return [self::sealing_problem()];
        }
        $names = Vault::unreadable_secrets()['main'];
        $changes = self::resealed($input, array_diff($names, ['oauth_refresh_token']));
        if (isset($changes['password']) && self::fixed_host() !== '') {
            // The form names the server from wp-config.php, so the password belongs to it and not to the one saved before.
            $changes['host'] = self::fixed_host();
            // A local server may have been saved without encryption, which must not remain for this one.
            $changes['encryption'] = self::get()['encryption'];
        }
        $before = Connections::access();
        return $changes === [] ||
            self::together(static fn(): bool => self::update($changes) && Connections::retry_changed($before))
            ? []
            : [self::not_stored()];
    }

    /**
     * Validates and stores only the address for the weekly report, empty to turn the report off. If the address was blocked
     * before, it is released. Returns the list of problems found, and with an invalid address the saved one stays.
     */
    public static function save_summary(string $address): array
    {
        $address = self::clean_line($address);
        if (!self::summary_valid($address)) {
            return [self::summary_invalid()];
        }
        if (!self::update(['summary_to' => $address])) {
            return [
                __('The address for the weekly report was not saved, because the database did not store it. Try again.', 's-edv-mail'),
            ];
        }
        return self::release_summary();
    }

    /**
     * True if this can be the address for the weekly report. Without one there is no report.
     */
    private static function summary_valid(string $address): bool
    {
        return $address === '' || is_email($address);
    }

    /**
     * Text about an address that cannot get the weekly report.
     */
    private static function summary_invalid(): string
    {
        return __('The address for the weekly report is not a valid email address.', 's-edv-mail');
    }

    /**
     * Releases the saved address for the weekly report if it was blocked. Returns the list of problems.
     */
    public static function release_summary(): array
    {
        return Transfer::rehearsing() || Blocked::erase((string) self::get()['summary_to']) !== false
            ? []
            : [
                __('The address for the weekly report is saved but still blocked, because the database did not delete the block. Save the address once more.', 's-edv-mail'),
            ];
    }

    /**
     * Turns on or off that the content of failed emails is kept while the archive is off. False if the
     * database refused it.
     */
    public static function keep_failed(bool $on): bool
    {
        return self::update(['keep_failed' => $on]);
    }

    /**
     * Validates and stores archive, queue, report and notification options. Returns the list of problems found. An invalid
     * report address, send limit or storage time keeps the saved value, an unknown time window becomes an hour. The time
     * window belongs to the limit, so both stay with an invalid number. A changed storage time deletes old entries at once. If
     * that would delete emails that still wait, the period only changes when retention_confirmed holds their exact number.
     * Without summary_to or keep_failed the saved value stays, because other forms store them too. A form with the box for
     * keep_failed sends an empty value along, so it can be turned off there.
     */
    public static function save_options(array $input): array
    {
        $current = self::get();
        $errors = [];
        $rate = filter_var($input['rate'] ?? 0, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => self::MAX_RATE],
        ]);
        $period = self::clean_line($input['rate_period'] ?? '');
        if ($rate === false) {
            $errors[] = sprintf(
                /* translators: %d: highest number. */
                __('The send limit must be a whole number between 0 and %d. The previous value was kept.', 's-edv-mail'),
                self::MAX_RATE,
            );
            $rate = (int) $current['rate'];
            $period = (string) $current['rate_period'];
        }
        $retention = (int) ($input['retention'] ?? 0);
        $retention = in_array($retention, self::RETENTION, true) ? $retention : self::retention();
        $lost = Queue::lost_with($retention);
        if ($lost < 0) {
            $errors[] = __('The storage time was not changed, because the number of waiting emails could not be read. Check the database.', 's-edv-mail');
            $retention = self::retention();
        } elseif ($lost > 0 && self::clean_line($input['retention_confirmed'] ?? '') !== (string) $lost) {
            $errors[] =
                Queue::lost_text($lost) .
                ' ' .
                __('The storage time was not changed. To shorten it, choose it again and confirm the number.', 's-edv-mail');
            $retention = self::retention();
        }
        $changes = [
            'store_body' => !empty($input['store_body']),
            'store_files' => !empty($input['store_files']),
            'keep_failed' => (bool) ($input['keep_failed'] ?? $current['keep_failed']),
            'hide_subject' => !empty($input['hide_subject']),
            'retention' => $retention,
            'queue' => !empty($input['queue']),
            'rate' => $rate,
            'rate_period' => isset(Queue::periods()[$period]) ? $period : 'hour',
            'allow_forward' => !empty($input['allow_forward']),
            'tracking' => !empty($input['tracking']),
            'mainwp' => !empty($input['mainwp']),
        ];
        foreach (self::MUTED as $key) {
            $changes[$key] = !empty($input[$key]);
        }
        if (isset($input['summary_to'])) {
            $address = self::clean_line($input['summary_to']);
            if (self::summary_valid($address)) {
                $changes['summary_to'] = $address;
            } else {
                array_unshift($errors, self::summary_invalid());
            }
        }
        if (!self::update($changes)) {
            return [...$errors, self::not_stored()];
        }
        if (isset($changes['summary_to'])) {
            $errors = [...$errors, ...self::release_summary()];
        }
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
        $host = Host::ascii(self::clean_line($input['host'] ?? ''));
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $encryption = self::clean_line($input['encryption'] ?? '');
        $from = self::clean_line($input['from'] ?? '');
        if (
            ($host !== '' && !Host::valid($host)) ||
            $port === false ||
            !in_array($encryption, self::ENCRYPTION, true) ||
            ($from !== '' && !is_email($from))
        ) {
            return [__('Check server, port, encryption and sender address.', 's-edv-mail')];
        }
        if ($encryption === 'none' && self::clean_line($input['username'] ?? '') !== '' && !Host::loopback($host)) {
            return [
                __('Without encryption the sign-in details would travel in plain text. Choose STARTTLS or SSL/TLS, or leave the user name empty for a local relay.', 's-edv-mail'),
            ];
        }
        $changes = [
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'username' => self::clean_line($input['username'] ?? ''),
            'from' => $from,
            'site_admins' => !empty($input['site_admins']),
            'delegated_before' => self::delegated() || !empty(self::network()['delegated_before']),
        ];
        update_site_option(self::NETWORK, $changes);
        // Read back, because WordPress reports an unchanged value like a failure.
        wp_cache_delete(get_current_network_id() . ':' . self::NETWORK, 'site-options');
        return get_site_option(self::NETWORK) == $changes
            ? []
            : [
                __('The network defaults were not saved, because the database did not store them. Try again.', 's-edv-mail'),
            ];
    }
}
