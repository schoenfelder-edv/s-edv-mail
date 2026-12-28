<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Alerts;
use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Mailer;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\TestMail;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

/**
 * Form values of a new connection to a mail server, as the browser sends them. Server and password are made up.
 */
function new_connection(array $change = []): array
{
    return $change + [
        'label' => 'Spare',
        'mailer' => 'smtp',
        'host' => 'spare.example.test',
        'port' => '587',
        'encryption' => 'tls',
        'auth' => 'password',
        'username' => 'spare@example.test',
        'password' => 'made-up-password',
        'from' => '',
        'api_key' => '',
        'api_secret' => '',
        'api_domain' => '',
        'api_region' => '',
    ];
}

/**
 * Key of the connection the saved rules choose for an email with this recipient and this sender. Nothing is sent.
 */
function chosen(string $to, string $from): string
{
    Connections::load_mailer();
    $mailer = new Mailer(true);
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom($from, '', false);
    $mailer->addAddress($to);
    Connections::configure($mailer);
    return $mailer->s_edv_mail_connection;
}

reset_plugin();
Settings::save_setup(server_setup());

// A new connection
$errors = Connections::save([
    'new' => new_connection(['password' => '', 'backup' => '1', 'api_key' => 'made-up-key-4711']),
]);
check(
    'a refused connection keeps its entries without password and key',
    count($errors) === 1 &&
        Connections::stored() === [] &&
        Settings::get()['backup'] === '' &&
        Connections::$rejected['host'] === 'spare.example.test' &&
        Connections::$rejected['username'] === 'spare@example.test' &&
        Connections::$rejected['backup'] === '1' &&
        array_intersect_key(Connections::$rejected, array_flip(Connections::SECRETS)) === [],
    [$errors, Connections::$rejected],
);
$errors = Connections::save(['new' => new_connection(['label' => '', 'host' => ''])]);
check(
    'user name and password alone are not dropped without a word',
    count($errors) === 1 && Connections::$rejected['username'] === 'spare@example.test',
    $errors,
);
$errors = Connections::save(['new' => new_connection(['backup' => '1']), 'backup' => '']);
check(
    'one save adds a connection and makes it the backup connection',
    $errors === [] &&
        Settings::get()['backup'] === 'spare' &&
        isset(Connections::all()['spare']) &&
        Connections::$rejected === [],
    $errors,
);
$empty = new_connection(['label' => '', 'host' => '', 'username' => '', 'password' => '', 'backup' => '1']);
$errors = Connections::save(['new' => $empty, 'backup' => '']);
check(
    'a ticked box in an empty form adds and changes nothing',
    $errors === [] && count(Connections::stored()) === 1 && Settings::get()['backup'] === '',
    $errors,
);

