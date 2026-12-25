<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Mail services that take over an email through their HTTPS interface instead of SMTP.
 */
final class Providers
{
    /**
     * Mailer type inside PHPMailer. PHPMailer calls the method sedvmailapiSend() for it.
     */
    public const MAILER = 'sedvmailapi';

    private const SERVICES = ['brevo', 'mailgun', 'sendgrid', 'postmark', 'mailjet', 'smtp2go', 'resend'];
    private const TIMEOUT = 20;
    private const MAX_ANSWER = 65536;
    private const MAX_TEXT = 400;
    private const MAX_FILES = 25 * MB_IN_BYTES;
    private const CONTROL_HEADER = '/^x-(?:(?:mailjet|mj|sg|pm|mailgun|sib|mailin|smtp2go)-|smtpapi(?::|$))/i';

    /**
     * Network errors that happen before any part of the message left the web server.
     */
    private const NOT_SENT = [5, 6, 7, 35, 51, 58, 59, 60, 77];

    /**
     * Words in an answer that point to an account which may not send yet.
     */
    private const ACCOUNT = ['pending approval', 'not approved', 'under validation', 'under_validation', 'activate your', 'requires activation', 'suspended', 'temporarily blocked', 'not yet activated'];
    private const LIMIT = ['rate limit', 'ratelimit', 'rate_limit', 'quota', 'credits', 'too many requests'];
    /**
     * Words in an answer that point to a used up amount. Such a limit does not end within the next minutes.
     */
    private const USED_UP = ['quota', 'credit', 'balance', 'billing', 'payment', 'daily', 'monthly', 'per day', 'per month'];
    private const SENDER = ['sender', 'from address', "'from'", 'not verified', 'signature', 'not allowed to send', 'not authorized', 'testing emails', 'send-0008', '`from`', 'from.email'];
    private const RECIPIENT = ['recipient', "'to'", 'inactive', 'not a valid address', 'invalid email', 'mj-0013', '`to`', '.to.', '.cc.', '.bcc.'];

    /**
     * True if the plugin supports this mail service.
     */
    public static function known(string $provider): bool
    {
        return in_array($provider, self::SERVICES, true);
    }

    /**
     * The services with the fields their access data needs and a note on where to find the key.
     */
    public static function all(): array
    {
        return [
            'brevo' => [
                'label' => 'Brevo',
                'secret' => false, 'domain' => false, 'regions' => false,
                'hint' => __('In your Brevo account, open “SMTP & API” and create a key on the tab “API keys”. The sender address must be a confirmed sender in Brevo.', 's-edv-mail'),
            ],
            'mailgun' => [
                'label' => 'Mailgun',
                'secret' => false, 'domain' => true, 'regions' => true,
                'hint' => __('In your Mailgun account, open the settings of the sending domain and add a sending key under “Sending API keys”. Choose the region in which the domain was created.', 's-edv-mail'),
            ],
            'sendgrid' => [
                'label' => 'SendGrid',
                'secret' => false, 'domain' => false, 'regions' => true,
                'hint' => __('In your SendGrid account, open “Settings”, “API Keys” and create a key with the permission “Mail Send”. Choose the European Union only for an EU subuser.', 's-edv-mail'),
            ],
            'postmark' => [
                'label' => 'Postmark',
                'secret' => false, 'domain' => false, 'regions' => false,
                'hint' => __('In your Postmark account, open the server and copy the Server API token from the tab “API Tokens”. The sender address must be a confirmed sender signature.', 's-edv-mail'),
            ],
            'mailjet' => [
                'label' => 'Mailjet',
                'secret' => true, 'domain' => false, 'regions' => false,
                'hint' => __('In your Mailjet account, open “Account settings”, “API keys”. Enter the API key and the secret key. The sender address must be a confirmed sender in Mailjet.', 's-edv-mail'),
            ],
            'smtp2go' => [
                'label' => 'SMTP2GO',
                'secret' => false, 'domain' => false, 'regions' => true,
                'hint' => __('In your SMTP2GO account, open “Sending”, “API Keys” and add a key. The sender address or its domain must be confirmed there. Choose the European Union to keep the data on servers in the EU.', 's-edv-mail'),
            ],
            'resend' => [
                'label' => 'Resend',
                'secret' => false, 'domain' => false, 'regions' => false,
                'hint' => __('In your Resend account, open “API Keys” and create a key with sending access. The domain of the sender address must be confirmed in Resend.', 's-edv-mail'),
            ],
        ];
    }

