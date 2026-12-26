# Changelog

## 1.0.2

- The message after saving stands next to the test email, where the page opens
- A refused setup says that nothing was saved and keeps the entries in the form, except passwords and keys
- The form for the test email remembers the last address for a day
- Before a Google or Microsoft account is saved, the setup says that sending is off until the account is connected
- On a phone the email log shows every email as a block with its status in view
- The guide for people without SMTP access is folded away until it is needed
- Before the first setup the header says “Not set up yet” instead of “Sending is off”
- A failed email that was sent or queued again is marked in the log, with the time, and no longer asks to be sent again
- Deleting entries asks with their number, an import asks before it replaces the settings
- Selected entries stay selected when no bulk action was chosen
- A failed connection names server and port and puts a typing error first
- The check of the DNS records says when there is nothing to do, and warns about an SPF record that allows no server at all
- Alerts say when they depend on the main connection
- The reports explain the delivery numbers and show dates in the format of the website
- The name is Mail by Schönfelder EDV on every screen. Only the menu uses the short form

## 1.0.1

- Every help panel links to a short video tutorial, in German for a German dashboard and in English for all others. Nothing is loaded from YouTube before the click
- Port and encryption are chosen together: 587 with STARTTLS, 465 with SSL/TLS or another port
- The check of the DNS entries only judges what it can read for certain and offers no ready-made entries that could break existing ones
- The backup connection is only the one that was chosen, also after a change of the main connection
- An unclear handover is shown as unclear and never sent a second time through the backup connection
- A waiting email is tried again when the mail server or mail service refuses it only for now and has certainly not taken it for anybody. A longer pause named by the mail service is kept
- Reports, the dashboard box and MainWP show unclear, held back and delayed emails on their own and no longer as failed
- An email that never left the website no longer counts against the send limit
- Saving unchanged settings no longer restarts the pauses of waiting emails
- A shorter storage time asks before it deletes waiting emails, in the options, through MainWP and with an import
- A settings file is imported completely or not at all
- A saved password is no longer used when wp-config.php names another server
- The order screen of WooCommerce shows waiting emails, names the email it sends, shows direct recipients only and asks before a second one goes out. An email type that is turned off is no longer replaced
- Alerts link to the entry, name the categories and are not repeated when their result is unclear. A new target does not get the events of the former one
- A marked test copy also stops emails while sending is off
- Attachment names, one-time codes and secret links no longer stand in the log unencrypted. The CSV file names the direct recipients only
- An address is only blocked when the mail service says that it does not exist. Late or repeated feedback about an older email no longer blocks it again after its release
- In a network an email no longer ends up in the queue of a website on which the plugin is not active
- Long button texts no longer widen the page on phones

## 1.0.0

First release.

- Guided setup in numbered steps, with presets for 23 providers and a guide for people without SMTP access
- Sending through an SMTP server, through a mail service over HTTPS (Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO, Resend) or through the mail function of the web server
- Sign-in with user name and password, or with a Google or Microsoft account through OAuth 2.0
- Takes over the connection of WP Mail SMTP, FluentSMTP, Post SMTP or Easy WP SMTP
- Check of the SPF, DKIM and DMARC entries of the sender domain
- Additional connections, backup connection and routing rules
- Queue and send limit, with WordPress emails first and fair turns for all other senders
- Email log with optional encrypted archive, send again, forward, EML and CSV export
- Explanation for every failure with the steps of the attempt and what to do now
- Alerts by email, Slack, Microsoft Teams, Discord, Telegram, webhook or SMS
- Test copies of a website send no emails to real customers
- Addresses that a mail service reports as undeliverable are blocked until they are released
- Delivery feedback, reports, Site Health check, dashboard box and weekly report
- WooCommerce: the emails of an order with their state, and a button to send the order email again
- MainWP: state of all websites, test emails and transfer of options
- Export and import of all settings in an encrypted file
- Test email with WP-CLI
- Multisite support with network defaults
- English, German, French, Spanish, Italian and Dutch
