<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Checks the DNS records of the sender domain that decide whether receivers trust its emails: SPF, DKIM and DMARC.
 * Only the resolver of this server is asked, and never while a page is loading on its own.
 */
final class DnsCheck
{
    private const RESULT = 's_edv_mail_dns_result';
    private const MAX_PARTS = 7;

    /**
     * Receivers give up on an SPF record that needs more lookups than this.
     */
    private const MAX_LOOKUPS = 10;

    /**
     * Pattern of a host name in an SPF record.
     */
    private const NAME = '[a-z0-9_.-]+\.[a-z][a-z0-9-]*\.?';

    /**
     * Names under which a provider publishes its DKIM key, by mail service or by SMTP server. Only providers that use
     * the same names for all customers are listed, for others the name is not known here.
     */
    private const SELECTORS = [
        'brevo' => ['brevo1', 'brevo2', 'mail'],
        'mailjet' => ['mailjet'],
        'resend' => ['resend'],
        'sendgrid' => ['s1', 's2'],
        'smtp-relay.brevo.com' => ['brevo1', 'brevo2', 'mail'],
        'in-v3.mailjet.com' => ['mailjet'],
        'smtp.resend.com' => ['resend'],
        'smtp.sendgrid.net' => ['s1', 's2'],
        'smtp.office365.com' => ['selector1', 'selector2'],
        'smtp.gmail.com' => ['google'],
        'smtp-relay.gmail.com' => ['google'],
    ];

    /**
     * Names of the SPF records that providers ask their customers to include, by SMTP server. These providers send
     * through other servers than the one that takes the emails, so its address alone proves nothing.
     */
    private const SPF_NAMES = [
        'smtp.gmail.com' => '_spf.google.com',
        'smtp-relay.gmail.com' => '_spf.google.com',
        'smtp.office365.com' => 'spf.protection.outlook.com',
        'smtp.fastmail.com' => 'spf.messagingengine.com',
        'smtp.mail.me.com' => 'icloud.com',
        'smtp.ionos.de' => '_spf-eu.ionos.com',
        'smtp.mailbox.org' => 'mailbox.org',
        'smtp.strato.de' => '_spf.strato.com',
    ];

    /**
     * SMTP servers of services that put their own domain into the technical sender address, as they do over their API.
     */
    private const OWN_SENDER = '/^(?:smtp-relay\.brevo\.com|in-v3\.mailjet\.com|smtp\.resend\.com|smtp\.sendgrid\.net|smtp(?:\.eu)?\.mailgun\.org|smtp\.postmarkapp\.com|mail\.smtp2go\.com|email-smtp\.[a-z0-9-]+\.amazonaws\.com)$/D';

    /**
     * Domains of mailbox providers. Their users cannot change the DNS records.
     */
    private const FREEMAIL = [
        'gmail.com',
        'googlemail.com',
        'gmx.de',
        'gmx.net',
        'gmx.at',
        'gmx.ch',
        'gmx.com',
        'web.de',
        'outlook.com',
        'outlook.de',
        'hotmail.com',
        'hotmail.de',
        'live.com',
        'live.de',
        'msn.com',
        'yahoo.com',
        'yahoo.de',
        'icloud.com',
        'me.com',
        'mac.com',
        'aol.com',
        't-online.de',
        'freenet.de',
    ];

    /**
     * Adds the check to Site Health. It runs in the background there, because a name server can answer slowly.
     */
    public static function register(): void
    {
        add_filter('site_status_tests', static function (array $tests): array {
            if (Transport::active()) {
                $tests['async']['s_edv_mail_dns'] = [
                    'label' => __('DNS records of the sender domain', 's-edv-mail'),
                    'test' => rest_url(REST_NAMESPACE . '/dns'),
                    'has_rest' => true,
                    'async_direct_test' => [self::class, 'site_status'],
                ];
            }
            return $tests;
        });
        add_action('rest_api_init', static function (): void {
            register_rest_route(REST_NAMESPACE, '/dns', [
                'methods' => 'GET',
                'callback' => [self::class, 'site_status'],
                'permission_callback' => static fn(): bool => current_user_can('view_site_health_checks'),
            ]);
        });
    }

    /**
     * Domain of the address in this setting in the form the DNS uses, or an empty string if it cannot have public entries.
     * The sender address is in from, the one for bounces in bounce_to.
     */
    private static function domain(string $setting = 'from'): string
    {
        $domain = Host::ascii((string) substr((string) strrchr((string) Settings::get()[$setting], '@'), 1));
        return str_contains($domain, '.') && Host::valid($domain) ? $domain : '';
    }

