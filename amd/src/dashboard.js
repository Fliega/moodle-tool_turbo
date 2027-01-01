// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Command Center behaviour: confirmations, job polling, copy buttons, topology cards.
 *
 * Every action works without JavaScript (plain POST forms). This module only adds:
 *  - a confirmation dialog for forms marked with data-tturbo-confirm;
 *  - polling of tool_turbo_get_status while Turbo jobs wait for cron, with a reload when
 *    they finish, so admins see the new score without refreshing by hand;
 *  - Moodle's copy to clipboard behaviour for the blueprint snippets;
 *  - highlighting of the selected topology card.
 *
 * @module     tool_turbo/dashboard
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {add as addToast} from 'core/toast';
import {prefetchStrings, prefetchTemplates} from 'core/prefetch';
import {getString} from 'core/str';
import 'core/copy_to_clipboard';

/** @type {number} Poll interval in milliseconds. */
const POLL = 10000;

/** @type {number} Longest wait for an answer in milliseconds. */
const TIMEOUT = 30000;

/** @type {number} Stop polling after this many attempts (about 15 minutes). */
const MAXPOLLS = 90;

/**
 * Asks for confirmation before submitting marked forms.
 *
 * @param {HTMLElement} root
 */
const bindConfirmations = (root) => {
    let confirmed = null;
    let opening = false;
    root.addEventListener('submit', async(e) => {
        const form = e.target.closest('form[data-tturbo-confirm]');
        if (!form) {
            return;
        }
        if (form === confirmed) {
            // One question for each time: the browser may bring this page back as it was.
            confirmed = null;
            return;
        }
        e.preventDefault();
        if (opening) {
            return;
        }
        opening = true;
        try {
            const title = await getString('confirm', 'core');
            await Notification.saveCancel(title, form.dataset.tturboConfirm, title, () => {
                confirmed = form;
                // Resubmit in a new task: browsers ignore requestSubmit() while a submit event is still dispatching.
                window.setTimeout(() => form.requestSubmit(), 0);
            }, () => undefined, {triggerElement: e.submitter});
        } catch (error) {
            Notification.exception(error);
        } finally {
            opening = false;
        }
    });
};

/**
 * Polls the status while jobs are queued.
 *
 * @param {HTMLElement} root
 */
const pollQueue = (root) => {
    const badge = root.querySelector('[data-region="tturbo-queue"]');
    const count = root.querySelector('[data-region="tturbo-queuecount"]');
    let queued = parseInt(root.dataset.queued || '0', 10);
    if (!badge || queued <= 0) {
        return;
    }
    let polls = 0;
    const tick = async() => {
        if (document.hidden) {
            // Nobody is looking: ask again later, without a request.
            window.setTimeout(tick, POLL);
            return;
        }
        polls++;
        try {
            // Asking does not count as activity, so an open page does not keep the login alive.
            const [status] = await Promise.all(Ajax.call(
                [{methodname: 'tool_turbo_get_status', args: {}}],
                true,
                true,
                true,
                TIMEOUT
            ));
            if (status.queued < queued) {
                addToast(await getString('jobfinished', 'tool_turbo'));
            }
            queued = status.queued;
            count.textContent = queued;
            if (queued === 0) {
                badge.hidden = true;
                window.location.reload();
                return;
            }
        } catch (err) {
            if (['servicerequireslogin', 'invalidsesskey', 'requireloginerror'].includes(err?.errorcode)) {
                // The login has ended. The page itself leads to the login, and back here afterwards.
                window.location.reload();
                return;
            }
            if (err?.errorcode) {
                Notification.exception(err);
                return;
            }
            // Only the connection: the next try may work again.
        }
        if (polls < MAXPOLLS) {
            window.setTimeout(tick, POLL);
        }
    };
    window.setTimeout(tick, POLL);
};

/**
 * Marks the chosen topology card.
 *
 * @param {HTMLElement} root
 */
const bindTopology = (root) => {
    root.addEventListener('change', (e) => {
        if (!e.target.matches('input[name="profile"]')) {
            return;
        }
        root.querySelectorAll('.tturbo-topo').forEach((card) => {
            card.classList.toggle('tturbo-topo--active', card.contains(e.target));
        });
    });
};

/**
 * Initialises the module.
 *
 * @param {string} selector
 */
export const init = (selector) => {
    const root = document.querySelector(selector);
    if (!root) {
        return;
    }
    prefetchStrings('core', ['confirm', 'cancel']);
    prefetchTemplates(['core/modal_save_cancel']);
    bindConfirmations(root);
    pollQueue(root);
    bindTopology(root);
};
