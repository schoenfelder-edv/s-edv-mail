# Contributing

Thank you for helping with Mail by Schönfelder EDV.

## Bug reports

Open an issue and use the form for bug reports. The email log of the plugin shows for every failed email what happened and the technical answer of the server. Copy that answer into the report and remove addresses, host names and anything else that is private.

Security problems do not belong in an issue. See [SECURITY.md](SECURITY.md).

## Ideas

Open an issue with the form for ideas. Every feature stays part of the free plugin. Ideas that only make sense as a paid add-on are out of scope.

## Translations

The translation template is `languages/s-edv-mail.pot`. To correct a text, change the `.po` file of your language and open a pull request. `bin/build.sh` compiles the `.mo` files. A new language is welcome as a new `.po` file.

## Pull requests

- One topic per pull request, with a short description of what changes and why.
- PHP 8.0 is the oldest supported version. The plugin has no dependencies and no build step for its code, and it should stay that way.
- Every text a user sees goes through the translation functions with the text domain `s-edv-mail`, in English.
- Output is escaped where it is printed. Input is checked where it is stored. Database queries use `$wpdb->prepare()`.
- The code follows PSR-12. Functions and variables are named the way WordPress names them. Every function has a short description.
- Comments explain why something is done, not what the line does.
- Run `composer install` once, then `composer run style`, `composer run types` and `bash bin/build.sh` before you push. The first two check style, security, translations and types.
- The function tests in `tests/` need a WordPress that exists only for them, with the plugin active and `WP_ENVIRONMENT_TYPE` set to `local`. They delete the data of the plugin and send no email. Run `bash tests/run.sh <folder of WordPress>`, or let GitHub run them for your pull request.

## License

By contributing you agree that your contribution is published under GPL-2.0-or-later.
