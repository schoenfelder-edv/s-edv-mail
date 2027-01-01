# Changelog

## 1.1.3

### Changed

- The test email and the alert by email now have the same look as the weekly report. All three say at the top whether there is something to do
- In these emails, and in alerts on all channels, the name is now “S-EDV Mail”

## 1.1.2

### New

- An assistant for a changed encryption key, for example after a backup was restored to another website. It asks for the passwords and keys that can no longer be read, one step after the other, and leads to a test email

### Changed

- The name at the top of the screens is now “S-EDV Mail”, as in the menu

### Fixed

- A saved password or key that can no longer be read is marked as such instead of “Saved encrypted”

## 1.1.1

### Changed

- In the plugin directory and in the list of plugins the name is now “Schönfelder EDV Mail”. Settings, menu and screens stay the same
- The forms remove markup from what is typed before it is used or shown again. Passwords, keys, tokens and the texts of routing rules are not affected

## 1.1.0

### New

- Simple view, the start for every user: it asks for the provider, the sender, a test email and alerts, one after the other. A preview of the email next to the questions fills in and shows when the mail server has accepted the test
- The setup finds the provider by the email address, asks whether the test email arrived, says what to do if it did not, and offers alerts for failed emails
- A backup connection can be set up in the simple view, step by step and with a test of its own
- The list of plugins leads to the setup until it is done
- Overview with the state of sending, the numbers of the last seven days, the latest entries of the log and the check of the DNS records. It warns when the backup connection has to step in or emails of the last days were not sent
- The expert view adds the tabs Connections and Reports and all fields. Every user can switch views at the top right. The view only changes what is shown, all settings stay in effect
- New look with rounder shapes, larger fields and the tabs in the header, in both views. The tabs follow the order of the work: overview, setup, connections, alerts, email log, reports, options
- Test email for every additional connection, also with `wp s-edv-mail test <address> --connection=<name>`
- After a test the dialog with the mail server can be opened and copied for the provider. If a port is blocked, the test names another one that is open
- Routing rules can be moved up and, except those by content, tried out without sending an email
- The content of failed emails can be kept encrypted until they were sent again, also when the archive is off. In the setup, the box for this is already ticked in the step about alerts
- A failed email can be sent again to a corrected address
- The log finds emails by the order number of WooCommerce and links to the order
- The queue shows the next emails, how much of the send limit is used and when the last email goes out. It warns when emails would wait too long
- The email log can be emptied, archived content can be deleted, and the subject can be left out of new entries
- Reply address, an address for undeliverable emails and a hidden copy of every email, except test emails and emails with sign-in links or keys
- Takes over the connection of SureMail
- Presets for DomainFactory, Hostinger, Hostpoint, Infomaniak, manitu, mittwald, Posteo and united-domains
- A button deactivates another active mail plugin
- Sending can be turned off and on again in the simple view
- The overview sends a test email at any time, and every entry of the log has a button “Details”
- The log marks emails that went through the backup connection
- The network settings list every website with the state of its sending and the emails that were not sent
- “Report a problem” at the bottom of every page and at every failed email opens a prepared email to the developer in your mail program. It holds versions and settings, no addresses and no sign-in details, and you see it before you send it
- The pages of the dashboard outside the plugin show a notice while emails fail because of the setup, the sign-in or the connection

### Changed

- Alert emails name the affected emails with time, reason, recipient and subject. All other channels still get only numbers
- Alerts through the main connection use the backup connection when the main one fails
- Alerts in Discord and Slack come without a large preview of the website
- Incomplete sign-in details for another provider no longer replace a working connection
- A shorter storage time, a deleted connection and a test copy ask first and say what they change
- Sending again says exactly what happened with each email
- SMS and the measuring of opens and clicks are folded up
- The header says that sending is failing instead of only that it is on
- Sending several emails again asks first and leaves out those that were already sent again
- The suggested text for the privacy policy follows the setting for the subject and separates the notes for the operator
- Exporting and importing the settings stand next to each other as two separate ways, in both views
- The weekly report is set up in the tab Alerts
- The weekly report comes as a clear HTML email with a text version. It names the period, says that an accepted email may still not have reached the inbox, and leads to the report or, after failures, to the failed emails
- Mail services other than Mailgun now refuse an email that the sending plugin has already put together with a file or several texts inside, instead of losing a part of it. Mailgun and an SMTP server take it over unchanged, also as backup connection
- When the mail server refuses the sign-in, one waiting email fails and the others wait instead of failing one after the other
- With an address for undeliverable emails the check of the DNS records looks at the SPF record of its domain
- While a form is being sent, its button shows that the server works. The preview of the test email shows when it is on its way, when it was accepted and when it failed
- From WordPress 7.0 on, the preview of the email and the marks of the tabs glide from page to page. If the device asks for less motion, nothing moves
- The setup folds the user name away for providers that sign in with the email address
- The German texts address nobody directly, so one German translation serves both forms of address
- Delivery feedback from Mailjet is matched by the CustomID of an email instead of the number of its first recipient, so reports about every recipient arrive. A connector for Mailjet has to send the CustomID of the event as message_id

