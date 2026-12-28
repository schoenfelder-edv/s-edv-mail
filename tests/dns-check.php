<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use SchoenfelderEDV\Mail\Tests\Zone;

/**
 * Answers every DNS lookup of the plugin from the zone of this test. Like the function of PHP it returns false without an answer.
 */
function dns_get_record(string $name, int $type)
{
    $name = rtrim($name, '.');
    if (in_array($name, Zone::$down, true)) {
        trigger_error('dns_get_record(): A temporary server error occurred.', E_USER_WARNING);
        return false;
    }
    $rows = [];
    if ($type === DNS_TXT) {
        foreach (Zone::$texts[$name] ?? [] as $text) {
            $rows[] = ['type' => 'TXT', 'txt' => $text];
        }
    } elseif ($type === DNS_MX) {
        foreach (Zone::$servers[$name] ?? [] as $server) {
            $rows[] = ['type' => 'MX', 'target' => $server];
        }
    } else {
        foreach (Zone::$addresses[$name] ?? [] as $address) {
            $rows[] = str_contains($address, ':')
                ? ['type' => 'AAAA', 'ipv6' => $address]
                : ['type' => 'A', 'ip' => $address];
        }
    }
    return $rows;
}

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\DnsCheck;
use SchoenfelderEDV\Mail\Providers;
use SchoenfelderEDV\Mail\Settings;

require __DIR__ . '/bootstrap.php';

/**
 * What the name server of this test knows, by name.
 */
final class Zone
{
    public static array $texts = [];
    public static array $addresses = [];
    public static array $servers = [];

    /**
     * Names the server gives no answer for.
     */
    public static array $down = [];
}

/**
 * Result of the check for these settings and text entries, by name of the row. Other settings are those of a server
 * without a sign-in.
 */
function rows(array $settings, array $texts = []): array
{
    Settings::update(
        $settings + [
            'mailer' => Settings::SMTP,
            'host' => 'mail.example.net',
            'port' => 587,
            'encryption' => 'tls',
            'auth' => 'none',
            'from' => 'info@example.com',
            'enabled' => true,
        ],
    );
    foreach ($texts as $name => $entries) {
        Zone::$texts[$name] = (array) $entries;
    }
    return array_column(DnsCheck::run(), null, 'name');
}

/**
 * Result of the SPF check for a mail server at this address and this entry.
 */
function spf(string $host, string $entry): string
{
    return rows(['host' => $host], ['example.com' => $entry])['SPF']['state'];
}

/**
 * Result of the DKIM check for this entry, or an empty text without one.
 */
function dkim(string $entry): string
{
    return rows(['host' => 'smtp-relay.brevo.com'], ['mail._domainkey.example.com' => $entry])['DKIM']['state'] ?? '';
}

/**
 * The DMARC row for a sender domain with only these entries.
 */
function dmarc(string $domain, array $texts): array
{
    Zone::$texts = [];
    return rows(['from' => 'info@' . $domain], $texts)['DMARC'];
}

if (!function_exists('dns_get_record')) {
    reset_plugin();
    $rows = rows([]);
    check(
        'without lookups the check says so and stops',
        count($rows) === 1 &&
            $rows['SPF']['state'] === 'open' &&
            str_contains($rows['SPF']['text'], 'turned off DNS lookups'),
        $rows,
    );
    $status = DnsCheck::site_status();
    check(
        'without lookups Site Health reports no fault',
        $status['status'] === 'good' && str_contains($status['label'], 'could not be checked'),
        $status,
    );
    finish();
}

