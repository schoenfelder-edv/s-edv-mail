<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

defined('ABSPATH') || exit;

/**
 * Remembers whether the message body was already handed to the SMTP server,
 * and the refusal of the server. PHPMailer drops that answer when it closes the connection.
 * If the addresses of the server were checked before, it connects only to these, without looking up the name again.
 */
final class RelayState extends SMTP
{
    public bool $data_started = false;

    /**
     * True if the whole message was handed over, but the server did not answer any more.
     */
    public bool $unanswered = false;

    /**
     * True if the server read the whole message and then refused it. Nobody gets the email then.
     */
    public bool $rejected = false;

    /**
     * True if the server refused at least one recipient only for now.
     */
    public bool $put_off = false;

    /**
     * True if the latest command got no answer at all.
     */
    private bool $silent = false;
    public array $refusal = [];

    /**
     * Checked addresses of the server. The connection goes to them instead of looking up the name again.
     */
    public array $addresses = [];
    private ?string $greeting = null;

    /**
     * Tries the checked addresses one after the other within one time limit and stops as soon as a server has answered,
     * so a server with many addresses gets a wrong password only once.
     */
    public function connect($host, $port = null, $timeout = 30, $options = [])
    {
        $prefix = preg_match('#^\w+://#', (string) $host, $found) === 1 ? $found[0] : '';
        $hosts = $this->addresses === [] ? [$host] : array_map(
            static fn(string $address): string => $prefix . (str_contains($address, ':') ? '[' . $address . ']' : $address),
            $this->addresses
        );
        $deadline = time() + (int) $timeout;
        foreach ($hosts as $target) {
            $this->greeting = null;
            if (parent::connect($target, $port, max(1, $deadline - time()), $options)) {
                return true;
            }
            if (preg_match('/^([45]\d\d)[ -](?:([45]\.\d{1,3}\.\d{1,3})\s+)?(.*)/s', (string) $this->greeting, $reply) === 1) {
                $this->refusal = [];
                $this->setError('The server refused the connection', trim($reply[3]), $reply[1], $reply[2]);
            }
            if ($this->greeting !== null || time() >= $deadline) {
                break;
            }
        }
        return false;
    }

    /**
     * Keeps the first answer of the server, so connect() can tell a refusal from silence, and notes a command without one.
     */
    protected function get_lines()
    {
        $lines = parent::get_lines();
        $this->greeting ??= $lines !== '' ? $lines : null;
        $this->silent = $lines === '';
        return $lines;
    }

    /**
     * Forgets what happened to the previous message.
     */
    public function forget(): void
    {
        $this->data_started = false;
        $this->unanswered = false;
        $this->rejected = false;
        $this->put_off = false;
        $this->silent = false;
        $this->refusal = [];
    }

    /**
     * True if the server took the message for nobody and another attempt may work: it answered with a temporary code or
     * the connection broke before the message was handed over. A code that contradicts its reason does not count.
     */
    public function temporary(): bool
    {
        if ($this->data_started && !$this->rejected) {
            return false;
        }
        // An earlier refusal, for example of one of several recipients, is not the reason when the connection broke later.
        if ($this->silent || (!$this->rejected && $this->put_off)) {
            return true;
        }
        return self::later((int) ($this->refusal['smtp_code'] ?? 0), (string) ($this->refusal['smtp_code_ex'] ?? ''));
    }

    /**
     * True for an answer that refuses only for now.
     */
    private static function later(int $code, string $extended): bool
    {
        return $code >= 400 && $code < 500 && !str_starts_with($extended, '5');
    }

    /**
     * Notes a recipient the server refuses only for now. With several recipients the last answer says nothing about the others.
     */
    public function recipient($address, $dsn = '')
    {
        $accepted = parent::recipient($address, $dsn);
        if (!$accepted) {
            $error = $this->getError();
            $this->put_off = $this->put_off || self::later((int) $error['smtp_code'], (string) $error['smtp_code_ex']);
        }
        return $accepted;
    }

