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

    private const FLAGS = ['webhook' => 1, 'slack' => 2, 'teams' => 4, 'discord' => 8, 'sms' => 16, 'email' => 32, 'telegram' => 64];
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
        $stored = get_option(self::OPTION, []);
        return is_array($stored) ? $stored : [];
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
        return $url !== '' && wp_parse_url($url, PHP_URL_SCHEME) === 'https' && (string) wp_parse_url($url, PHP_URL_HOST) !== '';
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
        if (is_array($sms) && preg_match(self::TWILIO_ACCOUNT, (string) ($sms['account'] ?? '')) && !empty($sms['token'])
            && preg_match(self::PHONE, (string) ($sms['from'] ?? ''))
            && preg_match(self::PHONE, (string) ($sms['to'] ?? ''))) {
            $available['sms'] = self::FLAGS['sms'];
        }
        $telegram = $config['telegram'] ?? [];
        if (is_array($telegram) && preg_match(self::TELEGRAM_TOKEN, (string) ($telegram['token'] ?? ''))
            && preg_match(self::TELEGRAM_CHAT, (string) ($telegram['chat'] ?? ''))) {
            $available['telegram'] = self::FLAGS['telegram'];
        }
        $email = $config['email'] ?? [];
        if (is_array($email) && is_email((string) ($email['to'] ?? '')) && self::can_mail((string) ($email['connection'] ?? Connections::PRIMARY))) {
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
        return $connection === null || is_email($connection['from'] !== '' ? $connection['from'] : (string) Settings::get()['from']) !== false;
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
        return __('The connection chosen for alert emails is missing or cannot be used. No alert emails are sent until you choose another one in the Alerts tab.', 's-edv-mail');
    }

    /**
     * Lets alert emails use the main connection from now on if they used this one, because it has become the main connection.
     */
    public static function follow_main(string $connection): void
    {
        $stored = self::stored();
        if (($stored['email']['connection'] ?? '') === $connection) {
            $stored['email']['connection'] = Connections::PRIMARY;
            update_option(self::OPTION, $stored, false);
        }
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
     * found, everything else is stored all the same. Only if secrets cannot be encrypted nothing is stored. The open alerts of
     * a channel are dropped when it gets another target or is removed, so nobody new receives the events of the past.
     * With $incomplete a channel may lack its access data, because a settings file came without it.
     */
    public static function save(array $input, bool $incomplete = false): array
    {
        if (Settings::sealing_problem() !== '') {
            return [Settings::sealing_problem()];
        }
        $errors = [];
        $stored = self::stored();
        $result = ['email' => self::entered_email($input, $stored, $errors)];
        foreach (self::WEBHOOKS as $name) {
            $result[$name] = self::entered_address($input, $name, (string) ($stored[$name] ?? ''), $errors);
        }
        $result['webhook'] = self::entered_webhook($input, $stored, $errors);
        $result['sms'] = self::entered_sms($input, $stored, $errors);
        $result['telegram'] = self::entered_telegram($input, $stored, $errors, $incomplete);
        foreach (self::drop_former($stored, $result) as $name) {
            $result[$name] = $stored[$name] ?? $result[$name];
            /* translators: %s: name of the alert channel. */
            $errors[] = sprintf(__('%s: the new target was not saved, because the database could not discard the open alerts of the previous one. Try again.', 's-edv-mail'), self::labels()[$name]);
        }
        update_option(self::OPTION, $result, false);

        $token_entered = Settings::secret($input['sms_token'] ?? '') !== '' && empty($input['sms_remove']);
        if (!$incomplete && ($token_entered || $result['sms']['account'] . $result['sms']['from'] . $result['sms']['to'] !== '') && !isset(self::channels()['sms'])) {
            $errors[] = __('SMS: account SID, auth token and both phone numbers in the format +491234567 are required.', 's-edv-mail');
        }
        return $errors;
    }

    /**
     * Who receives the alerts of a channel according to saved settings. New access data alone does not change it.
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
     * Drops the open alerts of all channels whose target differs between the two settings. If the database refuses it, all
     * alerts stay and these channels are returned.
     */
    public static function drop_former(array $before, array $after): array
    {
        $changed = Transfer::rehearsing() ? [] : array_filter(
            self::FLAGS,
            static fn(string $name): bool => self::target($name, $before) !== self::target($name, $after),
            ARRAY_FILTER_USE_KEY
        );
        if ($changed === []) {
            return [];
        }
        if (!Log::drop_pending(array_sum($changed))) {
            return array_keys($changed);
        }
        update_option(self::STATE, array_diff_key(self::state(), $changed), false);
        return [];
    }

    /**
     * The entered alert address and connection to store. An invalid address keeps the saved one. A missing
     * connection is reported and not replaced by another one.
     */
    private static function entered_email(array $input, array $stored, array &$errors): array
    {
        $to = Settings::clean_line($input['email_to'] ?? '');
        if ($to !== '' && !is_email($to)) {
            $errors[] = preg_match('/[,;\s]/', $to)
                ? __('Enter only one alert address. For several people, use the address of a group or a distribution list.', 's-edv-mail')
                : __('The alert address is not a valid email address.', 's-edv-mail');
            $to = (string) ($stored['email']['to'] ?? '');
        }
        $connection = sanitize_key((string) ($input['email_connection'] ?? '')) ?: Connections::PRIMARY;
        if ($to !== '' && !isset((Connections::all() + Connections::stored())[$connection])) {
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
        $moved = $previous !== '' && $url !== '' && Vault::unlock($previous) !== Vault::unlock($url);
        if ($moved && $sealed !== '' && !$valid) {
            $errors[] = __('The address of the webhook has changed. The saved token was removed. Enter it again if the new address needs one.', 's-edv-mail');
        }
        if ($token !== '' && !$valid) {
            $errors[] = __('The webhook token contains characters that are not allowed in a bearer token.', 's-edv-mail');
        }
        return ['url' => $url, 'token' => match (true) {
            $url === '' || !empty($input['webhook_token_remove']) => '',
            $valid => Vault::lock($token),
            $moved => '',
            default => $sealed,
        }];
    }

    /**
     * The entered data for alerts by SMS to store. An invalid value keeps the saved one.
     */
    private static function entered_sms(array $input, array $stored, array &$errors): array
    {
        if (!empty($input['sms_remove'])) {
            return ['account' => '', 'token' => '', 'from' => '', 'to' => ''];
        }
        $token = Settings::secret($input['sms_token'] ?? '');
        $sms = ['token' => $token !== '' ? Vault::lock($token) : (string) ($stored['sms']['token'] ?? '')];
        foreach ([
            'account' => [self::TWILIO_ACCOUNT, __('SMS: the account SID begins with AC, followed by 32 letters and digits. The previous value was kept.', 's-edv-mail')],
            'from' => [self::PHONE, __('SMS: the sender number needs the format +491234567. The previous value was kept.', 's-edv-mail')],
            'to' => [self::PHONE, __('SMS: the recipient number needs the format +491234567. The previous value was kept.', 's-edv-mail')],
        ] as $field => [$format, $problem]) {
            $value = Settings::clean_line($input['sms_' . $field] ?? '');
            if ($value !== '' && preg_match($format, $value) !== 1) {
                $errors[] = $problem;
                $value = (string) ($stored['sms'][$field] ?? '');
            }
            $sms[$field] = $value;
        }
        return $sms;
    }

    /**
     * The entered data for alerts by Telegram to store. An invalid value keeps the saved one.
     */
    private static function entered_telegram(array $input, array $stored, array &$errors, bool $incomplete): array
    {
        if (!empty($input['telegram_remove'])) {
            return ['token' => '', 'chat' => ''];
        }
        $telegram = ['token' => (string) ($stored['telegram']['token'] ?? ''), 'chat' => (string) ($stored['telegram']['chat'] ?? '')];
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
        return max(0, (int) apply_filters('s_edv_mail_alert_interval', self::INTERVALS[$channel] ?? self::INTERVAL, $channel));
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
        $taken = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $wpdb->options, self::LOCK, $owner
        ));
        if (!$taken) {
            $taken = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value < %s',
                $wpdb->options, $owner, self::LOCK, (string) (time() - 10 * MINUTE_IN_SECONDS)
            ));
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes only the lock of this run.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, $owner));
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
            $pause = $failures > 0
                ? min(self::MAX_BACKOFF, 2 ** min(6, $failures)) * MINUTE_IN_SECONDS
                : self::interval($name) * MINUTE_IN_SECONDS;
            // A time far in the future comes from a wrong clock and does not count.
            if (abs(time() - (int) ($previous['time'] ?? 0)) < $pause) {
                continue;
            }
            $rows = Log::pending($flag);
            if (!$rows) {
                continue;
            }
            $ids = array_map('intval', array_column($rows, 'id'));
            $categories = array_count_values(array_column($rows, 'failure'));
            $target = self::target($name, self::stored());
            if (!self::remember($name, 'unclear', 0)) {
                continue;
            }
            $result = !Log::mark_notified($ids, $flag) ? 'database_error' : self::deliver('failure', [
                'first_log_id' => reset($ids),
                'last_log_id' => end($ids),
                'failed_count' => count($ids) - ($categories['failover'] ?? 0),
                'event_count' => count($ids),
                'categories' => $categories,
            ], wp_json_encode($rows), $name);
            $done = in_array($result, ['delivered', 'unclear'], true);
            if (!$done) {
                // Somebody may have changed the target meanwhile. The new one does not get the events of the past.
                wp_cache_delete(self::OPTION, 'options');
                if (self::target($name, self::stored()) !== $target) {
                    continue;
                }
                Log::mark_waiting($ids, $flag);
            }
            self::remember($name, $result, $done ? 0 : $failures + 1);
        }
    }

    /**
     * Stores time, result and number of failures in a row of a channel. The result of its test stays. Returns false if the
     * database did not take it.
     */
    private static function remember(string $channel, string $result, int $failures): bool
    {
        $state = self::state();
        $entry = ['time' => time(), 'result' => $result, 'failures' => $failures] + (array) ($state[$channel] ?? []);
        $state[$channel] = $entry;
        update_option(self::STATE, $state, false);
        return (self::state()[$channel] ?? null) == $entry;
    }

    /**
     * Time, result and number of failures in a row of the last alert, by channel.
     */
    public static function state(): array
    {
        $state = get_option(self::STATE, []);
        return is_array($state) ? $state : [];
    }

    /**
     * Sends a test message. Its result is kept apart from the alerts, so a test never changes their pauses.
     */
    public static function test(string $channel): string
    {
        $result = self::deliver('test', [], '', $channel);
        if (isset(self::channels()[$channel])) {
            $state = self::state();
            $state[$channel] = ['test' => ['time' => time(), 'result' => $result]] + (array) ($state[$channel] ?? []);
            update_option(self::STATE, $state, false);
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
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $latest['time']) . ' · '
            /* translators: %s: result of the test alert. */
            . ($tested ? sprintf(__('Test alert: %s', 's-edv-mail'), $label) : $label);
    }

    /**
     * Explains the result of an alert. A refused alert email gets the category of its failure, a result with an HTTP status
     * code a text for that code.
     */
    public static function result_label(string $result): string
    {
        if (str_starts_with($result, 'mail_') && !in_array($result, ['mail_error', 'mail_missing'], true)) {
            /* translators: %s: reason, for example “Sign-in failed”. */
            return sprintf(__('The alert email could not be sent: %s', 's-edv-mail'), Log::status_label(substr($result, 5)));
        }
        return match ($result) {
            'delivered' => __('Accepted by the receiving service.', 's-edv-mail'),
            'unclear' => __('It is unclear whether the receiving service took the alert. It is not repeated, so that it does not arrive twice. The events are in the email log.', 's-edv-mail'),
            'http_error' => __('The receiving service could not be reached. Check the address and whether the web server may open HTTPS connections.', 's-edv-mail'),
            'http_blocked' => __('This website blocks connections to this service. Check WP_HTTP_BLOCK_EXTERNAL in wp-config.php and plugins that restrict connections.', 's-edv-mail'),
            'mail_error' => __('The alert email could not be sent.', 's-edv-mail'),
            'mail_missing' => self::missing_connection(),
            'database_error' => __('The alert was not sent, because the database could not note it. It is tried again later.', 's-edv-mail'),
            'missing' => __('The channel is not completely configured.', 's-edv-mail'),
            'telegram_start' => __('Telegram does not deliver to this chat yet. Open the chat with your bot in Telegram and tap “Start” or send it any message. For a group, add the bot to the group first. Then send the test again. If it still fails, check the chat ID.', 's-edv-mail'),
            'telegram_blocked' => __('The bot may not write to this chat. Unblock the bot in Telegram or tap “Start” in the chat with it. In a group or channel, add the bot again and allow it to write. Then send the test again.', 's-edv-mail'),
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
            in_array($status, [401, 403], true) => __('The receiving service refused the access data (status %d). Check the address, the token or the account data of this channel.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            in_array($status, [404, 410], true) => __('The receiving service does not know this address or account (status %d). Check the saved data or create a new webhook.', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            $status === 429 => __('The receiving service accepts no more messages at the moment (status %d).', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            $status >= 500 => __('The receiving service reports a problem of its own (status %d).', 's-edv-mail'),
            /* translators: %d: HTTP status code. */
            default => __('The receiving service answered with status %d.', 's-edv-mail'),
        };
        return sprintf($text, $status);
    }

    /**
     * Sends one alert or test message and returns delivered, unclear, missing, http_error, http_blocked, mail_<category>, one
     * of the Telegram results that explain what is missing, or http_<status>.
     */
    public static function deliver(string $event, array $data, string $batch, string $channel): string
    {
        if (!isset(self::channels()[$channel])) {
            return 'missing';
        }
        $config = self::config();
        $site = home_url('/');
        $summary = self::summary($event, $data, $site);
        if ($channel === 'email') {
            return self::send_mail($config['email'], $summary . "\n\n" . self::log_url($data));
        }
        // An SMS names the log numbers only, a link would make it longer and more expensive.
        $text = $channel === 'sms' ? $summary : $summary . "\n\n" . self::log_url($data);

        if ($channel === 'sms') {
            $sms = $config['sms'];
            $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sms['account']) . '/Messages.json';
            $headers = [
                'Content-Type' => 'application/x-www-form-urlencoded',
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic authentication.
                'Authorization' => 'Basic ' . base64_encode($sms['account'] . ':' . $sms['token']),
            ];
            $body = http_build_query(['To' => $sms['to'], 'From' => $sms['from'], 'Body' => $text], '', '&');
        } elseif ($channel === 'telegram') {
            $url = 'https://api.telegram.org/bot' . $config['telegram']['token'] . '/sendMessage';
            $headers = ['Content-Type' => 'application/json'];
            $body = wp_json_encode(['chat_id' => $config['telegram']['chat'], 'text' => $text, 'link_preview_options' => ['is_disabled' => true]]);
        } else {
            $url = $channel === 'webhook' ? $config['webhook']['url'] : $config[$channel];
            $event_id = hash('sha256', $site . '|' . $event . '|' . $channel . '|' . ($batch !== '' ? $batch : wp_generate_uuid4()));
            $headers = ['Content-Type' => 'application/json', 'Idempotency-Key' => $event_id];
            $token = $channel === 'webhook' ? (string) ($config['webhook']['token'] ?? '') : '';
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer ' . $token;
            }
            $body = wp_json_encode(match ($channel) {
                'discord' => ['content' => $text, 'allowed_mentions' => ['parse' => []]],
                'teams' => ['type' => 'message', 'attachments' => [[
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'content' => [
                        'type' => 'AdaptiveCard',
                        'version' => '1.2',
                        'body' => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true]],
                    ],
                ]]],
                // Slack reads these three characters as markup.
                'slack' => ['text' => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text)],
                default => ['event' => $event, 'event_id' => $event_id, 'site' => $site, 'sent_at' => gmdate(DATE_ATOM), 'summary' => $summary, 'log_url' => self::log_url($data)] + $data,
            });
        }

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
                // WordPress refuses an address whose name cannot be found before it sends anything.
                Providers::sent_nothing($response) || wp_http_validate_url($url) === false => 'http_error',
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
        return $channel === 'telegram' ? self::telegram_problem($status, (string) wp_remote_retrieve_body($response)) : 'http_' . $status;
    }

    /**
     * Address of the log for an alert: the entry itself for a single event, otherwise the list without a filter.
     */
    private static function log_url(array $data): string
    {
        $first = (int) ($data['first_log_id'] ?? 0);
        $single = $first > 0 && $first === (int) $data['last_log_id'];
        return admin_url('admin.php?page=s-edv-mail-log' . ($single ? '&entry=' . $first : ''));
    }

    /**
     * Text of an alert or a test message. An alert names the number of events by category, never an address or a subject.
     */
    private static function summary(string $event, array $data, string $site): string
    {
        if ($event === 'test') {
            /* translators: %s: address of the website. */
            return sprintf(__('Mail by Schönfelder EDV test alert from %s. The alert channel works.', 's-edv-mail'), $site);
        }
        $count = (int) $data['event_count'];
        $kinds = '';
        foreach ($data['categories'] as $category => $number) {
            $kinds .= ' ' . match ($category) {
                'bounce' => __('Undeliverable', 's-edv-mail'),
                'failover' => __('Sent through the backup connection', 's-edv-mail'),
                default => Log::status_label((string) $category),
            } . ': ' . $number . '.';
        }
        return sprintf(
            /* translators: 1: address of the website, 2: number of events, 3: first log number, 4: last log number. */
            _n(
                'Mail by Schönfelder EDV alert from %1$s: %2$d email event needs attention (log %3$d to %4$d).',
                'Mail by Schönfelder EDV alert from %1$s: %2$d email events need attention (log %3$d to %4$d).',
                $count,
                's-edv-mail'
            ),
            $site,
            $count,
            (int) $data['first_log_id'],
            (int) $data['last_log_id']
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
     * Sends the alert email directly, outside of wp_mail(), so it is neither queued nor logged.
     */
    private static function send_mail(array $config, string $text): string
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
            $mail->s_edv_mail_backup = [];
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($connection['from'] !== '' ? $connection['from'] : $mail->s_edv_mail_sender, 'Mail by Schönfelder EDV', false);
            $mail->addAddress($config['to']);
            $mail->Subject = __('Mail by Schönfelder EDV alert', 's-edv-mail');
            $mail->Body = $text;
            return $mail->send() ? 'delivered' : 'mail_error';
        } catch (\PHPMailer\PHPMailer\Exception $error) {
            $failure = $mail->s_edv_mail_failure($error->getMessage());
            return $failure === 'uncertain' ? 'unclear' : 'mail_' . str_replace('mail_', '', $failure);
        }
    }
}
