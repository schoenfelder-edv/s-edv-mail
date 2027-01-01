<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The weekly report as an email.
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
            'subject' => __('S-EDV Mail weekly report', 's-edv-mail'),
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
        $reason = sprintf(
            /* translators: %s: address of the website. */
            __('This report belongs to %s. It can be changed or turned off in the plugin in the “Alerts” tab.', 's-edv-mail'),
            MailTemplate::site(),
        );
        $content =
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed"><tr>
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
            MailTemplate::table(array_map('number_format_i18n', self::rows($totals)));
        $tone = match (true) {
            $failed || $totals['bounced'] > 0 || Reports::others($totals) !== [] => 'warning',
            $totals['accepted'] > 0 => 'good',
            default => 'info',
        };
        return MailTemplate::html($tone, __('Weekly report', 's-edv-mail'), $until, $content, $button, $reason);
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
}
