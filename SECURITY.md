# Security

## Supported versions

Security fixes are made for the latest release.

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Use “Report a vulnerability” in the [Security tab](https://github.com/schoenfelder-edv/s-edv-mail/security/advisories/new) of this repository. The report stays private between you and the maintainer. If you cannot use GitHub, use the contact options on [schoenfelder-edv.de](https://schoenfelder-edv.de/).

Please include:

- the version of the plugin, of WordPress and of PHP,
- what an attacker needs (role on the website, network position, a setting that has to be on),
- the steps to reproduce it on a test website,
- what the attacker gains.

Do not test against websites that are not yours, and do not send real passwords, keys or customer data.

## What to expect

- A first answer within five working days.
- A fix or a statement why the report is not treated as a vulnerability.
- A new release with a note in the changelog. You are named there if you want to be.

## How the plugin handles secrets

- Passwords, API keys, tokens and archived emails are encrypted with libsodium before they are stored. The key comes from `S_EDV_MAIL_KEY` or is derived from the WordPress keys and salts.
- A saved password is only sent to the server it was entered for.
- With STARTTLS and SSL/TLS the certificate of every server is verified. This cannot be turned off in the settings. With the encryption “None” there is no certificate, and the settings then only accept a sign-in for a local relay.
- In a network, only network administrators manage the plugin unless they hand it to the site administrators.
