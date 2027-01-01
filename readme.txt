=== Schönfelder EDV Mail – SMTP & Email Log ===
Contributors: schoenfelderedv
Tags: smtp, email, email log, email delivery, mail queue
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Professional SMTP, email logging and delivery monitoring for WordPress. Reliable delivery, complete control. Free, no Pro version.

== Description ==

WordPress sends its emails with the mail function of the web server by default. Many of these emails end up in the spam folder or never arrive. Schönfelder EDV Mail hands every email to the SMTP server of your mailbox or to a mail service instead, with a proper sign-in and an encrypted connection.

If something fails, the plugin does not show a cryptic server answer. It says in plain words what happened, shows the step at which the sending stopped and lists what you can do now. The technical answer stays available for your provider.

Everything this plugin can do is part of the free plugin. There is no Pro version, no upsell and no feature that waits behind a licence key.

= Three ways to send =

* SMTP server: your hosting mailbox, Microsoft 365, Gmail and every other SMTP server. Presets for more than 20 providers fill in server, port and encryption
* Mail service over HTTPS: Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO and Resend with an API key. This also works when the hosting provider blocks mail ports
* Web server without SMTP: emails leave as they do without the plugin, but with log, queue and alerts

= Easy to start =

* The simple view leads through provider, sender, test email and alerts, one step after the other. It finds the provider by your email address
* The expert view shows all fields and tabs. Every user can switch views at the top right
* An overview shows the state of sending, the latest emails and the check of your DNS records
* Take over the connection of WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP or SureMail with one click, including the password where it can be read
* Check of the DNS records SPF and DMARC of your sender domain, and of DKIM for known providers, explained in plain words
* No mailbox and no mail service yet? A guide shows four mail services with a free plan
* A help panel next to the settings explains every topic and links to a short video tutorial, in German or in English

= Sending =

* STARTTLS and SSL/TLS. With both, the certificate of the server is always verified
* Sign-in with user name and password, or with a Google or Microsoft account through OAuth 2.0 (WordPress 6.9 or newer)
* Sender address and sender name for all emails, optionally forced
* Reply address, an address for undeliverable emails and a hidden copy of every email, except test emails and emails with sign-in links or keys
* Test email that shows step by step how far it got, also for every additional connection

= Help when something fails =

* Every failure is explained in plain words: what happened and what to do now
* Typical cases are recognised, for example a missing app password, a blocked port, a wrong server name, a sender address that was not confirmed, a send limit or an account that is not activated yet
* The same explanation appears at the test email, in the email log and in Site Health
* The technical answer of the server can be opened and passed on to the provider

= Reliability =

* Additional connections and a backup connection that takes over when sending fails before the email was handed over, for example when the server cannot be reached, refuses the sign-in or rejects the sender. SMTP servers and mail services can be combined
* Routing rules: send by subject, content, sending plugin or theme, sender, recipient or recipient domain through a chosen connection. Try them out without sending an email, except rules by content
* Queue that sends in the background, and a send limit per minute, hour, day, week or month. Emails above the limit wait encrypted for a later period, also when the queue is off. Periods are fixed and follow UTC. WordPress emails go first, then those of shops, and all other plugins and themes take turns, so one busy form cannot hold back the rest. Comment notices and notices about new registrations wait together with these
* Alerts for failed emails by email, Slack, Microsoft Teams, Discord, Telegram, webhook or SMS (Twilio), and a weekly report by email
* Site Health check
* Test copies stay quiet: when the address of the website changes, emails are held back until you say whether it is a test copy or a move. Password emails still go out. On a website marked as a test copy only test emails and password resets for administrators do
* Addresses that do not exist according to a mail service get no more emails until you release them, except password emails and test emails (needs the delivery feedback)
* Export and import of all settings as one file that is encrypted with your own passphrase

= Email log =

* Log with time, addresses including Cc, Bcc and reply addresses, subject, result, sending plugin or theme, connection and, with WooCommerce, the order number for every email. These details are not encrypted. Of attachments only the number is kept there
* Optional archive of content and attachments, stored encrypted
* Failed emails can be kept encrypted until they were sent again, also to a corrected address
* View, print, send again, forward, download as EML file, export as CSV
* Search by subject, address or order number
* Automatic deletion after 7 to 365 days. The deletion runs with the background task of WordPress and again when you shorten the storage time
* Delivery feedback (delivered, delayed, undeliverable) from your mail service through a REST endpoint
* Reports with emails per day, failures and delivery feedback
* Dashboard box with the emails of the last seven days

