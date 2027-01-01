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

# Runs one test file without a mail program and notes a failure. A test that breaks off, for example in wp_die(), ends
# without an error code, but also without its result.
run() {
    local output
    echo "== $*"
    output="$(php -d display_errors=1 -d error_reporting=-1 -d sendmail_path=/bin/false "$@" 2>&1)" || failed=1
    echo "$output"
    [[ "$output" == *" passed, "* || "$output" == *"Skipped: "* ]] || failed=1
}

run guidance.php
run host.php
# Without this function the library of WordPress converts domains with umlauts.
run -d disable_functions=idn_to_ascii host.php
run -d disable_functions=idn_to_ascii,mb_strtolower host.php
run host-restricted.php
# Some hosting companies turn off these functions.
run -d disable_functions=dns_get_record host-restricted.php
run -d disable_functions=gethostbynamel host-restricted.php
run dns-check.php
run -d disable_functions=dns_get_record dns-check.php
run providers.php
run -d disable_functions=mb_convert_encoding providers.php
run oauth.php
run lifecycle.php
run settings.php
run connections.php
run -d disable_functions=idn_to_ascii connections.php
run takeover.php
run queue.php
run invalid-key.php
run log.php
run log-page.php
run reports.php
run tracking.php
run delivery.php
run privacy.php
run help.php
run translation.php
run cli.php
run content.php
run sending.php
run -d disable_functions=stream_socket_client sending.php
run alerts.php
run health.php
run shop.php
run remote.php
run transfer.php
run renew.php
run permissions.php
run guide.php
run overview.php
run options.php
run network.php
run setup.php
run storage.php
run faults.php
run frame.php

exit "$failed"
