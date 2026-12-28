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

    /* A saved password or key only counts for the server, the sign-in or the mail service it was entered for. */
    [['password', 'host'], ['oauth_client_secret', 'auth'], ['api_key', 'mailer'], ['api_secret', 'mailer']].forEach(function (pair) {
        document.querySelectorAll('.s-edv-mail table [name$="[' + pair[0] + ']"]').forEach(function (input) {
            var table = input.closest('table');
            var owner = table.querySelector('[name$="[' + pair[1] + ']"]');
            var badge = input.closest('td').querySelector('.s-edv-mail-badge');
            if (!owner || !badge) {
                return;
            }
            var saved = owner.value;
            var placeholder = input.placeholder;
            // A change of the mail provider arrives here after it has filled in the server.
            table.addEventListener('change', function () {
                badge.hidden = owner.value !== saved;
                input.placeholder = badge.hidden ? '' : placeholder;
            });
        });
    });

    document.querySelectorAll('.s-edv-mail-method, .s-edv-mail-connection').forEach(function (group) {
        var mailer = group.querySelector('select[name$="[mailer]"]');
        var auth = group.querySelector('select[name$="[auth]"]');
        if (!mailer) {
            return;
        }

        /**
         * Shows the fields for the chosen method and sign-in and turns off hidden number fields.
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

    var apply = document.getElementById('s-edv-mail-bulk-apply');
    var bulk = document.getElementById('s-edv-mail-bulk');
    if (apply && bulk) {
        // Without an action the browser asks for one, and the selected entries stay selected.
        bulk.required = true;
        apply.addEventListener('click', function (event) {
            var selected = apply.form.querySelectorAll('input[name="entries[]"]:checked').length;
            var question = { delete: config.confirmDelete, resend: config.confirmResend }[bulk.value];
            if (question && selected > 0 && !window.confirm(question.replace('%d', selected))) {
                event.preventDefault();
            }
        });
    }

    document.querySelectorAll('.s-edv-mail [data-confirm]').forEach(function (button) {
        button.form.addEventListener('submit', function (event) {
            // A form can have several buttons, only the one that was used asks.
            if (event.submitter && event.submitter !== button) {
                return;
            }
            if (!window.confirm(button.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('.s-edv-mail-remove').forEach(function (box) {
        box.addEventListener('change', function () {
            if (box.checked && !window.confirm(box.getAttribute('data-question'))) {
                box.checked = false;
            }
        });
    });

    /* A typed password can be shown to check it. Saved ones are never part of the page, so an empty field has no button. */
    document.querySelectorAll('.s-edv-mail input[type="password"]').forEach(function (input) {
        var label = document.querySelector('label[for="' + input.id + '"]');
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'button s-edv-mail-reveal';
        toggle.setAttribute('aria-controls', input.id);

        /**
         * Shows the button only for a typed password and names what a click does, for screen readers with the field.
         */
        var update = function () {
            toggle.hidden = input.value === '';
            toggle.textContent = input.type === 'password' ? config.show : config.hide;
            toggle.setAttribute('aria-label', toggle.textContent + (label ? ': ' + label.textContent : ''));
        };
        input.addEventListener('input', update);
        toggle.addEventListener('click', function () {
            input.type = input.type === 'password' ? 'text' : 'password';
            update();
        });
        update();
        var pair = document.createElement('span');
        pair.className = 's-edv-mail-secret';
        input.before(pair);
        pair.append(input, toggle);
    });

    /* Without access to the clipboard the text is selected instead, so it can still be copied by hand. */
    document.querySelectorAll('.s-edv-mail-copy').forEach(function (button) {
        var label = button.textContent;
        button.addEventListener('click', function () {
            var text = button.parentNode.querySelector('pre');

            /**
             * Selects the answer, so it can be copied by hand.
             */
            var select = function () {
                window.getSelection().selectAllChildren(text);
            };
            if (!navigator.clipboard) {
                select();
                return;
            }
            navigator.clipboard.writeText(text.textContent).then(function () {
                button.textContent = '\u2713 ' + config.copied;
                window.setTimeout(function () {
                    button.textContent = label;
                }, 2000);
            }, select);
        });
    });

    /* A help panel closes when the keyboard moves on, because it would cover the next field. */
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

    ['click', 'focusin'].forEach(function (type) {
        document.addEventListener(type, function (event) {
            if (openHelp && !openHelp.parentNode.contains(event.target)) {
                closeHelp(false);
            }
        });
    });

    /**
     * Opens every folded part around an element, so that it can be seen and used.
     */
    function unfold(element) {
        for (var part = element.closest('details'); part; part = part.parentNode.closest('details')) {
            part.open = true;
        }
    }

    /**
     * Opens the folded card the address of the page points to and scrolls to it.
     */
    function showTarget() {
        var target = document.getElementById(window.location.hash.slice(1));
        if (target && target.closest('.s-edv-mail details')) {
            unfold(target);
            target.scrollIntoView();
        }
    }

    showTarget();
    window.addEventListener('hashchange', showTarget);

    /* The browser cannot show its message at a field inside a closed card. A short shake shows which field it is about. */
    document.addEventListener('invalid', function (event) {
        unfold(event.target);
        if (event.target.closest('.s-edv-mail') && window.matchMedia('(prefers-reduced-motion: no-preference)').matches) {
            event.target.animate({ translate: ['0', '-5px', '5px', '-5px', '5px', '0'] }, 350);
        }
    }, true);

    /* The page is loaded anew after a form was sent. Without this, the keyboard and a screen reader would start at the top. */
    window.addEventListener('load', function () {
        var target = document.querySelector('.s-edv-mail-flash')
            || (window.location.hash === '#s-edv-mail-now' && document.querySelector('#s-edv-mail-now h2'))
            || (window.location.hash === '#s-edv-mail-view' && document.querySelector('#s-edv-mail-view [aria-pressed="true"]'));
        if (target) {
            target.focus();
        }
    });

    var print = document.getElementById('s-edv-mail-print');
    if (print) {
        print.addEventListener('click', function () {
            window.print();
        });
        // A folded card would be missing on paper.
        window.addEventListener('beforeprint', function () {
            unfold(document.getElementById('s-edv-mail-entry-details'));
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

    /**
     * Shows at the button that was used and below the buttons of a form that it is being sent.
     */
    function showBusy(form, button) {
        if (button) {
            button.classList.add('is-busy');
        }
        var note = document.createElement('span');
        note.className = 's-edv-mail-busy';
        note.setAttribute('role', 'status');
        // The form is marked as busy, and some screen readers stay silent about changes in a busy part.
        note.setAttribute('aria-busy', 'false');
        form.appendChild(note);
        // Screen readers only read a text that appears in an element they already know.
        window.setTimeout(function () {
            note.textContent = config.busy;
        }, 0);
    }

    /**
     * Makes a form usable again and removes what shows that it is being sent.
     */
    function release(form) {
        var note = form.querySelector('.s-edv-mail-busy');
        var button = form.querySelector('.is-busy');
        form.removeAttribute('aria-busy');
        if (button) {
            button.classList.remove('is-busy');
        }
        if (note) {
            note.remove();
        }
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
        // With unsaved changes the browser asks first, and the page may stay with the form.
        if (changed.length) {
            return;
        }
        form.setAttribute('aria-busy', 'true');
        if (form.method === 'post' && form.querySelector('.button') && !downloads(form)) {
            showBusy(form, event.submitter);
        }
        // After a download the form is usable again after a moment. Sending can take minutes with a slow server.
        window.setTimeout(function () {
            release(form);
        }, downloads(form) ? 4000 : 180000);
    });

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

    /* A test uses the stored settings, so it has to wait until changed ones are saved. */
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

    [['from', sender], ['name', field('from_name')], ['to', document.getElementById('s-edv-mail-test-to')]].forEach(function (pair) {
        var target = document.querySelector('.s-edv-mail-preview-card [data-letter="' + pair[0] + '"]');
        if (target && pair[1]) {
            pair[1].addEventListener('input', function () {
                target.textContent = pair[1].value;
                if (pair[0] === 'name') {
                    document.querySelector('[data-letter="initial"]').textContent = pair[1].value.trim().charAt(0);
                }
            });
        }
    });

    /* Routing rules. The table listens for all its rows, because rows are added. */
    var rules = document.querySelector('.s-edv-mail-rules[data-hints]');
    if (rules) {
        var hints = JSON.parse(rules.getAttribute('data-hints'));
        var rows = rules.tBodies[0];
        var nextRule = rows.rows.length;

        rules.addEventListener('change', function (event) {
            var select = event.target;
            if (!select.classList.contains('s-edv-mail-rule-type')) {
                return;
            }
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
                problem.remove();
            }
        });

        /* The order on the page is the order in which the rules are checked and saved. */
        rules.addEventListener('click', function (event) {
            var button = event.target;
            var row = button.closest('tr');
            if (!button.classList.contains('s-edv-mail-rule-up') || !row.previousElementSibling) {
                return;
            }
            rows.insertBefore(row, row.previousElementSibling);
            button.dispatchEvent(new Event('change', { bubbles: true }));
            // The first rule has no button.
            (row.previousElementSibling ? button : row.querySelector('select')).focus();
        });

        document.getElementById('s-edv-mail-rule-add').addEventListener('click', function () {
            var template = document.getElementById('s-edv-mail-rule-template');
            rows.insertAdjacentHTML('beforeend', template.innerHTML.split('__index__').join(nextRule));
            nextRule += 1;
            rows.lastElementChild.querySelector('select').focus();
        });
    }

    window.addEventListener('pageshow', function () {
        if (testButton && testHint && !changed.length) {
            showHint(false);
            testButton.disabled = !testReady;
        }
        document.querySelectorAll('.s-edv-mail form[aria-busy]').forEach(release);
    });
}());