    /**
     * Reports whether the access data is enough to send.
     */
    public static function complete(array $api): bool
    {
        $service = self::all()[$api['provider'] ?? ''] ?? null;
        return $service !== null
            && ($api['key'] ?? '') !== ''
            && (!$service['secret'] || ($api['secret'] ?? '') !== '')
            && (!$service['domain'] || Host::valid((string) ($api['domain'] ?? '')));
    }

    /**
     * Checks the access data from a form and returns the values to store. Adds the problems found to $errors, and with any
     * problem the caller stores nothing.
     * Saved keys stay in place while their field is left empty.
     */
    public static function changes(string $provider, array $row, array $saved, array &$errors, bool $required = false): array
    {
        $service = self::all()[$provider] ?? null;
        if ($service === null) {
            $errors[] = __('Choose a valid sending method.', 's-edv-mail');
            return [];
        }
        $key = trim(Settings::secret($row['api_key'] ?? ''));
        $secret = trim(Settings::secret($row['api_secret'] ?? ''));
        $domain = strtolower(Settings::clean_line($row['api_domain'] ?? ''));
        $changes = [
            'api_key' => $key !== '' ? Vault::lock($key) : (string) ($saved['api_key'] ?? ''),
            'api_secret' => !$service['secret'] ? '' : ($secret !== '' ? Vault::lock($secret) : (string) ($saved['api_secret'] ?? '')),
            'api_region' => $service['regions'] && Settings::clean_line($row['api_region'] ?? '') === 'eu' ? 'eu' : '',
            'api_domain' => $service['domain'] ? $domain : '',
        ];

        if ($service['domain'] && $domain !== '' && !Host::valid($domain)) {
            $errors[] = __('The sending domain is not a valid domain name.', 's-edv-mail');
        } elseif ($required && $service['domain'] && $domain === '') {
            $errors[] = __('Enter the sending domain of the mail service.', 's-edv-mail');
        }
        if ($required && $changes['api_key'] === '') {
            $errors[] = __('Enter the API key of the mail service.', 's-edv-mail');
        }
        if ($required && $service['secret'] && $changes['api_secret'] === '') {
            $errors[] = __('Enter the secret key of the mail service.', 's-edv-mail');
        }
        return $changes;
    }

    /**
     * Hands one finished message to the mail service.
     * The answer tells whether the service took it over, and if not, why.
     */
    public static function send(array $api, Mailer $mailer, string $header, string $body): array
    {
        $provider = (string) ($api['provider'] ?? '');
        if (!self::complete($api)) {
            return self::failure('configuration', __('The access data of the mail service is not complete.', 's-edv-mail'));
        }
        // Mailgun gets the finished message, so its files are only measured.
        $message = $provider === 'mailgun' ? self::measured($mailer) : self::message($mailer);
        if ($message === null) {
            return ['reason' => 'unreadable'] + self::failure('message', __('An attachment could not be read.', 's-edv-mail'));
        }
        if ($message === []) {
            return ['reason' => 'too_large'] + self::failure('message', __('The attachments are larger than 25 MB. Mail services do not take emails of that size.', 's-edv-mail'));
        }
        if ($provider !== 'mailgun' && $message['to'] === []) {
            return ['reason' => 'no_to'] + self::failure('recipient', __('This mail service needs at least one recipient in the “To” field.', 's-edv-mail'));
        }
        $request = match ($provider) {
            'brevo' => self::brevo($api, $message),
            'mailgun' => self::mailgun($api, $mailer, $header, $body),
            'sendgrid' => self::sendgrid($api, $message),
            'postmark' => self::postmark($api, $message),
            'mailjet' => self::mailjet($api, $message),
            'smtp2go' => self::smtp2go($api, $message),
            'resend' => self::resend($api, $message),
        };
        if (!is_string($request['body'])) {
            return self::failure('message', __('The email contains characters that could not be prepared for the mail service.', 's-edv-mail'));
        }

        $response = wp_remote_post($request['url'], [
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'user-agent' => 'S-EDV-Mail/' . VERSION,
            'headers' => $request['headers'],
            'body' => $request['body'],
            'limit_response_size' => self::MAX_ANSWER,
        ]);
        if (is_wp_error($response)) {
            return self::failure('connection', self::redact($response->get_error_message(), $api), 0, !self::sent_nothing($response));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true, 32, JSON_BIGINT_AS_STRING);
        $data = is_array($data) ? $data : [];
        if ($status >= 200 && $status < 300 && self::accepted($provider, $data)) {
            return [
                'ok' => true,
                'id' => Settings::clean_line(self::message_id($provider, $data, $response)),
            ];
        }

        $answer = $data !== [] ? self::answer_text($data) : '';
        if ($answer === '') {
            $answer = Settings::clean_line(wp_strip_all_tags($raw));
        }
        $answer = Settings::utf8(self::redact($answer, $api), self::MAX_TEXT);
        // An address in the answer says nothing about the reason.
        $plain = (string) preg_replace('/\S+@\S+/', '', strtolower($answer));
        $category = self::category($provider, $status, $plain);
        // Status 429 means that the service has not worked on the request. Only then is another attempt safe.
        // The service can name the domain of the sender, which says nothing about the limit either.
        $domains = array_filter([strtolower((string) ($api['domain'] ?? '')), strtolower(substr((string) strrchr($mailer->From, '@'), 1))]);
        $throttled = $status === 429 && $category === 'limit' && !self::mentions(str_replace($domains, '', $plain), self::USED_UP);
        return ['temporary' => $throttled, 'retry_after' => $throttled ? self::retry_after($response) : 0] + self::failure(
            $category,
            /* translators: 1: name of a mail service, 2: answer of the service. */
            sprintf(__('%1$s did not accept the email: %2$s', 's-edv-mail'), self::all()[$provider]['label'], $answer !== '' ? $answer : 'HTTP ' . $status),
            $status,
            // A success status without a readable answer does not say whether the service took the email. SMTP2GO counts what it
            // sent. If that is not zero, another attempt could reach someone twice.
            $status >= 500 || ($status >= 200 && $status < 300 && $data === []) || (int) ($data['data']['succeeded'] ?? 0) > 0
        );
    }

