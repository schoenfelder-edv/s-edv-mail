<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use PHPMailer\PHPMailer\PHPMailer;

defined('ABSPATH') || exit;

/**
 * The main connection, the additional connections with their backup, and the rules that choose between them.
 */
final class Connections
{
    public const OPTION = 's_edv_mail_connections';
    public const PRIMARY = 'primary';

    /**
     * Fields of an additional connection that are stored encrypted.
     */
    public const SECRETS = ['password', 'api_key', 'api_secret'];

    public const MAX_CONNECTIONS = 20;

    /**
     * What the last change of the main connection did, for the notice: its name, the name of the former one if it was kept,
     * whether the backup connection was turned off, and the number of rules that lead to the main connection.
     */
    public static array $promoted = [];

    /**
     * Rules the last save() has stored although they cannot match at the moment, each with its reason.
     */
    public static array $hints = [];

    /**
     * Entries of the new connection the last save() or add_backup() refused, to fill the form again. Never holds a password or
     * key.
     */
    public static array $rejected = [];
    private static array $sources = [];
    private const MAX_ROUTES = 50;
    private const MAX_PATTERN = 200;
    private const REFILL = [
        'label',
        'mailer',
        'host',
        'port',
        'encryption',
        'auth',
        'username',
        'from',
        'api_domain',
        'api_region',
        'backup',
    ];

    /**
     * The additional connections as they are saved, with encrypted secrets.
     */
    public static function stored(): array
    {
        $items = Settings::current(self::OPTION);
        return is_array($items) ? $items : [];
    }

    /**
     * Additional connections from the settings and from the s_edv_mail_connections filter.
     */
    public static function named(): array
    {
        $valid = [];
        foreach (self::stored() as $key => $item) {
            if (is_array($item)) {
                foreach (self::SECRETS as $secret) {
                    $item[$secret] = Vault::unlock((string) ($item[$secret] ?? ''));
                }
                $valid[$key] = self::normalize($key, $item);
            }
        }
        foreach ((array) apply_filters('s_edv_mail_connections', [], get_current_blog_id()) as $key => $item) {
            $valid[$key] = is_array($item) ? self::normalize($key, $item) : null;
            // Connections in code come from the operator of the server, they may lead into the own network.
            if ($valid[$key] !== null) {
                $valid[$key]['operator'] = true;
            }
        }
        return array_filter($valid);
    }

    /**
     * All usable connections by key with their decrypted sign-in details. The main connection comes first and is always
     * included, even if it is not completely set up.
     */
    public static function all(): array
    {
        $settings = Settings::get();
        $mailer = Settings::mailer();
        $oauth = $mailer === Settings::SMTP ? Settings::oauth() : [];
        return [
            self::PRIMARY => [
                'label' => __('Main connection', 's-edv-mail'),
                'mailer' => $mailer,
                'api' => $mailer === Settings::SMTP || $mailer === Settings::WEBSERVER ? [] : Settings::api(),
                'host' => $settings['host'],
                'port' => (int) $settings['port'],
                'encryption' => $settings['encryption'],
                'auth' => $settings['auth'] === 'none' ? 'none' : 'password',
                'username' => $settings['username'],
                'password' => $oauth === [] ? Settings::password() : '',
                'from' => '',
                'oauth' => $oauth,
            ],
        ] + self::named();
    }

    /**
     * Access data of all connections without their names, to find out which ones a save has changed.
     */
    public static function access(): array
    {
        return array_map(static fn(array $item): array => array_diff_key($item, ['label' => '']), self::all());
    }

    /**
     * Lets the queue try again at once with the connections whose sign-in details differs from $before. False if the
     * database refused it.
     */
    public static function retry_changed(array $before): bool
    {
        $now = self::access();
        return Queue::retry_now(
            array_filter(array_keys($now), static fn($key): bool => $now[$key] !== ($before[$key] ?? null)),
        );
    }

    /**
     * Names of the connections from all() by key. A name that several connections have is followed by the key.
     */
    public static function labels(): array
    {
        $labels = array_map(static fn(array $item): string => $item['label'], self::all());
        $counts = array_count_values($labels);
        foreach ($labels as $key => $label) {
            if ($key !== self::PRIMARY && $counts[$label] > 1) {
                $labels[$key] = $label . ' (' . $key . ')';
            }
        }
        return $labels;
    }

    /**
     * Connections for the lists of the forms. A stored one that cannot be used at the moment stays in the list,
     * so saving the form does not drop it.
     */
    public static function choices(): array
    {
        $choices = self::labels();
        foreach (self::stored() as $key => $item) {
            if (is_array($item) && !isset($choices[$key])) {
                $choices[$key] = sprintf(
                    /* translators: %s: name of a connection. */
                    __('%s (not usable, check the sign-in details)', 's-edv-mail'),
                    (string) ($item['label'] ?? $key),
                );
            }
        }
        return $choices;
    }

    /**
     * What stops or changes when a stored connection is deleted, as sentences.
     */
    public static function dependents(string $key): array
    {
        $settings = Settings::get();
        $rules = count(
            array_filter(
                (array) $settings['routes'],
                static fn($rule): bool => is_array($rule) && ($rule['connection'] ?? '') === $key,
            ),
        );
        return array_values(
            array_filter([
                $settings['backup'] === $key
                    ? __('It is the backup connection. Without it, a failed email is not sent another way.', 's-edv-mail')
                    : '',
                $rules > 0
                    ? sprintf(
                        /* translators: %s: number of rules. */
                        _n('%s routing rule leads to it and is deleted too.', '%s routing rules lead to it and are deleted too.', $rules, 's-edv-mail'),
                        number_format_i18n($rules),
                    )
                    : '',
                (Alerts::config()['email']['connection'] ?? '') === $key
                    ? __('The alert emails use it and no longer arrive until another connection is chosen.', 's-edv-mail')
                    : '',
            ]),
        );
    }

