<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Screens for the email log, a single log entry and the reports.
 */
final class LogPage
{
    private const UPCOMING = 10;
    // The head of an entry names up to five recipients, of more only the first three.
    private const RECIPIENTS = 5;
    private const RECIPIENTS_NAMED = 3;
    private const STATUSES = ['sent', 'failed', 'open', 'held'];
    private const PERIODS = ['1', '7', '30'];
    private const PREVIEW_POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'none'; base-uri 'none'";

    /**
     * What the list shows: status, number of days, search text (s) and page (paged). $read returns the text of a field, from
     * the address of the page or from a form. Values the list does not offer are left out, so links and hidden fields can
     * take the result over as it is.
     */
    public static function view(callable $read): array
    {
        $page = absint($read('paged'));
        return array_filter(
            [
                'status' => in_array($read('status'), self::STATUSES, true) ? $read('status') : '',
                'days' => in_array($read('days'), self::PERIODS, true) ? $read('days') : '',
                's' => mb_substr($read('s'), 0, 100),
                'paged' => $page > 1 ? (string) $page : '',
            ],
            static fn(string $value): bool => $value !== '',
        );
    }

    /**
     * The filter for Log::rows(), Log::total() and Log::export_rows() that belongs to a result of view().
     */
    public static function filter(array $view): array
    {
        return ['status' => $view['status'] ?? '', 'search' => $view['s'] ?? '', 'days' => (int) ($view['days'] ?? 0)];
    }

    /**
     * Screen “Email log”: the list with everything that belongs to it, or a single entry if the address names one.
     */
    public static function log(): void
    {
        $id = absint(Admin::query('entry'));
        if ($id > 0) {
            self::entry($id);
            return;
        }
        $view = self::view([Admin::class, 'query']);
        global $wpdb;
        $stored = Log::total() > 0;
        if ($wpdb->last_error !== '') {
            echo '<section class="s-edv-mail-card"><p>' . esc_html(Log::unreadable()) . '</p></section>';
            return;
        }
        self::waiting();
        echo '<section class="s-edv-mail-card">';
        if ($stored) {
            self::filters($view);
            self::results($view);
        } else {
            self::nothing_yet();
        }
        echo '</section>';
        self::blocked($view);
        if ($stored) {
            self::clearing();
        }
    }

    /**
     * Prints what stands in place of the list as long as the log is empty.
     */
    private static function nothing_yet(): void
    {
        $active = Transport::active();
        // A test copy also logs the emails it stops while sending is off.
        $text =
            $active || SiteCopy::state() === 'copy'
                ? __('No emails yet. As soon as WordPress sends one, it appears here.', 's-edv-mail')
                : __('This plugin does not send or log any emails at the moment. Set up a sending method and turn on sending.', 's-edv-mail');
        [$url, $label] = $active
            ? [GuidePage::step_url(Admin::OVERVIEW, 'test'), __('Send test email', 's-edv-mail')]
            : Admin::place('setup');
        echo '<p>' .
            esc_html($text) .
            '</p><p><a class="button button-primary" href="' .
            esc_url($url) .
            '">' .
            esc_html($label) .
            '</a></p>';
    }

