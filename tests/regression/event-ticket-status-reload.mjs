// Checks when the event editor reloads after a ticket update, using the built CP asset that Craft serves.
// Run with: node tests/regression/event-ticket-status-reload.mjs

import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../src/web/assets/cp/dist/event-edit.js', import.meta.url), 'utf8');

let checks = 0;
const check = (condition, message) => {
    if (!condition) {
        throw new Error(message);
    }

    checks++;
};

// An event's page while its tickets update. `poll()` answers one status request with the given state.
const open = () => {
    const page = { reloads: 0, polling: false, slideouts: [] };
    const $element = { attr: () => $element, css: () => $element, text: () => $element, find: () => $element };
    let state;
    const context = {
        Craft: {
            Slideout: { get openPanels() { return page.slideouts; } },
            cp: { runQueue() {} },
            t: (category, message) => message,
        },
        Garnish: { Base: { extend: (methods) => methods } },
        jQuery: () => $element,
        fetch: async () => ({ ok: true, json: async () => ({ state, progress: 0.5 }) }),
        window: {
            location: { reload: () => { page.reloads++; } },
            setInterval: () => { page.polling = true; return 1; },
            clearInterval: () => { page.polling = false; },
        },
        Math,
    };
    runInNewContext(script, context);
    const editor = { ...context.Craft.Events.EventEdit, $ticketStatus: $element, statusUrl: 'status', pollInterval: null, isPolling: false };

    page.poll = async (newState) => {
        state = newState;
        editor.pollInterval ? editor.poll() : editor.startPolling();
        await new Promise((resolve) => { setTimeout(resolve); });
    };

    return page;
};

for (const state of ['complete', 'pending', 'failed']) {
    let page = open();
    await page.poll('running');
    check(page.reloads === 0 && page.polling, `The page keeps checking while the update runs (${state}).`);
    await page.poll(state);
    check(page.reloads === 1 && !page.polling, `The page reloads once the update is ${state}.`);

    // Reloading would lose what's typed in a session or ticket type
    page = open();
    await page.poll('running');
    page.slideouts = [{}];
    await page.poll(state);
    check(page.reloads === 0, `The page doesn't reload while a slideout is open (${state}).`);
    check(page.polling, `The page keeps checking while a slideout is open (${state}).`);
    page.slideouts = [];
    await page.poll(state);
    check(page.reloads === 1 && !page.polling, `The page reloads once the slideout is closed (${state}).`);
}

// Saving the slideout can start another update, which is waited for as well
const page = open();
await page.poll('running');
page.slideouts = [{}];
await page.poll('complete');
page.slideouts = [];
await page.poll('queued');
check(page.reloads === 0 && page.polling, 'Another update is waited for before reloading.');
await page.poll('complete');
check(page.reloads === 1, 'The page reloads once the other update is complete.');

console.log(`Passed ${checks} event ticket status reload checks on Node ${process.version}.`);
