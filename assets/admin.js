/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

(function () {
    'use strict';

    var config = window.sEdvMail;

    /**
     * Input field of the main connection by its short name, or null if the screen does not have it.
     */
    function field(name) {
        return document.getElementById('s-edv-mail-s_edv_mail-' + name);
    }

    /**
     * Finds the pair that belongs to the values in the fields for port and encryption, and hides these two fields for it.
     */
    function showPair(select) {
        var table = select.closest('table');
        select.value = table.querySelector('[name$="[port]"]').value + '-' + table.querySelector('[name$="[encryption]"]').value;
        if (select.selectedIndex === -1) {
            select.value = '';
        }
        table.classList.toggle('has-pair', select.value !== '');
    }

    /* A usual pair of port and encryption is one choice. Only another port shows both fields. */
    document.querySelectorAll('.s-edv-mail-pair').forEach(function (select) {
        showPair(select);
        select.addEventListener('change', function () {
            var table = select.closest('table');
            var pair = select.value.split('-');
            if (pair.length === 2) {
                table.querySelector('[name$="[port]"]').value = pair[0];
                table.querySelector('[name$="[encryption]"]').value = pair[1];
            }
            table.classList.toggle('has-pair', pair.length === 2);
        });
    });

    /* Prefill server, port and encryption from the chosen mail provider. */
    var preset = document.getElementById('s-edv-mail-preset');
    if (preset && field('host')) {
        Object.keys(config.presets).forEach(function (key) {
            if (config.presets[key].host === field('host').value) {
                preset.value = key;
            }
        });
        preset.addEventListener('change', function () {
            var choice = config.presets[preset.value];
            if (!choice) {
                return;
            }
            field('host').value = choice.host;
            field('port').value = choice.port;
            field('encryption').value = choice.encryption;
            showPair(field('pair'));
        });
    }

    /* Show only the fields that belong to the chosen sending method and sign-in. */
    document.querySelectorAll('.s-edv-mail-method, .s-edv-mail-connection').forEach(function (group) {
        var mailer = group.querySelector('select[name$="[mailer]"]');
        var auth = group.querySelector('select[name$="[auth]"]');
        if (!mailer) {
            return;
        }
        // The saved keys belong to the service that was chosen when the page was loaded.
        var savedOption = mailer.querySelector('option[selected]');
        var savedMailer = savedOption ? savedOption.value : mailer.options[0].value;
        var keys = group.querySelectorAll('.s-edv-mail-if-service input[type="password"], .s-edv-mail-if-secret input[type="password"]');
        keys.forEach(function (input) {
            input.setAttribute('data-placeholder', input.placeholder);
        });

        /**
         * Shows the fields for the chosen method and sign-in, turns off hidden number fields and marks a key as saved
         * only for the service it was saved for.
         */
        var update = function () {
            var service = config.services[mailer.value];
            var smtp = mailer.value === 'smtp';
            var signIn = auth ? auth.value : 'password';
            var visible = {
                's-edv-mail-if-smtp': smtp,
                's-edv-mail-if-user': smtp && signIn !== 'none',
                's-edv-mail-if-password': smtp && signIn === 'password',
                's-edv-mail-if-oauth': smtp && (signIn === 'google' || signIn === 'microsoft'),
                's-edv-mail-if-microsoft': smtp && signIn === 'microsoft',
                's-edv-mail-if-service': !!service,
                's-edv-mail-if-secret': !!service && service.secret,
                's-edv-mail-if-domain': !!service && service.domain,
                's-edv-mail-if-region': !!service && service.regions,
                's-edv-mail-if-webserver': mailer.value === 'webserver',
                's-edv-mail-if-saved': mailer.value.indexOf('saved:') === 0
            };
            Object.keys(visible).forEach(function (name) {
                group.querySelectorAll('.' + name).forEach(function (row) {
                    row.hidden = !visible[name];
                    // An invalid number in a hidden row would block saving without any message.
                    row.querySelectorAll('input[type="number"]').forEach(function (input) {
                        input.disabled = row.hidden;
                    });
                });
            });
            keys.forEach(function (input) {
                var kept = mailer.value === savedMailer;
                var badge = input.parentNode.querySelector('.s-edv-mail-badge');
                input.placeholder = kept ? input.getAttribute('data-placeholder') : '';
                if (badge) {
                    badge.hidden = !kept;
                }
            });
            group.querySelectorAll('.s-edv-mail-service-hint').forEach(function (hint) {
                hint.textContent = service ? service.hint : '';
            });
        };
        mailer.addEventListener('change', update);
        if (auth) {
            auth.addEventListener('change', update);
        }
        update();
    });

    /* Email log: confirm deletions. */
    var apply = document.getElementById('s-edv-mail-bulk-apply');
    var bulk = document.getElementById('s-edv-mail-bulk');
    if (apply && bulk) {
        // Without an action the browser asks for one, and the selected entries stay selected.
        bulk.required = true;
        apply.addEventListener('click', function (event) {
            var selected = apply.form.querySelectorAll('input[name="entries[]"]:checked').length;
            if (bulk.value === 'delete' && selected > 0 && !window.confirm(config.confirmDelete.replace('%d', selected))) {
                event.preventDefault();
            }
        });
    }

    /* Buttons that ask before they act, for example to delete an entry or to import settings. */
    document.querySelectorAll('.s-edv-mail [data-confirm]').forEach(function (button) {
        button.form.addEventListener('submit', function (event) {
            if (!window.confirm(button.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });

    /* Help panels: one open at a time, Escape or a click outside closes it and returns the focus. */
    var openHelp = null;

    /**
     * Closes the open help panel. With focus its button is focused again.
     */
    function closeHelp(focus) {
        if (!openHelp) {
            return;
        }
        var button = openHelp;
        openHelp = null;
        button.setAttribute('aria-expanded', 'false');
        document.getElementById(button.getAttribute('aria-controls')).hidden = true;
        if (focus) {
            button.focus();
        }
    }

    document.querySelectorAll('.s-edv-mail-info').forEach(function (button) {
        var panel = document.getElementById(button.getAttribute('aria-controls'));
        button.addEventListener('click', function (event) {
            event.preventDefault();
            var reopen = openHelp !== button;
            closeHelp(false);
            if (!reopen) {
                return;
            }
            panel.hidden = false;
            panel.classList.remove('is-left');
            if (panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8) {
                panel.classList.add('is-left');
            }
            button.setAttribute('aria-expanded', 'true');
            openHelp = button;
        });
        panel.querySelector('.s-edv-mail-popover-close').addEventListener('click', function () {
            closeHelp(true);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && openHelp) {
            closeHelp(true);
        }
    });

    document.addEventListener('click', function (event) {
        if (openHelp && !openHelp.parentNode.contains(event.target)) {
            closeHelp(false);
        }
    });

    var print = document.getElementById('s-edv-mail-print');
    if (print) {
        print.addEventListener('click', function () {
            window.print();
        });
    }

    /**
     * True for a form that is answered with a file, so the page stays open.
     */
    function downloads(form) {
        var action = form.querySelector('input[name="action"]');
        var operation = form.querySelector('input[name="operation"]');
        var name = action ? action.value : '';
        return name === 's_edv_mail_export' || name === 's_edv_mail_csv'
            || (name === 's_edv_mail_entry' && !!operation && (operation.value === 'download' || operation.value === 'eml'));
    }

    /* A second click while a form is still being sent would repeat its action, for example a second test email. */
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !form.closest || !form.closest('.s-edv-mail')) {
            return;
        }
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        form.setAttribute('aria-busy', 'true');
        // After a download the form is usable again after a moment. Sending can take minutes with a slow server.
        window.setTimeout(function () {
            form.removeAttribute('aria-busy');
        }, downloads(form) ? 4000 : 180000);
    });

    /* Options: a shorter storage time that deletes waiting emails is confirmed with their number. */
    var storage = field('retention');
    if (storage) {
        storage.form.addEventListener('submit', function (event) {
            var lost = config.lost[storage.value];
            var confirmed = storage.form.querySelector('[name="s_edv_mail[retention_confirmed]"]');
            confirmed.value = lost ? lost.count : '';
            if (lost && !window.confirm(lost.question)) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        });
    }

    /* Changed settings are only kept after saving: a warning before leaving the page, and the test waits for the save. */
    var changed = [];
    var testHint = document.querySelector('.s-edv-mail-unsaved');
    var testButton = document.getElementById('s-edv-mail-test-send');
    var testReady = testButton && !testButton.disabled;

    /**
     * Shows or removes the hint that changed settings have to be saved before the test.
     */
    function showHint(visible) {
        testHint.textContent = '';
        if (visible) {
            var text = document.createElement('p');
            text.className = 's-edv-mail-next';
            text.textContent = testHint.getAttribute('data-text');
            testHint.appendChild(text);
        }
    }

    document.querySelectorAll('.s-edv-mail form').forEach(function (form) {
        var action = form.querySelector('input[name="action"]');
        if (!action || action.value !== 's_edv_mail_save') {
            return;
        }

        /**
         * Notes the form as changed, shows the hint to save first and turns off the button for the test email.
         */
        var mark = function () {
            if (changed.indexOf(form) === -1) {
                changed.push(form);
            }
            if (testHint && testButton && !testHint.firstChild) {
                showHint(true);
                testButton.disabled = true;
            }
        };
        form.addEventListener('input', mark);
        form.addEventListener('change', mark);
        form.addEventListener('submit', function () {
            changed = changed.filter(function (item) {
                return item !== form;
            });
        });
        // The form came back with entries that were refused.
        if (testHint && testHint.hasAttribute('data-changed')) {
            mark();
        }
    });

    window.addEventListener('beforeunload', function (event) {
        if (changed.length) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    /* A suggested sender address follows the user name of the mailbox until the address is typed by hand. */
    var sender = field('from');
    var user = field('username');
    if (sender && user && sender.getAttribute('data-suggested') === '1') {
        sender.addEventListener('input', function () {
            sender.removeAttribute('data-suggested');
        });
        user.addEventListener('input', function () {
            if (sender.getAttribute('data-suggested') === '1' && /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(user.value)) {
                sender.value = user.value;
            }
        });
    }

    /* A routing rule explains its condition and offers an example value and, for plugins, the installed folders. */
    var rules = document.querySelector('.s-edv-mail-rules[data-hints]');
    if (rules) {
        var hints = JSON.parse(rules.getAttribute('data-hints'));
        rules.querySelectorAll('.s-edv-mail-rule-type').forEach(function (select) {
            select.addEventListener('change', function () {
                var row = select.closest('tr');
                var value = row.querySelector('.s-edv-mail-rule-value');
                var hint = hints[select.value] || hints[''];
                row.querySelector('.s-edv-mail-rule-hint').textContent = hint.hint;
                value.placeholder = hint.example;
                if (select.value === 'source') {
                    value.setAttribute('list', 's-edv-mail-sources');
                } else {
                    value.removeAttribute('list');
                }
                var problem = row.querySelector('.s-edv-mail-rule-problem');
                if (problem) {
                    problem.hidden = true;
                }
            });
        });
    }

    window.addEventListener('pageshow', function () {
        if (testButton && testHint && !changed.length) {
            showHint(false);
            testButton.disabled = !testReady;
        }
        document.querySelectorAll('.s-edv-mail form[aria-busy]').forEach(function (form) {
            form.removeAttribute('aria-busy');
        });
    });
}());