    /**
     * Notes whether the server received any part of the message and whether it answered. Only then is it clear if
     * another attempt could send the email twice.
     */
    public function data($msg_data)
    {
        $this->data_started = true;
        $sent = parent::data($msg_data);
        if (!$sent) {
            $error = $this->getError();
            $this->rejected = self::answered($error['smtp_code']);
            // A server that refuses the command itself has not received any part of the message.
            if (in_array($error['error'], ['DATA command failed', 'Called DATA without being connected'], true)) {
                $this->data_started = false;
            } else {
                $this->unanswered = !$this->rejected;
            }
        }
        return $sent;
    }

    /**
     * After an error PHPMailer says goodbye to the server. What goes wrong there must not replace the reason.
     */
    public function quit($close_on_error = true)
    {
        $refusal = $this->refusal;
        $error = $this->error;
        $silent = $this->silent;
        $done = parent::quit($close_on_error);
        $this->refusal = $refusal;
        $this->error = $error;
        $this->silent = $silent;
        return $done;
    }

    /**
     * Keeps the error that explains the failure, because PHPMailer replaces it with every later one.
     */
    protected function setError($message, $detail = '', $smtp_code = '', $smtp_code_ex = '')
    {
        $detail = (string) $detail;
        $known = self::answered($this->refusal['smtp_code'] ?? 0);
        // A reply with a status code is the reason. A later note without one, such as a closed connection, must not replace it.
        if ((string) $message !== '' && (self::answered($smtp_code) || !$known)) {
            $before = (string) ($this->refusal['detail'] ?? '');
            // A failed encryption causes several warnings in a row, and only the first one names the certificate.
            if (!$known && !self::answered($smtp_code) && $before !== '' && !str_contains($detail, $before)) {
                $detail = str_contains($before, $detail) ? $before : $before . ' ' . $detail;
            }
            $this->refusal = ['error' => (string) $message, 'detail' => $detail, 'smtp_code' => (string) $smtp_code, 'smtp_code_ex' => (string) $smtp_code_ex];
        }
        // PHPMailer noticed the closed connection before it sent the command, so there was no answer to read.
        $this->silent = $this->silent || str_ends_with((string) $message, 'without being connected');
        parent::setError($message, $detail, $smtp_code, $smtp_code_ex);
    }

    /**
     * True for a status code with which a server refuses a command.
     */
    private static function answered($code): bool
    {
        return (int) $code >= 400 && (int) $code < 600;
    }
}

/**
 * Adds mail services, the routing data for the email log and one attempt through the backup connection to
 * PHPMailer.
 */
trait ConnectionFailover
{
    public string $s_edv_mail_connection = Connections::PRIMARY;
    public string $s_edv_mail_sender = '';
    public string $s_edv_mail_from = '';
    public string $s_edv_mail_from_name = '';
    public string $s_edv_mail_source = '';
    public array $s_edv_mail_former = [];
    public array $s_edv_mail_blocked = [];

    /**
     * Addresses of copies that became the main recipient, because every direct recipient is blocked.
     */
    public array $s_edv_mail_raised = [];

    /**
     * Number of the WooCommerce order the email belongs to, or 0.
     */
    public int $s_edv_mail_order = 0;
    public string $s_edv_mail_original_body = '';
    public array $s_edv_mail_backup = [];

    /**
     * Why the connection chosen by a routing rule cannot be used, empty if it can.
     */
    public array $s_edv_mail_unusable = [];

