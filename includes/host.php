<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Checks the host of a mail server: its form, and where other people manage the settings also that it leads to the internet
 * and not to a private network or the local addresses of this server. The public address of this server is accepted, because
 * many websites use a mail server on the same machine.
 */
final class Host
{
    /**
     * IPv4 ranges that belong to no server on the internet, besides those PHP knows as private or reserved: the shared range
     * of providers, protocols, documentation, performance tests and everything from multicast upwards.
     */
    private const SPECIAL_V4 = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/3',
    ];

    /**
     * Ranges within the public part of IPv6 that belong to no server or can carry a private IPv4 address: protocols
     * with Teredo, documentation and 6to4.
     */
    private const SPECIAL_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * An entered host name in lower case and in the form the DNS uses, so a domain with umlauts can be typed as it is known.
     */
    public static function ascii(string $host): string
    {
        return strtolower(substr((string) Blocked::ascii('@' . $host), 1));
    }

    /**
     * True for a host name or an IP address at which a mail server can be.
     */
    public static function valid(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::routable($host);
        }
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * True if the host is this server itself.
     */
    public static function loopback(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * True if a connection may lead to this host. Where other people manage the settings, it has to be a mail server on the internet,
     * so the form cannot reach services of a private network or those only this server itself can reach. The operator of the server allows
     * a local mail server by naming it in wp-config.php with S_EDV_MAIL_HOST, in the network settings or through the filter.
     */
    public static function allowed(string $host): bool
    {
        return self::addresses($host) !== [];
    }

    /**
     * The addresses a connection to this host may use. Null where no check applies, an empty list where the host
     * is unknown or leads to a private network or a local address of this server. The connection goes to these addresses and not to the name again,
     * so the name cannot point elsewhere between the check and the connection. IPv4 addresses come first.
     */
    public static function addresses(string $host): ?array
    {
        $host = self::bare($host);
        if (
            !Settings::internet_only() ||
            $host === '' ||
            $host === self::bare(Settings::fixed_host()) ||
            $host === self::bare((string) (Settings::network_defaults()['host'] ?? '')) ||
            apply_filters('s_edv_mail_allow_private_host', false, $host, get_current_blog_id()) === true
        ) {
            return null;
        }
        $addresses = self::resolve($host);
        foreach ($addresses as $address) {
            if (!self::is_global($address)) {
                return [];
            }
        }
        $addresses = array_map(
            static fn(string $address): string => (string) inet_ntop(self::packed($address)),
            $addresses,
        );
        usort(
            $addresses,
            static fn(string $a, string $b): int => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'),
        );
        return array_values(array_unique($addresses));
    }

    /**
     * Why a host without usable addresses is refused: a short word for the log and the message. For a name both stay the same
     * whether it is unknown or leads to a private network, otherwise the form would tell which names exist there.
     */
    public static function problem(string $host): array
    {
        if (self::written(self::bare($host)) === '') {
            return [
                'not_public',
                sprintf(
                    /* translators: %s: host name of the mail server. */
                    __('No mail server on the internet was found under “%s”. Check the spelling of the server name. If it leads to a private network, the operator of the website can allow it with S_EDV_MAIL_HOST in wp-config.php.', 's-edv-mail'),
                    $host,
                ),
            ];
        }
        return [
            'private',
            sprintf(
                /* translators: %s: host name of the mail server. */
                __('This website only connects to mail servers on the internet. “%s” leads to this server or to a private network. The operator of the website can allow it with S_EDV_MAIL_HOST in wp-config.php.', 's-edv-mail'),
                $host,
            ),
        ];
    }

    /**
     * The host in the form the checks compare: lower case, without brackets and without the dot a fully qualified name may end with.
     */
    private static function bare(string $host): string
    {
        return rtrim(trim(strtolower(trim($host)), '[]'), '.');
    }

    /**
     * The address a host names without any lookup, or an empty string for a name that has to be looked up. Numbers written
     * as a host name, such as 0x7f000001 or 127.1, are read as an address by the system and count as reserved here.
     */
    private static function written(string $host): string
    {
        return match (true) {
            filter_var($host, FILTER_VALIDATE_IP) !== false => $host,
            preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+)){0,3}$/', $host) === 1 => '0.0.0.0',
            $host === 'localhost' || str_ends_with($host, '.localhost') => '127.0.0.1',
            default => '',
        };
    }

    /**
     * IPv4 and IPv6 addresses the connection can reach under this host. A name that cannot be resolved returns none.
     */
    private static function resolve(string $host): array
    {
        $written = self::written($host);
        if ($written !== '') {
            return [$written];
        }
        // The trailing dot keeps the resolver from adding the search domain of the server. Some hosting providers turn off the
        // function.
        return array_merge(
            (function_exists('gethostbynamel') ? gethostbynamel($host . '.') : false) ?: [],
            array_column(DnsCheck::records($host, DNS_AAAA) ?? [], 'ipv6'),
        );
    }

    /**
     * The address in binary form. IPv4 addresses written in IPv6 form come back as IPv4.
     */
    public static function packed(string $address): string
    {
        $packed = (string) @inet_pton($address);
        return strlen($packed) === 16 && str_starts_with($packed, str_repeat("\x00", 10) . "\xff\xff")
            ? substr($packed, 12)
            : $packed;
    }

    /**
     * No mail server lives at the unspecified address or in the link-local range, where cloud platforms keep internal services.
     */
    private static function routable(string $ip): bool
    {
        $packed = self::packed($ip);
        if (strlen($packed) === 4) {
            return $packed[0] !== "\x00" && !str_starts_with($packed, "\xa9\xfe");
        }
        return strlen($packed) === 16 &&
            $packed !== str_repeat("\x00", 16) &&
            (ord($packed[0]) !== 0xfe || (ord($packed[1]) & 0xc0) !== 0x80);
    }

    /**
     * True if an address in binary form lies in one of these ranges, each written as address/bits. A range of the other
     * IP version never matches.
     */
    public static function within(string $packed, array $ranges): bool
    {
        foreach ($ranges as $range) {
            [$start, $bits] = explode('/', $range);
            $start = (string) inet_pton($start);
            $mask = str_pad(
                str_repeat("\xff", intdiv((int) $bits, 8)) . chr((0xff00 >> (int) $bits % 8) & 0xff),
                strlen($packed),
                "\x00",
            );
            if (strlen($start) === strlen($packed) && ($packed & $mask) === ($start & $mask)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True for an address on the internet. IPv4 addresses written in IPv6 form are checked as IPv4. Of IPv6 only the range
     * given out for the internet counts (2000::/3), which leaves out the usual addresses of NAT64. They can carry a private IPv4 address.
     */
    public static function is_global(string $address): bool
    {
        $packed = self::packed($address);
        $possible = match (strlen($packed)) {
            4 => !self::within($packed, self::SPECIAL_V4),
            16 => self::within($packed, ['2000::/3']) && !self::within($packed, self::SPECIAL_V6),
            default => false,
        };
        return $possible &&
            filter_var(
                (string) inet_ntop($packed),
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) !== false;
    }
}
