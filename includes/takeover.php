<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Takes over the SMTP connection of another mail plugin, so nobody has to look up server and password again.
 * The stored data of the other plugin is only read. A password from there never reaches the browser or a log.
 */
final class Takeover
{
    /**
     * The supported plugins.
     */
    private const PLUGINS = [
        'wp-mail-smtp' => 'WP Mail SMTP',
        'fluent-smtp' => 'FluentSMTP',
        'post-smtp' => 'Post SMTP',
        'easy-wp-smtp' => 'Easy WP SMTP',
        'suremails' => 'SureMail',
    ];

    /**
     * The connections that can be taken over, by plugin and without their passwords.
     * The value password says ready, missing or none.
     */
    public static function found(): array
    {
        $found = [];
        foreach (array_keys(self::PLUGINS) as $plugin) {
            $data = self::read($plugin);
            if ($data !== null) {
                $data['password'] =
                    $data['auth'] === 'none' ? 'none' : ($data['password'] !== '' ? 'ready' : 'missing');
                $found[$plugin] = $data;
            }
        }
        return $found;
    }

    /**
     * Stores the connection of the plugin as main connection and turns sending on. A password saved here for another server or
     * mailbox is dropped. Returns the problems found.
     */
    public static function take(string $plugin): array
    {
        $data = isset(self::PLUGINS[$plugin]) ? self::read($plugin) : null;
        if ($data === null) {
            return [__('The data of the other mail plugin can no longer be read.', 's-edv-mail')];
        }
        // User name and password from wp-config.php were not meant for the server of the other plugin.
        $constant =
            Settings::fixed_host() === '' ? Settings::overriding_constant(['mailer' => Settings::SMTP] + $data) : '';
        if ($constant !== '') {
            return [
                sprintf(
                    /* translators: %s: name of a constant in wp-config.php. */
                    __('%s in wp-config.php would replace data of this connection. Nothing was changed. Remove the constant first, then take over the connection.', 's-edv-mail'),
                    $constant,
                ),
            ];
        }
        // Without a password from there, one that is saved here for another server or mailbox must not stay either.
        return Settings::save_setup(['mailer' => Settings::SMTP, 'enabled' => '1'] + $data, true);
    }

    /**
     * Reads the connection of one plugin in the form save_setup() takes, or null if it has no SMTP connection
     * that can be used here. A sender that is no valid address is left empty.
     */
    private static function read(string $plugin): ?array
    {
        $data = match ($plugin) {
            'wp-mail-smtp' => self::wp_mail_smtp('wp_mail_smtp', 'WPMS_CRYPTO_KEY'),
            'easy-wp-smtp' => self::wp_mail_smtp('easy_wp_smtp', 'EASY_WP_SMTP_CRYPTO_KEY'),
            'fluent-smtp' => self::fluent_smtp(),
            'post-smtp' => self::post_smtp(),
            'suremails' => self::suremail(),
        };
        if ($data === null) {
            return null;
        }
        $host = strtolower(Settings::clean_line($data['host']));
        // With a server fixed in wp-config.php the password would go to another server than the one it belongs to.
        if (!Host::valid($host) || (Settings::fixed_host() !== '' && Settings::fixed_host() !== $host)) {
            return null;
        }
        $encryption = in_array($data['encryption'], ['ssl', 'tls'], true) ? $data['encryption'] : 'none';
        // The other plugins turn on STARTTLS by themselves when the server offers it, here it is a setting. With a sign-in it is
        // required here, so a connection without it could not be taken over at all.
        if ($encryption === 'none' && ($data['auto_tls'] || $data['auth']) && !Host::loopback($host)) {
            $encryption = 'tls';
        }
        // sanitize_email() would drop the umlauts, and the address would then belong to somebody else.
        $from = (string) Blocked::ascii(Settings::clean_line($data['from']));
        return [
            'label' => self::PLUGINS[$plugin],
            'host' => $host,
            'port' => (int) $data['port'],
            'encryption' => $encryption,
            'auth' => $data['auth'] ? 'password' : 'none',
            'username' => Settings::clean_line($data['username']),
            'password' => $data['auth'] ? Settings::secret($data['password']) : '',
            'from' => is_email($from) ? $from : '',
            'from_name' => sanitize_text_field($data['from_name']),
            'force_from' => $data['force_from'] ? '1' : '',
            'force_from_name' => $data['force_from_name'] ? '1' : '',
        ];
    }

    /**
     * Text of a stored value. Anything that is no plain value counts as empty.
     */
    private static function string(array $values, string $key): string
    {
        return is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
    }

    /**
     * WP Mail SMTP and Easy WP SMTP share their code and store their data in the same form.
     */
    private static function wp_mail_smtp(string $option, string $constant): ?array
    {
        $stored = get_option($option);
        $stored = is_array($stored) ? $stored : [];
        $mail = is_array($stored['mail'] ?? null) ? $stored['mail'] : [];
        $smtp = is_array($stored['smtp'] ?? null) ? $stored['smtp'] : [];
        if (($mail['mailer'] ?? '') !== 'smtp') {
            return null;
        }
        $key = defined($constant)
            ? (string) constant($constant)
            : (string) base64_decode(self::string([get_option($option . '_mail_key')], '0'), true);
        return [
            'host' => self::string($smtp, 'host'),
            'port' => self::string($smtp, 'port'),
            'encryption' => self::string($smtp, 'encryption'),
            'auto_tls' => !empty($smtp['autotls']),
            'auth' => !empty($smtp['auth']),
            'username' => self::string($smtp, 'user'),
            'password' => self::open_box(self::string($smtp, 'pass'), $key),
            'from' => self::string($mail, 'from_email'),
            'from_name' => self::string($mail, 'from_name'),
            'force_from' => !empty($mail['from_email_force']),
            'force_from_name' => !empty($mail['from_name_force']),
        ];
    }