    /**
     * Brings a connection into the form of all(). Returns null if its data is incomplete or not valid, or if its
     * password would travel unencrypted to another server.
     */
    private static function normalize($key, array $item): ?array
    {
        $mailer = is_string($item['mailer'] ?? null) ? $item['mailer'] : Settings::SMTP;
        $from = Settings::clean_line($item['from'] ?? '');
        if (
            !is_string($key) ||
            $key === self::PRIMARY ||
            sanitize_key($key) !== $key ||
            ($from !== '' && !is_email($from))
        ) {
            return null;
        }
        $label = sanitize_text_field((string) ($item['label'] ?? ''));
        $base = ['label' => $label !== '' ? $label : $key, 'mailer' => $mailer, 'from' => $from, 'oauth' => []];
        if ($mailer === Settings::WEBSERVER) {
            return $base + [
                'api' => [],
                'host' => '',
                'port' => 0,
                'encryption' => 'none',
                'auth' => 'none',
                'username' => '',
                'password' => '',
            ];
        }
        if (Providers::known($mailer)) {
            $api = [
                'provider' => $mailer,
                'key' => is_string($item['api_key'] ?? null) ? $item['api_key'] : '',
                'secret' => is_string($item['api_secret'] ?? null) ? $item['api_secret'] : '',
                'region' => Settings::clean_line($item['api_region'] ?? ''),
                'domain' => strtolower(Settings::clean_line($item['api_domain'] ?? '')),
            ];
            return Providers::complete($api)
                ? $base + [
                        'api' => $api,
                        'host' => '',
                        'port' => 0,
                        'encryption' => 'tls',
                        'auth' => 'none',
                        'username' => '',
                        'password' => '',
                    ]
                : null;
        }

        $host = strtolower(Settings::clean_line($item['host'] ?? ''));
        $port = filter_var($item['port'] ?? 587, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $encryption = $item['encryption'] ?? 'tls';
        $auth = $item['auth'] ?? 'password';
        $username = Settings::clean_line($item['username'] ?? '');
        $password = is_string($item['password'] ?? null) ? $item['password'] : '';
        if (
            $mailer !== Settings::SMTP ||
            !Host::valid($host) ||
            $port === false ||
            !in_array($encryption, Settings::ENCRYPTION, true) ||
            !in_array($auth, ['password', 'none'], true) ||
            ($auth === 'password' && ($username === '' || $password === '')) ||
            ($auth === 'password' && $encryption === 'none' && !Host::loopback($host))
        ) {
            return null;
        }
        return $base + [
            'api' => [],
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'auth' => $auth,
            'username' => $username,
            'password' => $auth === 'password' ? $password : '',
        ];
    }

    /**
     * Stores additional connections, the backup connection and the routing rules, and lets the queue try
     * again at once with a connection that was changed.
     * Returns the list of problems found. Everything without a problem is stored all the same. Only if
     * secrets cannot be encrypted or the database refuses the change nothing is stored. What a saved rule lacks to match goes
     * to $hints. Without an entry for them the backup connection is turned off and the rules are deleted.
     * A new connection with the entry “backup” becomes the backup connection, whatever else is chosen. If it is refused, its
     * entries are in $rejected. A connection from a settings file may come without its password or key and stays unusable until
     * they are entered.
     */
    public static function save(array $input, bool $imported = false): array
    {
        $new = is_array($input['new'] ?? null) && self::filled($input['new']) ? $input['new'] : [];
        self::$rejected = self::refill($new);
        self::$hints = [];
        if (Settings::sealing_problem() !== '') {
            return [Settings::sealing_problem()];
        }
        $errors = [];
        $before = self::access();
        $stored = self::stored();
        $rows = is_array($input['connections'] ?? null) ? $input['connections'] : [];
        $result = [];
        foreach ($stored as $key => $item) {
            $row = $rows[$key] ?? null;
            if (!is_array($item) || (is_array($row) && !empty($row['delete']))) {
                continue;
            }
            $result[$key] = is_array($row) ? self::sanitize($row, $item, $errors, $imported) ?? $item : $item;
        }

        $added = $new !== [] ? self::add_entered($result, $new, $stored, $errors, $imported) : '';
        $done = Settings::together(static function () use (
            $result,
            $before,
            $stored,
            $added,
            $new,
            $input,
            &$errors,
        ): bool {
            if (!Settings::store(self::OPTION, $result)) {
                return false;
            }
            // A stored connection stays a valid target while its password cannot be read, for example after a change of the key.
            // So does one from code that is turned off at the moment. Only a connection that is deleted here takes its rules along.
            $targets = self::all() + $result + array_diff_key(self::referenced(), $stored);
            $backup =
                $added !== '' && !empty($new['backup'])
                    ? $added
                    : sanitize_key(Settings::clean_line($input['backup'] ?? ''));
            $routes = self::entered_routes(
                is_array($input['routes'] ?? null) ? $input['routes'] : [],
                $targets,
                $errors,
            );
            return Settings::update([
                'backup' => $backup !== self::PRIMARY && isset($targets[$backup]) ? $backup : '',
                'routes' => $routes,
            ]) && self::retry_changed($before);
        });
        return $done ? $errors : [...$errors, Settings::not_stored()];
    }

    /**
     * Stores passwords and keys that were entered again after a change of the encryption key, by the key of the connection, and
     * deletes the connections whose box is ticked. Everything else stays as it is. Returns the list of problems.
     */
    public static function renew(array $rows): array
    {
        if (Settings::sealing_problem() !== '') {
            return [Settings::sealing_problem()];
        }
        $before = self::access();
        $items = self::stored();
        $deleted = [];
        foreach (Vault::unreadable_secrets()['connections'] as $key => $names) {
            $row = (array) ($rows[$key] ?? []);
            if (!empty($row['delete'])) {
                $deleted[$key] = ['delete' => '1'];
                continue;
            }
            $items[$key] = Settings::resealed($row, $names) + $items[$key];
        }
        $problems = [];
        $done = Settings::together(static function () use ($items, $deleted, $before, &$problems): bool {
            if (!Settings::store(self::OPTION, $items) || !self::retry_changed($before)) {
                return false;
            }
            if ($deleted !== []) {
                $settings = Settings::get();
                $problems = self::save([
                    'connections' => $deleted,
                    'backup' => $settings['backup'],
                    // A rule without its connection would be reported as a problem.
                    'routes' => array_filter(
                        (array) $settings['routes'],
                        static fn($rule): bool => !isset($deleted[$rule['connection'] ?? '']),
                    ),
                ]);
            }
            return $problems === [];
        });
        return $done ? [] : ($problems ?: [Settings::not_stored()]);
    }

    /**
     * Adds one connection and makes it the backup connection. All others and the rules stay as they are. Returns its key, or an
     * empty string if it was refused. $errors then says why, and $rejected holds the entries.
     */
    public static function add_backup(array $row, array &$errors): string
    {
        self::$rejected = self::refill($row);
        if (Settings::sealing_problem() !== '') {
            $errors[] = Settings::sealing_problem();
            return '';
        }
        $before = self::access();
        $items = self::stored();
        $key = self::add_entered($items, $row, $items, $errors);
        if ($key === '') {
            return '';
        }
        $done = Settings::together(
            static fn(): bool => Settings::store(self::OPTION, $items) &&
                Settings::update(['backup' => $key]) &&
                self::retry_changed($before),
        );
        if (!$done) {
            $errors[] = Settings::not_stored();
            return '';
        }
        return $key;
    }

    /**
     * True if the form for a new connection was filled in. The box for the backup connection does not count, because the form
     * may tick it in advance.
     */
    private static function filled(array $new): bool
    {
        foreach (['label', 'host', 'username', 'password', 'from', 'api_key', 'api_secret', 'api_domain'] as $field) {
            if (Settings::clean_line($new[$field] ?? '') !== '') {
                return true;
            }
        }
        return !in_array(Settings::clean_line($new['mailer'] ?? ''), ['', Settings::SMTP], true);
    }

    /**
     * The entries of a new connection that may be shown again, without its password and keys.
     */
    private static function refill(array $new): array
    {
        return array_map(
            static fn($value): string => mb_substr(Settings::clean_line($value), 0, 320),
            array_intersect_key($new, array_flip(self::REFILL)),
        );
    }

    /**
     * Checks a new connection and adds it to $items. Returns its key, or an empty string if it was refused. $errors then says why.
     */
    private static function add_entered(
        array &$items,
        array $new,
        array $stored,
        array &$errors,
        bool $imported = false,
    ): string {
        $clean = self::sanitize($new, [], $errors, $imported);
        if ($clean === null) {
            return '';
        }
        if (count($items) >= self::MAX_CONNECTIONS) {
            $errors[] = __('The maximum number of additional connections is reached.', 's-edv-mail');
            return '';
        }
        self::$rejected = [];
        return self::add($items, $clean, $stored);
    }

    /**
     * The connections the saved rules and the saved choice of the backup connection name, by key, whether or not they exist.
     */
    private static function referenced(): array
    {
        $settings = Settings::get();
        $keys = array_column(array_filter((array) $settings['routes'], 'is_array'), 'connection');
        return array_fill_keys(
            array_filter([...$keys, $settings['backup']], static fn($key): bool => is_string($key) && $key !== ''),
            true,
        );
    }

    /**
     * The entered routing rules to store. Rules without a value or with an unknown condition or connection are left out.
     * $targets are the connections a rule may name. A rule that cannot match at the moment is stored all the same and noted in
     * $hints under the number it has from now on.
     */
    private static function entered_routes(array $rules, array $targets, array &$errors): array
    {
        $routes = [];
        $number = 0;
        $before = count((array) Settings::get()['routes']);
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            ++$number;
            $type = Settings::clean_line($rule['type'] ?? '');
            $pattern = Settings::clean_line($rule['pattern'] ?? '');
            $target = sanitize_key(Settings::clean_line($rule['connection'] ?? ''));
            if ($pattern === '') {
                // Emptying the value removes a saved rule. A new row where only the text is missing was probably meant as a rule.
                if ($number > $before && ($type !== '' || $target !== self::PRIMARY)) {
                    /* translators: %d: number of the rule. */
                    $errors[] = sprintf(__('Rule %d was not saved because the value is empty.', 's-edv-mail'), $number);
                }
                continue;
            }
            if (count($routes) >= self::MAX_ROUTES) {
                $errors[] = sprintf(
                    /* translators: %d: number of rules. */
                    __('At most %d routing rules are possible. Further rules were not saved.', 's-edv-mail'),
                    self::MAX_ROUTES,
                );
                break;
            }
            if ($type === '') {
                $errors[] = sprintf(
                    /* translators: %d: number of the rule. */
                    __('Rule %d was not saved because no condition is chosen. Choose what the rule checks, for example “Subject contains”.', 's-edv-mail'),
                    $number,
                );
                continue;
            }
            if (mb_strlen($pattern) > self::MAX_PATTERN) {
                $errors[] = sprintf(
                    /* translators: %d: number of characters. */
                    __('The text to look for in a routing rule was shortened to %d characters.', 's-edv-mail'),
                    self::MAX_PATTERN,
                );
                $pattern = mb_substr($pattern, 0, self::MAX_PATTERN);
            }
            if (!in_array($type, Settings::ROUTE_TYPES, true) || !isset($targets[$target])) {
                $errors[] = sprintf(
                    /* translators: %d: number of the rule. */
                    __('Rule %d was skipped because its condition or connection is not available.', 's-edv-mail'),
                    $number,
                );
                continue;
            }
            $routes[] = ['type' => $type, 'pattern' => $pattern, 'connection' => $target];
            $problem = self::rule_problem(end($routes));
            if ($problem !== '') {
                /* translators: 1: number of the rule, 2: what is wrong with it. */
                self::$hints[] = sprintf(__('Rule %1$d: %2$s', 's-edv-mail'), count($routes), $problem);
            }
        }
        return $routes;
    }

