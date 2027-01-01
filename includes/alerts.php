<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Reports failed emails, backup sends and bounces through the configured channels.
 */
final class Alerts
{
    public const OPTION = 's_edv_mail_alerts';
    public const STATE = 's_edv_mail_alert_state';
    public const WEBHOOKS = ['slack', 'teams', 'discord'];

    private const FLAGS = [
        'webhook' => 1,
        'slack' => 2,
        'teams' => 4,
        'discord' => 8,
        'sms' => 16,
        'email' => 32,
        'telegram' => 64,
    ];
    private const TELEGRAM_TOKEN = '/^[0-9]{5,20}:[A-Za-z0-9_-]{30,64}$/D';
    private const TELEGRAM_CHAT = '/^(-?[0-9]{1,20}|@[A-Za-z][A-Za-z0-9_]{3,31})$/D';
    private const MAX_BACKOFF = 60;
    private const LOCK = 's_edv_mail_alert_lock';
    private const TWILIO_ACCOUNT = '/^AC[a-f0-9]{32}$/Di';
    private const PHONE = '/^\+[1-9][0-9]{6,14}$/D';
    private const INTERVALS = ['sms' => 60];
    private const INTERVAL = 15;

    /**
     * Names of the alert channels.
     */
    public static function labels(): array
    {
        return [
            'email' => __('Email', 's-edv-mail'),
            'slack' => 'Slack',
            'teams' => 'Microsoft Teams',
            'discord' => 'Discord',
            'telegram' => 'Telegram',
            'webhook' => __('Webhook', 's-edv-mail'),
            'sms' => __('SMS (Twilio)', 's-edv-mail'),
        ];
    }

    /**
     * The channel configuration as it is saved, with encrypted secrets.
     */
    public static function stored(): array
    {
        $stored = Settings::current(self::OPTION);
        return is_array($stored) ? $stored : [];
    }

    /**
     * The encrypted addresses and tokens of all channels by the name of their form field.
     */
    public static function secrets(): array
    {
        $stored = self::stored();
        $secrets = [];
        foreach (self::WEBHOOKS as $name) {
            $secrets[$name . '_url'] = $stored[$name] ?? '';
        }
        return $secrets + [
            'webhook_url' => $stored['webhook']['url'] ?? '',
            'webhook_token' => $stored['webhook']['token'] ?? '',
            'sms_token' => $stored['sms']['token'] ?? '',
            'telegram_token' => $stored['telegram']['token'] ?? '',
        ];
    }

    /**
     * Stores addresses and tokens that were entered again after a change of the encryption key, and removes the channels whose
     * box is ticked. Everything else stays as it is. Returns the list of problems.
     */
    public static function renew(array $input): array
    {
        $stored = self::stored();
        return self::save([
            'email_to' => $stored['email']['to'] ?? '',
            'email_connection' => $stored['email']['connection'] ?? '',
            'sms_account' => $stored['sms']['account'] ?? '',
            'sms_from' => $stored['sms']['from'] ?? '',
            'sms_to' => $stored['sms']['to'] ?? '',
            'telegram_chat' => $stored['telegram']['chat'] ?? '',
        ] + $input);
    }

    /**
     * Decrypted channel configuration. Integrations can add or replace channels with the filter.
     */
    public static function config(): array
    {
        $stored = self::stored();
        $config = [
            'email' => [
                'to' => (string) ($stored['email']['to'] ?? ''),
                'connection' => (string) ($stored['email']['connection'] ?? Connections::PRIMARY),
            ],
            'webhook' => [
                'url' => Vault::unlock((string) ($stored['webhook']['url'] ?? '')),
                'token' => Vault::unlock((string) ($stored['webhook']['token'] ?? '')),
            ],
            'sms' => [
                'account' => (string) ($stored['sms']['account'] ?? ''),
                'token' => Vault::unlock((string) ($stored['sms']['token'] ?? '')),
                'from' => (string) ($stored['sms']['from'] ?? ''),
                'to' => (string) ($stored['sms']['to'] ?? ''),
            ],
            'telegram' => [
                'token' => Vault::unlock((string) ($stored['telegram']['token'] ?? '')),
                'chat' => (string) ($stored['telegram']['chat'] ?? ''),
            ],
        ];
        foreach (self::WEBHOOKS as $name) {
            $config[$name] = Vault::unlock((string) ($stored[$name] ?? ''));
        }
        return (array) apply_filters('s_edv_mail_alert_channels', $config, get_current_blog_id());
    }

    /**
     * True for a complete HTTPS address.
     */
    private static function https(string $url): bool
    {
        return $url !== '' &&
            wp_parse_url($url, PHP_URL_SCHEME) === 'https' &&
            (string) wp_parse_url($url, PHP_URL_HOST) !== '';
    }