reset_plugin();
check(
    'an SPF entry that allows no server has to be changed',
    spf('mail.example.net', 'v=spf1 -all') === 'critical' && spf('mail.example.net', 'v=spf1 ~all ') === 'critical',
);
$status = DnsCheck::site_status();
check(
    'Site Health reports it',
    $status['status'] === 'recommended' && str_contains($status['label'], 'missing or wrong'),
    $status,
);
check(
    'for a mail service it says nothing',
    rows(['mailer' => 'brevo'], ['example.com' => 'v=spf1 -all'])['SPF']['state'] === 'found',
);
Zone::$texts = [
    '_spf-eu.ionos.com' => ['v=spf1 ip4:212.227.126.128/25 ip4:212.227.17.0/27 ?all'],
    '_spf.example.net' => ['v=spf1 ip4:8.8.8.0/24 -all'],
    'loop.example.net' => ['v=spf1 include:loop.example.net -all'],
    'twice.example.net' => ['v=spf1 -all', 'v=spf1 ~all'],
];
foreach (
    [
        'v=spf1 ip4:8.8.8.8 -all',
        'V=SPF1 IP4:8.8.8.99/24  ~all',
        'v=spf1 include:_spf.example.net -all',
        'v=spf1 redirect=_spf.example.net',
        'v=spf1 ip6:2001:4860::/32 +ip4:8.8.8.8/32 ?all',
        'v=spf1' . str_repeat(' include:_spf.example.net', 10) . ' -all',
    ] as $entry
) {
    check("allowed by $entry", spf('8.8.8.8', $entry) === 'good');
}
foreach (
    [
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
    ] as $entry
) {
    check("not confirmed by $entry", spf('8.8.8.8', $entry) === 'found');
}
check('an IPv6 address is found in its range', spf('2001:4860::25', 'v=spf1 ip6:2001:4860::1/32 -all') === 'good');
check('an IPv6 address is not in an IPv4 range', spf('2001:4860::25', 'v=spf1 ip4:0.0.0.0/0 -all') === 'found');
check('nothing is told about a private network', spf('10.0.0.5', 'v=spf1 ip4:10.0.0.0/8 -all') === 'found');
check('an entry for everybody is wrong', spf('8.8.8.8', 'v=spf1 +all') === 'bad');

// IONOS takes emails at an address that its SPF record does not name.
foreach (
    ['v=spf1 include:_spf-eu.ionos.com include:_spf.example.net ~all', 'v=spf1 redirect=_spf-eu.ionos.com'] as $entry
) {
    check("the servers of IONOS are allowed by $entry", spf('smtp.ionos.de', $entry) === 'good');
}
foreach (
    ['v=spf1 include:_spf.example.net ~all', 'v=spf1 ip4:212.227.17.0/27 -all', 'v=spf1 -all include:_spf-eu.ionos.com'] as $entry
) {
    check("the servers of IONOS are not confirmed by $entry", spf('smtp.ionos.de', $entry) === 'found');
}
check(
    'the sign-in address of IONOS proves nothing',
    (Zone::$addresses['smtp.ionos.de'] = ['213.165.67.97']) &&
        spf('smtp.ionos.de', 'v=spf1 ip4:213.165.67.97 -all') === 'found',
);
$row = rows(['host' => 'smtp.ionos.de'], ['example.com' => 'other text'])['SPF'];
check(
    'a missing entry names the part of the provider, not a finished entry',
    $row['state'] === 'bad' &&
        str_contains($row['text'], 'include:_spf-eu.ionos.com') &&
        str_contains($row['text'], 'every other service') &&
        !str_contains($row['text'], 'v=spf1'),
    $row,
);
check(
    'parts after the first one with all count for nothing',
    spf('8.8.8.8', 'v=spf1 -all +all') === 'found' && spf('8.8.8.8', 'v=spf1 ~all all') === 'found',
);
check('all without a sign lets everybody send', spf('8.8.8.8', 'v=spf1 all') === 'bad');

// Providers with a known name for their servers, and others where only the address of the server can be compared.
foreach (
    [
        'smtp.strato.de' => '_spf.strato.com',
        'smtp.office365.com' => 'spf.protection.outlook.com',
        'smtp.gmail.com' => '_spf.google.com',
    ] as $host => $name
) {
    Zone::$texts[$name] = ['v=spf1 ip4:8.8.4.0/24 -all'];
    check("the entry of the provider covers $host", spf($host, "v=spf1 include:$name ~all") === 'good');
}
foreach (['w0123456.kasserver.com', 'mail.your-server.de', 'mx2f1a.netcup.net'] as $host) {
    Zone::$addresses[$host] = ['8.8.4.4'];
    check("a foreign entry does not approve $host", spf($host, 'v=spf1 include:_spf.example.net ~all') === 'found');
    check(
        "the address of $host is approved",
        spf($host, 'v=spf1 include:_spf.example.net ip4:8.8.4.4 ~all') === 'good',
    );
}
Zone::$addresses['mail.example.net'] = ['8.8.8.8', '2001:4860::25'];
Zone::$servers['example.com'] = ['mail.example.net'];
check('an own server is allowed as mail exchanger', spf('mail.example.net', 'v=spf1 mx -all') === 'good');
Zone::$servers['example.com'] = array_merge(
    ['mail.example.net'],
    array_map(static fn(int $i): string => "mx$i.example.net", range(1, 10)),
);
foreach (range(1, 10) as $i) {
    Zone::$addresses["mx$i.example.net"] = ['8.8.4.' . $i];
}
check(
    'more mail exchangers than a receiver looks up confirm nothing',
    spf('mail.example.net', 'v=spf1 mx -all') === 'found',
);
Zone::$servers['example.com'] = ['mail.example.net'];
check('an own server is allowed by its name', spf('mail.example.net', 'v=spf1 a:mail.example.net -all') === 'good');
check('both addresses of a server have to be allowed', spf('mail.example.net', 'v=spf1 ip4:8.8.8.8 -all') === 'found');
Zone::$addresses['mail.example.net'] = ['8.8.8.8', '10.0.0.5'];
check('one private address leaves the question open', spf('mail.example.net', 'v=spf1 mx -all') === 'found');

