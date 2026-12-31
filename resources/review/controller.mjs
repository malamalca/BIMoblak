import {discussion} from './discussion.mjs';
import {createEditor} from './editor.mjs';
import {CompositeAdapter} from './composites.mjs';
import {SheetAdapter, ModelAdapter} from '../viewer/pins.mjs';

function connect(tools) {
    const surface = document.querySelector('.review-preview [data-review-surface]');
    const tab = document.getElementById('tab-notes');
    const notes = new Map();
    const state = {viewer: null};
    let editing;
    const panel = discussion(tools, tab, highlight, redraw);
    // Filtering a plain discussion also clears the highlight, so highlight() needs the list without a viewer.
    const {linked, list, filter, status, filterNotes} = panel;
    if (!surface) return;
    const mark = tools.querySelector('[data-mark]');
    const editor = tools.querySelector('.note-editor');
    const saved = tools.querySelector('.note-saved');
    const history = document.querySelector('.review-history');

    function redraw() {
        state.viewer?.draw(notes, editing?.draft, editing?.target);
    }
    function highlight(number) {
        list.querySelector('[data-focus]')?.removeAttribute('data-focus');
        for (const [key, {item}] of notes) {
            item.setAttribute('aria-pressed', String(key === number));
        }
        state.viewer?.highlight(number);
    }
    function toggle(number, fromPin) {
        if (notes.get(number).item.getAttribute('aria-pressed') === 'true') {
            highlight(null);
            return;
        }
        select(number, fromPin);
    }
    async function select(number, fromPin = false) {
        const note = notes.get(number);
        if (!note || !state.viewer) return;
        saved.hidden = true;
        tab.click();
        if (note.card.hidden) filterNotes(status(note.card));
        highlight(number);
        await state.viewer.show(note.anchor, number, fromPin);
        if (fromPin) {
            note.item.scrollIntoView({block: 'nearest'});
        }
    }
    function readNotes() {
        notes.clear();
        if (state.viewer) editing?.enable();
        for (const item of list.querySelectorAll('[data-anchor]')) {
            const number = item.dataset.number;
            const card = item.closest('.note-card');
            item.onclick = () => toggle(number, false);
            item.disabled = !state.viewer;
            notes.set(number, {item, card, anchor: JSON.parse(item.dataset.anchor)});
        }
        for (const button of history.querySelectorAll('[data-jump]')) {
            button.disabled = !state.viewer;
            button.onclick = () => select(button.dataset.jump);
        }
        const exportLink = tools.querySelector('[data-bcf]');
        if (exportLink) exportLink.hidden = !notes.size;
        state.viewer?.setNotes?.(notes);
        filterNotes(filter.value);
    }
    readNotes();

    if (mark) {
        editing = createEditor(state, panel, {
            tools, surface, notes, tab, mark, editor, saved, history, highlight, redraw, readNotes,
        });
    }

    // Every adapter draws annotations, highlights the active one and navigates to its anchor.
    surface.reviewNotes = {
        sheet(navigate) { return new SheetAdapter(surface, this, navigate); },
        model(options) { this.ready(new ModelAdapter(surface, this, options)); },
        ready(adapter) {
            state.viewer = adapter;
            adapter.setNotes?.(notes);
            editing?.enable();
            for (const {item} of notes.values()) item.disabled = false;
            for (const button of history.querySelectorAll('[data-jump]')) button.disabled = false;
            redraw();
            const number = linked?.querySelector('[data-number]')?.dataset.number;
            if (number) select(number);
        },
        available(enabled) { if (mark) mark.disabled = !enabled; },
        redraw,
        edit: (...args) => editing?.edit(...args),
        select: number => toggle(number, true),
        annotate: anchor => editing?.annotate(anchor),
        get canSelect() { return editing?.canSelect; },
        get placing() { return editing?.placing; },
        cancel: () => editing?.cancel(),
    };
    if (surface.dataset.composites !== undefined) {
        surface.reviewNotes.ready(new CompositeAdapter(surface, surface.reviewNotes));
    }
}

connect(document.querySelector('.review-notes'));
