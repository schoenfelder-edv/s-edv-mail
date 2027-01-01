<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The assistant that opens from the notice about a changed encryption key, for example after a backup was restored to another
 * website. It asks for the passwords and keys that can no longer be read, one place after the other, and leads to a test email.
 */
final class RenewPage
{
    /**
     * The place whose sign-in details the assistant asks for, or an empty string if it is not open or has nothing to do. After
     * a reload a place that is done by now is followed by the next open one.
     */
    public static function place(): string
    {
        $asked = Admin::query('renew');
        $open = $asked === '' || Vault::key_invalid() ? [] : self::order(Vault::unreadable());
        return in_array($asked, $open, true) ? $asked : $open[0] ?? '';
    }

    /**
     * The places in the order in which they are asked for. The main connection comes first, because nothing is sent without it.
     * A Google or Microsoft account comes last, because its sign-in leaves the assistant.
     */
    private static function order(array $places): array
    {
        $account = Settings::mailer() === Settings::SMTP && isset(Settings::OAUTH_HOSTS[Settings::get()['auth']]);
        $order = $account ? ['connections', 'alerts', 'main'] : ['main', 'connections', 'alerts'];
        return array_values(array_intersect($order, $places));
    }

    /**
     * All places of this run from the text that the address and the form carry along, so the number of steps stays the same
     * while they are done one by one.
     */
    private static function steps(string $carried): array
    {
        return self::order([...explode('-', $carried), ...Vault::unreadable()]);
    }

    /**
     * Address of the assistant at this place, by default at its beginning.
     */
    public static function url(string $place = '', string $carried = ''): string
    {
        $steps = self::steps($carried);
        return Admin::url(Admin::SETUP, [
            'renew' => $place !== '' ? $place : $steps[0] ?? '',
            'steps' => implode('-', $steps),
        ]) .
            '#' .
            GuidePage::NOW;
    }

    /**
     * The open place after $place, or an empty string if there is none.
     */
    public static function next(string $place, string $carried): string
    {
        $steps = self::steps($carried);
        $later = array_slice($steps, (int) array_search($place, $steps, true) + 1);
        return array_values(array_intersect($later, Vault::unreadable()))[0] ?? '';
    }

    /**
     * Names of the places.
     */
    private static function labels(): array
    {
        return [
            'main' => __('Main connection', 's-edv-mail'),
            'connections' => __('Additional connections', 's-edv-mail'),
            'alerts' => __('Alerts', 's-edv-mail'),
        ];
    }

    /**
     * Stores what was entered for a place. Returns the list of problems.
     */
    public static function save(string $place, array $input): array
    {
        return match ($place) {
            'main' => Settings::renew($input),
            'connections' => Connections::renew((array) ($input['connections'] ?? [])),
            'alerts' => Alerts::renew($input),
            default => [],
        };
    }

    /**
     * Prints the step for this place: the fields on the left, how far the assistant is on the right.
     */
    public static function render(string $place): void
    {
        $carried = Admin::query('steps');
        $steps = self::steps($carried);
        $account = $place === 'main' && in_array('oauth_refresh_token', Vault::unreadable_secrets()['main'], true);
        $next = self::next($place, $carried);
        ?>
        <div class="s-edv-mail-guide" data-step="renew">
            <section class="s-edv-mail-ask" id="<?php echo esc_attr(GuidePage::NOW); ?>">
                <?php
                // The test email is the last step.
                GuidePage::progress((int) array_search($place, $steps, true) + 1, count($steps) + 1);
                GuidePage::question(self::title($place), self::intro($place));
                Fields::form_open('s_edv_mail_renew', 's_edv_mail_renew', ['place' => $place, 'steps' => $carried]);
                ?>
                <table class="form-table" role="presentation"><tbody>
                    <?php $place === 'alerts' ? self::alert_fields() : ($place === 'connections' ? self::connection_fields() : self::main_fields()); ?>
                </tbody></table>
                <?php if ($account) : ?>
                    <p class="s-edv-mail-next"><?php esc_html_e('After that you sign in at the provider once more, so the account is connected again.', 's-edv-mail'); ?></p>
                <?php endif; ?>
                <div class="s-edv-mail-buttons">
                    <?php
                    submit_button(
                        $account
                            ? __('Save and connect account', 's-edv-mail')
                            : __('Save and continue', 's-edv-mail'),
                        'primary',
                        'submit',
                        false,
                    );
                    GuidePage::back(
                        $next !== '' ? self::url($next, $carried) : Admin::url(Admin::SETUP),
                        $next !== '' ? __('Skip', 's-edv-mail') : __('Later', 's-edv-mail'),
                    );
                    ?>
                </div>
                </form>
                <p class="s-edv-mail-muted"><?php esc_html_e('Content archived before the change stays encrypted and cannot be read. The entries of the email log are still there.', 's-edv-mail'); ?></p>
                <?php self::former_keys(); ?>
            </section>
            <?php self::side($steps, $place); ?>
        </div>
        <?php
    }