// The technical sender address has another domain or is not known.
$ionos = ['example.com' => 'v=spf1 include:_spf-eu.ionos.com ~all'];
$row = rows(['mailer' => Settings::WEBSERVER, 'host' => 'smtp.ionos.de'], $ionos)['SPF'];
check(
    'the web server is not judged by an old mail server',
    $row['state'] === 'found' && !str_contains($row['text'], 'IONOS') && !str_contains($row['text'], 'ionos'),
    $row,
);
check(
    'a missing entry is no proven fault of the web server',
    !isset(rows(['mailer' => Settings::WEBSERVER, 'host' => 'smtp.ionos.de'], ['example.com' => []])['SPF']),
);
foreach (array_keys(Providers::all()) as $service) {
    check("the entry is not judged for $service", rows(['mailer' => $service], $ionos)['SPF']['state'] === 'found');
    check(
        "a missing entry is no fault for $service",
        !isset(rows(['mailer' => $service], ['example.com' => []])['SPF']),
    );
}
foreach (
    [
        'smtp-relay.brevo.com',
        'in-v3.mailjet.com',
        'smtp.resend.com',
        'smtp.sendgrid.net',
        'smtp.eu.mailgun.org',
        'smtp.postmarkapp.com',
        'mail.smtp2go.com',
        'email-smtp.eu-central-1.amazonaws.com',
    ] as $host
) {
    check("a missing entry is no fault for $host", !isset(rows(['host' => $host])['SPF']));
}

// An SMTP server can send with another address for bounces. Receivers then look at its domain.
$bounces = ['host' => '8.8.8.8', 'bounce_to' => 'bounce@Other.example'];
$allowed = 'v=spf1 ip4:8.8.8.8 -all';
$rows = rows($bounces, ['example.com' => [], 'other.example' => $allowed, '_dmarc.example.com' => 'v=DMARC1; p=none']);
check(
    'the entry of the domain for bounces counts',
    !isset($rows['SPF']) && $rows['SPF (other.example)']['state'] === 'good' && $rows['DMARC']['state'] === 'good',
    $rows,
);
check(
    'the row says why it names another domain',
    str_contains($rows['SPF (other.example)']['text'], 'address that undeliverable emails return to'),
    $rows,
);
$rows = rows($bounces, ['example.com' => $allowed, 'other.example' => 'v=spf1 -all']);
check(
    'a good entry of the sender domain does not hide a wrong one',
    !isset($rows['SPF']) && $rows['SPF (other.example)']['state'] === 'critical',
    $rows,
);
Settings::update(['bounce_to' => 'bounce@third.example']);
check('the kept result ends with another domain for bounces', DnsCheck::last() === []);
check(
    'an address for bounces of the same domain changes nothing',
    rows(['host' => '8.8.8.8', 'bounce_to' => 'bounce@example.com'])['SPF']['state'] === 'good',
);
foreach ([['mailer' => 'brevo'], ['mailer' => Settings::WEBSERVER], ['host' => 'smtp-relay.brevo.com']] as $way) {
    check('the address for bounces does not count for ' . current($way), isset(rows($way + $bounces)['SPF']));
}
Settings::update(['bounce_to' => '']);
Zone::$texts['_dmarc.example.com'] = [];

// Another plugin may answer the lookup, but only with a list of texts.
$answer = [['txt' => 'v=spf1 +all']];
$filter = static function ($given, string $name) use (&$answer) {
    return $name === 'example.com' ? $answer : $given;
};
add_filter('s_edv_mail_dns_texts', $filter, 10, 2);
check('an answer that is no list of texts is ignored', spf('8.8.8.8', $allowed) === 'good');
$answer = ['v=spf1 +all'];
check('a list of texts replaces the lookup', spf('8.8.8.8', $allowed) === 'bad');
remove_filter('s_edv_mail_dns_texts', $filter);

