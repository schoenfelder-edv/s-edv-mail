<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Checks the DNS entries of the sender domain that decide whether receivers trust its emails: SPF, DKIM and DMARC.
 * Only the resolver of this server is asked, and never while a page is loading on its own.
 */
final class DnsCheck
{
    private const RESULT = 's_edv_mail_dns';
    private const MAX_PARTS = 7;

    /**
     * Receivers give up on an SPF entry that needs more lookups than this.
     */
    private const MAX_LOOKUPS = 10;

    /**
     * Pattern of a host name in an SPF entry.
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
     * Adds the check to Site Health. It runs in the background there, because a name server can answer slowly.
     */
    public static function register(): void
    {
        add_filter('site_status_tests', static function (array $tests): array {
            if (Transport::active()) {
                $tests['async']['s_edv_mail_dns'] = [
                    'label' => __('DNS entries of the sender domain', 's-edv-mail'),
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
     * Domain of the sender address in the form the DNS uses, or an empty string if it cannot have public entries.
     */
    private static function domain(): string
    {
        $domain = strtolower((string) substr((string) strrchr((string) Settings::get()['from'], '@'), 1));
        if ($domain !== '' && preg_match('/[^\x00-\x7F]/', $domain) && function_exists('idn_to_ascii')) {
            $domain = (string) idn_to_ascii($domain);
        }
        return str_contains($domain, '.') && Host::valid($domain) ? $domain : '';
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
        if (is_array($given)) {
            return $given;
        }
        $rows = self::records($name, DNS_TXT);
        return $rows === null ? null : array_column($rows, 'txt');
    }

    /**
     * Asks the name server for the entries of a name. The type is one of the DNS_ constants of PHP or several of them.
     * Null means that there was no answer.
     */
    private static function records(string $name, int $type): ?array
    {
        // A failed lookup warns instead of only returning false.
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
     * cannot be checked. Each row has a name, a state (good, bad, open), a text and the entries it is about. If the name
     * server did not answer, the last row also has the key unanswered. DKIM is left out where the name of its entry is not
     * known, because nothing could be said about it.
     */
    public static function run(): array
    {
        $domain = self::domain();
        if ($domain === '') {
            delete_transient(self::RESULT);
            return [];
        }
        $rows = [];
        $checks = ['SPF' => 'spf', 'DKIM' => 'dkim', 'DMARC' => 'dmarc'];
        if (!isset(self::SELECTORS[self::method()])) {
            unset($checks['DKIM']);
        }
        foreach ($checks as $name => $check) {
            $result = self::$check($domain);
            if ($result === null) {
                // Every further question to a name server that does not answer would only cost more time.
                $rows[] = ['name' => $name, 'state' => 'open', 'text' => __('The name server did not answer. Try again later.', 's-edv-mail'), 'unanswered' => true];
                break;
            }
            // These entries are plain ASCII. The database refuses text that is no valid UTF-8, and the whole result with it.
            $entries = preg_replace('/[^\x20-\x7E]/', '?', $result[2] ?? []);
            $rows[] = ['name' => $name, 'state' => $result[0], 'text' => $result[1], 'entries' => $entries];
        }
        set_transient(self::RESULT, ['domain' => $domain, 'method' => self::method(), 'time' => time(), 'rows' => $rows], WEEK_IN_SECONDS);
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
        return is_array($last) && ($last['domain'] ?? '') === self::domain() && ($last['method'] ?? '') === self::method() ? $last : [];
    }

    /**
     * The SPF entries of a domain, or null without an answer.
     */
    private static function spf_entries(string $domain): ?array
    {
        $texts = self::texts($domain);
        return $texts === null ? null : array_values(array_filter($texts, static fn(string $text): bool => preg_match('/^v=spf1(?: |$)/i', $text) === 1));
    }

    /**
     * True if an SPF entry allows every address of the mail server. False also means that this could not be found out.
     */
    private static function spf_allows(string $entry, string $domain, string $host): bool
    {
        $addresses = self::addresses($host);
        $lookups = 0;
        $ranges = $addresses === [] ? null : self::spf_ranges($entry, $domain, $lookups);
        if ($ranges === null) {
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
     * The addresses an SPF entry allows, each as address/bits, including the entries it refers to. Null as soon as a part is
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
            } elseif (preg_match('/^(?|\+?(a|mx)(?::(' . self::NAME . '))?|\+?(include):(' . self::NAME . ')|(redirect)=(' . self::NAME . '))$/D', $term, $part) === 1) {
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
     * The addresses that one part of an SPF entry allows by a name: a, mx or include. Null if they cannot be found out.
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
            // An MX entry has to name a server. Receivers skip one with an address.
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
     * Checks which servers may send for the domain. Returns state, text and the entries found, or null without an answer.
     */
    private static function spf(string $domain): ?array
    {
        $found = self::spf_entries($domain);
        if ($found === null) {
            return null;
        }
        $service = Providers::known(Settings::mailer());
        $host = (string) Settings::get()['host'];
        return match (true) {
            count($found) > 1 => ['bad', __('There is more than one SPF entry. Receivers then ignore all of them. Merge them into one.', 's-edv-mail'), $found],
            $found !== [] && preg_match('/(?:^| )\+?all(?: |$)/i', $found[0]) === 1 => ['bad', __('The SPF entry allows every server in the world to send with your domain. It should end with ~all or -all.', 's-edv-mail'), $found],
            $found !== [] && $service => ['good', __('There is an SPF entry. Check once that it contains what your mail provider asks for.', 's-edv-mail'), $found],
            /* translators: %s: host name of the mail server. */
            $found !== [] && self::spf_allows($found[0], $domain, $host) => ['good', sprintf(__('The SPF entry allows your mail server %s to send for your domain.', 's-edv-mail'), $host), $found],
            /* translators: %s: host name of the mail server. */
            $found !== [] => ['open', sprintf(__('There is an SPF entry. Whether it allows your mail server %s could not be confirmed, many providers send through other servers. Compare it with what your mail provider asks for.', 's-edv-mail'), $host), $found],
            // Mail services put their own domain into the technical sender address, and only that one is checked.
            $service => ['open', __('There is no SPF entry for your domain. Many mail services do not need one there. Check in your account at the service whether the domain is shown as confirmed.', 's-edv-mail')],
            default => ['bad', __('There is no SPF entry. Receivers cannot see which server may send for your domain, and sort emails out as spam. Your mail provider tells you the right entry.', 's-edv-mail')],
        };
    }

    /**
     * Looks for the key that proves the emails are genuine. Returns state and text, or null without an answer.
     */
    private static function dkim(string $domain): ?array
    {
        foreach (self::SELECTORS[self::method()] as $selector) {
            $texts = self::texts($selector . '._domainkey.' . $domain);
            if ($texts === null) {
                return null;
            }
            if (preg_grep('/(?:^|;)\s*p=\s*[A-Za-z0-9+\/]/', $texts)) {
                return ['good', __('The DKIM key of your mail provider is there. Receivers can check that the emails are genuine.', 's-edv-mail')];
            }
        }
        return ['open', __('No DKIM key was found under the usual name of your mail provider. Check there whether DKIM is turned on for your domain.', 's-edv-mail')];
    }

    /**
     * Looks for the rule on what happens to forged emails, at the domain itself and then at the domains above it.
     * A domain with very many parts is not followed step by step, as receivers do it too. Returns state, text and the
     * entries found, or null without an answer.
     */
    private static function dmarc(string $domain): ?array
    {
        for ($labels = explode('.', $domain); count($labels) >= 2; $labels = array_slice($labels, -min(count($labels) - 1, self::MAX_PARTS))) {
            $texts = self::texts('_dmarc.' . implode('.', $labels));
            if ($texts === null) {
                return null;
            }
            $found = array_values(array_filter($texts, static fn(string $text): bool => preg_match('/^v=DMARC1\s*(?:;|$)/', $text) === 1));
            if (count($found) > 1) {
                return ['bad', __('There is more than one DMARC entry. Receivers then ignore all of them. Keep only one.', 's-edv-mail'), $found];
            }
            if ($found !== []) {
                return preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\b/i', $found[0], $policy) !== 1
                    ? ['bad', __('The DMARC entry is incomplete, it does not say what happens to forged emails.', 's-edv-mail'), $found]
                    : ['good', strtolower($policy[1]) === 'none'
                        ? __('There is a DMARC entry. It only observes and does not stop forged emails yet, which is fine for the start.', 's-edv-mail')
                        : __('There is a DMARC entry, and it protects your domain against forged emails.', 's-edv-mail'), $found];
            }
        }
        return ['bad', __('There is no DMARC entry. Large providers such as Google and Yahoo ask for one. For the start, a text entry with the name _dmarc and the value v=DMARC1; p=none is enough.', 's-edv-mail')];
    }

    /**
     * Result for Site Health of WordPress. A check without an answer is not shown as passed.
     */
    public static function site_status(): array
    {
        $rows = self::run();
        $bad = in_array('bad', array_column($rows, 'state'), true);
        $unanswered = array_column($rows, 'unanswered') !== [];
        $text = '';
        foreach ($rows as $row) {
            $text .= '<p><strong>' . esc_html($row['name']) . ':</strong> ' . esc_html($row['text']) . '</p>';
        }
        return [
            'label' => match (true) {
                $rows === [] => __('The sender domain has no public DNS entries to check', 's-edv-mail'),
                $bad => __('DNS entries of the sender domain are missing or wrong', 's-edv-mail'),
                $unanswered => __('The DNS entries of the sender domain could not be checked', 's-edv-mail'),
                default => __('No problem was found in the DNS entries of the sender domain', 's-edv-mail'),
            },
            'status' => $bad || $unanswered ? 'recommended' : 'good',
            'badge' => ['label' => __('Email', 's-edv-mail'), 'color' => 'blue'],
            'description' => $text,
            'actions' => '<a href="' . esc_url(admin_url('admin.php?page=s-edv-mail#s-edv-mail-dns')) . '">' . esc_html__('Open the setup of S-EDV Mail', 's-edv-mail') . '</a>',
            'test' => 's_edv_mail_dns',
        ];
    }
}
