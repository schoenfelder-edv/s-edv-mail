<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Moves the settings to another website as one file that is encrypted with a passphrase.
 * An import goes through the same checks as the forms, so a file can never store what a form would refuse.
 */
final class Transfer
{
    public const MIN_PASSPHRASE = 12;
    public const MAX_BYTES = 262144;

    private const FORMAT = 's-edv-mail-settings';
    private const VERSION = 1;
    private const ITERATIONS = 600000;
    private const MAX_ITERATIONS = 2000000;
    private const SALT_BYTES = 16;
    private const MAX_PASSPHRASE = 200;

    private const SETUP = [
        'mailer',
        'from',
        'from_name',
        'force_from',
        'force_from_name',
        'reply_to',
        'bcc',
        'bounce_to',
        'host',
        'port',
        'encryption',
        'auth',
        'username',
        'oauth_client_id',
        'oauth_tenant',
        'api_region',
        'api_domain',
    ];
    private const SETUP_SECRETS = ['password', 'oauth_client_secret', 'api_key', 'api_secret'];
    private const OPTIONS = [
        'store_body',
        'store_files',
        'keep_failed',
        'hide_subject',
        'retention',
        'queue',
        'rate',
        'rate_period',
        'allow_forward',
        'summary_to',
        'tracking',
    ];
    private const CONNECTION = [
        'label',
        'mailer',
        'host',
        'port',
        'encryption',
        'auth',
        'username',
        'from',
        'api_region',
        'api_domain',
    ];
    private const ALERTS = ['email_to', 'email_connection', 'sms_account', 'sms_from', 'sms_to', 'telegram_chat'];
    private const ALERT_SECRETS = [
        'slack_url' => 'slack_remove',
        'teams_url' => 'teams_remove',
        'discord_url' => 'discord_remove',
        'webhook_url' => 'webhook_remove',
        'webhook_token' => 'webhook_token_remove',
        'sms_token' => 'sms_remove',
        'telegram_token' => 'telegram_remove',
    ];

    /**
     * Options an import replaces. The first one turns sending off, so an interrupted import cannot send wrongly.
     */
    private const STORED = [Settings::OPTION, Connections::OPTION, Alerts::OPTION];

    private static bool $rehearsing = false;

    /**
     * Passwords and keys are part of the file only where the administrators of the website also control its code.
     * Values from wp-config.php are never part of it.
     */
    public static function with_secrets(): bool
    {
        return !Settings::restricted();
    }

