<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Handles every form of the settings screens. Each handler checks permission and nonce first. Only the return from the
 * sign-in with Google or Microsoft has no nonce, it is checked by its state value and a cookie.
 */
final class Actions
{
    public const TOKEN_ONCE = 's_edv_mail_token_once_';
    public const TEST_TO = 's_edv_mail_test_to_';

    private const BULK_RESEND_LIMIT = 10;

    /**
     * Hooks the form handlers into admin-post.php and the network form into the network dashboard.
     */
    public static function register(): void
    {
        foreach (['save', 'test_mail', 'test_alert', 'oauth', 'oauth_return', 'entry', 'bulk', 'csv', 'token', 'export', 'import', 'site', 'release', 'dns', 'takeover'] as $action) {
            add_action('admin_post_s_edv_mail_' . $action, [self::class, $action]);
        }
        add_action('network_admin_edit_s_edv_mail_network', [self::class, 'network']);
    }

    /**
     * Ends the request unless the user may manage the plugin and the nonce of the form is valid.
     */
    private static function guard(string $nonce): void
    {
        Admin::authorize();
        check_admin_referer($nonce);
    }

    /**
     * A single line of text from the submitted form, or an empty string if the field is missing.
     */
    private static function text(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every handler verifies its nonce, entry() needs two of these values to build it.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }

    /**
     * A group of submitted fields as they were typed. The class that stores them validates every value.
     */
    private static function fields(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every handler verifies its nonce first, each field is validated by the class that stores it.
        return isset($_POST[$key]) && is_array($_POST[$key]) ? wp_unslash($_POST[$key]) : [];
    }

    /**
     * The passphrase of a settings file is used as typed, so it is read without the changes sanitize_text_field() makes.
     */
    private static function passphrase(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by guard(), the value is only used to derive a key.
        return isset($_POST['passphrase']) && is_string($_POST['passphrase']) ? Settings::secret(wp_unslash($_POST['passphrase'])) : '';
    }

    /**
     * Redirects to a screen of the plugin and ends the request.
     */
    private static function back(string $page, array $args = [], string $anchor = ''): void
    {
        // The dashboard may answer under another host name than the website, which is the only one WordPress accepts by default.
        $dashboard = (string) wp_parse_url(admin_url(), PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static fn(array $hosts): array => array_merge($hosts, [$dashboard]));
        wp_safe_redirect(Admin::url($page, $args) . ($anchor !== '' ? '#' . $anchor : ''));
        exit;
    }

