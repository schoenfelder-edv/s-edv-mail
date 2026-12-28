<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Connects the main connection to a Google or Microsoft account and renews its access token.
 */
final class OAuthFlow
{
    public const FAILURE = 'OAuth token request failed.';
    public const COOKIE = 's_edv_mail_oauth';

    private const STATE = 's_edv_mail_oauth_';
    private const CACHE = 's_edv_mail_token';
    private const REFUSED = 's_edv_mail_token_refused';
    private const OUTAGE = 'outage ';
    private const LIFETIME = 10 * MINUTE_IN_SECONDS;
    private const SCOPES = [
        'google' => 'https://mail.google.com/',
        'microsoft' => 'offline_access https://outlook.office.com/SMTP.Send',
    ];

    /**
     * True if the provider could not be reached or was busy when it was last asked.
     */
    private static bool $outage = false;

    /**
     * Registers the address to which Google or Microsoft returns after the sign-in.
     */
    public static function register(): void
    {
        add_action('rest_api_init', static function (): void {
            register_rest_route(REST_NAMESPACE, '/oauth', [
                'methods' => 'GET',
                // The request is authorised by the single-use state value and the browser cookie, both checked in pending().
                'permission_callback' => '__return_true',
                'callback' => [self::class, 'callback'],
                'args' => [
                    'state' => ['type' => 'string'],
                    'code' => ['type' => 'string'],
                    'error' => ['type' => 'string'],
                ],
            ]);
        });
    }

    /**
     * Address to which the provider returns after the sign-in. It has to be registered there.
     */
    public static function redirect_uri(): string
    {
        return rest_url(REST_NAMESPACE . '/oauth');
    }

    /**
     * Sign-in pages of the providers, to which the dashboard may redirect.
     */
    public static function hosts(): array
    {
        return ['accounts.google.com', 'login.microsoftonline.com'];
    }

    /**
     * Message for a sign-in that is unknown, used up or too old.
     */
    public static function expired(): string
    {
        return __('This sign-in link is no longer valid. Start the connection again from the settings.', 's-edv-mail');
    }

    /**
     * True if the dashboard and the website answer under different host names. The provider returns to the
     * address of the website, the cookie that ties the sign-in to the browser belongs to the dashboard.
     */
    private static function split_hosts(): bool
    {
        return strtolower((string) wp_parse_url(admin_url(), PHP_URL_HOST)) !==
            strtolower((string) wp_parse_url(self::redirect_uri(), PHP_URL_HOST));
    }

    /**
     * Address of the provider for a step of the sign-in. $kind is authorize or token.
     */
    private static function endpoint(array $config, string $kind): string
    {
        if ($config['provider'] === 'google') {
            return $kind === 'authorize'
                ? 'https://accounts.google.com/o/oauth2/v2/auth'
                : 'https://oauth2.googleapis.com/token';
        }
        return 'https://login.microsoftonline.com/' . rawurlencode($config['tenant']) . '/oauth2/v2.0/' . $kind;
    }

