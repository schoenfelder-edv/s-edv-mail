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
     * Sends the test through the main connection only.
     *
     * Returns whether the email was accepted, the message for the result and the explanation:
     * the steps of the attempt and, after a failure, what happened, what to do now and the technical answer.
     */
    public static function send(string $to): array
    {
        global $phpmailer;
        $failure = '';
        $problem = [];
        $listener = static function ($error) use (&$failure, &$problem): void {
            global $phpmailer;
            if (!$error instanceof \WP_Error) {
                return;
            }
            $mailer = $phpmailer instanceof Mailer ? $phpmailer : null;
            $failure = Log::failure_category($error, $mailer);
            $problem = Guidance::compact($mailer ? $mailer->s_edv_mail_problem : ['message' => $error->get_error_message()]);
        };
        // Nothing of an earlier email of this request may count as the result of the test.
        if ($phpmailer instanceof Mailer) {
            $phpmailer->s_edv_mail_reset();
        }
        add_action('wp_mail_failed', $listener);
        $sent = Payload::send([
            'to' => $to,
            'subject' => __('Mail by Schönfelder EDV test email', 's-edv-mail'),
            /* translators: %s: address of the website. */
            'message' => sprintf(__('This test email was sent by %s with Mail by Schönfelder EDV. Sending works.', 's-edv-mail'), home_url('/')),
        ], true, true);
        remove_action('wp_mail_failed', $listener);

        $mailer = $phpmailer instanceof Mailer ? $phpmailer : null;
        if ($failure === '' && (!$mailer || !$mailer->s_edv_mail_test || !$mailer->s_edv_mail_configured)) {
            return [
                'sent' => false,
                'message' => __('Another plugin took over or stopped the test email, so the main connection was not tested. Turn off that plugin and send the test again.', 's-edv-mail'),
                'help' => ['trail' => []],
            ];
        }
        $used = Connections::all()[$mailer ? $mailer->s_edv_mail_connection : Connections::PRIMARY]['mailer'] ?? Settings::mailer();
        if ($sent) {
            return [
                'sent' => true,
                /* translators: %s: email address. */
                'message' => sprintf(__('Your test email to %s was accepted. Check the inbox, and the spam folder if it is missing.', 's-edv-mail'), $to),
                'help' => ['trail' => Guidance::trail($used, '')],
            ];
        }
        $help = Guidance::explain($failure, $problem);
        return [
            'sent' => false,
            'message' => match (true) {
                $failure === 'uncertain' => __('It is unclear whether the test email was sent. Look into the inbox and the spam folder before you send another test.', 's-edv-mail'),
                Settings::get()['backup'] !== '' => __('The test email could not be sent through the main connection. The test does not switch to the backup connection, so that it shows whether the main connection works.', 's-edv-mail'),
                default => __('The test email could not be sent.', 's-edv-mail'),
            },
            'help' => $help + [
                'trail' => $help['stage'] !== '' ? Guidance::trail(($problem['mailer'] ?? '') !== '' ? $problem['mailer'] : $used, $help['stage']) : [],
                'technical' => Guidance::technical($problem),
            ],
        ];
    }
}