    /**
     * The SMTP server of the main connection, or an empty string where the technical sender address has a domain of the mail
     * service or one that is not known.
     */
    private static function server(): string
    {
        $host = Settings::mailer() === Settings::SMTP ? (string) Settings::get()['host'] : '';
        return preg_match(self::OWN_SENDER, $host) === 1 ? '' : $host;
    }

    /**
     * Domain whose SPF record receivers look at: that of the technical sender address, which is the address for bounces if an
     * SMTP server sends with it, otherwise the sender address.
     */
    private static function spf_domain(): string
    {
        $bounces = self::server() !== '' ? self::domain('bounce_to') : '';
        return $bounces !== '' ? $bounces : self::domain();
    }

    /**
     * Looks up the text entries of a name. Null means that the name server gave no answer.
     */
    private static function texts(string $name): ?array
    {
        /**
         * Replaces the DNS lookup. Return a list of texts, or null to ask the name server.
         */
        $given = apply_filters('s_edv_mail_dns_texts', null, $name);
        if (is_array($given) && array_filter($given, 'is_string') === $given) {
            return $given;
        }
        $rows = self::records($name, DNS_TXT);
        return $rows === null ? null : array_column($rows, 'txt');
    }

    /**
     * Asks the name server for the entries of a name. The type is one of the DNS_ constants of PHP or several of them.
     * Null means that there was no answer.
     */
    public static function records(string $name, int $type): ?array
    {
        // A failed lookup warns instead of only returning false.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- restored right after the lookup.
        set_error_handler(static fn(): bool => true);
        try {
            // The trailing dot keeps the resolver from adding the search domain of the server.
            $rows = function_exists('dns_get_record') ? dns_get_record($name . '.', $type) : false;
        } finally {
            restore_error_handler();
        }
        return is_array($rows) ? $rows : null;
    }