    /**
     * True if a failed HTTPS request certainly ended before any part of it left the web server.
     */
    public static function sent_nothing(\WP_Error $error): bool
    {
        $text = $error->get_error_message();
        return $error->get_error_code() === 'http_request_not_executed'
            || (preg_match('/cURL error (\d+)/', $text, $found) === 1 && in_array((int) $found[1], self::NOT_SENT, true))
            // Error 28 is any time limit. Only these texts say that it ended before the connection was open.
            || preg_match('/cURL error 28: (?:Connection time|Resolving timed out|Failed to connect|SSL connection timeout)/i', $text) === 1;
    }

    /**
     * Seconds the service asks to wait, given as a number or as a date. 0 without a valid value. Longer than an email can wait
     * makes no difference.
     */
    private static function retry_after($response): int
    {
        $value = wp_remote_retrieve_header($response, 'retry-after');
        $value = trim((string) (is_array($value) ? end($value) : $value));
        $seconds = match (true) {
            preg_match('/^\d{1,9}$/D', $value) === 1 => (int) $value,
            preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value) === 1 => (int) strtotime($value) - time(),
            default => 0,
        };
        return max(0, min($seconds, 5 * WEEK_IN_SECONDS));
    }

    /**
     * Result of a failed request. $uncertain is true if the service may have sent the email all the same.
     */
    private static function failure(string $failure, string $message, int $status = 0, bool $uncertain = false): array
    {
        return [
            'ok' => false, 'id' => '', 'failure' => $failure, 'message' => $message,
            'status' => $status, 'uncertain' => $uncertain,
        ];
    }

    /**
     * Keys must never show up in the log, even if a service repeats them in its answer.
     */
    private static function redact(string $text, array $api): string
    {
        $key = (string) ($api['key'] ?? '');
        $secret = (string) ($api['secret'] ?? '');
        // Mailgun and Mailjet sign in with a Base64 value built from the key, which an answer could repeat as well.
        $secrets = array_filter(
            [$key, $secret, base64_encode('api:' . $key), base64_encode($key . ':' . $secret)],
            static fn(string $value): bool => strlen($value) >= 6
        );
        return str_replace($secrets, '***', $text);
    }

    /**
     * Some services answer with a success status although they refused the message.
     */
    private static function accepted(string $provider, array $data): bool
    {
        return match ($provider) {
            'postmark' => (int) ($data['ErrorCode'] ?? 0) === 0,
            'mailjet' => strtolower((string) ($data['Messages'][0]['Status'] ?? '')) === 'success',
            'smtp2go' => !isset($data['data']['error']) && !isset($data['error']) && (int) ($data['data']['failed'] ?? 0) === 0,
            default => true,
        };
    }

    /**
     * Number the service gave the email, or an empty string. SendGrid only names it in a header of its answer.
     */
    private static function message_id(string $provider, array $data, $response): string
    {
        $id = match ($provider) {
            'brevo' => $data['messageId'] ?? '',
            'mailgun', 'resend' => $data['id'] ?? '',
            'sendgrid' => wp_remote_retrieve_header($response, 'x-message-id'),
            'postmark' => $data['MessageID'] ?? '',
            'mailjet' => $data['Messages'][0]['To'][0]['MessageUUID'] ?? ($data['Messages'][0]['To'][0]['MessageID'] ?? ''),
            'smtp2go' => $data['data']['email_id'] ?? '',
        };
        return is_scalar($id) ? (string) $id : '';
    }

    /**
     * Collects the error texts of an answer, whatever the service calls its fields.
     */
    private static function answer_text(array $data, bool $inside = false): string
    {
        $names = ['code', 'message', 'error', 'errors', 'error_code', 'errorcode', 'errormessage', 'errorrelatedto', 'name', 'failures', 'field', 'fieldname'];
        $parts = [];
        foreach ($data as $key => $value) {
            $named = is_string($key) ? in_array(strtolower($key), $names, true) : $inside;
            if (is_array($value)) {
                $parts[] = self::answer_text($value, $named);
            } elseif ($named && is_scalar($value) && !is_bool($value)) {
                $parts[] = Settings::clean_line(wp_strip_all_tags((string) $value));
            }
        }
        return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
    }

    /**
     * True if an answer in lower case contains one of the given parts.
     */
    private static function mentions(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sorts an answer into the failure kinds the log knows.
     */
    private static function category(string $provider, int $status, string $text): string
    {
        $has = static fn(array $needles): bool => self::mentions($text, $needles);
        if ($has(self::ACCOUNT)) {
            return 'account';
        }
        if (in_array($status, [420, 429], true) || ($status === 402 && $provider === 'brevo') || $has(self::LIMIT)) {
            return 'limit';
        }
        if ($status === 401 || ($status === 400 && str_contains($text, 'api key is invalid'))) {
            return 'authentication';
        }
        if ($status === 413) {
            return 'message';
        }
        if ($status === 403) {
            return $has(self::SENDER) ? 'sender' : 'authentication';
        }
        if ($status === 404) {
            return $provider === 'mailgun' ? 'sender' : 'mail_error';
        }
        if ($status >= 500 || ($status >= 300 && $status < 400)) {
            return 'mail_error';
        }
        if ($has(self::SENDER)) {
            return 'sender';
        }
        return $has(self::RECIPIENT) ? 'recipient' : 'message';
    }

    /**
     * Size of the attachments, without loading them into memory a second time. Returns the same as message() if one cannot
     * be read or they are too large.
     */
    private static function measured(Mailer $mailer): ?array
    {
        $remaining = self::MAX_FILES;
        foreach ($mailer->getAttachments() as $file) {
            $size = $file[5] ? strlen((string) $file[0]) : (is_readable((string) $file[0]) ? filesize((string) $file[0]) : false);
            if ($size === false) {
                return null;
            }
            if ($size > $remaining) {
                return [];
            }
            $remaining -= $size;
        }
        return ['size' => self::MAX_FILES - $remaining];
    }

    /**
     * Plain text for the services that take no empty part: a space for an email without any content, and an empty string
     * if only the HTML part is sent.
     */
    private static function plain_text(array $message): string
    {
        return $message['text'] === '' && $message['html'] === '' ? ' ' : $message['text'];
    }

    /**
     * Reads the parts of the message from the mailer: addresses, subject, text, attachments and extra headers.
     * Returns null if an attachment cannot be read and an empty array if the attachments are too large.
     */
    private static function message(Mailer $mailer): ?array
    {
        $utf8 = static function ($value) use ($mailer): string {
            $value = (string) $value;
            if (strcasecmp((string) $mailer->CharSet, 'utf-8') === 0 || $value === '') {
                return $value;
            }
            try {
                return (string) mb_convert_encoding($value, 'UTF-8', (string) $mailer->CharSet);
            } catch (\ValueError $error) {
                return $value;
            }
        };
        // Values that become a header at the mail service stay on one line.
        $line = static fn($value): string => trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $utf8($value)));
        $people = static fn(array $list): array => array_values(array_map(
            static fn(array $entry): array => ['email' => $line($entry[0]), 'name' => $line($entry[1] ?? '')],
            $list
        ));
        $boundary = $mailer->s_edv_mail_boundary();
        $parts = $boundary !== '' ? self::parts((string) $mailer->Body, $boundary) : [];
        $html = $mailer->s_edv_mail_html();

        $files = [];
        $remaining = self::MAX_FILES;
        foreach ($mailer->getAttachments() as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local attachment that PHPMailer has already checked, with a size limit.
            $bytes = $file[5] ? (string) $file[0] : file_get_contents((string) $file[0], false, null, 0, $remaining + 1);
            if ($bytes === false) {
                return null;
            }
            if (strlen($bytes) > $remaining) {
                return [];
            }
            $remaining -= strlen($bytes);
            $inline = $file[6] === 'inline' && (string) $file[7] !== '';
            $files[] = [
                'name' => $line($file[2] !== '' ? $file[2] : $file[1]),
                'type' => (string) $file[4] !== '' ? (string) $file[4] : 'application/octet-stream',
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- mail services expect attachments in Base64.
                'content' => base64_encode($bytes),
                'inline' => $inline,
                'cid' => $inline ? (string) $file[7] : '',
            ];
        }

        $headers = [];
        foreach ($mailer->getCustomHeaders() as $custom) {
            $name = (string) ($custom[0] ?? '');
            if (self::passes($name)) {
                $headers[$name] = $line($custom[1] ?? '');
            }
        }

        return [
            'from' => ['email' => $line($mailer->From), 'name' => $line($mailer->FromName)],
            'to' => $people($mailer->getToAddresses()),
            'cc' => $people($mailer->getCcAddresses()),
            'bcc' => $people($mailer->getBccAddresses()),
            'reply_to' => $people($mailer->getReplyToAddresses()),
            'subject' => $line($mailer->Subject),
            'html' => $parts['text/html'] ?? ($html ? $utf8($mailer->Body) : ''),
            'text' => $parts !== [] ? $parts['text/plain'] ?? '' : $utf8($html ? $mailer->AltBody : $mailer->Body),
            'files' => $files,
            'headers' => $headers,
        ];
    }

    /**
     * Text and HTML of a finished multipart text, because the services build that structure themselves.
     * Returns an empty array if the text does not have the announced structure.
     */
    private static function parts(string $body, string $boundary): array
    {
        $found = [];
        foreach (array_slice(explode('--' . $boundary, str_replace("\r\n", "\n", $body)), 1) as $part) {
            if (str_starts_with($part, '--') || !str_contains($part, "\n\n")) {
                continue;
            }
            [$head, $content] = explode("\n\n", ltrim($part, "\n"), 2);
            $value = static fn(string $pattern, string $standard): string => preg_match($pattern, $head, $match) === 1 ? strtolower(trim($match[1])) : $standard;
            $type = $value('/^content-type:\s*([^;\s]+)/im', 'text/plain');
            if (str_starts_with($type, 'multipart/') && preg_match('/boundary=\s*"?([^";\n]+)/i', $head, $inner) === 1) {
                $inside = self::parts($content, trim($inner[1]));
                if ($inside === []) {
                    return [];
                }
                $found += $inside;
                continue;
            }
            // A file inside the text would be lost.
            if (!in_array($type, ['text/plain', 'text/html'], true)) {
                return [];
            }
            $content = match ($value('/^content-transfer-encoding:\s*(\S+)/im', '')) {
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- transfer encoding of an email part.
                'base64' => (string) base64_decode($content),
                'quoted-printable' => quoted_printable_decode($content),
                default => $content,
            };
            $charset = $value('/charset=\s*"?([^";\s]+)/i', 'utf-8');
            if ($charset !== 'utf-8') {
                try {
                    $content = (string) mb_convert_encoding($content, 'UTF-8', $charset);
                } catch (\ValueError $error) {
                    $content = Settings::utf8($content, strlen($content) * 3);
                }
            }
            $found += [$type => rtrim($content, "\n")];
        }
        return $found;
    }

    /**
     * Only extra headers are passed on. The services set the standard headers themselves and refuse copies of them.
     * Headers that steer a mail service, such as tags, scheduling or tracking switches, are not passed on either.
     */
    private static function passes(string $name): bool
    {
        $name = strtolower($name);
        if (in_array($name, ['list-unsubscribe', 'list-unsubscribe-post', 'precedence', 'auto-submitted'], true)) {
            return true;
        }
        return str_starts_with($name, 'x-')
            && !in_array($name, ['x-mailer', 'x-feedback-id', 'x-csa-complaints'], true)
            && preg_match(self::CONTROL_HEADER, $name) !== 1;
    }

    /**
     * Address with name in the usual form: Name <address>.
     */
    private static function mailbox(array $person): string
    {
        $name = trim(str_replace(['<', '>'], '', $person['name']));
        if ($name === '') {
            return $person['email'];
        }
        if (preg_match('/[",;:@()\[\]\\\\]/', $name) === 1) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }
        return $name . ' <' . $person['email'] . '>';
    }

    /**
     * Formats several addresses with mailbox().
     */
    private static function mailboxes(array $people): array
    {
        return array_map([self::class, 'mailbox'], $people);
    }

    /**
     * Encodes the body of a request. Returns false if the content cannot be encoded.
     */
    private static function json(array $payload)
    {
        return wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Host name for the region of the account: the European one for eu, otherwise the standard one.
     */
    private static function region_host(array $api, string $standard, string $europe): string
    {
        return ($api['region'] ?? '') === 'eu' ? $europe : $standard;
    }

    // Brevo ------------------------------------------------------------------

    /**
     * Request for the API of Brevo. It takes only one address for replies.
     */
    private static function brevo(array $api, array $message): array
    {
        $person = static fn(array $entry): array => array_filter(['email' => $entry['email'], 'name' => mb_substr($entry['name'], 0, 70)]);
        $payload = [
            'sender' => $person($message['from']),
            'to' => array_map($person, $message['to']),
            'subject' => $message['subject'],
        ];
        foreach (['cc', 'bcc'] as $kind) {
            if ($message[$kind]) {
                $payload[$kind] = array_map($person, $message[$kind]);
            }
        }
        if ($message['reply_to']) {
            $payload['replyTo'] = $person($message['reply_to'][0]);
        }
        // Brevo takes one kind of content for each email.
        if ($message['html'] !== '') {
            $payload['htmlContent'] = $message['html'];
        } else {
            $payload['textContent'] = $message['text'];
        }
        if ($message['headers']) {
            $payload['headers'] = $message['headers'];
        }
        foreach ($message['files'] as $file) {
            $payload['attachment'][] = ['name' => $file['name'], 'content' => $file['content']];
        }
        return [
            'url' => 'https://api.brevo.com/v3/smtp/email',
            'headers' => ['api-key' => $api['key'], 'accept' => 'application/json', 'content-type' => 'application/json'],
            'body' => self::json($payload),
        ];
    }

    // Mailgun ----------------------------------------------------------------

    /**
     * Mailgun takes the complete message as PHPMailer built it. Only headers that steer the mail service are taken out,
     * and the line ends become CRLF.
     */
    private static function mailgun(array $api, Mailer $mailer, string $header, string $body): array
    {
        $boundary = 'sedvmail' . bin2hex(random_bytes(16));
        // The finished message is passed on as it is, so headers that steer the mail service are taken out here.
        $kept = [];
        $skip = false;
        foreach (preg_split('/\r?\n/', rtrim($header, "\r\n")) as $row) {
            $skip = preg_match('/^[ \t]/', $row) === 1 ? $skip : preg_match(self::CONTROL_HEADER, $row) === 1;
            if (!$skip) {
                $kept[] = $row;
            }
        }
        $header = implode("\n", $kept);
        // PHPMailer ends lines for this transport the way the server system does. A message handed over as a file needs CRLF.
        $mime = Mailer::normalizeBreaks(rtrim($header, "\r\n") . "\n\n" . $body, "\r\n");
        $parts = '';
        $recipients = array_merge($mailer->getToAddresses(), $mailer->getCcAddresses(), $mailer->getBccAddresses());
        foreach (array_column($recipients, 0) as $address) {
            $parts .= '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="to"' . "\r\n\r\n" . $address . "\r\n";
        }
        $parts .= '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="message"; filename="message.mime"' . "\r\n"
            . 'Content-Type: message/rfc822' . "\r\n\r\n" . $mime . "\r\n"
            . '--' . $boundary . '--' . "\r\n";
        return [
            'url' => 'https://' . self::region_host($api, 'api.mailgun.net', 'api.eu.mailgun.net') . '/v3/' . rawurlencode($api['domain']) . '/messages.mime',
            'headers' => [
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic sign-in.
                'authorization' => 'Basic ' . base64_encode('api:' . $api['key']),
                'content-type' => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body' => $parts,
        ];
    }

    // SendGrid ---------------------------------------------------------------

    /**
     * Request for the API of SendGrid.
     */
    private static function sendgrid(array $api, array $message): array
    {
        $person = static fn(array $entry): array => array_filter(['email' => $entry['email'], 'name' => $entry['name']]);
        $recipients = ['to' => array_map($person, $message['to'])];
        foreach (['cc', 'bcc'] as $kind) {
            if ($message[$kind]) {
                $recipients[$kind] = array_map($person, $message[$kind]);
            }
        }
        $payload = [
            'personalizations' => [$recipients],
            'from' => $person($message['from']),
            'subject' => $message['subject'],
            'content' => [],
        ];
        if (count($message['reply_to']) === 1) {
            $payload['reply_to'] = $person($message['reply_to'][0]);
        } elseif ($message['reply_to']) {
            $payload['reply_to_list'] = array_map($person, $message['reply_to']);
        }
        // SendGrid expects the plain text before the HTML part and no empty part.
        $text = self::plain_text($message);
        if ($text !== '') {
            $payload['content'][] = ['type' => 'text/plain', 'value' => $text];
        }
        if ($message['html'] !== '') {
            $payload['content'][] = ['type' => 'text/html', 'value' => $message['html']];
        }
        if ($message['headers']) {
            $payload['headers'] = $message['headers'];
        }
        foreach ($message['files'] as $file) {
            $payload['attachments'][] = [
                'content' => $file['content'], 'filename' => $file['name'], 'type' => $file['type'],
                'disposition' => $file['inline'] ? 'inline' : 'attachment',
            ] + ($file['inline'] ? ['content_id' => $file['cid']] : []);
        }
        return [
            'url' => 'https://' . self::region_host($api, 'api.sendgrid.com', 'api.eu.sendgrid.com') . '/v3/mail/send',
            'headers' => ['authorization' => 'Bearer ' . $api['key'], 'content-type' => 'application/json'],
            'body' => self::json($payload),
        ];
    }

    // Postmark ---------------------------------------------------------------

    /**
     * Request for the API of Postmark.
     */
    private static function postmark(array $api, array $message): array
    {
        $payload = [
            'From' => self::mailbox($message['from']),
            'To' => implode(', ', self::mailboxes($message['to'])),
            'Subject' => $message['subject'],
        ];
        foreach (['Cc' => 'cc', 'Bcc' => 'bcc', 'ReplyTo' => 'reply_to'] as $field => $kind) {
            if ($message[$kind]) {
                $payload[$field] = implode(', ', self::mailboxes($message[$kind]));
            }
        }
        if ($message['html'] !== '') {
            $payload['HtmlBody'] = $message['html'];
        }
        $text = self::plain_text($message);
        if ($text !== '') {
            $payload['TextBody'] = $text;
        }
        foreach ($message['headers'] as $name => $value) {
            $payload['Headers'][] = ['Name' => $name, 'Value' => $value];
        }
        foreach ($message['files'] as $file) {
            $payload['Attachments'][] = ['Name' => $file['name'], 'Content' => $file['content'], 'ContentType' => $file['type']]
                + ($file['inline'] ? ['ContentID' => 'cid:' . $file['cid']] : []);
        }
        return [
            'url' => 'https://api.postmarkapp.com/email',
            'headers' => ['x-postmark-server-token' => $api['key'], 'accept' => 'application/json', 'content-type' => 'application/json'],
            'body' => self::json($payload),
        ];
    }

    // Mailjet ----------------------------------------------------------------

    /**
     * Request for the API of Mailjet. It takes only one address for replies.
     */
    private static function mailjet(array $api, array $message): array
    {
        $person = static fn(array $entry): array => array_filter(['Email' => $entry['email'], 'Name' => $entry['name']]);
        $mail = [
            'From' => $person($message['from']),
            'To' => array_map($person, $message['to']),
            'Subject' => $message['subject'],
        ];
        foreach (['Cc' => 'cc', 'Bcc' => 'bcc'] as $field => $kind) {
            if ($message[$kind]) {
                $mail[$field] = array_map($person, $message[$kind]);
            }
        }
        if ($message['reply_to']) {
            $mail['ReplyTo'] = $person($message['reply_to'][0]);
        }
        if ($message['html'] !== '') {
            $mail['HTMLPart'] = $message['html'];
        }
        $text = self::plain_text($message);
        if ($text !== '') {
            $mail['TextPart'] = $text;
        }
        if ($message['headers']) {
            $mail['Headers'] = $message['headers'];
        }
        foreach ($message['files'] as $file) {
            $entry = ['Filename' => $file['name'], 'ContentType' => $file['type'], 'Base64Content' => $file['content']];
            if ($file['inline']) {
                $mail['InlinedAttachments'][] = $entry + ['ContentID' => $file['cid']];
            } else {
                $mail['Attachments'][] = $entry;
            }
        }
        return [
            'url' => 'https://api.mailjet.com/v3.1/send',
            'headers' => [
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic sign-in.
                'authorization' => 'Basic ' . base64_encode($api['key'] . ':' . $api['secret']),
                'content-type' => 'application/json',
            ],
            'body' => self::json(['Messages' => [$mail]]),
        ];
    }

    // SMTP2GO ----------------------------------------------------------------

    /**
     * Request for the API of SMTP2GO. Addresses for replies travel as a header.
     */
    private static function smtp2go(array $api, array $message): array
    {
        $payload = [
            'sender' => self::mailbox($message['from']),
            'to' => self::mailboxes($message['to']),
            'subject' => $message['subject'],
        ];
        foreach (['cc', 'bcc'] as $kind) {
            if ($message[$kind]) {
                $payload[$kind] = self::mailboxes($message[$kind]);
            }
        }
        if ($message['html'] !== '') {
            $payload['html_body'] = $message['html'];
        }
        $text = self::plain_text($message);
        if ($text !== '') {
            $payload['text_body'] = $text;
        }
        if ($message['reply_to']) {
            $payload['custom_headers'][] = ['header' => 'Reply-To', 'value' => implode(', ', self::mailboxes($message['reply_to']))];
        }
        foreach ($message['headers'] as $name => $value) {
            $payload['custom_headers'][] = ['header' => $name, 'value' => $value];
        }
        foreach ($message['files'] as $file) {
            // SMTP2GO finds an embedded image by its file name, so the name must be the reference used in the text.
            $payload[$file['inline'] ? 'inlines' : 'attachments'][] = [
                'filename' => $file['inline'] ? $file['cid'] : $file['name'],
                'fileblob' => $file['content'],
                'mimetype' => $file['type'],
            ];
        }
        return [
            'url' => 'https://' . self::region_host($api, 'api.smtp2go.com', 'eu-api.smtp2go.com') . '/v3/email/send',
            'headers' => ['x-smtp2go-api-key' => $api['key'], 'accept' => 'application/json', 'content-type' => 'application/json'],
            'body' => self::json($payload),
        ];
    }

    // Resend -----------------------------------------------------------------

    /**
     * Request for the API of Resend. Recipients are passed on without their names.
     */
    private static function resend(array $api, array $message): array
    {
        $payload = [
            'from' => self::mailbox($message['from']),
            'to' => array_column($message['to'], 'email'),
            'subject' => $message['subject'],
        ];
        foreach (['cc', 'bcc', 'reply_to'] as $kind) {
            if ($message[$kind]) {
                $payload[$kind] = array_column($message[$kind], 'email');
            }
        }
        if ($message['html'] !== '') {
            $payload['html'] = $message['html'];
        }
        $text = self::plain_text($message);
        if ($text !== '') {
            $payload['text'] = $text;
        }
        if ($message['headers']) {
            $payload['headers'] = $message['headers'];
        }
        foreach ($message['files'] as $file) {
            $payload['attachments'][] = ['filename' => $file['name'], 'content' => $file['content'], 'content_type' => $file['type']]
                + ($file['inline'] ? ['content_id' => $file['cid']] : []);
        }
        return [
            'url' => 'https://api.resend.com/emails',
            'headers' => ['authorization' => 'Bearer ' . $api['key'], 'content-type' => 'application/json'],
            'body' => self::json($payload),
        ];
    }
}
