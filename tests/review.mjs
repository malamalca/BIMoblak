import assert from 'node:assert/strict';
import test from 'node:test';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {CompositeAdapter} from '../resources/review/composites.mjs';

// Exercise the deferred bundle with just the review panel's DOM and a simulated viewer.
const script = readFileSync(new URL('../webroot/js/annotations.js', import.meta.url), 'utf8');
function element(fields = {}) {
    return {
        children: [], events: {}, dataset: {}, style: {}, textContent: '',
        addEventListener(name, fn) { this.events[name] = fn; },
        querySelector(name) { return this[name] ?? null; },
        querySelectorAll(name) { return this[name] ?? []; },
        append(child) { this.children.push(child); },
        prepend(child) { this.children.unshift(child); },
        replaceChildren() { this.children = []; },
        setAttribute(name, value) { this[name] = value; },
        getAttribute(name) { return this[name]; },
        classList: {contains: () => false, toggle() {}},
        scrollIntoView() {}, focus() {}, remove() {}, click() {},
        ...fields,
    };
}

function panel({preview = true, writable = true, composites} = {}) {
    const count = element();
    const tab = element({'[data-count]': count});
    const card = element();
    const item = element({
        dataset: {number: '1', anchor: '{"page":2,"x":0.4,"y":0.6}'},
        closest: () => card, '.note-body': element(),
    });
    const list = element({children: [card], '[data-anchor]': [item], dataset: {nextNumber: '2'}});
    const workspace = element();
    const surface = element({
        closest: () => workspace, replaceWith() {},
        after(layer) { this.layer = layer; },
        getBoundingClientRect: () => ({left: 10, top: 20, width: 100, height: 200}),
    });
    if (composites) {
        surface.dataset.composites = '';
        surface['[data-composite-target]'] = composites.slots;
        surface['[data-composite-count]'] = [composites.count];
        surface['[data-add-composite-note]'] = writable
            ? {content: {firstElementChild: {cloneNode: () => element()}}} : null;
        item.dataset.anchor = composites.slots[composites.selected ?? 1].dataset.compositeTarget;
    }
    const mark = element({disabled: true});
    const options = element({hidePopover() {}});
    const form = element({
        elements: {comment: element(), annotation: element(), annotation_action: element(), annotation_id: element()},
        '[type=submit]': element(), '[data-cancel]': element(), '[data-move-pin]': element(), reset() {},
    });
    const editor = element({
        hidden: true, form, label: element(), '[data-next-pin]': element(), '[role=alert]': element(),
        '[data-hint]': element(), '[data-placement-status]': element({dataset: {found: 'check', missing: 'select'}}),
        '.note-warning': element(),
    });
    const tools = element({
        '.note-list': list, '.note-filter': element(), '#note-filter': options, '.note-filter-empty': element(),
        '[data-mark]': writable ? mark : null, '.note-editor': editor, '.note-saved': element(),
        '#note-menu': element({'[data-operation=move]': element()}), '.note-empty': element(), '.note-tools': element(),
    });
    const document = element({
        '.review-notes': tools, '.review-tabs': element(), '.review-history': element(),
        '.review-preview [data-review-surface]': preview ? surface : null,
        getElementById: () => tab, createElement: () => element({closest: () => composites?.details}),
    });
    runInNewContext(script, {document, window: element()});
    return {surface, notes: surface.reviewNotes, mark, form, item, count, editor, card, list, options, tools};
}

test('Plain discussions still filter comments when there is no viewer', () => {
    const {count, notes} = panel({preview: false, writable: false});
    assert.equal(count.textContent, 1);
    assert.equal(notes, undefined);
});

test('Filtering hides a linked comment when there is no viewer', () => {
    const {card, list, options, count} = panel({preview: false, writable: false});
    let focused = true;
    card.matches = () => focused;
    card.removeAttribute = () => { focused = false; };
    list['[data-focus]'] = card;
    options.onclick({target: {closest: () => ({dataset: {status: 'resolved'}})}});
    assert.equal(card.hidden, true);
    assert.equal(focused, false);
    assert.equal(count.textContent, 0);
});

