/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

(function () {
    'use strict';

    var config = window.sEdvMailRemote;
    var root = document.getElementById('s-edv-mail-remote');
    if (!config || !root) {
        return;
    }
    var status = root.querySelector('[role="status"]');
    var buttons = root.querySelectorAll('button[data-command]');
    var all = document.getElementById('s-edv-mail-remote-all');

    /**
     * Turns the buttons on or off, so only one command runs at a time.
     */
    function lock(locked) {
        buttons.forEach(function (button) {
            button.disabled = locked;
        });
    }

    /**
     * Sends the command to one website and shows the answer in its row. If the website would lose waiting emails, their number
     * is confirmed first.
     */
    function send(command, box, confirmed) {
        var cells = box.closest('tr').querySelectorAll('[data-text]');
        cells[0].textContent = config.working;
        return fetch(config.address, {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ action: config.action, _ajax_nonce: config.nonce, command: command, site: box.value, confirmed: confirmed || 0 })
        }).then(function (response) {
            return response.json();
        }).then(function (answer) {
            if (!answer.success) {
                throw new Error();
            }
            if (answer.data.question) {
                if (window.confirm(answer.data.question)) {
                    return send(command, box, answer.data.lost);
                }
                cells[0].textContent = config.cancelled;
                return;
            }
            answer.data.forEach(function (text, index) {
                cells[index].textContent = text;
            });
        }).catch(function () {
            cells[0].textContent = config.error;
        });
    }

    all.addEventListener('change', function () {
        root.querySelectorAll('tbody input').forEach(function (box) {
            box.checked = all.checked;
        });
    });

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            var boxes = Array.from(root.querySelectorAll('tbody input:checked'));
            var done = 0;
            if (boxes.length === 0) {
                status.textContent = config.none;
                return;
            }
            if (button.dataset.question && !window.confirm(button.dataset.question)) {
                return;
            }
            status.textContent = '0 / ' + boxes.length;
            lock(true);
            // One website after the other, so many websites do not start their work at the same time.
            boxes.reduce(function (chain, box) {
                return chain.then(function () {
                    return send(button.dataset.command, box);
                }).then(function () {
                    done += 1;
                    status.textContent = done + ' / ' + boxes.length;
                });
            }, Promise.resolve()).then(function () {
                lock(false);
            });
        });
    });
}());