= WooCommerce and MainWP =

* WooCommerce: every order shows its emails with their state, and a button names the matching email and sends it to the customer again. Emails that still wait are shown too
* MainWP: see the state of all websites, send test emails and transfer the storage time and the WordPress notifications. Off by default, every website has to allow it. If a shorter storage time would delete waiting emails, their number has to be confirmed for each website. Sign-in details, recipients and content are never transferred

= Privacy and security =

* Passwords, tokens and archived content are encrypted with libsodium before they reach the database
* The password and the API key can also be set in wp-config.php
* A saved password is only sent to the server it was entered for. If you change the server, you enter it again
* WordPress emails with reset links, confirmation links or sign-in details are never archived and never queued. They are recognised by the WordPress function that sends them. Other plugins can mark their own emails with the filter `s_edv_mail_sensitive_mail`. An email of another plugin that only carries such a link in its text is not archived either, but it waits in the queue like any other email, so text from a visitor cannot get around the send limit
* Connected to the personal data export and erasure tools of WordPress. An erasure clears the log details of every email to this person for all of its recipients, and a waiting email is then not sent to anyone. Addresses inside the subject or the text are not searched
* Measuring opens and clicks is off by default and only works for emails that another plugin has marked after the recipient gave consent
* The plugin does not contact any server of the developer and does not collect usage data. “Report a problem” only opens a prepared email in your own mail program

= Languages =

English, German, French, Spanish, Italian and Dutch are included.

= Multisite =

The plugin can be activated for a whole network. Every website has its own settings and its own log. The network administrator can set default values for the server and sees the state of every website in one list.

In a network only network administrators see the plugin, its settings and the email log. With one switch in the network settings they can hand it to the administrators of the websites. Those can then only use the mail ports 25, 465, 587, 2465, 2525 and 2587, and all emails of their website, also those with reset links, go through the server they choose. When a website is deleted from the network, its email log, archive and queue are deleted with it, provided the plugin is activated for the whole network. If it is only activated on single websites, the tables of a deleted website stay until the plugin is uninstalled.

== External services ==

The plugin connects to the services below. Each connection only exists if you set it up yourself in the settings.

The guide for people without a mailbox links to the websites of Brevo, Mailjet, SMTP2GO and Resend. Nothing is loaded from there until you open a link.

The help panels link to video tutorials on YouTube, a service of Google. Nothing is loaded from there until you open a link. All tutorials: https://www.youtube.com/playlist?list=PLdgkwAfJHDe8 (English), https://www.youtube.com/playlist?list=PLG3Moi9g_bB8 (German)
Terms of service: https://www.youtube.com/t/terms
Privacy policy: https://policies.google.com/privacy

The check of the DNS records runs when you start it, after a successful test email and when WordPress checks the Site Health. It asks the name server that your web server uses anyway for the public records of your sender domain, of your mail server and of the names in the SPF record. If you send through an SMTP server, it also asks for the domain of your address for undeliverable emails. When the setup looks for your provider, it asks the same name server which mail server receives for the domain of the address you entered. No other service is involved.

If you use MainWP and allow it in the settings, your own MainWP dashboard can read the version, the state, the numbers of the last seven days and the time of the last email, send a test email and set the storage time and the WordPress notifications. Sign-in details, recipients and content are never transferred.

= Your SMTP server =

If you send through an SMTP server, every email that WordPress sends is handed to the SMTP server you enter in the settings, together with the sign-in details of your mailbox. Which company runs this server depends on your choice. Its terms and privacy policy apply.

= Mail services over HTTPS (optional) =

If you choose one of the mail services below as sending method or as an additional connection, every email that goes out through this connection is handed to the HTTPS interface of that service: sender, recipients, subject, content, attachments and extra headers, together with your API key for the sign-in, for Mailjet also the secret key. This happens each time WordPress sends an email through this connection. Nothing is sent to a service you have not chosen.