    /**
     * Checks one row of the connection form. Saved secrets stay in place while their field is left empty
     * and the server they were entered for stays the same, for an imported row also the user name. Only an imported row may lack
     * them. Returns null if the row cannot be stored, $errors then says why.
     */
    private static function sanitize(array $row, array $saved, array &$errors, bool $imported): ?array
    {
        $label = sanitize_text_field(Settings::clean_line($row['label'] ?? ''));
        $mailer = Settings::clean_line($row['mailer'] ?? Settings::SMTP);
        $host = Host::ascii(Settings::clean_line($row['host'] ?? ''));
        $from = Settings::clean_line($row['from'] ?? '');
        $api = Providers::known($mailer);
        $name = match (true) {
            $label !== '' => $label,
            $mailer === Settings::WEBSERVER => self::webserver_label(),
            $api => Providers::all()[$mailer]['label'],
            $host !== '' => $host,
            default => __('New connection', 's-edv-mail'),
        };
        if (!$api && $mailer !== Settings::SMTP && $mailer !== Settings::WEBSERVER) {
            $errors[] = __('Choose a valid sending method.', 's-edv-mail');
            return null;
        }
        if ($from !== '' && !is_email($from)) {
            $errors[] = sprintf(
                /* translators: %s: name of the connection. */
                __('Connection “%s”: the sender address is not a valid email address.', 's-edv-mail'),
                $name,
            );
            return null;
        }
        if ($mailer === Settings::WEBSERVER) {
            return ['label' => $name, 'mailer' => Settings::WEBSERVER, 'from' => $from];
        }
        if ($api) {
            $problems = [];
            $same =
                $mailer === ($saved['mailer'] ?? Settings::SMTP) &&
                (!$imported || Providers::same_domain($row, $saved));
            $changes = Providers::changes($mailer, $row, $same ? $saved : [], $problems, !$imported);
            foreach ($problems as $problem) {
                /* translators: 1: name of the connection, 2: problem found. */
                $errors[] = sprintf(__('Connection “%1$s”: %2$s', 's-edv-mail'), $name, $problem);
            }
            return $problems ? null : ['label' => $name, 'mailer' => $mailer, 'from' => $from] + $changes;
        }

        $same_server = ($saved['mailer'] ?? Settings::SMTP) === Settings::SMTP && ($saved['host'] ?? '') === $host;
        $port = Settings::port($row['port'] ?? null, $same_server ? (int) ($saved['port'] ?? 0) : 0);
        $encryption = Settings::clean_line($row['encryption'] ?? '');
        $auth = Settings::clean_line($row['auth'] ?? '');
        $username = Settings::clean_line($row['username'] ?? '');
        $password = Settings::secret($row['password'] ?? '');
        $keeps = $same_server && (!$imported || strcasecmp($username, (string) ($saved['username'] ?? '')) === 0);
        $sealed = $keeps ? (string) ($saved['password'] ?? '') : '';

        $problem = match (true) {
            // Where only certain ports are allowed, the port is named first.
            $port === false && Settings::ports() !== [] => Settings::port_problem(),
            $host === '' => __('Enter the SMTP server.', 's-edv-mail'),
            !Host::valid($host) => __('The SMTP server is not a valid host name.', 's-edv-mail'),
            $port === false => Settings::port_problem(),
            !in_array($encryption, Settings::ENCRYPTION, true) || !in_array($auth, ['password', 'none'], true) => __('Choose a valid encryption and sign-in method.', 's-edv-mail'),
            !$same_server && !Host::allowed($host) => Host::problem($host)[1],
            default => '',
        };
        if ($problem !== '') {
            /* translators: 1: name of the connection, 2: problem found. */
            $errors[] = sprintf(__('Connection “%1$s”: %2$s', 's-edv-mail'), $name, $problem);
            return null;
        }
        if (!$imported && $auth === 'password' && ($username === '' || ($password === '' && $sealed === ''))) {
            /* translators: %s: name of the connection. */
            $errors[] = sprintf(__('Connection “%s”: user name and password are required.', 's-edv-mail'), $name);
            return null;
        }
        if ($auth === 'password' && $encryption === 'none' && !Host::loopback($host)) {
            $errors[] = sprintf(
                /* translators: %s: name of the connection. */
                __('Connection “%s”: a sign-in without encryption is only allowed for a local relay.', 's-edv-mail'),
                $name,
            );
            return null;
        }
        return [
            'label' => $name,
            'mailer' => Settings::SMTP,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'auth' => $auth,
            'username' => $username,
            'password' => $auth === 'password' ? ($password !== '' ? Vault::lock($password) : $sealed) : '',
            'from' => $from,
        ];
    }