spf('8.8.8.8', 'v=spf1 +all');
$rows = array_column(DnsCheck::run(), null, 'name');
check(
    'the entry that was found is shown',
    $rows['SPF']['entries'] === ['v=spf1 +all'] && $rows['DMARC']['entries'] === [],
    $rows,
);
spf('8.8.8.8', "v=spf1 exp=\xff.example.net -all");
$entries = array_column(DnsCheck::last()['rows'] ?? [], 'entries', 'name')['SPF'] ?? [];
check(
    'an entry with invalid characters does not lose the result',
    $entries === ['v=spf1 exp=?.example.net -all'],
    $entries,
);
check('DKIM is left out for a mail server whose key name is not known', !isset($rows['DKIM']), $rows);
Settings::update(['host' => 'smtp-relay.brevo.com']);
check('a DKIM key that was not found is no warning', !in_array('DKIM', array_column(DnsCheck::run(), 'name'), true));
/**
 * Public part of a new RSA key as it stands in a DKIM record.
 */
function public_key(int $bits): string
{
    $key = openssl_pkey_get_details(
        openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]),
    )['key'];
    return (string) preg_replace('/-----[^-]+-----|\s+/', '', $key);
}

$key = public_key(2048);
check('a complete RSA key is confirmed', dkim('v=DKIM1; k=rsa; p=' . $key) === 'good');
check('a key split by spaces is confirmed', dkim('v=DKIM1; p=' . chunk_split($key, 100, ' ')) === 'good');
check('an Ed25519 key is confirmed', dkim('v=DKIM1; k=ed25519; p=' . base64_encode(str_repeat('k', 32))) === 'good');
foreach (
    [
        'v=DKIM1; p=A',
        'k=rsa; p=MIGfMA0',
        'v=DKIM1; p=' . substr($key, 0, 200),
        'v=DKIM1; k=ed25519; p=QUJD',
        "v=DKIM2; p=$key",
        "v=DKIM1; s=tlsrpt; p=$key",
    ] as $entry
) {
    check('no key is confirmed by ' . substr($entry, 0, 40), dkim($entry) === 'found');
}
check('a withdrawn key proves nothing', dkim('v=DKIM1; p=') === '');

$rule = 'v=DMARC1; p=reject; sp=none';
$row = dmarc('sub.example.com', ['_dmarc.example.com' => $rule]);
check(
    'a subdomain follows the rule for subdomains',
    $row['state'] === 'good' &&
        str_contains($row['text'], 'rule none') &&
        str_contains($row['text'], 'record of example.com'),
    $row,
);
check(
    'the domain itself follows its own rule',
    str_contains(dmarc('example.com', ['_dmarc.example.com' => $rule])['text'], 'rule reject'),
);
check(
    'a stricter rule for subdomains is seen',
    str_contains(
        dmarc('sub.example.com', ['_dmarc.example.com' => 'v=DMARC1; p=none; sp=reject'])['text'],
        'rule reject',
    ),
);
$row = dmarc('sub.example.com', ['_dmarc.example.com' => $rule, '_dmarc.sub.example.com' => 'v=DMARC1; p=quarantine']);
check(
    'the own entry comes before the one above',
    str_contains($row['text'], 'rule quarantine') && !str_contains($row['text'], 'record of'),
    $row,
);
check(
    'a valid entry with spaces is read',
    dmarc('example.com', ['_dmarc.example.com' => 'v = DMARC1 ; p = reject'])['state'] === 'good',
);
foreach (['p=reject; np=none', 'p=reject; psd=y', 'p=reject; t=y', 'p=reject; pct=0'] as $tags) {
    check(
        "the rule stays open with $tags",
        dmarc('sub.example.com', ['_dmarc.example.com' => "v=DMARC1; $tags"])['state'] === 'found',
    );
}
check(
    'entries on several levels leave the rule open',
    dmarc('a.b.example.com', ['_dmarc.example.com' => $rule, '_dmarc.b.example.com' => $rule])['state'] === 'found',
);
check(
    'an invalid rule is a fault',
    dmarc('example.com', ['_dmarc.example.com' => 'v=DMARC1; p=none-x'])['state'] === 'bad',
);
check('two entries are a fault', dmarc('example.com', ['_dmarc.example.com' => [$rule, $rule]])['state'] === 'bad');
$row = dmarc('sub.example.com', []);
check(
    'a missing entry is named with its full name',
    $row['state'] === 'bad' && str_contains($row['text'], '_dmarc.sub.example.com'),
    $row,
);
check(
    'an international domain is checked in its DNS form',
    dmarc('xn--mller-kva.example', ['_dmarc.xn--mller-kva.example' => $rule])['state'] === 'good',
);
check(
    'a domain with umlauts is looked up in its DNS form',
    dmarc('müller.example', ['_dmarc.xn--mller-kva.example' => $rule])['state'] === 'good',
);

