<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Short overviews: the box on the dashboard of WordPress and the line about the other plugins by Schönfelder EDV.
 */
final class Overview
{
    /**
     * Filter through which the plugins by Schönfelder EDV tell each other how they are doing. Each one adds an entry under its slug
     * with label, text and url. No plugin needs another one.
     */
    private const FILTER = 's_edv_status';
    private const SLUG = 's-edv-mail';
    private const DAYS = 7;

    /**
     * Adds the dashboard box and the own entry for the other plugins by Schönfelder EDV. An entry that is already there, as
     * line() sends it along, is not worked out.
     */
    public static function register(): void
    {
        add_action('wp_dashboard_setup', static function (): void {
            if (current_user_can(Settings::capability())) {
                wp_add_dashboard_widget('s_edv_mail_overview', 'Mail by Schönfelder EDV', [self::class, 'widget']);
            }
        });
        add_filter(self::FILTER, static function ($entries): array {
            $entries = is_array($entries) ? $entries : [];
            $entries[self::SLUG] ??= [
                'label' => __('Email', 's-edv-mail'),
                'text' => self::text(),
                'url' => admin_url('admin.php?page=s-edv-mail'),
            ];
            return $entries;
        });
    }

    /**
     * State of the sending in one sentence.
     */
    private static function text(): string
    {
        if (!Settings::enabled()) {
            return __('Sending is off', 's-edv-mail');
        }
        $delivery = Health::delivery();
        if ($delivery['state'] !== 'good') {
            return $delivery['text'];
        }
        $totals = Reports::totals(self::DAYS);
        if ($totals === null) {
            return Reports::unreadable();
        }
        $text = sprintf(
            /* translators: 1: number of accepted emails, 2: number of failed emails. */
            __('last 7 days: %1$s accepted, %2$s failed', 's-edv-mail'),
            number_format_i18n($totals['accepted']),
            number_format_i18n($totals['failed']),
        );
        foreach (Reports::others($totals) as $label => $number) {
            $text .= ' · ' . $label . ': ' . number_format_i18n($number);
        }
        return $text;
    }

    /**
     * Prints what the box on the dashboard says while sending is off. A test copy sends nothing even then, any other website
     * gets a button to the setup.
     */
    private static function off(): void
    {
        if (SiteCopy::state() === 'copy') {
            echo '<p><strong>' . esc_html(SiteCopy::text()) . '</strong></p>';
            return;
        }
        ?>
        <p><?php esc_html_e('Sending through this plugin is off. WordPress sends the emails itself.', 's-edv-mail'); ?></p>
        <p><a class="button button-primary" href="<?php echo esc_url(Admin::url(Admin::SETUP)); ?>"><?php echo esc_html(Settings::ready() ? __('Turn on sending', 's-edv-mail') : __('Set up now', 's-edv-mail')); ?></a></p>
        <?php
    }

    /**
     * Prints the box on the dashboard. A problem stands above the numbers.
     */
    public static function widget(): void
    {
        if (!Settings::enabled()) {
            self::off();
            return;
        }
        $delivery = Health::delivery();
        $problem = SiteCopy::held() ? SiteCopy::text() : ($delivery['state'] === 'good' ? '' : $delivery['text']);
        if ($problem !== '') {
            echo '<p><strong>' . esc_html($problem) . '</strong></p>';
        }
        $totals = Reports::totals(self::DAYS);
        if ($totals === null) {
            echo '<p>' . esc_html(Reports::unreadable()) . '</p>';
            return;
        }
        ?>
        <p><?php esc_html_e('Emails of the last 7 days', 's-edv-mail'); ?></p>
        <ul>
            <li><?php /* translators: %s: number of emails. */ echo esc_html(sprintf(__('Accepted: %s', 's-edv-mail'), number_format_i18n($totals['accepted']))); ?></li>
            <li><?php /* translators: %s: number of emails. */ echo esc_html(sprintf(__('Failed: %s', 's-edv-mail'), number_format_i18n($totals['failed']))); ?></li>
            <?php foreach (Reports::others($totals) as $label => $number) : ?>
                <li><?php echo esc_html($label . ': ' . number_format_i18n($number)); ?></li>
            <?php endforeach; ?>
        </ul>
        <p>
            <a href="<?php echo esc_url(Admin::url(Admin::LOG)); ?>"><?php esc_html_e('Open the email log', 's-edv-mail'); ?></a>
            <?php if ($totals['failed'] > 0) : ?>
                · <a href="<?php echo esc_url(Admin::url(Admin::LOG, ['status' => 'failed'])); ?>"><?php esc_html_e('Show failed emails', 's-edv-mail'); ?></a>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Prints one line with the state of the other plugins by Schönfelder EDV, or nothing if there is none.
     */
    public static function line(): void
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared by the plugins by Schönfelder EDV.
        $entries = apply_filters(self::FILTER, [self::SLUG => []]);
        $parts = [];
        foreach (is_array($entries) ? $entries : [] as $slug => $entry) {
            if (
                $slug === self::SLUG ||
                !is_array($entry) ||
                !is_string($entry['label'] ?? null) ||
                !is_string($entry['text'] ?? null)
            ) {
                continue;
            }
            $text = esc_html(Settings::utf8(sanitize_text_field($entry['label'] . ': ' . $entry['text']), 200));
            $parts[] =
                is_string($entry['url'] ?? null) && $entry['url'] !== ''
                    ? '<a href="' . esc_url($entry['url']) . '">' . $text . '</a>'
                    : $text;
        }
        if ($parts !== []) {
            echo '<p class="s-edv-mail-others">' . wp_kses(implode(' · ', $parts), ['a' => ['href' => []]]) . '</p>';
        }
    }
}