    /**
     * Channels that are completely configured, with their bit flag.
     */
    public static function channels(): array
    {
        $config = self::config();
        $available = [];
        if (is_array($config['webhook'] ?? null) && self::https((string) ($config['webhook']['url'] ?? ''))) {
            $available['webhook'] = self::FLAGS['webhook'];
        }
        foreach (self::WEBHOOKS as $name) {
            if (is_string($config[$name] ?? null) && self::https($config[$name])) {
                $available[$name] = self::FLAGS[$name];
            }
        }
        $sms = $config['sms'] ?? [];
        if (
            is_array($sms) &&
            preg_match(self::TWILIO_ACCOUNT, (string) ($sms['account'] ?? '')) &&
            !empty($sms['token']) &&
            preg_match(self::PHONE, (string) ($sms['from'] ?? '')) &&
            preg_match(self::PHONE, (string) ($sms['to'] ?? ''))
        ) {
            $available['sms'] = self::FLAGS['sms'];
        }
        $telegram = $config['telegram'] ?? [];
        if (
            is_array($telegram) &&
            preg_match(self::TELEGRAM_TOKEN, (string) ($telegram['token'] ?? '')) &&
            preg_match(self::TELEGRAM_CHAT, (string) ($telegram['chat'] ?? ''))
        ) {
            $available['telegram'] = self::FLAGS['telegram'];
        }
        $email = $config['email'] ?? [];
        if (
            is_array($email) &&
            is_email((string) ($email['to'] ?? '')) &&
            self::can_mail((string) ($email['connection'] ?? Connections::PRIMARY))
        ) {
            $available['email'] = self::FLAGS['email'];
        }
        return $available;
    }

    /**
     * True if the channel for alert emails is set up. A chosen connection that is missing keeps the channel, so its events
     * wait and the reason is shown. Another connection never takes its place.
     */
    private static function can_mail(string $name): bool
    {
        if ($name === Connections::PRIMARY) {
            return Settings::ready();
        }
        $connection = Connections::all()[$name] ?? null;
        return $connection === null ||
            is_email($connection['from'] !== '' ? $connection['from'] : (string) Settings::get()['from']) !== false;
    }

    /**
     * Explains that the connection chosen for alert emails is missing or cannot be used, or returns an empty text.
     */
    public static function connection_problem(): string
    {
        $email = (array) (self::config()['email'] ?? []);
        $name = (string) ($email['connection'] ?? Connections::PRIMARY);
        return ($email['to'] ?? '') === '' || isset(Connections::all()[$name]) ? '' : self::missing_connection();
    }

    /**
     * Text about a missing connection for alert emails.
     */
    private static function missing_connection(): string
    {
        return __('The connection chosen for alert emails is missing or cannot be used. No alert emails are sent until you choose another one in the “Alerts” tab.', 's-edv-mail');
    }

    /**
     * Lets alert emails use the main connection from now on if they used this one, because it has become the main connection.
     * False if the database did not store it.
     */
    public static function follow_main(string $connection): bool
    {
        $stored = self::stored();
        if (($stored['email']['connection'] ?? '') !== $connection) {
            return true;
        }
        $stored['email']['connection'] = Connections::PRIMARY;
        return Settings::store(self::OPTION, $stored);
    }

    /**
     * Sum of the flags of all usable channels. A new log entry starts with it, and each channel removes its flag after
     * reporting.
     */
    public static function pending_flags(): int
    {
        return array_sum(self::channels());
    }

    /**
     * Validates and stores the channel settings. Empty secret fields keep the saved value. Returns the list of problems
     * found, everything else is stored all the same. If secrets
     * cannot be encrypted or the database refuses the change, nothing is stored. The open alerts of
     * a channel are dropped when it gets another target or is removed, so nobody new receives the events of the past.
     * With $incomplete a channel may lack its sign-in details or its connection, because a settings file came without them.
     */
    public static function save(array $input, bool $incomplete = false): array
    {
        if (Settings::sealing_problem() !== '') {
            return [Settings::sealing_problem()];
        }
        $errors = [];
        $stored = self::stored();
        $result = ['email' => self::entered_email($input, $stored, $errors, $incomplete)];
        foreach (self::WEBHOOKS as $name) {
            $result[$name] = self::entered_address($input, $name, (string) ($stored[$name] ?? ''), $errors);
        }
        $result['webhook'] = self::entered_webhook($input, $stored, $errors);
        $result['sms'] = self::entered_sms($input, $stored, $errors, $incomplete);
        $result['telegram'] = self::entered_telegram($input, $stored, $errors, $incomplete);
        $saved = Settings::together(
            static fn(): bool => Settings::store(self::OPTION, $result) && self::drop_former($stored, $result),
        );
        if (!$saved) {
            return [Settings::not_stored()];
        }

        $token_entered = Settings::secret($input['sms_token'] ?? '') !== '' && empty($input['sms_remove']);
        if (
            !$incomplete &&
            ($token_entered || $result['sms']['account'] . $result['sms']['from'] . $result['sms']['to'] !== '') &&
            !isset(self::channels()['sms'])
        ) {
            $errors[] = __('SMS: account SID, auth token and both phone numbers in the format +491234567 are required.', 's-edv-mail');
        }
        return $errors;
    }

