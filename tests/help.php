<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Help;

require __DIR__ . '/bootstrap.php';
require_once dirname((new \ReflectionClass(\SchoenfelderEDV\Mail\Settings::class))->getFileName(), 2) .
    '/admin/help.php';

/**
 * The address, the language and the text of the video link in the help panel of a topic.
 */
function video(string $topic): array
{
    ob_start();
    Help::button($topic);
    $html = (string) ob_get_clean();
    preg_match(
        '~<a class="s-edv-mail-popover-video" href="([^"]*)" hreflang="([^"]*)" target="_blank" rel="noopener noreferrer">.*?<span>([^<]*)~s',
        $html,
        $link,
    );
    return array_slice($link, 1) + ['', '', ''];
}

$topics = [
    'method',
    'encryption',
    'signin',
    'sender',
    'test',
    'service',
    'microsoft',
    'google',
    'backup',
    'routes',
    'failure',
    'archive',
    'alerts',
    'telegram',
    'chat',
    'sms',
    'queue',
    'transfer',
    'tracking',
    'delivery',
];
$locale = 'en_US';
add_filter('locale', static function () use (&$locale): string {
    return $locale;
});

$addresses = [];
foreach (['de_DE' => 'de', 'en_US' => 'en'] as $locale => $language) {
    foreach ($topics as $topic) {
        [$address, $found, $text] = video($topic);
        $addresses[] = $address;
        check(
            "$topic, $locale: plain link to the video with its length",
            preg_match('~^https://youtu\.be/[\w-]{11}$~', $address) === 1 &&
                $found === $language &&
                preg_match('/\d:[0-5]\d/', $text) === 1,
            [$address, $found, $text],
        );
    }
}
check(
    'every topic has its own video in both languages',
    count(array_unique($addresses)) === 40,
    count(array_unique($addresses)),
);

// The language of the dashboard decides: every German variant gets the German video, all others the English one.
$languages = [
    'de_DE_formal' => 'de',
    'de_AT' => 'de',
    'de_CH_informal' => 'de',
    'en_GB' => 'en',
    'es_ES' => 'en',
    'nl_NL' => 'en',
    'pl_PL' => 'en',
];
foreach ($languages as $locale => $language) {
    [, $found, $text] = video('method');
    $foreign = str_starts_with($text, strtok(__('Watch video tutorial in English (%s min)', 's-edv-mail'), '('));
    check("$locale: video in the right language", $found === $language, $found);
    check("$locale: text names a foreign video language", $foreign === !preg_match('/^(de|en)_/', $locale), $text);
}

finish();