test('Sheet controls wait for rendering and preserve page coordinates while moving a pin', () => {
    const {surface, notes, mark, form, item, editor} = panel();
    const sheet = notes.sheet(anchor => sheet.page(anchor.page));
    sheet.page(0);
    assert.equal(mark.disabled, true);
    sheet.page(1);
    assert.equal(mark.disabled, false);
    const pin = surface.layer.children[0];
    assert.equal(pin.hidden, true);
    item.onclick();
    assert.equal(pin.hidden, false);
    assert.equal(pin.style.left, '40%');
    mark.onclick();
    surface.events.click({clientX: 35, clientY: 120});
    assert.deepEqual(JSON.parse(form.elements.annotation.value), {page: 2, x: 0.25, y: 0.5});
    sheet.page(0);
    surface.events.click({clientX: 110, clientY: 220});
    assert.equal(JSON.parse(form.elements.annotation.value).x, 0.25);
    sheet.page(3);
    surface.events.click({clientX: 110, clientY: 220});
    assert.deepEqual(JSON.parse(form.elements.annotation.value), {page: 3, x: 1, y: 1});
    form['[data-cancel]'].onclick();
    assert.equal(notes.placing, false);
    assert.equal(editor.hidden, true);
});

test('Carry previews the same page, allows moving, and sends only the confirmed location', async () => {
    const {surface, notes, form, tools, editor} = panel();
    const sheet = notes.sheet(anchor => { if (anchor.page <= 2) sheet.page(anchor.page); });
    sheet.page(1);
    const submitted = [];
    const button = element({
        dataset: {text: 'Height', placeNote: '{"page":2,"x":0.1,"y":0.4}'},
        form: element({elements: {annotation: element()}, requestSubmit() { submitted.push(this.elements.annotation.value); }}),
    });
    const begin = () => tools.events.click({target: {closest: () => button}});
    await begin();
    assert.equal(form.elements.comment.readOnly, true);
    assert.equal(editor['[data-placement-status]'].textContent, 'check');
    assert.equal(form.elements.annotation.value, button.dataset.placeNote);
    assert.equal(submitted.length, 0);
    surface.events.click({clientX: 35, clientY: 120});
    await form.onsubmit({preventDefault() {}});
    assert.deepEqual(submitted, ['{"page":2,"x":0.25,"y":0.5}']);
    form['[data-cancel]'].onclick();
    button.dataset.placeNote = '{"page":3,"x":0.1,"y":0.4}';
    await begin();
    assert.equal(editor['[data-placement-status]'].textContent, 'select');
    assert.equal(form['[type=submit]'].disabled, true);
});

test('A read-only model projects pins and restores a viewpoint on selection', () => {
    const {notes, surface} = panel({writable: false});
    let shown = 0;
    notes.model({project: () => ({x: 0.125, y: 0.75}), show: () => shown++});
    const pin = surface.layer.children[0];
    assert.equal(pin.style.left, '12.5%');
    pin.onclick();
    assert.equal(shown, 1);
    assert.equal(notes.canSelect, undefined);
});

test('A text viewer finishes placement on selection without creating a snapshot', () => {
    const {notes, form, mark} = panel();
    const anchor = {start: 4, quote: 'Izbor'};
    let rendered;
    notes.ready({
        finishOnPick: true, selection: () => anchor, highlight() {}, show() {},
        draw(items, draft) { rendered = draft?.anchor; },
    });
    mark.onclick();
    assert.equal(notes.placing, false);
    assert.deepEqual(rendered, anchor);
    assert.deepEqual(JSON.parse(form.elements.annotation.value), anchor);
});

function construction() {
    const count = element();
    const details = element({open: false, '[data-composite-count]': count});
    const slots = [null, 1, 2].map(layer => element({
        dataset: {compositeTarget: JSON.stringify({composite: 'Z01', layer, quote: 'Stena ' + layer})},
        closest: () => details,
    }));
    return {slots, details, count};
}

