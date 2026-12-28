<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Connections;
use SchoenfelderEDV\Mail\Flash;
use SchoenfelderEDV\Mail\Mailer;
use SchoenfelderEDV\Mail\OAuthFlow;
use SchoenfelderEDV\Mail\Queue;
use SchoenfelderEDV\Mail\Settings;
use SchoenfelderEDV\Mail\Vault;

require __DIR__ . '/bootstrap.php';

// The sign-in sends its fields as a list, the tests note the body of a request as text.
add_filter(
    'http_request_args',
    static fn(array $arguments): array => ['body' => http_build_query((array) $arguments['body'])] + $arguments,
);

/**
 * Starts a sign-in with a Google account in this browser and returns its state value. Client data is made up.
 */
function sign_in(bool $enabled, bool $turn_on): string
{
    reset_plugin();
    wp_set_current_user(1);
    Flash::take(1);
    Settings::update([
        'mailer' => Settings::SMTP,
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'encryption' => 'tls',
        'auth' => 'google',
        'from' => 'person@example.test',
        'username' => 'person@example.test',
        'oauth_client_id' => 'client-1',
        'oauth_client_secret' => Vault::lock('made-up-secret'),
        'oauth_refresh_token' => $enabled ? Vault::lock('old-token') : '',
        'enabled' => $enabled,
    ]);
    $start = OAuthFlow::start($turn_on);
    $_COOKIE[OAuthFlow::COOKIE] = $start['browser'];
    parse_str((string) wp_parse_url($start['url'], PHP_URL_QUERY), $query);
    return $query['state'];
}

/**
 * The message the person who signed in sees next.
 */
function message(): string
{
    return implode(' ', array_column(Flash::take(1), 'message'));
}

/**
 * Starts over with a connected account that has no access token yet, and returns its data.
 */
function connected(array $change = []): array
{
    sign_in(true, false);
    Settings::update($change);
    OAuthFlow::forget();
    return Settings::oauth();
}

$tokens = ['access_token' => 'made-up-access', 'refresh_token' => 'made-up-refresh', 'expires_in' => 3600];
// Before WordPress 6.9 there is no sign-in with an account, so sending stays off.
$possible = Connections::oauth_available();
check(
    'WordPress brings the interface for it from version 6.9 on',
    $possible === version_compare(get_bloginfo('version'), '6.9', '>='),
    get_bloginfo('version'),
);

$state = sign_in(false, true);
answer(200, $tokens);
$step = OAuthFlow::complete($state, 'code');
check(
    'a sign-in started for it turns sending on and leads to the test',
    $step === ($possible ? 'test' : 'sender') &&
        Settings::enabled() === $possible &&
        Settings::get()['oauth_refresh_token'] !== '',
    $step,
);
check('the message says that sending is on', str_contains(message(), $possible ? 'sending is on' : 'Turn on sending'));
check('a sign-in counts only once', OAuthFlow::complete($state, 'code') === '' && message() === '');

add_filter('wp_redirect', static function (string $address): string {
    throw new \RuntimeException($address);
});
$state = sign_in(false, true);
$request = new \WP_REST_Request('GET', '/s-edv-mail/v1/oauth');
$request->set_param('state', $state);
$request->set_param('code', 'code');
$address = '';
try {
    rest_do_request($request);
} catch (\RuntimeException $redirect) {
    $address = $redirect->getMessage();
}
check(
    'the way back from the provider leads to the next step',
    str_ends_with($address, 'page=s-edv-mail-setup&step=' . ($possible ? 'test' : 'sender')),
    $address,
);

// A dashboard with an address of its own. The browser sends the cookie only there.
$request->set_param('state', sign_in(false, true));
$request->set_param('code', 'code/1');
unset($_COOKIE[OAuthFlow::COOKIE]);
$answer = rest_do_request($request);
check(
    'without the cookie of the browser the way back ends with a message',
    $answer->get_status() === 400 &&
        ($answer->get_data()['message'] ?? '') ===
            'This sign-in link is no longer valid. Start the connection again from the settings.',
    $answer->get_data(),
);
$elsewhere = static fn(string $url, string $path): string => 'https://dashboard.example.test/wp-admin/' . $path;
add_filter('admin_url', $elsewhere, 10, 2);
$address = '';
try {
    rest_do_request($request);
} catch (\RuntimeException $redirect) {
    $address = $redirect->getMessage();
}
remove_filter('admin_url', $elsewhere);
parse_str((string) wp_parse_url($address, PHP_URL_QUERY), $query);
check(
    'with a dashboard at another address the browser is sent there first',
    str_starts_with($address, 'https://dashboard.example.test/wp-admin/admin-post.php?') &&
        $query === ['action' => 's_edv_mail_oauth_return', 'state' => $request->get_param('state'), 'code' => 'code/1'],
    $address,
);

