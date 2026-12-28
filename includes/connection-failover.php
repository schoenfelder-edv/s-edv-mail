<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use PHPMailer\PHPMailer\Exception;

defined('ABSPATH') || exit;

/**
 * Adds mail services, the routing data for the email log and one attempt through the backup connection to
 * PHPMailer.
 */
trait ConnectionFailover
{
    public string $s_edv_mail_connection = Connections::PRIMARY;
    public string $s_edv_mail_sender = '';

    /**
     * The address for bounces that another plugin has set for this email. Empty if none did.
     */
    public string $s_edv_mail_bounces = '';
    public string $s_edv_mail_from = '';
    public string $s_edv_mail_from_name = '';
    public string $s_edv_mail_source = '';
    public array $s_edv_mail_former = [];
    public array $s_edv_mail_blocked = [];

    /**
     * The recipients by kind (to, cc, bcc) before the blocked ones were left out. Empty if none was.
     */
    public array $s_edv_mail_written = [];

    /**
     * Addresses of copies that became the main recipient, because every direct recipient is blocked.
     */
    public array $s_edv_mail_raised = [];

    /**
     * Numbers of the failed log entries this email repeats.
     */
    public array $s_edv_mail_repeats = [];

    /**
     * True if the sending plugin gave the headers as a text and not as a list.
     */
    public bool $s_edv_mail_header_text = false;

    /**
     * The reply and copy address that come from the settings and not from the email, by kind (Reply-To, Bcc).
     */
    public array $s_edv_mail_added = [];

    /**
     * The copy address from the settings if the server took the email but refused only this address.
     */
    public string $s_edv_mail_copy_refused = '';

    /**
     * Number of the WooCommerce order the email belongs to, or 0.
     */
    public int $s_edv_mail_order = 0;
    public string $s_edv_mail_original_body = '';
    public array $s_edv_mail_backup = [];

    /**
     * Why the email cannot go out through the chosen connection: a routing rule names one that cannot be used, or every
     * recipient is blocked. Empty if it can.
     */
    public array $s_edv_mail_unusable = [];

    /**
     * A test email checks only one connection, named by $s_edv_mail_via, and never switches to the backup connection.
     */
    public bool $s_edv_mail_test = false;
    public string $s_edv_mail_via = Connections::PRIMARY;

    /**
     * What this website and the mail server said to each other during a test email.
     */
    public array $s_edv_mail_dialog = [];

    /**
     * True for an email that comes from the queue.
     */
    public bool $s_edv_mail_queued = false;

    /**
     * Time window of the send limit in which this email was counted, 0 if it was not counted.
     */
    public int $s_edv_mail_bucket = 0;

    /**
     * True if a file of the email was already missing when it was put into the queue.
     */
    public bool $s_edv_mail_incomplete = false;

    /**
     * The routing rule that chose the connection, for the email log.
     */
    public array $s_edv_mail_rule = [];
    public array $s_edv_mail_tracking = [];
    public array $s_edv_mail_api = [];
    public array $s_edv_mail_problem = [];
    public array $s_edv_mail_first_problem = [];
    public bool $s_edv_mail_fallback_used = false;
    public bool $s_edv_mail_configured = false;
    public bool $s_edv_mail_handling = false;
    public bool $s_edv_mail_sensitive = false;
    public bool $s_edv_mail_operator_host = false;

    /**
     * True while the sign-in details of a connection of this plugin is set. The server of an email
     * that another plugin sends on its own is not checked.
     */
    public bool $s_edv_mail_applied = false;

    /**
     * True once PHPMailer has built the message and hands it to the connection.
     */
    private bool $s_edv_mail_built = false;

