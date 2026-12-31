// PDF pages, raster images and model projections all use normalised screen positions.
class PinAdapter {
    constructor(canvas, notes) {
        this.canvas = canvas;
        this.notes = notes;
        this.layer = document.createElement('div');
        this.layer.className = 'review-pins';
        canvas.after(this.layer);
        this.pins = new Map();
    }

    setNotes(items) {
        this.pins.clear();
        this.layer.replaceChildren();
        this.draft = null;
        for (const [number, {item, card}] of items) {
            const pin = document.createElement('button');
            pin.type = 'button';
            pin.classList.toggle('resolved', card.classList.contains('resolved'));
            pin.textContent = number;
            pin.title = '#' + number + ' · ' + item.querySelector('.note-body').textContent;
            pin.setAttribute('aria-label', pin.title);
            pin.setAttribute('aria-pressed', 'false');
            pin.onclick = () => this.notes.select(number);
            this.layer.prepend(pin);
            this.pins.set(number, pin);
        }
    }

    position(pin, point) {
        pin.hidden = !point;
        if (point) {
            pin.style.left = 100 * point.x + '%';
            pin.style.top = 100 * point.y + '%';
        }
    }

    draw(items, draft, target) {
        for (const [number, note] of items) {
            const visible = !note.card.hidden && !(draft && note === target);
            this.position(this.pins.get(number), visible && this.project(note.anchor));
        }
        if (!draft) {
            this.draft?.remove();
            this.draft = null;
            return;
        }
        if (!this.draft) {
            this.draft = document.createElement('span');
            this.draft.className = 'draft';
            this.layer.append(this.draft);
        }
        this.draft.textContent = draft.number;
        this.position(this.draft, this.project(draft.anchor));
    }

    highlight(number) {
        for (const [key, pin] of this.pins) {
            pin.classList.toggle('selected', key === number);
            pin.setAttribute('aria-pressed', String(key === number));
        }
    }

    async show(anchor, number, fromPin) {
        if (!fromPin || this.focusOnPick) await this.navigate?.(anchor);
        const pin = this.pins.get(number);
        if (!fromPin && pin && !pin.hidden) pin.scrollIntoView({block: 'center', inline: 'center'});
    }

    place(on) {
        this.layer.classList.toggle('placing', on);
        if (on) this.prepare?.();
    }

    // Capture the rendered sheet or primary model only, without other comments or portal content.
    snapshot(x, y) {
        const canvas = this.canvas;
        const image = document.createElement('canvas');
        const ratio = Math.min(1, 480 / Math.max(canvas.width, canvas.height));
        image.width = Math.max(1, Math.round(canvas.width * ratio));
        image.height = Math.max(1, Math.round(canvas.height * ratio));
        const ctx = image.getContext('2d');
        ctx.drawImage(canvas, 0, 0, image.width, image.height);
        ctx.beginPath();
        ctx.arc(x * image.width, y * image.height, 8, 0, 2 * Math.PI);
        ctx.lineWidth = 5;
        ctx.strokeStyle = 'white';
        ctx.stroke();
        ctx.lineWidth = 3;
        ctx.strokeStyle = '#d72231';
        ctx.stroke();
        return image.toDataURL('image/png').split(',')[1];
    }
}

export class SheetAdapter extends PinAdapter {
    constructor(canvas, notes, navigate) {
        const sheet = document.createElement('div');
        sheet.className = 'note-sheet';
        canvas.replaceWith(sheet);
        sheet.append(canvas);
        super(canvas, notes);
        this.navigate = navigate;
        canvas.addEventListener('click', event => {
            if (!notes.placing || !this.current) return;
            const rect = canvas.getBoundingClientRect();
            const x = (event.clientX - rect.left) / rect.width;
            const y = (event.clientY - rect.top) / rect.height;
            notes.edit({page: this.current, x, y}, x, y);
        });
    }

    page(value) {
        this.current = value;
        // A deep link may navigate to another page. Wait for the first successful render.
        if (value && !this.connected) {
            this.connected = true;
            this.notes.ready(this);
        } else if (this.connected) {
            this.notes.available(!!value);
            this.notes.redraw();
        }
    }

    project(anchor) {
        return this.current === anchor.page && anchor;
    }

    async suggest({page, x, y}) {
        if (!Number.isInteger(page)) return;
        const anchor = {page, x, y};
        await this.navigate?.(anchor);
        if (this.current === page) return {anchor, x, y};
    }

    revealDraft() {
        this.draft?.scrollIntoView({block: 'center', inline: 'center'});
    }
}

export class ModelAdapter extends PinAdapter {
    constructor(canvas, notes, {prepare, project, show, suggest}) {
        super(canvas, notes);
        this.prepare = prepare;
        this.project = project;
        this.navigate = show;
        this.suggest = suggest;
        this.focusOnPick = true;
    }
}
