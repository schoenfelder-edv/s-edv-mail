<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Turns a failed send attempt into plain words: what happened and what to do now.
 */
final class Guidance
{
    private const MAX_TEXT = 600;

    /**
     * Shortens the answer of a server to what the log needs.
     */
    public static function compact(array $problem): array
    {
        if ($problem === []) {
            return [];
        }
        $text = static fn($value): string => Settings::clean_line(wp_strip_all_tags(Settings::utf8((string) $value, self::MAX_TEXT)));
        return [
            'failure' => sanitize_key((string) ($problem['failure'] ?? '')),
            'message' => $text($problem['message'] ?? ''),
            'detail' => $text($problem['detail'] ?? ''),
            'code' => (int) ($problem['code'] ?? 0),
            'extended' => $text($problem['extended'] ?? ''),
            'status' => (int) ($problem['status'] ?? 0),
            'mailer' => sanitize_key((string) ($problem['mailer'] ?? '')),
            'host' => $text($problem['host'] ?? ''),
            'uncertain' => !empty($problem['uncertain']),
            'oauth' => !empty($problem['oauth']),
            'partial' => !empty($problem['partial']),
            'reason' => sanitize_key((string) ($problem['reason'] ?? '')),
        ];
    }

    /**
     * The technical answer as one line, for the details below the explanation.
     */
    public static function technical(array $problem): string
    {
        $parts = array_filter([
            (string) ($problem['message'] ?? ''),
            str_contains((string) ($problem['message'] ?? ''), (string) ($problem['detail'] ?? '')) ? '' : (string) ($problem['detail'] ?? ''),
            !empty($problem['status']) ? 'HTTP ' . (int) $problem['status'] : '',
        ]);
        return implode(' · ', $parts);
    }

    /**
     * The step that turns on SMTP for a Microsoft 365 mailbox.
     */
    private static function authenticated_smtp(): string
    {
        return __('Turn on “Authenticated SMTP” for the mailbox. An administrator finds it in the Microsoft 365 admin center under Users, Active users, the name of the user, Mail, Manage email apps.', 's-edv-mail');
    }

    /**
     * Explanation for one failure: title, what happened, steps to fix it and the step of the sending that failed.
     */
    public static function explain(string $failure, array $problem = []): array
    {
        $text = strtolower(($problem['message'] ?? '') . ' ' . ($problem['detail'] ?? '') . ' ' . ($problem['extended'] ?? ''));
        return match ($failure) {
            'authentication' => self::authentication($problem, $text),
            'connection' => self::connection($problem, $text),
            default => self::by_category($failure) ?? self::handover($failure, $problem, $text),
        };
    }

