// Checks the occurrence offsets the session editor posts, using the built CP asset that Craft serves.
// Run with the editor's time zone: TZ=America/Los_Angeles node tests/regression/session-edit-offsets.mjs

import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

if (Intl.DateTimeFormat().resolvedOptions().timeZone !== 'America/Los_Angeles') {
    throw new Error('Run with TZ=America/Los_Angeles, so the dates cross US daylight saving changes.');
}

const script = readFileSync(new URL('../../src/web/assets/cp/dist/session-edit.js', import.meta.url), 'utf8');
const context = { Craft: {}, Garnish: { Base: { extend: (methods) => methods } }, jQuery: () => ({}), Date, Math };
runInNewContext(script, context);
const editor = context.Craft.Events.SessionEdit;

let checks = 0;
const check = (condition, message) => {
    if (!condition) {
        throw new Error(message);
    }

    checks++;
};

// Edits one occurrence from `from` to `to` (local dates and times) and returns the posted start and end offsets.
const offsets = (from, to, duration = 3600000) => {
    const input = () => ({ value: null, val(value) { this.value = value; } });
    const state = {
        ...editor,
        currentStartDate: new Date(...from),
        currentEndDate: new Date(new Date(...from).getTime() + duration),
        $startDate: 'start',
        $endDate: 'end',
        $startDateOffsetInput: input(),
        $endDateOffsetInput: input(),
        getDate: ($el) => $el === 'start' ? new Date(...to) : new Date(new Date(...to).getTime() + duration),
    };
    editor.updateOffsets.call(state);

    return [state.$startDateOffsetInput.value, state.$endDateOffsetInput.value];
};

const day = 86400;

// US daylight saving time starts on Sun 14 March 2027 and ends on Sun 7 November 2027.
let actual = offsets([2027, 2, 13, 10, 0], [2027, 2, 15, 10, 0]);
check(actual[0] === 2 * day && actual[1] === 2 * day, `Moving Sat 13 Mar 10:00 to Mon 15 Mar 10:00 posts two days (got ${actual}).`);

actual = offsets([2027, 2, 13, 0, 0], [2027, 2, 15, 0, 0]);
check(actual[0] === 2 * day, `Moving a date-only value across the spring change posts two days (got ${actual}).`);

actual = offsets([2027, 10, 6, 10, 0], [2027, 10, 8, 10, 0]);
check(actual[0] === 2 * day, `Moving Sat 6 Nov 10:00 to Mon 8 Nov 10:00 posts two days (got ${actual}).`);

actual = offsets([2027, 2, 15, 10, 0], [2027, 2, 13, 10, 0]);
check(actual[0] === -2 * day, `Moving back across the spring change posts minus two days (got ${actual}).`);

actual = offsets([2027, 2, 13, 10, 0], [2027, 2, 15, 11, 30]);
check(actual[0] === 2 * day + 5400, `Moving across the change and changing the time posts the change shown (got ${actual}).`);

// Moves that don't cross a change are unchanged.
actual = offsets([2027, 2, 2, 10, 0], [2027, 2, 3, 10, 0]);
check(actual[0] === day && actual[1] === day, `Moving a day in early March posts one day (got ${actual}).`);

actual = offsets([2027, 2, 2, 10, 0], [2027, 2, 2, 11, 0]);
check(actual[0] === 3600, `Moving an hour posts one hour (got ${actual}).`);

console.log(`Passed ${checks} session editor offset checks on Node ${process.version}.`);
