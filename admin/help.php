<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Help next to cards and fields: a small info button opens a panel with an explanation and the steps.
 */
final class Help
{
    private static int $count = 0;

    /**
     * Title, explanation and steps of every topic.
     */
    private static function topics(): array
    {
        return [
            'method' => [
                __('Which sending method fits', 's-edv-mail'),
                __('Use the SMTP server of your mailbox if you already have one at your hosting company, at Microsoft 365 or at Google. Use a mail service for many emails or when the hosting company blocks mail ports. The mail function of the web server is the last resort: many receivers sort these emails out as spam.', 's-edv-mail'),
                [],
            ],
            'encryption' => [
                __('Encryption and port', 's-edv-mail'),
                __('Both kinds encrypt the connection, they only start it differently. Take the values your provider names.', 's-edv-mail'),
                [
                    __('STARTTLS with port 587: used by most providers.', 's-edv-mail'),
                    __('SSL/TLS with port 465: use it when your provider names port 465.', 's-edv-mail'),
                    __('None: only for a mail relay on this server. A password is never sent without encryption to another server.', 's-edv-mail'),
                ],
            ],
            'signin' => [
                __('How the website signs in', 's-edv-mail'),
                __('The mail server only accepts emails from someone who signs in.', 's-edv-mail'),
                [
                    __('User name and password: the sign-in data of the mailbox. With two-step sign-in, many providers need an app password that you create in the security settings of your account.', 's-edv-mail'),
                    __('Google or Microsoft account: you sign in once at Google or Microsoft, no password is stored. You need your own app at the provider, the help at “Account connection” shows the steps.', 's-edv-mail'),
                    __('No sign-in: only for a relay on this server or in your network that accepts emails without sign-in.', 's-edv-mail'),
                ],
            ],
            'microsoft' => [
                __('Connect a Microsoft account', 's-edv-mail'),
                __('You register a small app at Microsoft once. The website then signs in with it, without storing the password of the mailbox.', 's-edv-mail'),
                [
                    __('Open entra.microsoft.com, then App registrations, New registration.', 's-edv-mail'),
                    __('Microsoft 365: choose accounts in this organizational directory only. Outlook.com or Hotmail: choose personal Microsoft accounts. As redirect address choose Web and paste the address shown on this page.', 's-edv-mail'),
                    __('Under Certificates & secrets, create a client secret and copy its value right away, Microsoft shows it only once.', 's-edv-mail'),
                    __('Enter the application (client) ID, the secret and the directory (tenant) ID here, save, then click “Connect account”.', 's-edv-mail'),
                    __('Microsoft 365 only: an administrator turns on “Authenticated SMTP” for the mailbox in the Microsoft 365 admin center under Users, Active users, the name of the user, Mail, Manage email apps.', 's-edv-mail'),
                ],
            ],
            'google' => [
                __('Connect a Google account', 's-edv-mail'),
                __('You create a small app at Google once. The website then signs in with it, without storing the password of the account.', 's-edv-mail'),
                [
                    __('Open console.cloud.google.com and create a project.', 's-edv-mail'),
                    __('Under APIs & Services, set up the OAuth consent screen and set its publishing status to “In production”. Otherwise Google ends the connection after seven days.', 's-edv-mail'),
                    __('Under Credentials, create an OAuth client ID of the type Web application and add the address shown on this page as authorized redirect URI.', 's-edv-mail'),
                    __('Enter client ID and client secret here, save, then click “Connect account” and sign in with the Gmail account that sends.', 's-edv-mail'),
                ],
            ],
            'service' => [
                __('Set up a mail service', 's-edv-mail'),
                __('A mail service sends over HTTPS. It needs a key and a sender domain that you have confirmed there.', 's-edv-mail'),
                [
                    __('Create an account at the service and confirm your sending domain there. The service shows the DNS entries for it.', 's-edv-mail'),
                    __('Create a key with the right to send emails and paste it here. “Where to find the key” names the place.', 's-edv-mail'),
                    __('Use a sender address of the confirmed domain and send a test email.', 's-edv-mail'),
                ],
            ],
            'sender' => [
                __('Which sender address works', 's-edv-mail'),
                __('Receiving servers check whether your server may send for the domain of the sender address. If not, the email is rejected or ends up in spam.', 's-edv-mail'),
                [
                    __('Mailbox: use the address of the mailbox or an alias that your provider allows.', 's-edv-mail'),
                    __('Mail service: use an address of the domain you confirmed there.', 's-edv-mail'),
                    __('“Use this address for every email” stops plugins from sending with addresses that would be rejected.', 's-edv-mail'),
                ],
            ],
            'test' => [
                __('Read the test result', 's-edv-mail'),
                __('The test shows every step from the connection to the handover of the email. The first red step names the problem, the explanation below says what to do. “Accepted” means that the server took the email. Whether it reached the inbox only the inbox shows, or the delivery feedback of a mail service.', 's-edv-mail'),
                [],
            ],
            'backup' => [
                __('When the backup connection steps in', 's-edv-mail'),
                __('It sends an email when the first attempt fails before the email was handed over.', 's-edv-mail'),
                [
                    __('Add a second connection under “Additional connections”, best at another provider.', 's-edv-mail'),
                    __('Choose it here as backup connection and save.', 's-edv-mail'),
                    __('The email log marks every email that went out through the backup connection, and an alert tells you.', 's-edv-mail'),
                ],
            ],
            'routes' => [
                __('Send certain emails another way', 's-edv-mail'),
                __('A rule sends matching emails through another connection, for example invoices of the shop through a mail service.', 's-edv-mail'),
                [
                    __('Choose what the rule checks: recipient, domain, subject, message, sender address or the plugin that sends.', 's-edv-mail'),
                    __('Enter the text to look for and choose the connection.', 's-edv-mail'),
                    __('The rules are checked from top to bottom, the first match decides.', 's-edv-mail'),
                ],
            ],
            'failure' => [
                __('What to do with a failed email', 's-edv-mail'),
                __('The explanation names the cause in plain words, the steps show where sending stopped.', 's-edv-mail'),
                [
                    __('Fix the cause, for example the password, the sender address or the recipient.', 's-edv-mail'),
                    __('Send a test email from the Setup tab.', 's-edv-mail'),
                    __('Then send this email again under Actions. With an archived text it goes to the original recipients again.', 's-edv-mail'),
                ],
            ],
            'alerts' => [
                __('How alerts work', 's-edv-mail'),
                __('S-EDV Mail reports failed emails, the use of the backup connection and bounces reported by a mail service. If a channel keeps failing, it waits longer before the next try.', 's-edv-mail'),
                [
                    __('Send alert emails through another connection than the main one, so they also arrive when the main server is down.', 's-edv-mail'),
                    __('Check every channel with “Send test alert” in the list of active channels.', 's-edv-mail'),
                    sprintf(
                        /* translators: 1: number of minutes, 2: number of minutes for SMS. */
                        __('At least %1$d minutes lie between two alerts of one channel, %2$d minutes for SMS. Failures in between are reported together.', 's-edv-mail'),
                        Alerts::interval('email'),
                        Alerts::interval('sms')
                    ),
                ],
            ],
            'chat' => [
                __('Where to find the webhook address', 's-edv-mail'),
                __('Every chat creates the address in the settings of the channel.', 's-edv-mail'),
                [
                    __('Slack: create an app with Incoming Webhooks and copy the webhook URL.', 's-edv-mail'),
                    __('Microsoft Teams: add a workflow for webhook requests to the channel and copy its address.', 's-edv-mail'),
                    __('Discord: channel settings, Integrations, Webhooks, New Webhook, copy the URL.', 's-edv-mail'),
                    __('Own webhook: receives a JSON document. The bearer token arrives in the Authorization header.', 's-edv-mail'),
                ],
            ],
            'sms' => [
                __('SMS through Twilio', 's-edv-mail'),
                __('Twilio charges every SMS to your account.', 's-edv-mail'),
                [
                    __('Copy the Account SID and the Auth token from the start page of the Twilio console.', 's-edv-mail'),
                    __('Sender number: a Twilio number that can send SMS.', 's-edv-mail'),
                    __('Recipient number: your mobile number with country code, for example +491234567890.', 's-edv-mail'),
                ],
            ],
            'telegram' => [
                __('Set up Telegram', 's-edv-mail'),
                __('Alerts come from your own bot. Telegram only delivers them after you have written to the bot once.', 's-edv-mail'),
                [
                    __('Open @BotFather in Telegram, send /newbot and follow the steps. BotFather answers with the bot token.', 's-edv-mail'),
                    __('Send your bot any message, or add it to the group.', 's-edv-mail'),
                    __('The chat ID is shown when you open api.telegram.org/bot followed by the token and /getUpdates in the browser. Group IDs start with a minus, those of large groups and channels with -100. A public channel can also be entered as @name.', 's-edv-mail'),
                ],
            ],
            'archive' => [
                __('What the log stores', 's-edv-mail'),
                __('Without archive the log keeps time, addresses, subject and status. With archive it also keeps the text and the attachments, encrypted, so you can view, send again and export an email.', 's-edv-mail'),
                [
                    __('Emails of WordPress with reset links, confirmation links or sign-in data are never archived.', 's-edv-mail'),
                    __('Entries older than the chosen time are deleted automatically.', 's-edv-mail'),
                ],
            ],
            'queue' => [
                __('Queue and send limit', 's-edv-mail'),
                __('With the queue the page does not wait for the mail server. The emails go out in the background within the next minute.', 's-edv-mail'),
                [
                    __('Send limit: at most this many emails per period, more wait for the next period.', 's-edv-mail'),
                    __('Order: emails of WordPress go first, then those of shop plugins. All other senders take turns, and one plugin or theme can have at most 500 emails waiting.', 's-edv-mail'),
                    __('Emails of WordPress with reset links or sign-in data never wait and are not counted.', 's-edv-mail'),
                    __('An email that waits longer than three days and one period is not sent. The email log reports it.', 's-edv-mail'),
                ],
            ],
            'tracking' => [
                __('Opens and clicks', 's-edv-mail'),
                __('Measuring needs the consent of the recipient. S-EDV Mail only measures emails that another plugin marks and confirms through the filters. It stores one signal per email, without IP address and without browser data.', 's-edv-mail'),
                [],
            ],
            'transfer' => [
                __('Move the settings to another website', 's-edv-mail'),
                __('The file is encrypted. Without the passphrase nobody can open it, keep it safe.', 's-edv-mail'),
                [
                    __('Enter a passphrase of at least 12 characters and download the settings file.', 's-edv-mail'),
                    __('On the other website, install S-EDV Mail, choose the file here and enter the passphrase.', 's-edv-mail'),
                    __('Check the settings, connect a Google or Microsoft account again, then turn on sending in the Setup tab.', 's-edv-mail'),
                ],
            ],
            'delivery' => [
                __('Delivery feedback for developers', 's-edv-mail'),
                __('A mail service or your own mail server reports here what happened to an email after the handover.', 's-edv-mail'),
                [
                    __('Create an access token. It is shown only once. The website must run over HTTPS.', 's-edv-mail'),
                    __('Let the service send a POST request to the address with the header Authorization: Bearer and the token.', 's-edv-mail'),
                    __('The email log then shows delivered, delayed or bounced.', 's-edv-mail'),
                ],
            ],
        ];
    }