    /**
     * Adds a connection under a key made from its name and returns the key. The key belongs to none of $stored, the connections
     * before the change, and to none from code, which would hide the new one. It is also none that a rule or the backup
     * connection still names: what was chosen for a connection deleted or turned off must not lead to the new one.
     */
    private static function add(array &$items, array $item, array $stored): string
    {
        $taken = $stored + self::named() + self::referenced();
        $base = sanitize_key(sanitize_title((string) $item['label'])) ?: 'connection';
        // PHP turns a key of digits into a number, and a number is no valid name of a connection.
        $base = $base === self::PRIMARY || ctype_digit($base) ? 'connection-' . $base : $base;
        $base = substr($base, 0, 40);
        $key = $base;
        for ($number = 2; isset($items[$key]) || isset($taken[$key]); ++$number) {
            $key = $base . '-' . $number;
        }
        $items[$key] = $item;
        return $key;
    }

    /**
     * Conditions of a routing rule with what each one checks and an example value.
     */
    public static function rule_types(): array
    {
        return [
            'subject' => [
                'label' => __('Subject contains', 's-edv-mail'),
                'hint' => __('The subject contains this text somewhere. Upper and lower case do not matter.', 's-edv-mail'),
                'example' => __('Invoice', 's-edv-mail'),
            ],
            'body' => [
                'label' => __('Message contains', 's-edv-mail'),
                'hint' => __('The text of the email contains this text somewhere. Upper and lower case do not matter.', 's-edv-mail'),
                'example' => __('Order', 's-edv-mail'),
            ],
            'source' => [
                'label' => __('Plugin or theme is', 's-edv-mail'),
                'hint' => __('The email comes from this plugin or theme. Choose it from the list. “WordPress” stands for emails that WordPress sends itself.', 's-edv-mail'),
                'example' => 'woocommerce',
            ],
            'domain' => [
                'label' => __('All recipients at the domain', 's-edv-mail'),
                'hint' => __('Every recipient address is at exactly this domain. Subdomains do not count. Upper and lower case do not matter.', 's-edv-mail'),
                'example' => 'customer.com',
            ],
            'recipient' => [
                'label' => __('Single recipient is', 's-edv-mail'),
                'hint' => __('The email goes to exactly one recipient with this address. Upper and lower case do not matter.', 's-edv-mail'),
                'example' => 'info@customer.com',
            ],
            'sender' => [
                'label' => __('Sender address is', 's-edv-mail'),
                'hint' => __('The sender address of the email is exactly this address. Upper and lower case do not matter.', 's-edv-mail'),
                'example' => 'shop@example.com',
            ],
        ];
    }