    /**
     * The test email checks only the main connection and never switches to the backup connection.
     */
    public bool $s_edv_mail_test = false;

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
     * True while the access data of a connection of this plugin is set. The server of an email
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
        $this->s_edv_mail_raised = [];
        $this->s_edv_mail_order = 0;
        $this->s_edv_mail_original_body = '';
        $this->s_edv_mail_backup = [];
        $this->s_edv_mail_unusable = [];
        $this->s_edv_mail_test = false;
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
     * that this plugin does not handle cannot leave with its access data, sender or backup connection.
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
        // Another plugin that sends the next email itself finds the mailer as PHPMailer starts it,
        // with automatic STARTTLS and the usual checks of the certificate.
        $this->Mailer = 'mail';
        $this->Host = 'localhost';
        $this->Port = 25;
        $this->SMTPSecure = '';
        $this->SMTPAutoTLS = true;
        $this->SMTPOptions = [];
        $this->Timeout = 300;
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
        if (!empty($this->s_edv_mail_problem['uncertain']) && ($this->s_edv_mail_problem['failure'] ?? '') !== 'recipient') {
            return 'uncertain';
        }
        if (($this->s_edv_mail_problem['failure'] ?? '') !== '') {
            return (string) $this->s_edv_mail_problem['failure'];
        }
        // Newer PHPMailer versions wrap a failed token request in their own fixed message.
        if (str_contains($message, OAuthFlow::FAILURE) || str_contains($message, 'SMTP authentication error')) {
            return 'authentication';
        }
        foreach ([
            'authenticate' => 'authentication',
            'connect_host' => 'connection',
            'smtp_connect_failed' => 'connection',
            'recipients_failed' => 'recipient',
            'data_not_accepted' => 'message',
            'from_failed' => 'sender',
        ] as $key => $category) {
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
     * Notes that the message is built. Only a failure after this point may lead to the backup connection.
     */
    public function postSend()
    {
        $this->s_edv_mail_built = true;
        return parent::postSend();
    }

    /**
     * All recipients in lower case. PHPMailer keeps addresses with an umlaut domain in a list of their own until it sends.
     */
    public function s_edv_mail_recipients(): array
    {
        $queued = array_map(fn(array $entry): string => (string) $this->punyencodeAddress((string) $entry[1]), array_values($this->RecipientsQueue));
        return array_values(array_unique(array_map('strtolower', array_merge(array_map('strval', array_keys($this->all_recipients)), $queued))));
    }

    /**
     * The addresses of one kind (to, cc, bcc or Reply-To) with their names, each once. Includes those with an umlaut domain if
     * the attempt ended before PHPMailer took them over.
     */
    public function s_edv_mail_people(string $kind): array
    {
        [$ready, $waiting] = $kind === 'Reply-To' ? [$this->ReplyTo, $this->ReplyToQueue] : [$this->$kind, $this->RecipientsQueue];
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
     * Takes blocked addresses out of the recipients and notes them for the email log. All others still get the email.
     */
    public function s_edv_mail_leave_out_blocked(): void
    {
        $this->s_edv_mail_blocked = Blocked::among($this->s_edv_mail_recipients());
        if ($this->s_edv_mail_blocked === []) {
            return;
        }
        $keep = fn(array $entry): bool => !in_array(strtolower((string) $entry[0]), $this->s_edv_mail_blocked, true);
        $this->to = array_values(array_filter($this->to, $keep));
        $this->cc = array_values(array_filter($this->cc, $keep));
        $this->bcc = array_values(array_filter($this->bcc, $keep));
        $this->all_recipients = array_diff_key($this->all_recipients, array_flip($this->s_edv_mail_blocked));
        $this->RecipientsQueue = array_filter($this->RecipientsQueue, fn(array $entry): bool => !in_array(strtolower((string) $this->punyencodeAddress((string) $entry[1])), $this->s_edv_mail_blocked, true));
        $queued = array_column($this->RecipientsQueue, 0);
        if ($this->to !== [] || in_array('to', $queued, true)) {
            return;
        }
        // Mail services refuse an email without a main recipient. A hidden copy only moves up if nobody else would see it.
        if ($this->cc !== []) {
            $this->to[] = array_shift($this->cc);
            $this->s_edv_mail_raised = array_column($this->to, 0);
        } elseif (in_array('cc', $queued, true)) {
            $key = array_keys($this->RecipientsQueue)[array_search('cc', $queued, true)];
            $this->RecipientsQueue[$key][0] = 'to';
            $this->s_edv_mail_raised = [(string) $this->punyencodeAddress((string) $this->RecipientsQueue[$key][1])];
        } elseif ($queued === [] && count($this->bcc) === 1) {
            $this->to[] = array_shift($this->bcc);
            $this->s_edv_mail_raised = array_column($this->to, 0);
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
        return preg_match('#^\s*multipart/.*boundary=\s*"?([^";\r\n]+)#ims', implode("\n", $types), $found) === 1 ? trim($found[1]) : '';
    }

    /**
     * One send attempt. Returns whether it worked and the exception, if there was one. Keeps the answer of the server for
     * the log if it fails. A connection a rule chose but nobody can use fails at once. An email from the queue skips a connection that could not be reached before in the same run,
     * and a connection that fails this way is noted for the following ones.
     */
    private function s_edv_mail_attempt(RelayState $relay): array
    {
        $this->s_edv_mail_problem = [];
        $this->s_edv_mail_built = false;
        $relay->forget();
        $error = null;
        $known = $this->s_edv_mail_unusable;
        if ($known === [] && $this->s_edv_mail_queued) {
            $known = Queue::unreachable($this->s_edv_mail_connection);
        }
        if ($known !== []) {
            $this->s_edv_mail_problem = $known;
            $this->s_edv_mail_built = true;
            $this->ErrorInfo = (string) $known['message'];
            return [false, new Exception($this->ErrorInfo)];
        }
        $started = microtime(true);
        // The address is checked again right before the connection, a name can point elsewhere since it was saved.
        $addresses = $this->Mailer === 'smtp' && $this->s_edv_mail_applied && !$this->s_edv_mail_operator_host ? Host::addresses((string) $this->Host) : null;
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
        if (!$sent) {
            $smtp = $this->Mailer === 'smtp';
            $reply = $smtp ? $relay->refusal : [];
            $this->s_edv_mail_problem += [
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
            // A server can repeat the password in its answer.
            $secrets = array_filter([(string) $this->Password, base64_encode((string) $this->Password), base64_encode("\0{$this->Username}\0{$this->Password}")], static fn(string $value): bool => strlen($value) >= 6);
            foreach (['message', 'detail'] as $key) {
                $this->s_edv_mail_problem[$key] = str_replace($secrets, '***', (string) $this->s_edv_mail_problem[$key]);
            }
            if ($this->s_edv_mail_queued && Queue::unreached(['failure' => $this->s_edv_mail_failure($error ? $error->getMessage() : (string) $this->ErrorInfo)] + $this->s_edv_mail_problem)) {
                Queue::mark_unreachable($this->s_edv_mail_connection, ['failure' => 'connection'] + $this->s_edv_mail_problem, microtime(true) - $started);
            }
        }
        return [$sent, $error];
    }

    /**
     * Sends through the chosen connection and switches to the backup connection
     * only while the message has not been handed over yet and another server could still take it. With several recipients
     * the last refusal says nothing about the others. Throws the last error if both fail.
     */
    public function send()
    {
        $relay = $this->getSMTPInstance();
        if (!$relay instanceof RelayState) {
            $relay = new RelayState();
            $this->setSMTPInstance($relay);
        }
        // A server that stops answering ends the attempt after a minute instead of holding the request for five.
        $relay->Timelimit = MINUTE_IN_SECONDS;
        $this->s_edv_mail_first_problem = [];
        [$sent, $error] = $this->s_edv_mail_attempt($relay);

        $handed_over = $relay->data_started || !empty($this->s_edv_mail_problem['uncertain']);
        $problem = $sent ? [] : ['failure' => $this->s_edv_mail_failure($error ? $error->getMessage() : (string) $this->ErrorInfo)] + $this->s_edv_mail_problem;
        if (!$sent && $this->s_edv_mail_backup && $this->s_edv_mail_built && !$handed_over 
            && (count($this->s_edv_mail_recipients()) > 1 || !Queue::unknown_address($problem))) {
            $backup = $this->s_edv_mail_backup;
            $this->s_edv_mail_backup = [];
            $this->s_edv_mail_unusable = [];
            $this->s_edv_mail_first_problem = $problem + ['connection' => $this->s_edv_mail_connection];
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

if (class_exists('WP_PHPMailer', false)) {
    /**
     * The mailer for versions of WordPress that bring their own class on top of PHPMailer.
     */
    final class Mailer extends \WP_PHPMailer
    {
        use ConnectionFailover;
    }
} else {
    /**
     * The mailer for versions of WordPress that use PHPMailer directly.
     */
    final class Mailer extends \PHPMailer\PHPMailer\PHPMailer
    {
        use ConnectionFailover;
    }
}
