export function discussion(tools, tab, highlight, redraw) {
    const linked = tools.querySelector('.note-card[data-focus]');
    const list = tools.querySelector('.note-list');
    const filter = tools.querySelector('.note-filter');
    const options = tools.querySelector('#note-filter');
    const noMatches = tools.querySelector('.note-filter-empty');
    const status = card => card.classList.contains('resolved') ? 'resolved' : 'open';
    function anchorMenu(menu, getTrigger) {
        function positionMenu() {
            if (!menu.matches(':popover-open')) return;
            const rect = getTrigger().getBoundingClientRect();
            const below = rect.bottom + 5;
            const top = below + menu.offsetHeight <= innerHeight - 8 ? below : rect.top - menu.offsetHeight - 5;
            menu.style.left = Math.max(8, Math.min(rect.right - menu.offsetWidth, innerWidth - menu.offsetWidth - 8)) + 'px';
            menu.style.top = Math.max(8, top) + 'px';
        }
        menu.addEventListener('toggle', positionMenu);
        window.addEventListener('resize', positionMenu);
        window.addEventListener('scroll', positionMenu);
        tools.addEventListener('scroll', () => menu.hidePopover());
    }
    anchorMenu(options, () => filter);
    function filterNotes(value) {
        filter.value = value;
        const counts = {open: 0, resolved: 0, all: list.children.length};
        for (const card of list.children) {
            const state = status(card);
            counts[state]++;
            card.hidden = value !== 'all' && state !== value;
            if (card.hidden && card.matches('[data-focus], :has([aria-pressed=true])')) highlight(null);
        }
        for (const option of options.querySelectorAll('[data-status]')) {
            const key = option.dataset.status;
            option.setAttribute('aria-pressed', String(key === value));
            option.querySelector('small').textContent = counts[key];
            if (key === value) filter.title = option.querySelector('span').textContent + ' (' + counts[key] + ')';
        }
        filter.hidden = !counts.all;
        noMatches.hidden = !counts.all || counts[value] > 0;
        tab.querySelector('[data-count]').textContent = counts[value];
        redraw();
    }
    options.onclick = event => {
        const choice = event.target.closest('[data-status]');
        if (!choice) return;
        options.hidePopover();
        filterNotes(choice.dataset.status);
        filter.focus({preventScroll: true});
    };
    list.addEventListener('click', event => {
        const cancel = event.target.closest('[data-cancel-reply]');
        if (!cancel) return;
        const reply = cancel.closest('.reply');
        cancel.form.reset();
        reply.open = false;
        reply.querySelector('summary').focus({preventScroll: true});
    });
    filterNotes(linked ? status(linked) : 'open');
    if (linked) linked.scrollIntoView({block: 'nearest'});

    return {linked, list, filter, noMatches, status, anchorMenu, filterNotes};
}