    /**
     * Clears what belongs to a single message. The mailer is shared by all emails of a request.
     */
    public function s_edv_mail_reset(): void
    {
        $this->s_edv_mail_connection = Connections::PRIMARY;
        $this->s_edv_mail_from = '';
        $this->s_edv_mail_from_name = '';
        $this->s_edv_mail_source = '';
        $this->s_edv_mail_former = [];
        $this->s_edv_mail_blocked = [];
        $this->s_edv_mail_written = [];
        $this->s_edv_mail_raised = [];
        $this->s_edv_mail_repeats = [];
        $this->s_edv_mail_header_text = false;
        $this->s_edv_mail_added = [];
        $this->s_edv_mail_copy_refused = '';
        $this->s_edv_mail_order = 0;
        $this->s_edv_mail_original_body = '';
        $this->s_edv_mail_backup = [];
        $this->s_edv_mail_unusable = [];
        $this->s_edv_mail_test = false;
        $this->s_edv_mail_via = Connections::PRIMARY;
        $this->s_edv_mail_dialog = [];
        $this->s_edv_mail_bucket = 0;
        $this->s_edv_mail_incomplete = false;
        $this->s_edv_mail_queued = false;
        $this->s_edv_mail_rule = [];
        $this->s_edv_mail_tracking = [];
        $this->s_edv_mail_api = [];
        $this->s_edv_mail_problem = [];
        $this->s_edv_mail_first_problem = [];
        $this->s_edv_mail_fallback_used = false;
        $this->s_edv_mail_configured = false;
        $this->s_edv_mail_sensitive = false;
        $this->s_edv_mail_operator_host = false;
        $this->s_edv_mail_applied = false;
        // PHPMailer never takes this mark back. An umlaut before the @ would let all later emails of the request fail.
        if (property_exists($this, 'UseSMTPUTF8')) {
            $this->UseSMTPUTF8 = false;
        }
    }

    /**
     * Notes one line of the dialog with the mail server. Of the lines this website sends only the known commands are kept,
     * so neither sign-in details nor the text of the email gets into it.
     */
    public function s_edv_mail_note(string $line): void
    {
        $line = trim($line);
        if (
            count($this->s_edv_mail_dialog) >= 80 ||
            (str_starts_with($line, 'CLIENT -> SERVER:') &&
                preg_match(
                    '/^CLIENT -> SERVER: (?:EHLO|HELO|STARTTLS|AUTH|MAIL|RCPT|DATA|RSET|NOOP|QUIT)\b/',
                    $line,
                ) !== 1)
        ) {
            return;
        }
        $line = (string) preg_replace('/^(CLIENT -> SERVER: AUTH \S+) .+$/s', '$1 ***', $line);
        $this->s_edv_mail_dialog[] = Settings::utf8(str_replace($this->s_edv_mail_secrets(), '***', $line), 500);
    }

    /**
     * The password in the forms in which a server can repeat it in its answer.
     */
    private function s_edv_mail_secrets(): array
    {
        return array_filter(
            [
                (string) $this->Password,
                base64_encode((string) $this->Password),
                base64_encode("\0{$this->Username}\0{$this->Password}"),
            ],
            static fn(string $value): bool => strlen($value) >= 6,
        );
    }

    /**
     * Removes the OAuth sign-in from the mailer. The setter of PHPMailer does not accept an empty value.
     */
    public function s_edv_mail_clear_oauth(): void
    {
        $this->oauth = null;
    }

    /**
     * Takes the connection of a finished message out of the shared mailer, so a later email
     * that this plugin does not handle cannot leave with its sign-in details, sender or backup connection.
     * An invitation is taken out as well, because WordPress would send it along with the next email.
     * What the log and the test email report stays until the next message starts.
     */
    public function s_edv_mail_release(): void
    {
        $this->smtpClose();
        $this->s_edv_mail_backup = [];
        $this->s_edv_mail_unusable = [];
        $this->s_edv_mail_api = [];
        $this->s_edv_mail_sender = '';
        $this->s_edv_mail_clear_oauth();
        $this->AuthType = '';
        $this->SMTPAuth = false;
        $this->Username = '';
        $this->Password = '';
        $this->Sender = '';
        $this->Ical = '';
        // Another plugin that sends the next email itself finds the mailer as PHPMailer starts it,
        // with automatic STARTTLS and the usual checks of the certificate.
        $this->Mailer = 'mail';
        $this->Host = 'localhost';
        $this->Port = 25;
        $this->SMTPSecure = '';
        $this->SMTPAutoTLS = true;
        $this->SMTPOptions = [];
        $this->Timeout = 300;
        $this->SMTPDebug = 0;
        $this->Debugoutput = 'echo';
        $this->s_edv_mail_operator_host = false;
        $this->s_edv_mail_applied = false;
        $this->s_edv_mail_queued = false;
    }