$state = sign_in(false, false);
$step = OAuthFlow::complete($state, 'code');
check(
    'without it sending stays off',
    $step === 'sender' && !Settings::enabled() && str_contains(message(), 'Turn on sending'),
    $step,
);

$state = sign_in(true, false);
$step = OAuthFlow::complete($state, 'code');
$text = message();
check(
    'connecting again while sending is on does not ask to turn it on',
    !$possible || ($step === 'test' && Settings::enabled() && !str_contains($text, 'Turn on')),
    [$step, $text],
);

$state = sign_in(true, false);
Settings::update(['queue' => true]);
wp_mail('a@example.test', 'Waiting', 'Text');
// This is how the queue leaves an email after a refused sign-in.
$wpdb->update(
    Queue::table(),
    [
        'attempts' => 2,
        'next_try' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS),
        'connection' => Connections::PRIMARY,
    ],
    ['state' => 'queued'],
);
$waited = Queue::postponed();
OAuthFlow::complete($state, 'code');
check(
    'emails that waited for the account are due at once',
    !$possible || ($waited === 1 && Queue::postponed() === 0 && Queue::waiting() === 1),
    [$waited, Queue::postponed(), Queue::waiting()],
);

$state = sign_in(false, true);
unset($_COOKIE[OAuthFlow::COOKIE]);
check(
    'another browser cannot complete the sign-in',
    OAuthFlow::complete($state, 'code') === '' && !Settings::enabled(),
);

// A sign-in that fails
foreach (['no answer' => null, 'a busy provider' => 503, 'too many requests' => 429] as $what => $status) {
    $state = sign_in(false, true);
    $status === null ? no_answer() : answer($status, []);
    $step = OAuthFlow::complete($state, 'code');
    $text = message();
    check(
        "$what does not blame the client data",
        $step === 'sender' &&
            !Settings::enabled() &&
            str_contains($text, 'could not be reached') &&
            !str_contains($text, 'client secret'),
        $text,
    );
}
$state = sign_in(false, true);
answer(400, ['error' => 'invalid_client']);
OAuthFlow::complete($state, 'code');
check('a refusal names the client data', str_contains(message(), 'client secret') && !Settings::enabled());
$state = sign_in(false, true);
OAuthFlow::complete($state, '', 'access_denied');
check('a cancelled sign-in is named as such', str_contains(message(), 'cancelled') && !Settings::enabled());

// The access token for an email
$account = connected();
answer(200, $tokens);
$token = OAuthFlow::access_token($account);
parse_str(Run::$requests[0]['body'] ?? '', $fields);
check(
    'the saved refresh token brings an access token',
    $token === 'made-up-access' &&
        Run::$requests[0]['url'] === 'https://oauth2.googleapis.com/token' &&
        $fields == [
            'grant_type' => 'refresh_token',
            'refresh_token' => 'old-token',
            'client_id' => 'client-1',
            'client_secret' => 'made-up-secret',
        ],
    Run::$requests,
);
check(
    'the next email uses it again without asking',
    OAuthFlow::access_token(Settings::oauth()) === 'made-up-access' && count(Run::$requests) === 1,
    Run::$requests,
);
$cached = (string) (get_transient('s_edv_mail_token')['token'] ?? '');
check(
    'it is kept encrypted, and not until the last minute',
    $cached !== 'made-up-access' &&
        Vault::unlock($cached) === 'made-up-access' &&
        (int) get_option('_transient_timeout_s_edv_mail_token') <= time() + 3600 - 120,
    $cached,
);
answer(200, ['access_token' => 'other-access', 'expires_in' => 120]);
$other = ['username' => 'other@example.test'] + $account;
check(
    'another mailbox does not get it',
    OAuthFlow::access_token($other) === 'other-access' && count(Run::$requests) === 1,
);
check(
    'one that is about to expire is not kept',
    OAuthFlow::access_token($other) === 'other-access' && count(Run::$requests) === 2,
);
$account = connected(['auth' => 'microsoft', 'host' => 'smtp.office365.com', 'oauth_tenant' => 'organizations']);
answer(200, $tokens);
OAuthFlow::access_token($account);
parse_str(Run::$requests[0]['body'] ?? '', $fields);
check(
    'Microsoft is asked in the tenant of the app and for the right to send',
    Run::$requests[0]['url'] === 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token' &&
        $fields['scope'] === 'offline_access https://outlook.office.com/SMTP.Send',
    Run::$requests,
);

