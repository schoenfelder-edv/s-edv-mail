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
    /**
     * YouTube ID and length of the video tutorial for every topic, in German and in English.
     */
    private const VIDEOS = [
        'method' => ['de' => ['i5ZXaetPTeg', '1:50'], 'en' => ['wOuIm_AkcP8', '1:38']],
        'encryption' => ['de' => ['FCcKKqt68bE', '1:46'], 'en' => ['jl2DYq9qY-k', '1:41']],
        'signin' => ['de' => ['f1qVqxjyw_0', '1:35'], 'en' => ['MBogq3m9dEo', '1:29']],
        'sender' => ['de' => ['gL0TJwdBH9c', '1:20'], 'en' => ['3B4w7MPSqN0', '1:12']],
        'test' => ['de' => ['8SX7jW3TdgA', '1:25'], 'en' => ['uN1ym6dc7Qc', '1:13']],
        'service' => ['de' => ['Viu5pqYdOA8', '1:21'], 'en' => ['f0suGA-9SnI', '1:14']],
        'microsoft' => ['de' => ['MHvNBHaOio0', '2:30'], 'en' => ['2epaul6JAoQ', '2:18']],
        'google' => ['de' => ['xK7Ih_sELmQ', '2:04'], 'en' => ['l3_bAQNdLvs', '1:53']],
        'backup' => ['de' => ['e4JinC3n2jI', '1:31'], 'en' => ['6exdrgk7xdE', '1:21']],
        'routes' => ['de' => ['Mj08JdnMgDA', '1:26'], 'en' => ['N8p4Jb0zcgQ', '1:19']],
        'failure' => ['de' => ['nsc5IeJvHpg', '1:27'], 'en' => ['_Ty7i2XRbbE', '1:18']],
        'archive' => ['de' => ['NIKFLim46O4', '1:12'], 'en' => ['NvLhPZT6x-o', '1:06']],
        'alerts' => ['de' => ['KoRafXJidXA', '1:11'], 'en' => ['q0Ky1svU7XE', '1:04']],
        'telegram' => ['de' => ['cBIK9oIz_yw', '1:31'], 'en' => ['COD0NMxA5-I', '1:20']],
        'chat' => ['de' => ['xgd799BPhlk', '1:16'], 'en' => ['rnYJxgSfyoY', '1:07']],
        'sms' => ['de' => ['AWH87Y5iV5Q', '1:23'], 'en' => ['0W2zYtOYTIQ', '1:13']],
        'queue' => ['de' => ['GPLnl4e-PSI', '1:32'], 'en' => ['Rb52_4hhpLA', '1:20']],
        'transfer' => ['de' => ['JlTMzBaPBpY', '1:45'], 'en' => ['Xi06cutjW5g', '1:28']],
        'tracking' => ['de' => ['ruvAw9KMOSI', '1:24'], 'en' => ['8DMdgxvdzx8', '1:16']],
        'delivery' => ['de' => ['NWU_IikLjwA', '1:36'], 'en' => ['eOQFaDDxatA', '1:27']],
    ];

    private static int $count = 0;

    /**
     * Title, explanation and steps of every topic.
     */
    private static function topics(): array
    {
        return [
            'method' => [
                __('Which sending method fits', 's-edv-mail'),
                __('Use the SMTP server of your mailbox if you already have one at your hosting provider, at Microsoft 365 or at Google. Use a mail service for many emails or when the hosting provider blocks mail ports. The mail function of the web server is the last resort: many receivers sort these emails out as spam.', 's-edv-mail'),
                [],
            ],
            'encryption' => [
                __('Encryption and port', 's-edv-mail'),
                __('Both kinds encrypt the connection. They only start it differently. Use the values your provider names.', 's-edv-mail'),
                [
                    __('STARTTLS with port 587: used by most providers.', 's-edv-mail'),
                    __('SSL/TLS with port 465: use it when your provider names port 465.', 's-edv-mail'),
                    __('Other port: only when your provider names another one, for example 2525. You then also choose the encryption.', 's-edv-mail'),
                    __('None: only for a mail relay on this server or in your network. A password is never sent without encryption to another server.', 's-edv-mail'),
                ],
            ],
            'signin' => [
                __('How the website signs in', 's-edv-mail'),
                __('The mail server only accepts emails from someone who signs in.', 's-edv-mail'),
                [
                    __('User name and password: the sign-in details of the mailbox. With two-step verification, many providers need an app password that you create in the security settings of your account.', 's-edv-mail'),
                    __('Google or Microsoft account: you sign in once at Google or Microsoft, and no password is stored. You need your own app at the provider. After you save, the help at “Account connection” shows the steps.', 's-edv-mail'),
                    __('No sign-in: only for a relay on this server or in your network that accepts emails without sign-in.', 's-edv-mail'),
                ],
            ],
            'microsoft' => [
                __('Connect a Microsoft account', 's-edv-mail'),
                __('You register a small app at Microsoft once. The website then signs in with it, without storing the password of the mailbox.', 's-edv-mail'),
                [
                    __('Open entra.microsoft.com, then App registrations, New registration.', 's-edv-mail'),
                    __('Under “Supported account types”, choose only your own organization (single tenant) for Microsoft 365, or only personal accounts for Outlook.com and Hotmail. After registering, open “Authentication”, add a redirect URI of the type “Web” and enter the “Redirect address” shown on this page.', 's-edv-mail'),
                    __('Under Certificates & secrets, create a client secret and copy its value right away. Microsoft shows it only once.', 's-edv-mail'),
                    __('Enter the application (client) ID, the client secret and the directory (tenant) ID here, then connect the account.', 's-edv-mail'),
                    __('Microsoft 365 only: an administrator turns on “Authenticated SMTP” for the mailbox in the Microsoft 365 admin center under Users, Active users, the name of the user, Mail, Manage email apps.', 's-edv-mail'),
                ],
            ],
            'google' => [
                __('Connect a Google account', 's-edv-mail'),
                __('You create a small app at Google once. The website then signs in with it, without storing the password of the account.', 's-edv-mail'),
                [
                    __('Open console.cloud.google.com and create a project.', 's-edv-mail'),
                    __('Under APIs & Services, set up the OAuth consent screen and set its publishing status to “In production”. Otherwise Google ends the connection after seven days.', 's-edv-mail'),
                    __('Under Credentials, create an OAuth client ID of the type Web application and add the address shown on this page as an authorized redirect URI.', 's-edv-mail'),
                    __('Enter client ID and client secret here, connect the account and sign in with the Gmail account that sends.', 's-edv-mail'),
                ],
            ],
            'service' => [
                __('Set up a mail service', 's-edv-mail'),
                __('A mail service sends over HTTPS. It needs a key and a sending domain that you have confirmed there.', 's-edv-mail'),
                [
                    __('Create an account at the service and confirm your sending domain there. The service shows the DNS records for it.', 's-edv-mail'),
                    __('Create a key with the right to send emails and paste it here. This page says where to find it.', 's-edv-mail'),
                    __('Use a sender address of the confirmed domain and send a test email.', 's-edv-mail'),
                ],
            ],
            'sender' => [
                __('Which sender address works', 's-edv-mail'),
                __('Receiving servers check whether your server may send for the domain of the sender address. If not, the email is rejected or ends up in spam.', 's-edv-mail'),
                [
                    __('Mailbox: use the address of the mailbox or an alias that your provider allows.', 's-edv-mail'),
                    __('Mail service: use an address of the domain you confirmed there.', 's-edv-mail'),
                    __('“Use this address for every email, even if a plugin sets another one” (expert view) replaces the sender that other plugins set, so that emails are not rejected. A reply address set by a form stays.', 's-edv-mail'),
                ],
            ],
            'test' => [
                __('Read the test result', 's-edv-mail'),
                __('The test shows every step from the connection to the handover of the email. The first red step names the problem, and the explanation below says what to do. “Accepted” means that the server took the email. Only the inbox itself shows whether it arrived there. The delivery feedback of a mail service shows whether the receiving server took it.', 's-edv-mail'),
                [],
            ],
            'backup' => [
                __('When the backup connection steps in', 's-edv-mail'),
                __('It takes over when an attempt fails and the server has certainly not accepted the email.', 's-edv-mail'),
                [
                    __('Open “Add a connection” and enter a second connection, ideally at another provider.', 's-edv-mail'),
                    __('Tick “Use as backup connection” there and save. A connection that already exists is chosen here.', 's-edv-mail'),
                    __('The email log marks every email that went out through the backup connection. If alerts are set up, an alert tells you as well.', 's-edv-mail'),
                ],
            ],
            'routes' => [
                __('Send certain emails another way', 's-edv-mail'),
                __('A rule sends matching emails through another connection, for example invoices of the shop through a mail service.', 's-edv-mail'),
                [
                    __('Choose what the rule checks: recipient, domain, subject, message, sender address or the sending plugin or theme.', 's-edv-mail'),
                    __('Enter the text to look for and choose the connection.', 's-edv-mail'),
                    __('The rules are checked from top to bottom. The first match decides.', 's-edv-mail'),
                ],
            ],
            'failure' => [
                __('What to do with a failed email', 's-edv-mail'),
                __('The explanation names the cause in plain words. The steps below it say what to do.', 's-edv-mail'),
                [
                    __('Fix the cause, for example the password, the sender address or the recipient.', 's-edv-mail'),
                    __('Send a test email. The button for it is in the “Overview” tab.', 's-edv-mail'),
                    __('Then use “Send again” at the top of the entry, if the content of the email was kept. It goes to the original recipients again. If the result is unclear, first check the log of your mail provider or ask the recipient.', 's-edv-mail'),
                ],
            ],
            'alerts' => [
                __('How alerts work', 's-edv-mail'),
                __('Mail by Schönfelder EDV reports failed emails, the use of the backup connection and undeliverable emails that a mail service reports. Test emails never trigger an alert, because their result is shown at once.', 's-edv-mail'),
                [
                    __('Send alert emails through another connection than the main one, so they also arrive when the main server is down.', 's-edv-mail'),
                    __('Check every channel in the “Alerts” tab with “Send test alert”.', 's-edv-mail'),
                    sprintf(
                        /* translators: 1: number of minutes, 2: number of minutes for SMS. */
                        __('After a successful alert at least %1$d minutes pass before the next one of the same channel, %2$d minutes for SMS. Events in between are reported together.', 's-edv-mail'),
                        Alerts::interval('email'),
                        Alerts::interval('sms'),
                    ),
                    __('If a channel refuses an alert, the next tries follow after 2, 4, 8, 16 and 32 minutes, then once an hour. The other channels are not affected.', 's-edv-mail'),
                ],
            ],
            'chat' => [
                __('Where to find the webhook address', 's-edv-mail'),
                __('Each chat service creates the address in the settings of the channel.', 's-edv-mail'),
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
                __('The log always keeps the sender, recipient, Cc, Bcc and reply addresses, times, status, sending plugin or theme, connection, number of attachments and, for shop emails, the order number, and the subject unless you turn it off. These details are not encrypted. With the archive the log also keeps the text and the attachments, encrypted, so you can view, send again and export an email. Emails in the queue are stored encrypted until they are sent.', 's-edv-mail'),
                [
                    __('WordPress emails with reset links, confirmation links or sign-in details are never archived. Other plugins can mark their own emails in the same way.', 's-edv-mail'),
                    __('Entries older than the chosen time are deleted automatically. An email that still waits in the queue at that time is deleted too and is not sent.', 's-edv-mail'),
                ],
            ],
            'queue' => [
                __('Queue and send limit', 's-edv-mail'),
                __('With the queue the page does not wait for the mail server. The emails go out in the background. How soon depends on the background task of WordPress, the number of waiting emails and the send limit.', 's-edv-mail'),
                [
                    __('Send limit: at most this many emails per period. Any further emails wait for a later period, even if the queue is off. Periods begin at fixed times in UTC: a week on Monday, a month on the 1st. When one period ends and the next begins, twice the number can go out within a short time. So stay below the limit of your provider and leave room for everything else that sends through the same mailbox.', 's-edv-mail'),
                    sprintf(
                        /* translators: %s: number of emails. */
                        __('Order: WordPress emails go first, then those of shop plugins. All other plugins and themes take turns. One plugin or theme can have at most %s emails waiting in each of these groups.', 's-edv-mail'),
                        number_format_i18n(Queue::source_limit()),
                    ),
                    __('WordPress emails with reset links, confirmation links or sign-in details never wait and are not counted.', 's-edv-mail'),
                    __('An email that waits longer than three days is not sent. With a send limit it may wait one period longer. The email log reports such emails.', 's-edv-mail'),
                ],
            ],
            'tracking' => [
                __('Opens and clicks', 's-edv-mail'),
                __('Measuring needs the consent of the recipient. Mail by Schönfelder EDV only measures emails that another plugin marks and confirms through the filters. It stores one signal per email, without IP address and without browser data. An open signal does not prove that somebody read the email.', 's-edv-mail'),
                [],
            ],
            'transfer' => [
                __('Move the settings to another website', 's-edv-mail'),
                __('The file is encrypted. Nobody can open it without the passphrase, so keep the passphrase safe.', 's-edv-mail'),
                [
                    __('Enter a passphrase of at least 12 characters and download the settings file.', 's-edv-mail'),
                    __('On the other website, install Mail by Schönfelder EDV. Choose the file there in the “Options” tab under “Import settings” and enter the passphrase.', 's-edv-mail'),
                    __('Check the settings and connect a Google or Microsoft account again. Until you turn on sending in the “Setup” tab, WordPress sends emails in its own way.', 's-edv-mail'),
                ],
            ],
            'delivery' => [
                __('Delivery feedback for developers', 's-edv-mail'),
                __('A mail service or your own mail server reports here what happened to an email after the handover.', 's-edv-mail'),
                [
                    __('Create an access token. It is shown only once. The website must run over HTTPS.', 's-edv-mail'),
                    __('Let the service send a POST request to the address with the header Authorization: Bearer and the token.', 's-edv-mail'),
                    __('The email log then shows whether an email was delivered, delayed or undeliverable according to the mail service.', 's-edv-mail'),
                ],
            ],
        ];
    }

    /**
     * Prints the link to the video tutorial of a topic: German for a German dashboard, English for all others.
     *
     * It is a plain link. Nothing is loaded from YouTube before the click.
     */
    private static function video_link(string $topic): void
    {
        $locale = get_user_locale();
        $language = preg_match('/^de(_|$)/', $locale) ? 'de' : 'en';
        [$id, $length] = self::VIDEOS[$topic][$language];
        /* translators: %s: length of the video, for example 1:46. */
        $label = __('Watch video tutorial (%s min)', 's-edv-mail');
        if ($language === 'en' && !preg_match('/^en(_|$)/', $locale)) {
            /* translators: %s: length of the video, for example 1:46. For languages without a video of their own. */
            $label = __('Watch video tutorial in English (%s min)', 's-edv-mail');
        }
        ?>
        <a class="s-edv-mail-popover-video" href="<?php echo esc_url('https://youtu.be/' . $id); ?>" hreflang="<?php echo esc_attr($language); ?>" target="_blank" rel="noopener noreferrer">
            <svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="10" fill="currentColor"/><path d="M8 6v8l6-4z" fill="#fff"/></svg>
            <span><?php echo esc_html(sprintf($label, $length)); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 's-edv-mail'); ?></span></span>
        </a>
        <?php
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
        $id = 's-edv-mail-help-' . $topic . '-' . ++self::$count;
        ?>
        <span class="s-edv-mail-help-wrap hide-if-no-js">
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
                <?php self::video_link($topic); ?>
            </span>
        </span>
        <?php
    }
}