    /**
     * Maps an error message of the mailer to a category, independent of the site language. Without an answer after the
     * handover the category is uncertain. A service that named a refused recipient has answered.
     */
    public function s_edv_mail_failure(string $message): string
    {
        if (
            !empty($this->s_edv_mail_problem['uncertain']) &&
            ($this->s_edv_mail_problem['failure'] ?? '') !== 'recipient'
        ) {
            return 'uncertain';
        }
        if (($this->s_edv_mail_problem['failure'] ?? '') !== '') {
            return (string) $this->s_edv_mail_problem['failure'];
        }
        // Newer PHPMailer versions wrap a failed token request in their own fixed message.
        if (str_contains($message, OAuthFlow::FAILURE) || str_contains($message, 'SMTP authentication error')) {
            return 'authentication';
        }
        foreach (
            [
                'authenticate' => 'authentication',
                'connect_host' => 'connection',
                'smtp_connect_failed' => 'connection',
                'recipients_failed' => 'recipient',
                'data_not_accepted' => 'message',
                'from_failed' => 'sender',
            ] as $key => $category
        ) {
            $text = (string) $this->lang($key);
            if ($text !== '' && stripos($message, $text) !== false) {
                return $category;
            }
        }
        return 'mail_error';
    }

    /**
     * Called by PHPMailer for the mailer type of a mail service: hands the finished message to its HTTPS interface.
     * Takes over the message ID of the service. A refusal is kept for the log and thrown as an exception.
     */
    protected function sedvmailapiSend($header, $body): bool
    {
        $result = Providers::send($this->s_edv_mail_api, $this, (string) $header, (string) $body);
        if ($result['ok']) {
            if ($result['id'] !== '') {
                $this->lastMessageID = $result['id'];
            }
            return true;
        }
        $this->s_edv_mail_problem = $result;
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the text goes to the log and is escaped where it is shown.
        throw new Exception($result['message']);
    }

    /**
     * Notes that the message is built. Only a failure after this point may lead to the backup connection. The copy address
     * moves to the end, because PHPMailer adds recipients with an umlaut domain only while it builds the message.
     */
    public function postSend()
    {
        $this->s_edv_mail_built = true;
        $copy = strtolower($this->s_edv_mail_added['Bcc'] ?? '');
        usort(
            $this->bcc,
            static fn(array $a, array $b): int => (strtolower($a[0]) === $copy) <=> (strtolower($b[0]) === $copy),
        );
        return parent::postSend();
    }

    /**
     * All recipients in lower case. PHPMailer keeps addresses with an umlaut domain in a list of their own until it sends.
     */
    public function s_edv_mail_recipients(): array
    {
        $queued = array_map(
            fn(array $entry): string => (string) $this->punyencodeAddress((string) $entry[1]),
            array_values($this->RecipientsQueue),
        );
        return array_values(
            array_unique(
                array_map('strtolower', array_merge(array_map('strval', array_keys($this->all_recipients)), $queued)),
            ),
        );
    }

    /**
     * True if the email is written to more than one address. The copy address from the settings does not count.
     */
    public function s_edv_mail_several(): bool
    {
        $copy = strtolower($this->s_edv_mail_added['Bcc'] ?? '');
        return count(array_diff($this->s_edv_mail_recipients(), [$copy])) > 1;
    }

