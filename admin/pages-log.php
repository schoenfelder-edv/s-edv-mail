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
    private const PREVIEW_POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'none'; base-uri 'none'";

    /**
     * Screen “Email log”: the list with filter, search, bulk actions, CSV file and blocked addresses, or a single entry if
     * the address names one.
     */
    public static function log(): void
    {
        $id = absint(Admin::query('entry'));
        if ($id > 0) {
            self::entry($id);
            return;
        }
        $status = in_array(Admin::query('status'), ['failed', 'sent'], true) ? Admin::query('status') : '';
        $search = mb_substr(Admin::query('s'), 0, 100);
        $total = Log::total($status, $search);
        $pages = max(1, (int) ceil($total / Log::PER_PAGE));
        $page = min(max(1, absint(Admin::query('paged'))), $pages);
        $rows = Log::rows($page, $status, $search);
        $filters = array_filter(['status' => $status, 's' => $search]);
        self::waiting();
        ?>
        <section class="s-edv-mail-card">
            <div class="s-edv-mail-toolbar">
                <ul class="subsubsub">
                    <?php
                    $views = ['' => __('All', 's-edv-mail'), 'sent' => __('Accepted', 's-edv-mail'), 'failed' => __('Failed', 's-edv-mail')];
                    $last = array_key_last($views);
                    foreach ($views as $value => $label) :
                        ?>
                        <li><a class="<?php echo $status === $value ? 'current' : ''; ?>"<?php echo $status === $value ? ' aria-current="page"' : ''; ?> href="<?php echo esc_url(Admin::url(Admin::LOG, array_filter(['status' => $value, 's' => $search]))); ?>"><?php echo esc_html($label); ?></a><?php echo $value === $last ? '' : ' |'; ?></li>
                    <?php endforeach; ?>
                </ul>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="s-edv-mail-search">
                    <input type="hidden" name="page" value="<?php echo esc_attr(Admin::LOG); ?>">
                    <?php if ($status !== '') : ?>
                        <input type="hidden" name="status" value="<?php echo esc_attr($status); ?>">
                    <?php endif; ?>
                    <label class="screen-reader-text" for="s-edv-mail-search"><?php esc_html_e('Search subject or recipient', 's-edv-mail'); ?></label>
                    <input type="search" id="s-edv-mail-search" name="s" value="<?php echo esc_textarea($search); ?>" placeholder="<?php esc_attr_e('Subject or recipient', 's-edv-mail'); ?>">
                    <?php submit_button(__('Search', 's-edv-mail'), 'secondary', '', false); ?>
                </form>
            </div>
            <?php Fields::form_open('s_edv_mail_bulk', 's_edv_mail_bulk', ['status' => $status, 's' => $search, 'paged' => $page]); ?>
                <table class="widefat striped s-edv-mail-log">
                    <thead><tr>
                        <td class="check-column"><input type="checkbox" aria-label="<?php esc_attr_e('Select all', 's-edv-mail'); ?>"></td>
                        <th scope="col"><?php esc_html_e('Time', 's-edv-mail'); ?></th>
                        <th scope="col"><?php esc_html_e('Recipients', 's-edv-mail'); ?></th>
                        <th scope="col"><?php esc_html_e('Subject', 's-edv-mail'); ?></th>
                        <th scope="col"><?php esc_html_e('Status', 's-edv-mail'); ?></th>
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
                            <td><?php echo esc_html($row['recipients']); ?></td>
                            <td><a href="<?php echo esc_url(Admin::url(Admin::LOG, ['entry' => (int) $row['id']])); ?>"><strong><?php echo esc_html($row['subject'] !== '' ? $row['subject'] : __('(no subject)', 's-edv-mail')); ?></strong></a></td>
                            <td><span class="s-edv-mail-badge <?php echo $row['failure'] === '' ? 'is-good' : 'is-bad'; ?>"><?php echo esc_html(Log::status_label($row['failure'])); ?></span>
                                <?php if ($row['resent'] !== '') : ?>
                                    <br><span class="s-edv-mail-muted"><?php echo esc_html($row['resent'] === 'queued' ? __('Queued again', 's-edv-mail') : __('Sent again', 's-edv-mail')); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows) : ?>
                        <tr><td colspan="5"><?php esc_html_e('No emails found.', 's-edv-mail'); ?></td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
                <div class="s-edv-mail-toolbar">
                    <div>
                        <?php Fields::options('operation', ['' => __('Bulk action', 's-edv-mail'), 'resend' => __('Send again', 's-edv-mail'), 'delete' => __('Delete', 's-edv-mail')], '', 's-edv-mail-bulk', __('Bulk action', 's-edv-mail')); ?>
                        <?php submit_button(__('Apply', 's-edv-mail'), 'secondary', 'submit', false, ['id' => 's-edv-mail-bulk-apply']); ?>
                    </div>
                    <div class="s-edv-mail-pages">
                        <span><?php /* translators: %d: number of emails. */ echo esc_html(sprintf(_n('%d email', '%d emails', $total, 's-edv-mail'), $total)); ?></span>
                        <?php if ($page > 1) : ?>
                            <a class="button" href="<?php echo esc_url(Admin::url(Admin::LOG, $filters + ['paged' => $page - 1])); ?>"><?php esc_html_e('Previous', 's-edv-mail'); ?></a>
                        <?php endif; ?>
                        <span><?php /* translators: 1: current page, 2: number of pages. */ echo esc_html(sprintf(__('Page %1$d of %2$d', 's-edv-mail'), $page, $pages)); ?></span>
                        <?php if ($page < $pages) : ?>
                            <a class="button" href="<?php echo esc_url(Admin::url(Admin::LOG, $filters + ['paged' => $page + 1])); ?>"><?php esc_html_e('Next', 's-edv-mail'); ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
            <?php Fields::form_open('s_edv_mail_csv', 's_edv_mail_csv', ['status' => $status, 's' => $search]); ?>
                <p class="description">
                    <?php
                    /* translators: %d: number of days. */
                    echo esc_html(sprintf(__('Entries are deleted automatically after %d days. “Accepted” means the mail server or mail service took over the email.', 's-edv-mail'), Settings::retention()));
                    ?>
                </p>
                <?php submit_button(__('Export list as CSV', 's-edv-mail'), 'secondary', 'submit', false); ?>
            </form>
        </section>
        <?php
        self::blocked();
    }

    /**
     * Prints the list of blocked addresses with a button to release each one. Nothing is shown while no address is blocked.
     */
    private static function blocked(): void
    {
        $total = Blocked::total();
        if ($total === 0) {
            return;
        }
        $pages = (int) ceil($total / Log::PER_PAGE);
        $page = min(max(1, absint(Admin::query('blocked'))), $pages);
        Fields::card_open(
            __('Blocked addresses', 's-edv-mail'),
            __('A mail service has reported that these addresses do not exist. They get no more emails until you release them. Password emails still go out.', 's-edv-mail'),
            id: 's-edv-mail-blocked'
        );
        ?>
        <table class="widefat striped">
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
                    <td><?php echo esc_html(Admin::time($row['created_at'])); ?></td>
                    <td><?php echo esc_html($row['reason'] !== '' ? $row['reason'] : __('Undeliverable according to the mail service', 's-edv-mail')); ?></td>
                    <td>
                        <?php
                        Fields::form_open('s_edv_mail_release', 's_edv_mail_release', ['blocked' => $row['id']]);
                        submit_button(__('Release', 's-edv-mail'), 'secondary small', 'submit', false);
                        echo '</form>';
                        ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($pages > 1) : ?>
            <div class="s-edv-mail-pages">
                <?php if ($page > 1) : ?>
                    <a class="button" href="<?php echo esc_url(Admin::url(Admin::LOG, ['blocked' => $page - 1]) . '#s-edv-mail-blocked'); ?>"><?php esc_html_e('Previous', 's-edv-mail'); ?></a>
                <?php endif; ?>
                <span><?php /* translators: 1: current page, 2: number of pages. */ echo esc_html(sprintf(__('Page %1$d of %2$d', 's-edv-mail'), $page, $pages)); ?></span>
                <?php if ($page < $pages) : ?>
                    <a class="button" href="<?php echo esc_url(Admin::url(Admin::LOG, ['blocked' => $page + 1]) . '#s-edv-mail-blocked'); ?>"><?php esc_html_e('Next', 's-edv-mail'); ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php
        Fields::card_close();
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
     * Shows one log entry with its data, the explanation of a failure and the archived content.
     */
    private static function entry(int $id): void
    {
        echo '<p><a href="' . esc_url(Admin::url(Admin::LOG)) . '">&larr; ' . esc_html__('Back to the email log', 's-edv-mail') . '</a></p>';
        $entry = Log::entry($id);
        if (!$entry) {
            echo '<section class="s-edv-mail-card"><p>' . esc_html__('The log entry has expired or does not exist.', 's-edv-mail') . '</p></section>';
            return;
        }
        $data = Log::details($entry);
        $private = Vault::open((string) ($data['sealed'] ?? ''));
        $files = array_merge((array) ($private['attachments'] ?? []), (array) ($private['embeds'] ?? []));
        $names = implode(', ', array_column($files, 'name'));
        $count = is_array($data['attachments'] ?? 0) ? count($data['attachments']) : (int) ($data['attachments'] ?? 0);
        $connections = Connections::choices();
        $connection = (string) ($data['connection'] ?? '');
        $rows = [
            __('Time', 's-edv-mail') => Admin::time(Log::sent_time($entry)),
            __('Created', 's-edv-mail') => Log::created_earlier($entry) !== '' ? Admin::time($entry['created_at']) : '',
            __('Status', 's-edv-mail') => Log::status_label($entry['failure']),
            __('Delivery feedback', 's-edv-mail') => Delivery::state_label(Delivery::state($id)),
            __('Sent by', 's-edv-mail') => (string) ($data['source'] ?? ''),
            __('Connection', 's-edv-mail') => ($connections[$connection] ?? $connection) . self::route_reason($data),
            __('Sender', 's-edv-mail') => (string) ($data['from'] ?? ''),
            __('Recipients', 's-edv-mail') => implode(', ', (array) ($data['to'] ?? [])),
            'Cc' => implode(', ', (array) ($data['cc'] ?? [])),
            'Bcc' => implode(', ', (array) ($data['bcc'] ?? [])),
            __('Left out, blocked', 's-edv-mail') => implode(', ', (array) ($data['blocked'] ?? [])),
            __('Reply to', 's-edv-mail') => implode(', ', (array) ($data['reply_to'] ?? [])),
            __('Attachments', 's-edv-mail') => $names !== '' ? $names : ($count > 0 ? number_format_i18n($count) : ''),
        ];
        Fields::card_open($entry['subject'] !== '' ? $entry['subject'] : __('(no subject)', 's-edv-mail'));
        ?>
        <table class="s-edv-mail-meta"><tbody>
            <?php foreach (array_filter($rows, static fn(string $value): bool => $value !== '') as $label => $value) : ?>
                <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
        Fields::card_close();

        if ($entry['failure'] !== '') {
            $problem = (array) ($data['problem'] ?? []);
            $help = Guidance::explain($entry['failure'], $problem) + ['technical' => Guidance::technical($problem)];
            Fields::card_open(__('What happened', 's-edv-mail'), help: 'failure');
            if (!empty($data['resent']['at'])) {
                $text = ($data['resent']['result'] ?? '') === 'queued'
                    /* translators: %s: date and time. */
                    ? __('This email was put in the queue again on %s. Its result stands in a new entry of the email log. This entry shows the earlier attempt.', 's-edv-mail')
                    /* translators: %s: date and time. */
                    : __('This email was sent again on %s and accepted. This entry shows the earlier attempt.', 's-edv-mail');
                echo '<p class="s-edv-mail-next">' . esc_html(sprintf($text, Admin::time((string) $data['resent']['at']))) . '</p>';
                $help['steps'] = [];
            }
            Admin::help($help);
            Fields::card_close();
        }
        if (!empty($data['fallback']) && !empty($data['first_problem'])) {
            $problem = (array) $data['first_problem'];
            Fields::card_open(__('Why the backup connection was used', 's-edv-mail'));
            Admin::help(($entry['failure'] === '' ? Guidance::replaced($problem) : Guidance::explain((string) ($problem['failure'] ?? ''), $problem)) + ['technical' => Guidance::technical($problem)]);
            Fields::card_close();
        }

        Fields::card_open(__('Message', 's-edv-mail'));
        if (($data['sealed'] ?? '') !== '' && $private === null) {
            echo '<p>' . esc_html__('The content cannot be read with the current encryption key.', 's-edv-mail') . '</p>';
        } elseif (empty($data['body_saved'])) {
            echo '<p>' . esc_html(match ($data['body_skipped'] ?? '') {
                'sensitive' => __('The content of this email is never archived, because it can contain sign-in links or keys.', 's-edv-mail'),
                'filter' => __('Another plugin or the operator of this website keeps the content of this email out of the archive.', 's-edv-mail'),
                'queue' => __('The queue has removed the content of this email. The log has no copy of it.', 's-edv-mail'),
                'storage' => __('The content of this email could not be stored, because it was too large or the encryption key is not valid.', 's-edv-mail'),
                default => __('The content of this email was not archived. You can turn on the archive in the options.', 's-edv-mail'),
            }) . '</p>';
        } else {
            $message = (string) ($private['message'] ?? '');
            if (!empty($data['body_truncated'])) {
                echo '<p>' . esc_html__('The archived content was shortened to 256 KB.', 's-edv-mail') . '</p>';
            }
            if (Payload::is_html($private)) {
                // The preview runs in a sandbox without scripts and forms, and its policy loads nothing from other servers.
                // A <link>, <meta> or nested <iframe> could still open a connection to a server in advance, so the preview turns them
                // into unknown elements.
                // esc_textarea() also encodes entities that are already in the email, so text the email shows as text stays text in the preview.
                printf(
                    '<iframe class="s-edv-mail-preview" sandbox="" referrerpolicy="no-referrer" title="%s" srcdoc="%s"></iframe>',
                    esc_attr__('Preview of the email', 's-edv-mail'),
                    esc_textarea('<meta http-equiv="Content-Security-Policy" content="' . self::PREVIEW_POLICY . '"><meta http-equiv="x-dns-prefetch-control" content="off">'
                        . preg_replace('/<(?=(?:link|meta|iframe)\b)/i', '<x-', $message))
                );
                if (!empty($private['replayable'])) {
                    echo '<p class="s-edv-mail-print-hint">' . esc_html__('A long email can be cut off here. The complete email is in the EML file.', 's-edv-mail') . '</p>';
                }
                echo '<details><summary>' . esc_html__('Show source text', 's-edv-mail') . '</summary><pre class="s-edv-mail-source">' . esc_textarea($message) . '</pre></details>';
            } else {
                echo '<pre class="s-edv-mail-source">' . esc_textarea($message) . '</pre>';
            }
        }
        Fields::card_close();

        Fields::card_open(__('Actions', 's-edv-mail'));
        echo '<div class="s-edv-mail-actions">';
        foreach ($files as $index => $file) {
            /* translators: %s: file name. */
            self::action($id, 'download', sprintf(__('Download %s', 's-edv-mail'), (string) $file['name']), ['file' => $index]);
        }
        if (!empty($private['replayable'])) {
            self::action($id, 'resend', __('Send again to the original recipients', 's-edv-mail'));
            self::action($id, 'eml', __('Download as EML file', 's-edv-mail'));
        }
        self::action($id, 'delete', __('Delete log entry', 's-edv-mail'), [], __('Delete this log entry with its archived content permanently?', 's-edv-mail'));
        echo '<button class="button" type="button" id="s-edv-mail-print">' . esc_html__('Print', 's-edv-mail') . '</button>';
        echo '</div>';
        if (!empty($private['replayable']) && Settings::get()['allow_forward']) {
            Fields::form_open('s_edv_mail_entry', 's-edv-mail-entry-' . $id . '-forward', ['entry' => $id, 'operation' => 'forward']);
            ?>
                <label for="s-edv-mail-forward"><?php esc_html_e('Send a copy to another address', 's-edv-mail'); ?></label>
                <input type="email" class="regular-text" id="s-edv-mail-forward" name="forward_to" required>
                <?php submit_button(__('Send copy', 's-edv-mail'), 'secondary', 'submit', false); ?>
                <p class="description"><?php esc_html_e('The copy does not go to the former Cc, Bcc or reply addresses.', 's-edv-mail'); ?></p>
            </form>
            <?php
        }
        Fields::card_close();
    }

    /**
     * Prints a button for one operation on a log entry. Its nonce only fits this entry and this operation. $confirm is the
     * question the script asks before.
     */
    private static function action(int $id, string $operation, string $label, array $hidden = [], string $confirm = ''): void
    {
        Fields::form_open('s_edv_mail_entry', 's-edv-mail-entry-' . $id . '-' . $operation, ['entry' => $id, 'operation' => $operation] + $hidden);
        submit_button($label, 'secondary', 'submit', false, $confirm !== '' ? ['data-confirm' => $confirm] : []);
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
            /* translators: %s: number of emails. */
            echo esc_html(sprintf(_n('%s email waits in the queue.', '%s emails wait in the queue.', $waiting, 's-edv-mail'), number_format_i18n($waiting)));
            ?>
            <a href="<?php echo esc_url(Admin::url(Admin::REPORTS)); ?>"><?php esc_html_e('Show the queue', 's-edv-mail'); ?></a>
        </p></div>
        <?php
    }

    /**
     * Screen “Reports”: totals, emails per day, opens and clicks, and the state of the queue.
     */
    public static function reports(): void
    {
        $retention = Settings::retention();
        $days = absint(Admin::query('days'));
        $days = in_array($days, [7, 30, $retention], true) && $days <= $retention ? $days : min(30, $retention);
        $totals = Reports::totals($days);
        $series = Reports::daily($days);
        $queue = Queue::counts();
        ?>
        <p class="s-edv-mail-periods">
            <?php foreach (array_unique(array_filter([7, 30, $retention], static fn(int $choice): bool => $choice <= $retention)) as $choice) : ?>
                <a class="button <?php echo $choice === $days ? 'button-primary' : ''; ?>"<?php echo $choice === $days ? ' aria-current="true"' : ''; ?> href="<?php echo esc_url(Admin::url(Admin::REPORTS, ['days' => $choice])); ?>"><?php /* translators: %d: number of days. */ echo esc_html(sprintf(__('%d days', 's-edv-mail'), $choice)); ?></a>
            <?php endforeach; ?>
        </p>
        <div class="s-edv-mail-tiles">
            <?php
            foreach ([
                'attempts' => __('Emails', 's-edv-mail'),
                'accepted' => __('Accepted', 's-edv-mail'),
                'failed' => __('Failed', 's-edv-mail'),
                'delivered' => __('Delivery confirmed', 's-edv-mail'),
                'bounced' => __('Undeliverable', 's-edv-mail'),
            ] as $key => $label) :
                ?>
                <div class="s-edv-mail-tile <?php echo in_array($key, ['failed', 'bounced'], true) && $totals[$key] > 0 ? 'is-bad' : ''; ?>">
                    <strong><?php echo esc_html(number_format_i18n($totals[$key])); ?></strong>
                    <span><?php echo esc_html($label); ?></span>
                </div>
            <?php endforeach; ?>
            <?php foreach (Reports::others($totals) as $label => $number) : ?>
                <div class="s-edv-mail-tile">
                    <strong><?php echo esc_html(number_format_i18n($number)); ?></strong>
                    <span><?php echo esc_html($label); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="description s-edv-mail-numbers-note">
            <?php esc_html_e('“Delivery confirmed” and “Undeliverable” only count when a mail service reports back, see “Delivery feedback” in the options. 0 is normal without it.', 's-edv-mail'); ?>
            <?php esc_html_e('Emails whose personal data was erased still count here. Only their time and result are left, no address and no subject.', 's-edv-mail'); ?>
        </p>
        <?php
        Fields::card_open(__('Emails per day', 's-edv-mail'), __('Days in UTC. Dark bars are accepted emails, red bars are failed ones.', 's-edv-mail'));
        self::chart($series);
        Fields::card_close();

        if ($totals['measured'] > 0) {
            Fields::card_open(__('Opens and clicks', 's-edv-mail'), __('Only emails that were cleared for measuring with the consent of the recipient.', 's-edv-mail'));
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
                        <td><?php echo esc_html($campaign['subject']); ?></td>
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

        Fields::card_open(__('Queue', 's-edv-mail'), __('Emails that wait for the background task or for the next window of the send limit.', 's-edv-mail'));
        ?>
        <div class="s-edv-mail-tiles">
            <?php foreach (Queue::states() as $state => $label) : ?>
                <div class="s-edv-mail-tile">
                    <strong><?php echo esc_html(number_format_i18n($queue[$state] ?? 0)); ?></strong>
                    <span><?php echo esc_html($label); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        Fields::card_close();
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
                $accepted = round($day['accepted'] / $scale * ($height - 10), 2);
                $failed = round($day['failed'] / $scale * ($height - 10), 2);
                /* translators: 1: date, 2: accepted emails, 3: failed emails. */
                $title = sprintf(__('%1$s: %2$d accepted, %3$d failed', 's-edv-mail'), Admin::day($day['day']), $day['accepted'], $day['failed']);
                ?>
                <g>
                    <title><?php echo esc_html($title); ?></title>
                    <rect class="s-edv-mail-bar" x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) ($height - $accepted)); ?>" width="<?php echo esc_attr((string) round($bar, 2)); ?>" height="<?php echo esc_attr((string) $accepted); ?>"></rect>
                    <rect class="s-edv-mail-bar is-bad" x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) ($height - $accepted - $failed)); ?>" width="<?php echo esc_attr((string) round($bar, 2)); ?>" height="<?php echo esc_attr((string) $failed); ?>"></rect>
                </g>
            <?php endforeach; ?>
        </svg>
        <div class="s-edv-mail-chart-range">
            <span><?php echo esc_html(Admin::day($series[0]['day'])); ?></span>
            <span><?php /* translators: %s: highest number of emails on one day. */ echo esc_html(sprintf(__('Peak: %s per day', 's-edv-mail'), number_format_i18n($peak))); ?></span>
            <span><?php echo esc_html(Admin::day($series[$count - 1]['day'])); ?></span>
        </div>
        <table class="screen-reader-text">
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
        </table>
        <?php
    }
}
