import {render} from './render.mjs';
import {selection, selectedRange, drawMarks} from './selection.mjs';

const root = document.querySelector('[data-markdown]');
const body = root.querySelector('.markdown-body');
const pane = root.querySelector('.markdown-window');
const notice = root.querySelector('[data-notice]');

function connect(notes) {
    let active;
    const button = root.querySelector('[data-comment-selection]');
    function highlight(number) {
        active = number;
        for (const mark of body.querySelectorAll('mark')) {
            mark.classList.toggle('selected', mark.dataset.notes.split(' ').includes(number));
        }
    }
    notes.ready({
        finishOnPick: true,
        suggest({quote}) {
            if (!quote) return;
            const text = body.textContent;
            const start = text.indexOf(quote);
            if (start >= 0 && start === text.lastIndexOf(quote)) return {anchor: {start, quote}};
        },
        revealDraft() {
            body.querySelector('mark[data-notes~="draft"]')?.scrollIntoView({block: 'center'});
        },
        selection() {
            const anchor = selection(body, window.getSelection());
            return anchor && anchor.quote.length <= Number(button.dataset.max) ? anchor : null;
        },
        draw(items, draft, target) {
            const anchors = new Map();
            const resolved = new Set();
            for (const [id, note] of items) {
                if (note.card.hidden || (draft && target === note)) continue;
                anchors.set(id, note.anchor);
                if (note.card.classList.contains('resolved')) resolved.add(id);
            }
            if (draft) anchors.set('draft', draft.anchor);
            drawMarks(body, anchors, resolved);
            highlight(active);
        },
        highlight,
        show(anchor, number, fromPin) {
            if (fromPin) return;
            body.querySelector('mark[data-notes~="' + number + '"]')?.scrollIntoView({block: 'center'});
        },
    });
    body.addEventListener('click', event => {
        if (notes.placing) {
            event.preventDefault();
            return;
        }
        const mark = event.target.closest('mark');
        if (!mark || mark.closest('a[href]') || !window.getSelection().isCollapsed) return;
        const ids = mark.dataset.notes.split(' ').filter(id => id !== 'draft');
        if (ids.length) notes.select(ids[(ids.indexOf(active) + 1) % ids.length]);
    });
    if (!button) return;
    const label = button.textContent.trim();
    function update() {
        const selected = window.getSelection();
        const anchor = notes.canSelect && selection(body, selected);
        button.hidden = true;
        if (!anchor) return;
        const rect = selectedRange(body, selected).getBoundingClientRect();
        const box = root.getBoundingClientRect();
        if (rect.bottom < box.top || rect.top > box.bottom) return;
        button.disabled = anchor.quote.length > Number(button.dataset.max);
        button.textContent = button.disabled ? button.dataset.long : label;
        button.hidden = false;
        const top = rect.top - box.top - button.offsetHeight - 5;
        button.style.top = (top > 0 ? top : Math.min(rect.bottom - box.top + 5, box.height - button.offsetHeight)) + 'px';
        button.style.left = Math.max(0, Math.min(rect.left - box.left, box.width - button.offsetWidth)) + 'px';
        button.onclick = () => {
            button.hidden = true;
            selected.removeAllRanges();
            notes.annotate(anchor);
        };
    }
    button.addEventListener('mousedown', event => event.preventDefault());
    document.addEventListener('selectionchange', update);
    pane.addEventListener('scroll', update);
    window.addEventListener('resize', update);
    // When the user started in the review panel, finish the selection directly on mouse release.
    body.addEventListener('pointerup', event => {
        if (event.pointerType !== 'mouse' || !notes.placing) return;
        update();
        if (!button.hidden && !button.disabled) button.click();
    });
}

async function load() {
    const response = await fetch(root.dataset.markdown, {
        mode: 'same-origin', redirect: 'error', cache: 'no-store', headers: {'X-CDE-Preview': 'markdown'},
    });
    if (!response.ok || !/^application\/octet-stream\b/i.test(response.headers.get('Content-Type'))) {
        throw Error('Preview unavailable');
    }
    const limit = Number(root.dataset.limit);
    if (Number(response.headers.get('Content-Length')) > limit) {
        await response.body.cancel();
        notice.textContent = root.dataset.large;
        return;
    }
    const bytes = await response.arrayBuffer();
    if (bytes.byteLength > limit) {
        notice.textContent = root.dataset.large;
        return;
    }
    const source = new TextDecoder('utf-8', {fatal: true}).decode(bytes);
    if (source.includes('\0')) throw Error('Binary input');
    body.innerHTML = render(source);
    if (!body.textContent.trim() && !body.querySelector('hr')) {
        notice.textContent = root.dataset.empty;
        return;
    }
    pane.hidden = false;
    notice.hidden = true;
    if (root.reviewNotes) connect(root.reviewNotes);
}

load().catch(() => {
    notice.hidden = false;
    notice.textContent = root.dataset.error;
});