    /**
     * The addresses of one kind (to, cc, bcc or Reply-To) with their names, each once. Includes those with an umlaut domain if
     * the attempt ended before PHPMailer took them over.
     */
    public function s_edv_mail_people(string $kind): array
    {
        [$ready, $waiting] =
            $kind === 'Reply-To' ? [$this->ReplyTo, $this->ReplyToQueue] : [$this->$kind, $this->RecipientsQueue];
        $people = [];
        foreach ($waiting as $entry) {
            if ($entry[0] === $kind) {
                $address = (string) $this->punyencodeAddress((string) $entry[1]);
                $people[$address] = [$address, (string) ($entry[2] ?? '')];
            }
        }
        return array_values(array_column($ready, null, 0) + $people);
    }

    /**
     * Takes blocked addresses out of the recipients and notes them for the email log, together with the recipients as they were
     * before. All others still get the email.
     */
    public function s_edv_mail_leave_out_blocked(): void
    {
        $this->s_edv_mail_blocked = Blocked::among($this->s_edv_mail_recipients());
        if ($this->s_edv_mail_blocked === []) {
            return;
        }
        foreach (['to', 'cc', 'bcc'] as $kind) {
            $this->s_edv_mail_written[$kind] = $this->s_edv_mail_people($kind);
        }
        $keep = fn(array $entry): bool => !in_array(strtolower((string) $entry[0]), $this->s_edv_mail_blocked, true);
        $this->to = array_values(array_filter($this->to, $keep));
        $this->cc = array_values(array_filter($this->cc, $keep));
        $this->bcc = array_values(array_filter($this->bcc, $keep));
        $this->all_recipients = array_diff_key($this->all_recipients, array_flip($this->s_edv_mail_blocked));
        $this->RecipientsQueue = array_filter(
            $this->RecipientsQueue,
            fn(array $entry): bool => !in_array(
                strtolower((string) $this->punyencodeAddress((string) $entry[1])),
                $this->s_edv_mail_blocked,
                true,
            ),
        );
        $queued = array_column($this->RecipientsQueue, 0);
        if ($this->to !== [] || in_array('to', $queued, true)) {
            return;
        }
        // Mail services refuse an email without a main recipient. A hidden copy only moves up if nobody else would see it.
        $next = in_array('cc', $queued, true) ? 'cc' : 'bcc';
        if ($this->cc !== []) {
            $this->to[] = array_shift($this->cc);
            $this->s_edv_mail_raised = array_column($this->to, 0);
        } elseif ($next === 'cc' || ($queued === ['bcc'] && $this->bcc === [])) {
            $key = array_keys($this->RecipientsQueue)[array_search($next, $queued, true)];
            $this->RecipientsQueue[$key][0] = 'to';
            $this->s_edv_mail_raised = [(string) $this->punyencodeAddress((string) $this->RecipientsQueue[$key][1])];
        } elseif ($queued === [] && count($this->bcc) === 1) {
            $this->to[] = array_shift($this->bcc);
            $this->s_edv_mail_raised = array_column($this->to, 0);
        }
    }

    /**
     * Keeps the recipients that PHPMailer holds aside because of their umlaut domain. It would lose each one that is the reply
     * address as well. A direct one that is also in Cc or Bcc would only stay there, and mail services refuse an email without
     * a direct recipient.
     */
    public function s_edv_mail_keep_recipients(): void
    {
        // PHPMailer merges this list into that of the recipients, where the same address as key would replace the recipient.
        $this->ReplyToQueue = array_values($this->ReplyToQueue);
        $direct = array_map('strtolower', array_column($this->s_edv_mail_people('to'), 0));
        foreach (array_diff($direct, array_map('strtolower', array_column($this->to, 0))) as $address) {
            $other = static fn(array $entry): bool => strtolower((string) $entry[0]) !== $address;
            $this->cc = array_values(array_filter($this->cc, $other));
            $this->bcc = array_values(array_filter($this->bcc, $other));
            unset($this->all_recipients[$address]);
        }
    }

    /**
     * True if the text of the message is HTML, however the sending plugin has marked it.
     */
    public function s_edv_mail_html(): bool
    {
        $type = strtolower(trim((string) $this->ContentType));
        if ($this->AltBody !== '' || str_starts_with($type, 'text/html')) {
            return true;
        }
        return str_starts_with($type, 'multipart/alternative') && $this->s_edv_mail_boundary() === '';
    }