### Fixed

- A settings file with a rule that cannot match at the moment can be imported again
- Steps that a connection does without, such as the sign-in at a local relay, no longer show as passed
- The technical answer is no longer cut in the middle of a word or shown twice
- The setup goes on at the same step after another mail plugin was deactivated
- When a mail service without a confirmed domain only sends to the owner of the account, the explanation says so instead of blaming the sender address
- The test of a mail service marks the API key as accepted
- Dates and times follow the language when the website still has the English format from its installation
- Chosen boxes show a white tick on the colour of the plugin. In WordPress 7 the tick was green on blue
- The button next to the period in the email log says “Show”, because it applies the period and the search
- The help for a failed additional connection no longer names two different tabs without an explanation
- A wrong encryption for the port is named as such and no longer as a certificate problem
- On a phone the routing rules can be read and the port field is no longer cut off
- Replies sent through SendGrid, Postmark, Mailjet, SMTP2GO or Resend stay in their conversation
- If the database cannot be read while personal data is exported or erased, WordPress reports an error instead of saying that nothing was found
- After an email was sent again from a WooCommerce order, and after the network defaults were saved, the page returns to the right place when the dashboard uses another address than the website
- After a failure, `wp s-edv-mail test --technical` prints the dialog with the mail server line by line
- An unclear result of another email no longer keeps the weekly report from being tried again
- If the database refuses to store settings that belong together, such as another main connection or the target of alerts, the former ones are restored and the form says so. If that is not possible either, it asks you to check them. Before, a part of the change could stay without a word
- A change of the send limit no longer moves the time until which a waiting email is sent. It is fixed when the email joins the queue
- The forecast of the queue looks at every waiting email on its own, in the order in which they go out, so it also warns when only one of them would wait too long
- An update of the tables that the database refuses is tried again until every column is there
- A single refused query of the database no longer costs a waiting email, an entry of the log, an alert or the weekly report, and nothing of it goes out twice. The settings, the access token for delivery feedback, a released address and the connection to an account only count as changed once they are stored
- If two people save settings at the same moment, the changes of both stay, whatever type the tables of the database have. If the same setting was changed, the second one is asked to check and save again
- Personal data counts as erased only when every table has erased it. If one refuses, WordPress reports it, and the next request finds the rest
- Two people who send the same failed email again at the same moment send it once
- A blocked address stays left out when the database refuses the query for it once
- Reports, the overview, the weekly report and MainWP say that the numbers are not available if the database does not give them, instead of showing zero
- A weekly report that somebody has sent again by hand does not go out a second time, however often it was refused before and whichever of its entries were deleted. If the report sent by hand is refused as well, the next one is tried
- When the target of an alert channel changes while an alert is being sent, the new target gets no event from before the change
- The first alert address can be saved when the website has a default of its own for the setting
- An update of the tables that the database refuses at first no longer changes how long a waiting email may wait
- Archived content that was deleted no longer comes back when an email is sent again at the same moment
- After the update from version 1.0.0, an entry of the log that the database does not give at first is still cleaned up
- A single refused query while a connection is removed no longer deletes the other connections
- An email that was sent again and left the queue at once is not shown as waiting afterwards
- Turning off the sending is no longer lost when the database refuses its lock or a shared object cache still holds the former settings
- The weekly report no longer waits in the queue and does not count towards the send limit, so a refused one is tried again on the same day
- A weekly report that waits after it was sent again by hand does not go out twice if its failed entry is deleted meanwhile
- The CSV file of the email log is either complete or not offered. The email log says when the database gives no answer instead of looking empty
- The limit for waiting emails from one sender holds, also when the database refuses the query for their number
- Large numbers in the weekly report no longer overlap on a phone
- A bounce that could not be stored completely is refused with status 503, so the mail service reports it again
- A note about missing entries of the log stays for a day instead of disappearing with the next entry
- Without the PHP extensions intl and mbstring a domain with a capital umlaut is refused instead of being taken for another domain
- An unusual answer of a mail service with a success status, for example the page of a firewall, counts as unclear and no longer as accepted. The log says so in plain words
- An SMTP server with an umlaut in its name can be entered as it is known, also where PHP lacks the extension intl
- An invalid send limit no longer changes the time window of the saved one
- When several emails are sent at the same time, or another plugin sends one of its own in between, sending again, the test email and the weekly report show the result of their own email
- Delivery feedback about the hidden copy no longer changes the status of an email after the address of the copy was changed
- An imported address for the weekly report is released like one from the form
- One-time codes in a subject such as “Your code is 123456” no longer stand in the log in plain text
- An address with an umlaut before the @ no longer lets the following emails of the same request fail
- Mail services now get the invitation to a calendar that a plugin adds to an email, as an attachment
- An email that fails again after it was sent again is only open once in the log, in its latest entry, if the log keeps its content. A weekly report that is tried again is only open once even without that
- Sending several emails again leaves out those that some of the recipients already have. The entry itself says so before it sends such an email again
- After an email of a WooCommerce order was sent again from the order, its earlier failed entries count as done if the log has their subject
- In an installation with several networks, turning the plugin on or off for one of them leaves the websites of the others alone
- An email without a valid recipient, for example from a form with a wrong address, counts as failed and the log says why. With an address for the copy of every email, it went to that address alone and counted as accepted
- A recipient with an umlaut domain who is also the address for the copy of every email no longer gets lost
- After a website has moved, a copy that is made later at its former address is asked about again. So far it counted as live and could write to real customers
- An email sent again no longer has the template, the footer and the images of another plugin twice
- An email sent again also reaches a recipient who was blocked at first and has been released since, and it uses the sender from the settings of today
- An email with an invitation to a calendar can no longer be sent again without the invitation
- If an email that was sent again waits too long in the queue, its earlier entry is open again and can be sent
- The log finds every recipient of an email to many people, and an address that is copied together with its name
- A recipient with an umlaut domain no longer gets lost if the same address is also the reply address, or is written in its technical form in Cc or Bcc
- A slash in the name of an attachment, such as “Invoice 12/2026.pdf”, no longer cuts the name off when the email waits in the queue or is sent again
- An address that was blocked before gets the weekly report once it is entered for it
- Alerts about several undeliverable emails or unclear results, and the box on the dashboard, no longer lead to an empty list
- Taking over the connection of Post SMTP keeps a sender address with an umlaut domain
- A settings file without a password no longer keeps the saved password of another mailbox. The import says that the password is missing. The same goes for the keys for SMS, Telegram, Mailgun and a Google or Microsoft app if the file names another account
- After a change of the main connection the former one keeps its sender, and a notice names the routing rules that now send through the new one
- If the mail server asks for a sign-in or for encryption first, the advice says so instead of blaming the sender address
- A number without quotation marks as password in wp-config.php is reported instead of being ignored
- Sending also works where the hosting provider has turned off the PHP function gethostbynamel
- With the web server as sending method, an address for undeliverable emails that another plugin sets for an email is no longer removed
- When this plugin refuses an email, other plugins get its recipients and headers as lists, as WordPress passes them on. Some stopped the page with an error so far
- An email from the queue or one sent again keeps its content type, sender, reply address and copies when another plugin adds a header to it as text
- An email in several parts, for example from WooCommerce, still has a plain text when it goes out through the queue or is sent again
- MainWP tells a website that is marked as a test copy apart from one where the question is still open
- An impatient second click on the button that sends the email of a WooCommerce order again no longer sends it twice
- After a change of the mail provider or the server, a password that was saved for the former one is no longer shown as saved
- After a step back in the browser, the forms show the saved values again and no choices that do not fit together
- A shared object cache that still holds former settings, or loses them at the wrong moment, no longer changes what is stored
- The test email of a connection that was deleted in the meantime ends with a message instead of a fatal error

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
