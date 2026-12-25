<p align="center">
  <img src=".github/assets/hero.svg" alt="Mail by Schönfelder EDV. Reliable delivery. Complete control. Professional SMTP, email logging and delivery monitoring for WordPress. Free, no Pro version." width="100%">
</p>

<p align="center">
  <a href="https://github.com/schoenfelder-edv/s-edv-mail/releases/latest"><img src="https://img.shields.io/github/v/release/schoenfelder-edv/s-edv-mail?label=release&color=0B1F3A" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.2%2B-0B1F3A" alt="WordPress 6.2 or newer">
  <img src="https://img.shields.io/badge/PHP-8.0%2B-0B1F3A" alt="PHP 8.0 or newer">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-22D3BD" alt="License GPL-2.0-or-later"></a>
  <a href="https://github.com/schoenfelder-edv/s-edv-mail/actions/workflows/ci.yml"><img src="https://github.com/schoenfelder-edv/s-edv-mail/actions/workflows/ci.yml/badge.svg" alt="Checks"></a>
</p>

<p align="center">
  <a href="https://schoenfelder-edv.de/s-edv-mail/en/"><strong>Website</strong></a> ·
  <a href="#features"><strong>Features</strong></a> ·
  <a href="#a-look-inside"><strong>A look inside</strong></a> ·
  <a href="#installation"><strong>Installation</strong></a> ·
  <a href="#for-developers"><strong>For developers</strong></a> ·
  <a href="#security"><strong>Security</strong></a> ·
  <a href="README.de.md"><strong>Deutsch</strong></a>
</p>

WordPress sends its emails with the mail function of the web server. Many of these emails end up in the spam folder or never arrive. Mail by Schönfelder EDV hands every email to the SMTP server of your mailbox or to a mail service instead, keeps a log of what happened and explains every failure in plain words.

Everything this plugin can do is part of the free plugin. There is no Pro version, no upsell and no feature that waits behind a licence key.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/features-dark.svg">
    <img src=".github/assets/features.svg" alt="Three ways to send. Every email in the log. Help in plain words. Backup and routing. Queue, limit and alerts. Free, no Pro version." width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://youtu.be/Y6G7WC_lVZU"><img src=".github/assets/video-en.png" alt="Watch the introduction video of Mail by Schönfelder EDV on YouTube, 1:20 minutes" width="80%"></a>
  <br>
  <sub>Introduction on YouTube · <a href="https://youtu.be/Y6G7WC_lVZU">English</a> · <a href="https://youtu.be/qjhsiepb2rM">Deutsch</a></sub>
  <br>
  <sub>20 short video tutorials · <a href="https://www.youtube.com/playlist?list=PLdgkwAfJHDe8">English</a> · <a href="https://www.youtube.com/playlist?list=PLG3Moi9g_bB8">Deutsch</a></sub>
</p>

## A look inside

<table>
  <tr>
    <td width="50%"><img src=".github/assets/showcase-1.png" alt="Setup page with sending method, mail provider, SMTP server, port and encryption"></td>
    <td width="50%"><img src=".github/assets/showcase-2.png" alt="A failed email with the explanation of what happened and what to do"></td>
  </tr>
  <tr>
    <td width="50%"><img src=".github/assets/showcase-3.png" alt="Email log with the result of every email"></td>
    <td width="50%"><img src=".github/assets/showcase-4.png" alt="Reports with emails per day, failures and delivery feedback"></td>
  </tr>
</table>

## Contents

