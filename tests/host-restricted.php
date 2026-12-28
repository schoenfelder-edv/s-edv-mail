<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail {
    /**
     * Answers the lookup of IPv4 addresses for the plugin, so the test needs no DNS server.
     */
    function gethostbynamel(string $name)
    {
        return Tests\NAMES[$name]['v4'] ?? false;
    }

    /**
     * Answers the lookup of IPv6 addresses for the plugin. Like the function of PHP it warns when it fails.
     */
    function dns_get_record(string $name, int $type)
    {
        if (!isset(Tests\NAMES[$name]['v6'])) {
            trigger_error('dns_get_record(): A temporary server error occurred.', E_USER_WARNING);
            return false;
        }
        return array_map(
            static fn(string $address): array => ['type' => 'AAAA', 'ipv6' => $address],
            Tests\NAMES[$name]['v6'],
        );
    }
}

namespace SchoenfelderEDV\Mail\Tests {
    use SchoenfelderEDV\Mail\Connections;
    use SchoenfelderEDV\Mail\Host;
    use SchoenfelderEDV\Mail\Settings;
    use SchoenfelderEDV\Mail\Transfer;

    /**
     * The names this test knows, with the dot that keeps the search domain of the server away.
     */
    const NAMES = [
        'public.example.' => ['v4' => ['8.8.8.8'], 'v6' => ['2001:4860:4860::8888']],
        'twice.example.' => ['v4' => ['8.8.8.8', '8.8.8.8']],
        'inside.example.' => ['v4' => ['10.0.0.5']],
        'mixed.example.' => ['v4' => ['8.8.8.8', '192.168.1.10']],
        'hidden.example.' => ['v4' => ['8.8.8.8'], 'v6' => ['fd00::25']],
        'mapped.example.' => ['v6' => ['::ffff:10.0.0.5']],
    ];

    // A website whose administrators cannot change its code. Only mail servers on the internet are allowed here.
    define('DISALLOW_FILE_MODS', true);
    require __DIR__ . '/bootstrap.php';

    $ipv4 = function_exists('gethostbynamel') ? ['8.8.8.8'] : [];
    $ipv6 = function_exists('dns_get_record');
    check('the checks apply', Settings::restricted());
    foreach (
        [
            '127.0.0.1',
            '10.0.0.5',
            '172.16.4.2',
            '192.168.1.10',
            '100.64.1.1',
            '169.254.169.254',
            '0.0.0.0',
            '::1',
            '[::1]',
            'fd00::25',
            'fe80::1',
            '::ffff:7f00:1',
            '[::ffff:10.0.0.5]',
            '64:ff9b::a00:5',
            '64:ff9b:1::a00:5',
            '2002:a00:5::1',
            'fec0::25',
            '::7f00:1',
            '::ffff:0:a00:5',
            '2001::1',
            '2001:db8::25',
            '3fff::25',
            'ff02::1',
            '192.0.0.8',
            '192.0.2.25',
            '198.18.0.1',
            '198.19.255.254',
            '198.51.100.25',
            '203.0.113.25',
            '224.0.0.1',
            '255.255.255.255',
        ] as $host
    ) {
        check("refused: address $host", Host::addresses($host) === [] && !Host::allowed($host), Host::addresses($host));
    }
    foreach (
        [
            'localhost',
            'LocalHost',
            'localhost.',
            'mail.localhost',
            '0x7f000001',
            '127.1',
            '2130706433',
            'inside.example',
            'mixed.example',
            'mapped.example',
            'unknown.example',
        ] as $host
    ) {
        check("refused: name $host", Host::addresses($host) === [] && !Host::allowed($host), Host::addresses($host));
    }
    foreach (
        [
            '8.8.8.8',
            '100.63.0.1',
            '100.128.0.1',
            '192.0.1.1',
            '198.17.255.254',
            '198.20.0.1',
            '223.255.255.254',
            '2001:4860:4860::8888',
            '2003::25',
            '2a00::25',
        ] as $host
    ) {
        check(
            "accepted: address $host",
            Host::addresses($host) === [$host] && Host::allowed($host),
            Host::addresses($host),
        );
    }
    check(
        'an IPv4 address in IPv6 form is used in its plain form',
        Host::addresses('::ffff:8.8.8.8') === ['8.8.8.8'],
        Host::addresses('::ffff:8.8.8.8'),
    );
    check(
        'a name leads to its checked addresses, IPv4 first',
        Host::addresses('Public.Example.') === array_merge($ipv4, $ipv6 ? ['2001:4860:4860::8888'] : []),
        Host::addresses('Public.Example.'),
    );
    check('an address is only used once', Host::addresses('twice.example') === $ipv4, Host::addresses('twice.example'));
    if ($ipv6) {
        check(
            'one private IPv6 address is enough to refuse a name',
            Host::addresses('hidden.example') === [],
            Host::addresses('hidden.example'),
        );
    }

    check(
        'the answer does not tell whether an internal name exists',
        str_replace('unknown', 'inside', Host::problem('unknown.example')) === Host::problem('inside.example'),
    );
    check(
        'a private address is named as such',
        Host::problem('10.0.0.5')[0] === 'private' && Host::problem('localhost')[0] === 'private',
    );
    $errors = Settings::save_setup(['host' => 'inside.example'] + server_setup());
    check(
        'the setup refuses a server in a private network',
        $errors === [Host::problem('inside.example')[1]] && Settings::get()['host'] === '',
        $errors,
    );
    $errors = Connections::save(['new' => ['label' => 'Inside', 'host' => '192.168.1.10'] + server_setup()]);
    check(
        'an additional connection refuses it too',
        count($errors) === 1 &&
            str_contains($errors[0], Host::problem('192.168.1.10')[1]) &&
            Connections::stored() === [],
        $errors,
    );

    check(
        'only the usual ports of mail servers are accepted',
        Settings::ports() === [25, 465, 587, 2465, 2525, 2587],
        Settings::ports(),
    );
    $errors = Settings::save_setup(['host' => 'public.example', 'port' => 8025] + server_setup());
    check(
        'another port is refused with the list of accepted ones',
        count($errors) === 1 &&
            str_contains($errors[0], '25, 465, 587, 2465, 2525, 2587') &&
            Settings::get()['host'] === '',
        $errors,
    );

    $errors = Settings::save_setup(['host' => 'public.example'] + server_setup());
    $file = Transfer::export('made-up-passphrase');
    reset_plugin();
    $result = Transfer::import($file, 'made-up-passphrase');
    check(
        'a settings file from here contains no password',
        $errors === [] &&
            $result['state'] === 'done' &&
            Settings::get()['host'] === 'public.example' &&
            Settings::get()['username'] === 'user@example.test' &&
            Settings::password() === '',
        [$errors, $result],
    );

    add_filter(
        's_edv_mail_allow_private_host',
        static fn($allowed, string $host): bool => $host === 'inside.example',
        10,
        2,
    );
    check(
        'the operator of the server can allow one host',
        Host::allowed('inside.example') && !Host::allowed('10.0.0.5'),
    );

    finish();
}