    /**
     * Prints the line above the list: the status to choose from, the way to the blocked addresses, period and search.
     */
    private static function filters(array $view): void
    {
        $status = $view['status'] ?? '';
        $links = [
            '' => __('All', 's-edv-mail'),
            'sent' => __('Accepted', 's-edv-mail'),
            'failed' => __('Failed', 's-edv-mail'),
            'open' => __('Still open', 's-edv-mail'),
        ];
        if ($status === 'held' || Log::total(['status' => 'held']) > 0) {
            $links['held'] = __('Held back or unclear', 's-edv-mail');
        }
        $last = array_key_last($links);
        $rest = array_diff_key($view, ['status' => true, 'paged' => true]);
        $blocked = Blocked::total();
        /* translators: %d: number of days. */
        $days = __('%d days', 's-edv-mail');
        $periods = [
            '' => __('All time', 's-edv-mail'),
            '1' => __('Today', 's-edv-mail'),
            '7' => sprintf($days, 7),
            '30' => sprintf($days, 30),
        ];
        ?>
        <div class="s-edv-mail-toolbar">
            <ul class="subsubsub">
                <?php foreach ($links as $value => $label) : ?>
                    <li><a class="<?php echo $status === $value ? 'current' : ''; ?>"<?php echo $status === $value ? ' aria-current="page"' : ''; ?> href="<?php echo esc_url(Admin::url(Admin::LOG, ($value !== '' ? ['status' => $value] : []) + $rest)); ?>"><?php echo esc_html($label); ?></a><?php echo $value === $last && $blocked === 0 ? '' : ' |'; ?></li>
                <?php endforeach; ?>
                <?php if ($blocked > 0) : ?>
                    <?php /* translators: %s: number of addresses. */ ?>
                    <li><a href="#s-edv-mail-blocked"><?php echo esc_html(sprintf(__('Blocked addresses (%s)', 's-edv-mail'), number_format_i18n($blocked))); ?></a></li>
                <?php endif; ?>
            </ul>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="s-edv-mail-search">
                <input type="hidden" name="page" value="<?php echo esc_attr(Admin::LOG); ?>">
                <?php if ($status !== '') : ?>
                    <input type="hidden" name="status" value="<?php echo esc_attr($status); ?>">
                <?php endif; ?>
                <?php Fields::options('days', $periods, $view['days'] ?? '', 's-edv-mail-days', __('Period', 's-edv-mail')); ?>
                <label class="screen-reader-text" for="s-edv-mail-search"><?php esc_html_e('Subject, address or order number', 's-edv-mail'); ?></label>
                <input type="search" id="s-edv-mail-search" name="s" value="<?php echo esc_textarea($view['s'] ?? ''); ?>" placeholder="<?php esc_attr_e('Subject, address or order number', 's-edv-mail'); ?>">
                <?php submit_button(__('Show', 's-edv-mail'), 'secondary', '', false); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Prints the page of the list that fits the view, with the actions for several entries and the CSV file.
     */
    private static function results(array $view): void
    {
        global $wpdb;
        $filter = self::filter($view);
        $total = Log::total($filter);
        $pages = max(1, (int) ceil($total / Log::PER_PAGE));
        $page = min(absint($view['paged'] ?? 1), $pages);
        $rows = $total === 0 ? [] : Log::rows($page, $filter);
        if ($wpdb->last_error !== '') {
            echo '<p>' . esc_html(Log::unreadable()) . '</p>';
            return;
        }
        if ($total === 0) {
            echo '<p>' .
                esc_html__('No emails found.', 's-edv-mail') .
                ' <a href="' .
                esc_url(Admin::url(Admin::LOG)) .
                '">' .
                esc_html__('Show all emails', 's-edv-mail') .
                '</a></p>';
            return;
        }
        $at = static fn(int $number): array => ($number > 1 ? ['paged' => $number] : []) +
            array_diff_key($view, ['paged' => true]);
        Fields::form_open('s_edv_mail_bulk', 's_edv_mail_bulk', $at($page));
        self::table($rows, $at($page));
        ?>
            <div class="s-edv-mail-toolbar">
                <div>
                    <?php Fields::options('operation', ['' => __('Bulk action', 's-edv-mail'), 'resend' => __('Send again', 's-edv-mail'), 'delete' => __('Delete', 's-edv-mail')], '', 's-edv-mail-bulk', __('Bulk action', 's-edv-mail')); ?>
                    <?php submit_button(__('Apply', 's-edv-mail'), 'secondary', 'submit', false, ['id' => 's-edv-mail-bulk-apply']); ?>
                </div>
                <div class="s-edv-mail-pages">
                    <span><?php /* translators: %d: number of emails. */ echo esc_html(sprintf(_n('%d email', '%d emails', $total, 's-edv-mail'), $total)); ?></span>
                    <?php self::pages($page, $pages, static fn(int $number): string => Admin::url(Admin::LOG, $at($number))); ?>
                </div>
            </div>
        </form>
        <?php Fields::form_open('s_edv_mail_csv', 's_edv_mail_csv', $view); ?>
            <div class="s-edv-mail-toolbar s-edv-mail-list-end">
                <p class="description">
                    <?php
                    echo esc_html(
                        sprintf(
                        /* translators: %d: number of days. */
                            __('Entries are deleted automatically after %d days. “Accepted” means the mail server or mail service accepted the email.', 's-edv-mail'),
                            Settings::retention(),
                        ),
                    );
                    ?>
                    <a href="<?php echo esc_url(Admin::url(Admin::OPTIONS)); ?>"><?php esc_html_e('Change the storage time', 's-edv-mail'); ?></a>
                </p>
                <?php submit_button(__('Export list as CSV', 's-edv-mail'), 'secondary', 'submit', false); ?>
            </div>
        </form>
        <?php
    }

    /**
     * Prints the entries of one page as a table. $view goes into the links, so the way back from an entry leads here again.
     */
    private static function table(array $rows, array $view): void
    {
        ?>
        <table class="widefat striped s-edv-mail-log">
            <thead><tr>
                <td class="check-column"><label class="s-edv-mail-all"><input type="checkbox"><span><?php esc_html_e('Select all', 's-edv-mail'); ?></span></label></td>
                <th scope="col"><?php esc_html_e('Time', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Recipients', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Subject', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Status', 's-edv-mail'); ?></th>
                <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Action', 's-edv-mail'); ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <th scope="row" class="check-column"><input type="checkbox" name="entries[]" value="<?php echo esc_attr($row['id']); ?>" aria-label="<?php /* translators: %d: log number. */ echo esc_attr(sprintf(__('Select entry %d', 's-edv-mail'), $row['id'])); ?>"></th>
                    <td>
                        <?php echo esc_html(Admin::time(Log::sent_time($row))); ?>
                        <?php if (Log::created_earlier($row) !== '') : ?>
                            <?php /* translators: %s: date and time the email was created. */ ?>
                            <br><span class="s-edv-mail-muted"><?php echo esc_html(sprintf(__('Created: %s', 's-edv-mail'), Admin::time($row['created_at']))); ?></span>
                        <?php endif; ?>
                    </td>
                    <td><span class="s-edv-mail-clamp"><?php echo esc_html($row['recipients']); ?></span></td>
                    <td><a class="s-edv-mail-clamp" href="<?php echo esc_url(self::address($row, $view)); ?>"><strong><?php echo esc_html(self::subject($row)); ?></strong></a></td>
                    <td><?php self::status($row['failure'], $row['resent'], (bool) $row['fallback']); ?></td>
                    <td><?php self::open($row, $view); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Prints the way to the previous and the next page of a list. $address returns the address of a page.
     */
    private static function pages(int $page, int $pages, callable $address): void
    {
        if ($pages === 1) {
            return;
        }
        ?>
        <?php if ($page > 1) : ?>
            <a class="button" href="<?php echo esc_url($address($page - 1)); ?>"><?php esc_html_e('Previous', 's-edv-mail'); ?></a>
        <?php endif; ?>
        <span><?php /* translators: 1: current page, 2: number of pages. */ echo esc_html(sprintf(__('Page %1$d of %2$d', 's-edv-mail'), $page, $pages)); ?></span>
        <?php if ($page < $pages) : ?>
            <a class="button" href="<?php echo esc_url($address($page + 1)); ?>"><?php esc_html_e('Next', 's-edv-mail'); ?></a>
        <?php endif; ?>
        <?php
    }

    /**
     * The subject of an entry, or a text in its place if it has none.
     */
    public static function subject(array $row): string
    {
        return $row['subject'] !== '' ? $row['subject'] : __('(no subject)', 's-edv-mail');
    }

    /**
     * Address of an entry. $view is what the list shows, so the way back leads there.
     */
    private static function address(array $row, array $view): string
    {
        return Admin::url(Admin::LOG, ['entry' => (int) $row['id']] + $view);
    }

    /**
     * Prints the button that opens an entry of the log. For screen readers it also names the subject. $view is a result of
     * view() if the button stands in the list.
     */
    public static function open(array $row, array $view = []): void
    {
        echo '<a class="button s-edv-mail-open" href="' .
            esc_url(self::address($row, $view)) .
            '">' .
            esc_html__('Details', 's-edv-mail') .
            '<span class="screen-reader-text">: ' .
            esc_html(self::subject($row)) .
            '</span></a>';
    }

    /**
     * Class for the colour of a result. An email that was held back or whose result is unclear is no failure.
     */
    public static function tone(string $failure): string
    {
        return match (true) {
            $failure === '' => 'is-good',
            in_array($failure, [...Log::HELD, ...Log::UNCLEAR], true) => 'is-warn',
            default => 'is-bad',
        };
    }

    /**
     * Prints the result of an entry as a badge, below it whether the email was sent again, with the result as in
     * Log::note_resent(), and whether the backup connection had to step in.
     */
    private static function status(string $failure, string $resent, bool $fallback): void
    {
        echo '<span class="s-edv-mail-badge ' .
            esc_attr(self::tone($failure)) .
            '">' .
            esc_html(Log::status_label($failure)) .
            '</span>';
        if ($resent !== '') {
            echo '<br><span class="s-edv-mail-muted">' .
                esc_html(
                    match ($resent) {
                        'queued' => __('Queued again', 's-edv-mail'),
                        'replaced' => __('Tried again, see the newer entry', 's-edv-mail'),
                        'sending' => __('Sent again, result not known', 's-edv-mail'),
                        default => __('Sent again', 's-edv-mail'),
                    },
                ) .
                '</span>';
        }
        if ($fallback) {
            echo '<br><span class="s-edv-mail-muted">' . esc_html__('Backup connection', 's-edv-mail') . '</span>';
        }
    }

    /**
     * Prints the list of blocked addresses with a button to release each one. Nothing is shown while no address is blocked.
     */
    private static function blocked(array $view): void
    {
        $total = Blocked::total();
        if ($total === 0) {
            return;
        }
        $pages = (int) ceil($total / Log::PER_PAGE);
        $page = min(max(1, absint(Admin::query('blocked'))), $pages);
        $here = $view + ($page > 1 ? ['blocked_page' => $page] : []);
        Fields::card_open(
            __('Blocked addresses', 's-edv-mail'),
            __('A mail service has reported that these addresses do not exist. They get no more emails until you release them. Password emails still go out.', 's-edv-mail'),
            id: 's-edv-mail-blocked',
        );
        ?>
        <table class="widefat striped s-edv-mail-sites">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Address', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Blocked since', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Reason', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Action', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach (Blocked::rows($page) as $row) : ?>
                <tr>
                    <td><?php echo esc_html($row['address']); ?></td>
                    <td data-label="<?php esc_attr_e('Blocked since', 's-edv-mail'); ?>"><?php echo esc_html(Admin::time($row['created_at'])); ?></td>
                    <td data-label="<?php esc_attr_e('Reason', 's-edv-mail'); ?>"><?php echo esc_html($row['reason'] !== '' ? $row['reason'] : __('Undeliverable according to the mail service', 's-edv-mail')); ?></td>
                    <td>
                        <?php
                        Fields::form_open('s_edv_mail_release', 's_edv_mail_release', ['blocked' => $row['id']] + $here);
                        submit_button(__('Release', 's-edv-mail'), 'secondary s-edv-mail-open', 'submit', false);
                        echo '</form>';
                        ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="s-edv-mail-pages">
            <?php self::pages($page, $pages, static fn(int $number): string => Admin::url(Admin::LOG, ['blocked' => $number] + $view) . '#s-edv-mail-blocked'); ?>
        </div>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the folded card that empties the email log or removes the archived content from it.
     */
    private static function clearing(): void
    {
        Fields::fold_open(
            __('Delete stored emails', 's-edv-mail'),
            __('You can delete them now instead of waiting until the storage time ends. This cannot be undone. Waiting emails are not affected.', 's-edv-mail'),
            '',
            false,
            id: 's-edv-mail-clear',
        );
        echo '<div class="s-edv-mail-actions">';
        Fields::form_open('s_edv_mail_clear', 's_edv_mail_clear', ['what' => 'content']);
        submit_button(__('Delete archived content', 's-edv-mail'), 'secondary s-edv-mail-delete', 'submit', false, [
            'data-confirm' => __('Delete the archived texts and attachments of all entries permanently? The entries themselves stay.', 's-edv-mail'),
        ]);
        echo '</form>';
        Fields::form_open('s_edv_mail_clear', 's_edv_mail_clear', ['what' => 'entries']);
        submit_button(__('Empty the email log', 's-edv-mail'), 'secondary s-edv-mail-delete', 'submit', false, [
            'data-confirm' => __('Delete all entries of the email log permanently, with archived content, reports and delivery feedback?', 's-edv-mail'),
        ]);
        echo '</form></div>';
        Fields::fold_close();
    }

    /**
     * Shows one log entry. After a failure the solution comes first, for an accepted email its content.
     */
    private static function entry(int $id): void
    {
        $view = self::view([Admin::class, 'query']);
        echo '<p class="s-edv-mail-back"><a href="' .
            esc_url(Admin::url(Admin::LOG, $view)) .
            '">&larr; ' .
            esc_html__('Back to the email log', 's-edv-mail') .
            '</a></p>';
        $entry = Log::entry($id);
        if (!$entry) {
            echo '<section class="s-edv-mail-card"><p>' .
                esc_html__('The log entry has expired or does not exist.', 's-edv-mail') .
                '</p></section>';
            return;
        }
        $data = Log::details($entry);
        $private = Vault::open((string) ($data['sealed'] ?? ''));
        self::head($entry, $data);
        self::failure($entry, $data, $private);
        self::replaced($entry, $data);
        self::message($entry, $data, $private);
        if ($entry['failure'] === '') {
            self::actions($entry, $data, $private);
            self::details($entry, $data, $private);
        } else {
            self::details($entry, $data, $private);
            self::actions($entry, $data, $private);
        }
        echo '<div class="s-edv-mail-actions">';
        self::action(
            $id,
            'delete',
            __('Delete log entry', 's-edv-mail'),
            'secondary s-edv-mail-delete',
            __('Delete this log entry with its archived content permanently?', 's-edv-mail'),
        );
        echo '</div>';
    }

    /**
     * The recipients for the head of an entry. Of many only the first ones are named, so that they do not push the solution
     * out of sight. The details then list all of them.
     */
    private static function recipients(array $to): string
    {
        if (count($to) <= self::RECIPIENTS) {
            return implode(', ', $to);
        }
        return sprintf(
            /* translators: 1: the first email addresses, 2: number of further email addresses. */
            __('%1$s and %2$d more', 's-edv-mail'),
            implode(', ', array_slice($to, 0, self::RECIPIENTS_NAMED)),
            count($to) - self::RECIPIENTS_NAMED,
        );
    }

    /**
     * Prints the head of an entry: subject, result, recipients, time and order, and what is unusual about the delivery.
     */
    private static function head(array $entry, array $data): void
    {
        $to = self::recipients((array) ($data['to'] ?? []));
        $time = Admin::time(Log::sent_time($entry));
        $order =
            (int) ($entry['order_id'] ?? 0) > 0 && function_exists('wc_get_order')
                ? wc_get_order((int) $entry['order_id'])
                : null;
        $feedback = Delivery::state((int) $entry['id']);
        $unusual = array_filter([
            __('Delivery feedback', 's-edv-mail') => $feedback !== '' ? Delivery::state_label($feedback) : '',
            __('Left out, blocked', 's-edv-mail') => implode(', ', (array) ($data['blocked'] ?? [])),
            __('Copy refused by the mail server', 's-edv-mail') => (string) ($data['copy_refused'] ?? ''),
        ]);
        Fields::card_open(self::subject($entry));
        echo '<p>';
        self::status($entry['failure'], (string) ($data['resent']['result'] ?? ''), !empty($data['fallback']));
        /* translators: 1: recipients, 2: date and time. */
        echo '</p><p>' . esc_html($to !== '' ? sprintf(__('To %1$s · %2$s', 's-edv-mail'), $to, $time) : $time);
        if ($order instanceof \WC_Order) {
            echo ' · <a href="' .
                esc_url($order->get_edit_order_url()) .
                '">' .
                esc_html__('Order', 's-edv-mail') .
                ' #' .
                esc_html($order->get_order_number()) .
                '</a>';
        }
        echo '</p>';
        foreach ($unusual as $label => $text) {
            echo '<p>' . esc_html($label . ': ' . $text) . '</p>';
        }
        Fields::card_close();
    }

    /**
     * Prints what happened to a failed email and what solves it. If it was sent again before, there is nothing left to do.
     */
    private static function failure(array $entry, array $data, ?array $private): void
    {
        if ($entry['failure'] === '') {
            return;
        }
        $problem = (array) ($data['problem'] ?? []);
        $help = Guidance::explain($entry['failure'], $problem);
        if (empty($private['replayable'])) {
            $help = Guidance::without_repeat($help);
        }
        $repeated = self::repeated($data);
        Fields::card_open(__('What happened', 's-edv-mail'), help: 'failure');
        if ($repeated) {
            $text = match ($data['resent']['result'] ?? '') {
                /* translators: %s: date and time. */
                'queued' => __('This email was put in the queue again on %s. The result appears in a new entry of the email log. This entry shows the earlier attempt.', 's-edv-mail'),
                /* translators: %s: date and time. */
                'replaced' => __('This email was tried again on %s. A newer entry of the email log shows the result. This entry shows the earlier attempt.', 's-edv-mail'),
                /* translators: %s: date and time. */
                'sending' => __('Sending this email again began on %s, and the result is not known. If that does not change within a few minutes, the attempt was interrupted. Ask the recipient before you send it once more.', 's-edv-mail'),
                /* translators: %s: date and time. */
                default => __('This email was sent again on %s and accepted. This entry shows the earlier attempt.', 's-edv-mail'),
            };
            echo '<p class="s-edv-mail-next">' .
                esc_html(sprintf($text, Admin::time((string) $data['resent']['at']))) .
                '</p>';
            $help['steps'] = [];
        }
        Admin::help(['place' => ''] + $help);
        if (!$repeated) {
            self::solution($entry, $data, $private, $help['place']);
        }
        Admin::help(['technical' => Guidance::technical($problem)]);
        echo '<p class="s-edv-mail-muted">' .
            esc_html__('The explanation does not fit or the plugin makes a mistake?', 's-edv-mail') .
            ' ' .
            wp_kses_post(Health::report_link($entry['failure'])) .
            '</p>';
        Fields::card_close();
    }

    /**
     * True if this email was sent again after its failure.
     */
    private static function repeated(array $data): bool
    {
        return !empty($data['resent']['at']);
    }

    /**
     * Prints the buttons that solve a failure. Only the one that has to come first is a main button: the place with the wrong
     * data, the field for another address, or sending again. $name is the short name of the place as in Admin::place().
     */
    private static function solution(array $entry, array $data, ?array $private, string $name): void
    {
        $id = (int) $entry['id'];
        $place = Admin::place($name);
        $sendable = !empty($private['replayable']);
        $correct = $sendable && self::needs_address($entry);
        // Until wrong sign-in details are corrected, sending again fails as well.
        $first = $place !== [] && (!$sendable || in_array($name, ['setup', 'connections'], true));
        $main = !$first && !$correct && !Log::partly_accepted($entry);
        if ($correct) {
            self::correction($id, $data, $first ? 'secondary' : 'primary');
        }
        if ($place !== [] || $sendable) {
            echo '<div class="s-edv-mail-actions">';
            if ($place !== []) {
                echo '<a class="button' .
                    ($first ? ' button-primary' : '') .
                    '" href="' .
                    esc_url($place[0]) .
                    '">' .
                    esc_html($place[1]) .
                    '</a>';
            }
            if ($sendable) {
                self::again($entry, $main ? 'primary' : 'secondary');
            }
            echo '</div>';
        }
        if (!$sendable) {
            self::not_sendable($id, $data, $private);
        }
    }

    /**
     * True if the failure lies in the address of the only recipient.
     */
    private static function needs_address(array $entry): bool
    {
        return in_array($entry['failure'], ['recipient', 'blocked'], true) && Log::correctable($entry);
    }

    /**
     * Says why a failed email cannot be sent again. If its content was not kept, a button keeps that of the next ones.
     */
    private static function not_sendable(int $id, array $data, ?array $private): void
    {
        $settings = Settings::get();
        $skipped = $data['body_skipped'] ?? '';
        echo '<p>' .
            esc_html(
                match (true) {
                    $skipped === 'sensitive' => __('This email can contain sign-in links or keys. Its content is never kept, so it cannot be sent again from here. For a password email use “Lost your password?” on the sign-in page.', 's-edv-mail'),
                    ($data['sealed'] ?? '') !== '' && $private === null => __('This email cannot be sent again from here, because its content cannot be read with the current encryption key. If you still need it, send it again from where it was created, for example your shop or your form.', 's-edv-mail'),
                    !empty($data['body_saved']) => __('This email cannot be sent again from here, because the log has no complete copy of its content. If you still need it, send it again from where it was created, for example your shop or your form.', 's-edv-mail'),
                    default => __('This email cannot be sent again from here, because its content was not kept. If you still need it, send it again from where it was created, for example your shop or your form.', 's-edv-mail'),
                },
            ) .
            '</p>';
        if ($skipped === '' && empty($data['body_saved']) && !$settings['keep_failed'] && !$settings['store_body']) {
            echo '<div class="s-edv-mail-actions">';
            self::action($id, 'keep', __('Keep the content of failed emails from now on', 's-edv-mail'));
            echo '</div>';
        }
    }

    /**
     * Prints the button that sends an email to its original recipients again. It asks first and says if they may already have
     * the email, as after an unclear result or once it was put in the queue again.
     */
    private static function again(array $entry, string $class): void
    {
        self::action(
            (int) $entry['id'],
            'resend',
            $entry['failure'] === ''
                ? __('Send again to the original recipients', 's-edv-mail')
                : __('Send again', 's-edv-mail'),
            $class,
            match (true) {
                in_array($entry['failure'], Log::UNCLEAR, true) ||
                    in_array(Log::details($entry)['resent']['result'] ?? '', ['queued', 'sending'], true)
                    => __('It is unclear whether this email was already sent. Send it once more all the same?', 's-edv-mail'),
                Log::partly_accepted($entry) => __('The mail server has already accepted this email for the other recipients. They get it a second time. Send it to all recipients again?', 's-edv-mail'),
                default => __('Send this email to its original recipients again?', 's-edv-mail'),
            },
        );
    }

    /**
     * Prints the field that sends a failed email to a corrected address.
     */
    private static function correction(int $id, array $data, string $class): void
    {
        self::address_form(
            $id,
            'correct',
            __('Correct the address and send again', 's-edv-mail'),
            __('Send to this address', 's-edv-mail'),
            $class,
            Log::addresses($data['to'])[0] ?? '',
        );
    }

    /**
     * Prints a form that sends the email to one other address. The field is named after the operation, for example correct_to.
     */
    private static function address_form(
        int $id,
        string $operation,
        string $label,
        string $button,
        string $class,
        string $address,
    ): void {
        $field = 's-edv-mail-' . $operation;
        self::form_open($id, $operation);
        ?>
            <label class="s-edv-mail-label" for="<?php echo esc_attr($field); ?>"><?php echo esc_html($label); ?></label>
            <input type="email" class="regular-text" id="<?php echo esc_attr($field); ?>" name="<?php echo esc_attr($operation); ?>_to" value="<?php echo esc_attr($address); ?>" required>
            <?php submit_button($button, $class, 'submit', false); ?>
        </form>
        <?php
    }

    /**
     * Prints why the backup connection was used, if it had to step in.
     */
    private static function replaced(array $entry, array $data): void
    {
        if (empty($data['fallback']) || empty($data['first_problem'])) {
            return;
        }
        $problem = (array) $data['first_problem'];
        Fields::card_open(__('Why the backup connection was used', 's-edv-mail'));
        Admin::help(
            ($entry['failure'] === ''
                ? Guidance::replaced($problem)
                : Guidance::explain((string) ($problem['failure'] ?? ''), $problem)) + [
                'technical' => Guidance::technical($problem),
            ],
        );
        Fields::card_close();
    }

    /**
     * The archived files of an email, attachments first and then the files inside the text.
     */
    private static function files(?array $private): array
    {
        return array_merge((array) ($private['attachments'] ?? []), (array) ($private['embeds'] ?? []));
    }

    /**
     * Prints the archived files and the content of an email, or why the log does not have it. For a failed email without an
     * archive that is already said above.
     */
    private static function message(array $entry, array $data, ?array $private): void
    {
        $files = self::files($private);
        $skipped = $data['body_skipped'] ?? '';
        if (
            $entry['failure'] !== '' &&
            !self::repeated($data) &&
            empty($data['body_saved']) &&
            $files === [] &&
            in_array($skipped, ['', 'sensitive', 'copy'], true)
        ) {
            return;
        }
        Fields::card_open(__('Message', 's-edv-mail'));
        if ($files !== []) {
            echo '<div class="s-edv-mail-actions">';
            foreach ($files as $index => $file) {
                self::action(
                    (int) $entry['id'],
                    'download',
                    /* translators: %s: file name. */
                    sprintf(__('Download %s', 's-edv-mail'), (string) $file['name']),
                    'secondary s-edv-mail-open',
                    '',
                    ['file' => $index],
                );
            }
            echo '</div>';
        }
        if (($data['sealed'] ?? '') !== '' && $private === null) {
            echo '<p>' .
                esc_html__('The content cannot be read with the current encryption key.', 's-edv-mail') .
                '</p>';
        } elseif ($private !== null && !empty($data['body_saved'])) {
            self::preview($data, $private);
        } else {
            Admin::help([
                'text' => match ($skipped) {
                    'sensitive' => __('The content of this email is never archived, because it can contain sign-in links or keys.', 's-edv-mail'),
                    'filter' => __('Another plugin or the operator of this website keeps the content of this email out of the archive.', 's-edv-mail'),
                    'queue' => __('The queue has removed the content of this email. The log has no copy of it.', 's-edv-mail'),
                    'storage' => __('The content of this email could not be stored, because it was too large or the encryption key is not valid.', 's-edv-mail'),
                    'resent' => __('The content of this email was deleted after it had been sent again.', 's-edv-mail'),
                    'replaced' => __('The content of this email was deleted here, because there is a newer entry for it.', 's-edv-mail'),
                    'cleared' => __('The archived content of this email was deleted.', 's-edv-mail'),
                    default => __('The content of this email was not archived.', 's-edv-mail'),
                },
                'place' => $skipped === '' && !Settings::get()['store_body'] ? 'archive' : '',
            ]);
        }
        Fields::card_close();
    }

    /**
     * Prints the archived text of an email as it was sent, for HTML with its source text below.
     */
    private static function preview(array $data, array $private): void
    {
        $message = (string) ($private['message'] ?? '');
        if (!empty($data['body_truncated'])) {
            echo '<p>' . esc_html__('The archived content was shortened to 256 KB.', 's-edv-mail') . '</p>';
        }
        if (!Payload::is_html($private)) {
            echo '<pre class="s-edv-mail-source">' . esc_textarea($message) . '</pre>';
            return;
        }
        // The preview runs in a sandbox without scripts and forms, and its policy loads nothing from other servers.
        // A <link>, <meta> or nested <iframe> could still open a connection to a server in advance, so the preview turns them
        // into unknown elements.
        // esc_textarea() also encodes entities that are already in the email, so text the email shows as text stays text in the preview.
        printf(
            '<iframe class="s-edv-mail-preview" sandbox="" referrerpolicy="no-referrer" title="%s" srcdoc="%s"></iframe>',
            esc_attr__('Preview of the email', 's-edv-mail'),
            esc_textarea(
                '<meta http-equiv="Content-Security-Policy" content="' .
                    self::PREVIEW_POLICY .
                    '"><meta http-equiv="x-dns-prefetch-control" content="off">' .
                    preg_replace('/<(?=(?:link|meta|iframe)\b)/i', '<x-', $message),
            ),
        );
        if (!empty($private['replayable'])) {
            echo '<p class="s-edv-mail-print-hint">' .
                esc_html__('A long email can be cut off here. The complete email is in the EML file.', 's-edv-mail') .
                '</p>';
        }
        echo '<details><summary>' .
            esc_html__('Show source text', 's-edv-mail') .
            '</summary><pre class="s-edv-mail-source">' .
            esc_textarea($message) .
            '</pre></details>';
    }

    /**
     * Why the email took its connection: the routing rule that matched, the backup connection or no matching rule.
     */
    private static function route_reason(array $data): string
    {
        $reasons = [];
        if (!empty($data['rule']['number'])) {
            $reasons[] = Connections::rule_summary((array) $data['rule']);
        } elseif (array_key_exists('rule', $data) && ($data['connection'] ?? '') === Connections::PRIMARY) {
            $reasons[] = __('no rule matched', 's-edv-mail');
        }
        if (!empty($data['fallback'])) {
            $reasons[] = __('backup connection used', 's-edv-mail');
        }
        return $reasons !== [] ? ' · ' . implode(' · ', $reasons) : '';
    }

    /**
     * Prints the folded card with everything else the log knows about an email.
     */
    private static function details(array $entry, array $data, ?array $private): void
    {
        $names = implode(', ', array_column(self::files($private), 'name'));
        $count = is_array($data['attachments'] ?? 0) ? count($data['attachments']) : (int) ($data['attachments'] ?? 0);
        $connection = (string) ($data['connection'] ?? '');
        $source = (string) ($data['source'] ?? '');
        $to = (array) ($data['to'] ?? []);
        $rows = [
            __('Created', 's-edv-mail') => Log::created_earlier($entry) !== '' ? Admin::time($entry['created_at']) : '',
            __('Sent by', 's-edv-mail') => Connections::sources()[$source] ?? $source,
            __('Connection', 's-edv-mail') =>
                (Connections::choices()[$connection] ?? $connection) . self::route_reason($data),
            __('Sender', 's-edv-mail') => (string) ($data['from'] ?? ''),
            __('Recipients', 's-edv-mail') => count($to) > self::RECIPIENTS ? implode(', ', $to) : '',
            'Cc' => implode(', ', (array) ($data['cc'] ?? [])),
            'Bcc' => implode(', ', (array) ($data['bcc'] ?? [])),
            __('Reply to', 's-edv-mail') => implode(', ', (array) ($data['reply_to'] ?? [])),
            __('Attachments', 's-edv-mail') => $names !== '' ? $names : ($count > 0 ? number_format_i18n($count) : ''),
            __('Delivery feedback', 's-edv-mail') =>
                Delivery::enabled() && Delivery::state((int) $entry['id']) === '' ? Delivery::state_label('') : '',
        ];
        Fields::fold_open(__('More details', 's-edv-mail'), '', '', false, id: 's-edv-mail-entry-details');
        ?>
        <table class="s-edv-mail-meta"><tbody>
            <?php foreach (array_filter($rows, static fn(string $value): bool => $value !== '') as $label => $value) : ?>
                <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
        Fields::fold_close();
    }

    /**
     * Prints what else can be done with an email: send it again unless that stands above as the solution, send a copy, download
     * and print it.
     */
    private static function actions(array $entry, array $data, ?array $private): void
    {
        $id = (int) $entry['id'];
        $sendable = !empty($private['replayable']);
        $solved = $entry['failure'] === '' || (self::repeated($data) && !Log::superseded($data));
        Fields::card_open(__('Actions', 's-edv-mail'), id: 's-edv-mail-entry-actions');
        if ($sendable && $solved) {
            echo '<div class="s-edv-mail-actions">';
            self::again($entry, 'secondary');
            echo '</div>';
        }
        if ($sendable && Log::correctable($entry) && !self::needs_address($entry)) {
            self::correction($id, $data, 'secondary');
        }
        if ($sendable && Settings::get()['allow_forward']) {
            self::address_form(
                $id,
                'forward',
                __('Send a copy to another address', 's-edv-mail'),
                __('Send copy', 's-edv-mail'),
                'secondary',
                '',
            );
            echo '<p class="description">' .
                esc_html__('The copy does not go to the original Cc, Bcc or reply addresses.', 's-edv-mail') .
                '</p>';
        }
        echo '<div class="s-edv-mail-actions">';
        if ($sendable) {
            self::action($id, 'eml', __('Download as EML file', 's-edv-mail'));
        }
        echo '<button class="button hide-if-no-js" type="button" id="s-edv-mail-print">' .
            esc_html__('Print', 's-edv-mail') .
            '</button></div>';
        Fields::card_close();
    }

    /**
     * Opens a form for one operation on a log entry. Its nonce only fits this entry and this operation. What the list showed
     * goes along, so the way back leads there. The caller closes the form.
     */
    private static function form_open(int $id, string $operation, array $hidden = []): void
    {
        Fields::form_open(
            's_edv_mail_entry',
            's-edv-mail-entry-' . $id . '-' . $operation,
            ['entry' => $id, 'operation' => $operation] + $hidden + self::view([Admin::class, 'query']),
        );
    }

    /**
     * Prints a button for one operation on a log entry. $confirm is the question the script asks before.
     */
    private static function action(
        int $id,
        string $operation,
        string $label,
        string $class = 'secondary',
        string $confirm = '',
        array $hidden = [],
    ): void {
        self::form_open($id, $operation, $hidden);
        submit_button($label, $class, 'submit', false, $confirm !== '' ? ['data-confirm' => $confirm] : []);
        echo '</form>';
    }

    /**
     * Says how many emails wait in the queue, so a waiting email is not mistaken for a lost one.
     */
    public static function waiting(): void
    {
        $waiting = Queue::waiting();
        if ($waiting === 0) {
            return;
        }
        ?>
        <div class="notice notice-info inline"><p>
            <?php
            echo esc_html(
                sprintf(
                /* translators: %s: number of emails. */
                    _n('%s email waits in the queue.', '%s emails wait in the queue.', $waiting, 's-edv-mail'),
                    number_format_i18n($waiting),
                ),
            );
            ?>
            <a href="<?php echo esc_url(Admin::url(Admin::REPORTS) . '#s-edv-mail-queue'); ?>"><?php esc_html_e('Show the queue', 's-edv-mail'); ?></a>
        </p></div>
        <?php
    }

    /**
     * Screen “Reports”: totals, emails per day, opens and clicks, and the queue. Parts that a website does not use are left out.
     */
    public static function reports(): void
    {
        $days = self::period();
        $totals = Reports::totals($days);
        $series = Reports::daily($days);
        if ($totals === null || $series === null) {
            echo '<div class="notice notice-error inline"><p>' . esc_html(Reports::unreadable()) . '</p></div>';
            self::queue();
            return;
        }
        self::totals($totals);
        Fields::card_open(
            __('Emails per day', 's-edv-mail'),
            __('Days in UTC. Dark bars are accepted emails, and red bars are failed ones.', 's-edv-mail'),
        );
        self::chart($series);
        Fields::card_close();
        if ($totals['measured'] > 0) {
            self::measured($days);
        }
        self::queue();
    }

    /**
     * Prints the periods to choose from and returns the chosen number of days.
     */
    private static function period(): int
    {
        $retention = Settings::retention();
        $days = absint(Admin::query('days'));
        $days = in_array($days, [7, 30, $retention], true) && $days <= $retention ? $days : min(30, $retention);
        ?>
        <p class="s-edv-mail-periods">
            <?php foreach (array_unique(array_filter([7, 30, $retention], static fn(int $choice): bool => $choice <= $retention)) as $choice) : ?>
                <a class="button <?php echo $choice === $days ? 'button-primary' : ''; ?>"<?php echo $choice === $days ? ' aria-current="true"' : ''; ?> href="<?php echo esc_url(Admin::url(Admin::REPORTS, ['days' => $choice])); ?>"><?php /* translators: %d: number of days. */ echo esc_html(sprintf(__('%d days', 's-edv-mail'), $choice)); ?></a>
            <?php endforeach; ?>
        </p>
        <?php
        return $days;
    }

    /**
     * Prints a number with its label.
     */
    private static function tile(string $label, int $number, bool $bad = false): void
    {
        echo '<div class="s-edv-mail-tile' .
            ($bad ? ' is-bad' : '') .
            '"><strong>' .
            esc_html(number_format_i18n($number)) .
            '</strong> <span>' .
            esc_html($label) .
            '</span></div>';
    }

    /**
     * Prints the totals of a period. Those of the delivery feedback only appear where a mail service reports back.
     */
    private static function totals(array $totals): void
    {
        $feedback = Delivery::enabled() || $totals['delivered'] + $totals['bounced'] + $totals['deferred'] > 0;
        echo '<div class="s-edv-mail-tiles">';
        self::tile(__('Emails', 's-edv-mail'), $totals['attempts']);
        self::tile(__('Accepted', 's-edv-mail'), $totals['accepted']);
        self::tile(__('Failed', 's-edv-mail'), $totals['failed'], $totals['failed'] > 0);
        if ($feedback) {
            self::tile(__('Delivery confirmed', 's-edv-mail'), $totals['delivered']);
            self::tile(__('Undeliverable', 's-edv-mail'), $totals['bounced'], $totals['bounced'] > 0);
        }
        foreach (Reports::others($totals) as $label => $number) {
            self::tile($label, $number);
        }
        echo '</div><p class="description s-edv-mail-numbers-note">';
        if ($feedback) {
            echo esc_html__('“Delivery confirmed” and “Undeliverable” only count when a mail service reports back, see “Delivery feedback” in the “Options” tab.', 's-edv-mail') . ' ';
        }
        echo esc_html__('Emails whose personal data was erased still count here. Only their time and result are left, no address and no subject.', 's-edv-mail') . '</p>';
    }

    /**
     * Prints the opens and clicks of a period by subject.
     */
    private static function measured(int $days): void
    {
        Fields::card_open(
            __('Opens and clicks', 's-edv-mail'),
            __('Only emails that were cleared for measuring with the consent of the recipient.', 's-edv-mail'),
        );
        ?>
        <table class="widefat striped">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Subject', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Measured', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Opened', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Clicked', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach (Reports::campaigns($days) as $campaign) : ?>
                <tr>
                    <td><span class="s-edv-mail-clamp"><?php echo esc_html($campaign['subject']); ?></span></td>
                    <td><?php echo esc_html(number_format_i18n((int) $campaign['measured'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n((int) $campaign['opened'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n((int) $campaign['clicked'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the card about the queue on websites that use it: it is on, a send limit is set or it still holds emails.
     */
    private static function queue(): void
    {
        $settings = Settings::get();
        $counts = array_filter(Queue::counts());
        $limited = (int) $settings['rate'] > 0;
        if (!$settings['queue'] && !$limited && $counts === []) {
            return;
        }
        $waiting = Queue::waiting();
        Fields::card_open(
            __('Queue', 's-edv-mail'),
            __('Emails that wait for the background task or for the next period of the send limit.', 's-edv-mail'),
            id: 's-edv-mail-queue',
        );
        if ($waiting === 0 && !$limited) {
            echo '<p>' . esc_html__('No email is waiting at the moment.', 's-edv-mail') . '</p>';
            Fields::card_close();
            return;
        }
        echo '<div class="s-edv-mail-tiles">';
        foreach (array_intersect_key(Queue::states(), $counts + ['queued' => 0]) as $state => $label) {
            self::tile($label, $counts[$state] ?? 0);
        }
        echo '</div>';
        if ($limited) {
            self::forecast();
        }
        self::upcoming();
        Fields::card_close();
    }

    /**
     * Prints how much of the send limit is used, when the last waiting email goes out and whether some wait too long, with the
     * link that leads to the limit.
     */
    private static function forecast(): void
    {
        $forecast = Queue::forecast();
        [$address, $label] = Admin::place('limit');
        $at = static fn(int $time): string => Admin::time(gmdate('Y-m-d H:i:s', $time));
        $text = sprintf(
            /* translators: 1: number of sent emails, 2: send limit, 3: date and time. */
            __('Send limit: %1$s of %2$s used. The next period starts on %3$s.', 's-edv-mail'),
            number_format_i18n($forecast['used']),
            number_format_i18n($forecast['limit']),
            $at($forecast['next']),
        );
        if (Queue::waiting() > 0 && !Queue::paused() && !$forecast['late']) {
            $text .=
                ' ' .
                sprintf(
                    /* translators: %s: date and time. */
                    __('If no new emails are added, the last waiting email goes out around %s.', 's-edv-mail'),
                    $at($forecast['done']),
                );
        }
        echo '<p>' . esc_html($text);
        if ($forecast['late']) {
            echo '</p><div class="notice notice-warning inline"><p>' .
                esc_html__('With this send limit some of the waiting emails wait too long and will not be sent. Raise the send limit in the “Options” tab if your provider allows it.', 's-edv-mail');
        }
        echo ' <a href="' .
            esc_url($address) .
            '">' .
            esc_html($label) .
            '</a></p>' .
            ($forecast['late'] ? '</div>' : '');
    }

    /**
     * Prints the next waiting emails in the order in which they go out.
     */
    private static function upcoming(): void
    {
        $rows = Queue::upcoming(self::UPCOMING);
        if ($rows === []) {
            return;
        }
        ?>
        <h3><?php esc_html_e('Next in line', 's-edv-mail'); ?></h3>
        <table class="widefat striped s-edv-mail-upcoming">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Created', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Recipients', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Subject', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <td><?php echo esc_html(Admin::time($row['created_at'])); ?></td>
                    <?php if ($row['readable']) : ?>
                        <td><span class="s-edv-mail-clamp"><?php echo esc_html($row['recipients']); ?></span></td>
                        <td><span class="s-edv-mail-clamp"><?php echo esc_html(self::subject($row)); ?></span></td>
                    <?php else : ?>
                        <td colspan="2"><?php esc_html_e('The content cannot be read with the current encryption key.', 's-edv-mail'); ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Draws the daily numbers of at least one day as a bar chart, with the same numbers as a table for screen readers.
     */
    private static function chart(array $series): void
    {
        $peak = max(0, ...array_map(static fn(array $day): int => $day['accepted'] + $day['failed'], $series));
        $scale = max(1, $peak);
        $count = count($series);
        $width = 960;
        $height = 220;
        $step = $width / $count;
        $bar = max(2, $step * 0.7);
        ?>
        <svg class="s-edv-mail-chart" viewBox="0 0 <?php echo esc_attr((string) $width); ?> <?php echo esc_attr((string) ($height + 24)); ?>" role="img" aria-label="<?php esc_attr_e('Emails per day', 's-edv-mail'); ?>" preserveAspectRatio="none">
            <line x1="0" y1="<?php echo esc_attr((string) $height); ?>" x2="<?php echo esc_attr((string) $width); ?>" y2="<?php echo esc_attr((string) $height); ?>" class="s-edv-mail-axis"></line>
            <?php
            foreach ($series as $index => $day) :
                $x = round($index * $step + ($step - $bar) / 2, 2);
                $accepted = round(($day['accepted'] / $scale) * ($height - 10), 2);
                $failed = round(($day['failed'] / $scale) * ($height - 10), 2);
                $title = sprintf(
        /* translators: 1: date, 2: accepted emails, 3: failed emails. */
                    __('%1$s: %2$d accepted, %3$d failed', 's-edv-mail'),
                    Admin::day($day['day']),
                    $day['accepted'],
                    $day['failed'],
                );
                ?>
                <g>
                    <title><?php echo esc_html($title); ?></title>
                    <rect class="s-edv-mail-bar" x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) ($height - $accepted)); ?>" width="<?php echo esc_attr((string) round($bar, 2)); ?>" height="<?php echo esc_attr((string) $accepted); ?>"></rect>
                    <rect class="s-edv-mail-bar is-bad" x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) ($height - $accepted - $failed)); ?>" width="<?php echo esc_attr((string) round($bar, 2)); ?>" height="<?php echo esc_attr((string) $failed); ?>"></rect>
                </g>
                <?php
            endforeach;
            ?>
        </svg>
        <div class="s-edv-mail-chart-range">
            <span><?php echo esc_html(Admin::day($series[0]['day'])); ?></span>
            <span><?php /* translators: %s: highest number of emails on one day. */ echo esc_html(sprintf(__('Peak: %s per day', 's-edv-mail'), number_format_i18n($peak))); ?></span>
            <span><?php echo esc_html(Admin::day($series[$count - 1]['day'])); ?></span>
        </div>
        <?php // A table ignores the height of the hidden class and would stretch the page, so a block around it is hidden. ?>
        <div class="screen-reader-text"><table>
            <caption><?php esc_html_e('Emails per day', 's-edv-mail'); ?></caption>
            <thead><tr>
                <th scope="col"><?php esc_html_e('Day', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Accepted', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Failed', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($series as $day) : ?>
                <tr>
                    <th scope="row"><?php echo esc_html(Admin::day($day['day'])); ?></th>
                    <td><?php echo esc_html(number_format_i18n($day['accepted'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n($day['failed'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php
    }
}