    /**
     * Starts a sign-in for the saved client data. With $turn_on sending is turned on once the account is connected.
     * Returns the address of the provider and the value for the cookie that ties the sign-in to this browser, or an empty
     * array.
     */
    public static function start(bool $turn_on = false): array
    {
        $config = Settings::oauth(false);
        if ($config === []) {
            return [];
        }
        $state = bin2hex(random_bytes(32));
        $browser = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        set_transient(
            self::STATE . hash('sha256', $state),
            [
                'user' => get_current_user_id(),
                'browser' => hash('sha256', $browser),
                'account' => self::fingerprint($config),
                'verifier' => Vault::lock($verifier),
                'turn_on' => $turn_on,
            ],
            self::LIFETIME,
        );
        $params = [
            'client_id' => $config['client_id'],
            'redirect_uri' => self::redirect_uri(),
            'response_type' => 'code',
            'scope' => self::SCOPES[$config['provider']],
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        $params +=
            $config['provider'] === 'google'
                ? ['access_type' => 'offline', 'prompt' => 'consent']
                : ['response_mode' => 'query'];
        return [
            'url' => self::endpoint($config, 'authorize') . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            'browser' => $browser,
        ];
    }

    /**
     * Stores the value from start() in the browser that began the sign-in.
     */
    public static function bind_browser(string $browser): void
    {
        setcookie(self::COOKIE, $browser, [
            'expires' => time() + self::LIFETIME,
            'path' => (self::split_hosts() ? ADMIN_COOKIE_PATH : COOKIEPATH) ?: '/',
            'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * The started sign-in that belongs to this state, together with the account data, or an empty array. It is only
     * completed in the browser that started it, for the account data it was started with, and while the person who started
     * it may still manage the plugin. The state is used up with this call.
     */
    private static function pending(string $state): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $state)) {
            return [];
        }
        $key = self::STATE . hash('sha256', $state);
        $pending = get_transient($key);
        if (!is_array($pending)) {
            return [];
        }
        $browser =
            isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE])
                ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE]))
                : '';
        $config = Settings::oauth(false);
        if (
            $browser === '' ||
            !hash_equals((string) ($pending['browser'] ?? ''), hash('sha256', $browser)) ||
            $config === [] ||
            !hash_equals((string) ($pending['account'] ?? ''), self::fingerprint($config)) ||
            !user_can((int) ($pending['user'] ?? 0), Settings::capability())
        ) {
            return [];
        }
        // The state is used up only by the browser that started the sign-in, and only once.
        if (!delete_transient($key)) {
            return [];
        }
        return $pending + ['config' => $config];
    }

    /**
     * Completes the sign-in and redirects to the next step of the setup. Returns an error object if the sign-in is not valid.
     */
    public static function callback(\WP_REST_Request $request)
    {
        $state = (string) $request->get_param('state');
        $code = (string) $request->get_param('code');
        $error = sanitize_key((string) $request->get_param('error'));
        if (!isset($_COOKIE[self::COOKIE]) && self::split_hosts() && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            // The cookie is only sent to the dashboard. The browser goes there once and the sign-in is completed there.
            Flash::show_on(
                add_query_arg(
                    [
                        'action' => 's_edv_mail_oauth_return',
                        'state' => $state,
                        'code' => rawurlencode($code),
                        'error' => $error !== '' ? $error : false,
                    ],
                    admin_url('admin-post.php'),
                ),
            );
        }
        $step = self::complete($state, $code, $error);
        if ($step === '') {
            return new \WP_Error('s_edv_mail_oauth_state', self::expired(), ['status' => 400]);
        }
        Flash::show_on(admin_url('admin.php?page=s-edv-mail-setup&step=' . $step));
    }

    /**
     * Exchanges the code of the provider for the tokens of the account, turns sending on if the sign-in was started for it, and
     * tells the person who started it how it ended. Emails that waited because of a refused sign-in are due again at once.
     * Returns the step of the setup that follows: test if the account is connected and sending is on, otherwise sender. Empty
     * if the sign-in is unknown, used up or belongs to another browser.
     */
    public static function complete(string $state, string $code, string $error = ''): string
    {
        $pending = self::pending($state);
        if ($pending === []) {
            return '';
        }

        $config = $pending['config'];
        $data =
            $code !== ''
                ? self::request($config, [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => self::redirect_uri(),
                    'code_verifier' => Vault::unlock((string) $pending['verifier']),
                ])
                : [];
        $connected = is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '';
        $stored = $connected && Settings::update(['oauth_refresh_token' => Vault::lock($data['refresh_token'])]);
        if ($stored) {
            delete_transient(self::REFUSED);
            self::remember($config, $data);
            if (!empty($pending['turn_on']) && Settings::ready()) {
                Settings::update(['enabled' => true]);
            }
            Queue::retry_now([Connections::PRIMARY]);
        }
        $sending = $stored && Settings::enabled();
        Flash::add(
            (int) $pending['user'],
            $stored ? 'success' : 'error',
            match (true) {
                $connected && !$stored => Settings::not_stored(),
                $sending => __('The account is connected and sending is on. Now send a test email.', 's-edv-mail'),
                $connected => __('The account is connected. Turn on sending and send a test email.', 's-edv-mail'),
                $code === '' && $error === 'access_denied' => __('The sign-in was cancelled, or this account is not permitted to allow the app. Start it again and agree to the access. In a company account an administrator may have to allow the app first.', 's-edv-mail'),
                self::outage() => __('The provider could not be reached or was busy. Connect the account again in a few minutes. If it keeps failing, ask your hosting provider whether the website may open outgoing HTTPS connections.', 's-edv-mail'),
                default => __('The provider did not confirm the connection. Check client ID, client secret and the redirect address.', 's-edv-mail'),
            },
        );
        return $sending ? 'test' : 'sender';
    }

    /**
     * Forgets the connected account and turns sending off. False if the database refused it.
     */
    public static function disconnect(): bool
    {
        self::forget();
        return Settings::update(['oauth_refresh_token' => '', 'enabled' => false]);
    }

    /**
     * Removes the cached access token and the note about a refusal. Called whenever the account is disconnected or changed.
     */
    public static function forget(): void
    {
        if (Transfer::rehearsing()) {
            return;
        }
        delete_transient(self::CACHE);
        delete_transient(self::REFUSED);
    }

    /**
     * Returns a valid access token or an empty string. Without a cached one the provider is asked, and the new token and a
     * renewed refresh token are stored. After a refusal or an outage the provider is not asked again for a minute.
     */
    public static function access_token(array $config): string
    {
        self::$outage = false;
        $account = self::fingerprint($config);
        $cache = get_transient(self::CACHE);
        $cached =
            is_array($cache) && hash_equals($account, (string) ($cache['account'] ?? ''))
                ? Vault::unlock((string) ($cache['token'] ?? ''))
                : '';
        if ($cached !== '') {
            return $cached;
        }
        // After a refusal the provider is not asked again for every single email.
        $refused = get_transient(self::REFUSED);
        if ($refused === $account || $refused === self::OUTAGE . $account) {
            self::$outage = $refused !== $account;
            return '';
        }
        $params = ['grant_type' => 'refresh_token', 'refresh_token' => $config['refresh_token']];
        if ($config['provider'] === 'microsoft') {
            $params['scope'] = self::SCOPES['microsoft'];
        }
        $data = self::request($config, $params);
        $token = self::remember($config, $data);
        if ($token === '') {
            set_transient(self::REFUSED, (self::$outage ? self::OUTAGE : '') . $account, MINUTE_IN_SECONDS);
        }
        $renewed = $data['refresh_token'] ?? '';
        if ($token !== '' && is_string($renewed) && $renewed !== '' && $renewed !== $config['refresh_token']) {
            self::renew($config, $renewed);
        }
        return $token;
    }

    /**
     * True if the last sign-in failed only because the provider could not be reached or was busy. Asking clears the answer, so
     * it counts for one attempt.
     */
    public static function outage(): bool
    {
        $outage = self::$outage;
        self::$outage = false;
        return $outage;
    }

    /**
     * Stores a renewed refresh token, unless somebody disconnected or changed the account since this request began.
     */
    private static function renew(array $config, string $token): void
    {
        // The provider may no longer accept the former one, so a refusal of the database gets a second try.
        for ($try = 0; $try < 2; $try++) {
            wp_cache_delete(Settings::OPTION, 'options');
            wp_cache_delete('alloptions', 'options');
            $current = Settings::oauth();
            if (
                ($current['refresh_token'] ?? '') !== $config['refresh_token'] ||
                self::fingerprint($current) !== self::fingerprint($config)
            ) {
                break;
            }
            $valid = static fn(array $stored): bool => Vault::unlock(
                (string) ($stored['oauth_refresh_token'] ?? ''),
            ) === $config['refresh_token'];
            if (Settings::exchange(['oauth_refresh_token' => Vault::lock($token)], $valid)) {
                return;
            }
        }
        self::forget();
    }

    /**
     * Identifies the account a state value or the cached token belongs to.
     */
    private static function fingerprint(array $config): string
    {
        return substr(
            hash(
                'sha256',
                implode('|', [$config['provider'], $config['client_id'], $config['tenant'], $config['username']]),
            ),
            0,
            32,
        );
    }

    /**
     * Stores the access token encrypted until two minutes before it expires. Returns the token, or an empty string if
     * the answer has no usable one.
     */
    private static function remember(array $config, array $data): string
    {
        $token = $data['access_token'] ?? '';
        if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            return '';
        }
        $lifetime = min(3600, (int) ($data['expires_in'] ?? 0)) - 120;
        if ($lifetime > 0) {
            set_transient(
                self::CACHE,
                ['account' => self::fingerprint($config), 'token' => Vault::lock($token)],
                $lifetime,
            );
        }
        return $token;
    }

    /**
     * Asks the provider for tokens. Returns an empty array if the request fails or is refused.
     */
    private static function request(array $config, array $params): array
    {
        $response = wp_safe_remote_post(self::endpoint($config, 'token'), [
            'body' => $params + ['client_id' => $config['client_id'], 'client_secret' => $config['client_secret']],
            'timeout' => 10,
            'redirection' => 0,
            'limit_response_size' => 32768,
        ]);
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        self::$outage = $status === 0 || $status === 429 || $status >= 500;
        if ($status !== 200) {
            return [];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : [];
    }
}