Brevo, `api.brevo.com`
Terms of service: https://www.brevo.com/legal/termsofuse/
Privacy policy: https://www.brevo.com/legal/privacypolicy/

Mailgun, `api.mailgun.net` or `api.eu.mailgun.net`
Terms of service: https://www.mailgun.com/legal/terms/
Privacy policy: https://www.mailgun.com/legal/privacy-policy/

SendGrid (Twilio), `api.sendgrid.com` or `api.eu.sendgrid.com`
Terms of service: https://www.twilio.com/en-us/legal/tos
Privacy policy: https://www.twilio.com/en-us/legal/privacy

Postmark (ActiveCampaign), `api.postmarkapp.com`
Terms of service: https://postmarkapp.com/terms-of-service
Privacy policy: https://www.activecampaign.com/legal/privacy-policy

Mailjet, `api.mailjet.com`
Terms of service: https://www.mailjet.com/legal/terms/
Privacy policy: https://www.mailjet.com/legal/privacy-policy/

SMTP2GO, `api.smtp2go.com` or `eu-api.smtp2go.com`
Terms of service: https://www.smtp2go.com/terms/
Privacy policy: https://www.smtp2go.com/privacy/

Resend, `api.resend.com`
Terms of service: https://resend.com/legal/terms-of-service
Privacy policy: https://resend.com/legal/privacy-policy

= Google (optional) =

If you choose the sign-in with a Google account, the plugin sends you to Google to grant access and exchanges the client ID, client secret, authorization code and refresh token of your own Google Cloud project with `accounts.google.com` and `oauth2.googleapis.com` to receive access tokens. This happens when you connect the account and whenever an access token expires. Emails are then sent through `smtp.gmail.com`.
Terms of service: https://policies.google.com/terms
Privacy policy: https://policies.google.com/privacy

= Microsoft (optional) =

If you choose the sign-in with a Microsoft account, the plugin sends you to Microsoft to grant access and exchanges the client ID, client secret, authorization code and refresh token of your own Microsoft Entra app with `login.microsoftonline.com` to receive access tokens. This happens when you connect the account and whenever an access token expires. Emails are then sent through `smtp.office365.com` or `smtp-mail.outlook.com`.
Terms of service: https://www.microsoft.com/servicesagreement
Privacy policy: https://privacy.microsoft.com/privacystatement

= Slack, Microsoft Teams and Discord (optional) =

If you enter the webhook address of a channel, the plugin sends a short alert text to this address when emails fail, when the backup connection was used or when a mail service reports an email as undeliverable. When you test a channel, the same address receives a test message with the address of your website. The text contains the address of your website, the number of events by category and a link to the log. For a single event the link leads to its log entry. The text contains no recipients, no subjects and no email content.
Slack: https://slack.com/terms-of-service and https://slack.com/privacy-policy
Microsoft Teams: https://www.microsoft.com/servicesagreement and https://privacy.microsoft.com/privacystatement
Discord: https://discord.com/terms and https://discord.com/privacy

= Telegram (optional) =

If you enter the token of your own Telegram bot and a chat ID, the plugin sends the same short alert text through `api.telegram.org`, together with the bot token and the chat ID.
Terms of service: https://telegram.org/tos
Privacy policy: https://telegram.org/privacy

= Twilio (optional) =

If you enter a Twilio account, the plugin sends the same short alert text without the link as an SMS through `api.twilio.com`, together with your account SID, auth token and both phone numbers.
Terms of service: https://www.twilio.com/legal/tos
Privacy policy: https://www.twilio.com/legal/privacy

= Your own webhook (optional) =

If you enter the address of your own webhook, the plugin sends the alert as JSON to this address: the type of event, the address of your website, the time, the alert text, the number of events by category, the numbers of the first and the last log entry and a link to the log, together with your own token if you entered one. It contains no recipients, no subjects and no email content. You decide which service receives it.

== Installation ==

1. Install the plugin through the plugin screen of WordPress, or upload the folder `s-edv-mail` to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open S-EDV Mail in the menu. Enter your email address or choose your provider.
4. Enter the password of the mailbox or the API key of the mail service, then save.
5. Send a test email. If it fails, the result names the step that failed and says what to do.

== Frequently Asked Questions ==

= Is there a paid version? =

No. All features are in this plugin and stay there.

= Which data do I need? =

