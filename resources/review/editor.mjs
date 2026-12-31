import {refresh} from './api.mjs';

export function createEditor(state, panel, controls) {
    const {list, filter, noMatches, anchorMenu, filterNotes} = panel;
    const {tools, surface, notes, tab, mark, editor, saved, history, highlight, redraw, readNotes} = controls;
    const menu = tools.querySelector('#note-menu');
    let placing = false, draft = null, target = null;
    const form = editor.querySelector('form');
    const text = form.elements.comment;
    const submit = form.querySelector('[type=submit]');
    const cancel = form.querySelector('[data-cancel]');
    const move = form.querySelector('[data-move-pin]');
    const hint = editor.querySelector('[data-hint]');
    const error = editor.querySelector('[role=alert]');
    const empty = tools.querySelector('.note-empty');
    const quote = editor.querySelector('[data-quote]');
    const placement = editor.querySelector('[data-placement-status]');
    const previous = tools.querySelector('.previous-notes');
    let carryButton;
    const workspace = surface.closest('[data-review-workspace]');
    const prompt = document.createElement('div');
    prompt.className = 'pin-prompt';
    prompt.textContent = hint.textContent;
    prompt.hidden = true;
    workspace.append(prompt);

    menu.querySelector('[data-operation=move]').disabled = move.disabled = !state.viewer;
    const operation = form.elements.annotation_action;
    const label = editor.querySelector('label');
    const newLabel = label.textContent;
    const saveLabel = submit.textContent;
    const number = editor.querySelector('[data-next-pin]');
    const warning = editor.querySelector('.note-warning');
    let trigger;
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-note-actions]');
        if (button) trigger = button;
    });
    anchorMenu(menu, () => trigger);
    menu.addEventListener('click', event => {
        const button = event.target.closest('[data-operation]');
        if (!button) return;
        menu.hidePopover();
        const item = trigger.closest('.note-card').querySelector('[data-number]');
        start(notes.get(item.dataset.number), button);
    });

    function place(on) {
        placing = on;
        hint.hidden = prompt.hidden = !on;
        move.hidden = on || operation.value === 'remove';
        if (target && operation.value !== 'remove') {
            const action = on ? 'move' : 'edit';
            label.textContent = menu.querySelector('[data-operation=' + action + ']').textContent.trim();
        }
        surface.classList.toggle('placing', on);
        state.viewer?.place?.(on);
        if (on) {
            workspace.scrollIntoView({block: 'nearest'});
        }
    }
    function start(note, button) {
        target = note;
        const action = button?.dataset.operation || '';
        const removing = action === 'remove';
        form.elements.annotation_id.value = note?.item.dataset.id || '';
        operation.value = action;
        label.textContent = button ? button.textContent.trim() : newLabel;
        number.textContent = note?.item.dataset.number || list.dataset.nextNumber;
        highlight(number.textContent);
        noMatches.hidden = saved.hidden = empty.hidden = true;
        tools.querySelector('.note-tools').hidden = true;
        editor.hidden = false;
        text.value = note ? note.item.querySelector('.note-body').textContent : '';
        if (quote) {
            quote.textContent = note?.anchor.quote || '';
            quote.hidden = !note;
        }
        text.readOnly = removing;
        warning.hidden = !removing;
        submit.textContent = removing ? label.textContent : saveLabel;
        submit.disabled = !note || action === 'move';
        place(submit.disabled);
        tools.scrollTop = 0;
        if (removing) cancel.focus();
        else if (action === 'edit') text.focus();
    }
    function close() {
        place(false);
        carryButton = null;
        if (placement) placement.hidden = true;
        draft = target = null;
        form.reset();
        editor.hidden = error.hidden = true;
        tools.querySelector('.note-tools').hidden = false;
        empty.hidden = !!list.children.length || !!previous;
        submit.disabled = true;
        filterNotes(filter.value);
    }
    // Other model tools can interrupt picking without discarding a draft.
    function interruptPlacement() {
        if (draft) place(false);
        else if (!target && !text.value) close();
        else {
            place(false);
            if (target) {
                operation.value = 'edit';
                submit.disabled = false;
            }
        }
    }
    // Keep a passage selected when using the button in the side panel.
    mark.addEventListener('mousedown', event => { if (state.viewer?.selection) event.preventDefault(); });
    mark.onclick = () => {
        const anchor = state.viewer.selection?.();
        start(null);
        if (anchor) edit(anchor);
    };
    // Reuse the normal draft and capture a fresh snapshot only on the current revision.
    tools.addEventListener('click', async event => {
        const button = event.target.closest('[data-place-note]');
        if (!button || !editor.hidden || !state.viewer) return;
        carryButton = button;
        start(null, button);
        text.value = button.dataset.text;
        text.readOnly = true;
        const old = JSON.parse(button.dataset.placeNote);
        let proposal;
        try {
            if (old) proposal = await state.viewer.suggest?.(old);
        } catch { /* Missing geometry or a failed page render requires manual placement. */ }
        if (carryButton !== button || draft || !placing) return;
        if (proposal) {
            edit(proposal.anchor, proposal.x, proposal.y);
            state.viewer.revealDraft?.(proposal.anchor);
        }
        placement.hidden = false;
        placement.textContent = proposal ? placement.dataset.found : placement.dataset.missing;
    });
    cancel.onclick = () => {
        const focus = carryButton || (target ? trigger : mark);
        close();
        focus.focus();
    };
    move.onclick = () => place(true);
    document.addEventListener('keydown', event => {
        // Selecting text ends placement, but the draft can still be cancelled.
        if (event.key === 'Escape' && (placing || (state.viewer?.finishOnPick && draft && !tools.hidden))) {
            event.preventDefault();
            cancel.click();
        }
    });
    let resumePlacement = false;
    document.querySelector('.review-tabs').addEventListener('click', () => {
        if (tools.hidden && placing) {
            resumePlacement = true;
            place(false);
        } else if (!tools.hidden && resumePlacement) {
            resumePlacement = false;
            place(true);
        }
    });

    function edit(anchor, x, y) {
        if (!placing) return;
        const first = !draft;
        if (target) operation.value = 'move';
        prompt.hidden = true;
        draft = {number: number.textContent, anchor};
        if (placement) placement.hidden = true;
        if (quote) {
            quote.textContent = anchor.quote;
            quote.hidden = false;
        }
        if (state.viewer.finishOnPick) place(false);
        if (editor.dataset.snapshot === '1' && state.viewer.snapshot) {
            anchor.snapshot = state.viewer.snapshot(x, y);
        }
        redraw();
        form.elements.annotation.value = JSON.stringify(anchor);
        error.hidden = true;
        submit.disabled = false;
        if (state.viewer.finishOnPick || (first && !target)) {
            text.focus({preventScroll: true});
            editor.scrollIntoView({block: 'nearest'});
        }
    }

    form.onsubmit = async event => {
        event.preventDefault();
        if (submit.disabled) return;
        if (carryButton) {
            const destination = carryButton.form;
            destination.elements.annotation.value = form.elements.annotation.value;
            destination.requestSubmit(destination.querySelector('button[hidden][name=operation]'));
            return;
        }
        const removing = operation.value === 'remove';
        const delta = removing ? -1 : target ? 0 : 1;
        place(false);
        error.hidden = true;
        submit.disabled = cancel.disabled = move.disabled = text.readOnly = true;
        form.setAttribute('aria-busy', 'true');
        let committed = false;
        try {
            const result = await fetch(form.action, {
                mode: 'same-origin', method: 'POST', body: new FormData(form), cache: 'no-store',
                headers: {'X-Requested-With': 'XMLHttpRequest'}, redirect: 'error',
            });
            if (result.status !== 204) {
                const messages = {400: editor.dataset.invalid, 403: editor.dataset.denied};
                error.textContent = result.status === 422 ? await result.text() :
                    messages[result.status] || editor.dataset.error;
                error.hidden = false;
                return;
            }
            committed = true;
            if (!target && filter.value === 'resolved') filter.value = 'open';
            await refresh(form, list, history, notes.size + delta);
            readNotes();
            close();
            highlight(number.textContent);
            saved.querySelector('[data-saved]').hidden = removing;
            saved.querySelector('[data-removed]').hidden = !removing;
            tools.scrollTop = 0;
            saved.hidden = false;
            if (!tools.hidden) mark.focus({preventScroll: true});
        } catch {
            error.textContent = committed ? editor.dataset.refresh : editor.dataset.error;
            error.hidden = false;
            if (committed) mark.disabled = true;
        } finally {
            form.removeAttribute('aria-busy');
            cancel.disabled = false;
            move.disabled = !state.viewer || (committed && !editor.hidden);
            text.readOnly = removing || (committed && !editor.hidden);
            submit.disabled = committed;
        }
    };

    return {
        enable() {
            mark.disabled = menu.querySelector('[data-operation=move]').disabled = move.disabled = false;
            for (const button of tools.querySelectorAll('[data-place-note]')) button.disabled = false;
        },
        edit,
        annotate(anchor) {
            if (mark.disabled) return;
            if (editor.hidden) {
                tab.click();
                start(null);
            }
            edit(anchor);
        },
        get canSelect() { return !mark.disabled && (editor.hidden || placing); },
        get placing() { return placing; },
        get draft() { return draft; },
        get target() { return target; },
        cancel() { if (placing) interruptPlacement(); },
    };
}
