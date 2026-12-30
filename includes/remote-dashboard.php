<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Extension of the MainWP dashboard: shows the state of the sending on all connected websites, sends test emails and
 * hands out the options of this website.
 */
final class RemoteDashboard
{
    private const ACTION = 's_edv_mail_remote';
    private const EXTENSION = 's-edv-mail';
    private const PAGE = 'Extensions-S-Edv-Mail';
    private const STORED = 's_edv_mail_websites';
    private const COMMANDS = ['status', 'test', 'options'];

    /**
     * Registers the extension with MainWP. Without MainWP the callbacks do nothing, because allowed() is false then.
     */
    public static function register(): void
    {
        // MainWP stores this list in the database, so the callback has to be a name and not a closure.
        add_filter(
            'mainwp_getextensions',
            static fn($extensions): array => array_merge(is_array($extensions) ? $extensions : [], [
                ['plugin' => PLUGIN_FILE, 'name' => 'Mail by Schönfelder EDV', 'callback' => [self::class, 'render']],
            ]),
        );
        add_action('wp_ajax_' . self::ACTION, [self::class, 'run']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('mainwp_delete_site', static function ($site): void {
            $stored = self::stored();
            if (is_object($site) && isset($stored[(int) ($site->id ?? 0)])) {
                unset($stored[(int) $site->id]);
                update_option(self::STORED, $stored, false);
            }
        });
    }

    /**
     * Key MainWP hands out to an enabled extension, or an empty string.
     */
    private static function key(): string
    {
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of MainWP.
        $access = has_filter('mainwp_extension_enabled_check')
            ? apply_filters('mainwp_extension_enabled_check', PLUGIN_FILE)
            : null;
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return is_array($access) ? (string) ($access['key'] ?? '') : '';
    }

    /**
     * True if the current user may use the extension.
     */
    private static function allowed(): bool
    {
        return current_user_can('manage_options') &&
            self::key() !== '' &&
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of MainWP.
            (bool) apply_filters('mainwp_currentusercan', true, 'extension', self::EXTENSION);
    }

    /**
     * Names of the connected websites the current user may manage, by number.
     */
    private static function sites(): array
    {
        $sites = [];
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hooks of MainWP.
        $list = apply_filters('mainwp_getsites', PLUGIN_FILE, self::key());
        foreach (is_array($list) ? $list : [] as $site) {
            if (apply_filters('mainwp_currentusercan', true, 'site', $site['id'])) {
                $sites[(int) $site['id']] = (string) $site['name'];
            }
        }
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return $sites;
    }

    /**
     * Last known states of the websites, by number.
     */
    private static function stored(): array
    {
        $stored = get_option(self::STORED);
        return is_array($stored) ? $stored : [];
    }

    /**
     * Sends one command to one website, stores the new state, answers the browser with the texts for its row and ends the
     * request. Options are only sent once the website has told how many waiting emails they delete, and if there are any,
     * after the user has confirmed this number. Ends with status 403 if the user may not do this or the website is not known.
     */
    public static function run(): void
    {
        check_ajax_referer(self::ACTION);
        $site = isset($_POST['site']) ? absint(wp_unslash($_POST['site'])) : 0;
        $sites = self::allowed() ? self::sites() : [];
        $command = isset($_POST['command']) ? sanitize_key(wp_unslash($_POST['command'])) : '';
        if (!in_array($command, self::COMMANDS, true) || !isset($sites[$site])) {
            wp_send_json_error(null, 403);
        }
        $request = ['command' => $command, 'id' => wp_generate_uuid4()];
        if ($command === 'options') {
            $request['options'] = array_intersect_key(Settings::get(), array_flip(RemoteChild::options()));
            $request['confirmed'] = isset($_POST['confirmed']) ? absint(wp_unslash($_POST['confirmed'])) : 0;
            $preview = self::read(self::ask($site, ['command' => 'preview'] + $request));
            if ($preview['state'] === 'ok' && $preview['lost'] > 0 && $preview['lost'] !== $request['confirmed']) {
                /* translators: 1: name of a website, 2: number of emails. */
                $question = _n('%1$s: the shorter storage time deletes %2$s waiting email without sending it. Transfer the options to this website?', '%1$s: the shorter storage time deletes %2$s waiting emails without sending them. Transfer the options to this website?', $preview['lost'], 's-edv-mail');
                wp_send_json_success([
                    'question' => sprintf($question, $sites[$site], number_format_i18n($preview['lost'])),
                    'lost' => $preview['lost'],
                ]);
            }
            $request = $preview['state'] === 'ok' ? $request : null;
        }
        $state =
            $request !== null
                ? self::read(self::ask($site, $request))
                : ['state' => $preview['state'] === 'invalid' ? 'unknown' : $preview['state']] + $preview;
        $state['transferred'] = $command === 'options' && $state['state'] === 'ok';
        global $wpdb;
        $stored = self::stored();
        // Without the list of the other websites it would only hold this one afterwards.
        if ($wpdb->last_error === '') {
            $stored[$site] = $state;
            update_option(self::STORED, $stored, false);
        } else {
            // WordPress takes the list for missing now, with a shared cache also in the next request.
            wp_cache_delete('notoptions', 'options');
        }
        wp_send_json_success(self::texts($state));
    }

    /**
     * Sends a request to one website through MainWP and returns its answer. It holds error if there was none.
     */
    private static function ask(int $site, array $request): array
    {
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of MainWP.
            $reply = apply_filters('mainwp_fetchurlauthed', PLUGIN_FILE, self::key(), $site, 'extra_execution', [
                RemoteChild::REQUEST => wp_json_encode($request),
            ]);
        } catch (\Throwable $error) {
            $reply = null;
        }
        return is_array($reply) ? $reply : ['error' => true];
    }

