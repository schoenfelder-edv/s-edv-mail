<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Recognizes a copy of the website by its address, so a test copy does not write to real customers.
 *
 * Addresses are stored backwards. A tool that moves a website replaces the old address everywhere in the database,
 * and a plain address would be replaced with it. They are encoded first, because an umlaut read backwards is no valid text.
 */
final class SiteCopy
{
    public const OPTION = 's_edv_mail_site';

    private const MAX_ADDRESSES = 20;

    /**
     * Adds the question to the dashboard. While no address is stored yet, the dashboard also saves the current one as live.
     */
    public static function register(): void
    {
        add_action('admin_init', [self::class, 'adopt_trusted']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    /**
     * Address of the website without the parts that also change without a move: scheme and www.
     * A staging environment counts as an address of its own.
     */
    private static function address(?string $home = null): string
    {
        $address = strtolower(untrailingslashit($home ?? (string) get_option('home')));
        $address = (string) preg_replace('~^(?:https?:)?//(?:www\.)?~', '', $address);
        return $address . (wp_get_environment_type() === 'staging' ? ' (staging)' : '');
    }

    /**
     * The addresses that were confirmed as the live website and those marked as a test copy.
     */
    private static function stored(): array
    {
        $stored = get_option(self::OPTION);
        $stored = is_array($stored) ? $stored : [];
        $read = static fn($address): string => is_string($address) ? rawurldecode(strrev($address)) : '';
        return ['live' => array_map($read, (array) ($stored['live'] ?? [])), 'copy' => array_map($read, (array) ($stored['copy'] ?? []))];
    }

    /**
     * Stores both lists. Only the latest addresses are kept.
     */
    private static function store(array $lists): void
    {
        update_option(self::OPTION, array_map(
            static fn(array $list): array => array_map(static fn(string $address): string => strrev(rawurlencode($address)), array_slice(array_values(array_unique($list)), -self::MAX_ADDRESSES)),
            $lists
        ), true);
    }

    /**
     * Accepts the current address as the live website when none is known yet.
     */
    public static function adopt(): void
    {
        if (get_option(self::OPTION) === false) {
            self::store(['live' => [self::address()], 'copy' => []]);
        }
    }

    /**
     * Accepts the current address if it is the one in the database, or if somebody who manages the plugin opens the website.
     * wp-config.php can make the address follow the name a visitor asks for, and then a visitor could choose it otherwise.
     */
    public static function adopt_trusted(): void
    {
        if (self::address((string) (wp_load_alloptions()['home'] ?? '')) === self::address() || current_user_can(Settings::capability())) {
            self::adopt();
        }
    }

    /**
     * State of the current address: live, copy, or unknown while nobody has answered the question. As long as no address
     * is stored at all, the website counts as live.
     */
    public static function state(): string
    {
        $lists = self::stored();
        $address = self::address();
        return match (true) {
            in_array($address, $lists['copy'], true) => 'copy',
            $lists === ['live' => [], 'copy' => []] || in_array($address, $lists['live'], true) => 'live',
            default => 'unknown',
        };
    }

    /**
     * True while emails, alerts and reports of this website are held back.
     */
    public static function held(): bool
    {
        return self::state() !== 'live';
    }

    /**
     * Stores whether the current address is a test copy. The waiting emails of a copy are dropped, because the live
     * website sends its own ones. Those of a moved website go out with the next run of the queue. Returns false if the
     * answer could not be stored.
     */
    public static function answer(bool $copy): bool
    {
        $address = self::address();
        $lists = array_map(static fn(array $list): array => array_values(array_diff($list, [$address])), self::stored());
        $lists[$copy ? 'copy' : 'live'][] = $address;
        self::store($lists);
        if (self::state() !== ($copy ? 'copy' : 'live')) {
            return false;
        }
        if ($copy) {
            Queue::drop();
        }
        return true;
    }

    /**
     * The state in plain words, or an empty string for the live website.
     */
    public static function text(): string
    {
        $lists = self::stored();
        return match (self::state()) {
            'live' => '',
            'copy' => __('This website is marked as a test copy. Mail by Schönfelder EDV stops all emails that are sent through wp_mail(), except test emails and password resets for administrators. Plugins that send on a way of their own are not covered.', 's-edv-mail'),
            default => sprintf(
                /* translators: 1: former address of the website, 2: current address. */
                __('The address of this website has changed from %1$s to %2$s. Is this a test copy, or has the website moved? Until you answer, Mail by Schönfelder EDV holds back all emails, except password emails and test emails. An email that waits longer than three days, or one period longer if a send limit is set, is not sent. If the former website still runs, it may have sent waiting emails already.', 's-edv-mail'),
                (string) (end($lists['live']) ?: end($lists['copy'])),
                self::address()
            ),
        };
    }

    /**
     * Prints the question on every screen of the dashboard until it is answered. A known test copy is only named on the
     * screens of the plugin, also while sending is off, because its emails are stopped then as well.
     */
    public static function notice(): void
    {
        $state = self::state();
        if ($state === 'live' || ($state === 'unknown' && !Settings::enabled()) || !current_user_can(Settings::capability()) || ($state === 'copy' && Admin::current() === '')) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <p><strong>Mail by Schönfelder EDV:</strong> <?php echo esc_html(self::text()); ?></p>
            <?php self::buttons($state); ?>
        </div>
        <?php
    }

    /**
     * Prints the buttons that change the state. The one for a test copy names the number of waiting emails it deletes, and
     * the form sends this number along as the confirmation.
     */
    public static function buttons(string $state): void
    {
        $waiting = $state === 'copy' ? 0 : Queue::waiting();
        $answers = [
            'copy' => $waiting === 0 ? __('This is a test copy', 's-edv-mail') : sprintf(
                /* translators: %s: number of emails. */
                _n('This is a test copy, delete %s waiting email', 'This is a test copy, delete %s waiting emails', $waiting, 's-edv-mail'),
                number_format_i18n($waiting)
            ),
            'live' => $state === 'copy' ? __('This is the live website', 's-edv-mail') : __('The website has moved', 's-edv-mail'),
        ];
        unset($answers[$state]);
        Fields::form_open('s_edv_mail_site', 's_edv_mail_site', ['confirmed' => (string) $waiting]);
        echo '<p>';
        foreach ($answers as $answer => $label) {
            echo '<button type="submit" class="button" name="answer" value="' . esc_attr($answer) . '">' . esc_html($label) . '</button> ';
        }
        echo '</p></form>';
    }
}
