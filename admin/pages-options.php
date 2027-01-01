<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Screens for alert channels, general options and the network defaults.
 */
final class OptionsPage
{
    /**
     * The alert channels besides the email, in the order of the screen.
     */
    private const MORE_CHANNELS = ['slack', 'teams', 'discord', 'telegram', 'webhook', 'sms'];

    /**
     * Screen “Alerts”: who is told, the alert by email, the weekly report and the other channels. One button saves all of them.
     */
    public static function alerts(): void
    {
        self::told();
        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'alerts']);
        self::alert_email();
        self::weekly_report();
        self::more_channels();
        submit_button(__('Save alerts', 's-edv-mail'));
        echo '</form>';
    }

    /**
     * State of an alert channel: ready, incomplete if something is saved but no alert can go out, or an empty string.
     */
    private static function channel_state(string $name): string
    {
        if (isset(Alerts::channels()[$name]) && ($name !== 'email' || Alerts::connection_problem() === '')) {
            return 'ready';
        }
        // The connection of the alert email is saved even without an address.
        $saved = array_diff_key((array) (Alerts::stored()[$name] ?? []), ['connection' => '']);
        return implode('', $saved) !== '' ? 'incomplete' : '';
    }

    /**
     * Prints the card with everyone who gets alerts, each with the latest alert and a button for a test.
     */
    private static function told(): void
    {
        $names = array_filter(
            array_keys(Alerts::labels()),
            static fn(string $name): bool => self::channel_state($name) !== '',
        );
        Fields::card_open(__('Who is told', 's-edv-mail'));
        if ($names === []) {
            echo '<p class="s-edv-mail-next">' .
                esc_html__('Nobody is told yet when an email fails. Enter an address below.', 's-edv-mail') .
                '</p>';
            Fields::card_close();
            return;
        }
        ?>
        <table class="widefat s-edv-mail-channels">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Channel', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Last alert', 's-edv-mail'); ?></th>
                <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Test', 's-edv-mail'); ?></span></th>
            </tr></thead>
            <tbody>
                <?php
                foreach ($names as $name) {
                    self::told_row($name);
                }
                ?>
            </tbody>
        </table>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the row of an alert channel. An incomplete one has a button to the place where it is completed.
     */
    private static function told_row(string $name): void
    {
        ?>
        <tr>
            <td><strong id="<?php echo esc_attr('s-edv-mail-told-' . $name); ?>"><?php echo esc_html(Alerts::labels()[$name]); ?></strong><br><?php echo esc_html(self::target($name)); ?></td>
            <?php if (self::channel_state($name) === 'ready') : ?>
                <td><?php echo esc_html(Alerts::last($name)); ?></td>
                <td>
                    <?php
                    Fields::form_open('s_edv_mail_test_alert', 's_edv_mail_test_alert', ['channel' => $name]);
                    submit_button(__('Send test alert', 's-edv-mail'), 'secondary s-edv-mail-open', 'test_' . $name, false, [
                    'aria-describedby' => 's-edv-mail-told-' . $name,
                    ]);
                    echo '</form>';
                    ?>
                </td>
            <?php else : ?>
                <td><span class="s-edv-mail-badge is-bad"><?php esc_html_e('Incomplete', 's-edv-mail'); ?></span></td>
                <td><?php
                [$url, $label] = match (true) {
                    $name !== 'email' => ['#s-edv-mail-channel-' . $name, __('Add what is missing', 's-edv-mail')],
                    Alerts::connection_problem() !== '' => ['#s-edv-mail-s_edv_mail-email_connection', __('Choose another connection', 's-edv-mail')],
                    default => Admin::place('setup'),
                };
                echo '<a class="button s-edv-mail-open" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    ?></td>
            <?php endif; ?>
        </tr>
        <?php
    }

    /**
     * Who gets the alerts of a channel. The address of a webhook is a secret, so it is not shown.
     */
    private static function target(string $name): string
    {
        $channel = (array) (Alerts::config()[$name] ?? []);
        return match ($name) {
            'email', 'sms' => (string) ($channel['to'] ?? ''),
            'telegram' => (string) ($channel['chat'] ?? ''),
            default => __('Webhook address saved encrypted', 's-edv-mail'),
        };
    }

    /**
     * Prints the card for the alert by email. The connection for it can only be chosen where there is a second one.
     */
    private static function alert_email(): void
    {
        $email = (array) (Alerts::stored()['email'] ?? []);
        $connection = (string) ($email['connection'] ?? Connections::PRIMARY);
        // A deleted connection stays visible, so saving the form does not silently choose another one.
        $choices = Connections::choices() + [
            /* translators: %s: name of a connection. */
            $connection => sprintf(__('%s (no longer available)', 's-edv-mail'), $connection),
        ];
        Fields::card_open(
            __('Alert by email', 's-edv-mail'),
            __('You get a message when emails fail, when the backup connection had to step in or when a mail service reports that an email could not be delivered.', 's-edv-mail'),
            help: 'alerts',
        );
        if (count($choices) === 1) {
            echo '<input type="hidden" name="s_edv_mail[email_connection]" value="' . esc_attr($connection) . '">';
        }
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[email_to]', __('Send alerts to', 's-edv-mail'), $email['to'] ?? '', ['type' => 'email']);
            if (count($choices) > 1) {
                Fields::select('s_edv_mail[email_connection]', __('Send through', 's-edv-mail'), $choices, $connection, [
                    'description' => match (true) {
                        $connection === Connections::PRIMARY => __('The alert goes through the main connection. If that fails and a backup connection is set, the backup connection steps in. Choose another connection to send alerts a different way.', 's-edv-mail'),
                        isset(Connections::labels()[$connection]) => __('The alert does not use the main connection, so it can still go out when the main server is down.', 's-edv-mail'),
                        default => '',
                    },
                ]);
            }
            ?>
        </tbody></table>
        <?php
        if (Transport::active() && GuidePage::alert_needs_main()) {
            echo '<p class="s-edv-mail-next">' .
                esc_html__('If the mail server itself has a problem, this message does not arrive either. WordPress then shows the problem in the dashboard after you sign in.', 's-edv-mail') .
                ' <a href="' .
                esc_url(GuidePage::step_url(Admin::OVERVIEW, 'backup')) .
                '">' .
                esc_html__('Set up a backup connection', 's-edv-mail') .
                '</a></p>';
        }
        Fields::card_close();
    }

    /**
     * Prints the card for the weekly report.
     */
    private static function weekly_report(): void
    {
        Fields::card_open(__('Weekly report', 's-edv-mail'));
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[summary_to]', __('Send the report to', 's-edv-mail'), Settings::get()['summary_to'], [
            'type' => 'email',
            'description' => __('Every Monday: accepted, failed and undeliverable emails of the last seven days. Leave empty to turn it off.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the channels besides the email. The simple view gathers them in one folded card, which opens once one is used.
     */
    private static function more_channels(): void
    {
        $states = array_map([self::class, 'channel_state'], array_combine(self::MORE_CHANNELS, self::MORE_CHANNELS));
        $used = array_filter($states);
        if (View::simple()) {
            $incomplete = in_array('incomplete', $used, true);
            Fields::fold_open(
                __('Also by chat, Telegram or SMS', 's-edv-mail'),
                '',
                '',
                $used !== [],
                match (true) {
                    $incomplete => __('Incomplete', 's-edv-mail'),
                    $used !== [] => implode(', ', array_intersect_key(Alerts::labels(), $used)),
                    default => __('Not set up yet', 's-edv-mail'),
                },
                '',
                $incomplete,
            );
        }
        foreach ($states as $name => $state) {
            self::channel($name, $state);
        }
        if (View::simple()) {
            Fields::fold_close();
        }
    }

    /**
     * Prints a channel besides the email with its state and fields: a folded card, in the simple view a line of the card around
     * all channels.
     */
    private static function channel(string $name, string $state): void
    {
        [$intro, $help] = match ($name) {
            'telegram' => [
                __('Needs your own bot from BotFather. Start a chat with the bot or add it to the group first, otherwise Telegram does not deliver its messages.', 's-edv-mail'),
                'telegram',
            ],
            'webhook' => [
                __('Receives a JSON document with event, website, number of events, categories, log numbers and a link to the log.', 's-edv-mail'),
                'chat',
            ],
            'sms' => [
                __('Needs your own Twilio account. Phone numbers in international format, for example +491234567890.', 's-edv-mail'),
                'sms',
            ],
            default => [
                __('Paste the incoming webhook address of the channel. Addresses are stored encrypted and are not shown again.', 's-edv-mail'),
                'chat',
            ],
        };
        $title = Alerts::labels()[$name];
        $id = 's-edv-mail-channel-' . $name;
        $incomplete = $state === 'incomplete';
        $label = match ($state) {
            'ready' => __('On', 's-edv-mail'),
            'incomplete' => __('Incomplete', 's-edv-mail'),
            default => __('Not set up yet', 's-edv-mail'),
        };
        if (View::simple()) {
            ?>
            <details class="s-edv-mail-row" id="<?php echo esc_attr($id); ?>"<?php echo $incomplete ? ' open' : ''; ?>>
                <summary><?php echo esc_html($title); ?> <span class="s-edv-mail-state<?php echo $incomplete ? ' is-bad' : ''; ?>"><?php echo esc_html($label); ?></span></summary>
                <p class="s-edv-mail-intro"><?php echo esc_html($intro); ?><?php Help::button($help); ?></p>
            <?php
        } else {
            Fields::fold_open($title, $intro, $help, $incomplete, $label, $id, $incomplete);
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        self::channel_fields($name, (array) (Alerts::stored()[$name] ?? ''));
        echo '</tbody></table>';
        Fields::fold_close();
    }

    /**
     * Prints the fields of a channel besides the email. $stored is what is saved for it, for a chat only its address.
     */
    private static function channel_fields(string $name, array $stored): void
    {
        $saved = static fn(string $key): bool => ($stored[$key] ?? '') !== '';
        switch ($name) {
            case 'telegram':
                Fields::secret('s_edv_mail[telegram_token]', __('Bot token', 's-edv-mail'), $stored['token'] ?? '', [
                    'remove' => 's_edv_mail[telegram_remove]',
                    'description' => $saved('token') ? __('“Remove” also deletes the chat ID.', 's-edv-mail') : '',
                ]);
                Fields::text('s_edv_mail[telegram_chat]', __('Chat ID', 's-edv-mail'), $stored['chat'] ?? '', [
                    'description' => __('Number of the chat or group, or the public name of a channel such as @mychannel.', 's-edv-mail'),
                ]);
                break;
            case 'webhook':
                Fields::secret('s_edv_mail[webhook_url]', __('Your own webhook address', 's-edv-mail'), $stored['url'] ?? '', [
                    'remove' => 's_edv_mail[webhook_remove]',
                ]);
                Fields::secret('s_edv_mail[webhook_token]', __('Webhook bearer token', 's-edv-mail'), $stored['token'] ?? '', [
                    'remove' => 's_edv_mail[webhook_token_remove]',
                    'description' => __('Optional. Sent in the Authorization header to your own webhook.', 's-edv-mail'),
                ]);
                break;
            case 'sms':
                Fields::text('s_edv_mail[sms_account]', __('Account SID', 's-edv-mail'), $stored['account'] ?? '');
                Fields::secret('s_edv_mail[sms_token]', __('Auth token', 's-edv-mail'), $stored['token'] ?? '', [
                    'remove' => 's_edv_mail[sms_remove]',
                    'description' => $saved('token')
                        ? __('“Remove” also deletes the account SID and both numbers.', 's-edv-mail')
                        : '',
                ]);
                Fields::text('s_edv_mail[sms_from]', __('Sender number', 's-edv-mail'), $stored['from'] ?? '');
                Fields::text('s_edv_mail[sms_to]', __('Recipient number', 's-edv-mail'), $stored['to'] ?? '');
                break;
            default:
                Fields::secret(
                    's_edv_mail[' . $name . '_url]',
                    /* translators: %s: name of the chat service. */
                    sprintf(__('%s webhook address', 's-edv-mail'), Alerts::labels()[$name]),
                    implode('', $stored),
                    ['remove' => 's_edv_mail[' . $name . '_remove]'],
                );
        }
    }

    /**
     * Screen “Options”: first what one button saves, the log and the archive open and the rest folded with its state, then the
     * tools with buttons of their own.
     */
    public static function options(): void
    {
        $settings = Settings::get();
        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'options']);
        self::archive($settings);
        self::notifications($settings);
        self::limit($settings);
        self::measuring($settings);
        self::mainwp($settings);
        submit_button(__('Save settings', 's-edv-mail'));
        echo '</form><h2 class="s-edv-mail-group">' . esc_html__('Tools', 's-edv-mail') . '</h2>';
        self::transfer();
        if (!View::simple()) {
            self::site_copy();
            self::delivery();
        }
    }

    /**
     * Prints the card that decides what the email log stores and for how long.
     */
    private static function archive(array $settings): void
    {
        $retention = [];
        foreach (Settings::RETENTION as $days) {
            /* translators: %d: number of days. */
            $retention[$days] = sprintf(__('%d days', 's-edv-mail'), $days);
        }
        Fields::card_open(
            __('Email log and archive', 's-edv-mail'),
            __('Sets what is stored and for how long. The message text and the attachments are stored encrypted.', 's-edv-mail'),
            help: 'archive',
        );
        $shorter = absint(Admin::query('shorten'));
        $lost = isset($retention[$shorter]) ? Queue::lost_with($shorter) : 0;
        ?>
        <input type="hidden" name="s_edv_mail[retention_confirmed]" value="">
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::select(
                's_edv_mail[retention]',
                __('Keep entries for', 's-edv-mail'),
                $retention,
                $lost > 0 ? $shorter : $settings['retention'],
                [
                'description' => __('Older entries are deleted automatically, including archived content and measuring data. An email that still waits in the queue at that time is deleted too and is not sent.', 's-edv-mail'),
                ],
            );
            if ($lost > 0) {
                Fields::checkbox('s_edv_mail[retention_confirmed]', __('Queue', 's-edv-mail'), self::delete_waiting($lost), false, [
                    'value' => (string) $lost,
                ]);
            }
            Fields::checkbox(
                's_edv_mail[store_body]',
                __('Content', 's-edv-mail'),
                __('Archive the message text (up to 256 KB per email)', 's-edv-mail'),
                (bool) $settings['store_body'],
                [
                'description' => __('Needed to view, send again or export an email. WordPress emails with reset links, confirmation links or sign-in details are never archived. Turning the archive off only affects new emails: copies stored before stay until you delete them or their storage time ends.', 's-edv-mail'),
                ],
            );
            Fields::checkbox(
                's_edv_mail[store_files]',
                __('Attachments', 's-edv-mail'),
                __('Archive attachments (up to 1.5 MB per email)', 's-edv-mail'),
                (bool) $settings['store_files'],
            );
            Fields::checkbox(
                's_edv_mail[keep_failed]',
                __('Failed emails', 's-edv-mail'),
                __('Keep the content of failed emails, even if the archive is off', 's-edv-mail'),
                (bool) $settings['keep_failed'],
                [
                'always' => true,
                'description' => __('Text and attachments are stored encrypted, so the email can be sent again. Once that has worked, this copy is deleted.', 's-edv-mail'),
                ],
            );
            ?>
        </tbody></table>
        <?php
        self::log_details($settings);
        Fields::card_close();
    }

    /**
     * Text of the box that confirms the loss of waiting emails, for a shorter storage time and for an import.
     */
    private static function delete_waiting(int $lost): string
    {
        return sprintf(
            /* translators: %s: number of emails. */
            _n('Delete %s waiting email without sending it', 'Delete %s waiting emails without sending them', $lost, 's-edv-mail'),
            number_format_i18n($lost),
        );
    }

    /**
     * Prints the folded line with what few websites change about the log.
     */
    private static function log_details(array $settings): void
    {
        $state =
            ($settings['hide_subject']
                ? __('Subject is not stored', 's-edv-mail')
                : __('Subject is stored', 's-edv-mail')) .
            ' · ' .
            ($settings['allow_forward']
                ? __('Forwarding allowed', 's-edv-mail')
                : __('No forwarding', 's-edv-mail'));
        ?>
        <details class="s-edv-mail-row">
            <summary><?php esc_html_e('More about the log', 's-edv-mail'); ?> <span class="s-edv-mail-state"><?php echo esc_html($state); ?></span></summary>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::checkbox(
                    's_edv_mail[hide_subject]',
                    __('Subject', 's-edv-mail'),
                    __('Do not store the subject of new emails', 's-edv-mail'),
                    (bool) $settings['hide_subject'],
                    [
                    'description' => __('The log then only shows time, addresses and result. An archived email still contains its subject.', 's-edv-mail'),
                    ],
                );
                Fields::checkbox(
                    's_edv_mail[allow_forward]',
                    __('Forwarding', 's-edv-mail'),
                    __('Allow sending an archived email to another address', 's-edv-mail'),
                    (bool) $settings['allow_forward'],
                );
                Fields::note(
                    __('Personal data', 's-edv-mail'),
                    __('To export or erase the entries of one person, use “Export Personal Data” and “Erase Personal Data” under Tools in WordPress.', 's-edv-mail'),
                );
                ?>
            </tbody></table>
        </details>
        <?php
    }

    /**
     * Prints the card that turns off emails WordPress sends on its own.
     */
    private static function notifications(array $settings): void
    {
        $off = count(array_filter(array_intersect_key($settings, array_flip(Settings::MUTED))));
        Fields::fold_open(
            __('WordPress notifications', 's-edv-mail'),
            __('Turn off emails that WordPress sends on its own.', 's-edv-mail'),
            '',
            false,
            $off > 0
            /* translators: 1: number of notifications that are turned off, 2: number of all notifications. */
                ? sprintf(__('%1$d of %2$d turned off', 's-edv-mail'), $off, count(Settings::MUTED))
                : __('All on', 's-edv-mail'),
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox(
                's_edv_mail[mute_comment_author]',
                __('Comments', 's-edv-mail'),
                __('No email to the author about new comments', 's-edv-mail'),
                (bool) $settings['mute_comment_author'],
            );
            Fields::checkbox(
                's_edv_mail[mute_comment_moderator]',
                '',
                __('No email about comments that wait for moderation', 's-edv-mail'),
                (bool) $settings['mute_comment_moderator'],
            );
            Fields::checkbox(
                's_edv_mail[mute_new_user_admin]',
                __('Users', 's-edv-mail'),
                __('No email to the administrator about new user accounts', 's-edv-mail'),
                (bool) $settings['mute_new_user_admin'],
            );
            Fields::checkbox(
                's_edv_mail[mute_password_change]',
                '',
                __('No email to the administrator when a user has set a new password', 's-edv-mail'),
                (bool) $settings['mute_password_change'],
                [
                'description' => __('Password emails and security notices to the users themselves cannot be turned off.', 's-edv-mail'),
                ],
            );
            Fields::checkbox(
                's_edv_mail[mute_core_updates]',
                __('Updates', 's-edv-mail'),
                __('No email after a successful automatic WordPress update', 's-edv-mail'),
                (bool) $settings['mute_core_updates'],
            );
            Fields::checkbox(
                's_edv_mail[mute_plugin_updates]',
                '',
                __('No email after successful automatic plugin updates', 's-edv-mail'),
                (bool) $settings['mute_plugin_updates'],
            );
            Fields::checkbox(
                's_edv_mail[mute_theme_updates]',
                '',
                __('No email after successful automatic theme updates', 's-edv-mail'),
                (bool) $settings['mute_theme_updates'],
                [
                'description' => __('Failed updates are always reported.', 's-edv-mail'),
                ],
            );
            ?>
        </tbody></table>
        <?php
        Fields::fold_close();
    }

    /**
     * Opens a part of the form that experts always see and the simple view while it is in use. The caller closes the element.
     */
    private static function part_open(bool $in_use): void
    {
        if ($in_use) {
            echo '<div>';
            return;
        }
        View::expert_open();
    }

    /**
     * Prints the card for the queue and the send limit. The simple view shows it while one of them is used.
     */
    private static function limit(array $settings): void
    {
        $limited = (int) $settings['rate'] > 0;
        $warning = Queue::retention_warning();
        $limit = $limited
            ? sprintf(
                /* translators: 1: number of emails, 2: period, for example “hour”. */
                __('%1$s per %2$s', 's-edv-mail'),
                number_format_i18n((int) $settings['rate']),
                Queue::periods()[$settings['rate_period']] ?? '',
            )
            : __('no limit', 's-edv-mail');
        self::part_open($settings['queue'] || $limited);
        Fields::fold_open(
            __('Queue and send limit', 's-edv-mail'),
            __('Both need a working WordPress cron. A system cron that runs every minute is recommended.', 's-edv-mail'),
            'queue',
            $warning !== '',
            ($settings['queue'] ? __('On', 's-edv-mail') : __('Off', 's-edv-mail')) . ' · ' . $limit,
            's-edv-mail-limit',
            $warning !== '',
        );
        LogPage::waiting();
        // While sending is on, every screen says it at the top.
        if ($warning !== '' && !Transport::active()) {
            echo '<p class="s-edv-mail-next is-warn">' . esc_html($warning) . '</p>';
        }
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox(
                's_edv_mail[queue]',
                __('Queue', 's-edv-mail'),
                __('Send emails in the background instead of during the page request', 's-edv-mail'),
                (bool) $settings['queue'],
                [
                'description' =>
                __('WordPress emails with reset links, confirmation links and sign-in details are always sent immediately.', 's-edv-mail') .
                ' ' .
                __('They, test emails and the weekly report do not count towards the send limit.', 's-edv-mail'),
                ],
            );
            Fields::text('s_edv_mail[rate]', __('Send limit', 's-edv-mail'), $settings['rate'], [
            'type' => 'number',
            'class' => 'small-text',
            'min' => 0,
            'max' => Settings::MAX_RATE,
            'description' =>
            __('Highest number of emails per period. 0 means no limit. Emails above the limit wait encrypted in the queue until the next period begins, even when the queue above is off.', 's-edv-mail') .
            ' ' .
            sprintf(
            /* translators: %s: number of emails. */
                __('At most %s emails of one plugin or theme can wait. Further ones are not sent, so use a newsletter service for large newsletters.', 's-edv-mail'),
                number_format_i18n(Queue::source_limit()),
            ),
            ]);
            Fields::select('s_edv_mail[rate_period]', __('Period', 's-edv-mail'), Queue::periods(), $settings['rate_period']);
            ?>
        </tbody></table>
        <?php
        Fields::fold_close();
        echo '</div>';
    }

    /**
     * Prints the card that allows measuring opens and clicks. The simple view shows it while it is on.
     */
    private static function measuring(array $settings): void
    {
        self::part_open((bool) $settings['tracking']);
        Fields::fold_open(
            __('Opens and clicks', 's-edv-mail'),
            __('Off by default. Even when turned on, nothing is measured until another plugin marks an email for measuring and confirms the consent of the recipient.', 's-edv-mail'),
            'tracking',
            false,
            $settings['tracking'] ? __('On', 's-edv-mail') : __('Off', 's-edv-mail'),
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox(
                's_edv_mail[tracking]',
                __('Measuring', 's-edv-mail'),
                __('Allow measuring for emails with confirmed consent', 's-edv-mail'),
                (bool) $settings['tracking'],
                [
                'description' => __('Stores one open signal and one click signal per email, without IP address and without browser data. An open signal does not prove that somebody read the email: mail programs can load images on their own or block them.', 's-edv-mail'),
                ],
            );
            ?>
        </tbody></table>
        <?php
        Fields::fold_close();
        echo '</div>';
    }

    /**
     * Prints the card for the MainWP dashboard, for people who use it. While the access is allowed, it can always be withdrawn
     * here.
     */
    private static function mainwp(array $settings): void
    {
        if (!$settings['mainwp'] && !defined('MAINWP_CHILD_FILE')) {
            return;
        }
        View::expert_open();
        Fields::fold_open(
            __('MainWP', 's-edv-mail'),
            __('For agencies that manage this website with a MainWP dashboard.', 's-edv-mail'),
            '',
            false,
            $settings['mainwp'] ? __('Allowed', 's-edv-mail') : __('Not allowed', 's-edv-mail'),
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox(
                's_edv_mail[mainwp]',
                __('Access', 's-edv-mail'),
                __('Allow the connected MainWP dashboard', 's-edv-mail'),
                (bool) $settings['mainwp'],
                [
                'description' => __('It sees the state and the number of emails, sends a test email to the administrator address, and sets the storage time and the WordPress notifications. It never gets sign-in details, recipients or content.', 's-edv-mail'),
                ],
            );
            ?>
        </tbody></table>
        <?php
        Fields::fold_close();
        echo '</div>';
    }

    /**
     * Prints the card that marks a website as a test copy. A copy that is already known or in question has its buttons in the
     * notice at the top while sending is on.
     */
    private static function site_copy(): void
    {
        $state = SiteCopy::state();
        if ($state === 'copy' || ($state === 'unknown' && Settings::enabled())) {
            return;
        }
        $changed = $state === 'unknown';
        Fields::fold_open(
            __('Test copy', 's-edv-mail'),
            $changed
                ? SiteCopy::text()
                : __('Mail by Schönfelder EDV notices when the address of this website changes and asks whether it is a test copy. If this website already is one, mark it here. Mail by Schönfelder EDV then stops all emails sent through wp_mail(), except test emails and password resets for administrators.', 's-edv-mail'),
            '',
            $changed,
            $changed ? __('Address changed', 's-edv-mail') : __('Live website', 's-edv-mail'),
            '',
            $changed,
        );
        SiteCopy::buttons($state);
        Fields::fold_close();
    }

    /**
     * Prints the card with the two ways of the settings file: out of this website and into it.
     */
    private static function transfer(): void
    {
        Fields::fold_open(
            __('Export and import', 's-edv-mail'),
            __('Takes the settings along to another website: export the file on one website and import it on the other.', 's-edv-mail'),
            'transfer',
            absint(Admin::query('lost')) > 0,
            '',
            's-edv-mail-transfer',
        );
        ?>
        <p class="s-edv-mail-intro"><?php esc_html_e('Deactivating keeps everything. Deleting the plugin removes the settings, the email log and the archived content for good. Export the settings here first.', 's-edv-mail'); ?></p>
        <div class="s-edv-mail-ways">
            <div class="s-edv-mail-way">
                <h3><?php esc_html_e('Export settings', 's-edv-mail'); ?></h3>
                <p><?php esc_html_e('Saves the settings of this website in an encrypted file.', 's-edv-mail'); ?></p>
                <?php self::export_form(); ?>
            </div>
            <div class="s-edv-mail-way">
                <h3><?php esc_html_e('Import settings', 's-edv-mail'); ?></h3>
                <p><?php esc_html_e('Replaces the settings of this website with those from a file.', 's-edv-mail'); ?></p>
                <?php self::import_form(Admin::OPTIONS); ?>
            </div>
        </div>
        <?php
        Fields::fold_close();
    }

    /**
     * Prints the form that downloads the settings file, and what the file contains.
     */
    private static function export_form(): void
    {
        $contents = Transfer::with_secrets()
            ? __('Moves the setup, connections, routing, alert channels and options to another website. The file contains the passwords, keys and webhook addresses saved here and is encrypted with a passphrase you choose. Not part of it: passwords and keys from wp-config.php, connected Google or Microsoft accounts, whether sending is on, the MainWP permission, the access token for delivery feedback, blocked addresses, the test copy mark, the queue and the email log.', 's-edv-mail')
            : __('Moves the setup, connections, routing, alert channels and options to another website. On this website the file contains no passwords, keys or webhook addresses. Enter them again on the other website. The file is encrypted with a passphrase you choose. Not part of it: connected Google or Microsoft accounts, whether sending is on, the MainWP permission, the access token for delivery feedback, blocked addresses, the test copy mark, the queue and the email log.', 's-edv-mail');
        Fields::form_open('s_edv_mail_export', 's_edv_mail_export');
        ?>
            <ol>
                <li>
                    <label for="s-edv-mail-export-passphrase"><?php esc_html_e('Choose a passphrase', 's-edv-mail'); ?></label>
                    <input class="regular-text" id="s-edv-mail-export-passphrase" name="passphrase" type="password" value="" autocomplete="new-password" spellcheck="false" aria-describedby="s-edv-mail-export-hint">
                    <p class="description" id="s-edv-mail-export-hint"><?php /* translators: %d: number of characters. */ echo esc_html(sprintf(__('At least %d characters. Without it the file cannot be opened.', 's-edv-mail'), Transfer::MIN_PASSPHRASE)); ?></p>
                </li>
                <li><?php submit_button(__('Download settings file', 's-edv-mail'), 'primary', 's_edv_mail_export_file', false); ?></li>
            </ol>
        </form>
        <details>
            <summary><?php esc_html_e('What is in the file?', 's-edv-mail'); ?></summary>
            <p><?php echo esc_html($contents); ?></p>
        </details>
        <?php
    }

    /**
     * Prints the form that imports a settings file, and what happens then. $page is the screen it stands on, the options or the
     * setup, which shows what is wrong with a file. The caller puts it into an element with the class s-edv-mail-way.
     */
    public static function import_form(string $page): void
    {
        $lost = absint(Admin::query('lost'));
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="s_edv_mail_import">
            <input type="hidden" name="page" value="<?php echo esc_attr($page); ?>">
            <?php wp_nonce_field('s_edv_mail_import'); ?>
            <ol>
                <li>
                    <label for="s-edv-mail-settings-file"><?php esc_html_e('Choose the settings file', 's-edv-mail'); ?></label>
                    <input id="s-edv-mail-settings-file" name="settings_file" type="file" accept=".json,application/json">
                </li>
                <li>
                    <label for="s-edv-mail-import-passphrase"><?php esc_html_e('Passphrase of the file', 's-edv-mail'); ?></label>
                    <input class="regular-text" id="s-edv-mail-import-passphrase" name="passphrase" type="password" value="" autocomplete="off" spellcheck="false">
                </li>
                <?php if ($lost > 0) : ?>
                    <li><label><input type="checkbox" name="lost" value="<?php echo esc_attr((string) $lost); ?>"> <?php echo esc_html(self::delete_waiting($lost)); ?></label></li>
                <?php endif; ?>
                <li><?php submit_button(__('Import settings', 's-edv-mail'), 'primary', 's_edv_mail_import_file', false, ['data-confirm' => __('Import this file? It replaces the settings, connections and alert channels of this website and turns sending off until you have checked them.', 's-edv-mail')]); ?></li>
            </ol>
        </form>
        <details>
            <summary><?php esc_html_e('What happens during the import?', 's-edv-mail'); ?></summary>
            <p><?php esc_html_e('The import replaces the settings, connections and alert channels of this website and turns sending off until you have checked them. Until then, WordPress sends emails in its own way. A shorter storage time from the file deletes older log entries at once. If this also affects waiting emails, they are only deleted after you have confirmed their number.', 's-edv-mail'); ?></p>
        </details>
        <?php
    }

    /**
     * Prints the card for delivery feedback. A new access token is shown once and deleted right away.
     */
    private static function delivery(): void
    {
        $key = Actions::TOKEN_ONCE . get_current_user_id();
        $token = Vault::unlock((string) get_transient($key));
        if ($token !== '') {
            delete_transient($key);
        }
        $enabled = Delivery::enabled();
        $refused = $enabled && !(is_ssl() && wp_parse_url(Delivery::endpoint(), PHP_URL_SCHEME) === 'https');
        Fields::fold_open(
            __('Delivery feedback', 's-edv-mail'),
            __('For developers: a mail service or mail server can report whether an email was delivered, is delayed or is undeliverable. It sends a POST request with message_id, status (delivered, bounced, deferred) and occurred_at to the address below. For an undeliverable email it can also send recipient and reason. The recipient is only blocked if the reason says that the address does not exist, for example 5.1.1. For Mailjet, message_id is the CustomID.', 's-edv-mail'),
            'delivery',
            $token !== '',
            match (true) {
                $refused => __('Every report is refused, because this website does not run over HTTPS', 's-edv-mail'),
                $enabled => __('On', 's-edv-mail'),
                default => __('Off', 's-edv-mail'),
            },
            's-edv-mail-delivery',
            $refused,
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <tr>
                <th scope="row"><?php esc_html_e('Address', 's-edv-mail'); ?></th>
                <td><code class="s-edv-mail-code"><?php echo esc_html(Delivery::endpoint()); ?></code></td>
            </tr>
            <?php if ($token !== '') : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('New access token', 's-edv-mail'); ?></th>
                    <td>
                        <code class="s-edv-mail-code"><?php echo esc_html($token); ?></code>
                        <p class="description"><?php esc_html_e('Copy the token now, because it is shown only this once. The mail service sends it as “Authorization: Bearer …”.', 's-edv-mail'); ?></p>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody></table>
        <div class="s-edv-mail-actions">
            <?php
            Fields::form_open('s_edv_mail_token', 's_edv_mail_token', ['operation' => 'generate']);
            submit_button(
                $enabled ? __('Create a new token', 's-edv-mail') : __('Create token and turn on', 's-edv-mail'),
                'secondary',
                'token_generate',
                false,
            );
            echo '</form>';
            if ($enabled) {
                Fields::form_open('s_edv_mail_token', 's_edv_mail_token', ['operation' => 'revoke']);
                submit_button(__('Remove token and turn off', 's-edv-mail'), 'secondary', 'token_revoke', false);
                echo '</form>';
            }
            ?>
        </div>
        <?php
        Fields::fold_close();
    }

    /**
     * Screen in the network dashboard with the defaults for all websites and the state of each one.
     */
    public static function network(): void
    {
        if (!current_user_can('manage_network_options')) {
            wp_die(esc_html__('You are not allowed to manage the network settings.', 's-edv-mail'), '', [
                'response' => 403,
            ]);
        }
        $defaults = Settings::network_defaults();
        ?>
        <div class="wrap s-edv-mail">
            <h1><?php esc_html_e('Mail by Schönfelder EDV in the network', 's-edv-mail'); ?></h1>
            <?php foreach (Flash::take(get_current_user_id()) as $flash) : ?>
                <div class="notice notice-<?php echo esc_attr($flash['type']); ?> is-dismissible inline s-edv-mail-flash" tabindex="-1"><p><?php echo esc_html($flash['message']); ?></p></div>
            <?php endforeach; ?>
            <?php
            self::websites();
            Fields::card_open(
                __('Defaults for the websites', 's-edv-mail'),
                __('These values apply on every website of the network, including existing ones, to each field that was never saved there. A value saved on a website stays, even an empty one. Sending has to be set up and turned on separately on each website. S_EDV_MAIL_PASSWORD from wp-config.php is only sent to the SMTP server entered here or to the one named by S_EDV_MAIL_HOST.', 's-edv-mail'),
            );
            ?>
            <form method="post" action="<?php echo esc_url(network_admin_url('edit.php?action=s_edv_mail_network')); ?>" autocomplete="off">
                <?php wp_nonce_field('s_edv_mail_network'); ?>
                <table class="form-table" role="presentation"><tbody>
                    <?php
                    Fields::text('s_edv_mail[host]', __('SMTP server', 's-edv-mail'), $defaults['host'] ?? '');
                    Fields::port('s_edv_mail', $defaults['port'] ?? 587, $defaults['encryption'] ?? 'tls');
                    Fields::text('s_edv_mail[username]', __('User name', 's-edv-mail'), $defaults['username'] ?? '');
                    Fields::text('s_edv_mail[from]', __('Sender address', 's-edv-mail'), $defaults['from'] ?? '', ['type' => 'email']);
                    Fields::checkbox(
                        's_edv_mail[site_admins]',
                        __('Who manages it', 's-edv-mail'),
                        __('Let the administrators of each website manage Mail by Schönfelder EDV themselves', 's-edv-mail'),
                        Settings::delegated(),
                        [
                        'description' => sprintf(
                        /* translators: %s: list of port numbers. */
                            __('Off: only network administrators see the plugin, its settings and the email log. On: the administrators of a website choose its mail server, read its email log and can send test emails. All emails of that website, including those with reset links, then go through the server they choose. They can only use these ports: %s.', 's-edv-mail'),
                            implode(', ', Settings::MAIL_PORTS),
                        ),
                        ],
                    );
                    ?>
                </tbody></table>
                <?php submit_button(__('Save network defaults', 's-edv-mail')); ?>
            </form>
            <?php Fields::card_close(); ?>
        </div>
        <?php
    }

    /**
     * Prints the websites of the network, 50 on a page, each with the state of its sending and the emails that were not sent.
     */
    private static function websites(): void
    {
        $page = max(1, absint(Admin::query('paged')));
        $per_page = 50;
        // One more than shown tells whether there is a next page.
        $sites = get_sites([
            'network_id' => get_current_network_id(),
            'number' => $per_page + 1,
            'offset' => ($page - 1) * $per_page,
            'orderby' => 'id',
        ]);
        $url = network_admin_url('settings.php?page=' . Admin::SETUP);
        Fields::card_open(__('Websites', 's-edv-mail'));
        ?>
        <table class="widefat s-edv-mail-sites">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Website', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Sending', 's-edv-mail'); ?></th>
                <th scope="col"><?php esc_html_e('Not sent in the last 7 days', 's-edv-mail'); ?></th>
            </tr></thead>
            <tbody>
                <?php
                foreach (array_slice($sites, 0, $per_page) as $site) {
                    switch_to_blog((int) $site->blog_id);
                    try {
                        self::website($site->domain . $site->path);
                    } finally {
                        restore_current_blog();
                    }
                }
                ?>
            </tbody>
        </table>
        <?php if ($page > 1) : ?>
            <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page - 1, $url)); ?>"><?php esc_html_e('Previous', 's-edv-mail'); ?></a>
        <?php endif; ?>
        <?php if (count($sites) > $per_page) : ?>
            <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page + 1, $url)); ?>"><?php esc_html_e('Next', 's-edv-mail'); ?></a>
        <?php endif; ?>
        <?php
        Fields::card_close();
    }

    /**
     * Prints the row of the website that WordPress is switched to. Without the plugin or its tables the number stays empty.
     */
    public static function website(string $name): void
    {
        $here = Settings::active_here();
        [$state, $badge] = match (true) {
            !$here => [__('Plugin not active', 's-edv-mail'), 'is-off'],
            Settings::enabled() && Settings::ready() && SiteCopy::held() => [
                __('Sending is paused', 's-edv-mail'),
                'is-off',
            ],
            Settings::enabled() && Settings::ready() => [__('On', 's-edv-mail'), 'is-good'],
            Settings::enabled() => [__('On, incomplete', 's-edv-mail'), 'is-bad'],
            Admin::untouched() => [__('Not set up yet', 's-edv-mail'), 'is-off'],
            default => [__('Off', 's-edv-mail'), 'is-off'],
        };
        $failed = $here && (int) get_option(Lifecycle::SCHEMA) === Lifecycle::VERSION ? Log::open_failures(7) : null;
        ?>
        <tr>
            <td><a href="<?php echo esc_url($here ? Admin::url(Admin::SETUP) : admin_url('plugins.php')); ?>"><?php echo esc_html($name); ?></a></td>
            <td><span class="s-edv-mail-badge <?php echo esc_attr($badge); ?>"><?php echo esc_html($state); ?></span></td>
            <td<?php echo $failed === null ? '' : ' data-label="' . esc_attr__('Not sent in the last 7 days', 's-edv-mail') . '"'; ?>>
                <?php if ($failed > 0) : ?>
                    <a href="<?php echo esc_url(Admin::url(Admin::LOG, ['status' => 'open', 'days' => 7])); ?>"><?php echo esc_html(number_format_i18n($failed)); ?></a>
                <?php elseif ($failed === 0) : ?>
                    0
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }
}
