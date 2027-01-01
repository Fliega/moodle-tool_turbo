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
 * The Command Center: questions before a change, and the number of waiting jobs.
 *
 * @module     tool_turbo/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {mock, test} from 'node:test';
import {load, modules, page, refusal, seen, send, server, settle, stub, template} from './kit/moodle.mjs';

const STATUS = 'tool_turbo_get_status';
const snapshot = (id, target) => ({id, type: 'Cache mapping', target, source: 'Cache store router', time: '1 January', reverted: false, canrevert: true});

/** Command Center with two changes and some waiting jobs. Returns what the forms send. */
const open = async(queued = 0) => {
    page(template('dashboard', {queued, actionurl: '/action.php', sesskey: 'key', hassnapshots: true, enabled: true,
        snapshots: [snapshot(7, 'core/string'), snapshot(8, '<b>core</b>')]}), {url: 'https://moodle.test/admin/tool/turbo/index.php'});
    const questions = [];
    const notification = globalThis.stubsOfMoodle('core/notification');
    stub('core/notification', {...notification, saveCancel: async(title, question, label, save, cancel) => {
        questions.push({question, save, cancel});
    }});
    const sent = [];
    globalThis.window.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) {
            sent.push(new globalThis.window.FormData(e.target).get('id'));
        }
    });
    (await load('dashboard')).init('[data-region="tturbo-root"]');
    return {questions, sent, undo: (n) => document.querySelectorAll('form[data-tturbo-confirm] button')[n].click()};
};
const later = async(milliseconds) => {
    mock.timers.tick(milliseconds);
    await settle();
};
const waiting = () => document.querySelector('[data-region="tturbo-queuecount"]').textContent;
const asked = () => server.requests.filter((one) => one.name === STATUS).length;

test('every module can be loaded, also on a page without the Command Center', async() => {
    page('');
    for (const name of modules()) {
        (await load(name)).init?.('[data-region="tturbo-root"]');
    }
    assert.equal(server.requests.length, 0);
});

test('a change is undone only after the question, and two clicks ask once', async() => {
    const {questions, sent, undo} = await open();
    undo(0);
    undo(0);
    await settle();
    assert.equal(questions.length, 1);
    questions[0].cancel();
    await settle();
    assert.deepEqual(sent, []);
    undo(1);
    await settle();
    questions[1].save();
    await new Promise((resolve) => {
        setTimeout(resolve, 5);
    });
    assert.deepEqual(sent, ['8']);
});

test('after going back in the browser, the same button asks again', async() => {
    const {questions, sent, undo} = await open();
    undo(0);
    await settle();
    questions[0].save();
    await new Promise((resolve) => {
        setTimeout(resolve, 5);
    });
    undo(0);
    await settle();
    assert.equal(questions.length, 2);
    assert.deepEqual(sent, ['7']);
});

test('the texts of the question are there before the connection can be lost', async() => {
    await open();
    assert.ok(seen.prefetched.includes('core/confirm') && seen.prefetched.includes('core/modal_save_cancel'));
});

test('the number of waiting jobs goes on after an outage, without a row of messages', async() => {
    mock.timers.enable({apis: ['setTimeout']});
    try {
        await open(2);
        server.answers({[STATUS]: {queued: 2}});
        for (const state of ['refused', 'down', 'hanging', 'garbage']) {
            server.state = state;
            await later(10000);
            await later(30000);
        }
        assert.deepEqual([seen.exceptions.length, seen.went.length, waiting()], [0, 0, '2']);
        server.state = 'ok';
        server.answers({[STATUS]: {queued: 1}});
        await later(10000);
        await later(10000);
        assert.equal(waiting(), '1');
        assert.ok(seen.toasts.length);
        server.answers({[STATUS]: {queued: 0}});
        await later(10000);
        assert.deepEqual(seen.went, ['reload']);
        const before = asked();
        await later(60000);
        assert.equal(asked(), before);
    } finally {
        mock.timers.reset();
    }
});

test('a page in the background asks nothing', async() => {
    mock.timers.enable({apis: ['setTimeout']});
    try {
        await open(2);
        server.answers({[STATUS]: {queued: 1}});
        document.visibilityState = 'hidden';
        for (let n = 0; n < 5; n++) {
            await later(10000);
        }
        assert.equal(asked(), 0);
        document.visibilityState = 'visible';
        await later(10000);
        assert.equal(waiting(), '1');
    } finally {
        mock.timers.reset();
    }
});

test('an ended login leads to the login once, a lost right shows one message', async() => {
    mock.timers.enable({apis: ['setTimeout']});
    try {
        await open(2);
        server.state = 'loggedout';
        await later(10000);
        await later(30000);
        assert.deepEqual([seen.went, seen.exceptions.length, asked()], [['reload'], 0, 1]);

        await open(2);
        server.answers({[STATUS]: refusal('nopermissions', 'Sorry')});
        await later(10000);
        await later(30000);
        assert.deepEqual([seen.went.length, seen.exceptions.length, asked()], [0, 1, 1]);
    } finally {
        mock.timers.reset();
    }
});

test('the chosen topology is marked', async() => {
    const profiles = ['shared_low', 'cluster_lb'].map((id) => ({id, name: id, match: 50, active: id === 'shared_low'}));
    page(template('topology_selector', {profiles, auto: false, detectedname: 'One server', confidence: 60, canchange: true, badges: [], evidence: []}));
    (await load('dashboard')).init('[data-region="tturbo-root"]');
    const choice = document.querySelector('input[value="cluster_lb"]');
    choice.checked = true;
    send(choice, 'change');
    assert.deepEqual([...document.querySelectorAll('.tturbo-topo--active input')].map((one) => one.value), ['cluster_lb']);
});