    /**
     * Boundary of a text that the sending plugin has already built from several parts, or an empty string.
     */
    public function s_edv_mail_boundary(): string
    {
        $types = [(string) $this->ContentType];
        foreach ($this->getCustomHeaders() as $header) {
            if (strcasecmp((string) $header[0], 'Content-Type') === 0) {
                $types[] = (string) ($header[1] ?? '');
            }
        }
        return preg_match('#^\s*multipart/.*boundary=\s*"?([^";\r\n]+)#ims', implode("\n", $types), $found) === 1
            ? trim($found[1])
            : '';
    }

    /**
     * One send attempt. Returns whether it worked and the exception, if there was one. An email that cannot go out through
     * the chosen connection fails at once. An email from the queue skips a connection that could not be reached before in
     * the same run.
     */
    private function s_edv_mail_attempt(RelayState $relay): array
    {
        $this->s_edv_mail_problem = [];
        $this->s_edv_mail_built = false;
        $relay->forget();
        $relay->copy = strtolower($this->s_edv_mail_added['Bcc'] ?? '');
        $error = null;
        $known = $this->s_edv_mail_unusable;
        if ($known === [] && $this->s_edv_mail_queued) {
            $known = Queue::unreachable($this->s_edv_mail_connection);
        }
        if ($known !== []) {
            $this->s_edv_mail_problem = $known + ['connection' => $this->s_edv_mail_connection];
            $this->s_edv_mail_built = true;
            $this->ErrorInfo = (string) $known['message'];
            return [false, new Exception($this->ErrorInfo)];
        }
        $started = microtime(true);
        // The address is checked again right before the connection, a name can point elsewhere since it was saved.
        $addresses =
            $this->Mailer === 'smtp' && $this->s_edv_mail_applied && !$this->s_edv_mail_operator_host
                ? Host::addresses((string) $this->Host)
                : null;
        if ($addresses === []) {
            [$reason, $message] = Host::problem(trim((string) $this->Host, '[]'));
            $this->s_edv_mail_problem = ['failure' => 'connection', 'reason' => $reason];
            // The message itself is fine, the backup connection may send it.
            $this->s_edv_mail_built = true;
            $this->ErrorInfo = $message;
            $sent = false;
            $error = new Exception($message);
        } else {
            $options = $this->SMTPOptions;
            $relay->addresses = $addresses ?? [];
            if ($addresses !== null) {
                // The connection goes to the checked addresses, the certificate is still checked against the name.
                $this->SMTPOptions['ssl']['peer_name'] ??= rtrim(trim((string) $this->Host, '[]'), '.');
            }
            try {
                $sent = (bool) parent::send();
            } catch (Exception $exception) {
                $sent = false;
                $error = $exception;
            } finally {
                $relay->addresses = [];
                $this->SMTPOptions = $options;
            }
        }
        if (
            !$sent &&
            $relay->data_started &&
            !$relay->rejected &&
            !$relay->unanswered &&
            $relay->refused === [$relay->copy]
        ) {
            // Everybody the email was written to gets it. As a failure it would be sent to them a second time.
            $this->s_edv_mail_copy_refused = $relay->copy;
            $this->ErrorInfo = '';
            $sent = true;
            $error = null;
        }
        if (!$sent) {
            $this->s_edv_mail_describe($relay, $error, microtime(true) - $started);
        }
        return [$sent, $error];
    }

