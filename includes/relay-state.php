<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

use PHPMailer\PHPMailer\SMTP;

defined('ABSPATH') || exit;

/**
 * Remembers whether the message body was already handed to the SMTP server,
 * and the refusal of the server. PHPMailer drops that answer when it closes the connection.
 * If the addresses of the server were checked before, it connects only to these, without looking up the name again.
 */
final class RelayState extends SMTP
{
    /**
     * Error for a copy address that the server was not asked about.
     */
    private const NOT_OFFERED = 'The copy was not offered';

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
     * Addresses the server refused, in lower case.
     */
    public array $refused = [];

    /**
     * The copy address from the settings in lower case, or an empty string.
     */
    public string $copy = '';

    /**
     * True once the server accepted a recipient of the current message.
     */
    private bool $taken = false;

    /**
     * True if the latest command got no answer at all.
     */
    private bool $silent = false;

    /**
     * The error that explains the failure, with the status codes of the server.
     */
    public array $refusal = [];

    /**
     * True if the end mark of the current message went out completely. A server takes a message only after it.
     */
    private bool $ended = false;

    /**
     * True once the server was asked to take the current message. If it hangs up from then on, the message can be the reason.
     */
    public bool $asked = false;

    /**
     * Checked addresses of the server. The connection goes to them instead of looking up the name again.
     */
    public array $addresses = [];

    /**
     * First answer of the server on the current connection, null as long as there is none.
     */
    private ?string $greeting = null;

    /**
     * Tries the checked addresses one after the other within one time limit and stops as soon as a server has answered,
     * so a server with many addresses gets a wrong password only once.
     */
    public function connect($host, $port = null, $timeout = 30, $options = [])
    {
        $prefix = preg_match('#^\w+://#', (string) $host, $found) === 1 ? $found[0] : '';
        $hosts =
            $this->addresses === []
                ? [$host]
                : array_map(
                    static fn(string $address): string => $prefix .
                        (str_contains($address, ':') ? '[' . $address . ']' : $address),
                    $this->addresses,
                );
        $deadline = time() + (int) $timeout;
        foreach ($hosts as $target) {
            $this->greeting = null;
            if (parent::connect($target, $port, max(1, $deadline - time()), $options)) {
                return true;
            }
            if (
                preg_match(
                    '/^([45]\d\d)[ -](?:([45]\.\d{1,3}\.\d{1,3})\s+)?(.*)/s',
                    (string) $this->greeting,
                    $reply,
                ) === 1
            ) {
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
     * Sends a piece of the dialog and notes whether the server was asked to take a message and whether the end mark of the
     * message was written completely.
     */
    public function client_send($data, $command = '')
    {
        $written = parent::client_send($data, $command);
        $this->asked = $this->asked || $command === 'MAIL FROM';
        $this->ended = $command === 'DATA END' && $written === strlen($data);
        return $written;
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
        $this->refused = [];
        $this->taken = false;
        $this->silent = false;
        $this->refusal = [];
        $this->ended = false;
        $this->asked = false;
    }

    /**
     * True if the server answered at first and then no more, before it could take the message. A server that has not even
     * sent a greeting does not count, because then the port or the encryption is often wrong.
     */
    public function broke_off(): bool
    {
        return $this->silent && $this->greeting !== null && !$this->data_started;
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
     * Notes a recipient the server refuses, and whether only for now. With several recipients the last answer says nothing about the others.
     * The copy address is not offered to the server if it refused everybody before it. Otherwise only the copy would arrive,
     * and the email would count as handed over, so neither the backup connection nor the queue could try it again.
     */
    public function recipient($address, $dsn = '')
    {
        if (!$this->taken && $this->refused !== [] && strtolower((string) $address) === $this->copy) {
            parent::setError(self::NOT_OFFERED, 'not offered, because every other address was refused');
            return false;
        }
        $accepted = parent::recipient($address, $dsn);
        $this->taken = $this->taken || $accepted;
        if (!$accepted) {
            $error = $this->getError();
            $this->refused[] = strtolower((string) $address);
            $this->put_off = $this->put_off || self::later((int) $error['smtp_code'], (string) $error['smtp_code_ex']);
        }
        return $accepted;
    }

    /**
     * Notes whether the server received the whole message and whether it answered. Only then is it clear if
     * another attempt could send the email twice.
     */
    public function data($msg_data)
    {
        $this->data_started = true;
        $this->ended = false;
        $sent = parent::data($msg_data);
        if (!$sent) {
            $this->rejected = self::answered($this->getError()['smtp_code']);
            $this->data_started = $this->ended;
            $this->unanswered = $this->ended && !$this->rejected;
        }
        return $sent;
    }

    /**
     * After an error PHPMailer says goodbye to the server. What goes wrong there must not replace the reason, and neither must
     * the note about the copy address, which is no answer of the server.
     */
    public function quit($close_on_error = true)
    {
        $refusal = $this->refusal;
        $error = $this->error['error'] === self::NOT_OFFERED ? $refusal : $this->error;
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
            $this->refusal = [
                'error' => (string) $message,
                'detail' => $detail,
                'smtp_code' => (string) $smtp_code,
                'smtp_code_ex' => (string) $smtp_code_ex,
            ];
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