    /**
     * Opens a password that was sealed with libsodium. Returns an empty string if that fails.
     */
    private static function open_box(string $sealed, #[\SensitiveParameter] string $key): string
    {
        $bytes = (string) base64_decode($sealed, true);
        if (
            strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ||
            strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        ) {
            return '';
        }
        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return (string) sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
    }

    /**
     * The default connection of FluentSMTP.
     */
    private static function fluent_smtp(): ?array
    {
        $stored = get_option('fluentmail-settings');
        $stored = is_array($stored) ? $stored : [];
        $connections = is_array($stored['connections'] ?? null) ? $stored['connections'] : [];
        $default = is_array($stored['misc'] ?? null) ? self::string($stored['misc'], 'default_connection') : '';
        $connection = $connections[$default] ?? reset($connections);
        $values =
            is_array($connection) && is_array($connection['provider_settings'] ?? null)
                ? $connection['provider_settings']
                : [];
        if (($values['provider'] ?? '') !== 'smtp') {
            return null;
        }
        $encrypted = ($values['key_store'] ?? 'db') === 'db' ? self::string($values, 'password') : '';
        return [
            'host' => self::string($values, 'host'),
            'port' => self::string($values, 'port'),
            'encryption' => self::string($values, 'encryption'),
            'auto_tls' => ($values['auto_tls'] ?? '') === 'yes',
            'auth' => ($values['auth'] ?? '') === 'yes',
            'username' => self::string($values, 'username'),
            'password' => self::open_fluent($encrypted),
            'from' => self::string($values, 'sender_email'),
            'from_name' => html_entity_decode(self::string($values, 'sender_name'), ENT_QUOTES, 'UTF-8'),
            'force_from' => ($values['force_from_email'] ?? '') !== 'no',
            'force_from_name' => ($values['force_from_name'] ?? '') === 'yes',
        ];
    }

    /**
     * Opens a password of FluentSMTP. Its readable form ends with a known text, which proves that the key fits.
     */
    private static function open_fluent(string $sealed): string
    {
        $bytes = (string) base64_decode($sealed, true);
        if (strlen($bytes) <= 16 || !function_exists('openssl_decrypt')) {
            return '';
        }
        $constant = static fn(string $own, string $core, string $default): string => (string) match (true) {
            defined($own) => constant($own),
            defined($core) && constant($core) !== '' => constant($core),
            default => $default,
        };
        $key = $constant('FLUENTMAIL_ENCRYPT_KEY', 'LOGGED_IN_KEY', 'this-is-a-fallback-key-but-not-secure');
        $salt = $constant('FLUENTMAIL_ENCRYPT_SALT', 'LOGGED_IN_SALT', 'this-is-a-fallback-salt-but-not-secure');
        $text = openssl_decrypt(substr($bytes, 16), 'aes-256-ctr', $key, 0, substr($bytes, 0, 16));
        return is_string($text) && $salt !== '' && str_ends_with($text, $salt) ? substr($text, 0, -strlen($salt)) : '';
    }

    /**
     * The default connection of SureMail. Its password is only encoded, without the filling characters at the end.
     */
    private static function suremail(): ?array
    {
        $stored = get_option('suremails_connections');
        $stored = is_array($stored) ? $stored : [];
        $connections = is_array($stored['connections'] ?? null) ? $stored['connections'] : [];
        $default = is_array($stored['default_connection'] ?? null)
            ? self::string($stored['default_connection'], 'id')
            : '';
        $values = $connections[$default] ?? reset($connections);
        if (!is_array($values) || strtoupper(self::string($values, 'type')) !== 'SMTP') {
            return null;
        }
        return [
            'host' => self::string($values, 'host'),
            'port' => self::string($values, 'port'),
            'encryption' => strtolower(self::string($values, 'encryption')),
            'auto_tls' => !empty($values['auto_tls']),
            'auth' => self::string($values, 'username') !== '',
            'username' => self::string($values, 'username'),
            'password' => (string) base64_decode(self::string($values, 'password')),
            'from' => self::string($values, 'from_email'),
            'from_name' => self::string($values, 'from_name'),
            'force_from' => !empty($values['force_from_email']),
            'force_from_name' => !empty($values['force_from_name']),
        ];
    }

    /**
     * The connection of Post SMTP.
     */
    private static function post_smtp(): ?array
    {
        $stored = get_option('postman_options');
        if (
            !is_array($stored) ||
            ($stored['transport_type'] ?? '') !== 'smtp' ||
            ($stored['auth_type'] ?? '') === 'oauth2'
        ) {
            return null;
        }
        $password = self::string($stored, 'basic_auth_password');
        $decoded = base64_decode($password, true);
        // Old versions stored the password as typed. That can look like Base64, but does not decode to readable text.
        $encoded =
            is_string($decoded) &&
            $decoded !== '' &&
            base64_encode($decoded) === $password &&
            preg_match('/^[^\x00-\x1F\x7F]+$/Du', $decoded) === 1;
        return [
            'host' => self::string($stored, 'hostname'),
            'port' => self::string($stored, 'port'),
            'encryption' => self::string($stored, 'enc_type'),
            'auto_tls' => false,
            'auth' => !in_array($stored['auth_type'] ?? 'none', ['', 'none'], true),
            'username' => self::string($stored, 'basic_auth_username'),
            'password' => $encoded ? $decoded : $password,
            'from' => self::string($stored, 'sender_email'),
            'from_name' => self::string($stored, 'sender_name'),
            'force_from' => !empty($stored['prevent_sender_email_override']),
            'force_from_name' => !empty($stored['prevent_sender_name_override']),
        ];
    }
}
