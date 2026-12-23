# Changelog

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
