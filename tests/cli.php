<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace {
    /**
     * Stands in for WP-CLI and notes what a command prints. Like the real one it ends the command at an error.
     */
    final class WP_CLI
    {
        public static string $success = '';
        public static array $lines = [];

        /**
         * Notes a line of the output.
         */
        public static function line(string $text): void
        {
            self::$lines[] = $text;
        }

        /**
         * Notes the message of a command that worked.
         */
        public static function success(string $text): void
        {
            self::$success = $text;
        }

        /**
         * Ends the command.
         */
        public static function error(string $text): void
        {
            throw new \RuntimeException($text);
        }
    }
}

namespace SchoenfelderEDV\Mail\Tests {
    use SchoenfelderEDV\Mail\Cli;
    use SchoenfelderEDV\Mail\Connections;
    use SchoenfelderEDV\Mail\Settings;

    require __DIR__ . '/bootstrap.php';
    require_once dirname((new \ReflectionClass(Settings::class))->getFileName()) . '/cli.php';

    /**
     * Runs the test command with these options and returns its error message, or an empty string.
     */
    function test(array $options): string
    {
        \WP_CLI::$lines = [];
        try {
            (new Cli())->test(['reader@example.test'], $options);
        } catch (\RuntimeException $error) {
            return $error->getMessage();
        }
        return '';
    }

    /**
     * Runs the test command for this connection and returns its error message, or an empty string.
     */
    function command(string $connection): string
    {
        return test(['connection' => $connection]);
    }

    /**
     * Saves a setup for a mail server on this computer that refuses the sign-in with this answer.
     */
    function refusing_server(string $answer): void
    {
        static $running = [];
        $answers = [
            '220 mail.example.test',
            "250-mail.example.test\r\n250 AUTH LOGIN PLAIN",
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            $answer,
        ];
        $running[] = proc_open([PHP_BINARY, __DIR__ . '/mail-server.php', ...$answers], [1 => ['pipe', 'w']], $pipes);
        $port = (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1);
        Settings::save_setup(['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none'] + server_setup());
    }

    reset_plugin();
    Settings::save_setup(service_setup());
    Connections::save(['new' => ['label' => 'Second', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712']]);
    answer(200, ['messageId' => 'test-1']);
    check(
        'the command tests an additional connection',
        command('Second') === '' && \WP_CLI::$success !== '' && str_contains(Run::$requests[0]['url'] ?? '', 'brevo'),
        Run::$requests,
    );

    // Its key can no longer be read.
    $stored = Connections::stored();
    $stored['second']['api_key'] = 'unreadable';
    update_option(Connections::OPTION, $stored);
    answer(200, ['messageId' => 'test-2']);
    foreach (['Second', Connections::choices()['second'], 'Nobody'] as $name) {
        check(
            "{$name}: ends with a message and sends nothing",
            command($name) ===
                __('There is no usable connection with this name. Check the name and its sign-in details.', 's-edv-mail') && Run::$requests === [],
            Run::$requests,
        );
    }

    // Two connections with the same name
    $second = ['label' => 'Second', 'mailer' => 'brevo', 'api_key' => 'made-up-key-4712'];
    reset_plugin();
    Settings::save_setup(service_setup());
    Connections::save(['new' => $second]);
    Connections::save(['new' => ['mailer' => 'resend', 'api_key' => 'made-up-key-4713'] + $second]);
    foreach (['second-2', 'Second (second-2)'] as $name) {
        answer(200, ['id' => 'test-3']);
        check(
            "{$name}: the command tests the second one of two connections with the same name",
            command($name) === '' && last_entry()['details']['connection'] === 'second-2',
            last_entry()['details']['connection'] ?? '',
        );
    }
    $second['label'] = Connections::PRIMARY;
    Connections::save(['new' => $second]);
    answer(200, ['id' => 'test-main']);
    check(
        'a key goes before the same name of another connection',
        command(Connections::PRIMARY) === '' &&
            last_entry()['details']['connection'] === Connections::PRIMARY &&
            str_contains(Run::$requests[0]['url'] ?? '', 'resend'),
        Run::$requests,
    );
    answer(200, ['id' => 'test-4']);
    check(
        'a name that both have is refused instead of testing the first one',
        str_starts_with(command('Second'), 'There is no usable connection') && Run::$requests === [],
        Run::$requests,
    );

    // The raw answer of the server. It could clear the terminal, hide its text or turn it around.
    reset_plugin();
    $answer = "535 5.7.8 \e[2J\e]0;Owned\x07Wrong \u{202E}password\u{2069} \u{9B}31mfür user@example.test\x08";
    refusing_server($answer);
    $error = test(['technical' => true]);
    $output = implode("\n", \WP_CLI::$lines);
    check(
        'the raw answer of the server is printed on request',
        $error === 'The test email could not be sent.' &&
            str_contains($output, 'Technical answer for the mail provider or hosting provider') &&
            str_contains($output, '535 5.7.8 [2J]0;OwnedWrong password 31mfür user@example.test'),
        $output,
    );
    check(
        'the dialog with the server stands there line by line',
        str_contains($output, "\nSERVER -> CLIENT: 220 mail.example.test\nCLIENT -> SERVER: EHLO "),
        $output,
    );
    check('without the characters a terminal would act on', preg_match('/[^\P{C}\n]/u', $output) === 0, $output);
    refusing_server($answer);
    test([]);
    $output = implode("\n", \WP_CLI::$lines);
    check(
        'otherwise it is left out, the explanation stays',
        str_contains($output, 'What you can do now:') &&
            !str_contains($output, 'Technical answer') &&
            !str_contains($output, 'Owned'),
        $output,
    );
    $printable = \Closure::bind(static fn(string $text): string => Cli::printable($text), null, Cli::class);
    check(
        'text in another character set stays readable',
        $printable("Zugang f\xFCr user@example.test \e[31mgesperrt") === 'Zugang f?r user@example.test ?[31mgesperrt',
        $printable("f\xFCr \e[31m"),
    );

    finish();
}