// Without an access token
foreach (
    ['a refusal' => [400, false], 'a busy provider' => [503, true], 'no answer' => [null, true]] as $what => [$status, $outage]
) {
    $account = connected();
    $status === null ? no_answer() : answer($status, ['error' => 'invalid_grant']);
    $results = [];
    foreach (['first', 'second'] as $email) {
        $results[] = [OAuthFlow::access_token($account), OAuthFlow::outage(), OAuthFlow::outage()];
    }
    check(
        "after $what the provider is not asked for every email, and the reason stays known",
        $results === array_fill(0, 2, ['', $outage, false]) && count(Run::$requests) === 1,
        [$results, Run::$requests],
    );
    $pause = '_transient_timeout_s_edv_mail_token_refused';
    $short = (int) get_option($pause) <= time() + MINUTE_IN_SECONDS;
    update_option($pause, time() - 1);
    answer(200, $tokens);
    check("a minute after $what it is asked again", $short && OAuthFlow::access_token($account) === 'made-up-access');
}

// A renewed refresh token
$account = connected();
answer(200, $tokens);
OAuthFlow::access_token($account);
check(
    'a renewed refresh token replaces the saved one',
    Settings::oauth()['refresh_token'] === 'made-up-refresh' &&
        Settings::stored()['oauth_refresh_token'] !== 'made-up-refresh' &&
        Settings::enabled(),
    Settings::stored(),
);
$account = connected();
answer(200, ['refresh_token' => ''] + $tokens);
OAuthFlow::access_token($account);
check(
    'without a renewed one the saved one stays',
    Settings::oauth()['refresh_token'] === 'old-token',
    Settings::stored(),
);
foreach (
    [
        'disconnects the account' => ['oauth_refresh_token' => '', 'enabled' => false],
        'connects it again' => ['oauth_refresh_token' => Vault::lock('newer-token')],
        'changes the mailbox' => ['username' => 'other@example.test'],
    ] as $what => $change
) {
    $account = connected();
    $changed = $change + Settings::stored();
    // Past the cache of this request, the way another request does it.
    $meanwhile = static function ($result) use ($wpdb, $changed) {
        $wpdb->update($wpdb->options, ['option_value' => serialize($changed)], ['option_name' => Settings::OPTION]);
        return $result;
    };
    add_filter('pre_http_request', $meanwhile);
    answer(200, $tokens);
    OAuthFlow::access_token($account);
    remove_filter('pre_http_request', $meanwhile);
    check(
        "a renewed token changes nothing when somebody $what meanwhile",
        Settings::stored() == $changed && get_transient('s_edv_mail_token') === false,
        [$changed, Settings::stored()],
    );
}

// Disconnecting
$account = connected();
answer(200, $tokens);
OAuthFlow::access_token($account);
OAuthFlow::disconnect();
check(
    'disconnecting turns sending off and forgets both tokens',
    !Settings::enabled() &&
        Settings::oauth() === [] &&
        Settings::stored()['oauth_refresh_token'] === '' &&
        get_transient('s_edv_mail_token') === false,
    Settings::stored(),
);
check('the client data stays for the next sign-in', OAuthFlow::start() !== [], Settings::stored());
$account = connected();
answer(400, ['error' => 'invalid_grant']);
OAuthFlow::access_token($account);
OAuthFlow::disconnect();
answer(200, $tokens);
check('a refusal from before does not count any more', OAuthFlow::access_token($account) === 'made-up-access');

// What the mail server gets
if ($possible) {
    Connections::load_mailer();
    $mailer = new Mailer(true);
    connected();
    Connections::apply($mailer, Connections::all()[Connections::PRIMARY], Connections::PRIMARY);
    answer(200, $tokens);
    $sent = (string) base64_decode($mailer->getOAuth()->getOauth64(), true);
    check(
        'the sign-in names the mailbox and carries the access token of its account',
        $mailer->AuthType === 'XOAUTH2' &&
            $sent === "user=person@example.test\x01auth=Bearer made-up-access\x01\x01" &&
            str_contains(Run::$requests[0]['body'] ?? '', 'refresh_token=old-token'),
        [$sent, Run::$requests],
    );
    OAuthFlow::forget();
    answer(400, ['error' => 'invalid_grant']);
    $failure = '';
    try {
        $mailer->getOAuth()->getOauth64();
    } catch (\PHPMailer\PHPMailer\Exception $error) {
        $failure = $error->getMessage();
    }
    check(
        'without an access token it ends as a refused sign-in',
        $mailer->s_edv_mail_failure($failure) === 'authentication',
        $failure,
    );
    $mailer->s_edv_mail_release();
    check(
        'after the email the mailer has no access to the account any more',
        $mailer->getOAuth() === null && $mailer->AuthType === '' && $mailer->Username === '',
        [$mailer->AuthType, $mailer->Username],
    );
}

OAuthFlow::forget();
unset($_COOKIE[OAuthFlow::COOKIE]);
finish();