    /**
     * True if the user may see every plugin of the installation. In a network that is reserved for its administrators.
     */
    private static function sees_all_sources(): bool
    {
        return !is_multisite() || current_user_can('manage_network_plugins');
    }

    /**
     * Folder names of the installed plugins and themes with their names, for the condition about the sending plugin.
     * In a network the administrators of a website get the plugins active on their website and the themes allowed for it.
     */
    public static function sources(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = self::sees_all_sources();
        $key = get_current_blog_id() . ($all ? '-all' : '');
        if (isset(self::$sources[$key])) {
            return self::$sources[$key];
        }
        $active = $all ? [] : (array) get_option('active_plugins', []);
        $sources = ['WordPress' => 'WordPress'];
        foreach (get_plugins() as $file => $plugin) {
            if (!$all && !in_array($file, $active, true)) {
                continue;
            }
            $folder = str_contains($file, '/') ? dirname($file) : basename($file, '.php');
            $sources[$folder] = (string) ($plugin['Name'] ?? $folder);
        }
        if ($all) {
            foreach (array_keys(get_mu_plugins()) as $file) {
                $sources[basename($file, '.php')] ??= basename($file, '.php');
            }
        }
        foreach (wp_get_themes($all ? [] : ['allowed' => true]) as $folder => $theme) {
            $sources[(string) $folder] ??= $theme->get('Name');
        }
        return self::$sources[$key] = $sources;
    }

    /**
     * Explains why a rule cannot match the way it is written, or returns an empty text.
     */
    public static function rule_problem(array $rule): string
    {
        $pattern = (string) ($rule['pattern'] ?? '');
        switch ($rule['type'] ?? '') {
            case 'domain':
                return Host::valid(self::domain($pattern)) && str_contains($pattern, '.')
                    ? ''
                    : __('Enter a domain name here, for example customer.com. To look for a word in the subject, choose “Subject contains”.', 's-edv-mail');
            case 'recipient':
            case 'sender':
                $pattern = (string) Blocked::ascii($pattern);
                if (!is_email($pattern)) {
                    return __('Enter a complete email address here, for example info@customer.com.', 's-edv-mail');
                }
                $settings = Settings::get();
                return $rule['type'] === 'sender' &&
                    $settings['force_from'] &&
                    $settings['from'] !== '' &&
                    strcasecmp($settings['from'], $pattern) !== 0
                    ? __('Every email gets the main sender address at the moment, so this rule does not match. Turn off “Use this address for every email, even if a plugin sets another one” in the “Setup” tab if other senders should stay.', 's-edv-mail')
                    : '';
            case 'source':
                if (preg_match('/^[A-Za-z0-9._-]+$/D', $pattern) !== 1) {
                    return __('Enter the folder name of a plugin or theme here, for example woocommerce.', 's-edv-mail');
                }
                // Without the complete list the answer would reveal which plugins the network has installed.
                return !self::sees_all_sources() ||
                    array_key_exists(self::source_name($pattern), array_change_key_case(self::sources()))
                    ? ''
                    : __('No installed plugin or theme uses this folder. The rule applies once a plugin or theme with this folder is installed.', 's-edv-mail');
        }
        return '';
    }