    /**
     * Sets only the address for alert emails and leaves all other channels as they are. Returns the problems found. With a
     * problem nothing is stored.
     */
    public static function report_to(string $address): array
    {
        if (Settings::clean_line($address) === '') {
            return [__('Enter one valid email address.', 's-edv-mail')];
        }
        $errors = [];
        $stored = self::stored();
        $result =
            [
                'email' => self::entered_email(
                    ['email_to' => $address, 'email_connection' => $stored['email']['connection'] ?? ''],
                    $stored,
                    $errors,
                ),
            ] + $stored;
        if ($errors !== []) {
            return $errors;
        }
        $saved = Settings::together(
            static fn(): bool => Settings::store(self::OPTION, $result) && self::drop_former($stored, $result),
        );
        return $saved ? [] : [Settings::not_stored()];
    }

    /**
     * Who receives the alerts of a channel according to saved settings. New sign-in details alone does not change it.
     */
    private static function target(string $channel, array $stored): string
    {
        return match ($channel) {
            'email' => strtolower((string) ($stored['email']['to'] ?? '')),
            'sms' => (string) ($stored['sms']['to'] ?? ''),
            'telegram' => (string) ($stored['telegram']['chat'] ?? ''),
            'webhook' => Vault::unlock((string) ($stored['webhook']['url'] ?? '')),
            default => Vault::unlock((string) ($stored[$channel] ?? '')),
        };
    }

    /**
     * Drops the open alerts of all channels whose target differs between the two settings, so nobody new gets the alerts of the
     * past. False if the database refused it. All alerts stay then.
     */
    public static function drop_former(array $before, array $after): bool
    {
        $changed = Transfer::rehearsing()
            ? []
            : array_filter(
                self::FLAGS,
                static fn(string $name): bool => self::target($name, $before) !== self::target($name, $after),
                ARRAY_FILTER_USE_KEY,
            );
        if ($changed === []) {
            return true;
        }
        return Settings::store(self::STATE, array_diff_key(self::state(), $changed)) &&
            Settings::unbroken() &&
            Log::drop_pending(array_sum($changed), $after);
    }

    /**
     * The entered alert address and connection to store. An invalid address keeps the saved one. A missing connection is
     * reported, unless $incomplete is set, and not replaced by another one.
     */
    private static function entered_email(array $input, array $stored, array &$errors, bool $incomplete = false): array
    {
        $to = Settings::clean_line($input['email_to'] ?? '');
        if ($to !== '' && !is_email($to)) {
            $errors[] = preg_match('/[,;\s]/', $to)
                ? __('Enter only one alert address. For several people, use the address of a group or a distribution list.', 's-edv-mail')
                : __('The alert address is not a valid email address.', 's-edv-mail');
            $to = (string) ($stored['email']['to'] ?? '');
        }
        $connection = sanitize_key(Settings::clean_line($input['email_connection'] ?? '')) ?: Connections::PRIMARY;
        if (!$incomplete && $to !== '' && !isset((Connections::all() + Connections::stored())[$connection])) {
            $errors[] = self::missing_connection();
        }
        return ['to' => $to, 'connection' => $connection];
    }

    /**
     * The entered address of a webhook to store, encrypted. $current is the saved one and stays if nothing valid was entered.
     */
    private static function entered_address(array $input, string $name, string $current, array &$errors): string
    {
        if (!empty($input[$name . '_remove'])) {
            return '';
        }
        $url = Settings::clean_line($input[$name . '_url'] ?? '');
        if ($url === '') {
            return $current;
        }
        if (!self::https($url)) {
            /* translators: %s: name of the alert channel. */
            $errors[] = sprintf(__('%s: the address must start with https://.', 's-edv-mail'), self::labels()[$name]);
            return $current;
        }
        return Vault::lock(esc_url_raw($url, ['https']));
    }

    /**
     * The entered address and token of the general webhook to store. A saved token belongs to the address it was entered
     * for, so a new address removes it.
     */
    private static function entered_webhook(array $input, array $stored, array &$errors): array
    {
        $previous = (string) ($stored['webhook']['url'] ?? '');
        $sealed = (string) ($stored['webhook']['token'] ?? '');
        $url = self::entered_address($input, 'webhook', $previous, $errors);
        $token = Settings::secret($input['webhook_token'] ?? '');
        $valid = preg_match('#^[a-zA-Z0-9._~+/-]+=*$#D', $token) === 1;
        // If the current key cannot read the address, only a token that cannot be read either is kept. It is asked for again,
        // while one that somebody has already entered again could go to the address of somebody else.
        $former = Vault::unlock($previous);
        $moved =
            $previous !== '' &&
            $url !== '' &&
            $former !== Vault::unlock($url) &&
            ($former !== '' || Vault::unlock($sealed) !== '');
        if ($moved && $sealed !== '' && !$valid && empty($input['webhook_token_remove'])) {
            $errors[] = __('The address of the webhook has changed. The saved token was removed. Enter it again if the new address needs one.', 's-edv-mail');
        }
        if ($token !== '' && !$valid) {
            $errors[] = __('The webhook token contains characters that are not allowed in a bearer token.', 's-edv-mail');
        }
        return [
            'url' => $url,
            'token' => match (true) {
                $url === '' || !empty($input['webhook_token_remove']) => '',
                $valid => Vault::lock($token),
                $moved => '',
                default => $sealed,
            },
        ];
    }