    /**
     * Explains why a passphrase is not accepted for the export, or returns an empty text.
     */
    public static function passphrase_problem(#[\SensitiveParameter] string $passphrase): string
    {
        if (strlen($passphrase) > self::MAX_PASSPHRASE) {
            return __('The passphrase for the settings file is too long. Choose a shorter one.', 's-edv-mail');
        }
        if (mb_strlen($passphrase, 'UTF-8') < self::MIN_PASSPHRASE) {
            return sprintf(
                /* translators: %d: number of characters. */
                __('The passphrase for the settings file needs at least %d characters.', 's-edv-mail'),
                self::MIN_PASSPHRASE,
            );
        }
        return '';
    }

    /**
     * Derives the key of a settings file from its passphrase.
     */
    private static function key(#[\SensitiveParameter] string $passphrase, string $salt, int $iterations): string
    {
        return hash_pbkdf2('sha256', $passphrase, $salt, $iterations, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, true);
    }

    /**
     * Collects the settings in the shape the forms send them.
     */
    private static function collect(): array
    {
        $secrets = self::with_secrets();
        $settings = Settings::stored();

        $setup = array_intersect_key($settings, array_flip(self::SETUP));
        foreach (self::SETUP_SECRETS as $name) {
            $setup[$name] = $secrets ? Vault::unlock((string) $settings[$name]) : '';
        }
        $connections = [];
        foreach (Connections::stored() as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = array_intersect_key($item, array_flip(self::CONNECTION));
            foreach (Connections::SECRETS as $name) {
                $row[$name] = $secrets ? Vault::unlock((string) ($item[$name] ?? '')) : '';
            }
            $connections[(string) $key] = $row;
        }
        $saved = Alerts::stored();
        $alerts = [
            'email_to' => (string) ($saved['email']['to'] ?? ''),
            'email_connection' => (string) ($saved['email']['connection'] ?? Connections::PRIMARY),
            'sms_account' => (string) ($saved['sms']['account'] ?? ''),
            'sms_from' => (string) ($saved['sms']['from'] ?? ''),
            'sms_to' => (string) ($saved['sms']['to'] ?? ''),
            'telegram_chat' => (string) ($saved['telegram']['chat'] ?? ''),
        ];
        if ($secrets) {
            foreach (Alerts::WEBHOOKS as $name) {
                $alerts[$name . '_url'] = Vault::unlock((string) ($saved[$name] ?? ''));
            }
            $alerts['webhook_url'] = Vault::unlock((string) ($saved['webhook']['url'] ?? ''));
            $alerts['webhook_token'] = Vault::unlock((string) ($saved['webhook']['token'] ?? ''));
            $alerts['sms_token'] = Vault::unlock((string) ($saved['sms']['token'] ?? ''));
            $alerts['telegram_token'] = Vault::unlock((string) ($saved['telegram']['token'] ?? ''));
        }
        return [
            'secrets' => $secrets,
            'setup' => $setup,
            'options' => array_intersect_key($settings, array_flip(array_merge(self::OPTIONS, Settings::MUTED))),
            'connections' => $connections,
            'backup' => (string) $settings['backup'],
            'routes' => is_array($settings['routes']) ? array_values($settings['routes']) : [],
            'alerts' => $alerts,
        ];
    }

    /**
     * Names what keeps the saved passwords and keys from being read, so no file is written without them unnoticed.
     */
    public static function export_problem(): string
    {
        if (Settings::sealing_problem() !== '') {
            return Settings::sealing_problem();
        }
        return Vault::unreadable() === []
            ? ''
            : __('The saved passwords and keys cannot be read with the current encryption key. No settings file was created.', 's-edv-mail');
    }

    /**
     * Returns the content of the settings file, or an empty text if it cannot be built.
     */
    public static function export(#[\SensitiveParameter] string $passphrase): string
    {
        if (self::passphrase_problem($passphrase) !== '' || self::export_problem() !== '') {
            return '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() would silently change a password that is not valid UTF-8, this fails instead.
        $plain = json_encode(self::collect(), JSON_UNESCAPED_SLASHES);
        if (!is_string($plain)) {
            return '';
        }
        $salt = random_bytes(self::SALT_BYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = self::key($passphrase, $salt, self::ITERATIONS);
        $file = wp_json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'iterations' => self::ITERATIONS,
            // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary values of the encrypted file.
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce),
            'data' => base64_encode(sodium_crypto_secretbox($plain, $nonce, $key)),
            // phpcs:enable
        ]);
        return is_string($file) ? $file : '';
    }

    /**
     * True when the text has the outer form of a settings file, before any passphrase is tried.
     */
    public static function recognizes(string $file): bool
    {
        return self::outer($file) !== null;
    }

    /**
     * Decodes the unencrypted frame of a settings file. Returns null if the file is too large or has another format or
     * version.
     */
    private static function outer(string $file): ?array
    {
        $outer = strlen($file) <= self::MAX_BYTES ? json_decode($file, true) : null;
        return is_array($outer) &&
            ($outer['format'] ?? '') === self::FORMAT &&
            ($outer['version'] ?? 0) === self::VERSION
            ? $outer
            : null;
    }

    /**
     * Opens a settings file. A wrong passphrase and a changed file look the same: null.
     */
    private static function open(string $file, #[\SensitiveParameter] string $passphrase): ?array
    {
        $outer = self::outer($file);
        if ($outer === null) {
            return null;
        }
        $iterations = is_int($outer['iterations'] ?? null) ? $outer['iterations'] : 0;
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary values of the encrypted file.
        $salt = is_string($outer['salt'] ?? null) ? base64_decode($outer['salt'], true) : false;
        $nonce = is_string($outer['nonce'] ?? null) ? base64_decode($outer['nonce'], true) : false;
        $data = is_string($outer['data'] ?? null) ? base64_decode($outer['data'], true) : false;
        // phpcs:enable
        if (
            $iterations < self::ITERATIONS ||
            $iterations > self::MAX_ITERATIONS ||
            !is_string($salt) ||
            strlen($salt) !== self::SALT_BYTES ||
            !is_string($data) ||
            strlen($data) < SODIUM_CRYPTO_SECRETBOX_MACBYTES ||
            !is_string($nonce) ||
            strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ||
            $passphrase === '' ||
            strlen($passphrase) > self::MAX_PASSPHRASE
        ) {
            return null;
        }
        $key = self::key($passphrase, $salt, $iterations);
        $plain = sodium_crypto_secretbox_open($data, $nonce, $key);
        $content = is_string($plain) ? json_decode($plain, true) : null;
        return is_array($content) ? $content : null;
    }

    /**
     * Keeps the named fields of one form and turns their values into the text a form would send.
     */
    private static function form($source, array $names): array
    {
        $form = [];
        foreach ($names as $name) {
            $value = is_array($source) ? $source[$name] ?? '' : '';
            $form[$name] = is_scalar($value) ? (string) $value : '';
        }
        return $form;
    }

    /**
     * Names what does not fit the form of a settings file, although the file could be decrypted. An empty list means that every
     * part is there and readable.
     */
    private static function shape_problems(array $content): array
    {
        $problems = [];
        foreach (['setup', 'options', 'connections', 'routes', 'alerts'] as $part) {
            if (!is_array($content[$part] ?? null)) {
                $problems[] = sprintf(
                    /* translators: %s: name of a part of the settings file. */
                    __('The part “%s” of the settings file is missing or damaged.', 's-edv-mail'),
                    $part,
                );
            }
        }
        if (!is_bool($content['secrets'] ?? null) || !is_string($content['backup'] ?? null)) {
            $problems[] = sprintf(
                /* translators: %s: name of a part of the settings file. */
                __('The part “%s” of the settings file is missing or damaged.', 's-edv-mail'),
                'secrets, backup',
            );
        }
        if ($problems !== []) {
            return $problems;
        }
        foreach (['connections', 'routes'] as $part) {
            if (array_filter($content[$part], 'is_array') !== $content[$part]) {
                $problems[] = sprintf(
                    /* translators: %s: name of a part of the settings file. */
                    __('The part “%s” of the settings file is missing or damaged.', 's-edv-mail'),
                    $part,
                );
            }
        }
        if (
            count($content['connections']) > Connections::MAX_CONNECTIONS ||
            isset($content['connections'][Connections::PRIMARY])
        ) {
            $problems[] = __('The maximum number of additional connections is reached.', 's-edv-mail');
        }
        foreach (array_values(array_filter($content['routes'], 'is_array')) as $index => $rule) {
            if (Settings::clean_line($rule['pattern'] ?? '') === '') {
                $problems[] = sprintf(
                    /* translators: %d: number of the rule. */
                    __('Rule %d was not saved because the value is empty.', 's-edv-mail'),
                    $index + 1,
                );
            }
        }
        $options = self::form($content['options'], ['retention', 'rate_period']);
        if (
            !in_array((int) $options['retention'], Settings::RETENTION, true) ||
            !isset(Queue::periods()[$options['rate_period']])
        ) {
            $problems[] = __('The storage time or the period of the send limit in the settings file is not known.', 's-edv-mail');
        }
        return $problems;
    }

    /**
     * True while an import is only tried out in memory. Nothing outside of the staged settings may change then.
     */
    public static function rehearsing(): bool
    {
        return self::$rehearsing;
    }

    /**
     * Replaces the settings of this website with those from the file, either completely or not at all. The result names in
     * state how it ended: unreadable, refused with problems, confirm with the number lost of waiting emails that the shorter
     * storage time would delete, failed, broken when the former settings could not be restored either, or done with notes
     * about missing sign-in details and an address that is still blocked. Sending is off afterwards until it is turned on again.
     */
    public static function import(string $file, #[\SensitiveParameter] string $passphrase, int $confirmed = 0): array
    {
        $content = Settings::sealing_problem() === '' ? self::open($file, $passphrase) : null;
        if ($content === null) {
            return ['state' => 'unreadable'];
        }
        $problems = self::shape_problems($content);
        $lost = $problems === [] ? Queue::lost_with((int) $content['options']['retention']) : 0;
        if ($lost < 0) {
            $problems[] = __('The number of waiting emails could not be read. Check the database.', 's-edv-mail');
        }
        if ($problems !== []) {
            return ['state' => 'refused', 'problems' => $problems];
        }
        [$staged, $problems, $notes] = self::rehearse($content, $lost);
        if ($problems !== []) {
            return ['state' => 'refused', 'problems' => array_values(array_unique($problems))];
        }
        if ($lost > 0 && $lost !== $confirmed) {
            return ['state' => 'confirm', 'lost' => $lost];
        }
        $state = self::commit($staged);
        if ($state !== 'done') {
            return ['state' => $state];
        }
        return ['state' => $state, 'notes' => array_values(array_unique([...$notes, ...Settings::release_summary()]))];
    }

    /**
     * Runs the import against values in memory, through the same checks as the forms. Returns the staged options, the
     * problems and the notes about missing sign-in details, and stores nothing.
     */
    private static function rehearse(array $content, int $lost): array
    {
        $staged = [];
        $filters = [];
        foreach (self::STORED as $name) {
            $staged[$name] = Settings::current($name);
            $filters["pre_option_$name"] = static function () use (&$staged, $name) {
                return $staged[$name];
            };
            // WordPress does not write an option whose new value equals the old one.
            $filters["pre_update_option_$name"] = static function ($new, $old) use (&$staged, $name) {
                $staged[$name] = $new;
                return $old;
            };
        }
        foreach ($filters as $hook => $filter) {
            add_filter($hook, $filter, PHP_INT_MAX, 2);
        }
        self::$rehearsing = true;
        try {
            [$problems, $notes] = self::apply($content, $lost);
        } finally {
            self::$rehearsing = false;
            foreach ($filters as $hook => $filter) {
                remove_filter($hook, $filter, PHP_INT_MAX);
            }
        }
        return [$staged, $problems, $notes];
    }

    /**
     * Writes the staged options and checks them. If one cannot be stored, all changes are taken back. What cannot be undone,
     * such as deleting old entries, follows only after that. Returns done, failed or broken.
     */
    private static function commit(array $staged): string
    {
        $alerts = Alerts::stored();
        $retention = Settings::retention();
        $access = Connections::access();
        $stored = false;
        try {
            $stored = Settings::together(
                static fn(): bool => self::write($staged) &&
                    Connections::retry_changed($access) &&
                    Alerts::drop_former($alerts, (array) $staged[Alerts::OPTION]),
            );
        } catch (\Throwable $error) {
            $stored = false;
        }
        if (!$stored) {
            return Settings::$partial ? 'broken' : 'failed';
        }
        OAuthFlow::forget();
        if (Settings::retention() !== $retention) {
            Lifecycle::purge();
        }
        return 'done';
    }

    /**
     * Stores options and deletes those whose value is false. Returns whether all are as wanted.
     */
    private static function write(array $options): bool
    {
        $written = true;
        foreach ($options as $name => $value) {
            $written = $written && Settings::store($name, $value);
        }
        return $written;
    }

    /**
     * Hands the content of the file to the save functions of the forms. Returns the problems, with which the file is refused,
     * and the notes about missing sign-in details.
     */
    private static function apply(array $content, int $lost): array
    {
        $secrets = $content['secrets'];
        Settings::update(['enabled' => false]);
        $errors = Settings::save_setup(
            self::form($content['setup'], array_merge(self::SETUP, $secrets ? self::SETUP_SECRETS : [])),
            true,
        );
        $errors = array_merge(
            $errors,
            Settings::save_options(
                self::form($content['options'], array_merge(self::OPTIONS, Settings::MUTED)) + [
                    'mainwp' => Settings::get()['mainwp'],
                    'retention_confirmed' => $lost,
                ],
            ),
        );
        $notes = array_filter([self::main_note(strtolower(Settings::clean_line($content['setup']['host'] ?? '')))]);

        // A connection that exists under the same name is updated in place, so the saved password of the same mailbox stays
        // where the file brings none.
        $rows = $content['connections'];
        $fields = array_merge(self::CONNECTION, $secrets ? Connections::SECRETS : []);
        $present = [];
        $keys = [];
        foreach (array_keys(Connections::stored()) as $key) {
            $present[$key] = isset($rows[$key]) ? self::form($rows[$key], $fields) : ['delete' => '1'];
            $keys[(string) $key] = (string) $key;
        }
        $errors = array_merge($errors, Connections::save(['connections' => $present], true));
        foreach (array_diff_key($rows, $present) as $old => $row) {
            $before = Connections::stored();
            $errors = array_merge($errors, Connections::save(['new' => self::form($row, $fields)], true));
            $added = array_keys(array_diff_key(Connections::stored(), $before));
            if ($added) {
                $keys[(string) $old] = (string) $added[0];
            }
        }
        $usable = Connections::all();
        foreach (Connections::stored() as $key => $item) {
            if (!isset($usable[$key])) {
                $notes[] = sprintf(
                    /* translators: %s: name of the connection. */
                    __('Connection “%s”: the password or key is missing. Enter it in the “Connections” tab (expert view).', 's-edv-mail'),
                    (string) ($item['label'] ?? $key),
                );
            }
        }
        $routes = [];
        foreach ($content['routes'] as $rule) {
            $rule = self::form($rule, ['type', 'pattern', 'connection']);
            $rule['connection'] = $keys[$rule['connection']] ?? $rule['connection'];
            $routes[] = $rule;
        }
        $backup = $content['backup'];
        $errors = array_merge(
            $errors,
            Connections::save(['backup' => $keys[$backup] ?? $backup, 'routes' => $routes], true),
        );
        $notes = array_merge($notes, Connections::$hints);
        if ($backup !== '' && Settings::get()['backup'] === '') {
            $errors[] = __('The backup connection of the settings file is missing on this website.', 's-edv-mail');
        }
        [$problems, $more] = self::apply_alerts($content['alerts'], $keys, $secrets);
        return [array_merge($errors, $problems), array_merge($notes, $more)];
    }

    /**
     * Says which sign-in details the main connection still lacks after an import, or returns an empty text. $host is the mail server
     * the file names.
     */
    private static function main_note(string $host): string
    {
        $mailer = Settings::mailer();
        $auth = Settings::get()['auth'];
        $fixed = Settings::fixed_host();
        if ($mailer === Settings::SMTP && $auth === 'password' && Settings::password() === '') {
            return $fixed !== '' && $fixed !== $host
                ? sprintf(
                    /* translators: %s: name of the mail server. */
                    __('The mail server is set in wp-config.php (%s), so the server and password from the settings file were not used. Enter the password for this server in the “Setup” tab.', 's-edv-mail'),
                    $fixed,
                )
                : __('The settings file does not contain the password of the main connection. Enter it in the “Setup” tab.', 's-edv-mail');
        }
        if (
            $mailer === Settings::SMTP &&
            isset(Settings::OAUTH_HOSTS[$auth]) &&
            Settings::get()['oauth_client_secret'] === ''
        ) {
            return __('The settings file does not contain the client secret of the Google or Microsoft app. Enter it in the “Setup” tab.', 's-edv-mail');
        }
        return Providers::known($mailer) && !Providers::complete(Settings::api())
            ? __('The settings file does not contain the key of the mail service. Enter it in the “Setup” tab.', 's-edv-mail')
            : '';
    }

    /**
     * The part of apply() for the alert channels. $keys holds the names of the connections on this website by their name in
     * the file. A channel that is not completely set up is a note and no reason to refuse the file: the form stores it too.
     */
    private static function apply_alerts(array $content, array $keys, bool $secrets): array
    {
        $alerts = self::form($content, array_merge(self::ALERTS, $secrets ? array_keys(self::ALERT_SECRETS) : []));
        $alerts['email_connection'] = $keys[$alerts['email_connection']] ?? $alerts['email_connection'];
        if ($secrets) {
            foreach (self::ALERT_SECRETS as $name => $switch) {
                if ($alerts[$name] === '') {
                    $alerts[$switch] = '1';
                }
            }
        }
        $problems = Alerts::save($alerts, true);
        $notes = array_filter([Alerts::connection_problem()]);
        foreach (['sms', 'telegram'] as $channel) {
            if (
                array_filter((array) (Alerts::stored()[$channel] ?? [])) !== [] &&
                !isset(Alerts::channels()[$channel])
            ) {
                $notes[] = sprintf(
                    /* translators: %s: name of the alert channel. */
                    __('Alert channel “%s” is not completely set up. Add what is missing in the “Alerts” tab.', 's-edv-mail'),
                    Alerts::labels()[$channel],
                );
            }
        }
        return [$problems, $notes];
    }
}