// Nobody can change the entries of a mailbox provider. An own domain at the same provider is judged as usual.
Zone::$texts = [];
check(
    'nothing is asked for a domain of a mailbox provider',
    rows(['from' => 'someone@web.de', 'host' => 'smtp.web.de']) === [],
);
$row = rows(['from' => 'someone@gmx.de', 'host' => 'mail.gmx.net'], ['gmx.de' => 'v=spf1 ip4:8.8.8.8 -all'])['SPF'];
check(
    'the domain of a mailbox provider is no fault',
    $row['state'] === 'found' && str_contains($row['text'], 'mail provider'),
    $row,
);
check('an own domain at the same provider is judged', rows(['host' => 'mail.gmx.net'])['SPF']['state'] === 'bad');

// A name server that does not answer is no fault of the domain.
Zone::$texts = ['example.com' => ['v=spf1 include:_spf.example.net -all']];
Zone::$down = ['_spf.example.net'];
check('a part without an answer leaves the question open', rows([])['SPF']['state'] === 'found');
Zone::$down = ['example.com'];
$rows = rows([]);
check(
    'without an answer nothing is said to be missing',
    array_keys($rows) === ['SPF'] && $rows['SPF']['state'] === 'open',
    $rows,
);
$status = DnsCheck::site_status();
check(
    'without an answer Site Health reports no fault',
    $status['status'] === 'good' && str_contains($status['label'], 'could not be checked'),
    $status,
);
Zone::$texts = ['example.com' => ['v=spf1 mx -all']];
Zone::$down = ['_dmarc.example.com'];
$rows = rows([]);
check(
    'only DMARC without an answer leaves the SPF result and names no missing entry',
    $rows['SPF']['state'] === 'found' && ($rows['DMARC']['state'] ?? 'open') === 'open',
    $rows,
);
Zone::$down = [];
rows([], ['_dmarc.example.com' => $rule]);
$status = DnsCheck::site_status();
check(
    'Site Health names a check that is incomplete',
    $status['status'] === 'good' && str_contains($status['label'], 'in part'),
    $status,
);
rows([], ['example.com' => 'v=spf1 +all']);
check('Site Health reports a proven fault', DnsCheck::site_status()['status'] === 'recommended');

// The way Site Health asks for it
$listed = static fn(): array => apply_filters('site_status_tests', ['direct' => [], 'async' => []])['async'][
    's_edv_mail_dns'
] ?? [];
Settings::update(['enabled' => false]);
check('Site Health leaves the check out while sending is off', $listed() === [], $listed());
Settings::update(['enabled' => true]);
$request = new \WP_REST_Request('GET', '/s-edv-mail/v1/dns');
check(
    'it asks the address that runs the check',
    ($listed()['test'] ?? '') === rest_url('s-edv-mail/v1/dns') && ($listed()['has_rest'] ?? false) === true,
    $listed(),
);
$status = [rest_do_request($request)->get_status()];
$may = static fn(array $rights): array => ['view_site_health_checks' => true] + $rights;
add_filter('user_has_cap', $may);
wp_set_current_user(1);
$answer = rest_do_request($request);
wp_set_current_user(0);
remove_filter('user_has_cap', $may);
$status[] = $answer->get_status();
check(
    'only people who may see Site Health get an answer there',
    $status === [401, 200] && ($answer->get_data()['status'] ?? '') === 'recommended',
    [$status, $answer->get_data()],
);

// The kept result belongs to one domain and one way of sending.
foreach (
    [['host' => 'mail.example.org'], ['from' => 'info@example.org'], ['mailer' => Settings::WEBSERVER]] as $change
) {
    rows([]);
    Settings::update($change);
    check('the kept result ends with a new ' . key($change), DnsCheck::last() === []);
}
rows([], ['example.com' => 'v=spf1 +all']);
check(
    'a repeated check sees a changed entry',
    rows([], ['example.com' => 'v=spf1 mx -all'])['SPF']['state'] === 'found' &&
        DnsCheck::last()['rows'][0]['state'] === 'found',
);

finish();