For an SMTP server: the server name, the port, the kind of encryption and the user name and password of a mailbox. You get them from your mail provider or hosting provider. Many providers need an app password instead of the normal password.

For a mail service: an API key from your account at the service, and a sender address or domain that you confirmed there. The setup page says where to find the key for each service.

= The test email fails. What can I do? =

The result names the step that failed and lists what you can do. The most common reasons are a wrong password, a missing app password, a sender address that does not belong to the mailbox or was not confirmed, or a hosting provider that blocks outgoing mail ports.

= My hosting provider blocks the mail ports. What now? =

Choose a mail service as sending method. It works over HTTPS on port 443, which almost every web server can reach.

= Can I use the plugin without an SMTP server? =

Yes. Either with a mail service and its API key, or with the sending method “Web server without SMTP (PHP mail), with log”. The second one sends as WordPress does on its own, so it is less reliable, but you get the log, the queue and the alerts.

= Where is the password stored? =

Encrypted in the database, like the API keys. The key is derived from the security keys in wp-config.php, so a copy of the database alone is not enough to read it. This holds as long as these keys are set in wp-config.php. If they are missing there, or if several of them have the same value, WordPress keeps them in the database, and the plugin shows a notice. You can also put the password or the API key into wp-config.php: `define( 'S_EDV_MAIL_PASSWORD', 'your password' );` or `define( 'S_EDV_MAIL_API_KEY', 'your key' );`, the latter together with the name of the mail service: `define( 'S_EDV_MAIL_API_SERVICE', 'brevo' );`

= What happens if I change the security keys in wp-config.php? =

Saved passwords, API keys and archived content can no longer be read. The same happens when a backup is restored to another website that has its own security keys. The plugin shows a notice, and its button “Solve this now” opens an assistant that asks only for the passwords and keys that are missing. If you still have the former wp-config.php, take over its security keys instead, then nothing has to be entered. To stay independent of the security keys, set your own key with `S_EDV_MAIL_KEY`.

= How do I move the settings to another website? =

In the Options tab under “Export and import” you can download a settings file and import it on another website. A new website offers the import in the setup as well. The file is encrypted with a passphrase you choose and contains the setup, connections, routing, alert channels and options, including the passwords, keys and webhook addresses saved in the plugin. Not part of it: passwords and keys from `wp-config.php`, a connected Google or Microsoft account, whether sending is on, the MainWP permission, the token for delivery feedback, blocked addresses, the test copy mark, the queue and the email log. A file with an invalid part is refused as a whole. A shorter storage time from the file deletes older log entries at once, waiting emails only after you have confirmed their number. The import replaces the settings of the website and leaves sending through the plugin off. Until you turn it on, WordPress sends its emails on its own. On websites where administrators do not control the code (a network with site administrators, or locked file changes) the file contains no passwords, keys or webhook addresses.

= Does the queue need anything special? =

The queue, the send limit and the alerts run with the WordPress cron. On websites with few visitors a system cron that calls `wp-cron.php` every minute is recommended. The emails go out in groups, so with many waiting emails, a busy server or a used up send limit it takes longer than a minute.

An email that waits is built again when it is sent. What another plugin adds through the hook `phpmailer_init` only while it calls wp_mail(), for example a file from memory, is missing then. Such a plugin can send its email at once with the filter `s_edv_mail_send_synchronously`.

= How long does an email wait in the queue? =

Three days, or one period longer if a send limit is set, so with a limit per month up to 34 days. One plugin or theme can have up to 500 emails of the same priority waiting at the same time. More are refused and reported in the log. After the longest wait an email is dropped: it is not sent late, and the log reports that it waited too long. When the mail server cannot be reached, or refuses only for now and has certainly not taken the email for anybody, or when the sign-in service of Google or Microsoft does not answer, an email from the queue is tried again after 1, 5, 15, 30 and 60 minutes, or later if a mail service asks for a longer pause. When it is unclear whether the email was taken, it is not repeated, so nobody gets it twice. If the last attempt fails too, it counts as failed. An email also stops waiting when it reaches the deletion date of the log. The plugin warns if the storage time is shorter than the longest wait. Emails with reset links, confirmation links and sign-in details never wait and are not counted against the send limit.

= Why are only some ports accepted? =