$rule = ['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'spare'];
Connections::save(['routes' => [$rule]]);
$errors = [];
$key = Connections::add_backup(new_connection(['label' => 'Second spare', 'host' => 'second.example.test']), $errors);
check(
    'the backup connection is set up in one step and the rules stay',
    $errors === [] &&
        $key === 'second-spare' &&
        Settings::get()['backup'] === $key &&
        Settings::get()['routes'] === [$rule] &&
        count(Connections::stored()) === 2,
    [$errors, $key, Settings::get()['routes']],
);
Alerts::save(['email_to' => 'owner@example.test', 'email_connection' => 'spare']);
$uses = [Connections::dependents('spare'), Connections::dependents('second-spare'), Connections::dependents('third')];
check(
    'before a connection is deleted everything that uses it is named',
    count($uses[0]) === 2 &&
        str_starts_with($uses[0][0], '1 routing rule leads to it') &&
        str_starts_with($uses[0][1], 'The alert emails use it') &&
        count($uses[1]) === 1 &&
        str_starts_with($uses[1][0], 'It is the backup connection.') &&
        $uses[2] === [],
    $uses,
);
$key = Connections::add_backup(new_connection(['password' => '']), $errors);
check(
    'a refused backup connection changes nothing',
    $key === '' &&
        count($errors) === 1 &&
        Connections::$rejected['label'] === 'Spare' &&
        Settings::get()['backup'] === 'second-spare' &&
        count(Connections::stored()) === 2,
    $errors,
);

// Connections from code
reset_plugin();
Settings::save_setup(server_setup());
$code = static fn(): array => array_fill_keys(
    ['code', 'smtp-example-test'],
    new_connection(['label' => 'From code', 'host' => 'code.example.test']),
);
add_filter('s_edv_mail_connections', $code);
Connections::save(['new' => new_connection(['label' => 'Code'])]);
check(
    'a new connection does not hide behind one from code',
    array_keys(Connections::stored()) === ['code-2'] && Connections::all()['code-2']['host'] === 'spare.example.test',
    array_keys(Connections::stored()),
);
Connections::promote('code-2', server_setup());
check(
    'neither does the former main connection',
    array_keys(Connections::stored()) === ['smtp-example-test-2'] && Settings::get()['host'] === 'spare.example.test',
    array_keys(Connections::stored()),
);
$form = [
    'backup' => 'code',
    'routes' => [
        ['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'code'],
        ['type' => 'subject', 'pattern' => 'Order', 'connection' => 'smtp-example-test-2'],
    ],
];
Connections::save($form);
remove_filter('s_edv_mail_connections', $code);
$errors = Connections::save($form);
check(
    'a rule and the backup connection stay while the code is turned off',
    $errors === [] && Settings::get()['backup'] === 'code' && Settings::get()['routes'] === $form['routes'],
    [$errors, Settings::get()['routes']],
);
$key = Connections::add_backup(new_connection(['label' => 'Code']), $errors);
check(
    'a new connection does not take over the rule of the missing one',
    $errors === [] && $key === 'code-2' && Settings::get()['routes'] === $form['routes'],
    [$errors, $key],
);
$errors = Connections::save(
    ['connections' => ['smtp-example-test-2' => ['delete' => '1']], 'backup' => 'smtp-example-test-2'] + $form,
);
check(
    'a deleted connection takes its rule along',
    count($errors) === 1 && Settings::get()['backup'] === '' && Settings::get()['routes'] === [$form['routes'][0]],
    [$errors, Settings::get()['routes']],
);
$errors = Connections::save(['routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'nobody']]]);
check(
    'a connection nothing has named before is refused',
    count($errors) === 1 && Settings::get()['routes'] === [],
    $errors,
);

// Rules that cannot match at the moment
reset_plugin();
Settings::save_setup(['force_from' => 1] + server_setup());
$sender = ['type' => 'sender', 'pattern' => 'shop@example.test', 'connection' => Connections::PRIMARY];
Connections::save([
    'routes' => [['type' => 'subject', 'pattern' => 'Invoice', 'connection' => Connections::PRIMARY], $sender],
]);
$errors = Connections::save(['routes' => [['pattern' => ''] + $sender, $sender]]);
check(
    'a rule that is saved is a hint and no problem, under its new number',
    $errors === [] &&
        count(Connections::$hints) === 1 &&
        Settings::get()['routes'] === [$sender] &&
        Connections::$hints[0] === sprintf(__('Rule %1$d: %2$s', 's-edv-mail'), 1, Connections::rule_problem($sender)),
    [$errors, Connections::$hints],
);

// Unusual addresses
Settings::update(['force_from' => false]);
$way = Connections::preview('a..b@example.com', 'Hello', 'test.@example.com', '');
check('an address WordPress accepts can be tried', $way['rule'] === [], $way);
Connections::save(['new' => new_connection()]);
// Without this function WordPress itself refuses addresses with umlauts, so only the technical form gets to the rules.
$domain = function_exists('idn_to_ascii') ? 'müller.example' : 'xn--mller-kva.example';
foreach (
    [
        'domain' => ['müller.example', '@Müller.example', 'xn--mller-kva.example'],
        'recipient' => ['info@müller.example', 'Info@MÜLLER.example', 'info@xn--mller-kva.example'],
        'sender' => ['shop@müller.example', 'shop@xn--mller-kva.example'],
    ] as $type => $patterns
) {
    foreach ($patterns as $pattern) {
        $rule = ['type' => $type, 'pattern' => $pattern, 'connection' => 'spare'];
        Connections::save(['routes' => [$rule]]);
        check(
            "$type $pattern: the rule matches both forms of the domain",
            Connections::$hints === [] &&
                Settings::get()['routes'][0]['pattern'] === $pattern &&
                chosen("info@$domain", "shop@$domain") === 'spare' &&
                chosen('info@xn--mller-kva.example', 'shop@xn--mller-kva.example') === 'spare' &&
                chosen('info@mueller.example', 'shop@mueller.example') === Connections::PRIMARY &&
                Connections::preview('info@müller.example', '', 'shop@müller.example', '')['rule'] !== [],
            [Connections::$hints, chosen("info@$domain", "shop@$domain")],
        );
    }
}

// Rules about the sending plugin
reset_plugin();
Settings::save_setup(server_setup());
Connections::save(['new' => new_connection()]);
foreach (
    [
        'woocommerce' => ['woocommerce', 'WooCommerce'],
        'hello' => ['hello', 'Hello.php'],
        'Old-Plugin' => ['old-plugin'],
        'WordPress' => ['wordpress'],
    ] as $source => $patterns
) {
    foreach ($patterns as $pattern) {
        Settings::update(['routes' => [['type' => 'source', 'pattern' => $pattern, 'connection' => 'spare']]]);
        $way = Connections::preview('a@example.test', '', '', $source);
        check(
            "the rule for $pattern matches emails from $source",
            $way['connection'] === 'Spare' && $way['rule']['number'] === 1,
            $way,
        );
    }
}
foreach (
    ['woocommerce-germanized' => 'woocommerce', 'my-php' => 'my', 'hello' => 'hello.php.php', '' => 'woocommerce'] as $source => $pattern
) {
    Settings::update(['routes' => [['type' => 'source', 'pattern' => $pattern, 'connection' => 'spare']]]);
    $way = Connections::preview('a@example.test', '', '', $source);
    check(
        "the rule for $pattern does not match emails from " . ($source ?: 'an unknown source'),
        $way['connection'] === 'Main connection' && $way['rule'] === [],
        $way,
    );
}
$problems = array_map(
    static fn(string $pattern): string => Connections::rule_problem(['type' => 'source', 'pattern' => $pattern]),
    ['wordpress', 'S-EDV-Mail', 's-edv-mail.php', 'not-installed'],
);
check(
    'only a plugin that is not installed gets a hint, however its name is written',
    array_slice($problems, 0, 3) === ['', '', ''] && str_contains($problems[3], 'No installed plugin'),
    $problems,
);

// A rule that leads to a connection whose password cannot be read any more
reset_plugin();
Settings::save_setup(service_setup());
update_option(Connections::OPTION, [
    'spare' => ['label' => 'Office server', 'password' => 'unreadable'] + new_connection(),
    'second' => ['label' => 'Second', 'mailer' => 'resend', 'api_key' => Vault::lock('made-up-key-4712'), 'from' => ''],
]);
$rules = [
    ['type' => 'subject', 'pattern' => 'Order', 'connection' => Connections::PRIMARY],
    ['type' => 'subject', 'pattern' => 'Invoice', 'connection' => 'spare'],
    ['type' => 'subject', 'pattern' => 'Offer', 'connection' => 'gone'],
];
Settings::update(['routes' => $rules]);
answer(200, ['id' => 'accepted']);
$sent = wp_mail('a@example.test', 'Invoice', 'Text');
$problem = last_entry()['details']['problem'];
check(
    'an email for an unusable connection fails instead of taking another way',
    !$sent &&
        Run::$requests === [] &&
        last_entry()['failure'] === 'configuration' &&
        $problem['reason'] === 'rule_target',
    last_entry(),
);
check(
    'the log names the rule and the connection',
    str_contains($problem['message'], 'Rule 2') && str_contains($problem['message'], '“Office server”'),
    $problem,
);
wp_mail('a@example.test', 'Offer', 'Text');
$problem = last_entry()['details']['problem'];
check(
    'a connection that is gone is named by its key',
    str_contains($problem['message'], 'Rule 3') && str_contains($problem['message'], '“gone”'),
    $problem,
);
check(
    'the next email without such a rule goes out',
    wp_mail('a@example.test', 'Order', 'Text') && count(Run::$requests) === 1 && last_entry()['failure'] === '',
    last_entry(),
);
Settings::update(['backup' => 'second']);
$sent = wp_mail('a@example.test', 'Invoice', 'Text');
$details = last_entry()['details'];
check(
    'the backup connection takes over for an unusable one',
    $sent &&
        count(Run::$requests) === 2 &&
        $details['connection'] === 'second' &&
        $details['first_problem']['reason'] === 'rule_target',
    last_entry(),
);

// The name of the web server as sending method
reset_plugin();
Settings::save_setup(server_setup());
$errors = Connections::save([
    'new' => new_connection([
        'label' => '',
        'mailer' => Settings::WEBSERVER,
        'host' => '',
        'username' => '',
        'password' => '',
    ]),
]);
check(
    'a connection through the web server gets a name of its own',
    $errors === [] && array_slice(Connections::labels(), 1) === ['web-server-php-mail' => 'Web server (PHP mail)'],
    [$errors, Connections::labels()],
);
reset_plugin();
Settings::save_setup(['mailer' => Settings::WEBSERVER, 'from' => 'sender@example.test', 'enabled' => 1]);
Connections::load_mailer();
$mailer = new Mailer(true);
foreach (['', 'bounces@example.test'] as $chosen) {
    $mailer->Sender = $chosen;
    Connections::configure($mailer);
    check(
        'through the web server bounces go where they go without the plugin' .
            ($chosen !== '' ? ', also to an address of another plugin' : ''),
        $mailer->Mailer === 'mail' && $mailer->Sender === $chosen,
        [$mailer->Mailer, $mailer->Sender],
    );
}
Connections::save(['new' => new_connection()]);
Alerts::save(['email_to' => 'owner@example.test', 'email_connection' => 'spare']);
$errors = Connections::promote('spare', server_setup());
check(
    'so does the web server when another connection takes its place',
    $errors === [] &&
        Settings::get()['host'] === 'spare.example.test' &&
        Connections::$promoted['kept'] === 'Web server (PHP mail)' &&
        array_column(Connections::stored(), 'mailer', 'label') === ['Web server (PHP mail)' => Settings::WEBSERVER],
    [$errors, Connections::stored()],
);
check(
    'alert emails that used it now use the main connection',
    Alerts::stored()['email']['connection'] === Connections::PRIMARY && Alerts::connection_problem() === '',
    Alerts::stored()['email'],
);

// The sender of the former main connection
$kept = [];
foreach (['new@example.test', 'Sender@example.test'] as $typed) {
    reset_plugin();
    Settings::save_setup(server_setup());
    Connections::save(['new' => new_connection()]);
    $errors = Connections::promote('spare', ['from' => $typed] + server_setup());
    $kept[] = [$errors, Settings::get()['from'], Connections::stored()['smtp-example-test']['from']];
}
check(
    'the former main connection keeps its sender when another one is typed with the change',
    $kept === [[[], 'new@example.test', 'sender@example.test'], [[], 'Sender@example.test', '']],
    $kept,
);

// Two connections with the same name
reset_plugin();
Settings::save_setup(server_setup());
Connections::save(['new' => new_connection()]);
$names = [Connections::labels()['spare']];
Connections::save(['new' => new_connection()]);
$names[] = array_slice(Connections::labels(), 1);
Connections::save(['connections' => ['spare-2' => new_connection(['label' => 'Main connection'])]]);
$names[] = Connections::labels();
check(
    'connections with the same name are told apart by their keys',
    $names === [
        'Spare',
        ['spare' => 'Spare (spare)', 'spare-2' => 'Spare (spare-2)'],
        [
            Connections::PRIMARY => 'Main connection',
            'spare' => 'Spare',
            'spare-2' => 'Main connection (spare-2)',
        ],
    ],
    $names,
);

// A connection is deleted while its test email is on the way
reset_plugin();
Settings::save_setup(server_setup());
$tested = TestMail::send('reader@example.test', 'gone');
check(
    'the test of a connection that was deleted meanwhile fails with a reason',
    !$tested['sent'] && last_entry()['failure'] === 'configuration',
    $tested,
);

finish();