    /**
     * The entered data for alerts by SMS to store. An invalid value keeps the saved one. A settings file without a token keeps
     * the saved one only for the same account.
     */
    private static function entered_sms(array $input, array $stored, array &$errors, bool $incomplete): array
    {
        if (!empty($input['sms_remove'])) {
            return ['account' => '', 'token' => '', 'from' => '', 'to' => ''];
        }
        $token = Settings::secret($input['sms_token'] ?? '');
        $sms = ['token' => $token !== '' ? Vault::lock($token) : (string) ($stored['sms']['token'] ?? '')];
        foreach (
            [
                'account' => [
                    self::TWILIO_ACCOUNT,
                    __('SMS: the account SID begins with AC, followed by 32 letters and digits. The previous value was kept.', 's-edv-mail'),
                ],
                'from' => [
                    self::PHONE,
                    __('SMS: the sender number needs the format +491234567. The previous value was kept.', 's-edv-mail'),
                ],
                'to' => [
                    self::PHONE,
                    __('SMS: the recipient number needs the format +491234567. The previous value was kept.', 's-edv-mail'),
                ],
            ] as $field => [$format, $problem]
        ) {
            $value = Settings::clean_line($input['sms_' . $field] ?? '');
            if ($value !== '' && preg_match($format, $value) !== 1) {
                $errors[] = $problem;
                $value = (string) ($stored['sms'][$field] ?? '');
            }
            $sms[$field] = $value;
        }
        if ($incomplete && $token === '' && $sms['account'] !== (string) ($stored['sms']['account'] ?? '')) {
            $sms['token'] = '';
        }
        return $sms;
    }

    /**
     * The entered data for alerts by Telegram to store. An invalid value keeps the saved one. A settings file without a token
     * keeps the saved one only for the same chat, because the bot may not be a member of another one.
     */
    private static function entered_telegram(array $input, array $stored, array &$errors, bool $incomplete): array
    {
        if (!empty($input['telegram_remove'])) {
            return ['token' => '', 'chat' => ''];
        }
        $telegram = [
            'token' => (string) ($stored['telegram']['token'] ?? ''),
            'chat' => (string) ($stored['telegram']['chat'] ?? ''),
        ];
        $token = Settings::secret($input['telegram_token'] ?? '');
        $chat = Settings::clean_line($input['telegram_chat'] ?? '');
        if ($token !== '' && preg_match(self::TELEGRAM_TOKEN, $token)) {
            $telegram['token'] = Vault::lock($token);
        } elseif ($token !== '') {
            $errors[] = __('Telegram: the bot token does not have the format that BotFather issues, for example 123456789:AA…', 's-edv-mail');
        }
        if ($chat === '' || preg_match(self::TELEGRAM_CHAT, $chat)) {
            $telegram['chat'] = $chat;
        } else {
            $errors[] = __('Telegram: the chat ID is a number, for groups with a leading minus, or the public name of a channel such as @mychannel.', 's-edv-mail');
        }
        if ($incomplete && $token === '' && $telegram['chat'] !== (string) ($stored['telegram']['chat'] ?? '')) {
            $telegram['token'] = '';
        }
        if (!$incomplete && ($telegram['token'] !== '') !== ($telegram['chat'] !== '')) {
            $errors[] = __('Telegram: bot token and chat ID are both required.', 's-edv-mail');
        }
        return $telegram;
    }

    /**
     * Minutes between two alerts of one channel. Failures in between are reported together with the next alert,
     * so a form that visitors keep sending does not cause a paid message every minute.
     */
    public static function interval(string $channel): int
    {
        return max(
            0,
            (int) apply_filters('s_edv_mail_alert_interval', self::INTERVALS[$channel] ?? self::INTERVAL, $channel),
        );
    }