    /**
     * IPv4 and IPv6 addresses of a server on the internet. Empty if there are none, without an answer and as soon as one of
     * them is not public, otherwise the check would tell which names exist in a private network.
     */
    private static function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $rows = self::records($host, DNS_A | DNS_AAAA) ?? [];
            $addresses = array_merge(array_column($rows, 'ip'), array_column($rows, 'ipv6'));
        }
        return array_filter($addresses, [Host::class, 'is_global']) === $addresses ? $addresses : [];
    }

    /**
     * Runs the check for the current sender address and keeps its result. Returns an empty list if the domain
     * cannot be checked. Each row has a name, a state, a text and the entries it is about. The state is good, bad, critical
     * for an entry with which receivers can refuse every email, found for an entry that is there but could not be judged,
     * or open if the name server did not answer. That row is the last one. What is missing but may be right that way is left
     * out, it would only confuse. The name of the SPF row includes the domain if it is not the one of the sender address.
     */
    public static function run(): array
    {
        $domain = self::domain();
        if ($domain === '') {
            delete_transient(self::RESULT);
            return [];
        }
        $rows = [];
        $checks = ['spf' => self::spf_domain(), 'dkim' => $domain, 'dmarc' => $domain];
        if (!isset(self::SELECTORS[self::method()])) {
            unset($checks['dkim']);
        }
        foreach ($checks as $check => $asked) {
            $name = strtoupper($check) . ($asked !== $domain ? ' (' . $asked . ')' : '');
            $result = self::$check($asked);
            if ($result === null) {
                // Every further question to a name server that does not answer would only cost more time.
                $rows[] = [
                    'name' => $name,
                    'state' => 'open',
                    'text' => __('The DNS lookup got no answer, so nothing can be said about this record. Try again later. If this stays the same, your hosting provider may have turned off DNS lookups.', 's-edv-mail'),
                ];
                break;
            }
            if ($result !== [] && $result[0] !== 'good' && in_array($asked, self::FREEMAIL, true)) {
                $result = isset($result[2])
                    ? [
                        'found',
                        __('This domain belongs to a mail provider, which manages its DNS records itself. There is nothing for you to change here. Emails from this address should go out through that provider.', 's-edv-mail'),
                        $result[2],
                    ]
                    : [];
            }
            if ($result === []) {
                continue;
            }
            // These entries are plain ASCII. The database refuses text that is no valid UTF-8, and the whole result with it.
            $entries = preg_replace('/[^\x20-\x7E]/', '?', $result[2] ?? []);
            $text =
                $result[1] .
                ($asked !== $domain
                    ? ' ' .
                        __('The domain of the address that undeliverable emails return to is checked here, because receivers look there.', 's-edv-mail')
                    : '');
            $rows[] = ['name' => $name, 'state' => $result[0], 'text' => $text, 'entries' => $entries];
        }
        set_transient(
            self::RESULT,
            [
                'domain' => $domain,
                'spf_domain' => $checks['spf'],
                'method' => self::method(),
                'time' => time(),
                'rows' => $rows,
            ],
            WEEK_IN_SECONDS,
        );
        return $rows;
    }

    /**
     * The mail service or the SMTP server that sends, as listed in SELECTORS.
     */
    private static function method(): string
    {
        return Settings::mailer() === Settings::SMTP ? (string) Settings::get()['host'] : Settings::mailer();
    }

    /**
     * The last result with domain, time and rows, or an empty array if there is none for the current settings.
     */
    public static function last(): array
    {
        $last = get_transient(self::RESULT);
        return is_array($last) &&
            ($last['domain'] ?? '') === self::domain() &&
            ($last['spf_domain'] ?? '') === self::spf_domain() &&
            ($last['method'] ?? '') === self::method()
            ? $last
            : [];
    }

    /**
     * The SPF records of a domain, or null without an answer.
     */
    private static function spf_entries(string $domain): ?array
    {
        $texts = self::texts($domain);
        return $texts === null
            ? null
            : array_values(
                array_filter($texts, static fn(string $text): bool => preg_match('/^v=spf1(?: |$)/i', $text) === 1),
            );
    }

    /**
     * True if an SPF record allows every server. Only the first part with “all” counts, receivers skip what follows it.
     */
    private static function spf_open(string $entry): bool
    {
        return preg_match('/ ([+?~-]?)all(?: |$)/i', $entry, $all) === 1 && in_array($all[1], ['', '+'], true);
    }

    /**
     * True if an SPF record allows no server at all, as for a domain that never sends emails.
     */
    private static function spf_closed(string $entry): bool
    {
        return preg_match('/^v=spf1\s+[~-]all\s*$/i', $entry) === 1;
    }

    /**
     * True if an SPF record allows the servers a known provider names for sending, or for any other server all its addresses.
     * False also means that this could not be found out.
     */
    private static function spf_allows(string $entry, string $domain, string $host): bool
    {
        $lookups = 0;
        $ranges = self::spf_ranges($entry, $domain, $lookups);
        if ($ranges === null) {
            return false;
        }
        if (isset(self::SPF_NAMES[$host])) {
            $lookups = 0;
            $needed = self::spf_part('include', self::SPF_NAMES[$host], $lookups) ?? [];
            return $needed !== [] && array_diff($needed, $ranges) === [];
        }
        $addresses = self::addresses($host);
        if ($addresses === []) {
            return false;
        }
        foreach ($addresses as $address) {
            if (!Host::within(Host::packed($address), $ranges)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The addresses an SPF record allows, each as address/bits, including the entries it refers to. Null as soon as a part is
     * wrong, rare or cannot be looked up: receivers may then refuse the whole entry, so nothing is claimed about it.
     */
    private static function spf_ranges(string $entry, string $domain, int &$lookups): ?array
    {
        $ranges = [];
        $redirect = '';
        $ended = false;
        foreach (array_slice(preg_split('/ +/', rtrim(strtolower($entry), ' ')), 1) as $term) {
            if (preg_match('/^[+?~-]?all$/D', $term) === 1) {
                $ended = true;
                continue;
            }
            if (preg_match('#^\+?ip([46]):([0-9a-f.:]+)(?:/(0|[1-9]\d{0,2}))?$#D', $term, $part) === 1) {
                [$flag, $most] = $part[1] === '4' ? [FILTER_FLAG_IPV4, 32] : [FILTER_FLAG_IPV6, 128];
                $bits = (int) ($part[3] ?? $most);
                if (filter_var($part[2], FILTER_VALIDATE_IP, $flag) === false || $bits > $most) {
                    return null;
                }
                $found = [$part[2] . '/' . $bits];
            } elseif (
                preg_match(
                    '/^(?|\+?(a|mx)(?::(' .
                        self::NAME .
                        '))?|\+?(include):(' .
                        self::NAME .
                        ')|(redirect)=(' .
                        self::NAME .
                        '))$/D',
                    $term,
                    $part,
                ) === 1
            ) {
                $name = rtrim($part[2] ?? $domain, '.');
                if ($part[1] === 'redirect') {
                    if ($redirect !== '') {
                        return null;
                    }
                    $redirect = $name;
                    continue;
                }
                $found = $ended ? [] : self::spf_part($part[1], $name, $lookups);
            } else {
                return null;
            }
            if ($found === null) {
                return null;
            }
            if (!$ended) {
                array_push($ranges, ...$found);
            }
        }
        if ($redirect === '' || $ended) {
            return $ranges;
        }
        $found = self::spf_part('include', $redirect, $lookups);
        return $found === null ? null : array_merge($ranges, $found);
    }

    /**
     * The addresses that one part of an SPF record allows by a name: a, mx or include. Null if they cannot be found out.
     */
    private static function spf_part(string $kind, string $name, int &$lookups): ?array
    {
        if (++$lookups > self::MAX_LOOKUPS) {
            return null;
        }
        if ($kind === 'include') {
            $entries = self::spf_entries($name) ?? [];
            return count($entries) === 1 ? self::spf_ranges($entries[0], $name, $lookups) : null;
        }
        $servers = $kind === 'mx' ? array_column(self::records($name, DNS_MX) ?? [], 'target') : [$name];
        $lookups += count($servers) - 1;
        if ($servers === [] || $lookups > self::MAX_LOOKUPS) {
            return null;
        }
        $ranges = [];
        foreach ($servers as $server) {
            // An MX record has to name a server. Receivers skip one with an address.
            $addresses = filter_var($server, FILTER_VALIDATE_IP) === false ? self::addresses($server) : [];
            if ($addresses === []) {
                return null;
            }
            foreach ($addresses as $address) {
                $ranges[] = $address . (str_contains($address, ':') ? '/128' : '/32');
            }
        }
        return $ranges;
    }

    /**
     * Checks which servers may send for the domain. Returns state, text and the entries found, an empty list if nothing
     * certain can be said, or null without an answer.
     */
    private static function spf(string $domain): ?array
    {
        $found = self::spf_entries($domain);
        if ($found === null) {
            return null;
        }
        $host = self::server();
        // Receivers check only the technical sender address, and here its domain is another one or not known.
        $unknown = $host === '';
        return match (true) {
            count($found) > 1 => [
                'bad',
                __('There is more than one SPF record. Receivers then cannot use any of them. Combine them into one record that covers every service that sends with your domain. Your mail provider can help.', 's-edv-mail'),
                $found,
            ],
            $found !== [] && self::spf_open($found[0]) => [
                'bad',
                __('The SPF record allows every server in the world to send with your domain. It should end with ~all or -all.', 's-edv-mail'),
                $found,
            ],
            $found !== [] && $unknown => [
                'found',
                __('Your domain has an SPF record. Whether it matters for your sending method cannot be seen from here, because the technical sender address can have another domain.', 's-edv-mail'),
                $found,
            ],
            $found !== [] && self::spf_closed($found[0]) => [
                'critical',
                __('The SPF record allows no server at all to send with your domain, so receivers can refuse your emails. Ask your mail provider for the right record.', 's-edv-mail'),
                $found,
            ],
            $found !== [] && self::spf_allows($found[0], $domain, $host) => [
                'good',
                isset(self::SPF_NAMES[$host])
                    ? sprintf(
                        /* translators: %s: name of a DNS record. */
                        __('The SPF record covers the servers that your mail provider names for sending (%s).', 's-edv-mail'),
                        self::SPF_NAMES[$host],
                    )
                    : sprintf(
                        /* translators: %s: host name of the mail server. */
                        __('The SPF record allows the addresses of your mail server %s. If your provider delivers emails through other servers, the record must cover them too.', 's-edv-mail'),
                        $host,
                    ),
                $found,
            ],
            $found !== [] => [
                'found',
                __('Your domain has an SPF record. Whether it covers the servers that deliver your emails could not be confirmed. Compare it with the instructions of your mail provider.', 's-edv-mail'),
                $found,
            ],
            $unknown => [],
            isset(self::SPF_NAMES[$host]) => [
                'bad',
                sprintf(
                    /* translators: %s: part of a DNS record. */
                    __('There is no SPF record. Receivers cannot see which servers may send for your domain and can treat emails as spam. Your mail provider usually names %s as part of the record. Check its current instructions, and include every other service that sends with your domain.', 's-edv-mail'),
                    'include:' . self::SPF_NAMES[$host],
                ),
            ],
            default => [
                'bad',
                __('There is no SPF record. Receivers cannot see which servers may send for your domain and can treat emails as spam. Ask your mail provider for the right record, and include every other service that sends with your domain.', 's-edv-mail'),
            ],
        };
    }

    /**
     * The parts of a DKIM or DMARC record, each name with its value.
     */
    private static function tags(string $text): array
    {
        $tags = [];
        foreach (explode(';', $text) as $part) {
            [$name, $value] = array_map('trim', explode('=', $part, 2)) + ['', ''];
            $tags += [$name => $value];
        }
        return $tags;
    }

    /**
     * True if the parts of a DKIM record contain a complete public key for emails that receivers accept.
     */
    private static function dkim_key(array $tags): bool
    {
        $key = (string) base64_decode((string) preg_replace('/\s+/', '', $tags['p'] ?? ''), true);
        if (
            ($tags['v'] ?? 'DKIM1') !== 'DKIM1' ||
            !array_intersect(['*', 'email'], array_map('trim', explode(':', $tags['s'] ?? '*')))
        ) {
            return false;
        }
        $type = $tags['k'] ?? 'rsa';
        if ($type !== 'rsa' || !function_exists('openssl_pkey_get_public')) {
            return $type === 'ed25519' && strlen($key) === 32;
        }
        $public = openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($key), 64, "\n") . '-----END PUBLIC KEY-----',
        );
        $details = $public ? openssl_pkey_get_details($public) : false;
        return is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 1024;
    }

    /**
     * Looks for the key that receivers check signatures with. Returns state, text and the entries that are no usable key,
     * an empty list if there is none under the usual names, because it can have another one, or null without an answer.
     */
    private static function dkim(string $domain): ?array
    {
        $unusable = [];
        foreach (self::SELECTORS[self::method()] as $selector) {
            $texts = self::texts($selector . '._domainkey.' . $domain);
            if ($texts === null) {
                return null;
            }
            foreach ($texts as $text) {
                $tags = self::tags($text);
                if (self::dkim_key($tags)) {
                    return [
                        'good',
                        __('A valid DKIM key was found under a name your mail provider uses. Whether your emails are signed with it can only be seen in an email you received.', 's-edv-mail'),
                    ];
                }
                // An empty key is a withdrawn one and proves nothing about other names.
                if (($tags['p'] ?? '') !== '') {
                    $unusable[] = $text;
                }
            }
        }
        return $unusable === []
            ? []
            : [
                'found',
                __('There is a DKIM record under a name your mail provider uses, but no valid key could be confirmed in it. Compare it with the record your mail provider shows you.', 's-edv-mail'),
                $unusable,
            ];
    }

    /**
     * Looks for the rule on what happens to emails that fail the check, at the domain itself and then at the domains above it.
     * A domain with very many parts is not followed step by step, as receivers do it too. Returns state, text and the
     * entries found, or null without an answer.
     */
    private static function dmarc(string $domain): ?array
    {
        $inherited = [];
        for (
            $labels = explode('.', $domain);
            count($labels) >= 2;
            $labels = array_slice($labels, -min(count($labels) - 1, self::MAX_PARTS))
        ) {
            $name = implode('.', $labels);
            $texts = self::texts('_dmarc.' . $name);
            if ($texts === null) {
                return null;
            }
            $found = array_values(
                array_filter(
                    $texts,
                    static fn(string $text): bool => preg_match('/^v\s*=\s*DMARC1\s*(?:;|$)/', $text) === 1,
                ),
            );
            if (count($found) > 1) {
                return [
                    'bad',
                    __('There is more than one DMARC record. Receivers then ignore all of them. Keep only one.', 's-edv-mail'),
                    $found,
                ];
            }
            if ($found !== [] && $name === $domain) {
                return self::dmarc_rule($found[0], '');
            }
            if ($found !== []) {
                $inherited[$name] = $found[0];
            }
        }
        if (count($inherited) === 1) {
            return self::dmarc_rule(current($inherited), (string) key($inherited));
        }
        if ($inherited !== []) {
            return [
                'found',
                __('Several domains above yours have a DMARC record. Which one receivers apply could not be determined.', 's-edv-mail'),
                array_values($inherited),
            ];
        }
        return [
            'bad',
            sprintf(
                /* translators: %s: name of the DNS record. */
                __('There is no valid DMARC record. Google and Yahoo require one from senders of many emails, and other receivers can take it into account. It is a text record (TXT) with the name %s. Many start with the rule p=none, which only observes. Your domain or mail provider can help.', 's-edv-mail'),
                '_dmarc.' . $domain,
            ),
        ];
    }

    /**
     * Describes the rule of a DMARC record for the sender domain. $parent is the domain above it that has the entry, or empty
     * if it is its own. Returns state, text and the entry.
     */
    private static function dmarc_rule(string $entry, string $parent): array
    {
        $tags = self::tags(strtolower($entry));
        $rules = ['none', 'quarantine', 'reject'];
        if (!in_array($tags['p'] ?? '', $rules, true)) {
            return [
                'bad',
                __('The DMARC record has no valid rule. Receivers need p=none, p=quarantine or p=reject to know what your domain asks for.', 's-edv-mail'),
                [$entry],
            ];
        }
        $rule = $parent === '' ? $tags['p'] : $tags['sp'] ?? $tags['p'];
        // A test, a share of the emails, the entry of a registry or a rule for unused names can change what applies.
        if (
            !in_array($rule, $rules, true) ||
            ($tags['t'] ?? 'n') !== 'n' ||
            ($tags['pct'] ?? '100') !== '100' ||
            ($parent !== '' && (($tags['psd'] ?? 'u') === 'y' || ($tags['np'] ?? $rule) !== $rule))
        ) {
            return [
                'found',
                __('There is a DMARC record. Which rule receivers apply to your domain could not be determined.', 's-edv-mail'),
                [$entry],
            ];
        }
        $text = [
            'none' => __('There is a DMARC record with the rule none. It only observes and does not ask receivers to treat emails that fail the check differently.', 's-edv-mail'),
            'quarantine' => __('There is a DMARC record with the rule quarantine. It asks receivers to treat emails that fail the check as suspicious. Each receiver decides for itself.', 's-edv-mail'),
            'reject' => __('There is a DMARC record with the rule reject. It asks receivers to refuse emails that fail the check. Each receiver decides for itself.', 's-edv-mail'),
        ][$rule];
        if ($parent !== '') {
            /* translators: %s: domain name. */
            $text .= ' ' . sprintf(__('The rule comes from the record of %s.', 's-edv-mail'), $parent);
        }
        return ['good', $text, [$entry]];
    }

    /**
     * Result for Site Health of WordPress. Only a proven problem asks for attention. The label says when the check is incomplete.
     */
    public static function site_status(): array
    {
        $rows = self::run();
        $states = array_column($rows, 'state');
        $bad = array_intersect(['bad', 'critical'], $states) !== [];
        $text = '';
        foreach ($rows as $row) {
            $text .= '<p><strong>' . esc_html($row['name']) . ':</strong> ' . esc_html($row['text']) . '</p>';
        }
        if ($rows !== []) {
            $text .=
                '<p>' .
                esc_html__('This check only sees public DNS records. It cannot show whether an email is signed with DKIM or arrives in the inbox.', 's-edv-mail') .
                '</p>';
        }
        return [
            'label' => match (true) {
                $rows === [] => __('The sender domain has no public DNS records to check', 's-edv-mail'),
                $bad => __('DNS records of the sender domain are missing or wrong', 's-edv-mail'),
                in_array('open', $states, true) => __('The DNS records of the sender domain could not be checked', 's-edv-mail'),
                in_array('found', $states, true) => __('The DNS records of the sender domain could only be checked in part', 's-edv-mail'),
                default => __('No problem was found in the DNS records of the sender domain that were checked', 's-edv-mail'),
            },
            'status' => $bad ? 'recommended' : 'good',
            'badge' => ['label' => __('Email', 's-edv-mail'), 'color' => 'blue'],
            'description' => $text,
            'actions' =>
                '<a href="' .
                esc_url(admin_url('admin.php?page=s-edv-mail#s-edv-mail-dns')) .
                '">' .
                esc_html__('Open Mail by Schönfelder EDV', 's-edv-mail') .
                '</a>',
            'test' => 's_edv_mail_dns',
        ];
    }
}
