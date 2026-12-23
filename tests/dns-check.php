<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\DnsCheck;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

/**
 * The text entries the name server of this test knows, by name.
 */
final class Zone
{
    public static array $texts = [];
}

add_filter('s_edv_mail_dns_texts', static fn($texts, string $name): array => Zone::$texts[$name] ?? [], 10, 2);

/**
 * Result of the SPF check for a mail server at this address and this entry.
 */
function spf(string $host, string $entry): string
{
    Settings::update(['host' => $host, 'port' => 587, 'encryption' => 'tls', 'auth' => 'none', 'from' => 'info@example.com', 'enabled' => true]);
    Zone::$texts['example.com'] = [$entry];
    return array_column(DnsCheck::run(), 'state', 'name')['SPF'];
}

reset_plugin();
Zone::$texts = [
    '_spf.example.net' => ['v=spf1 ip4:8.8.8.0/24 -all'],
    'loop.example.net' => ['v=spf1 include:loop.example.net -all'],
    'twice.example.net' => ['v=spf1 -all', 'v=spf1 ~all'],
];
foreach ([
    'v=spf1 ip4:8.8.8.8 -all',
    'V=SPF1 IP4:8.8.8.99/24  ~all',
    'v=spf1 include:_spf.example.net -all',
    'v=spf1 redirect=_spf.example.net',
    'v=spf1 ip6:2001:4860::/32 +ip4:8.8.8.8/32 ?all',
    'v=spf1' . str_repeat(' include:_spf.example.net', 10) . ' -all',
] as $entry) {
    check("allowed by $entry", spf('8.8.8.8', $entry) === 'good');
}
foreach ([
    'v=spf1 -all',
    'v=spf1 ip4:8.8.8.9 -all',
    'v=spf1 -ip4:8.8.8.8 ip4:8.8.8.0/24 -all',
    'v=spf1 -all ip4:8.8.8.8',
    'v=spf1 redirect=_spf.example.net -all',
    'v=spf1 ip6:::/0 -all',
    // Receivers refuse the whole entry or skip the part.
    'v=spf1 a:8.8.8.8 -all',
    'v=spf1 ip4=8.8.8.8 -all',
    'v=spf1 ip4:8.8.8.8/33 -all',
    'v=spf1 ip4:8.8.8.8/032 -all',
    "v=spf1 ip4:8.8.8.8 -all\t",
    "v=spf1 ip4:8.8.8.8\n -all",
    'v=spf1 ip6:8.8.8.8 -all',
    'v=spf1 ip4:8.8.8.8 ipv4:8.8.8.9 -all',
    'v=spf1 ip4:8.8.8.8 redirect:_spf.example.net',
    'v=spf1 include:_spf.example.net include:missing.example.net -all',
    'v=spf1 ip4:8.8.8.8 include:twice.example.net -all',
    'v=spf1 ip4:8.8.8.8 include:loop.example.net -all',
    'v=spf1' . str_repeat(' include:_spf.example.net', 11) . ' -all',
    'v=spf1 ip4:8.8.8.8 exists:%{i}.example.net -all',
] as $entry) {
    check("not confirmed by $entry", spf('8.8.8.8', $entry) === 'open');
}
check('an IPv6 address is found in its range', spf('2001:4860::25', 'v=spf1 ip6:2001:4860::1/32 -all') === 'good');
check('an IPv6 address is not in an IPv4 range', spf('2001:4860::25', 'v=spf1 ip4:0.0.0.0/0 -all') === 'open');
check('nothing is told about a private network', spf('10.0.0.5', 'v=spf1 ip4:10.0.0.0/8 -all') === 'open');
check('an entry for everybody is wrong', spf('8.8.8.8', 'v=spf1 +all') === 'bad');

$rows = array_column(DnsCheck::run(), null, 'name');
check('the entry that was found is shown', $rows['SPF']['entries'] === ['v=spf1 +all'] && $rows['DMARC']['entries'] === [], $rows);
spf('8.8.8.8', "v=spf1 exp=\xff.example.net -all");
$entries = array_column(DnsCheck::last()['rows'] ?? [], 'entries', 'name')['SPF'] ?? [];
check('an entry with invalid characters does not lose the result', $entries === ['v=spf1 exp=?.example.net -all'], $entries);
check('DKIM is left out for a mail server whose key name is not known', !isset($rows['DKIM']), $rows);
Settings::update(['host' => 'smtp-relay.brevo.com']);
Zone::$texts['mail._domainkey.example.com'] = ['k=rsa; p=MIGfMA0'];
check('DKIM is checked for a known provider', array_column(DnsCheck::run(), 'state', 'name')['DKIM'] === 'good');

finish();