    /**
     * Saves the form named in the field “section” and shows every problem as a notice.
     */
    public static function save(): void
    {
        self::guard('s_edv_mail_save');
        $input = self::fields('s_edv_mail');
        switch (self::text('section')) {
            case 'setup':
                $page = Admin::SETUP;
                $mailer = (string) ($input['mailer'] ?? '');
                $problems = str_starts_with($mailer, 'saved:')
                    ? Connections::promote(sanitize_key(substr($mailer, 6)), $input)
                    : Settings::save_setup($input);
                if (Connections::$promoted !== []) {
                    ['main' => $main, 'kept' => $kept, 'backup_off' => $backup_off] = Connections::$promoted;
                    Admin::notice('info', $kept === ''
                        /* translators: %s: name of the new main connection. */
                        ? sprintf(__('“%s” is now the main connection.', 's-edv-mail'), $main)
                        /* translators: 1: name of the new main connection, 2: name of the former main connection. */
                        : sprintf(__('“%1$s” is now the main connection. The former main connection stays as “%2$s”.', 's-edv-mail'), $main, $kept));
                    if ($backup_off) {
                        Admin::notice('info', __('The backup connection is now off, because it became the main connection. Choose another one in the Connections tab if you want one.', 's-edv-mail'));
                    }
                }
                break;
            case 'connections':
                $page = Admin::CONNECTIONS;
                $problems = Connections::save($input);
                break;
            case 'alerts':
                $page = Admin::ALERTS;
                $problems = Alerts::save($input);
                break;
            case 'options':
                $page = Admin::OPTIONS;
                $problems = Settings::save_options($input);
                break;
            default:
                wp_die(esc_html__('Unknown form.', 's-edv-mail'), '', ['response' => 400]);
        }
        if ($page === Admin::SETUP && Settings::$refused) {
            Admin::notice('error', __('Nothing was saved. Correct the points below and save again. Your entries are still in the form, only new passwords and keys have to be entered again.', 's-edv-mail'));
            Flash::keep_form(get_current_user_id(), $input);
        }
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem);
        }
        if ($page === Admin::SETUP && !$problems) {
            // After the setup the next step is the test email, the page opens there and shows the message there.
            if (Transport::active()) {
                Admin::notice('success', __('Settings saved. Now send a test email to check that sending works.', 's-edv-mail'), [], 'test');
                self::back($page, [], 's-edv-mail-test');
            }
            Admin::notice('info', SiteCopy::state() === 'copy'
                ? __('Settings saved.', 's-edv-mail') . ' ' . SiteCopy::text()
                : __('Settings saved. Sending is off, so WordPress still sends its emails as it does without this plugin. Turn on “Sending” to use Mail by Schönfelder EDV.', 's-edv-mail'));
            self::back($page);
        }
        if (!$problems) {
            Admin::notice('success', __('Settings saved.', 's-edv-mail'));
        }
        self::back($page);
    }

    /**
     * Sends the test email and shows its result. The address stays in the form for a day. In a network only its
     * administrators see the raw answer of the server.
     */
    public static function test_mail(): void
    {
        self::guard('s_edv_mail_test_mail');
        $to = self::text('to');
        set_transient(self::TEST_TO . get_current_user_id(), mb_substr($to, 0, 320), DAY_IN_SECONDS);
        $obstacle = TestMail::obstacle($to);
        if ($obstacle !== '') {
            Admin::notice('error', $obstacle);
            self::back(Admin::SETUP);
        }
        $result = TestMail::send($to);
        $help = $result['help'];
        if ($result['sent']) {
            DnsCheck::run();
        }
        // The raw answer of a server is kept only for the people who run the installation.
        if (is_multisite() && !current_user_can('manage_network_options')) {
            unset($help['technical']);
        }
        $message = $result['message'];
        if ($result['sent'] && !SiteCopy::held()) {
            $message .= ' ' . __('Once it is there, you are done: this website now sends its emails with these settings.', 's-edv-mail');
        }
        Admin::notice($result['sent'] ? 'success' : 'error', $message, $help);
        self::back(Admin::SETUP);
    }

    /**
     * Sends a test message through one alert channel and shows the result.
     */
    public static function test_alert(): void
    {
        self::guard('s_edv_mail_test_alert');
        $channel = sanitize_key(self::text('channel'));
        if (!isset(Alerts::labels()[$channel])) {
            Admin::notice('error', __('This alert channel does not exist.', 's-edv-mail'));
            self::back(Admin::ALERTS);
        }
        $result = Alerts::test($channel);
        $label = Alerts::labels()[$channel];
        Admin::notice($result === 'delivered' ? 'success' : 'error', $label . ': ' . Alerts::result_label($result));
        self::back(Admin::ALERTS);
    }

    /**
     * Starts the sign-in at Google or Microsoft, or disconnects the account.
     */
    public static function oauth(): void
    {
        self::guard('s_edv_mail_oauth');
        if (self::text('operation') === 'disconnect') {
            OAuthFlow::disconnect();
            Admin::notice('success', __('The account is disconnected. Sending is turned off.', 's-edv-mail'));
            self::back(Admin::SETUP);
        }
        if (Settings::sealing_problem() !== '') {
            Admin::notice('error', Settings::sealing_problem());
            self::back(Admin::SETUP);
        }
        $start = Connections::oauth_available() ? OAuthFlow::start() : [];
        if ($start === []) {
            Admin::notice('error', Settings::get()['auth'] === 'microsoft'
                ? __('Save the client ID, the client secret and the tenant first.', 's-edv-mail')
                : __('Save the client ID and the client secret first.', 's-edv-mail'));
            self::back(Admin::SETUP);
        }
        OAuthFlow::bind_browser($start['browser']);
        add_filter('allowed_redirect_hosts', static fn(array $hosts): array => array_merge($hosts, OAuthFlow::hosts()));
        wp_safe_redirect($start['url']);
        exit;
    }

    /**
     * Completes a sign-in that came back on the address of the website, where the cookie of the dashboard is not sent.
     */
    public static function oauth_return(): void
    {
        Admin::authorize();
        // The request carries no nonce. It is authorised by the single-use state value and the cookie of the browser
        // that started the sign-in. The code of the provider is passed on unchanged.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see the comment above.
        $state = isset($_GET['state']) && is_string($_GET['state']) ? wp_unslash($_GET['state']) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see the comment above.
        $code = isset($_GET['code']) && is_string($_GET['code']) ? wp_unslash($_GET['code']) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see the comment above.
        $error = isset($_GET['error']) && is_string($_GET['error']) ? sanitize_key(wp_unslash($_GET['error'])) : '';
        if (!OAuthFlow::complete($state, $code, $error)) {
            Admin::notice('error', OAuthFlow::expired());
        }
        self::back(Admin::SETUP);
    }

    /**
     * Sends a logged email again. The copy can have another sender and other recipients, so it carries all addresses of the
     * entry along for requests for erasure. Returns sent, queued or failed.
     */
    private static function resend(array $entry, ?array $data): string
    {
        if (empty($data['replayable'])) {
            return 'failed';
        }
        $details = Log::details($entry);
        $data['former'] = array_merge(...array_map(
            static fn(string $field): array => Log::addresses($details[$field] ?? []),
            ['from', 'to', 'cc', 'bcc', 'reply_to', 'former', 'blocked']
        ));
        // A copy that became the main recipient is still no direct recipient. Entries of the first package do not say whether
        // that happened, so with a blocked recipient all of theirs count as copies.
        $data['raised'] ??= Log::addresses($details['raised'] ?? (empty($details['blocked']) ? [] : $details['to'] ?? []));
        $before = Queue::added();
        $sent = Transport::active()
            && Log::with_origin($entry['created_at'], static fn(): bool => Payload::send($data));
        if (!$sent) {
            return 'failed';
        }
        return Queue::added() > $before ? 'queued' : 'sent';
    }

    /**
     * Sends a file to the browser and ends the request.
     */
    private static function download(string $name, string $bytes): void
    {
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download, sent as an attachment.
        echo $bytes;
        exit;
    }

    /**
     * The archived email for a new recipient. The copy must not reach the former Cc, Bcc or Reply-To addresses.
     */
    private static function redirected(array $data, string $recipient): array
    {
        $data['to'] = [$recipient];
        $data['raised'] = [];
        $data['headers'] = array_values(array_filter(
            (array) $data['headers'],
            static fn($header): bool => is_string($header) && str_starts_with($header, 'Content-Type:')
        ));
        return $data;
    }

    /**
     * Handles the buttons of one log entry: delete, send again, forward and the downloads. The nonce only fits this
     * entry and this operation.
     */
    public static function entry(): void
    {
        Admin::authorize();
        $id = absint(self::text('entry'));
        $operation = sanitize_key(self::text('operation'));
        check_admin_referer('s-edv-mail-entry-' . $id . '-' . $operation);
        $entry = Log::entry($id);
        if (!$entry) {
            wp_die(esc_html__('The log entry has expired or does not exist.', 's-edv-mail'), '', ['response' => 404]);
        }
        if ($operation === 'delete') {
            $deleted = Log::delete($id);
            Admin::notice($deleted ? 'success' : 'error', $deleted
                ? __('The log entry was deleted.', 's-edv-mail')
                : __('The log entry could not be deleted.', 's-edv-mail'));
            self::back(Admin::LOG);
        }

        $details = Log::details($entry);
        $data = Vault::open((string) ($details['sealed'] ?? ''));
        if ($operation === 'resend' || $operation === 'forward') {
            if ($operation === 'forward') {
                $recipient = self::text('forward_to');
                if (!Settings::get()['allow_forward'] || !is_email($recipient)) {
                    Admin::notice('error', match (true) {
                        !Settings::get()['allow_forward'] => __('Forwarding is turned off. Allow it in the Options tab under “Email log and archive”.', 's-edv-mail'),
                        $recipient === '' => __('Enter the email address of the new recipient.', 's-edv-mail'),
                        default => __('Enter one valid email address as the new recipient.', 's-edv-mail'),
                    });
                    self::back(Admin::LOG, ['entry' => $id]);
                }
                if ($data) {
                    $data = self::redirected($data, $recipient);
                }
            }
            $result = self::resend($entry, $data);
            if ($operation === 'resend' && $result !== 'failed') {
                Log::note_resent((int) $entry['id'], $result);
            }
            Admin::notice($result === 'failed' ? 'error' : 'success', Log::resend_messages()[$result]);
            self::back(Admin::LOG, ['entry' => $id]);
        }
        if ($operation === 'eml' && !empty($data['replayable'])) {
            $message = Payload::eml($data, (string) ($details['from'] ?? ''), Log::sent_time($entry));
            if ($message !== null) {
                self::download('s-edv-mail-email-' . $id . '.eml', $message);
            }
        }
        if ($operation === 'download' && $data) {
            $files = array_merge((array) $data['attachments'], (array) $data['embeds']);
            $file = $files[absint(self::text('file'))] ?? null;
            $bytes = $file ? base64_decode((string) $file['data'], true) : false;
            if (is_string($bytes)) {
                self::download(sanitize_file_name((string) $file['name']) ?: 'attachment.bin', $bytes);
            }
        }
        wp_die(esc_html__('This action is not available for the entry.', 's-edv-mail'), '', ['response' => 400]);
    }

    /**
     * Sends the entries selected in the email log again or deletes them, then returns to the same view of the list.
     */
    public static function bulk(): void
    {
        self::guard('s_edv_mail_bulk');
        $ids = array_values(array_unique(array_filter(array_map('absint', array_filter(self::fields('entries'), 'is_scalar')))));
        $operation = sanitize_key(self::text('operation'));
        // The list opens again with the filter, search and page it was left with.
        $view = array_filter([
            'status' => in_array(self::text('status'), ['failed', 'sent'], true) ? self::text('status') : '',
            's' => mb_substr(self::text('s'), 0, 100),
            'paged' => absint(self::text('paged')),
        ]);
        if ($ids === [] || !in_array($operation, ['resend', 'delete'], true)) {
            Admin::notice('error', $ids === [] ? __('Select at least one entry in the list.', 's-edv-mail') : __('Choose an action for the selected entries.', 's-edv-mail'));
            self::back(Admin::LOG, $view);
        }
        if ($operation === 'resend' && count($ids) > self::BULK_RESEND_LIMIT) {
            /* translators: %d: maximum number of emails. */
            Admin::notice('error', sprintf(__('You can send at most %d emails again in one step.', 's-edv-mail'), self::BULK_RESEND_LIMIT));
            self::back(Admin::LOG, $view);
        }
        $done = 0;
        $queued = 0;
        foreach (array_slice($ids, 0, Log::PER_PAGE) as $id) {
            $entry = Log::entry($id);
            if (!$entry) {
                continue;
            }
            if ($operation === 'delete') {
                $done += Log::delete($id) ? 1 : 0;
                continue;
            }
            $result = self::resend($entry, Vault::open((string) (Log::details($entry)['sealed'] ?? '')));
            if ($result !== 'failed') {
                Log::note_resent((int) $entry['id'], $result);
            }
            $done += $result === 'sent' ? 1 : 0;
            $queued += $result === 'queued' ? 1 : 0;
        }
        $skipped = count($ids) - $done - $queued;
        Admin::notice($skipped === 0 ? 'success' : 'warning', $operation === 'delete'
            /* translators: 1: number of deleted entries, 2: number of skipped entries. */
            ? sprintf(__('Deleted: %1$d. Skipped: %2$d.', 's-edv-mail'), $done, $skipped)
            /* translators: 1: number of emails sent again, 2: number of emails waiting in the queue, 3: number of skipped emails. */
            : sprintf(__('Accepted again: %1$d. Waiting in the queue: %2$d. Skipped: %3$d. Only emails with archived content can be sent again.', 's-edv-mail'), $done, $queued, $skipped));
        self::back(Admin::LOG, $view);
    }

    /**
     * Sends the encrypted settings file to the browser.
     */
    public static function export(): void
    {
        self::guard('s_edv_mail_export');
        $passphrase = self::passphrase();
        $problem = Transfer::export_problem() !== '' ? Transfer::export_problem() : Transfer::passphrase_problem($passphrase);
        $file = $problem === '' ? Transfer::export($passphrase) : '';
        if ($file === '') {
            Admin::notice('error', $problem !== '' ? $problem : __('The settings file could not be created.', 's-edv-mail'));
            self::back(Admin::OPTIONS);
        }
        nocache_headers();
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="s-edv-mail-settings.json"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download, the content is JSON with encrypted data.
        echo $file;
        exit;
    }

    /**
     * Imports an uploaded settings file. A file that is refused changes nothing.
     */
    public static function import(): void
    {
        self::guard('s_edv_mail_import');
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by guard(), the upload is only read and its content is validated by Transfer::import().
        $upload = isset($_FILES['settings_file']) && is_array($_FILES['settings_file']) ? $_FILES['settings_file'] : [];
        $path = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        // phpcs:enable
        $size = $path !== '' && is_uploaded_file($path) ? (int) filesize($path) : 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the uploaded file from the temporary folder of PHP.
        $content = $size > 0 && $size <= Transfer::MAX_BYTES ? file_get_contents($path) : false;
        if (Settings::sealing_problem() !== '') {
            Admin::notice('error', Settings::sealing_problem());
            self::back(Admin::OPTIONS);
        }
        $passphrase = self::passphrase();
        $refusal = match (true) {
            in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $size > Transfer::MAX_BYTES
                => __('The file is too large to be a settings file of Mail by Schönfelder EDV.', 's-edv-mail'),
            $error === UPLOAD_ERR_NO_FILE => __('Choose the settings file first.', 's-edv-mail'),
            $error !== UPLOAD_ERR_OK || $path === '' => __('The file could not be uploaded. Try again.', 's-edv-mail'),
            !is_string($content) || !Transfer::recognizes($content) => __('This file is not a settings file of Mail by Schönfelder EDV.', 's-edv-mail'),
            $passphrase === '' => __('Enter the passphrase that was chosen for the export.', 's-edv-mail'),
            default => '',
        };
        $result = $refusal === '' ? Transfer::import($content, $passphrase, absint(self::text('lost'))) : ['state' => 'unreadable'];
        if ($result['state'] === 'unreadable') {
            Admin::notice('error', ($refusal !== '' ? $refusal : __('The passphrase does not fit this file, or the file was changed after the export.', 's-edv-mail')) . ' ' . __('Nothing was changed.', 's-edv-mail'));
            self::back(Admin::OPTIONS);
        }
        if ($result['state'] === 'refused') {
            Admin::notice('error', __('The settings file was not imported. Nothing was changed. These points do not fit this website:', 's-edv-mail'));
            foreach (array_slice($result['problems'], 0, 50) as $problem) {
                Admin::notice('warning', $problem);
            }
            self::back(Admin::OPTIONS);
        }
        if ($result['state'] === 'confirm') {
            Admin::notice('warning', Queue::lost_text($result['lost']) . ' ' . __('Nothing was changed yet. To import the file anyway, choose it again and confirm the deletion.', 's-edv-mail'));
            self::back(Admin::OPTIONS, ['lost' => $result['lost']], 's-edv-mail-settings-file');
        }
        if ($result['state'] !== 'done') {
            Admin::notice('error', $result['state'] === 'failed'
                ? __('The import was interrupted. The former settings were restored.', 's-edv-mail')
                : __('The import was interrupted and the former settings could not be restored completely. Check all tabs before you turn on sending.', 's-edv-mail'));
            self::back(Admin::OPTIONS);
        }
        Admin::notice('success', SiteCopy::state() === 'copy'
            ? __('The settings were imported. Sending through Mail by Schönfelder EDV is off. Check the connection, turn sending on and send a test email.', 's-edv-mail')
            : __('The settings were imported. Sending through Mail by Schönfelder EDV is off. Until you turn it on again, WordPress sends its emails on its own, as without this plugin. Check the connection, turn sending on and send a test email.', 's-edv-mail'));
        if (Queue::retention_warning() !== '') {
            Admin::notice('warning', Queue::retention_warning());
        }
        if (Settings::oauth(false) !== [] && Settings::oauth() === []) {
            Admin::notice('warning', __('This website is not connected to the Google or Microsoft account yet. Use “Connect account” below, a connection only counts for one website.', 's-edv-mail'));
        }
        foreach ($result['notes'] as $note) {
            Admin::notice('warning', $note);
        }
        self::back(Admin::SETUP);
    }

    /**
     * Sends the email log with the current filter and search as a CSV file. It is read in steps of 200 entries.
     */
    public static function csv(): void
    {
        self::guard('s_edv_mail_csv');
        $status = sanitize_key(self::text('status'));
        $search = mb_substr(self::text('s'), 0, 100);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="s-edv-mail-email-log.csv"');
        // Excel recognises UTF-8 only by this mark at the beginning.
        echo "\xEF\xBB\xBF";
        $lines = [[
            __('Time (UTC)', 's-edv-mail'), __('Log number', 's-edv-mail'), __('Status', 's-edv-mail'),
            __('Recipients', 's-edv-mail'), __('Subject', 's-edv-mail'),
        ]];
        $cursor = PHP_INT_MAX;
        do {
            $rows = Log::export_rows($cursor, $status, $search);
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $lines[] = [Log::sent_time($row), $cursor, Log::status_label($row['failure']), self::cell(Log::direct_recipients($row)), self::cell($row['subject'])];
            }
            foreach ($lines as $line) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells are quoted by csv_line().
                echo self::csv_line($line);
            }
            $lines = [];
        } while (count($rows) === Log::EXPORT_BATCH);
        exit;
    }

    /**
     * Spreadsheet programs run cells that start with a formula character. Depending on the program a cell
     * can also start after a separator or a line break inside the value. Line breaks and control characters
     * are therefore removed, and an apostrophe is put in front of every formula character at such a place.
     */
    private static function cell(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));
        return (string) preg_replace('/(^|[;,|])([\s"]*)(?=[=+@-])/', "$1$2'", $value);
    }

    /**
     * One line of the CSV file with quoted cells. Values taken from an email have to pass cell() first.
     */
    private static function csv_line(array $cells): string
    {
        return implode(';', array_map(
            static fn($cell): string => '"' . str_replace('"', '""', (string) $cell) . '"',
            $cells
        )) . "\r\n";
    }

    /**
     * Creates or removes the access token for delivery feedback. A new token is kept encrypted for two minutes, so the
     * options screen can show it once.
     */
    public static function token(): void
    {
        self::guard('s_edv_mail_token');
        if (self::text('operation') === 'revoke') {
            Delivery::revoke();
            Admin::notice('success', __('The access token was removed. Delivery feedback is turned off.', 's-edv-mail'));
        } elseif (Settings::sealing_problem() !== '') {
            // A new token replaces the old one at once, so it is only created when it can be shown afterwards.
            Admin::notice('error', Settings::sealing_problem());
        } else {
            set_transient(self::TOKEN_ONCE . get_current_user_id(), Vault::lock(Delivery::generate()), 2 * MINUTE_IN_SECONDS);
        }
        self::back(Admin::OPTIONS);
    }

    /**
     * Checks the DNS entries of the sender domain. The result stands in its card.
     */
    public static function dns(): void
    {
        self::guard('s_edv_mail_dns');
        if (DnsCheck::run() === []) {
            Admin::notice('warning', __('The domain of the sender address has no public DNS records that could be checked.', 's-edv-mail'));
        }
        self::back(Admin::SETUP, [], 's-edv-mail-dns');
    }

    /**
     * Takes over the connection of another mail plugin. The form only names the plugin, its data is read again here.
     */
    public static function takeover(): void
    {
        self::guard('s_edv_mail_takeover');
        $plugin = sanitize_key(self::text('plugin'));
        $found = Takeover::found()[$plugin] ?? null;
        $problems = Takeover::take($plugin);
        if ($found !== null && $found['password'] === 'missing' && !Settings::ready() && Settings::get()['host'] === $found['host']) {
            /* translators: %s: name of a mail plugin. */
            $problems = [sprintf(__('Server and sender were taken over from %s. Its password cannot be read, so enter it below and save.', 's-edv-mail'), $found['label'])];
        }
        foreach ($problems as $problem) {
            Admin::notice('warning', $problem);
        }
        if ($problems) {
            self::back(Admin::SETUP);
        }
        /* translators: %s: name of a mail plugin. */
        Admin::notice('success', sprintf(__('The connection of %s was taken over. If the other plugin is still active, deactivate it under “Plugins” first. Its settings stay stored. Then send a test email.', 's-edv-mail'), $found['label']), [], 'test');
        self::back(Admin::SETUP, [], 's-edv-mail-test');
    }

    /**
     * Stores the answer whether this website is a test copy. A copy drops its waiting emails, so their number has to be
     * the one the user has seen.
     */
    public static function site(): void
    {
        self::guard('s_edv_mail_site');
        $answer = self::text('answer');
        if (!in_array($answer, ['copy', 'live'], true)) {
            wp_die(esc_html__('Unknown form.', 's-edv-mail'), '', ['response' => 400]);
        }
        $waiting = $answer === 'copy' ? Queue::waiting() : 0;
        if ($waiting > 0 && absint(self::text('confirmed')) !== $waiting) {
            /* translators: %s: number of emails. */
            Admin::notice('warning', sprintf(_n('The number of waiting emails has changed. %s email would be deleted without being sent. Nothing was changed yet, confirm again.', 'The number of waiting emails has changed. %s emails would be deleted without being sent. Nothing was changed yet, confirm again.', $waiting, 's-edv-mail'), number_format_i18n($waiting)));
            self::back(Admin::SETUP);
        }
        if (!SiteCopy::answer($answer === 'copy')) {
            Admin::notice('error', __('The answer could not be stored. Nothing was changed.', 's-edv-mail'));
            self::back(Admin::SETUP);
        }
        $text = match (true) {
            $answer === 'copy' => __('This website is now marked as a test copy.', 's-edv-mail'),
            !Settings::enabled() => __('This website is marked as the live website. Sending is off, so waiting emails stay in the queue.', 's-edv-mail'),
            default => __('This website sends emails again. Waiting emails that are not too old go out with the next runs of the background task, within the send limit.', 's-edv-mail'),
        };
        if ($waiting > 0) {
            /* translators: %s: number of emails. */
            $text .= ' ' . sprintf(_n('%s waiting email was deleted without being sent.', '%s waiting emails were deleted without being sent.', $waiting, 's-edv-mail'), number_format_i18n($waiting));
        }
        Admin::notice('success', $text);
        self::back(Admin::SETUP);
    }

    /**
     * Releases a blocked address.
     */
    public static function release(): void
    {
        self::guard('s_edv_mail_release');
        $released = Blocked::release(absint(self::text('blocked')));
        Admin::notice($released ? 'success' : 'error', $released
            ? __('The address was released and gets emails again.', 's-edv-mail')
            : __('The address could not be released.', 's-edv-mail'));
        self::back(Admin::LOG, [], 's-edv-mail-blocked');
    }

    /**
     * Saves the network defaults. Only network administrators may do this.
     */
    public static function network(): void
    {
        if (!current_user_can('manage_network_options')) {
            wp_die(esc_html__('You are not allowed to manage the network settings.', 's-edv-mail'), '', ['response' => 403]);
        }
        check_admin_referer('s_edv_mail_network');
        $problems = Settings::save_network(self::fields('s_edv_mail'));
        foreach ($problems as $problem) {
            Admin::notice('error', $problem);
        }
        if (!$problems) {
            Admin::notice('success', __('Network defaults saved.', 's-edv-mail'));
        }
        wp_safe_redirect(network_admin_url('settings.php?page=' . Admin::SETUP));
        exit;
    }
}