    /**
     * True if the answer of the server, in lower case, contains one of the given parts.
     */
    private static function mentions(string $text, string ...$needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True if a mail server only refuses for the moment. Mail services answer with other codes, so this is false for them.
     */
    private static function temporary(array $problem): bool
    {
        $code = (int) ($problem['code'] ?? 0);
        return !Providers::known((string) ($problem['mailer'] ?? ''))
            && ($code >= 400 && $code < 500 || str_starts_with((string) ($problem['extended'] ?? ''), '4.'));
    }

    /**
     * Explanation for a failure whose category alone says what happened. Null for every other category.
     */
    private static function by_category(string $failure): ?array
    {
        return match ($failure) {
            'configuration' => self::result(
                'setup',
                __('The setup is not complete', 's-edv-mail'),
                __('Sending is turned on, but the sending method, the sender address or the sign-in data are missing.', 's-edv-mail'),
                [
                    __('Open the Setup tab and fill in all fields of the sending method.', 's-edv-mail'),
                    __('Save the settings and send a test email.', 's-edv-mail'),
                ]
            ),
            'copy' => self::result(
                '',
                __('This website is or may be a test copy', 's-edv-mail'),
                __('A copy of a website knows the real customers. So that nobody gets an email from it by mistake, S-EDV Mail sends nothing from a test copy except password emails and test emails.', 's-edv-mail'),
                [
                    __('On a test copy there is nothing to do.', 's-edv-mail'),
                    __('If this is the live website, say so with the button at the top of this page. New emails then go out again.', 's-edv-mail'),
                ]
            ),
            'blocked' => self::result(
                '',
                __('The recipient is blocked', 's-edv-mail'),
                __('A mail service has reported this address as undeliverable. Further emails to it would harm the reputation of your sender address, so S-EDV Mail no longer sends to it. Password emails still go out.', 's-edv-mail'),
                [
                    __('Check the spelling of the address, or ask the person for the right one.', 's-edv-mail'),
                    __('If the address works again, release it under “Blocked addresses” in the Email log tab.', 's-edv-mail'),
                ]
            ),
            'queue_error' => self::result(
                '',
                __('The queue could not store or read the email', 's-edv-mail'),
                __('The email waited in the queue, but its saved copy could not be written or opened again.', 's-edv-mail'),
                [
                    __('Look at the notices at the top of this page. They name problems with the database or the encryption key.', 's-edv-mail'),
                    __('Send the email again if it is still needed.', 's-edv-mail'),
                ]
            ),
            'queue_full' => self::result(
                '',
                __('Too many emails from one plugin wait in the queue', 's-edv-mail'),
                /* translators: %d: number of emails. */
                sprintf(__('One plugin or theme can have at most %d emails waiting at the same time. This email came on top and was not sent. “Sent by” names the plugin or theme.', 's-edv-mail'), Queue::source_limit()),
                [
                    __('Check the plugin that sends, for example a form that receives spam.', 's-edv-mail'),
                    __('Wait until the waiting emails are sent, or raise the send limit in the Options tab.', 's-edv-mail'),
                    __('Send the email again if it is still needed.', 's-edv-mail'),
                ]
            ),
            'queue_limit' => self::result(
                '',
                __('The email was too large to wait for the send limit', 's-edv-mail'),
                __('The send limit of the current period was used up. Other emails wait in the queue then. This one has a long text or large attachments and cannot be stored there, so it was not sent.', 's-edv-mail'),
                [
                    __('Raise the send limit in the Options tab, or wait until the next period begins.', 's-edv-mail'),
                    __('Send the email again if it is still needed.', 's-edv-mail'),
                ]
            ),
            'queue_uncertain' => self::result(
                '',
                __('It is unclear whether the email was sent', 's-edv-mail'),
                __('The website was interrupted while it sent the email, for example by a time limit of the server. To avoid sending an email twice, it is not repeated automatically.', 's-edv-mail'),
                [
                    __('Ask the recipient, or look into the sent folder of the mailbox.', 's-edv-mail'),
                    __('If the email did not arrive, send it again where it was created, for example in the shop or in the form plugin. The log keeps no copy of it.', 's-edv-mail'),
                ]
            ),
            'queue_expired' => self::result(
                '',
                __('The email waited too long and was not sent', 's-edv-mail'),
                __('The email waited in the queue for more than three days, for example because sending was turned off, the maintenance task stood still or the send limit was too low. Emails that old are not sent late.', 's-edv-mail'),
                [
                    __('Look at the notices at the top of this page. They show whether the maintenance task runs.', 's-edv-mail'),
                    __('Check whether the send limit in the options fits the number of emails of this website.', 's-edv-mail'),
                    __('If the email is still needed, send it again where it was created. The log keeps no copy of it.', 's-edv-mail'),
                ]
            ),
            'limit' => self::result(
                'message',
                __('The send limit of the mail service is reached', 's-edv-mail'),
                __('The provider only allows a certain number of emails per hour or day, or the credit of the account is used up.', 's-edv-mail'),
                [
                    __('Wait until the limit starts again and send the email again from the log.', 's-edv-mail'),
                    __('Set a send limit in the Options tab. Further emails then wait in the queue instead of failing.', 's-edv-mail'),
                    __('If you regularly need more, ask the provider for a higher limit.', 's-edv-mail'),
                ]
            ),
            'account' => self::result(
                'signin',
                __('The account at the mail service may not send yet', 's-edv-mail'),
                __('The service knows the key, but the account is still being checked, is not activated or was blocked.', 's-edv-mail'),
                [
                    __('Sign in at the mail service and look for a notice about activation or a review of the account.', 's-edv-mail'),
                    __('Complete the missing details there, or answer the questions of the service.', 's-edv-mail'),
                    __('Until the account is cleared, some services only deliver to your own address.', 's-edv-mail'),
                ]
            ),
            default => null,
        };
    }

    /**
     * Explanation for a refused sign-in.
     */
    private static function authentication(array $problem, string $text): array
    {
        $code = (int) ($problem['code'] ?? 0);
        if (Providers::known((string) ($problem['mailer'] ?? ''))) {
            return self::result(
                'signin',
                __('The mail service did not accept the API key', 's-edv-mail'),
                __('The key is wrong, was deleted or is not allowed to send emails.', 's-edv-mail'),
                [
                    __('Create a new API key in your account at the mail service and enter it in the Setup tab.', 's-edv-mail'),
                    __('Make sure the key has the permission to send emails.', 's-edv-mail'),
                    __('If the service offers regions, choose the region in which your account was created.', 's-edv-mail'),
                ]
            );
        }
        if (!empty($problem['oauth']) && self::mentions($text, 'smtpclientauthentication')) {
            return self::result(
                'signin',
                __('Microsoft 365 does not allow sending through SMTP for this mailbox', 's-edv-mail'),
                __('The sign-in with the Microsoft account works, but “Authenticated SMTP” is switched off for the mailbox.', 's-edv-mail'),
                [
                    self::authenticated_smtp(),
                    __('Wait a few minutes until Microsoft has applied the change, then send another test email.', 's-edv-mail'),
                ]
            );
        }
        if (empty($problem['oauth']) && self::mentions($text, '5.7.139', 'smtpclientauthentication', 'basic authentication is disabled')) {
            return self::result(
                'signin',
                __('Microsoft 365 does not allow the sign-in with a password for this mailbox', 's-edv-mail'),
                __('The mailbox exists, but sending with user name and password is switched off in Microsoft 365.', 's-edv-mail'),
                [
                    __('Choose the sign-in with a Microsoft account in the Setup tab.', 's-edv-mail'),
                    self::authenticated_smtp(),
                ]
            );
        }
        if (!empty($problem['oauth']) && $code >= 400 && $code < 600) {
            return self::result(
                'signin',
                __('The mail server did not accept the connected account', 's-edv-mail'),
                __('The provider issued an access token, but the mail server refused the sign-in with it. Most often the user name belongs to another mailbox than the connected account.', 's-edv-mail'),
                [
                    __('Enter the email address of the connected account as user name in the Setup tab.', 's-edv-mail'),
                    __('Open the Setup tab, disconnect the account and connect it again.', 's-edv-mail'),
                ]
            );
        }
        if (!empty($problem['oauth'])) {
            return self::result(
                'signin',
                __('The connected account did not grant access', 's-edv-mail'),
                __('The provider did not issue a new access token. The connection may have been withdrawn, the client secret may have expired, or the provider could not be reached.', 's-edv-mail'),
                [
                    __('Open the Setup tab, disconnect the account and connect it again.', 's-edv-mail'),
                    __('Check in the console of the provider whether the client secret is still valid.', 's-edv-mail'),
                ]
            );
        }
        if (self::mentions($text, 'application-specific', 'app password', '5.7.9', 'invalidsecondfactor', 'webloginrequired')
            || preg_match('/(?:gmail|googlemail|yahoo|mail\.me)\.com$/', (string) ($problem['host'] ?? '')) === 1) {
            return self::result(
                'signin',
                __('The mail provider expects an app password', 's-edv-mail'),
                __('Providers such as Google, Yahoo or Apple do not accept the normal account password when a website sends emails.', 's-edv-mail'),
                [
                    __('Turn on two-step verification in the account of the mailbox.', 's-edv-mail'),
                    __('Create an app password there and enter it in the Setup tab as password.', 's-edv-mail'),
                    __('Save the settings and send a test email.', 's-edv-mail'),
                ]
            );
        }
        return self::result(
            'signin',
            __('The mail server did not accept user name or password', 's-edv-mail'),
            __('The server was reached, but it refused the sign-in.', 's-edv-mail'),
            [
                __('Check the user name. It is usually the full email address of the mailbox.', 's-edv-mail'),
                __('Enter the password again and make sure there is no space before or after it.', 's-edv-mail'),
                __('Some providers only allow sending after it was turned on in the settings of the mailbox, or they expect an app password instead of the normal password.', 's-edv-mail'),
                __('After several failed attempts a provider may block the sign-in for a few minutes. Wait a moment before the next test.', 's-edv-mail'),
            ]
        );
    }

    /**
     * Explanation for a connection that did not come about.
     */
    private static function connection(array $problem, string $text): array
    {
        $code = (int) ($problem['code'] ?? 0);
        $reason = (string) ($problem['reason'] ?? '');
        if (Providers::known((string) ($problem['mailer'] ?? ''))) {
            return self::result(
                'connect',
                __('The web server could not reach the mail service', 's-edv-mail'),
                !empty($problem['uncertain'])
                    ? __('The request to the mail service took too long. It is not certain whether the email was sent, so it is not repeated automatically.', 's-edv-mail')
                    : __('The request to the mail service did not get through.', 's-edv-mail'),
                [
                    __('Try again in a few minutes.', 's-edv-mail'),
                    __('If it keeps failing, ask your hosting company whether the website may open outgoing HTTPS connections.', 's-edv-mail'),
                ]
            );
        }
        if ($reason === 'private') {
            return self::result(
                'name',
                __('The mail server is not on the internet', 's-edv-mail'),
                __('The name of the mail server leads to this server or to a private network. This website may only connect to mail servers on the internet.', 's-edv-mail'),
                [
                    __('Compare the server name letter by letter with the data from your mail provider.', 's-edv-mail'),
                    __('If the server is meant to be used, ask the operator of the website to allow it with S_EDV_MAIL_HOST in wp-config.php.', 's-edv-mail'),
                ]
            );
        }
        if ($reason === 'not_public') {
            return self::result(
                'name',
                __('The mail server was not found', 's-edv-mail'),
                __('The name of the SMTP server does not exist, contains a typing error or leads to a private network. This website may only connect to mail servers on the internet.', 's-edv-mail'),
                [
                    __('Compare the server name letter by letter with the data from your mail provider.', 's-edv-mail'),
                    __('Enter only the name, for example smtp.example.com, without “https://” and without a slash.', 's-edv-mail'),
                    __('If the server is meant to be used, ask the operator of the website to allow it with S_EDV_MAIL_HOST in wp-config.php.', 's-edv-mail'),
                ]
            );
        }
        if ($code >= 400 && $code < 600 && !self::mentions($text, 'starttls')) {
            return self::result(
                'connect',
                __('The mail server refused the connection', 's-edv-mail'),
                self::temporary($problem)
                    ? __('The server answered, but takes no further connection at the moment.', 's-edv-mail')
                    : __('The server answered, but does not accept emails from this web server. Its address may be on a block list.', 's-edv-mail'),
                [
                    __('Try again in a few minutes.', 's-edv-mail'),
                    __('If it happens again, pass the technical answer on to your mail provider.', 's-edv-mail'),
                    __('If the address of the web server is blocked, ask your hosting company, or choose a mail service as sending method.', 's-edv-mail'),
                ]
            );
        }
        if ($reason === 'name' || self::mentions($text, 'getaddrinfo', 'name or service not known', 'nodename nor servname', 'name resolution', 'no such host')) {
            return self::result(
                'name',
                __('The mail server was not found', 's-edv-mail'),
                __('The name of the SMTP server does not exist or contains a typing error.', 's-edv-mail'),
                [
                    __('Compare the server name letter by letter with the data from your mail provider.', 's-edv-mail'),
                    __('Enter only the name, for example smtp.example.com, without “https://” and without a slash.', 's-edv-mail'),
                ]
            );
        }
        if (self::mentions($text, 'certificate', 'peer name', 'cn=', 'ssl operation failed', 'crypto', 'starttls', 'ssl routines')) {
            return self::result(
                'secure',
                __('The secure connection could not be set up', 's-edv-mail'),
                __('The mail server was reached, but its security certificate or the kind of encryption did not match.', 's-edv-mail'),
                [
                    __('Use exactly the server name your provider gives you. A name of your own domain often does not match the certificate.', 's-edv-mail'),
                    __('Port 587 belongs to STARTTLS, port 465 to SSL/TLS. Try the other pair.', 's-edv-mail'),
                    __('If it still fails, ask the provider which server name and port to use.', 's-edv-mail'),
                ]
            );
        }
        return self::result(
            'connect',
            __('The web server could not reach the mail server', 's-edv-mail'),
            __('No connection came about. Most often the hosting company blocks outgoing mail ports, or server name and port do not fit together.', 's-edv-mail'),
            [
                __('Check the server name and the port.', 's-edv-mail'),
                __('Try the other usual combination: port 587 with STARTTLS or port 465 with SSL/TLS.', 's-edv-mail'),
                __('Ask your hosting company whether outgoing connections on this port are allowed.', 's-edv-mail'),
                __('If the ports stay blocked, choose a mail service as sending method. It works over the normal web port 443.', 's-edv-mail'),
            ]
        );
    }

    /**
     * Explanation for an email that the server or service did not take after the sign-in, or for an unknown category.
     */
    private static function handover(string $failure, array $problem, string $text): array
    {
        $service = Providers::known((string) ($problem['mailer'] ?? ''));
        $temporary = self::temporary($problem);
        // Some servers use a temporary code although the sender address itself is the problem.
        if ($failure === 'sender' && (str_starts_with((string) ($problem['extended'] ?? ''), '4.1.') || self::mentions($text, 'sender address rejected', 'domain not found'))) {
            $temporary = false;
        }
        // Microsoft refuses a foreign sender only after it has received the whole email.
        if ($failure === 'message' && !$service && self::mentions($text, 'sendasdenied', 'to send as', '5.7.60', '5.2.252')) {
            $failure = 'sender';
        }
        $reason = (string) ($problem['reason'] ?? '');
        $others = $failure === 'recipient' && !empty($problem['partial'])
            ? [__('The mail server accepted the email for the other recipients. Send a new email only to the address that was refused.', 's-edv-mail')] : [];

        if ($failure === 'sender' && $service) {
            return self::result(
                'sender',
                __('The mail service does not accept the sender address', 's-edv-mail'),
                __('Mail services only send from addresses or domains that were confirmed in the account.', 's-edv-mail'),
                [
                    __('Confirm the sender address or its domain in your account at the mail service.', 's-edv-mail'),
                    __('Enter exactly this confirmed address as sender address in the Setup tab.', 's-edv-mail'),
                ]
            );
        }
        if ($failure === 'message' && !$service && !empty($problem['uncertain'])) {
            return self::result(
                'message',
                __('It is unclear whether the email was sent', 's-edv-mail'),
                __('The mail server received the whole email, but the connection ended before it confirmed that. To avoid sending an email twice, it is not repeated automatically.', 's-edv-mail'),
                [
                    __('Ask the recipient, or look into the sent folder of the mailbox.', 's-edv-mail'),
                    __('If the email did not arrive, send it again.', 's-edv-mail'),
                ]
            );
        }
        if ($temporary && in_array($failure, ['sender', 'recipient', 'message', 'mail_error'], true)) {
            return self::result(
                in_array($failure, ['sender', 'recipient'], true) ? $failure : 'message',
                __('The mail server is busy at the moment', 's-edv-mail'),
                __('The server asked to try again later. This is usually temporary.', 's-edv-mail'),
                [
                    ...$others ?: [__('Send the email again in a few minutes.', 's-edv-mail')],
                    __('If this happens often, set a send limit in the Options tab.', 's-edv-mail'),
                ]
            );
        }
        if ($failure === 'sender') {
            return self::result(
                'sender',
                __('The mail server rejected the sender address', 's-edv-mail'),
                __('Most servers only send emails whose sender address belongs to the mailbox that signed in.', 's-edv-mail'),
                [
                    __('Enter the address of the mailbox as sender address in the Setup tab, or an alias your provider has approved.', 's-edv-mail'),
                    __('Turn on “Use this address for every email”, so that other plugins cannot set a different sender.', 's-edv-mail'),
                ]
            );
        }
        if ($reason === 'no_to') {
            return self::result(
                '',
                __('The email has no main recipient', 's-edv-mail'),
                __('The email only has recipients in Cc or Bcc. The mail service needs at least one address in the “To” field, so the email was not handed over.', 's-edv-mail'),
                [
                    __('Enter a recipient in the “To” field of the plugin that sends, for example your own address.', 's-edv-mail'),
                ]
            );
        }
        if ($reason === 'unreadable') {
            return self::result(
                '',
                __('An attachment could not be read', 's-edv-mail'),
                __('The file was deleted or is not readable for the web server, so the email was not handed over.', 's-edv-mail'),
                [
                    __('Check in the plugin that sends whether the file still exists.', 's-edv-mail'),
                    __('Send the email again if it is still needed.', 's-edv-mail'),
                ]
            );
        }
        return match ($failure) {
            'recipient' => self::recipient($others, $text),
            'message' => self::message($problem, $text),
            default => self::other($problem),
        };
    }

    /**
     * Explanation for a refused recipient. $others is the advice for an email that reached its other recipients.
     */
    private static function recipient(array $others, string $text): array
    {
        if (self::mentions($text, 'relay')) {
            return self::result(
                'recipient',
                __('The mail server refuses to pass the email on', 's-edv-mail'),
                __('The server treats the website as a stranger, usually because it did not sign in.', 's-edv-mail'),
                [
                    ...$others,
                    __('Choose the sign-in with user name and password in the Setup tab.', 's-edv-mail'),
                    __('Use port 587 or 465 instead of port 25.', 's-edv-mail'),
                ]
            );
        }
        return self::result(
            'recipient',
            __('A recipient address was rejected', 's-edv-mail'),
            __('The address does not exist, contains a typing error or its mailbox does not accept emails. Your settings are fine.', 's-edv-mail'),
            [
                ...$others,
                __('Check the recipient address for typing errors.', 's-edv-mail'),
                __('If the address is correct, the recipient has to clarify it with their mail provider.', 's-edv-mail'),
            ]
        );
    }

    /**
     * Explanation for an email that was refused because of its size or content.
     */
    private static function message(array $problem, string $text): array
    {
        if ((int) ($problem['code'] ?? 0) === 552 || (int) ($problem['status'] ?? 0) === 413 || ($problem['reason'] ?? '') === 'too_large'
            || self::mentions($text, '5.3.4', 'too large', 'too big', 'size limit', 'exceeds')) {
            return self::result(
                'message',
                __('The email is too large', 's-edv-mail'),
                __('The mail server or mail service only accepts emails up to a certain size.', 's-edv-mail'),
                [
                    __('Send smaller attachments, or a download link instead of the file.', 's-edv-mail'),
                ]
            );
        }
        if (self::mentions($text, 'spam', 'policy', 'blocked', 'blacklist', 'blocklist', 'reputation', 'dmarc', 'spf', 'dkim')) {
            return self::result(
                'message',
                __('The content of the email was rejected', 's-edv-mail'),
                __('The server judged the email as unwanted or as a breach of its rules.', 's-edv-mail'),
                [
                    __('Use a sender address of your own domain and ask the provider of the domain to set up SPF and DKIM.', 's-edv-mail'),
                    __('Avoid shortened links and wording that is typical for advertising.', 's-edv-mail'),
                    __('Ask the mail provider for the reason and pass on the technical answer.', 's-edv-mail'),
                ]
            );
        }
        return self::result(
            'message',
            __('The email itself was not accepted', 's-edv-mail'),
            __('Connection and sign-in worked, but the server refused the message.', 's-edv-mail'),
            [
                __('Send the email again later.', 's-edv-mail'),
                __('If it happens again, pass the technical answer on to your mail provider.', 's-edv-mail'),
            ]
        );
    }

    /**
     * Explanation for a failure of the web server or a service, or for a reason that is not known.
     */
    private static function other(array $problem): array
    {
        if (($problem['mailer'] ?? '') === Settings::WEBSERVER) {
            return self::result(
                'connect',
                __('The web server could not send the email itself', 's-edv-mail'),
                __('The mail function of the web server is switched off or not set up. Many hosting companies restrict it.', 's-edv-mail'),
                [
                    __('Choose an SMTP server or a mail service as sending method in the Setup tab.', 's-edv-mail'),
                ]
            );
        }
        if (Providers::known((string) ($problem['mailer'] ?? '')) && (int) ($problem['status'] ?? 0) >= 500) {
            return self::result(
                'message',
                __('The mail service has a problem at the moment', 's-edv-mail'),
                __('The service answered with an internal error. It is not certain whether the email was sent, so it is not repeated automatically.', 's-edv-mail'),
                [
                    __('Look at the status page of the mail service.', 's-edv-mail'),
                    __('If the email did not arrive, send it again from the log later.', 's-edv-mail'),
                ]
            );
        }
        return self::result(
            '',
            __('The email could not be sent', 's-edv-mail'),
            __('The reason could not be narrowed down automatically.', 's-edv-mail'),
            [
                __('Send a test email from the Setup tab.', 's-edv-mail'),
                __('If it fails as well, pass the technical answer on to your mail provider or hosting company.', 's-edv-mail'),
            ]
        );
    }

    /**
     * Puts an explanation together: the stage that failed, a title, a text and the steps to take.
     */
    private static function result(string $stage, string $title, string $text, array $steps): array
    {
        return ['stage' => $stage, 'title' => $title, 'text' => $text, 'steps' => $steps];
    }

    /**
     * The steps of an explanation for display: label, state and the state in words. An unknown state counts as open.
     */
    public static function stages(array $help): array
    {
        $states = [
            'done' => __('worked', 's-edv-mail'),
            'failed' => __('failed', 's-edv-mail'),
            'open' => __('not reached', 's-edv-mail'),
        ];
        return array_map(static function (array $stage) use ($states): array {
            $state = isset($states[$stage['state'] ?? '']) ? $stage['state'] : 'open';
            return ['label' => (string) ($stage['label'] ?? ''), 'state' => $state, 'text' => $states[$state]];
        }, array_values((array) ($help['trail'] ?? [])));
    }

    /**
     * The steps of one send attempt with their state: done, failed or open. Without a failed step all of them worked.
     * Returns an empty array if the sending method does not have the failed step.
     */
    public static function trail(string $mailer, string $failed): array
    {
        if ($mailer === Settings::WEBSERVER) {
            $stages = ['connect' => __('Hand over to the web server', 's-edv-mail')];
        } elseif ($mailer === Settings::SMTP) {
            $stages = [
                'name' => __('Find the mail server', 's-edv-mail'),
                'connect' => __('Connect', 's-edv-mail'),
                'secure' => __('Encrypt the connection', 's-edv-mail'),
                'signin' => __('Sign in', 's-edv-mail'),
                'sender' => __('Sender address', 's-edv-mail'),
                'recipient' => __('Recipient address', 's-edv-mail'),
                'message' => __('Hand over the email', 's-edv-mail'),
            ];
        } else {
            $stages = [
                'connect' => __('Reach the mail service', 's-edv-mail'),
                'signin' => __('API key', 's-edv-mail'),
                'sender' => __('Sender address', 's-edv-mail'),
                'recipient' => __('Recipient address', 's-edv-mail'),
                'message' => __('Hand over the email', 's-edv-mail'),
            ];
        }
        if ($failed !== '' && !isset($stages[$failed])) {
            return [];
        }
        $trail = [];
        $state = 'done';
        foreach ($stages as $stage => $label) {
            if ($stage === $failed) {
                $trail[] = ['label' => $label, 'state' => 'failed'];
                $state = 'open';
                continue;
            }
            $trail[] = ['label' => $label, 'state' => $state];
        }
        return $trail;
    }
}
