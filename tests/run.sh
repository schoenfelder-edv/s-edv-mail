#!/usr/bin/env bash
#
# Mail by Schönfelder EDV
# Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
#
# Runs the function tests inside a WordPress that exists only for them. They delete all data of the plugin.
# Usage: bash tests/run.sh <folder of WordPress>
# Nothing is sent: requests to mail services are answered by the tests, and PHP gets no mail program.

set -uo pipefail

cd "$(dirname "$0")"
export S_EDV_MAIL_TEST_SITE="${1:?Name the folder of the WordPress for the tests.}"
failed=0

# Runs one test file without a mail program and notes a failure.
run() {
    echo "== $*"
    php -d display_errors=1 -d error_reporting=-1 -d sendmail_path=/bin/false "$@" || failed=1
}

run guidance.php
run host.php
run host-restricted.php
# Some hosting companies turn off this function.
run -d disable_functions=dns_get_record host-restricted.php
run dns-check.php
run -d disable_functions=dns_get_record dns-check.php
run settings.php
run queue.php
run help.php
run content.php
run alerts.php
run transfer.php
run permissions.php

exit "$failed"