On websites where `DISALLOW_FILE_MODS` is set, and for website administrators in a network, the mail server may only use the ports 25, 465, 587, 2465, 2525 and 2587. This keeps the connection test from being used to look around in the network of the server. A connection that was saved before keeps its port. The filter `s_edv_mail_ports` changes the list. For the same reason the mail server must be on the internet: a private network and the local addresses of this server, such as 127.0.0.1, are refused, unless the operator names the server with `S_EDV_MAIL_HOST` in wp-config.php or in the network defaults, or allows it with the filter `s_edv_mail_allow_private_host`. The connection goes to the checked address, so the name cannot point elsewhere between the check and the connection. In a network the check stays on after the website administrators have lost the plugin again, because the servers they chose are still saved. The public address of this server is accepted, since many websites use a mail server on the same machine. A mail server there should not take emails from its own public address without a sign-in.

= Can I use it together with another SMTP plugin? =

Only one plugin should send the emails. Schönfelder EDV Mail shows a notice if it finds another active mail plugin.

= Does the plugin measure opens and clicks? =

Only if you turn it on and only for emails that another plugin has marked for measuring after the recipient gave consent. Without such an integration nothing is measured. An open signal does not prove that somebody read the email: mail programs can load images on their own or block them.

The other plugin adds the header `X-S-EDV-Mail-Analytics: yes` to its email and confirms the consent through the filter `s_edv_mail_tracking_consent`. The header is removed before the email leaves. Only an HTML email with exactly one recipient, Cc and Bcc included, on a website with HTTPS is measured. Clicks are only counted for links the filter `s_edv_mail_tracking_link_allowed` clears: HTTPS addresses of your own website without parameters.

= I come from another SMTP plugin. Do I have to enter everything again? =

No. If WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP or SureMail has an SMTP connection on this website, the setup offers to take it over. You see server, port and sender first. After that, deactivate the other plugin and send a test email. A sign-in with a Google or Microsoft account and the keys of mail services are not taken over.

= Why does my copied website send no emails? =

A copy knows your real customers. When the address of the website has changed, Schönfelder EDV Mail holds emails back and asks whether this is a test copy or whether the website has moved. Answer soon: an email waits for three days, or one period longer if a send limit is set. After a move the waiting emails go out. If you mark the website as a test copy, they are deleted without being sent. The plugin then stops all emails sent through `wp_mail()`, also while sending is off, except test emails and password resets for administrators. Plugins that send on a way of their own are not covered. Set a fixed address if your wp-config.php takes WP_HOME from the name a visitor asks for. Otherwise calls under a foreign name can delay the queue.

= What happens to my data when I delete the plugin? =

Deactivating keeps everything. While the plugin is deactivated, the automatic deletion of old log entries does not run. Deleting the plugin removes its settings, the email log and all its database tables, in a network for every website.

= What should I know about the sign-in with a Google or Microsoft account? =

Google only allows sending through SMTP with a permission that covers the whole mailbox. Use a mailbox that is only meant for sending, not a personal one. Microsoft limits the permission to sending. When you disconnect the account or delete the plugin, the tokens stored on your website are removed. The permission itself stays in your Google or Microsoft account until you remove the app access there.

= In which order are routing rules applied? =

From top to bottom, the first rule that fits wins. Rules by subject or content also fit text that visitors type into a form, so put rules by sending plugin, recipient or domain above them. An email that a rule sends through the backup connection has no further fallback. If the connection of this rule cannot be used, only the chosen backup connection takes over.

= Is there a size limit for the queue and the archive? =

Yes. An email can wait in the queue or be archived with up to 256 KB of text and up to 30 attachments with 1.5 MB in total. An email with large attachments and a very long text can reach the limit a little earlier. A larger email cannot wait: it is sent at once, also when the queue is on. The archive then keeps at most the first 256 KB of its text, and none of its attachments if they are too many or too large together, and the email cannot be sent again from the log. If the send limit is used up at that moment, it is refused and the log explains why. Emails with reset links or sign-in details are always sent at once and are not counted.

= What is there for developers? =

