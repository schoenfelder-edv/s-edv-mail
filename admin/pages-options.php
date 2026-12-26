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
     * Screen “Alerts”: the channels that report failed emails.
     */
    public static function alerts(): void
    {
        $stored = Alerts::stored();
        $channels = Alerts::channels();
        $labels = Alerts::labels();
        $connection = (string) ($stored['email']['connection'] ?? Connections::PRIMARY);
        // A deleted connection stays visible, so saving the form does not silently choose another one.
        /* translators: %s: name of a connection. */
        $choices = Connections::choices() + [$connection => sprintf(__('%s (no longer available)', 's-edv-mail'), $connection)];

        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'alerts']);
        Fields::card_open(
            __('Alert by email', 's-edv-mail'),
            __('You get a message when emails fail, when the backup connection had to step in or when a mail service reports a bounce.', 's-edv-mail'),
            help: 'alerts'
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[email_to]', __('Send alerts to', 's-edv-mail'), $stored['email']['to'] ?? '', ['type' => 'email']);
            Fields::select('s_edv_mail[email_connection]', __('Send through', 's-edv-mail'), $choices, $connection, [
                'description' => $connection === Connections::PRIMARY
                    ? __('The alert goes through the main connection. If that one fails, the alert does not arrive either. Add a second connection in the Connections tab and choose it here, or also use a chat below.', 's-edv-mail')
                    : __('Pick another connection than the main one, so the alert still arrives when the main server is down.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open(
            __('Chat and webhook', 's-edv-mail'),
            __('Paste the incoming webhook address of the channel. Addresses are stored encrypted and are not shown again.', 's-edv-mail'),
            help: 'chat'
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            foreach (Alerts::WEBHOOKS as $name) {
                /* translators: %s: name of the chat service. */
                Fields::secret('s_edv_mail[' . $name . '_url]', sprintf(__('%s webhook address', 's-edv-mail'), $labels[$name]), ($stored[$name] ?? '') !== '', ['remove' => 's_edv_mail[' . $name . '_remove]']);
            }
            Fields::secret('s_edv_mail[webhook_url]', __('Own webhook address', 's-edv-mail'), ($stored['webhook']['url'] ?? '') !== '', [
                'remove' => 's_edv_mail[webhook_remove]',
                'description' => __('Receives a JSON document with event, website, number of events, categories, log numbers and a link to the log.', 's-edv-mail'),
            ]);
            Fields::secret('s_edv_mail[webhook_token]', __('Webhook bearer token', 's-edv-mail'), ($stored['webhook']['token'] ?? '') !== '', [
                'remove' => 's_edv_mail[webhook_token_remove]',
                'description' => __('Optional. Sent as Authorization header to your own webhook.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open(__('SMS through Twilio', 's-edv-mail'), __('Needs your own Twilio account. Phone numbers in international format, for example +491234567890.', 's-edv-mail'), help: 'sms');
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[sms_account]', __('Account SID', 's-edv-mail'), $stored['sms']['account'] ?? '');
            Fields::secret('s_edv_mail[sms_token]', __('Auth token', 's-edv-mail'), ($stored['sms']['token'] ?? '') !== '', [
                'remove' => 's_edv_mail[sms_remove]',
                'description' => ($stored['sms']['token'] ?? '') !== '' ? __('“Remove” also deletes the account SID and both numbers.', 's-edv-mail') : '',
            ]);
            Fields::text('s_edv_mail[sms_from]', __('Sender number', 's-edv-mail'), $stored['sms']['from'] ?? '');
            Fields::text('s_edv_mail[sms_to]', __('Recipient number', 's-edv-mail'), $stored['sms']['to'] ?? '');
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open('Telegram', __('Needs your own bot from BotFather. Start a chat with the bot or add it to the group first, otherwise Telegram does not deliver its messages.', 's-edv-mail'), help: 'telegram');
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::secret('s_edv_mail[telegram_token]', __('Bot token', 's-edv-mail'), ($stored['telegram']['token'] ?? '') !== '', [
                'remove' => 's_edv_mail[telegram_remove]',
                'description' => ($stored['telegram']['token'] ?? '') !== '' ? __('“Remove” also deletes the chat ID.', 's-edv-mail') : '',
            ]);
            Fields::text('s_edv_mail[telegram_chat]', __('Chat ID', 's-edv-mail'), $stored['telegram']['chat'] ?? '', [
                'description' => __('Number of the chat or group, or the public name of a channel such as @mychannel.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        submit_button(__('Save alerts', 's-edv-mail'));
        Fields::card_close();
        echo '</form>';

        Fields::card_open(__('Active channels', 's-edv-mail'));
        if (!$channels) {
            echo '<p>' . esc_html__('No alert channel is set up yet.', 's-edv-mail') . '</p>';
        } else {
            ?>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Channel', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Last alert', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Test', 's-edv-mail'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_keys($channels) as $name) : ?>
                    <tr>
                        <td><strong><?php echo esc_html($labels[$name]); ?></strong></td>
                        <td>
                            <?php echo esc_html(Alerts::last($name)); ?>
                        </td>
                        <td>
                            <?php
                            Fields::form_open('s_edv_mail_test_alert', 's_edv_mail_test_alert', ['channel' => $name]);
                            submit_button(__('Send test alert', 's-edv-mail'), 'secondary small', 'submit', false);
                            echo '</form>';
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
        }
        Fields::card_close();
    }

    /**
     * Screen “Options”: archive, queue, weekly report, notifications, measuring, MainWP, settings file, delivery feedback and
     * test copy.
     */
    public static function options(): void
    {
        $settings = Settings::get();
        $retention = [];
        foreach (Settings::RETENTION as $days) {
            /* translators: %d: number of days. */
            $retention[$days] = sprintf(__('%d days', 's-edv-mail'), $days);
        }

        Fields::form_open('s_edv_mail_save', 's_edv_mail_save', ['section' => 'options']);
        Fields::card_open(
            __('Email log and archive', 's-edv-mail'),
            __('The log always keeps the sender, recipient, Cc, Bcc and reply addresses, subject, times, status, sending plugin, connection, number of attachments and, for shop emails, the order number. These details are not encrypted. Text and attachments are only archived if you turn them on, and then encrypted. Emails in the queue are stored encrypted until they are sent.', 's-edv-mail'),
            help: 'archive'
        );
        ?>
        <input type="hidden" name="s_edv_mail[retention_confirmed]" value="">
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::select('s_edv_mail[retention]', __('Keep entries for', 's-edv-mail'), $retention, $settings['retention'], [
                'description' => __('Older entries are deleted automatically, including archived content and measuring data. An email that still waits in the queue at that time is deleted too and is not sent.', 's-edv-mail'),
            ]);
            Fields::checkbox('s_edv_mail[store_body]', __('Content', 's-edv-mail'), __('Archive the message text (up to 256 KB per email)', 's-edv-mail'), (bool) $settings['store_body'], [
                'description' => __('Needed to view, send again or export an email. Emails of WordPress with reset links, confirmation links and sign-in data are never archived. Other plugins can mark their own emails in the same way. Text and attachments can be turned on separately. Turning one off only affects new emails: copies stored before stay until you delete them or their storage time ends.', 's-edv-mail'),
            ]);
            Fields::checkbox('s_edv_mail[store_files]', __('Attachments', 's-edv-mail'), __('Archive attachments (up to 1.5 MB per email)', 's-edv-mail'), (bool) $settings['store_files']);
            Fields::checkbox('s_edv_mail[allow_forward]', __('Forwarding', 's-edv-mail'), __('Allow sending an archived email to another address', 's-edv-mail'), (bool) $settings['allow_forward']);
            Fields::note(
                __('Personal data', 's-edv-mail'),
                __('To export or erase the entries of one person, use “Export Personal Data” and “Erase Personal Data” under Tools in WordPress.', 's-edv-mail')
            );
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open(
            __('Queue and send limit', 's-edv-mail'),
            __('Both need a working WordPress cron. A system cron that runs every minute is recommended.', 's-edv-mail'),
            help: 'queue'
        );
        LogPage::waiting();
        if (Queue::retention_warning() !== '') {
            echo '<div class="notice notice-warning inline"><p>' . esc_html(Queue::retention_warning()) . '</p></div>';
        }
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox('s_edv_mail[queue]', __('Queue', 's-edv-mail'), __('Send emails in the background instead of during the page request', 's-edv-mail'), (bool) $settings['queue'], [
                'description' => __('Emails of WordPress with reset links, confirmation links and sign-in data are always sent immediately.', 's-edv-mail'),
            ]);
            Fields::text('s_edv_mail[rate]', __('Send limit', 's-edv-mail'), $settings['rate'], [
                'type' => 'number', 'class' => 'small-text', 'min' => 0, 'max' => Settings::MAX_RATE,
                'description' => __('Highest number of emails per period, 0 means no limit. Emails above the limit wait encrypted in the queue until the next period begins, also when the queue above is off. Periods are fixed and follow UTC: a day begins at 00:00 UTC, a week on Monday, a month on the 1st. Emails of WordPress with reset links, confirmation links and sign-in data are not counted.', 's-edv-mail'),
            ]);
            Fields::select('s_edv_mail[rate_period]', __('Period', 's-edv-mail'), Queue::periods(), $settings['rate_period']);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open(__('Weekly report', 's-edv-mail'));
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::text('s_edv_mail[summary_to]', __('Send the report to', 's-edv-mail'), $settings['summary_to'], [
                'type' => 'email',
                'description' => __('Every Monday: accepted, failed and undeliverable emails of the last seven days. Leave empty to turn it off.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        Fields::card_open(__('WordPress notifications', 's-edv-mail'), __('Turn off emails that WordPress sends on its own.', 's-edv-mail'));
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox('s_edv_mail[mute_comment_author]', __('Comments', 's-edv-mail'), __('No email to the author about new comments', 's-edv-mail'), (bool) $settings['mute_comment_author']);
            Fields::checkbox('s_edv_mail[mute_comment_moderator]', '', __('No email about comments that wait for moderation', 's-edv-mail'), (bool) $settings['mute_comment_moderator']);
            Fields::checkbox('s_edv_mail[mute_new_user_admin]', __('Users', 's-edv-mail'), __('No email to the administrator about new user accounts', 's-edv-mail'), (bool) $settings['mute_new_user_admin']);
            Fields::checkbox('s_edv_mail[mute_password_change]', '', __('No email to the administrator when a user has set a new password', 's-edv-mail'), (bool) $settings['mute_password_change'], [
                'description' => __('Password emails and security notices to the users themselves cannot be turned off.', 's-edv-mail'),
            ]);
            Fields::checkbox('s_edv_mail[mute_core_updates]', __('Updates', 's-edv-mail'), __('No email after a successful automatic WordPress update', 's-edv-mail'), (bool) $settings['mute_core_updates']);
            Fields::checkbox('s_edv_mail[mute_plugin_updates]', '', __('No email after successful automatic plugin updates', 's-edv-mail'), (bool) $settings['mute_plugin_updates']);
            Fields::checkbox('s_edv_mail[mute_theme_updates]', '', __('No email after successful automatic theme updates', 's-edv-mail'), (bool) $settings['mute_theme_updates'], [
                'description' => __('Failed updates are always reported.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        Fields::card_close();

        // Only people who use MainWP need this card. While the option is on, it can always be turned off here.
        if ($settings['mainwp'] || defined('MAINWP_CHILD_FILE')) {
            Fields::card_open(__('MainWP', 's-edv-mail'), __('For agencies that manage this website with a MainWP dashboard.', 's-edv-mail'));
            ?>
            <table class="form-table" role="presentation"><tbody>
                <?php
                Fields::checkbox('s_edv_mail[mainwp]', __('Access', 's-edv-mail'), __('Allow the connected MainWP dashboard', 's-edv-mail'), (bool) $settings['mainwp'], [
                    'description' => __('It sees the state and the number of emails, sends a test email to the administrator address, and sets the retention period and the WordPress notifications. It never gets access data, recipients or content.', 's-edv-mail'),
                ]);
                ?>
            </tbody></table>
            <?php
            Fields::card_close();
        }

        Fields::card_open(
            __('Opens and clicks', 's-edv-mail'),
            __('Off by default. Even when turned on, nothing is measured until another plugin marks an email for measuring and confirms the consent of the recipient.', 's-edv-mail'),
            help: 'tracking'
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php
            Fields::checkbox('s_edv_mail[tracking]', __('Measuring', 's-edv-mail'), __('Allow measuring for emails with confirmed consent', 's-edv-mail'), (bool) $settings['tracking'], [
                'description' => __('Stores one open signal and one click signal per email, without IP address and without browser data. An open signal does not prove that somebody read the email: mail programs can load images on their own or block them.', 's-edv-mail'),
            ]);
            ?>
        </tbody></table>
        <?php
        submit_button(__('Save options', 's-edv-mail'));
        Fields::card_close();
        echo '</form>';

        self::transfer();
        self::delivery();
        self::site_copy();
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
        Fields::card_open(
            __('Test copy', 's-edv-mail'),
            __('Mail by Schönfelder EDV notices when the address of this website changes and asks whether it is a test copy. If this website already is one, mark it here. Mail by Schönfelder EDV then stops all emails sent through wp_mail(), except test emails and password resets for administrators.', 's-edv-mail')
        );
        SiteCopy::buttons($state);
        Fields::card_close();
    }

    /**
     * Prints the card for exporting and importing the settings file.
     */
    private static function transfer(): void
    {
        Fields::card_open(
            __('Export and import', 's-edv-mail'),
            Transfer::with_secrets()
                ? __('Moves the setup, connections, routing, alert channels and options to another website. The file contains the passwords, keys and webhook addresses saved here and is encrypted with a passphrase you choose. Not part of it: passwords and keys from wp-config.php, connected Google or Microsoft accounts, whether sending is on, the MainWP permission, the token for delivery feedback, blocked addresses, the test copy mark, the queue and the email log.', 's-edv-mail')
                : __('Moves the setup, connections, routing, alert channels and options to another website. On this website the file contains no passwords, keys or webhook addresses. Enter them again on the other website. It is encrypted with a passphrase you choose. Not part of it: connected Google or Microsoft accounts, whether sending is on, the MainWP permission, the token for delivery feedback, blocked addresses, the test copy mark, the queue and the email log.', 's-edv-mail'),
            help: 'transfer'
        );
        /* translators: %d: number of characters. */
        $hint = sprintf(__('At least %d characters. Without it the file cannot be opened.', 's-edv-mail'), Transfer::MIN_PASSPHRASE);
        Fields::form_open('s_edv_mail_export', 's_edv_mail_export');
        ?>
        <table class="form-table" role="presentation"><tbody>
            <?php Fields::secret('passphrase', __('Passphrase for the export', 's-edv-mail'), false, ['description' => $hint]); ?>
        </tbody></table>
        <?php
        submit_button(__('Download settings file', 's-edv-mail'), 'secondary', 's_edv_mail_export_file');
        echo '</form>';
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="s_edv_mail_import">
            <?php wp_nonce_field('s_edv_mail_import'); ?>
            <table class="form-table" role="presentation"><tbody>
                <tr>
                    <th scope="row"><label for="s-edv-mail-settings-file"><?php esc_html_e('Settings file', 's-edv-mail'); ?></label></th>
                    <td>
                        <input id="s-edv-mail-settings-file" name="settings_file" type="file" accept=".json,application/json" required>
                        <p class="description"><?php esc_html_e('The import replaces the settings, connections and alert channels of this website and turns sending off until you have checked it. Until then, WordPress sends emails in its own way. A shorter storage time from the file deletes older log entries at once. Waiting emails are only deleted after you have confirmed their number.', 's-edv-mail'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="s-edv-mail-import-passphrase"><?php esc_html_e('Passphrase of the file', 's-edv-mail'); ?></label></th>
                    <td><input class="regular-text" id="s-edv-mail-import-passphrase" name="passphrase" type="password" value="" autocomplete="off" spellcheck="false" required></td>
                </tr>
                <?php $lost = absint(Admin::query('lost')); ?>
                <?php if ($lost > 0) : ?>
                    <?php
                    /* translators: %s: number of emails. */
                    $delete = sprintf(_n('Delete %s waiting email without sending it', 'Delete %s waiting emails without sending them', $lost, 's-edv-mail'), number_format_i18n($lost));
                    Fields::checkbox('lost', __('Confirm', 's-edv-mail'), $delete, false, ['value' => (string) $lost]);
                    ?>
                <?php endif; ?>
            </tbody></table>
            <?php submit_button(__('Import settings', 's-edv-mail'), 'secondary', 's_edv_mail_import_file', true, ['data-confirm' => __('Import this file? It replaces the settings, connections and alert channels of this website and turns sending off until you have checked them.', 's-edv-mail')]); ?>
        </form>
        <?php
        Fields::card_close();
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
        Fields::card_open(
            __('Delivery feedback', 's-edv-mail'),
            __('For developers: a mail service or mail server can report whether an email was delivered, delayed or bounced. It sends a POST request with message_id, status (delivered, bounced, deferred) and occurred_at to the address below. With a bounce it can also send recipient and reason. The recipient is only blocked if the reason says that the address does not exist, for example 5.1.1.', 's-edv-mail'),
            help: 'delivery'
        );
        ?>
        <table class="form-table" role="presentation"><tbody>
            <tr>
                <th scope="row"><?php esc_html_e('Address', 's-edv-mail'); ?></th>
                <td><code class="s-edv-mail-code"><?php echo esc_html(Delivery::endpoint()); ?></code></td>
            </tr>
            <?php
            $secure = is_ssl() && wp_parse_url(Delivery::endpoint(), PHP_URL_SCHEME) === 'https';
            [$state, $badge] = match (true) {
                !Delivery::enabled() => [__('Off', 's-edv-mail'), 'is-off'],
                !$secure => [__('Every report is refused, because this website does not run over HTTPS', 's-edv-mail'), 'is-bad'],
                default => [__('On, access token set', 's-edv-mail'), 'is-good'],
            };
            Fields::info(__('Status', 's-edv-mail'), $state, $badge);
            ?>
            <?php if ($token !== '') : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('New access token', 's-edv-mail'); ?></th>
                    <td>
                        <code class="s-edv-mail-code"><?php echo esc_html($token); ?></code>
                        <p class="description"><?php esc_html_e('Copy the token now. It is shown only this once and sent as “Authorization: Bearer …”.', 's-edv-mail'); ?></p>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody></table>
        <div class="s-edv-mail-actions">
            <?php
            Fields::form_open('s_edv_mail_token', 's_edv_mail_token', ['operation' => 'generate']);
            submit_button(Delivery::enabled() ? __('Create a new token', 's-edv-mail') : __('Create token and turn on', 's-edv-mail'), 'secondary', 'submit', false);
            echo '</form>';
            if (Delivery::enabled()) {
                Fields::form_open('s_edv_mail_token', 's_edv_mail_token', ['operation' => 'revoke']);
                submit_button(__('Remove token and turn off', 's-edv-mail'), 'secondary', 'submit', false);
                echo '</form>';
            }
            ?>
        </div>
        <?php
        Fields::card_close();
    }

    /**
     * Screen in the network dashboard with the defaults for all websites and links to their settings.
     */
    public static function network(): void
    {
        if (!current_user_can('manage_network_options')) {
            wp_die(esc_html__('You are not allowed to manage the network settings.', 's-edv-mail'), '', ['response' => 403]);
        }
        $defaults = Settings::network_defaults();
        $page = max(1, absint(Admin::query('paged')));
        $per_page = 50;
        // One more than shown tells whether there is a next page.
        $sites = get_sites(['number' => $per_page + 1, 'offset' => ($page - 1) * $per_page, 'orderby' => 'id']);
        $url = network_admin_url('settings.php?page=' . Admin::SETUP);
        ?>
        <div class="wrap s-edv-mail">
            <h1><?php esc_html_e('Mail by Schönfelder EDV in the network', 's-edv-mail'); ?></h1>
            <?php foreach (Flash::take(get_current_user_id()) as $flash) : ?>
                <div class="notice notice-<?php echo esc_attr($flash['type']); ?> is-dismissible"><p><?php echo esc_html($flash['message']); ?></p></div>
            <?php endforeach; ?>
            <h2><?php esc_html_e('Defaults for the websites', 's-edv-mail'); ?></h2>
            <p><?php esc_html_e('These values apply on every website of the network, also on existing ones, to each field that was never saved there. A value saved on a website stays, also an empty one. Sending is set up and turned on for each website. S_EDV_MAIL_PASSWORD from wp-config.php is only sent to the SMTP server entered here or to the one named by S_EDV_MAIL_HOST.', 's-edv-mail'); ?></p>
            <form method="post" action="<?php echo esc_url(network_admin_url('edit.php?action=s_edv_mail_network')); ?>">
                <?php wp_nonce_field('s_edv_mail_network'); ?>
                <table class="form-table" role="presentation"><tbody>
                    <?php
                    Fields::text('s_edv_mail[host]', __('SMTP server', 's-edv-mail'), $defaults['host'] ?? '');
                    Fields::port('s_edv_mail', $defaults['port'] ?? 587, $defaults['encryption'] ?? 'tls');
                    Fields::text('s_edv_mail[username]', __('User name', 's-edv-mail'), $defaults['username'] ?? '');
                    Fields::text('s_edv_mail[from]', __('Sender address', 's-edv-mail'), $defaults['from'] ?? '', ['type' => 'email']);
                    Fields::checkbox('s_edv_mail[site_admins]', __('Who manages it', 's-edv-mail'), __('Let the administrators of each website manage Mail by Schönfelder EDV themselves', 's-edv-mail'), Settings::delegated(), [
                        'description' => sprintf(
                            /* translators: %s: list of port numbers. */
                            __('Off: only network administrators see the plugin, its settings and the email log. On: the administrators of a website choose its mail server, read its email log and can send test emails. All emails of that website, also those with reset links, then go through the server they choose. They can only use these ports: %s.', 's-edv-mail'),
                            implode(', ', Settings::MAIL_PORTS)
                        ),
                    ]);
                    ?>
                </tbody></table>
                <?php submit_button(__('Save network defaults', 's-edv-mail')); ?>
            </form>
            <h2><?php esc_html_e('Websites', 's-edv-mail'); ?></h2>
            <ul>
                <?php foreach (array_slice($sites, 0, $per_page) as $site) : ?>
                    <li><a href="<?php echo esc_url(get_admin_url((int) $site->blog_id, 'admin.php?page=' . Admin::SETUP)); ?>"><?php echo esc_html($site->domain . $site->path); ?></a></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($page > 1) : ?>
                <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page - 1, $url)); ?>"><?php esc_html_e('Previous', 's-edv-mail'); ?></a>
            <?php endif; ?>
            <?php if (count($sites) > $per_page) : ?>
                <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page + 1, $url)); ?>"><?php esc_html_e('Next', 's-edv-mail'); ?></a>
            <?php endif; ?>
        </div>
        <?php
    }
}
