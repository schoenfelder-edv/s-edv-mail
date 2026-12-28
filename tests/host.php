<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Host;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

// A website whose administrators also control its code. A mail server in the own network is allowed here.
foreach (['smtp.example.com', 'localhost', '127.0.0.1', '10.0.0.5', '2001:db8::25'] as $host) {
    check("a mail server can be at $host", Host::valid($host));
}
foreach (
    [
        '',
        'bad host',
        'bad_host!',
        '-smtp.example.com',
        str_repeat('a.', 127) . 'com',
        '0.0.0.0',
        '169.254.169.254',
        '::',
        'fe80::1',
        '::ffff:169.254.1.1',
    ] as $host
) {
    check("no mail server can be at '$host'", !Host::valid($host));
}
check(
    'a host name with umlauts is brought into the form of the DNS',
    Host::ascii('SMTP.Müller.example') === 'smtp.xn--mller-kva.example' &&
        Host::ascii('SMTP.example.com') === 'smtp.example.com' &&
        Host::ascii('') === '',
    Host::ascii('SMTP.Müller.example'),
);
$capital = Host::ascii('SMTP.MÜLLER.example');
check(
    'without the functions for umlauts a capital one is refused and never becomes another domain',
    $capital === 'smtp.xn--mller-kva.example' ||
        (!function_exists('idn_to_ascii') && !function_exists('mb_strtolower') && !Host::valid($capital)),
    $capital,
);
check(
    'this server is recognized by its three names',
    Host::loopback('localhost') &&
        Host::loopback('127.0.0.1') &&
        Host::loopback('::1') &&
        !Host::loopback('127.0.0.1.example.com'),
);
check(
    'the address is not checked',
    !Settings::restricted() && Host::addresses('10.0.0.5') === null && Host::allowed('10.0.0.5'),
);

finish();