    /**
     * Short description of a routing rule for the email log, for example: rule 1: Subject contains “plugin”.
     */
    public static function rule_summary(array $rule): string
    {
        $label = self::rule_types()[$rule['type'] ?? '']['label'] ?? (string) ($rule['type'] ?? '');
        return sprintf(
            /* translators: 1: number of the rule, 2: condition, 3: value the rule looks for. */
            __('rule %1$d: %2$s “%3$s”', 's-edv-mail'),
            (int) ($rule['number'] ?? 0),
            $label,
            (string) ($rule['pattern'] ?? ''),
        );
    }

    /**
     * Name of a plugin or theme for comparisons. A plugin that is a single file counts with and without its ending.
     */
    private static function source_name(string $source): string
    {
        return (string) preg_replace('/\.php$/D', '', strtolower($source));
    }

    /**
     * Domain of a rule for comparisons, written with or without @ in front. Umlauts take the form they have in the recipients.
     */
    private static function domain(string $pattern): string
    {
        return ltrim(strtolower((string) Blocked::ascii('@' . ltrim($pattern, '@'))), '@');
    }

    /**
     * Looks for a text without regard to upper and lower case, also for letters such as Ü or É.
     */
    private static function contains(string $text, string $pattern): bool
    {
        return stripos($text, $pattern) !== false ||
            (function_exists('mb_stripos') &&
                preg_match('/[\x80-\xff]/', $pattern) === 1 &&
                mb_stripos($text, $pattern, 0, 'UTF-8') !== false);
    }

    /**
     * Name of the sending method that uses the mail function of the web server.
     */
    public static function webserver_label(): string
    {
        return __('Web server (PHP mail)', 's-edv-mail');
    }

    /**
     * Makes a saved connection the main connection. Its data goes through the same checks as a typed setup.
     * The former main connection stays as an additional connection and keeps its sender if the main sender changes. It is not
     * kept if it signs in with a Google or Microsoft account, is incomplete or uses values from wp-config.php. The backup
     * connection stays as chosen, and it is turned off if it became the main connection. Rules for the promoted connection lead
     * to the main connection from now on, and those that did before stay with it.
     * Returns the problems found. The list can also hold a hint after a successful change, $promoted tells what was done.
     * Settings::$refused is set if nothing was stored.
     */
    public static function promote(string $key, array $input): array
    {
        Settings::$refused = true;
        $stored = self::stored();
        $item = $stored[$key] ?? null;
        $named = self::named();
        if (!is_array($item) || !isset($named[$key]) || !empty($named[$key]['operator'])) {
            return [__('This saved connection does not exist any more. Choose another sending method.', 's-edv-mail')];
        }
        $chosen = $named[$key];
        $constant = Settings::overriding_constant($chosen);
        if ($constant !== '') {
            return [
                sprintf(
                    /* translators: %s: name of a constant in wp-config.php. */
                    __('%s in wp-config.php sets data of the main connection and takes precedence over this saved connection. Nothing was changed. The operator of the website has to change or remove the constant first.', 's-edv-mail'),
                    $constant,
                ),
            ];
        }
        $former = self::keepable();
        $sender = (string) Settings::get()['from'];
        $next = $chosen['from'] !== '' ? $chosen['from'] : Settings::clean_line($input['from'] ?? '');
        // The former main connection keeps the sender that fits it when the new one brings its own or another one was entered.
        if ($former !== null && strcasecmp($next, $sender) !== 0) {
            $former['from'] = $sender;
        }
        $input['mailer'] = $chosen['mailer'];
        if ($chosen['mailer'] === Settings::SMTP) {
            $input = array_merge($input, [
                'host' => $chosen['host'],
                'port' => $chosen['port'],
                'encryption' => $chosen['encryption'],
                'auth' => $chosen['auth'],
                'username' => $chosen['username'],
                'password' => $chosen['password'],
            ]);
        } elseif ($chosen['mailer'] !== Settings::WEBSERVER) {
            $input = array_merge($input, [
                'api_key' => $chosen['api']['key'],
                'api_secret' => $chosen['api']['secret'],
                'api_region' => $chosen['api']['region'],
                'api_domain' => $chosen['api']['domain'],
            ]);
        }
        if ($chosen['from'] !== '') {
            $input['from'] = $chosen['from'];
        }
        $rest = array_diff_key($stored, [$key => true]);
        if ($former !== null) {
            self::add($rest, $former, $stored);
        }
        $backup_off = Settings::get()['backup'] === $key;
        // Rules that sent through this connection now send through the main connection, which is the same server.
        $routes = array_map(
            static fn($rule): array => ($rule['connection'] ?? '') === $key
                ? ['connection' => self::PRIMARY] + $rule
                : $rule,
            (array) Settings::get()['routes'],
        );
        $errors = [];
        // The saved connection only leaves the list once it is the main connection.
        Settings::$refused = false;
        $done = Settings::together(static function () use ($input, $rest, $backup_off, $routes, $key, &$errors): bool {
            $errors = Settings::save_setup($input);
            return !Settings::$refused &&
                Settings::store(self::OPTION, $rest) &&
                Settings::update(['routes' => $routes] + ($backup_off ? ['backup' => ''] : [])) &&
                Alerts::follow_main($key);
        });
        if (!$done) {
            $errors = Settings::$refused && !Settings::$partial ? $errors : [Settings::not_stored()];
            Settings::$refused = true;
            return $errors;
        }
        self::$promoted = [
            'main' => $chosen['label'],
            'kept' => $former['label'] ?? '',
            'backup_off' => $backup_off,
            'rules' => count(array_keys(array_column($routes, 'connection'), self::PRIMARY, true)),
        ];
        return $errors;
    }

