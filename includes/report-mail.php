<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The weekly report as an email. Mail programs only know old HTML, so it is built from tables with styles on every element.
 */
final class ReportMail
{
    /**
     * The report with these totals of Reports::totals() in the form Payload::send() takes. The text part for mail programs
     * without HTML comes from the same text.
     */
    public static function build(string $to, array $totals): array
    {
        return [
            'to' => $to,
            'subject' => __('Mail by Schönfelder EDV weekly report', 's-edv-mail'),
            'message' => self::html($totals),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'plain_part' => true,
        ];
    }

    /**
     * The whole email.
     */
    private static function html(array $totals): string
    {
        $site = preg_replace('#^https?://#i', '', untrailingslashit(home_url()));
        $failed = $totals['failed'] > 0;
        // The class of the plugin's pages is not loaded in the background task.
        $button = $failed
            ? [admin_url('admin.php?page=s-edv-mail-log&status=failed'), __('Show failed emails', 's-edv-mail')]
            : [admin_url('admin.php?page=s-edv-mail-reports'), __('Open the report in WordPress', 's-edv-mail')];
        $until = sprintf(
            /* translators: %s: date and time. */
            __('The last seven days until %s', 's-edv-mail'),
            wp_date(Settings::date_format() . ', ' . Settings::time_format()),
        );
        $footer = sprintf(
            /* translators: %s: address of the website. */
            __('This report belongs to %s. It can be changed or turned off in the plugin in the “Alerts” tab.', 's-edv-mail'),
            $site,
        );
        return '<!doctype html>
<html lang="' .
            esc_attr(get_bloginfo('language')) .
            '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light"><title>' .
            esc_html__('Weekly report', 's-edv-mail') .
            '</title></head>
<body style="margin:0;background:#f2f5f8;color:#0b1f3a;font-family:Arial,Helvetica,sans-serif;word-break:break-word">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f2f5f8"><tr><td align="center" style="padding:24px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="max-width:600px;border:1px solid #dde3ea;border-radius:20px;border-collapse:separate;overflow:hidden">
<tr><td bgcolor="#0b1f3a" style="padding:24px 26px 28px;border-radius:19px 19px 0 0">
<table role="presentation" cellpadding="0" cellspacing="0"><tr>
<td width="54"><img src="' .
            // Not every mail service passes on embedded images.
            esc_url(plugins_url('assets/logo-email.png', PLUGIN_FILE)) .
            '" width="44" height="44" alt="" style="display:block;border:0"></td>
<td style="font-size:16px;font-weight:bold;color:#ffffff">Mail <span style="font-weight:normal;color:#c3cede">by Schönfelder EDV</span></td>
</tr></table>
<p style="margin:20px 0 6px;font-size:14px;font-weight:bold;color:#5fe0d0">' .
            esc_html($site) .
            '</p>
<h1 style="margin:0;hyphens:auto;font-size:30px;line-height:1.2;color:#ffffff">' .
            esc_html__('Weekly report', 's-edv-mail') .
            '</h1>
<p style="margin:8px 0 0;font-size:15px;line-height:1.5;color:#c3cede">' .
            esc_html($until) .
            '</p>
</td></tr>
<tr><td style="padding:26px 26px 30px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed"><tr>
' .
            self::tile(__('Accepted', 's-edv-mail'), $totals['accepted'], '#dff7f3', '#0b7468') .
            '
<td width="4%"></td>
' .
            self::tile(
                __('Failed', 's-edv-mail'),
                $totals['failed'],
                $failed ? '#fdeaea' : '#f2f5f8',
                $failed ? '#a3202a' : '#0b1f3a',
            ) .
            '
</tr></table>
<p style="margin:18px 0 24px;font-size:15px;line-height:1.55;color:#42546b">' .
            esc_html(implode(' ', self::text($totals))) .
            '</p>
' .
            self::table(self::rows($totals)) .
            '<a href="' .
            esc_url($button[0]) .
            '" style="display:inline-block;padding:14px 21px;border-radius:9px;background:#0b1f3a;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none">' .
            esc_html($button[1]) .
            // The text part of the email drops the target of the button.
            '</a>
<p style="margin:14px 0 0;font-size:12px;line-height:1.5;color:#5d6b80">' .
            esc_html($button[0]) .
            '</p>
</td></tr></table>
<p style="margin:18px 8px 0;font-size:13px;line-height:1.6;color:#5d6b80">' .
            esc_html($footer) .
            '</p>
</td></tr></table>
</body></html>';
    }

    /**
     * A large number with its label. From five digits on it gets smaller, so two of them fit next to each other on a phone.
     */
    private static function tile(string $label, int $number, string $background, string $color): string
    {
        return '<td width="48%" align="center" valign="top" bgcolor="' .
            $background .
            '" style="padding:18px 4px;border-radius:12px;hyphens:auto;color:' .
            $color .
            '">
<strong style="font-size:' .
            min(36, intdiv(165, strlen((string) $number))) .
            'px;line-height:1.2;white-space:nowrap">' .
            esc_html(number_format_i18n($number)) .
            '</strong><br>
<span style="font-size:14px;font-weight:bold">' .
            esc_html($label) .
            '</span></td>';
    }

    /**
     * Sentences on what the two large numbers mean. An accepted email may still not have reached the inbox.
     */
    private static function text(array $totals): array
    {
        $text = [];
        if ($totals['accepted'] > 0) {
            $text[] = __('The mail service has taken the accepted emails. That does not say yet whether they arrived in the inbox.', 's-edv-mail');
        }
        if ($totals['failed'] > 0) {
            $text[] = __('The email log names the reason for every failed email and offers the next step.', 's-edv-mail');
        }
        return $text ?: [__('No email was accepted in this time, and none failed.', 's-edv-mail')];
    }

    /**
     * The other numbers as label => number. Those of the delivery feedback and of measuring only appear where they are used.
     */
    private static function rows(array $totals): array
    {
        $rows = [];
        if (Delivery::enabled() || $totals['delivered'] + $totals['bounced'] + $totals['deferred'] > 0) {
            $rows[__('Delivery confirmed', 's-edv-mail')] = $totals['delivered'];
            $rows[__('Undeliverable', 's-edv-mail')] = $totals['bounced'];
        }
        $rows += Reports::others($totals);
        if ($totals['measured'] > 0) {
            $rows[__('Measured', 's-edv-mail')] = $totals['measured'];
            $rows[__('Opened', 's-edv-mail')] = $totals['opened'];
            $rows[__('Clicked', 's-edv-mail')] = $totals['clicked'];
        }
        return $rows;
    }

    /**
     * Rows of rows() as a table, or an empty string if there are none.
     */
    private static function table(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '';
        foreach ($rows as $label => $number) {
            $html .=
                '<tr><th scope="row" align="left" style="padding:12px 0;border-bottom:1px solid #dde3ea;font-weight:normal">' .
                esc_html($label) .
                '</th> <td align="right" style="padding:12px 0;border-bottom:1px solid #dde3ea;font-weight:bold">' .
                esc_html(number_format_i18n($number)) .
                "</td></tr>\n";
        }
        return '<table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 26px;font-size:15px;color:#27364d">
' .
            $html .
            "</table>\n";
    }
}
