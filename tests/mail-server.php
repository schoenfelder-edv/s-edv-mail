<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 *
 * A mail server on this computer, started by tests/sending.php and tests/cli.php. It prints its address and then gives the answers from the
 * command line, the first one as greeting and each further one after a command or a text. An empty answer, or none left,
 * hangs up. After 354 without a further answer it hangs up while the text still arrives. The answers after -- are for the
 * next connection.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}
$dialogs = [[]];
foreach (array_slice($argv, 1) as $answer) {
    if ($answer === '--') {
        $dialogs[] = [];
        continue;
    }
    $dialogs[array_key_last($dialogs)][] = $answer;
}
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
foreach ($dialogs as $answers) {
    $client = stream_socket_accept($server, 30);
    if ($client === false) {
        break;
    }
    foreach ($answers as $number => $answer) {
        $text = str_starts_with($answer, '354');
        if ($answer === '' || fwrite($client, $answer . "\r\n") === false || ($text && !isset($answers[$number + 1]))) {
            break;
        }
        do {
            $line = fgets($client);
        } while ($text && $line !== false && $line !== ".\r\n");
    }
    // The next connection comes only after this one has ended.
    fclose($client);
}
