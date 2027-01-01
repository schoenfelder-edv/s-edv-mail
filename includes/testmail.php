<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Sends the test email and reports how far it got, for the setup page and for WP-CLI.
 */
final class TestMail
{
    /**
     * Usual ports for sending, with the encryption that goes with them.
     */
    private const PORTS = [465 => 'SSL/TLS', 587 => 'STARTTLS', 2525 => 'STARTTLS'];

    /**
     * Why a test to this address cannot start, or an empty string.
     */
    public static function obstacle(string $to): string
    {
        if (!is_email($to)) {
            return match (true) {
                $to === '' => __('Enter the address that should receive the test email.', 's-edv-mail'),
                preg_match('/[,;\s]/', $to) === 1 => __('Enter only one address for the test email.', 's-edv-mail'),
                default => __('Enter a valid recipient address for the test.', 's-edv-mail'),
            };
        }
        if (!Transport::active()) {
            return __('Save a complete connection and turn on sending before you send a test email.', 's-edv-mail');
        }
        return '';
    }

    /**
     * Sends the test through one connection only, without a key through the main connection.
     *
     * Returns the values of Log::watch(), the message for the result and the explanation:
     * the steps of the attempt and, after a failure, what happened, what to do now, where that is done and the technical
     * answer.
     */
    public static function send(string $to, string $via = Connections::PRIMARY): array
    {
        global $phpmailer;
        $failure = '';
        $problem = [];
        $tested = false;
        $dialog = '';
        // Read as soon as the test has its result, because another plugin can use the mailer for an email of its own after that.
        $listener = static function ($result) use (&$failure, &$problem, &$tested, &$dialog): void {
            global $phpmailer;
            if (!Log::own()) {
                return;
            }
            $mailer = $phpmailer instanceof Mailer ? $phpmailer : null;
            $tested = $mailer && $mailer->s_edv_mail_test && $mailer->s_edv_mail_configured;
            $dialog = $mailer ? implode("\n", $mailer->s_edv_mail_dialog) : '';
            if (!($result instanceof \WP_Error)) {
                return;
            }
            $failure = Log::failure_category($result, $mailer);
            $problem = Guidance::compact(
                $mailer ? $mailer->s_edv_mail_problem : ['message' => $result->get_error_message()],
            );
        };
        // Nothing of an earlier email of this request may count as the result of the test.
        if ($phpmailer instanceof Mailer) {
            $phpmailer->s_edv_mail_reset();
        }
        add_action('wp_mail_failed', $listener, PHP_INT_MIN);
        add_action('wp_mail_succeeded', $listener, PHP_INT_MIN);
        $outcome = Log::watch(
            static fn(): bool => Payload::send(
                [
                    'to' => $to,
                    'subject' => __('S-EDV Mail test email', 's-edv-mail'),
                    'message' => self::html($via),
                    'headers' => ['Content-Type: text/html; charset=UTF-8'],
                    'plain_part' => true,
                ],
                true,
                true,
                $via,
            ),
        );
        remove_action('wp_mail_failed', $listener, PHP_INT_MIN);
        remove_action('wp_mail_succeeded', $listener, PHP_INT_MIN);

        if ($failure === '' && !$tested) {
            return [
                'sent' => false,
                'message' => __('Another plugin took over or stopped the test email, so the connection was not tested. Turn off that plugin and send the test again.', 's-edv-mail'),
                'help' => ['trail' => [], 'place' => ''],
            ] + $outcome;
        }
        $connection = Connections::all()[$via] ?? [];
        $used = $connection['mailer'] ?? Settings::mailer();
        // A mail service keeps these two settings of a mail server, but always works with HTTPS and its key.
        $unused = array_keys(
            array_filter([
                'secure' => $used === Settings::SMTP && ($connection['encryption'] ?? '') === 'none',
                'signin' => $used === Settings::SMTP && ($connection['auth'] ?? '') === 'none',
            ]),
        );
        if ($outcome['sent']) {
            return [
                'sent' => true,
                'message' => sprintf(
                    /* translators: %s: email address. */
                    __('Your test email to %s was accepted. Check the inbox, and the spam folder if it is missing.', 's-edv-mail'),
                    $to,
                ),
                'help' => ['trail' => Guidance::trail($used, '', $unused), 'technical' => $dialog, 'place' => ''],
            ] + $outcome;
        }
        $help = Guidance::explain($failure, $problem);
        // A server that refused the connection was reached, so its name and port are right.
        $code = (int) ($problem['code'] ?? 0);
        $refused = $code >= 400 && $code < 600;
        // Some hosting providers turn off the function that tries the other ports.
        $testable = function_exists('stream_socket_client');
        if ($used === Settings::SMTP && $help['stage'] === 'connect' && !$refused && $testable) {
            array_unshift($help['steps'], self::port_advice((string) $connection['host'], (int) $connection['port']));
        }
        return [
            'sent' => false,
            'message' => match (true) {
                $failure === 'uncertain' => __('It is unclear whether the test email was sent. Check the inbox and the spam folder before you send another test.', 's-edv-mail'),
                $via !== Connections::PRIMARY => sprintf(
                    /* translators: %s: name of a connection. */
                    __('The test email could not be sent through “%s”.', 's-edv-mail'),
                    Connections::choices()[$via] ?? $via,
                ),
                Settings::get()['backup'] !== '' => __('The test email could not be sent through the main connection. The test does not switch to the backup connection, so that it shows whether the main connection works.', 's-edv-mail'),
                default => __('The test email could not be sent.', 's-edv-mail'),
            },
            'help' => $help + [
                'trail' =>
                    $help['stage'] !== ''
                        ? Guidance::trail(
                            ($problem['mailer'] ?? '') !== '' ? $problem['mailer'] : $used,
                            $help['stage'],
                            $unused,
                        )
                        : [],
                'technical' => trim(
                    Guidance::technical($problem) . "\n" . self::circumstances($problem) . "\n\n" . $dialog,
                ),
            ],
        ] + $outcome;
    }