    /**
     * The question of a step.
     */
    private static function title(string $place): string
    {
        return match ($place) {
            'main' => __('Enter the sign-in details for sending again', 's-edv-mail'),
            'connections' => __('Enter the sign-in details of the additional connections again', 's-edv-mail'),
            default => __('Enter the sign-in details for alerts again', 's-edv-mail'),
        };
    }

    /**
     * What the user should know about a step. For the main connection it names the mailbox or service that is meant.
     */
    private static function intro(string $place): string
    {
        if ($place !== 'main') {
            return __('Everything else is still saved. What you no longer need can be removed here.', 's-edv-mail');
        }
        $settings = Settings::get();
        $service = Providers::all()[Settings::mailer()]['label'] ?? '';
        return ($service !== ''
            /* translators: %s: name of a mail service. */
            ? sprintf(__('This is about %s.', 's-edv-mail'), $service)
            /* translators: 1: name of the mail server, 2: user name of the mailbox. */
            : sprintf(__('This is about the mailbox %2$s at %1$s.', 's-edv-mail'), $settings['host'], $settings['username'])) .
            ' ' .
            __('Server, sender and all other settings are still saved.', 's-edv-mail');
    }

    /**
     * Prints the fields for the main connection.
     */
    private static function main_fields(): void
    {
        $settings = Settings::stored();
        if (in_array('oauth_refresh_token', Vault::unreadable_secrets()['main'], true)) {
            // On another website the address is a new one, and the provider refuses what it does not know.
            SetupPage::redirect_row($settings['auth'] === 'microsoft');
        }
        foreach (array_intersect_key(self::secrets(), array_flip(Vault::unreadable_secrets()['main'])) as $name => $label) {
            Fields::secret('s_edv_mail[' . $name . ']', $label, $settings[$name], ['required' => true]);
        }
    }

    /**
     * Prints the fields for the additional connections, each with a box that deletes the connection.
     */
    private static function connection_fields(): void
    {
        $stored = Connections::stored();
        foreach (Vault::unreadable_secrets()['connections'] as $key => $names) {
            $item = $stored[$key];
            foreach ($names as $position => $name) {
                $field = 's_edv_mail[connections][' . $key . ']';
                $first = [
                    'remove' => $field . '[delete]',
                    'description' => implode(' ', [
                        __('“Remove” deletes this connection.', 's-edv-mail'),
                        ...Connections::dependents($key),
                    ]),
                ];
                $account = implode(', ', array_filter([$item['username'] ?? '', $item['host'] ?? '']));
                Fields::secret(
                    $field . '[' . $name . ']',
                    $item['label'] . ': ' . self::secrets()[$name] . ($account !== '' ? ' (' . $account . ')' : ''),
                    $item[$name],
                    $position === 0 ? $first : [],
                );
            }
        }
    }