* `S_EDV_MAIL_PASSWORD` in wp-config.php overrides the saved SMTP password
* `S_EDV_MAIL_HOST` in wp-config.php fixes the SMTP server of the main connection. In a network, and on websites where `DISALLOW_FILE_MODS` is set, `S_EDV_MAIL_PASSWORD` is only used for the server named by `S_EDV_MAIL_HOST` or by the network defaults
* `S_EDV_MAIL_API_KEY` in wp-config.php overrides the saved API key of the mail service of the main connection
* `S_EDV_MAIL_API_SERVICE` in wp-config.php names the mail service that key belongs to, for example `brevo`. In a network, and on websites where `DISALLOW_FILE_MODS` is set, the key is only used for that service. Without it, the key is not used there, and emails fail unless a key is saved in the plugin
* `S_EDV_MAIL_USERNAME` in wp-config.php fixes the user name of the main connection
* `S_EDV_MAIL_KEY` in wp-config.php sets your own encryption key (32 random bytes, base64 encoded)
* `wp s-edv-mail test <address>` sends the test email with WP-CLI, lists the steps of the attempt and ends with an error when the email was not accepted; `--technical` adds the raw answer of the server after a failure and `--connection=<name>` tests an additional connection
* Filters: `s_edv_mail_connections`, `s_edv_mail_options`, `s_edv_mail_ports`, `s_edv_mail_allow_private_host`, `s_edv_mail_dns_texts`, `s_edv_mail_queue_priority`, `s_edv_mail_queue_source_limit`, `s_edv_mail_send_synchronously`, `s_edv_mail_sensitive_mail`, `s_edv_mail_archive_content`, `s_edv_mail_archive_attachments`, `s_edv_mail_alert_channels`, `s_edv_mail_alert_interval`, `s_edv_mail_tracking_consent`, `s_edv_mail_tracking_link_allowed`
* Filter `s_edv_status` adds a line with the state of another plugin to the pages of Schönfelder EDV Mail: an array with `label`, `text` and `url` under the slug of the plugin
* Action: `s_edv_mail_tracking_withdrawn` removes the measuring data of an email address

The source code is on GitHub: https://github.com/schoenfelder-edv/s-edv-mail

== Screenshots ==

1. Overview: what was accepted, what failed and how the website sends its emails
2. Setup in the expert view: sending method, sign-in, sender and test email
3. A failed email with the explanation of what happened and what to do
4. Email log with the result of every email
5. A single email that went out through the backup connection, with the reason and all actions
6. Additional connections, backup connection and routing rules
7. Reports with emails per day, delivery feedback, opens and clicks
8. Alerts by email, chat, Telegram, webhook or SMS, and the weekly report
9. Options for archive, WordPress notifications, queue and send limit

== Changelog ==

= 1.1.3 =
* Changed: the test email and the alert by email now have the same look as the weekly report. All three say at the top whether there is something to do.
* Changed: in these emails, and in alerts on all channels, the name is now “S-EDV Mail”.

= 1.1.2 =
* New: an assistant for a changed encryption key, for example after a backup was restored to another website. It asks for the passwords and keys that can no longer be read, one step after the other, and leads to a test email.
* Fixed: a saved password or key that can no longer be read is marked as such instead of “Saved encrypted”.
* Changed: the name at the top of the screens is now “S-EDV Mail”, as in the menu.

= 1.1.1 =
* Changed: in the plugin directory and in the list of plugins the name is now “Schönfelder EDV Mail”. Settings, menu and screens stay the same.
* Changed: the forms remove markup from what is typed before it is used or shown again. Passwords, keys, tokens and the texts of routing rules are not affected.