    /**
     * Keeps what is known about a failed attempt for the log, without the password. For an email from the queue a connection
     * that works for no email at the moment is noted, so the following emails of the same run skip it.
     */
    private function s_edv_mail_describe(RelayState $relay, ?Exception $error, float $seconds): void
    {
        $smtp = $this->Mailer === 'smtp';
        $reply = $smtp ? $relay->refusal : [];
        $silent = $smtp && $relay->broke_off();
        if ($silent) {
            // PHPMailer names the step at which it happened, as if the server had refused the sign-in or an address.
            $this->s_edv_mail_problem = ['failure' => 'connection', 'reason' => 'silent'];
        }
        $this->s_edv_mail_problem += [
            'connection' => $this->s_edv_mail_connection,
            'message' => (string) $this->ErrorInfo,
            'detail' => trim(($reply['error'] ?? '') . ' ' . ($reply['detail'] ?? '')),
            'code' => (int) ($reply['smtp_code'] ?? 0),
            'extended' => (string) ($reply['smtp_code_ex'] ?? ''),
            'mailer' => match ($this->Mailer) {
                Providers::MAILER => (string) ($this->s_edv_mail_api['provider'] ?? ''),
                'mail' => Settings::WEBSERVER,
                default => Settings::SMTP,
            },
            'host' => $smtp ? (string) $this->Host : '',
            'port' => $smtp ? (int) $this->Port : 0,
            'oauth' => $smtp && $this->AuthType === 'XOAUTH2',
            'uncertain' => $smtp && $relay->unanswered,
            'partial' => $smtp && $relay->data_started && !$relay->rejected,
            'temporary' => $smtp && (OAuthFlow::outage() || $relay->temporary()),
        ];
        foreach (['message', 'detail'] as $key) {
            $this->s_edv_mail_problem[$key] = str_replace(
                $this->s_edv_mail_secrets(),
                '***',
                (string) $this->s_edv_mail_problem[$key],
            );
        }
        $problem =
            ['failure' => $this->s_edv_mail_failure($error ? $error->getMessage() : (string) $this->ErrorInfo)] +
            $this->s_edv_mail_problem;
        if ($problem['failure'] === 'authentication') {
            // This email fails. The next ones wait and do not try the same sign-in details again.
            $problem['temporary'] = true;
        }
        // A server that hangs up only after it was asked to take this email may still take the next one.
        $down = $problem['failure'] === 'authentication' || Queue::unreached($problem) || ($silent && !$relay->asked);
        if ($this->s_edv_mail_queued && $down) {
            Queue::mark_unreachable($this->s_edv_mail_connection, $problem, $seconds);
        }
    }

    /**
     * Sends through the chosen connection and switches to the backup connection only if it is certain that nobody gets the
     * email from the first server and another one could still take it. That includes a refusal after the whole message was
     * received. With several recipients the last refusal says nothing about the others. Throws the last error if both fail.
     */
    public function send()
    {
        $relay = $this->getSMTPInstance();
        if (!($relay instanceof RelayState)) {
            $relay = new RelayState();
            $this->setSMTPInstance($relay);
        }
        // A server that stops answering ends the attempt after a minute instead of holding the request for five.
        $relay->Timelimit = MINUTE_IN_SECONDS;
        $this->s_edv_mail_first_problem = [];
        [$sent, $error] = $this->s_edv_mail_attempt($relay);

        $handed_over = ($relay->data_started && !$relay->rejected) || !empty($this->s_edv_mail_problem['uncertain']);
        $problem = $sent
            ? []
            : ['failure' => $this->s_edv_mail_failure($error ? $error->getMessage() : (string) $this->ErrorInfo)] +
                $this->s_edv_mail_problem;
        if (
            !$sent &&
            $this->s_edv_mail_backup &&
            $this->s_edv_mail_built &&
            !$handed_over &&
            ($this->s_edv_mail_several() || !Queue::unknown_address($problem))
        ) {
            $backup = $this->s_edv_mail_backup;
            $this->s_edv_mail_backup = [];
            $this->s_edv_mail_unusable = [];
            $this->s_edv_mail_first_problem = $problem;
            $this->smtpClose();
            $this->ErrorInfo = '';
            // The backup connection starts from the sender of the message, not from the one the first connection set.
            if ($this->s_edv_mail_from !== '') {
                $this->From = $this->s_edv_mail_from;
            }
            Connections::apply($this, $backup['connection'], $backup['name']);
            $this->s_edv_mail_connection = $backup['name'];
            $this->s_edv_mail_fallback_used = true;
            [$sent, $error] = $this->s_edv_mail_attempt($relay);
        }
        if ($error) {
            throw $error;
        }
        return $sent;
    }
}