    /**
     * The test email itself, which names the connection it went through.
     */
    private static function html(string $via): string
    {
        return MailTemplate::html(
            'good',
            __('Sending works', 's-edv-mail'),
            __('This test email was sent with S-EDV Mail.', 's-edv-mail'),
            MailTemplate::table([
                __('Connection', 's-edv-mail') => Connections::choices()[$via] ?? $via,
                __('Time', 's-edv-mail') => wp_date(Settings::date_format() . ', ' . Settings::time_format()),
            ]),
            // The recipient may be somebody who must not learn the address of the dashboard.
            [],
            sprintf(
                /* translators: %s: address of the website. */
                __('Somebody who manages %s has sent this email to test the connection.', 's-edv-mail'),
                MailTemplate::site(),
            ),
        );
    }

    /**
     * Server and time of a failed test in one line, so a provider finds the attempt in its own log.
     */
    private static function circumstances(array $problem): string
    {
        $server = ($problem['host'] ?? '') !== '' ? $problem['host'] . ':' . (int) ($problem['port'] ?? 0) . ' · ' : '';
        return $server . gmdate('Y-m-d H:i:s') . ' UTC';
    }

    /**
     * Tries the other usual ports of a mail server that could not be reached and says which one is open from here.
     */
    private static function port_advice(string $host, int $failed): string
    {
        // The same check as for a real connection: only addresses this website may connect to.
        $addresses = Host::addresses($host);
        $target = $addresses === null ? $host : $addresses[0] ?? '';
        $target = str_contains($target, ':') ? '[' . $target . ']' : $target;
        foreach ($target === '' ? [] : array_diff_key(self::PORTS, [$failed => true]) as $port => $encryption) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a closed port is an expected answer.
            $socket = @stream_socket_client('tcp://' . $target . ':' . $port, $code, $message, 3);
            if ($socket !== false) {
                fclose($socket); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a network connection, no file.
                return sprintf(
                    /* translators: 1: port number, 2: kind of encryption. */
                    __('From this web server, port %1$d of the mail server is open. Try port %1$d with %2$s.', 's-edv-mail'),
                    $port,
                    $encryption,
                );
            }
        }
        return __('The other usual ports of this mail server cannot be reached from here either. Check the server name, or ask your hosting provider whether it blocks outgoing mail ports.', 's-edv-mail');
    }
}
