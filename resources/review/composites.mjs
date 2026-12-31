// Both linked viewers place notes on a section or on one of its rows in the selected issue.
export class CompositeAdapter {
    finishOnPick = true;
    targets = new Map();
    pins = new Map();
    buttons = [];

    constructor(surface, notes) {
        this.notes = notes;
        const template = surface.querySelector('[data-add-composite-note]');
        this.counts = surface.querySelectorAll('[data-composite-count]');
        for (const slot of surface.querySelectorAll('[data-composite-target]')) {
            const anchor = JSON.parse(slot.dataset.compositeTarget);
            this.targets.set(this.key(anchor), slot);
            if (!template) continue;
            const add = template.content.firstElementChild.cloneNode(true);
            add.title = 'Dodaj pripombo · ' + anchor.quote;
            add.setAttribute('aria-label', add.title);
            add.onclick = () => {
                if (notes.canSelect) notes.annotate(anchor);
            };
            this.buttons.push(add);
            slot.append(add);
        }
    }

    key(anchor) {
        return JSON.stringify('chapter' in anchor
            ? [anchor.chapter, anchor.item]
            : [anchor.composite, anchor.layer]);
    }

    suggest(old) {
        const matches = [];
        for (const slot of this.targets.values()) {
            const anchor = JSON.parse(slot.dataset.compositeTarget);
            if (anchor.quote !== old.quote) continue;
            if ('composite' in old && !old.composite.startsWith('index:') && old.composite !== anchor.composite) continue;
            matches.push(anchor);
        }
        if (matches.length === 1) return {anchor: matches[0]};
    }

    revealDraft(anchor) {
        this.show(anchor);
    }

    place() {
        for (const add of this.buttons) add.disabled = !this.notes.canSelect;
    }

    setNotes(items) {
        for (const pin of this.pins.values()) pin.remove();
        this.pins.clear();
        for (const [number, {item, card, anchor}] of items) {
            const slot = this.targets.get(this.key(anchor));
            if (!slot) continue;
            const pin = document.createElement('button');
            pin.type = 'button';
            pin.className = 'composite-pin';
            pin.classList.toggle('resolved', card.classList.contains('resolved'));
            pin.textContent = '#' + number;
            pin.title = pin.textContent + ' · ' + item.querySelector('.note-body').textContent;
            pin.setAttribute('aria-label', pin.title);
            pin.setAttribute('aria-pressed', 'false');
            pin.onclick = () => this.notes.select(number);
            this.pins.set(number, pin);
            slot.append(pin);
        }
    }

    draw(items, draft, target) {
        this.place();
        this.draft?.remove();
        const totals = new Map();
        for (const [number, pin] of this.pins) {
            const note = items.get(number);
            pin.hidden = note.card.hidden || !!(draft && note === target);
            if (pin.hidden) continue;
            // Chapters with only subchapters have a standalone heading and always-visible pins.
            const count = pin.closest('details')?.querySelector('[data-composite-count]');
            if (count) totals.set(count, (totals.get(count) || 0) + 1);
        }
        for (const count of this.counts) {
            count.hidden = !totals.has(count);
            count.textContent = 'Pripombe (' + (totals.get(count) || 0) + ')';
        }
        if (draft) {
            this.draft = document.createElement('span');
            this.draft.className = 'composite-pin draft';
            this.draft.textContent = '#' + draft.number;
            this.targets.get(this.key(draft.anchor)).append(this.draft);
        }
    }

    highlight(number) {
        for (const [key, pin] of this.pins) {
            pin.setAttribute('aria-pressed', String(key === number));
        }
    }

    show(anchor, number, fromPin) {
        const slot = this.targets.get(this.key(anchor));
        if (!slot || fromPin) return;
        const details = slot.closest('details');
        if (details) details.open = true;
        slot.scrollIntoView({block: 'center'});
    }
}