    /**
     * Takes over the known fields of an answer. It comes from another website, so every value is brought into its form.
     */
    private static function read(array $reply): array
    {
        $answer = is_array($reply[RemoteChild::ANSWER] ?? null) ? $reply[RemoteChild::ANSWER] : [];
        $state = is_string($answer['state'] ?? null) ? $answer['state'] : '';
        $number = static fn(string $key): int => is_numeric($answer[$key] ?? null) ? max(0, (int) $answer[$key]) : 0;
        $last =
            is_string($answer['last'] ?? null) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $answer['last'])
                ? $answer['last']
                : '';
        return [
            'time' => time(),
            'state' => match (true) {
                isset($reply['error']) => 'unreachable',
                in_array($state, ['ok', 'locked', 'invalid', 'changed'], true) => $state,
                default => 'silent',
            },
            'active' => !empty($answer['active']),
            'copy' => !empty($answer['copy']),
            'marked' => !empty($answer['marked']),
            'uncounted' => !empty($answer['uncounted']),
            'sent' => $number('sent'),
            'failed' => $number('failed'),
            'unclear' => $number('unclear'),
            'waiting' => $number('waiting'),
            'problems' => $number('problems'),
            'lost' => $number('lost'),
            'last' => $last,
            'test' => isset($answer['accepted']) ? (empty($answer['accepted']) ? 'failed' : 'sent') : '',
        ];
    }

    /**
     * The texts of one row: state, numbers of the last 7 days, last accepted email and time of the check.
     */
    private static function texts(array $data): array
    {
        if ($data === []) {
            return [__('not checked yet', 's-edv-mail'), '', '', ''];
        }
        $state = match (true) {
            $data['state'] === 'unreachable' => __('Website not reachable', 's-edv-mail'),
            $data['state'] === 'silent' => __('Mail by Schönfelder EDV is not active there', 's-edv-mail'),
            $data['state'] === 'locked' => __('Not allowed there. On that website, open the “Options” tab of Mail by Schönfelder EDV in expert view and turn on “Allow the connected MainWP dashboard”.', 's-edv-mail'),
            $data['state'] === 'invalid' => __('The website refused the command', 's-edv-mail'),
            $data['state'] === 'unknown' => __('Nothing was changed: that website cannot tell how many waiting emails would be deleted. Update Mail by Schönfelder EDV there.', 's-edv-mail'),
            $data['state'] === 'changed' => sprintf(
                /* translators: %s: number of emails. */
                __('Nothing was changed: the number of waiting emails is now %s. Start the transfer again.', 's-edv-mail'),
                number_format_i18n($data['lost']),
            ),
            !$data['active'] => __('Sending is off', 's-edv-mail'),
            !empty($data['marked']) => __('Marked as a test copy, emails are stopped', 's-edv-mail'),
            $data['copy'] => __('Emails are held back, possible test copy', 's-edv-mail'),
            $data['problems'] > 0 => sprintf(
                /* translators: %s: number of notices. */
                _n('Sending is on, %s notice', 'Sending is on, %s notices', $data['problems'], 's-edv-mail'),
                number_format_i18n($data['problems']),
            ),
            default => __('Sending is on', 's-edv-mail'),
        };
        $test =
            ['sent' => __('Test email accepted', 's-edv-mail'), 'failed' => __('Test email failed', 's-edv-mail')][
                $data['test']
            ] ?? (!empty($data['transferred']) ? __('Options transferred', 's-edv-mail') : '');
        $known = $data['state'] === 'ok';
        $counted = $known && empty($data['uncounted']);
        return [
            $test !== '' ? $state . ' · ' . $test : $state,
            $counted
                ? sprintf(
                        /* translators: 1: number of accepted emails, 2: number of failed emails, 3: number of waiting emails. */
                    __('%1$s accepted, %2$s failed, %3$s waiting', 's-edv-mail'),
                    number_format_i18n($data['sent']),
                    number_format_i18n($data['failed']),
                    number_format_i18n($data['waiting']),
                ) .
                    (($data['unclear'] ?? 0) > 0
                        ? ' · ' . Log::status_label('uncertain') . ': ' . number_format_i18n($data['unclear'])
                        : '')
                : ($known
                    ? __('numbers not available', 's-edv-mail')
                    : ''),
            $known && $data['last'] !== '' ? Admin::time($data['last']) : '',
            Admin::time(gmdate('Y-m-d H:i:s', (int) $data['time'])),
        ];
    }

    /**
     * Loads the script, only on the own page.
     */
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the files to load.
        if (!isset($_GET['page']) || $_GET['page'] !== self::PAGE || !self::allowed()) {
            return;
        }
        wp_enqueue_script(
            's-edv-mail-mainwp',
            plugins_url('assets/mainwp.js', PLUGIN_FILE),
            [],
            Admin::file_version('mainwp.js'),
            true,
        );
        wp_localize_script('s-edv-mail-mainwp', 'sEdvMailRemote', [
            'address' => admin_url('admin-ajax.php'),
            'action' => self::ACTION,
            'nonce' => wp_create_nonce(self::ACTION),
            'working' => __('working …', 's-edv-mail'),
            'cancelled' => __('Not transferred', 's-edv-mail'),
            'error' => __('The request failed. Reload the page and try again.', 's-edv-mail'),
            'none' => __('Select at least one website.', 's-edv-mail'),
        ]);
    }

    /**
     * Prints the page inside the frame of MainWP.
     */
    public static function render(): void
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of MainWP.
        do_action('mainwp_pageheader_extensions', PLUGIN_FILE);
        if (self::allowed()) {
            self::table();
        } else {
            echo '<p>' . esc_html__('You are not allowed to manage Mail by Schönfelder EDV.', 's-edv-mail') . '</p>';
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of MainWP.
        do_action('mainwp_pagefooter_extensions', PLUGIN_FILE);
    }

    /**
     * Prints the websites with their last known state and the buttons for the selected ones.
     */
    private static function table(): void
    {
        $stored = self::stored();
        $buttons = [
            'status' => [__('Check state', 's-edv-mail'), ''],
            'test' => [
                __('Send test email', 's-edv-mail'),
                __('Send a test email to the administrator address of every selected website?', 's-edv-mail'),
            ],
            'options' => [
                __('Transfer options', 's-edv-mail'),
                __('Replace the storage time and the WordPress notifications on every selected website with those of this website? With a shorter storage time, older log entries there are deleted at once. If waiting emails are affected, you are asked for each website.', 's-edv-mail'),
            ],
        ];
        ?>
        <div class="ui segment" id="s-edv-mail-remote">
            <p><?php esc_html_e('This page shows the state of the emails on your websites. Each website must allow this in its Mail by Schönfelder EDV options. “Transfer options” copies the storage time and the WordPress notifications from the Mail by Schönfelder EDV options of this website to the selected websites. Sign-in details, recipients and email content are never transferred.', 's-edv-mail'); ?></p>
            <p>
                <?php foreach ($buttons as $command => [$label, $question]) : ?>
                    <button type="button" class="ui button" data-command="<?php echo esc_attr($command); ?>" data-question="<?php echo esc_attr($question); ?>"><?php echo esc_html($label); ?></button>
                <?php endforeach; ?>
                <span role="status"></span>
            </p>
            <table class="ui table">
                <thead><tr>
                    <th><input type="checkbox" id="s-edv-mail-remote-all" checked aria-label="<?php esc_attr_e('Select all websites', 's-edv-mail'); ?>"></th>
                    <th scope="col"><?php esc_html_e('Website', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('State', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Last 7 days', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Last accepted email', 's-edv-mail'); ?></th>
                    <th scope="col"><?php esc_html_e('Checked', 's-edv-mail'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (self::sites() as $id => $name) : ?>
                    <tr>
                        <td><input type="checkbox" value="<?php echo esc_attr((string) $id); ?>" checked aria-label="<?php echo esc_attr($name); ?>"></td>
                        <td><?php echo esc_html($name); ?></td>
                        <?php foreach (self::texts($stored[$id] ?? []) as $text) : ?>
                            <td data-text><?php echo esc_html($text); ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
