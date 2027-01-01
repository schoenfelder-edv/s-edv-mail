<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The common look of the emails this plugin writes itself: test email, alert and weekly report. Mail programs only know old
 * HTML, so it is built from tables with styles on every element.
 */
final class MailTemplate
{
    /**
     * Name in the header, in the subject and as the sender of alerts.
     */
    public const NAME = 'S-EDV Mail';

    /**
     * Background and text color of the label in the header, by tone.
     */
    private const COLORS = [
        'good' => ['#dff7f3', '#0b7468'],
        'warning' => ['#fff3d6', '#7a4f00'],
        'bad' => ['#fdeaea', '#a3202a'],
        'info' => ['#e9eef5', '#33435c'],
    ];

    /**
     * The whole email.
     *
     * @param string $tone    good, warning, bad or info.
     * @param string $title   What has happened, in one short sentence.
     * @param string $intro   One line below the title.
     * @param string $content Finished HTML between the header and the button.
     * @param array  $button  Address and label, empty for none.
     * @param string $reason  Why somebody gets the email and where to change that.
     */
    public static function html(
        string $tone,
        string $title,
        string $intro,
        string $content,
        array $button,
        string $reason,
    ): string {
        [$background, $color] = self::COLORS[$tone];
        return '<!doctype html>
<html lang="' .
            esc_attr(str_replace('_', '-', determine_locale())) .
            '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light"><title>' .
            esc_html($title) .
            '</title></head>
<body style="margin:0;background:#f2f5f8;color:#0b1f3a;font-family:Arial,Helvetica,sans-serif;word-break:break-word">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f2f5f8"><tr><td align="center" style="padding:24px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="max-width:600px;border:1px solid #dde3ea;border-radius:20px;border-collapse:separate;overflow:hidden">
<tr><td bgcolor="#0b1f3a" style="padding:24px 26px 28px;border-radius:19px 19px 0 0">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
<td width="54"><img src="' .
            // Not every mail service passes on embedded images.
            esc_url(plugins_url('assets/logo-email.png', PLUGIN_FILE)) .
            '" width="44" height="44" alt="" style="display:block;border:0"></td>
<td style="font-size:16px;font-weight:bold;color:#ffffff">' .
            self::NAME .
            '</td>
<td align="right"><span style="display:inline-block;padding:4px 12px;border-radius:14px;text-align:center;background:' .
            $background .
            ';font-size:12px;font-weight:bold;color:' .
            $color .
            '">' .
            esc_html(self::label($tone)) .
            '</span></td>
</tr></table>
<p style="margin:20px 0 6px;font-size:14px;font-weight:bold;color:#5fe0d0">' .
            esc_html(self::site()) .
            '</p>
<h1 style="margin:0;hyphens:auto;font-size:28px;line-height:1.2;color:#ffffff">' .
            esc_html($title) .
            '</h1>
<p style="margin:8px 0 0;font-size:15px;line-height:1.5;color:#c3cede">' .
            esc_html($intro) .
            '</p>
</td></tr>
<tr><td style="padding:26px 26px 30px">
' .
            $content .
            ($button === [] ? '' : self::button(...$button)) .
            '</td></tr></table>
<p style="margin:18px 8px 0;font-size:13px;line-height:1.6;color:#5d6b80">' .
            esc_html($reason) .
            '</p>
</td></tr></table>
</body></html>';
    }

    /**
     * Facts as label => text in a table, or an empty string if there are none.
     */
    public static function table(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '';
        foreach ($rows as $label => $text) {
            $html .=
                '<tr><th scope="row" align="left" valign="top" style="padding:12px 12px 12px 0;border-bottom:1px solid #dde3ea;font-weight:normal">' .
                esc_html($label) .
                '</th> <td align="right" valign="top" style="padding:12px 0;border-bottom:1px solid #dde3ea;font-weight:bold">' .
                esc_html($text) .
                "</td></tr>\n";
        }
        return '<table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 26px;hyphens:auto;font-size:15px;color:#27364d">
' .
            $html .
            "</table>\n";
    }

    /**
     * Button with its address below, because the text part of the email drops the target of a link.
     */
    private static function button(string $url, string $label): string
    {
        return '<a href="' .
            esc_url($url) .
            '" style="display:inline-block;padding:14px 21px;border-radius:9px;background:#0b1f3a;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none">' .
            esc_html($label) .
            '</a>
<p style="margin:14px 0 0;font-size:12px;line-height:1.5;color:#5d6b80">' .
            esc_html($url) .
            "</p>\n";
    }

    /**
     * Address of the website without the protocol.
     */
    public static function site(): string
    {
        return (string) preg_replace('#^https?://#i', '', untrailingslashit(home_url()));
    }

    /**
     * Word in the header that tells at a glance whether there is something to do.
     */
    private static function label(string $tone): string
    {
        return match ($tone) {
            'good' => __('All good', 's-edv-mail'),
            'warning' => __('With a note', 's-edv-mail'),
            'bad' => __('Action needed', 's-edv-mail'),
            default => __('For information', 's-edv-mail'),
        };
    }
}