    /**
     * The current main connection in the form of an additional connection, or null when it cannot be kept that way.
     */
    private static function keepable(): ?array
    {
        if (!Settings::ready()) {
            return null;
        }
        $settings = Settings::get();
        $main = self::all()[self::PRIMARY];
        if ($main['mailer'] === Settings::WEBSERVER) {
            return ['label' => self::webserver_label(), 'mailer' => Settings::WEBSERVER, 'from' => ''];
        }
        if ($main['mailer'] !== Settings::SMTP) {
            // A key from wp-config.php stays there and ends with the constant.
            if (Settings::fixed_api_key()) {
                return null;
            }
            return [
                'label' => Providers::all()[$main['mailer']]['label'] ?? $main['mailer'],
                'mailer' => $main['mailer'],
                'from' => '',
                'api_key' => Vault::lock($main['api']['key']),
                'api_secret' => $main['api']['secret'] !== '' ? Vault::lock($main['api']['secret']) : '',
                'api_region' => $main['api']['region'],
                'api_domain' => $main['api']['domain'],
            ];
        }
        if (
            isset(Settings::OAUTH_HOSTS[$settings['auth']]) ||
            Settings::fixed_password() ||
            Settings::fixed_host() !== '' ||
            Settings::fixed_username() !== ''
        ) {
            return null;
        }
        return [
            'label' => $main['host'],
            'mailer' => Settings::SMTP,
            'host' => $main['host'],
            'port' => $main['port'],
            'encryption' => $main['encryption'],
            'auth' => $main['auth'],
            'username' => $main['username'],
            'password' => $main['auth'] === 'password' ? Vault::lock($main['password']) : '',
            'from' => '',
        ];
    }

    /**
     * True if this version of WordPress brings the OAuth interface of PHPMailer.
     */
    public static function oauth_available(): bool
    {
        return is_file(ABSPATH . WPINC . '/PHPMailer/OAuthTokenProvider.php');
    }

    /**
     * Loads PHPMailer from WordPress and the classes of the plugin that build on it. From then on PHPMailer checks every address
     * in this request with is_email(), as wp_mail() lets it do, also in the mailer of another plugin.
     */
    public static function load_mailer(): void
    {
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        if (is_file(ABSPATH . WPINC . '/class-wp-phpmailer.php')) {
            require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
        }
        require_once __DIR__ . '/mailer.php';
        if (self::oauth_available()) {
            require_once ABSPATH . WPINC . '/PHPMailer/OAuthTokenProvider.php';
            require_once __DIR__ . '/oauth.php';
        }
        PHPMailer::$validator = static fn($email): bool => (bool) is_email($email);
    }

    /**
     * Replaces the WordPress mailer with the failover-capable one.
     * A mailer class installed by another plugin is left untouched, and the result is false then.
     */
    public static function ensure_mailer(): bool
    {
        global $phpmailer;
        self::load_mailer();
        if ($phpmailer instanceof Mailer) {
            return true;
        }
        if (
            $phpmailer instanceof PHPMailer &&
            !in_array(get_class($phpmailer), [PHPMailer::class, 'WP_PHPMailer'], true)
        ) {
            return false;
        }
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_mail() expects its mailer in this global.
        $phpmailer = new Mailer(true);
        return true;
    }

    /**
     * Chooses the connection for a message and prepares the mailer for it, including the backup connection. During a test
     * email the mailer notes its dialog with the server.
     */
    public static function configure(Mailer $mailer): void
    {
        $settings = Settings::get();
        $available = self::all();
        // A test email checks one connection, so no rule sends it elsewhere.
        $chosen = $mailer->s_edv_mail_test
            ? $mailer->s_edv_mail_via
            : self::route($mailer, (array) $settings['routes']);
        $mailer->smtpClose();
        $mailer->SMTPAutoTLS = false;
        $mailer->SMTPDebug = $mailer->s_edv_mail_test ? 2 : 0;
        $mailer->Debugoutput = static fn($line) => $mailer->s_edv_mail_note((string) $line);
        $mailer->SMTPKeepAlive = false;
        $mailer->Timeout = 15;
        $mailer->s_edv_mail_sender = $settings['from'];
        $mailer->s_edv_mail_bounces = $mailer->Sender;
        $mailer->s_edv_mail_connection = $chosen;
        if (isset($available[$chosen])) {
            self::apply($mailer, $available[$chosen], $chosen);
        } elseif ($mailer->s_edv_mail_rule !== []) {
            $mailer->s_edv_mail_unusable = self::unusable_target($mailer->s_edv_mail_rule['number'], $chosen);
        } else {
            // Somebody has deleted the connection while its test email was on the way.
            $mailer->s_edv_mail_unusable = [
                'failure' => 'configuration',
                'message' => __('This saved connection does not exist any more. Choose another sending method.', 's-edv-mail'),
            ];
        }
        $backup = $settings['backup'];
        $mailer->s_edv_mail_backup =
            !$mailer->s_edv_mail_test && $backup !== '' && $backup !== $chosen && isset($available[$backup])
                ? ['name' => $backup, 'connection' => $available[$backup]]
                : [];
    }