    /**
     * Prints the fields for the alert channels, each with a box that removes the channel.
     */
    private static function alert_fields(): void
    {
        $channels = Alerts::labels();
        foreach (Alerts::secrets() as $name => $sealed) {
            if (!in_array($name, Vault::unreadable_secrets()['alerts'], true)) {
                continue;
            }
            $channel = strtok($name, '_');
            [$label, $remove] = match ($name) {
                'telegram_token' => [__('Bot token', 's-edv-mail'), 'telegram_remove'],
                'sms_token' => [__('Auth token', 's-edv-mail'), 'sms_remove'],
                'webhook_token' => [__('Webhook bearer token', 's-edv-mail'), 'webhook_token_remove'],
                default => [__('Webhook address', 's-edv-mail'), $channel . '_remove'],
            };
            Fields::secret('s_edv_mail[' . $name . ']', $channels[$channel] . ': ' . $label, $sealed, [
                'remove' => 's_edv_mail[' . $remove . ']',
                'description' => match ($name) {
                    'telegram_token' => __('“Remove” also deletes the chat ID.', 's-edv-mail'),
                    'sms_token' => __('“Remove” also deletes the account SID and both numbers.', 's-edv-mail'),
                    default => '',
                },
            ]);
        }
    }

    /**
     * Labels of the passwords and keys of a connection that can be entered. The sign-in of an account is not among them.
     */
    private static function secrets(): array
    {
        return [
            'password' => __('Password', 's-edv-mail'),
            'api_key' => __('API key', 's-edv-mail'),
            'api_secret' => __('Secret key', 's-edv-mail'),
            'oauth_client_secret' => __('Client secret', 's-edv-mail'),
        ];
    }

    /**
     * Prints the way without entering anything, for people who still have the former wp-config.php.
     */
    private static function former_keys(): void
    {
        ?>
        <details class="s-edv-mail-more s-edv-mail-former">
            <summary><?php esc_html_e('Do you still have the former wp-config.php?', 's-edv-mail'); ?></summary>
            <p><?php esc_html_e('Then you do not have to enter anything, and archived emails can be read again as well:', 's-edv-mail'); ?></p>
            <ol class="s-edv-mail-steps">
                <li><?php esc_html_e('Make a copy of the current wp-config.php.', 's-edv-mail'); ?></li>
                <li><?php esc_html_e('Copy the lines with AUTH_KEY, SECURE_AUTH_KEY, AUTH_SALT and SECURE_AUTH_SALT from the former file into the current one, and S_EDV_MAIL_KEY if it is there.', 's-edv-mail'); ?></li>
                <li><?php esc_html_e('Sign in again. All users are signed out by this.', 's-edv-mail'); ?></li>
            </ol>
            <p><?php esc_html_e('Passwords you enter here before that, and what other plugins have encrypted since the change, cannot be read afterwards.', 's-edv-mail'); ?></p>
        </details>
        <?php
    }

    /**
     * Prints the list of the steps with their state next to the question.
     */
    private static function side(array $steps, string $place): void
    {
        $open = Vault::unreadable();
        $labels = array_intersect_key(self::labels(), array_flip($steps));
        ?>
        <div class="s-edv-mail-side">
            <div class="s-edv-mail-side-in">
                <div class="s-edv-mail-preview-card">
                    <p class="s-edv-mail-subject"><?php esc_html_e('New encryption key', 's-edv-mail'); ?></p>
                    <ol class="s-edv-mail-trail s-edv-mail-renewed">
                        <?php foreach ($steps as $step) : ?>
                            <li class="<?php echo in_array($step, $open, true) ? 'is-open' : 'is-done'; ?>"<?php echo $step === $place ? ' aria-current="step"' : ''; ?>>
                                <?php echo esc_html($labels[$step]); ?>
                                <span class="screen-reader-text">(<?php echo esc_html(in_array($step, $open, true) ? __('open', 's-edv-mail') : __('done', 's-edv-mail')); ?>)</span>
                            </li>
                        <?php endforeach; ?>
                        <li class="is-open">
                            <?php esc_html_e('Test email', 's-edv-mail'); ?>
                        </li>
                    </ol>
                </div>
            </div>
        </div>
        <?php
    }
}