    /**
     * Only one run sends alerts at a time. The database decides who gets the lock, a lock older than ten minutes
     * was left behind by an interrupted run and is taken over. Returns the mark of the owner or an empty string.
     */
    private static function lock(): string
    {
        global $wpdb;
        $owner = time() . '-' . wp_generate_uuid4();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock needs one atomic statement without a cache in between.
        $taken = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $wpdb->options,
                self::LOCK,
                $owner,
            ),
        );
        if (!$taken) {
            $taken = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value < %s',
                    $wpdb->options,
                    $owner,
                    self::LOCK,
                    (string) (time() - 10 * MINUTE_IN_SECONDS),
                ),
            );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        return $taken ? $owner : '';
    }

    /**
     * Releases the lock if this run still owns it.
     */
    private static function unlock(string $owner): void
    {
        global $wpdb;
        // A lock that stays would hold back the alerts of the next ten minutes.
        Settings::read(
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes only the lock of this run.
            static fn() => $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
                    $wpdb->options,
                    self::LOCK,
                    $owner,
                ),
            ),
        );
    }

    /**
     * Sends waiting alerts. A channel that keeps failing is retried with growing pauses.
     */
    public static function flush(): void
    {
        $owner = self::channels() !== [] ? self::lock() : '';
        if ($owner === '') {
            return;
        }
        try {
            self::send_pending();
        } finally {
            self::unlock($owner);
        }
    }

    /**
     * Sends one collected alert through every channel whose pause is over. A failed channel waits longer after each
     * attempt. The events are marked as reported before the alert leaves: if a run breaks off or a service does not answer,
     * a paid message is not sent twice. Only after a clear refusal they wait again.
     */
    private static function send_pending(): void
    {
        foreach (self::channels() as $name => $flag) {
            $previous = (array) (self::state()[$name] ?? []);
            $failures = (int) ($previous['failures'] ?? 0);
            $pause =
                $failures > 0
                    ? min(self::MAX_BACKOFF, 2 ** min(6, $failures)) * MINUTE_IN_SECONDS
                    : self::interval($name) * MINUTE_IN_SECONDS;
            // A time far in the future comes from a wrong clock and does not count.
            if (abs(time() - (int) ($previous['time'] ?? 0)) < $pause) {
                continue;
            }
            if (!Log::pending($flag)) {
                continue;
            }
            $config = self::config();
            $target = self::target($name, self::stored());
            $rows = [];
            $marked = false;
            // Target and events belong together: whoever changes the target drops the open events under the same lock.
            $reserved = Settings::together(static function () use (
                $name,
                $flag,
                $target,
                &$failures,
                &$rows,
                &$marked,
            ): bool {
                $failures = (int) (self::state()[$name]['failures'] ?? 0);
                // With another target than the one just read the next run sends.
                $rows = self::target($name, self::stored()) === $target ? Log::pending($flag) : [];
                if (!$rows || !self::remember($name, 'unclear', 0)) {
                    return false;
                }
                $marked = Log::mark_notified(array_column($rows, 'id'), $flag);
                return true;
            }, true);
            if (!$rows) {
                continue;
            }
            $ids = array_map('intval', array_column($rows, 'id'));
            $categories = array_count_values(array_column($rows, 'failure'));
            $result =
                !$reserved || !$marked
                    ? 'database_error'
                    : self::deliver(
                        'failure',
                        [
                            'first_log_id' => reset($ids),
                            'last_log_id' => end($ids),
                            'failed_count' => count($ids) - ($categories['failover'] ?? 0),
                            'event_count' => count($ids),
                            'categories' => $categories,
                        ],
                        wp_json_encode($rows),
                        $name,
                        $config,
                    );
            $done = in_array($result, ['delivered', 'unclear'], true);
            // A refused alert is only repeated with its mark, so it gets a second try.
            $settle = static fn(): bool => Settings::together(
                // A new target gets neither the events of the past nor their pause.
                static fn(): bool => self::target($name, self::stored()) !== $target ||
                    (self::remember($name, $result, $done ? 0 : $failures + 1) &&
                        ($done || Log::mark_waiting($ids, $flag))),
                true,
            );
            $settle() || $settle();
        }
    }

    /**
     * Stores time, result and number of failures in a row of a channel. The result of its test stays. Returns false if the
     * database did not take it.
     */
    private static function remember(string $channel, string $result, int $failures): bool
    {
        return self::note($channel, ['time' => time(), 'result' => $result, 'failures' => $failures]);
    }

    /**
     * Changes a part of the state of a channel and leaves everything else as it is stored at this moment. Returns false if the
     * database did not take it.
     */
    private static function note(string $channel, array $part): bool
    {
        return Settings::together(static function () use ($channel, $part): bool {
            $state = self::state();
            $state[$channel] = $part + (array) ($state[$channel] ?? []);
            return Settings::store(self::STATE, $state);
        }, true);
    }

    /**
     * Time, result and number of failures in a row of the last alert, by channel.
     */
    public static function state(): array
    {
        $state = Settings::current(self::STATE);
        return is_array($state) ? $state : [];
    }

    /**
     * Sends a test message. Its result is kept apart from the alerts, so a test never changes their pauses.
     */
    public static function test(string $channel): string
    {
        $result = self::deliver('test', [], '', $channel);
        if (isset(self::channels()[$channel])) {
            self::note($channel, ['test' => ['time' => time(), 'result' => $result]]);
        }
        return $result;
    }

    /**
     * Describes the newest alert or test message of a channel.
     */
    public static function last(string $channel): string
    {
        $state = (array) (self::state()[$channel] ?? []);
        $test = (array) ($state['test'] ?? []);
        $tested = (int) ($test['time'] ?? 0) > (int) ($state['time'] ?? 0);
        $latest = $tested ? $test : $state;
        if (!isset($latest['time'], $latest['result'])) {
            return __('No alert sent yet.', 's-edv-mail');
        }
        $label = self::result_label((string) $latest['result']);
        return wp_date(Settings::date_format() . ' ' . Settings::time_format(), (int) $latest['time']) .
            ' · ' .
            /* translators: %s: result of the test alert. */
            ($tested ? sprintf(__('Test alert: %s', 's-edv-mail'), $label) : $label);
    }

    /**
     * Explains the result of an alert. A refused alert email gets the category of its failure, a result with an HTTP status
     * code a text for that code.
     */
    public static function result_label(string $result): string
    {
        if (str_starts_with($result, 'mail_') && !in_array($result, ['mail_error', 'mail_missing'], true)) {
            return sprintf(
                /* translators: %s: reason, for example “Sign-in failed”. */
                __('The alert email could not be sent: %s', 's-edv-mail'),
                Log::status_label(substr($result, 5)),
            );
        }
        return match ($result) {
            'delivered' => __('Accepted by the receiving service.', 's-edv-mail'),
            'unclear' => __('It is unclear whether the receiving service accepted the alert. It is not repeated, so that it does not arrive twice. The events are in the email log.', 's-edv-mail'),
            'http_error' => __('The receiving service could not be reached. Check the address and whether the web server may open HTTPS connections.', 's-edv-mail'),
            'http_refused' => __('WordPress does not connect to this address. Check the spelling. Only addresses on the public internet with port 443 or 8080 are possible.', 's-edv-mail'),
            'http_blocked' => __('This website blocks connections to this service. Check WP_HTTP_BLOCK_EXTERNAL in wp-config.php and plugins that restrict connections.', 's-edv-mail'),
            'mail_error' => __('The alert email could not be sent. Check the connection chosen for alert emails.', 's-edv-mail'),
            'mail_missing' => self::missing_connection(),
            'database_error' => __('The alert was not sent, because the database could not record it. It is tried again later.', 's-edv-mail'),
            'missing' => __('The channel is not completely configured. Enter the missing details and save.', 's-edv-mail'),
            'telegram_start' => __('Telegram does not deliver to this chat yet. Open the chat with your bot in Telegram and tap “Start” or send it any message. For a group, add the bot to the group first. Then send the test again. If it still fails, check the chat ID.', 's-edv-mail'),
            'telegram_blocked' => __('The bot is not allowed to write to this chat. Unblock the bot in Telegram or tap “Start” in the chat with it. In a group or channel, add the bot again and allow it to write. Then send the test again.', 's-edv-mail'),
            'telegram_token' => __('Telegram does not accept the bot token. Copy the token again from BotFather and save it.', 's-edv-mail'),
            default => self::status_label((int) substr($result, 5)),
        };
    }

    /**
     * Explains the HTTP status with which a service refused an alert.
     */
    private static function status_label(int $status): string
    {
        $text = match (true) {
            /* translators: %d: HTTP status code. */
            in_array($status, [400, 422], true) => __('The receiving service refused the message (status %d). Check the address, the phone numbers or the chat ID.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            in_array($status, [401, 403], true) => __('The receiving service refused the sign-in details (status %d). Check the address, the token or the account details of this channel.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            in_array($status, [404, 410], true) => __('The receiving service does not know this address or account (status %d). Check the saved data or create a new webhook.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            $status === 429 => __('The receiving service accepts no more messages at the moment (status %d). Real alerts are tried again automatically. Repeat a test alert later.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            $status >= 500 => __('The receiving service reports a problem of its own (status %d). Real alerts are tried again automatically. Repeat a test alert later.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            default => __('The receiving service answered with status %d. Check the saved data of this channel.', 's-edv-mail'),
        };
        return sprintf($text, $status);
    }

    /**
     * Address, headers and content of the request that brings an alert to the service behind a channel. $config are the settings
     * of all channels, $summary is the text of the alert, the other values are those of deliver().
     */
    private static function request(
        string $channel,
        array $config,
        string $summary,
        string $event,
        array $data,
        string $batch,
    ): array {
        // A link would make an SMS longer and more expensive.
        $text = $channel === 'sms' ? $summary : $summary . "\n\n" . self::log_url($data);
        if ($channel === 'sms') {
            $sms = $config['sms'];
            return [
                'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sms['account']) . '/Messages.json',
                [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic authentication.
                    'Authorization' => 'Basic ' . base64_encode($sms['account'] . ':' . $sms['token']),
                ],
                http_build_query(['To' => $sms['to'], 'From' => $sms['from'], 'Body' => $text], '', '&'),
            ];
        }
        if ($channel === 'telegram') {
            return [
                'https://api.telegram.org/bot' . $config['telegram']['token'] . '/sendMessage',
                ['Content-Type' => 'application/json'],
                wp_json_encode([
                    'chat_id' => $config['telegram']['chat'],
                    'text' => $text,
                    'link_preview_options' => ['is_disabled' => true],
                ]),
            ];
        }
        $site = home_url('/');
        $event_id = hash(
            'sha256',
            $site . '|' . $event . '|' . $channel . '|' . ($batch !== '' ? $batch : wp_generate_uuid4()),
        );
        $headers = ['Content-Type' => 'application/json', 'Idempotency-Key' => $event_id];
        $token = $channel === 'webhook' ? (string) ($config['webhook']['token'] ?? '') : '';
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $content = match ($channel) {
            // 4 is the flag SUPPRESS_EMBEDS: without it a large preview of the website follows the alert.
            'discord' => ['content' => $text, 'allowed_mentions' => ['parse' => []], 'flags' => 4],
            'teams' => [
                'type' => 'message',
                'attachments' => [
                    [
                        'contentType' => 'application/vnd.microsoft.card.adaptive',
                        'content' => [
                            'type' => 'AdaptiveCard',
                            'version' => '1.2',
                            'body' => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true]],
                        ],
                    ],
                ],
            ],
            // Slack reads these three characters as markup.
            'slack' => [
                'text' => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text),
                'unfurl_links' => false,
            ],
            default => [
                'event' => $event,
                'event_id' => $event_id,
                'site' => $site,
                'sent_at' => gmdate(DATE_ATOM),
                'summary' => $summary,
                'log_url' => self::log_url($data),
            ] + $data,
        };
        return [
            $channel === 'webhook' ? $config['webhook']['url'] : $config[$channel],
            $headers,
            wp_json_encode($content),
        ];
    }

    /**
     * Sends one alert or test message and returns delivered, unclear, missing, http_error, http_refused if WordPress does not
     * connect to the entered address, http_blocked, mail_<category>, one of the Telegram results that explain what is missing, or
     * http_<status>. $config is the configuration of all channels the events were chosen for, without it the one of today.
     */
    public static function deliver(
        string $event,
        array $data,
        string $batch,
        string $channel,
        ?array $config = null,
    ): string {
        if ($config === null && !isset(self::channels()[$channel])) {
            return 'missing';
        }
        $config ??= self::config();
        $summary = self::summary($event, $data, home_url('/'));
        if ($channel === 'email') {
            $affected = self::affected($batch);
            $reason = sprintf(
                /* translators: %s: address of the website. */
                __('This alert belongs to %s. It can be changed or turned off in the plugin in the “Alerts” tab.', 's-edv-mail'),
                MailTemplate::site(),
            );
            $lines = array_map(static fn(array $email): string => implode(' · ', $email), $affected);
            return self::send_mail(
                $config['email'],
                self::html($event, $data, $affected, $reason),
                $summary . "\n\n" . ($lines === [] ? '' : implode("\n", $lines) . "\n\n") . self::log_url($data) . "\n\n" . $reason,
            );
        }
        [$url, $headers, $body] = self::request($channel, $config, $summary, $event, $data, $batch);
        $response = wp_safe_remote_post($url, [
            'headers' => $headers,
            'body' => $body,
            'timeout' => 8,
            'redirection' => 0,
            'limit_response_size' => 512,
        ]);
        if (is_wp_error($response)) {
            return match (true) {
                $response->get_error_code() === 'http_request_not_executed' => 'http_blocked',
                Providers::sent_nothing($response) => 'http_error',
                // WordPress checks port and network of an address before it sends anything, and whether the name is known. The
                // addresses of Twilio and Telegram are fixed, so there only the name was not found.
                wp_http_validate_url($url) === false => in_array($channel, ['sms', 'telegram'], true)
                    ? 'http_error'
                    : 'http_refused',
                default => 'unclear',
            };
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status >= 200 && $status < 300) {
            return 'delivered';
        }
        // A gateway that gave up waiting does not know the result, and a second SMS would cost money.
        if ($status === 504 || ($channel === 'sms' && $status >= 500)) {
            return 'unclear';
        }
        return $channel === 'telegram'
            ? self::telegram_problem($status, (string) wp_remote_retrieve_body($response))
            : 'http_' . $status;
    }

    /**
     * Address of the log for an alert: the entry itself for a single event, the open failures for several. A test leads to
     * the whole list, and so do several emails that are not among the open failures: undeliverable ones, those with an unclear
     * result and those that went through the backup connection. The link names no period, because the list goes by the
     * time of creation, and behind a send limit an email can wait longer than a week.
     */
    private static function log_url(array $data): string
    {
        $first = (int) ($data['first_log_id'] ?? 0);
        $single = $first > 0 && $first === (int) $data['last_log_id'];
        $open = array_diff_key($data['categories'] ?? [], array_flip(['failover', 'bounce', ...Log::UNCLEAR]));
        $failures = $open !== [] ? '&status=open' : '';
        return admin_url('admin.php?page=s-edv-mail-log' . ($single ? '&entry=' . $first : $failures));
    }

    /**
     * The affected emails for the alert by email, each with time, reason, recipients and subject. Of many recipients it
     * names the first five. It only goes to the operator of the website. The services behind the other channels never get these
     * data. $batch is the JSON list of the events. If there are more emails than the log returns at once, the last entry is “…”.
     */
    private static function affected(string $batch): array
    {
        $ids = array_column((array) json_decode($batch, true), 'id');
        $emails = array_map(
            static fn(array $row): array => [
                // The background task has no access to the classes of the dashboard.
                get_date_from_gmt(Log::sent_time($row), Settings::date_format() . ' ' . Settings::time_format()),
                $row['failure'] === '' ? __('see the email log', 's-edv-mail') : Log::status_label($row['failure']),
                preg_replace('/^((?:[^,]+, ){5}).+$/', '$1…', $row['recipients']),
                $row['subject'] !== '' ? $row['subject'] : __('(no subject)', 's-edv-mail'),
            ],
            Log::brief($ids),
        );
        if (count($ids) > count($emails) && $emails !== []) {
            $emails[] = ['…'];
        }
        return $emails;
    }

    /**
     * The alert or the test alert as HTML. $affected is the list of affected(), $reason the sentence below.
     */
    private static function html(string $event, array $data, array $affected, string $reason): string
    {
        $button = [self::log_url($data), __('Open the email log', 's-edv-mail')];
        if ($event === 'test') {
            return MailTemplate::html(
                'good',
                __('The alert channel works', 's-edv-mail'),
                __('This is a test. Real alerts come to this address as well.', 's-edv-mail'),
                '',
                $button,
                $reason,
            );
        }
        $count = (int) $data['event_count'];
        $kinds = [];
        foreach ($data['categories'] as $category => $number) {
            $name = self::kind((string) $category);
            $kinds[$name] = ($kinds[$name] ?? 0) + (int) $number;
        }
        $list = '';
        foreach ($affected as $email) {
            $subject = array_pop($email);
            $list .=
                '<p style="margin:0 0 10px;padding:12px 14px;border-radius:10px;background:#f2f5f8;font-size:14px;line-height:1.5;color:#42546b"><strong style="color:#0b1f3a">' .
                esc_html($subject) .
                '</strong>' .
                implode('', array_map(static fn(string $part): string => '<br>' . esc_html($part), $email)) .
                "</p>\n";
        }
        // These emails have arrived or may have arrived, so nothing has to be sent again at once.
        $mild = array_diff(array_keys($data['categories']), ['failover', ...Log::UNCLEAR]) === [];
        return MailTemplate::html(
            $mild ? 'warning' : 'bad',
            sprintf(
                /* translators: %d: number of emails. */
                _n('%d email needs attention', '%d emails need attention', $count, 's-edv-mail'),
                $count,
            ),
            __('The email log shows what happened and what to do next.', 's-edv-mail'),
            MailTemplate::table(array_map('number_format_i18n', $kinds)) . ($list === '' ? '' : '<div style="margin:0 0 26px">' . $list . "</div>\n"),
            $button,
            $reason,
        );
    }

    /**
     * Name of a category of events.
     */
    private static function kind(string $category): string
    {
        return match ($category) {
            'bounce' => __('Undeliverable', 's-edv-mail'),
            'failover' => __('Sent through the backup connection', 's-edv-mail'),
            default => Log::status_label($category),
        };
    }

    /**
     * Text of an alert or a test message. An alert names the number of events by category, never an address or a subject.
     */
    private static function summary(string $event, array $data, string $site): string
    {
        if ($event === 'test') {
            return sprintf(
                /* translators: %s: address of the website. */
                __('S-EDV Mail test alert from %s. The alert channel works.', 's-edv-mail'),
                $site,
            );
        }
        $count = (int) $data['event_count'];
        $kinds = '';
        foreach ($data['categories'] as $category => $number) {
            $kinds .= ' ' . self::kind((string) $category) . ': ' . $number . '.';
        }
        return sprintf(
            /* translators: 1: address of the website, 2: number of emails. */
            _n('S-EDV Mail alert from %1$s: %2$d email needs attention.', 'S-EDV Mail alert from %1$s: %2$d emails need attention.', $count, 's-edv-mail'),
            $site,
            $count,
        ) . $kinds;
    }

    /**
     * Telegram answers with a short description. The usual reasons get their own explanation:
     * nobody has started the chat with the bot yet, the bot may not write there, or the token is wrong.
     */
    private static function telegram_problem(int $status, string $body): string
    {
        $answer = json_decode($body, true);
        $description = strtolower(is_array($answer) ? (string) ($answer['description'] ?? '') : '');
        return match (true) {
            $status === 401 || $status === 404 => 'telegram_token',
            $status === 400 && str_contains($description, 'chat not found') => 'telegram_start',
            $status === 403 => 'telegram_blocked',
            default => 'http_' . $status,
        };
    }

    /**
     * Sends the alert email directly, outside of wp_mail(), so it is neither queued nor logged. An alert through the main
     * connection may switch to the backup connection, because it often reports that the main connection fails. $text is for
     * mail programs without HTML.
     */
    private static function send_mail(array $config, string $html, string $text): string
    {
        Connections::load_mailer();
        $connections = Connections::all();
        $name = (string) ($config['connection'] ?? Connections::PRIMARY);
        if (!isset($connections[$name])) {
            return 'mail_missing';
        }
        $connection = $connections[$name];
        $mail = new Mailer(true);
        try {
            Connections::configure($mail);
            Connections::apply($mail, $connection, $name);
            $backup = $name === Connections::PRIMARY ? (string) Settings::get()['backup'] : '';
            $mail->s_edv_mail_backup = isset($connections[$backup])
                ? ['name' => $backup, 'connection' => $connections[$backup]]
                : [];
            $mail->CharSet = 'UTF-8';
            $mail->setFrom(
                $connection['from'] !== '' ? $connection['from'] : $mail->s_edv_mail_sender,
                MailTemplate::NAME,
                false,
            );
            $mail->addAddress($config['to']);
            $mail->Subject = __('S-EDV Mail alert', 's-edv-mail');
            $mail->isHTML(true);
            $mail->Body = $html;
            $mail->AltBody = $text;
            return $mail->send() ? 'delivered' : 'mail_error';
        } catch (\PHPMailer\PHPMailer\Exception $error) {
            $failure = $mail->s_edv_mail_failure($error->getMessage());
            return $failure === 'uncertain' ? 'unclear' : 'mail_' . str_replace('mail_', '', $failure);
        }
    }
}