    /**
     * Prints the info button and its panel for a topic.
     */
    public static function button(string $topic): void
    {
        static $topics = null;
        $topics ??= self::topics();
        if (!isset($topics[$topic])) {
            return;
        }
        [$title, $text, $steps] = $topics[$topic];
        $id = 's-edv-mail-help-' . $topic . '-' . (++self::$count);
        ?>
        <span class="s-edv-mail-help-wrap">
            <button type="button" class="s-edv-mail-info" aria-expanded="false" aria-controls="<?php echo esc_attr($id); ?>">
                <span aria-hidden="true">i</span>
                <span class="screen-reader-text">
                    <?php
                    /* translators: %s: title of the help topic. */
                    echo esc_html(sprintf(__('Help: %s', 's-edv-mail'), $title));
                    ?>
                </span>
            </button>
            <span class="s-edv-mail-popover" id="<?php echo esc_attr($id); ?>" role="dialog" aria-label="<?php echo esc_attr($title); ?>" hidden>
                <span class="s-edv-mail-popover-head">
                    <strong><?php echo esc_html($title); ?></strong>
                    <button type="button" class="s-edv-mail-popover-close">
                        <span aria-hidden="true">×</span>
                        <span class="screen-reader-text"><?php esc_html_e('Close help', 's-edv-mail'); ?></span>
                    </button>
                </span>
                <span class="s-edv-mail-popover-text"><?php echo esc_html($text); ?></span>
                <?php if ($steps) : ?>
                    <span class="s-edv-mail-popover-steps" role="list">
                        <?php foreach ($steps as $number => $step) : ?>
                            <span role="listitem"><span class="s-edv-mail-step-number" aria-hidden="true"><?php echo esc_html((string) ($number + 1)); ?></span><?php echo esc_html($step); ?></span>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
            </span>
        </span>
        <?php
    }
}