= 1.1.0 =
* New: a simple view leads through provider, sender, test email and alerts. The expert view shows all fields and tabs. Every user can switch at the top right.
* New: an overview with the state of sending, the last emails and the DNS check, and a new look.
* New: test every additional connection, try out routing rules, and use “Copy for the provider” to pass on the technical answer of the mail server.
* New: keep failed emails encrypted until they were sent again, correct a wrong address, search by order number.
* New: reply address, hidden copy, address for undeliverable emails, a look into the queue, and buttons to empty the email log.
* New: takes over the connection of SureMail. In a network, one list shows the state of every website.
* New: presets for DomainFactory, Hostinger, Hostpoint, Infomaniak, manitu, mittwald, Posteo and united-domains.
* Changed: alerts by email name the affected emails. When they go through the main connection and it fails, they use the backup connection.
* Changed: incomplete sign-in details no longer replace a working connection.
* Changed: the header shows when sending is failing, and sending several emails again asks first.
* Changed: buttons and the preview of the test email show what is happening while an email is on its way.
* Changed: some plugins put a file or several texts inside the content of an email. A mail service other than Mailgun would lose a part of it, so the plugin no longer hands such an email to it. An SMTP server or Mailgun as backup connection takes it over.
* Changed: a connector that reports the delivery of emails through Mailjet has to send the CustomID of the event as message_id.
* Fixed: a settings file with a rule that cannot match at the moment can be imported again.
* Fixed: replies stay in their conversation when they are sent through SendGrid, Postmark, Mailjet, SMTP2GO or Resend.
* Fixed: an email that fails again after it was sent again is only open once in the log if the log keeps its content. Emails that some of the recipients already have are left out when several are sent again.
* Fixed: an email without a valid recipient counts as failed, also when every email is copied to another address, and the log says why.
* Fixed: after a move, a later copy at the former address is asked about again instead of counting as live.
* Fixed: an email sent again has the template of another plugin only once, reaches recipients who were released since, and uses the sender of today.
* Fixed: the log finds every recipient of an email to many people.
* Fixed: recipients with an umlaut domain no longer get lost if the address is also the reply address or a copy.
* Fixed: an unusual answer of a mail service, such as the page of a firewall, counts as unclear instead of accepted. If the database refuses a change, the form says so and the former settings stay.
* Fixed: a single refused query of the database no longer costs an email, an alert or the weekly report, and two people who save settings at the same moment no longer undo each other's changes.
* Fixed: archived content that was deleted stays deleted, the CSV file of the log is complete or not offered, and turning off the sending also works with a shared object cache.
* Fixed: mail services get the invitation to a calendar that a plugin adds to an email.
* Fixed: an email in several parts still has a plain text when it goes out through the queue or is sent again, and emails through the web server keep an address for undeliverable emails that another plugin has set.

= 1.0.2 =
* Improved: messages of the setup stand where you need them, and a refused setup keeps your entries.
* Improved: the form for the test email remembers the last address for a day.
* Improved: a notice before a Google or Microsoft account turns sending off until it is connected.
* Improved: the email log fits on a phone and marks failed emails that were sent again.
* Improved: deleting entries and importing settings ask first and say what happens.
* Improved: clearer words for failed connections, DNS records, alerts and reports.
* Fixed: the check of the DNS records warns about an SPF record that allows no server at all.

= 1.0.1 =
* New: every help panel links to a short video tutorial, in German or in English.
* Improved: port and encryption are chosen together, another port stays possible.
* Improved: the check of the DNS records only judges what it can read for certain.
* Improved: a shorter storage time asks before it deletes waiting emails, also through MainWP and with an import.
* Improved: a settings file is imported completely or not at all.
* Improved: the order screen of WooCommerce shows waiting emails, names the email and asks before a second one goes out.
* Improved: alerts link to the entry, name the categories and are not repeated when their result is unclear.
* Improved: a marked test copy also stops emails while sending is off.
* Improved: a waiting email is tried again when the mail server refuses it only for now and has not taken it.
* Improved: attachment names, one-time codes and secret links no longer stand in the log unencrypted.
* Fixed: an email that never left the website no longer counts against the send limit.
* Fixed: an unclear handover is shown as unclear and never sent through the backup connection.
* Fixed: late delivery feedback no longer blocks an address again after its release.
* Fixed: the order screen of WooCommerce shows direct recipients only, no Cc and Bcc.
* Fixed: in a network an email no longer ends up in the queue of a website on which the plugin is not active.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.2 =
After a backup was restored to another website, an assistant asks for the passwords that can no longer be read.

= 1.1.1 =
New name in the plugin directory, and the forms remove markup from what is typed. Settings stay the same.

= 1.1.0 =
A simple view leads through the setup step by step. All fields and tabs are in the expert view, the switch is at the top right.

= 1.0.2 =
Clearer setup, email log and messages, also on a phone.

= 1.0.1 =
Clearer results in the log, the queue and the reports, safer backup connection and DNS check, and a video tutorial in every help panel.

= 1.0.0 =
First release.
