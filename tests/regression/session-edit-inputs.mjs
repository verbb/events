// Checks that the session editor reads the date and time inputs Craft renders, using the built CP asset that Craft serves.
// It runs the editor against a small stand-in for the form: Craft's desktop and mobile inputs, in a slideout, where names
// and IDs are namespaced, and on the session's own page, where they aren't.
// Run with: node tests/regression/session-edit-inputs.mjs

import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../src/web/assets/cp/dist/session-edit.js', import.meta.url), 'utf8');

let checks = 0;
const failures = [];
const check = (condition, message) => {
    checks++;

    if (!condition) {
        failures.push(message);
    }
};

// Just enough of the DOM and jQuery for the selectors and calls the editor makes
const node = (tag, attributes = {}, children = []) => {
    const element = { tag, attributes, children, value: attributes.value ?? '', handlers: [] };
    children.forEach((child) => { child.parent = element; });

    return element;
};
const matchesPart = (element, part) => {
    const rules = [...part.matchAll(/:not\(\[([\w-]+)="([^"]*)"\]\)|\[([\w-]+)([*$]?=)"([^"]*)"\]|\.([\w-]+)|:(checked)|^([\w-]+)/g)];

    return rules.every(([, notName, notValue, name, operator, value, className, checked, tag]) => {
        if (notName) {
            return element.attributes[notName] !== notValue;
        }

        if (name) {
            const actual = element.attributes[name] ?? '';

            return operator === '=' ? actual === value : operator === '*=' ? actual.includes(value) : actual.endsWith(value);
        }

        if (className) {
            return (element.attributes.class ?? '').split(' ').includes(className);
        }

        return checked ? Boolean(element.checked) : element.tag === tag;
    });
};
const matches = (element, selector) => {
    const parts = selector.trim().split(/\s+(?![^\[]*\])/);

    if (!matchesPart(element, parts.pop())) {
        return false;
    }

    for (let parent = element.parent; parts.length && parent; parent = parent.parent) {
        if (matchesPart(parent, parts[parts.length - 1])) {
            parts.pop();
        }
    }

    return !parts.length;
};
const descendants = (element) => element.children.flatMap((child) => [child, ...descendants(child)]);
const pad = (number) => String(number).padStart(2, '0');

const wrap = (elements) => ({
    elements,
    length: elements.length,
    find: (selector) => wrap(elements.flatMap((element) => descendants(element).filter((child) => matches(child, selector)))),
    parents: () => wrap([elements[0].parent]),
    val(value) {
        if (value === undefined) {
            return elements[0]?.value;
        }

        elements.forEach((element) => { element.value = String(value); });

        return this;
    },
    attr: (name) => elements[0]?.attributes[name],
    prop: (name) => elements[0]?.[name],
    text(value) { elements.forEach((element) => { element.text = value; }); return this; },
    empty() { elements.forEach((element) => { element.options = []; }); return this; },
    append(option) { elements.forEach((element) => { element.options.push(option.value); }); return this; },
    trigger() { elements.forEach((element) => element.handlers.forEach((handler) => handler({ target: element }))); return this; },
    addClass() { return this; },
    removeClass() { return this; },
    toggleClass() { return this; },
    hasClass: () => false,
    // Craft only sets these up for its desktop inputs
    datepicker() {
        if (elements[0].attributes.type !== 'text') {
            throw new Error('There is no date picker on this input.');
        }

        const [month, day, year] = elements[0].value.split('/').map(Number);

        return year ? new Date(year, month - 1, day) : null;
    },
    timepicker(method, relative) {
        if (elements[0].attributes.type !== 'combobox') {
            throw new Error('There is no time picker on this input.');
        }

        const [, hours, minutes, meridiem] = elements[0].value.match(/^(\d+):(\d+) (AM|PM)$/) ?? [];

        if (!hours) {
            return null;
        }

        const date = new Date(relative ?? Date.now());
        date.setHours((Number(hours) % 12) + (meridiem === 'PM' ? 12 : 0), Number(minutes), 0, 0);

        return date;
    },
});

const open = ({ mobile, slideout, start, end, saved = {}, posted = ['', ''], frenchCanadian = false }) => {
    const name = (name) => slideout ? name.replace(/^\w+/, 'ns[$&]') : name;
    const id = (id) => slideout ? `ns-${id}` : id;
    const show = (date) => {
        if (!date) {
            return ['', ''];
        }

        const [year, month, day, hours, minutes] = date;

        return mobile
            ? [`${year}-${pad(month)}-${pad(day)}`, hours === undefined ? '' : `${pad(hours)}:${pad(minutes)}`]
            : [`${month}/${day}/${year}`, hours === undefined ? '' : frenchCanadian ? `${hours} h ${pad(minutes)}` : `${hours % 12 || 12}:${pad(minutes)} ${hours < 12 ? 'AM' : 'PM'}`];
    };
    const field = (attribute, param, date) => {
        const [dateValue, timeValue] = show(date);

        return node('div', { 'data-attribute': attribute }, [
            node('div', { class: 'datewrapper' }, [
                node('input', { type: mobile ? 'date' : 'text', name: name(`${param}[date]`), value: dateValue }),
                node('input', { type: 'hidden', name: name(`${param}[locale]`), value: 'en-US' }),
                node('input', { type: 'hidden', name: name(`${param}[timezone]`), value: 'UTC' }),
            ]),
            node('div', { class: 'timewrapper' }, [
                node('input', { type: mobile ? 'time' : 'combobox', name: name(`${param}[time]`), value: timeValue }),
            ]),
        ]);
    };
    const offset = (label) => node('input', { type: 'hidden', value: posted[label === 'start' ? 0 : 1], name: name(`occurrenceRange[${label}DateOffset]`), id: id(`occurrence-range-${label}-date-offset`) });
    const [startOffset, endOffset, monthly, pane] = [offset('start'), offset('end'), node('select'), node('div', { id: id('events-session-pane'), ...saved })];
    const hint = node('span', { class: 'hint-text' });
    const range = node('input', { type: 'radio', value: 'all' });
    range.checked = true;
    const [startField, endField] = [field('start-date', 'startDate', start), field('end-date', 'endDate', end)];
    node('form', {}, [
        pane, startField, endField, startOffset, endOffset,
        node('div', { class: 'occurrence-range-field' }, [range]),
        node('p', { class: 'occurrence-hint' }, [hint]),
        node('div', { 'data-attribute': 'frequency-data-monthly-repeat-day' }, [monthly]),
    ]);

    const context = {
        Craft: { t: (category, message, params = {}) => message.replace(/\{(\w+)[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/g, (match, key) => params[key] ?? match) },
        Garnish: { Base: { extend: (methods) => methods } },
        jQuery: (target) => wrap(typeof target === 'string' ? [pane] : target.elements ?? [target]),
        Option: function(text, value) { this.value = value; },
        navigator: { language: 'en-US' },
        Date, Math, Intl,
    };
    runInNewContext(script, context);
    const editor = {
        ...context.Craft.Events.SessionEdit,
        addListener($elements, event, method) {
            $elements.elements.forEach((element) => element.handlers.push((e) => this[method](e)));
        },
    };
    editor.init('pane');

    return {
        change(which, date) {
            const inputs = descendants(which === 'start' ? startField : endField).filter((element) => element.attributes.type !== 'hidden' && element.tag === 'input');

            show(date).forEach((value, index) => {
                if (inputs[index].value !== value) {
                    inputs[index].value = value;
                    wrap([inputs[index]]).trigger();
                }
            });
        },
        offsets: () => [startOffset.value, endOffset.value].join(', '),
        hint: () => hint.text ?? '',
        monthly,
    };
};

const from = { start: [2027, 4, 12, 10, 0], end: [2027, 4, 12, 11, 0] };

for (const mobile of [false, true]) {
    for (const slideout of [true, false]) {
        const where = `${mobile ? 'mobile' : 'desktop'}, ${slideout ? 'slideout' : 'own page'}`;

        let form = open({ mobile, slideout, ...from });
        form.change('start', [2027, 4, 13, 10, 0]);
        form.change('end', [2027, 4, 13, 11, 0]);
        check(form.offsets() === '86400, 86400', `A day later posts a day (${where}, got ${form.offsets()}).`);
        check(form.hint() !== '', `A day later shows the hint (${where}).`);

        form = open({ mobile, slideout, ...from });
        form.change('start', [2027, 4, 12, 11, 0]);
        form.change('end', [2027, 4, 12, 12, 30]);
        check(form.offsets() === '3600, 5400', `A later time posts the difference (${where}, got ${form.offsets()}).`);
        check(form.hint() !== '', `A later time shows the hint (${where}).`);

        form = open({ mobile, slideout, ...from });
        form.change('start', [2027, 4, 13, 14, 0]);
        form.change('end', [2027, 4, 13, 15, 0]);
        check(form.offsets() === '100800, 100800', `A day and four hours later posts both (${where}, got ${form.offsets()}).`);

        // Without a time, the session is saved at midnight
        form = open({ mobile, slideout, ...from });
        form.change('start', [2027, 4, 12]);
        check(form.offsets() === '-36000, 0', `Clearing the time counts from midnight (${where}, got ${form.offsets()}).`);

        // Without both dates, there's nothing to move the other occurrences by
        for (const [label, cleared, kept] of [['start', undefined, 'end'], ['end', undefined, 'start']]) {
            form = open({ mobile, slideout, ...from });
            form.change('start', [2027, 4, 13, 10, 0]);
            form.change('end', [2027, 4, 13, 11, 0]);
            form.change(label, cleared);
            check(form.offsets() === '0, 0', `Clearing the ${label} date after a move posts no change (${where}, got ${form.offsets()}).`);
            check(form.hint() === '', `Clearing the ${label} date after a move clears the hint (${where}, got ${form.hint()}).`);
            form.change(label, [2027, 4, 14, label === 'start' ? 10 : 11, 0]);
            check(form.offsets() === (label === 'start' ? '172800, 86400' : '86400, 172800'), `Entering the ${label} date again counts from the saved date, and the ${kept} date's change is back (${where}, got ${form.offsets()}).`);
            check(form.hint() !== '', `Entering the ${label} date again shows the hint (${where}).`);
        }

        // The session's own page is shown again with the posted dates when its save is refused, along with the saved dates
        const saved = { 'data-saved-start-date': '2027-04-12T10:00', 'data-saved-end-date': '2027-04-12T11:00' };
        form = open({ mobile, slideout, start: [2027, 4, 13, 14, 0], end: [2027, 4, 13, 15, 30], saved, posted: ['100800', '102600'] });
        check(form.offsets() === '100800, 102600', `A form that's shown again keeps the offsets (${where}, got ${form.offsets()}).`);
        check(form.hint() !== '', `A form that's shown again keeps the hint (${where}).`);
        form.change('start', [2027, 4, 14, 14, 0]);
        check(form.offsets() === '187200, 102600', `Another change counts from the saved date (${where}, got ${form.offsets()}).`);
        form.change('start', [2027, 4, 12, 10, 0]);
        form.change('end', [2027, 4, 12, 11, 0]);
        check(form.offsets() === '0, 0', `Changing it back to the saved date posts no change (${where}, got ${form.offsets()}).`);

        // It has no saved dates when neither was changed
        form = open({ mobile, slideout, ...from, posted: ['0', '0'] });
        check(form.offsets() === '0, 0', `Dates that weren't changed post no change when the form is shown again (${where}, got ${form.offsets()}).`);
        form.change('start', [2027, 4, 13, 10, 0]);
        check(form.offsets() === '86400, 0', `A first change after a refused save counts from the date shown (${where}, got ${form.offsets()}).`);

        // Craft reads a blank date with a time as today, and the blank date reset the offsets that were posted
        for (const [label, date, which] of [['end', [2026, 12, 25, 11, 0], 1], ['start', [2026, 12, 25, 10, 0], 0]]) {
            const other = label === 'end' ? 'start' : 'end';
            const [time, otherTime] = label === 'end' ? [[11, 0], [10, 0]] : [[10, 0], [11, 0]];
            const back = (offsets) => (which ? offsets : offsets.reverse()).join(', ');

            form = open({ mobile, slideout, ...from, [label]: date, saved: { [`data-saved-${label}-date`]: saved[`data-saved-${label}-date`] }, posted: ['0', '0'] });
            form.change(label, [2027, 4, 12, ...time]);
            check(form.offsets() === '0, 0', `Putting back the ${label} date after today was shown posts no change (${where}, got ${form.offsets()}).`);
            check(form.hint() === '', `Putting back the ${label} date after today was shown clears the hint (${where}, got ${form.hint()}).`);
            form.change(label, [2027, 4, 13, ...time]);
            check(form.offsets() === back([0, 86400]), `Another ${label} date counts from the saved date, not today (${where}, got ${form.offsets()}).`);

            form = open({ mobile, slideout, [label]: date, [other]: [2027, 4, 13, ...otherTime], saved, posted: ['0', '0'] });
            form.change(label, [2027, 4, 13, ...time]);
            check(form.offsets() === '86400, 86400', `The ${other} date's change is kept when the ${label} date was shown as today (${where}, got ${form.offsets()}).`);

            // Without a time either, the date is still blank
            form = open({ mobile, slideout, ...from, [label]: undefined, saved: { [`data-saved-${label}-date`]: saved[`data-saved-${label}-date`] }, posted: ['0', '0'] });
            check(form.offsets() === '0, 0', `A blank ${label} date posts no change when the form is shown again (${where}, got ${form.offsets()}).`);
            form.change(label, [2027, 4, 13, ...time]);
            check(form.offsets() === back([0, 86400]), `Entering a blank ${label} date after a refused save counts from the saved date (${where}, got ${form.offsets()}).`);
        }

        // With Show Time Zone, dates entered in another time zone are shown again in the editor's own, here three hours behind
        form = open({ mobile, slideout, start: [2027, 4, 13, 7, 0], end: [2027, 4, 13, 8, 0], saved, posted: ['86400', '86400'] });
        check(form.offsets() === '75600, 75600', `Dates shown again in another time zone post their real change (${where}, got ${form.offsets()}).`);
        form.change('start', [2027, 4, 13, 10, 0]);
        form.change('end', [2027, 4, 13, 11, 0]);
        check(form.offsets() === '86400, 86400', `Changing them again counts from the saved dates (${where}, got ${form.offsets()}).`);

        // The offset is a change to the time shown, so it can be undone across a daylight saving change
        form = open({ mobile, slideout, start: [2027, 3, 15, 10, 0], end: [2027, 3, 15, 11, 0], saved: { 'data-saved-start-date': '2027-03-13T10:00', 'data-saved-end-date': '2027-03-13T11:00' }, posted: ['172800', '172800'] });
        form.change('start', [2027, 3, 13, 10, 0]);
        check(form.offsets() === '0, 172800', `The saved date is right across a daylight saving change (${where}, got ${form.offsets()}).`);

        // There's nothing to move the other occurrences by when the session had no dates
        form = open({ mobile, slideout, start: null, end: null });
        form.change('start', from.start);
        form.change('end', from.end);
        check(['0, 0', ', '].includes(form.offsets()), `Dates given to a session without any move nothing else (${where}, got ${form.offsets()}).`);
        form = open({ mobile, slideout, ...from, saved: { 'data-saved-start-date': '', 'data-saved-end-date': '' }, posted: ['0', '0'] });
        form.change('start', [2027, 4, 13, 10, 0]);
        check(form.offsets() === '0, 0', `They still move nothing else after a refused save (${where}, got ${form.offsets()}).`);

        // A new session gets its Monthly options from the date alone, and changing the time keeps the one that was picked
        form = open({ mobile, slideout, start: null, end: null });
        form.change('start', [2027, 4, 13]);
        check(form.monthly.options?.join() === 'onDate,onDay', `Monthly offers its options once there's a date (${where}, got ${form.monthly.options}).`);
        form.monthly.options = [...(form.monthly.options ?? []), 'picked'];
        form.change('start', [2027, 4, 13, 10, 0]);
        check(form.monthly.options.includes('picked'), `Changing the time leaves the Monthly options alone (${where}).`);
    }
}

// Craft's time picker can't read its own times in Canadian French. Mobile inputs don't depend on the language.
for (const [start, end, offsets] of [[[14, 0], [15, 30], '14400, 16200'], [[9, 5], [11, 0], '-3300, 0'], [[0, 0], [23, 59], '-36000, 46740']]) {
    const form = open({ mobile: false, slideout: true, frenchCanadian: true, ...from });
    form.change('start', [2027, 4, 12, ...start]);
    form.change('end', [2027, 4, 12, ...end]);
    check(form.offsets() === offsets, `A time in Canadian French posts the difference (got ${form.offsets()}, expected ${offsets}).`);
}

if (failures.length) {
    failures.forEach((failure) => console.log(`FAIL ${failure}`));
    console.log(`${failures.length} of ${checks} session editor input checks failed on Node ${process.version}.`);
    process.exit(1);
}

console.log(`Passed ${checks} session editor input checks on Node ${process.version}.`);
