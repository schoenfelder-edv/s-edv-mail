<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Settings;

use const SchoenfelderEDV\Mail\PLUGIN_FILE;

/**
 * The language this test has chosen for the website.
 */
function language(): string
{
    return $GLOBALS['locale'];
}

// The language of the website is known before the plugin is loaded.
$locale = 'de_DE';
$wp_filter['locale'][10][] = ['function' => __NAMESPACE__ . '\\language', 'accepted_args' => 1];
require __DIR__ . '/bootstrap.php';
$started = __('Settings saved.', 's-edv-mail');

/**
 * A text of the plugin after its translation was loaded again for the current language.
 */
function translated(): string
{
    unload_textdomain('s-edv-mail', true);
    load_plugin_textdomain('s-edv-mail', false, dirname(plugin_basename(PLUGIN_FILE)) . '/languages');
    return __('Settings saved.', 's-edv-mail');
}

$german = translated();
$formats = static fn(): array => [Settings::date_format(), Settings::time_format()];
update_option('date_format', 'F j, Y');
update_option('time_format', 'g:i a');
$shown = [$formats()];
$locale = 'en_US';
$english = translated();
$shown[] = $formats();
check('the plugin speaks German', $german !== $english, $german);
check('on a German website it does so from the start', $started === $german && $started !== $english, $started);
foreach (['de_DE_formal', 'de_AT', 'de_CH_informal'] as $locale) {
    $file = (string) apply_filters('load_textdomain_mofile', "/missing/s-edv-mail-$locale.mo", 's-edv-mail');
    check(
        "$locale: a missing translation leads to the included German one",
        str_ends_with($file, '/s-edv-mail-de_DE.mo') && is_readable($file),
        $file,
    );
    check("$locale: WordPress loads it", translated() === $german, translated());
}
$locale = 'de_DE';
translated();
update_option('date_format', 'Y-m-d');
update_option('time_format', 'g:i A');
$shown[] = $formats();
check(
    'the English format from the installation follows the language, a chosen one stays',
    $shown === [['j. F Y', 'H:i'], ['F j, Y', 'g:i a'], ['Y-m-d', 'g:i A']],
    $shown,
);
$locale = 'pl_PL';
check('a language without a translation stays English', translated() === $english, translated());

finish();
