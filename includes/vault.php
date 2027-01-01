<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Encrypts secrets and archived mail data before they reach the database.
 */
final class Vault
{
    private const MAX_BYTES = 2500000;

    /**
     * The key comes from S_EDV_MAIL_KEY or is derived from the WordPress salts. A copy of the database
     * alone cannot decrypt the stored values as long as the key or the salts are kept in wp-config.php.
     * A S_EDV_MAIL_KEY that is set but unusable gives no key at all, so nothing is sealed with a weaker one unnoticed.
     */
    private static function key(): string
    {
        if (defined('S_EDV_MAIL_KEY')) {
            $custom = is_string(S_EDV_MAIL_KEY) ? base64_decode(S_EDV_MAIL_KEY, true) : false;
            return is_string($custom) && strlen($custom) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $custom : '';
        }
        if (!function_exists('wp_salt')) {
            return '';
        }
        return hash('sha256', 's-edv-mail|' . wp_salt('auth') . '|' . wp_salt('secure_auth'), true);
    }

    /**
     * True if S_EDV_MAIL_KEY is set in wp-config.php but is not 32 random bytes in base64 notation.
     */
    public static function key_invalid(): bool
    {
        return defined('S_EDV_MAIL_KEY') && self::key() === '';
    }

    /**
     * True if the key is derived from salts that WordPress keeps in the database instead of wp-config.php.
     * A copy of the database then contains everything needed to read the stored values.
     */
    public static function key_in_database(): bool
    {
        if (defined('S_EDV_MAIL_KEY')) {
            return false;
        }
        // WordPress ignores a key or salt whose value is used more than once and takes the one from the database instead.
        $values = [];
        foreach (['AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE', 'SECRET'] as $scheme) {
            foreach (['KEY', 'SALT'] as $kind) {
                $name = $scheme . '_' . $kind;
                if (defined($name) && is_string(constant($name))) {
                    $values[] = constant($name);
                }
            }
        }
        $uses = array_count_values($values);
        foreach (['AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT'] as $name) {
            $value = defined($name) ? constant($name) : '';
            if (
                !is_string($value) ||
                $value === '' ||
                $value === 'put your unique phrase here' ||
                ($uses[$value] ?? 0) > 1
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Encrypts a text. Returns an empty string if the text is empty or too large, or if there is no usable key.
     */
    public static function lock(string $secret): string
    {
        $key = self::key();
        if ($secret === '' || $key === '' || strlen($secret) > self::MAX_BYTES) {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, $key));
    }

    /**
     * Decrypts a text from lock(). Returns an empty string if it was changed or the key does not fit.
     */
    public static function unlock(string $sealed): string
    {
        $key = self::key();
        $raw = $sealed !== '' ? base64_decode($sealed, true) : false;
        if (
            $key === '' ||
            !is_string($raw) ||
            strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES
        ) {
            return '';
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        return is_string($plain) ? $plain : '';
    }

    /**
     * Encrypts an array. Returns an empty string if that is not possible.
     */
    public static function seal(array $data): string
    {
        // Escaped, a letter outside of ASCII takes up to three times its size and an email within the limits would not fit.
        $json = wp_json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? self::lock($json) : '';
    }

    /**
     * Decrypts an array from seal(), or returns null if it cannot be read.
     */
    public static function open(string $sealed): ?array
    {
        $json = self::unlock($sealed);
        $data = $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * True if something is stored here that the current key cannot open.
     */
    public static function locked_out(mixed $sealed): bool
    {
        return is_string($sealed) && $sealed !== '' && self::unlock($sealed) === '';
    }

    /**
     * Places with saved passwords or keys that the current key cannot open: main, connections, alerts.
     */
    public static function unreadable(): array
    {
        return array_keys(array_filter(self::unreadable_secrets()));
    }

    /**
     * Names of the saved passwords and keys that the current key cannot open, by place. Those of the additional connections
     * are grouped by the key of the connection.
     */
    public static function unreadable_secrets(): array
    {
        $settings = Settings::current(Settings::OPTION);
        $settings = is_array($settings) ? $settings : [];
        $names = static fn(array $secrets): array => array_keys(array_filter($secrets, [self::class, 'locked_out']));
        $connections = [];
        foreach (Connections::stored() as $key => $item) {
            $connections[$key] = is_array($item)
                ? $names(array_intersect_key($item, array_flip(Connections::SECRETS)))
                : [];
        }
        return [
            'main' => $names([
                'password' => Settings::fixed_password() ? '' : $settings['password'] ?? '',
                'api_key' => Settings::fixed_api_key() ? '' : $settings['api_key'] ?? '',
                'api_secret' => $settings['api_secret'] ?? '',
                'oauth_client_secret' => $settings['oauth_client_secret'] ?? '',
                'oauth_refresh_token' => $settings['oauth_refresh_token'] ?? '',
            ]),
            'connections' => array_filter($connections),
            'alerts' => $names(Alerts::secrets()),
        ];
    }
}