test('Linked suggestions require a unique match even when a row has moved', () => {
    const rows = [1, 2].map(item => element({
        dataset: {compositeTarget: JSON.stringify({chapter: 1, item, quote: 'Row ' + item})},
    }));
    const viewer = new CompositeAdapter(element({'[data-composite-target]': rows}), {});
    const old = {chapter: 1, item: 1, quote: 'Row 2'};
    assert.equal(viewer.suggest(old).anchor.item, 2);
    rows[0].dataset.compositeTarget = JSON.stringify(old);
    assert.equal(viewer.suggest(old), undefined);
});

test('Construction and layer buttons start distinct drafts and preserve text on retargeting', () => {
    const composites = construction();
    const {form, editor, notes, mark} = panel({composites});
    const [whole, first, second] = composites.slots;
    whole.children[0].onclick();
    assert.equal(editor.hidden, false);
    assert.equal(notes.placing, false);
    assert.equal(second.children[0].disabled, true);
    assert.equal(JSON.parse(form.elements.annotation.value).layer, null);
    form.elements.comment.value = 'Debelina';
    form['[data-move-pin]'].onclick();
    assert.equal(second.children[0].disabled, false);
    second.children[0].onclick();
    assert.equal(JSON.parse(form.elements.annotation.value).layer, 2);
    assert.equal(form.elements.comment.value, 'Debelina');
    form['[data-cancel]'].onclick();
    assert.equal(whole.children[0].disabled, false);
    mark.onclick();
    first.children[0].onclick();
    assert.equal(JSON.parse(form.elements.annotation.value).layer, 1);
});

test('Read-only construction notes open the matching row and respect the discussion filter', () => {
    const composites = construction();
    const {item, card, options} = panel({composites, writable: false});
    const [whole, first, second] = composites.slots;
    assert.equal(whole.children.length + second.children.length, 0);
    const pin = first.children[0];
    assert.equal(pin.textContent, '#1');
    assert.equal(composites.count.hidden, false);
    item.onclick();
    assert.equal(composites.details.open, true);
    assert.equal(pin['aria-pressed'], 'true');
    pin.onclick();
    assert.equal(item['aria-pressed'], 'false');
    card.matches = () => false;
    options.onclick({target: {closest: () => ({dataset: {status: 'resolved'}})}});
    assert.equal(pin.hidden, true);
    assert.equal(composites.count.hidden, true);
});

test('Schedule notes distinguish items in separate chapters and can target a standalone parent', () => {
    const count = element();
    const details = element({open: false, '[data-composite-count]': count});
    const slot = (chapter, item) => element({
        dataset: {compositeTarget: JSON.stringify({chapter, item, quote: 'Fasada'})},
        closest: () => chapter === 1 ? null : details,
    });
    const slots = [slot(1, null), slot(2, null), slot(2, 1), slot(3, 1)];
    const {item, form} = panel({composites: {slots, details, count, selected: 2}});
    assert.equal(slots[2].children[1].textContent, '#1');
    assert.equal(slots[3].children.length, 1);
    item.onclick();
    assert.equal(details.open, true);
    slots[0].children[0].onclick();
    assert.deepEqual(JSON.parse(form.elements.annotation.value), {chapter: 1, item: null, quote: 'Fasada'});
    form['[data-move-pin]'].onclick();
    slots[3].children[0].onclick();
    assert.deepEqual(JSON.parse(form.elements.annotation.value), {chapter: 3, item: 1, quote: 'Fasada'});

    let scrolled = false;
    const heading = slot(1, null);
    heading.scrollIntoView = () => { scrolled = true; };
    const parent = panel({composites: {slots: [heading], count, selected: 0}, writable: false});
    parent.item.onclick();
    assert.equal(scrolled, true);
    assert.equal(heading.children[0]['aria-pressed'], 'true');
});
