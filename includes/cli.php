<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Checks the sending of this website from the command line.
 */
final class Cli
{
    /**
     * Sends a test email through the main connection and shows how far it got.
     *
     * The test never switches to the backup connection, so that it shows whether
     * the main connection works. The command ends with an error when the email
     * was not accepted, which makes it usable in scripts and monitoring.
     *
     * ## OPTIONS
     *
     * <address>
     * : The address that receives the test email.
     *
     * [--technical]
     * : After a failure, also print the raw answer of the mail server or mail service.
     *
     * ## EXAMPLES
     *
     *     $ wp s-edv-mail test admin@example.com
     *     $ wp s-edv-mail test admin@example.com --technical
     *
     * @when after_wp_load
     */
    public function test(array $args, array $assoc = []): void
    {
        $to = sanitize_text_field((string) ($args[0] ?? ''));
        $obstacle = TestMail::obstacle($to);
        if ($obstacle !== '') {
            \WP_CLI::error($obstacle);
        }
        $result = TestMail::send($to);
        $help = $result['help'];
        foreach (Guidance::stages($help) as $number => $stage) {
            \WP_CLI::line(sprintf('%d. %s: %s', $number + 1, $stage['label'], $stage['text']));
        }
        if ($result['sent']) {
            \WP_CLI::success($result['message']);
            return;
        }
        foreach (['title', 'text'] as $part) {
            if (($help[$part] ?? '') !== '') {
                \WP_CLI::line((string) $help[$part]);
            }
        }
        if (!empty($help['steps'])) {
            \WP_CLI::line(__('What you can do now:', 's-edv-mail'));
            foreach ((array) $help['steps'] as $step) {
                \WP_CLI::line('- ' . (string) $step);
            }
        }
        if (!empty($assoc['technical']) && ($help['technical'] ?? '') !== '') {
            \WP_CLI::line(__('Technical answer for the provider or hosting company', 's-edv-mail') . ': ' . self::printable((string) $help['technical']));
        }
        \WP_CLI::error($result['message']);
    }

    /**
     * The answer of a server without the characters a terminal would act on: control codes and marks that change the writing direction.
     */
    private static function printable(string $text): string
    {
        $clean = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        // Text that is not valid UTF-8 is reduced to plain ASCII.
        return is_string($clean) ? $clean : (string) preg_replace('/[^\x20-\x7E]/', '?', $text);
    }
}