- [A look inside](#a-look-inside)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Settings in wp-config.php](#settings-in-wp-configphp)
- [WP-CLI](#wp-cli)
- [Multisite](#multisite)
- [For developers](#for-developers)
- [Privacy and external services](#privacy-and-external-services)
- [Quality checks](#quality-checks)
- [Building the package](#building-the-package)
- [Security](#security)
- [Contributing](#contributing)
- [License](#license)

## Features

### Three ways to send

| Way | For whom |
| --- | --- |
| SMTP server | Your hosting mailbox, Microsoft 365, Gmail and every other SMTP server. Presets for 23 providers fill in server, port and encryption. |
| Mail service over HTTPS | Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO and Resend with an API key. Works when the hosting company blocks mail ports. |
| Web server without SMTP | Emails leave as they do without the plugin, but with log, queue and alerts. |

### Easy to start

- Takes over the connection of WP Mail SMTP, FluentSMTP, Post SMTP or Easy WP SMTP with one click, including the password where it can be read. It is stored encrypted and only used for the same server.
- Checks SPF and DMARC of the sender domain, and DKIM for known providers, and says in plain words what is missing.
- A guide for people without SMTP access leads to a mail service step by step.
- A help panel next to the settings explains every topic and links to a short [video tutorial](https://www.youtube.com/playlist?list=PLdgkwAfJHDe8) in English or [German](https://www.youtube.com/playlist?list=PLG3Moi9g_bB8). Nothing is loaded from YouTube before you click.

### Sending

- STARTTLS and SSL/TLS. With both, the certificate of the server is always verified.
- Sign-in with user name and password, or with a Google or Microsoft account through OAuth 2.0 (WordPress 6.9 or newer).
- Sender address and sender name for all emails, optionally forced.
- Guided setup in numbered steps: sending is switched on with the first save, a sender address is suggested, and the page leads straight to the test email.
- Test email that shows step by step how far it got. It always checks the main connection, without backup connection and without routing rules, so a passing test really means the main connection works.
- A saved connection can become the main connection with one choice; the former main connection stays as an additional connection.

### Help when something fails

- Every failure is explained in plain words: what happened, at which step, and what to do now.
- Typical cases are recognised, for example a missing app password, a blocked port, a wrong server name, a sender address that was not confirmed, a send limit or an account that is not activated yet.
- The same explanation appears at the test email, in the email log and in Site Health.
- The technical answer of the server can be opened and passed on to the provider.

### Reliability

- Additional connections and a backup connection that takes over when sending fails before the email was handed over, for example when the server cannot be reached, refuses the sign-in or rejects the sender.
- Routing rules: send by subject, content, sending plugin, sender, recipient or recipient domain through a chosen connection. Every condition explains what it checks, installed plugins are offered in a list, values that cannot match are pointed out, and the email log names the rule that chose the connection.
- Queue that sends in the background, and a send limit per minute, hour, day, week or month. Emails above the limit wait encrypted for a later period, also when the queue is off. Periods are fixed and follow UTC. Emails of WordPress go first, then those of shops, and all other senders take turns. Comment notices and notices about new registrations wait with the other senders. When the mail server cannot be reached, or refuses only for now and has certainly not taken the email for anybody, a waiting email is tried again up to five times within about two hours. When a mail service asks for a longer pause, the next attempt waits for it. When it is unclear whether the email was taken, it is not repeated.
- Alerts for failed emails by email, Slack, Microsoft Teams, Discord, Telegram, webhook or SMS (Twilio). The test message of every channel explains what is missing, for example that nobody has tapped Start in the chat with the Telegram bot yet.
- Export and import of all settings as one file that is encrypted with your own passphrase.
- Site Health check and a weekly report by email.
- Test copies stay quiet: when the address of the website changes, emails are held back until you say whether it is a test copy or a move. Password emails still go out. On a website marked as a test copy only test emails and password resets for administrators do. If wp-config.php takes `WP_HOME` from the name a visitor asks for, set a fixed address instead, because calls under a foreign name can delay the queue.
- Addresses that do not exist according to a mail service get no more emails until you release them, except password emails and test emails. This needs the delivery feedback.

### Email log

- Log with time, addresses including Cc, Bcc and reply addresses, subject, result, sending plugin, connection and, with WooCommerce, the order number for every email. These details are not encrypted. Of attachments only the number is kept there.
- Optional archive of content and attachments, stored encrypted.
- View, print, send again, forward, download as EML file, export as CSV.
- Automatic deletion after 7 to 365 days. While the plugin is deactivated it does not run.
- Delivery feedback (delivered, delayed, undeliverable) from your mail service through a REST endpoint.
- Reports with emails per day, failures and delivery feedback.
- Dashboard box with the emails of the last seven days.

### WooCommerce and MainWP

- WooCommerce: every order shows its emails with their state, and a button names the matching email and sends it to the customer again. Emails that still wait are shown too.
- MainWP: see the state of all websites, send test emails and hand out the retention period and the WordPress notifications. Off by default, every website has to allow it. If a shorter period would delete waiting emails, their number has to be confirmed for each website. Access data, recipients and content are never transferred.

### Privacy and security

- Passwords, tokens and archived content are encrypted with libsodium before they reach the database.
- A saved password is only sent to the server it was entered for.
- Emails of WordPress with reset links, confirmation links or sign-in data are never archived and never queued. Other emails that only carry such a link in their text are not archived, but they wait in the queue like all others.
- Connected to the personal data export and erasure tools of WordPress. An erasure clears the log details of every email to this person for all of its recipients, and a waiting email is then not sent to anyone.
- Measuring opens and clicks is off by default and needs the consent of the recipient. An open signal does not prove that somebody read the email.
- The plugin does not contact any server of the developer and does not collect usage data.

### Languages

English, German (also formal), French, Spanish, Italian and Dutch are included.

## Requirements

- WordPress 6.2 or newer
- PHP 8.0 or newer with the sodium extension

## Installation

1. Download [`s-edv-mail.zip`](https://github.com/schoenfelder-edv/s-edv-mail/releases/latest/download/s-edv-mail.zip). The link always leads to the latest version.
2. In WordPress, open Plugins, Add New Plugin, Upload Plugin, choose the zip and activate the plugin.
3. Open S-EDV Mail in the menu and follow the numbered steps: sending method, sender, test email.

Updating works the same way: upload the new zip and confirm that WordPress replaces the installed version. The settings stay.

## Settings in wp-config.php

All of these are optional.

| Constant | Effect |
| --- | --- |
| `S_EDV_MAIL_PASSWORD` | Overrides the saved SMTP password of the main connection. |
| `S_EDV_MAIL_HOST` | Fixes the SMTP server of the main connection. In a network, and on websites where `DISALLOW_FILE_MODS` is set, `S_EDV_MAIL_PASSWORD` is only used for the server named here or in the network defaults. |
| `S_EDV_MAIL_API_KEY` | Overrides the saved API key of the mail service of the main connection. |
| `S_EDV_MAIL_API_SERVICE` | Names the mail service the key belongs to, for example `brevo`. In a network, and on websites where `DISALLOW_FILE_MODS` is set, the key is only used for that service. Without it, the key is not used there, and emails fail unless a key is saved in the plugin. |
| `S_EDV_MAIL_USERNAME` | Fixes the user name of the main connection, whichever server it uses. |
| `S_EDV_MAIL_KEY` | Your own encryption key: 32 random bytes, base64 encoded. Without it the key is derived from the WordPress keys and salts. |

```php
define( 'S_EDV_MAIL_HOST', 'smtp.example.com' );
define( 'S_EDV_MAIL_PASSWORD', 'your password' );
```

## WP-CLI

```bash
wp s-edv-mail test admin@example.com
```

Sends the test email through the main connection and lists the steps of the attempt. If the email is not accepted, the command explains what happened and what to do now, and ends with an error. That makes it usable in scripts and for monitoring. With `--technical` it also prints the raw answer of the mail server.

## Multisite

The plugin can be activated for a whole network. Every website has its own settings and its own log, and the network administrator can set default values for the server.

Only network administrators see the plugin, its settings and the email log. With one switch in the network settings they can hand it to the administrators of the websites. Those can then only use the mail ports 25, 465, 587, 2465, 2525 and 2587, and all emails of their website, also those with reset links, go through the server they choose. The same port list applies on websites where `DISALLOW_FILE_MODS` is set; the filter `s_edv_mail_ports` changes it. There the mail server must also be on the internet: a private network and the local addresses of the own server, such as 127.0.0.1, need `S_EDV_MAIL_HOST`, the network defaults or the filter `s_edv_mail_allow_private_host`, and the connection goes to the checked address. In a network the check stays on after the switch is turned off again, because the servers the website administrators chose are still saved. The public address of the own server is accepted, since many websites use a mail server on the same machine. A mail server there should not take emails from its own public address without a sign-in. When a website is deleted from the network, its email log, archive and queue are deleted with it, provided the plugin is activated for the whole network. If it is only activated on single websites, the tables of a deleted website stay until the plugin is uninstalled.

## For developers

| Hook | Kind | Purpose |
| --- | --- | --- |
| `s_edv_mail_connections` | Filter | Add or change connections in code. |
| `s_edv_mail_options` | Filter | Stream options of the SMTP connection, for example your own certificate authority. |
| `s_edv_mail_ports` | Filter | Ports that are allowed where the port list is limited. |
| `s_edv_mail_allow_private_host` | Filter | Allow a mail server in the own network where the settings are handed over. |
| `s_edv_mail_dns_texts` | Filter | Answers the lookup of SPF, DKIM and DMARC entries, for example from your own name server. Return a list of texts, or null for the normal lookup. |
| `s_edv_mail_queue_priority` | Filter | Priority 0 to 9 of the emails of a plugin or theme in the queue. The third argument is true for comment and registration notices. |
| `s_edv_mail_queue_source_limit` | Filter | Most emails of one priority a plugin or theme may have waiting, 500 by default. |
| `s_edv_mail_send_synchronously` | Filter | Send an email at once although the queue is on. Behind a used up send limit it still waits. |
| `s_edv_mail_sensitive_mail` | Filter | Mark your own email as sensitive: never archived, never queued. |
| `s_edv_mail_archive_content`, `s_edv_mail_archive_attachments` | Filter | Keep single emails out of the archive. |
| `s_edv_mail_alert_channels` | Filter | Change the alert channels. |
| `s_edv_mail_alert_interval` | Filter | Minutes between a successful alert and the next one of the same channel: 15 by default, 60 for SMS. |
| `s_edv_mail_tracking_consent`, `s_edv_mail_tracking_link_allowed` | Filter | Report the consent of a recipient and allow links for measuring. |
| `s_edv_status` | Filter | Adds a line with the state of another plugin to the pages of Mail by Schönfelder EDV: an array with `label`, `text` and `url` under the slug of the plugin. |
| `s_edv_mail_tracking_withdrawn` | Action | Removes the measuring data of an email address. |

To have an email measured, another plugin adds the header `X-S-EDV-Mail-Analytics: yes` and returns `true` from `s_edv_mail_tracking_consent`. The header is removed before the email leaves. Only an HTML email with exactly one recipient, Cc and Bcc included, on a website with HTTPS is measured. Clicks count for links that `s_edv_mail_tracking_link_allowed` clears: HTTPS addresses of your own website without parameters.

The plugin has no build step for its code and no dependencies.

| Folder | Content |
| --- | --- |
| `includes/` | Sending, connections, mail services, log, queue, alerts |
| `admin/` | Settings pages and form handling |
| `assets/` | Style sheet, script and logo of the settings pages |
| `languages/` | Translation template and translations |
| `bin/` | Build script |
| `.wordpress-org/` | Icon, banner and screenshots for the plugin directory |

## Privacy and external services

The plugin only connects to services that you set up yourself: your SMTP server, one of the seven mail services, Google or Microsoft for the OAuth sign-in, and the alert channels. The check of the DNS entries asks the name server of your web server. Which data goes where, with the terms and privacy policies of every service, is listed in the section “External services” of [readme.txt](readme.txt).

## Quality checks

Every release is checked before it is published:

- Test runs in our own test lab on four combinations of WordPress, PHP and database: WordPress 6.2 with PHP 8.0 and MariaDB 10.6, WordPress 6.8 with PHP 8.2 and MySQL 8.0, WordPress 6.9 with PHP 8.3 and MySQL 8.4, WordPress 7.2 with PHP 8.5 and MariaDB 11.8. They cover sending, the mail services, the queue, the log, the settings pages, multisite, the translations and uninstalling. These test scripts need a mail server of our own and are not part of this repository.
- The workflow in this repository checks the syntax of every PHP file on the supported PHP versions, runs the function tests in `tests/` on the oldest supported and the latest WordPress and builds the package with its translations. The function tests cover the settings, the explanations of failures, the queue, the check of mail servers and DNS entries, private content and permissions. They send no email.
- The official [Plugin Check](https://wordpress.org/plugins/plugin-check/) of WordPress.org.
- A security review of the source code.

## Building the package

`bin/build.sh` refreshes the translation template, compiles the translations and packs the installable zip into `dist/`, once as `s-edv-mail-<version>.zip` and once as `s-edv-mail.zip`. Both files belong to every release, the second one keeps the [direct download link](https://github.com/schoenfelder-edv/s-edv-mail/releases/latest/download/s-edv-mail.zip) stable. It needs gettext, git, rsync and zip.

```bash
bash bin/build.sh
```

## Security

Found a vulnerability? Please report it privately through [Report a vulnerability](https://github.com/schoenfelder-edv/s-edv-mail/security/advisories/new), not in a public issue. Only the maintainer sees the report, and a fix can be released before the problem becomes public. What to include and what to expect is described in [SECURITY.md](SECURITY.md).

## Contributing

Bug reports, translations and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) and the [code of conduct](CODE_OF_CONDUCT.md). Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## License

The code is free software under GPL-2.0-or-later, see [LICENSE](LICENSE). You may use, change and pass it on under the terms of that licence.

### Name and logo

“Mail by Schönfelder EDV”, “S-EDV Mail” and the logo are marks of Schönfelder EDV. The GPL covers the code and gives no right to use them. A fork or a changed version must use its own name and logo and must not look as if it came from this project.

### Graphics outside the plugin

The graphics in `.github/assets/` and `.wordpress-org/` (banners, icons, feature tiles, screenshots, showcase images and video previews) are not part of the plugin and not covered by the GPL. © Schönfelder EDV, all rights reserved.

Brevo, Mailgun, SendGrid, Postmark, Mailjet, SMTP2GO, Resend, Google, Microsoft, Slack, Discord, Telegram, Twilio, WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP, WooCommerce and MainWP are names of their owners. This project is not affiliated with them.

Development: [Schönfelder EDV](https://schoenfelder-edv.de/), Marcel Schönfelder, Dresden