    /**
     * The problem of an email whose routing rule names a connection that cannot be used, in the form of a failed attempt.
     */
    private static function unusable_target(int $rule, string $target): array
    {
        return [
            'failure' => 'configuration',
            'reason' => 'rule_target',
            'message' => sprintf(
                /* translators: 1: number of the rule, 2: name of a connection. */
                __('Rule %1$d chose the connection “%2$s”, which cannot be used.', 's-edv-mail'),
                $rule,
                (string) (self::stored()[$target]['label'] ?? $target),
            ),
        ];
    }

    /**
     * Points the mailer to one connection: an SMTP server, a mail service or the mail function of the web server. Bounces
     * return to the sender address, or on the SMTP server of the main connection to the address chosen for them.
     * With the mail function of the web server the server chooses the address for bounces, unless another plugin has set one.
     */
    public static function apply(Mailer $mailer, array $connection, string $name): void
    {
        $mailer->s_edv_mail_applied = true;
        $mailer->s_edv_mail_api = [];
        $mailer->AuthType = '';
        $mailer->s_edv_mail_clear_oauth();
        if ($connection['from'] !== '') {
            $mailer->From = $connection['from'];
        }
        $mailer->Sender = $connection['from'] !== '' ? $connection['from'] : $mailer->s_edv_mail_sender;
        if ($connection['mailer'] === Settings::WEBSERVER) {
            $mailer->isMail();
            $mailer->Sender = $mailer->s_edv_mail_bounces;
            return;
        }
        if ($connection['mailer'] !== Settings::SMTP) {
            $mailer->Mailer = Providers::MAILER;
            $mailer->s_edv_mail_api = $connection['api'];
            return;
        }
        $bounces = (string) Settings::get()['bounce_to'];
        if ($bounces !== '' && $name === self::PRIMARY) {
            $mailer->Sender = $bounces;
        }
        $mailer->isSMTP();
        $mailer->SMTPOptions = (array) apply_filters(
            's_edv_mail_options',
            [
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            ],
            $name,
        );
        $mailer->s_edv_mail_operator_host = !empty($connection['operator']);
        // The mailer expects an IPv6 address in brackets.
        $mailer->Host =
            filter_var($connection['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? '[' . $connection['host'] . ']'
                : $connection['host'];
        $mailer->Port = $connection['port'];
        $mailer->SMTPSecure = $connection['encryption'] === 'none' ? '' : $connection['encryption'];
        $mailer->SMTPAuth = $connection['auth'] !== 'none';
        $mailer->Username = $connection['username'];
        $mailer->Password = $connection['password'];
        if (!empty($connection['oauth']) && class_exists(OAuth::class)) {
            $mailer->AuthType = 'XOAUTH2';
            $mailer->setOAuth(new OAuth($connection['username'], $connection['oauth']));
        }
    }

    /**
     * The way an email with these data would take, without sending it: the name of the connection and the rule that chose it.
     */
    public static function preview(string $to, string $subject, string $from, string $source): array
    {
        self::load_mailer();
        $settings = Settings::get();
        $mailer = new Mailer(true);
        $mailer->Subject = $subject;
        $mailer->s_edv_mail_source = $source;
        $to = (string) Blocked::ascii($to);
        $from = (string) Blocked::ascii($from);
        $sender = $settings['force_from'] || !is_email($from) ? $settings['from'] : $from;
        if (is_email($sender)) {
            $mailer->setFrom($sender, '', false);
        }
        if (is_email($to)) {
            $mailer->addAddress($to);
        }
        $chosen = self::route($mailer, (array) $settings['routes']);
        return ['connection' => self::choices()[$chosen] ?? $chosen, 'rule' => $mailer->s_edv_mail_rule];
    }

    /**
     * Key of the connection for a message: the target of the first matching rule, even if it cannot be used at the moment,
     * otherwise the main connection. The matching rule is noted in the mailer for the email log. A domain with umlauts matches
     * in both of its forms.
     */
    private static function route(Mailer $mailer, array $rules): string
    {
        $recipients = $mailer->s_edv_mail_recipients();
        $domains = array_values(
            array_unique(
                array_map(
                    static fn($email): string => strtolower(substr((string) strrchr((string) $email, '@'), 1)),
                    $recipients,
                ),
            ),
        );
        $mailer->s_edv_mail_rule = [];
        foreach (array_values($rules) as $index => $rule) {
            $pattern = (string) ($rule['pattern'] ?? '');
            $target = (string) ($rule['connection'] ?? '');
            if ($pattern === '') {
                continue;
            }
            $matches = match ($rule['type'] ?? '') {
                'subject' => self::contains((string) $mailer->Subject, $pattern),
                'body' => self::contains((string) $mailer->Body, $pattern),
                'source' => self::source_name($mailer->s_edv_mail_source) === self::source_name($pattern),
                'sender' => strcasecmp((string) Blocked::ascii($mailer->From), (string) Blocked::ascii($pattern)) === 0,
                'recipient' => count($recipients) === 1 &&
                    strcasecmp((string) $recipients[0], (string) Blocked::ascii($pattern)) === 0,
                'domain' => $domains === [self::domain($pattern)],
                default => false,
            };
            if ($matches) {
                $mailer->s_edv_mail_rule = [
                    'number' => $index + 1,
                    'type' => (string) $rule['type'],
                    'pattern' => $pattern,
                ];
                return $target;
            }
        }
        return self::PRIMARY;
    }
}
