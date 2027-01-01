function closeOtherMenus(event) {
    for (const menu of document.querySelectorAll('details.menu[open]')) {
        if (!menu.contains(event.target)) {
            menu.open = false;
        }
    }
}

document.addEventListener('click', closeOtherMenus);
document.addEventListener('focusin', closeOtherMenus);
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        const menu = document.querySelector('details.menu[open]');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    }
});

// Confirmations leave on their own unless someone is reading them. Errors stay until they are closed.
for (const flash of document.querySelectorAll('.flash')) {
    const close = flash.querySelector('button');
    close.hidden = false;
    close.addEventListener('click', () => flash.remove());
    if (flash.matches('.success')) {
        let timer;
        const wait = () => {
            clearTimeout(timer);
            timer = setTimeout(() => flash.remove(), 6000);
        };
        for (const type of ['pointerenter', 'focusin']) flash.addEventListener(type, () => clearTimeout(timer));
        for (const type of ['pointerleave', 'focusout']) flash.addEventListener(type, wait);
        wait();
    }
}

const memberForm = document.querySelector('.member-editor form');
if (memberForm) {
    const sources = memberForm.querySelector('.source-options');
    if (sources) {
        const chooseSource = id => {
            for (const button of sources.querySelectorAll('button')) {
                const panel = document.getElementById(button.getAttribute('aria-controls'));
                const field = panel.querySelector('select, input');
                panel.hidden = panel.id !== id;
                button.setAttribute('aria-pressed', String(!panel.hidden));
                field.required = !panel.hidden;
                // Submit both signed fields, but never let a hidden code override the visible selection.
                if (panel.hidden) field.value = '';
            }
        };
        for (const button of sources.querySelectorAll('button')) {
            button.addEventListener('click', () => chooseSource(button.getAttribute('aria-controls')));
        }
        chooseSource(memberForm.elements.external.value ? 'external-member' : 'internal-member');
        sources.hidden = false;
    }

    const discipline = memberForm.elements.cde_discipline;
    const stages = [...memberForm.querySelectorAll('.member-phases input[type="checkbox"]')];
    const warning = memberForm.querySelector('.member-phases [role="status"]');
    const updateRights = () => {
        const contributor = memberForm.elements.cde_role.value === 'contributor';
        discipline.closest('.member-discipline').hidden = !contributor;
        discipline.required = contributor;
        const selected = stages.filter(box => box.checked);
        stages[0]?.setCustomValidity(selected.length ? '' : 'Izberite vsaj eno fazo.');
        const missing = selected.filter(box => box.hasAttribute('data-disciplines') &&
            !box.dataset.disciplines.split(' ').includes(discipline.value));
        warning.hidden = !contributor || !discipline.value || !missing.length;
        warning.textContent = warning.hidden ? '' : 'Disciplina ' + discipline.value +
            ' ni vključena v ' + missing.map(box => box.value).join(', ') + '. Projektant tam ne bo imel dostopa.';
    };
    memberForm.addEventListener('change', updateRights);
    updateRights();
}

if (document.querySelector('.handovers, .permissions')) {
    const showRecord = () => {
        const record = document.querySelector('.handover-record:target, .permissions .participant:target');
        if (record) record.open = true;
    };
    showRecord();
    window.addEventListener('hashchange', showRecord);
}

const selection = document.querySelector('.handover-selection');
if (selection) {
    const revisions = [...selection.querySelectorAll('.revision-options input[type="checkbox"]')];
    const all = selection.querySelector('[data-all]');
    const updateSelection = () => {
        const count = revisions.filter(box => box.checked).length;
        if (all) {
            all.checked = count === revisions.length;
            all.indeterminate = count > 0 && !all.checked;
        }
        selection.querySelector('output').textContent = count + ' / ' + revisions.length;
        selection.form.querySelector('button[type="submit"]').disabled = !count;
    };
    selection.addEventListener('change', event => {
        if (event.target === all) {
            for (const box of revisions) box.checked = all.checked;
        }
        updateSelection();
    });
    updateSelection();
    selection.querySelector('.selection-tools').hidden = false;
}

const publicLink = document.querySelector('details#public-link');
if (publicLink && location.hash === '#public-link') {
    publicLink.open = true;
}

const copyLink = document.querySelector('[data-copy-link]');
if (copyLink) {
    const url = document.getElementById('public-url');
    const status = copyLink.nextElementSibling;
    copyLink.hidden = false;
    copyLink.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(url.value);
            status.textContent = copyLink.dataset.success;
        } catch {
            url.focus();
            url.select();
            status.textContent = copyLink.dataset.fallback;
        }
    });
}

const search = document.getElementById('file-search');
const lens = document.querySelector('[aria-controls="file-search"]');
function showSearch(open) {
    search.hidden = !open;
    lens.setAttribute('aria-expanded', String(open));
    if (open) search.querySelector('input[type="search"]').focus();
}
if (search) {
    lens.addEventListener('click', () => {
        if (upload && !upload.hidden) upload.querySelector('.close-upload').click();
        showSearch(search.hidden);
    });
    document.addEventListener('click', event => {
        if (!search.hidden && !search.contains(event.target) && !lens.contains(event.target)) showSearch(false);
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            showSearch(false);
            lens.focus();
        }
    });
}

// Replies expand in place. The rest of the row opens the exact comment on its revision.
document.querySelector('.discussions')?.addEventListener('click', event => {
    if (event.target.closest('a, details') || window.getSelection()?.toString()) return;
    event.target.closest('tbody tr')?.querySelector('a.file')?.click();
});

// The number opens the review. The two buttons show revision and handover details.
for (const icon of document.querySelectorAll('.revision-button button[popovertarget]')) {
    const detail = icon.popoverTargetElement;
    if (!detail) continue;
    let timer;
    function position() {
        const rect = icon.getBoundingClientRect();
        const height = detail.offsetHeight;
        const top = rect.bottom + height + 12 > innerHeight && rect.top > innerHeight - rect.bottom
            ? rect.top - height - 4 : rect.bottom + 4;
        detail.style.left = Math.max(8, Math.min(rect.left, innerWidth - detail.offsetWidth - 8)) + 'px';
        detail.style.top = Math.max(8, Math.min(top, innerHeight - height - 8)) + 'px';
    }
    function show() {
        clearTimeout(timer);
        if (!detail.matches(':popover-open')) detail.showPopover({source: icon});
        position();
    }
    function leave() {
        clearTimeout(timer);
        // Allow the pointer to cross the gap to the detail link.
        timer = setTimeout(() => {
            if (!icon.matches(':hover, :focus-visible') && !detail.matches(':hover, :focus-within')) {
                detail.hidePopover();
            }
        }, 180);
    }
    icon.addEventListener('pointerenter', event => {
        if (event.pointerType !== 'touch') show();
    });
    icon.addEventListener('focus', () => {
        if (icon.matches(':focus-visible')) show();
    });
    icon.addEventListener('click', show);
    for (const element of [icon, detail]) {
        element.addEventListener('pointerleave', leave);
        element.addEventListener('focusout', leave);
    }
    detail.addEventListener('toggle', event => {
        if (event.newState === 'open') {
            window.addEventListener('resize', position);
            window.addEventListener('scroll', position, true);
        } else {
            window.removeEventListener('resize', position);
            window.removeEventListener('scroll', position, true);
        }
    });
}

// Keep the signed CakePHP forms inert until a row's context menu is opened.
const actions = document.getElementById('file-actions');
if (actions) {
    const table = document.querySelector('table.working, table.document-register');
    let activeRow, trigger, hold, anchor;
    let x, y;
    function reposition() {
        if (!actions.matches(':popover-open')) return;
        if (anchor) {
            x = anchor.right - actions.offsetWidth;
            y = anchor.bottom + 4;
            if (y + actions.offsetHeight > innerHeight - 12 && anchor.top > actions.offsetHeight + 12) {
                y = anchor.top - actions.offsetHeight - 4;
            }
        }
        actions.style.left = Math.max(8, Math.min(x, innerWidth - actions.offsetWidth - 12)) + 'px';
        actions.style.top = Math.max(8, Math.min(y, innerHeight - actions.offsetHeight - 12)) + 'px';
    }
    function showActions(row, left, top, source) {
        if (!row?.querySelector('template')) return;
        if (actions.matches(':popover-open')) actions.hidePopover();
        activeRow = row;
        trigger = source || row.querySelector('a.file');
        anchor = source?.matches('[data-row-actions]') ? source.getBoundingClientRect() : null;
        row.classList.add('selected');
        row.querySelector('[data-row-actions]')?.setAttribute('aria-expanded', 'true');
        actions.replaceChildren(row.querySelector('template').content.cloneNode(true));
        x = left;
        y = top;
        actions.showPopover();
        reposition();
        actions.querySelector('a').focus({preventScroll: true});
    }
    actions.addEventListener('beforetoggle', event => {
        if (event.newState === 'closed') {
            activeRow?.classList.remove('selected');
            activeRow?.querySelector('[data-row-actions]')?.setAttribute('aria-expanded', 'false');
        }
    });
    actions.addEventListener('toggle', async event => {
        const panel = event.target;
        if (!panel.open || !panel.dataset.submission || panel.hasAttribute('aria-busy')) return;
        const status = panel.querySelector('[role="status"]');
        panel.setAttribute('aria-busy', 'true');
        status.textContent = '…';
        try {
            const response = await fetch(panel.dataset.submission, {mode: 'same-origin', redirect: 'error'});
            if (!response.ok) throw new Error();
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = fragment.querySelector('details > form');
            if (!form) throw new Error();
            status.replaceWith(form);
            delete panel.dataset.submission;
        } catch {
            status.textContent = status.dataset.error;
        } finally {
            panel.removeAttribute('aria-busy');
        }
    }, true);
    actions.addEventListener('submit', event => {
        const prompt = event.target.dataset.confirm;
        if (prompt && !window.confirm(prompt)) event.preventDefault();
    });
    actions.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            actions.hidePopover();
            trigger.focus({preventScroll: true});
            return;
        }
        if (event.target.matches('input, select, textarea')) return;
        if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        const items = [...actions.querySelectorAll('a, button, summary')].filter(el => el.offsetHeight);
        const step = event.key === 'ArrowDown' ? 1 : -1;
        items[(items.indexOf(event.target) + step + items.length) % items.length].focus();
    });
    new ResizeObserver(reposition).observe(actions);
    window.addEventListener('resize', reposition);
    table.addEventListener('contextmenu', event => {
        if (event.target.closest('[popover]')) return;
        const row = event.target.closest('tbody tr');
        if (!row?.querySelector('template')) return;
        event.preventDefault();
        clearTimeout(hold);
        showActions(row, event.clientX, event.clientY);
    });
    table.addEventListener('keydown', event => {
        if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
            event.preventDefault();
            const rect = event.target.getBoundingClientRect();
            showActions(event.target.closest('tr'), rect.left + 12, rect.bottom, event.target);
        }
    });
    table.addEventListener('pointerdown', event => {
        clearTimeout(hold);
        if (event.pointerType === 'touch' && !event.target.closest('button, [popover]')) {
            hold = setTimeout(() => showActions(event.target.closest('tr'), event.clientX, event.clientY), 550);
        }
    });
    for (const type of ['pointermove', 'pointercancel', 'pointerup']) {
        table.addEventListener(type, () => clearTimeout(hold));
    }
    table.addEventListener('click', event => {
        if (event.target.closest('[popover], .handover-empty')) return;
        const row = event.target.closest('tbody tr');
        const button = event.target.closest('[data-row-actions]');
        if (row === activeRow && actions.matches(':popover-open')) {
            event.preventDefault();
        } else if (button) {
            showActions(row, 0, 0, button);
        } else if (!event.target.closest('a, button, input, select, summary') && !window.getSelection()?.toString()) {
            row?.querySelector('a.file')?.click();
        }
    });
}

// A local register may not be reachable by the BIMcomposites webhook.
async function checkCompositeRevisions() {
    const forms = document.querySelectorAll('form[data-check-revision]');
    if (!forms.length) return;
    let edited = false;
    document.addEventListener('input', () => { edited = true; }, {once: true});
    for (const form of forms) {
        try {
            const response = await fetch(form.action, {
                method: 'POST', mode: 'same-origin', redirect: 'error', body: new FormData(form),
                headers: {'X-Requested-With': 'XMLHttpRequest'},
            });
            if (!response.ok) throw new Error();
            const {latest} = await response.json();
            if (latest > Number(form.dataset.checkRevision)) {
                if (!edited && !actions?.matches(':popover-open')) {
                    location.reload();
                    return;
                }
                const link = document.createElement('a');
                link.href = location.href;
                link.textContent = 'Prikaži novo izdajo';
                form.replaceWith(link);
            }
        } catch {
            const notice = document.createElement('small');
            notice.textContent = 'Osvežitev izdaj ni uspela.';
            form.replaceWith(notice);
        }
    }
}
checkCompositeRevisions();

function bindDropzone(upload) {
    const zone = upload.querySelector('.dropzone');
    const status = upload.querySelector('output');
    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = zone.dataset.accept;
    let pending = null;

    function selectFile(files) {
        if (zone.disabled) return;
        pending = null;
        if (files.length !== 1) {
            status.textContent = zone.dataset.single;
            return;
        }
        const file = files[0];
        const extension = file.name.slice(file.name.lastIndexOf('.')).toLowerCase();
        if (!file.size || file.size > Number(zone.dataset.limit) || !picker.accept.split(',').includes(extension)) {
            status.textContent = zone.dataset.invalid;
            return;
        }
        pending = file;
        upload.requestSubmit();
    }

    zone.addEventListener('click', () => {
        picker.value = '';
        picker.click();
    });
    picker.addEventListener('change', () => selectFile(picker.files));
    zone.addEventListener('dragover', event => {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        zone.classList.add('dragging');
    });
    zone.addEventListener('dragleave', () => zone.classList.remove('dragging'));
    zone.addEventListener('drop', event => {
        event.preventDefault();
        zone.classList.remove('dragging');
        selectFile(event.dataTransfer.files);
    });
    upload.addEventListener('submit', event => {
        if (!pending || zone.disabled) {
            event.preventDefault();
            return;
        }
        zone.disabled = true;
        status.textContent = zone.dataset.busy + ' ' + pending.name;
    });
    upload.addEventListener('formdata', event => {
        if (pending) event.formData.set('file', pending);
    });
    return () => {
        zone.disabled = false;
        pending = null;
        status.textContent = '';
        picker.value = '';
        zone.classList.remove('dragging');
    };
}

const upload = document.getElementById('upload');
if (upload) {
    const toggle = document.querySelector('[aria-controls="upload"]');
    const close = upload.querySelector('.close-upload');
    const zone = upload.querySelector('.dropzone');
    const reset = zone ? bindDropzone(upload) : null;
    function showUpload(open) {
        upload.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        reset?.();
        if (open) {
            showSearch(false);
            (zone ?? upload).focus();
        }
    }
    toggle.addEventListener('click', () => showUpload(upload.hidden));
    close.addEventListener('click', () => {
        showUpload(false);
        toggle.focus();
    });
    upload.addEventListener('keydown', event => {
        if (event.key === 'Escape') close.click();
    });
    window.addEventListener('pageshow', () => showUpload(false));
}

// Read the first field only. Keep the DSM export (including other account details) local.
function dsmUsernames(csv) {
    const text = csv.replace(/^\uFEFF/, '');
    const separator = /^"?(?:[^",;\t\r\n]|"")*"?([,;\t])/.exec(text)?.[1];
    if (!separator || text.includes('\uFFFD')) return [];
    const names = new Set();
    let field = '', first = true, quoted = false, header = true;
    for (let i = 0; i <= text.length; i++) {
        const char = text[i] ?? '\n';
        if (char === '"') {
            if (quoted && text[i + 1] === '"') {
                if (first) field += '"';
                i++;
            } else {
                quoted = !quoted;
            }
        } else if (!quoted && (char === separator || char === '\n')) {
            if (first && !header && field.trim()) names.add(field.trim());
            if (char === '\n') header = false;
            first = char === '\n';
            field = '';
        } else if (first) {
            field += char;
        }
    }
    return quoted ? [] : [...names];
}

const accountSearch = document.querySelector('.permissions .account-search');
if (accountSearch) {
    const input = accountSearch.querySelector('input');
    const accounts = [...document.querySelectorAll('.permissions .participant')];
    const filterAccounts = () => {
        const term = input.value.trim().toLowerCase();
        for (const account of accounts) {
            account.hidden = !account.querySelector('summary').textContent.toLowerCase().includes(term);
        }
        accountSearch.querySelector('[role="status"]').hidden = accounts.some(account => !account.hidden);
    };
    input.addEventListener('input', filterAccounts);
    accountSearch.hidden = false;
    filterAccounts();
}

const directory = document.getElementById('dsm-export');
if (directory) {
    directory.addEventListener('change', async function () {
        const file = directory.files[0];
        const status = directory.nextElementSibling;
        const list = document.getElementById('dsm-users');
        list.replaceChildren();
        status.textContent = '';
        if (!file) return;
        try {
            const names = file.size <= 5 * 1024 * 1024 ? dsmUsernames(await file.text()) : [];
            if (file !== directory.files[0]) return;
            for (const name of names) list.append(new Option(name, name));
            status.textContent = names.length ? status.dataset.loaded + ' · ' + names.length : status.dataset.invalid;
        } catch {
            status.textContent = status.dataset.invalid;
        }
    });
}

// Keep all signed inputs in the form, including settings for temporarily hidden stages.
const setup = document.querySelector('form.setup');
if (setup) {
    const toggles = [...setup.querySelectorAll('.stage-picker input[type="checkbox"]')];
    const count = setup.querySelector('.setup-actions output');
    const updateStages = () => {
        for (const toggle of toggles) {
            const card = document.getElementById(toggle.getAttribute('aria-controls'));
            card.hidden = !toggle.checked;
            if (card.hidden) card.querySelector('.add-discipline input').setCustomValidity('');
        }
        const enabled = toggles.filter(toggle => toggle.checked).length;
        count.textContent = enabled + ' / ' + toggles.length;
        setup.querySelector('.no-stages').hidden = enabled > 0;
    };
    setup.querySelector('.stage-picker').addEventListener('change', updateStages);
    updateStages();
    count.parentElement.hidden = false;
}

// Native disclosure and server-side handling also work when portal.js is unavailable.
for (const editor of document.querySelectorAll('details.add-discipline')) {
    const input = editor.querySelector('input');
    const button = editor.querySelector('button');
    const activeList = editor.closest('.discipline-list');
    const updateCount = () => {
        activeList.querySelector('output').textContent = activeList.querySelectorAll('input:checked').length;
    };
    activeList.addEventListener('change', updateCount);
    updateCount();
    const addDiscipline = () => {
        const code = input.value.trim().toUpperCase();
        if (!/^[A-Z][A-Z0-9_-]{0,23}$/.test(code) || /^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/.test(code)) {
            input.setCustomValidity(input.dataset.invalid);
            input.reportValidity();
            return;
        }

        for (const list of document.querySelectorAll('.discipline-list')) {
            let checkbox = Array.from(list.querySelectorAll('input[type="checkbox"]')).find(el => el.value === code);
            if (!checkbox) {
                checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.name = 'disciplines[' + list.dataset.stage + '][]';
                checkbox.value = code;
                const label = document.createElement('label');
                label.append(checkbox, code);
                list.querySelector('.discipline-options').append(label);
            }
            if (list === activeList) checkbox.checked = true;
        }
        updateCount();
        input.value = '';
        editor.open = false;
        editor.querySelector('summary').focus();
    };

    editor.addEventListener('toggle', () => {
        if (editor.open) input.focus();
        else {
            input.value = '';
            input.setCustomValidity('');
        }
    });
    input.addEventListener('input', () => input.setCustomValidity(''));
    input.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            addDiscipline();
        }
    });
    button.addEventListener('click', addDiscipline);
    button.hidden = false;
}

// Keep all review forms mounted so switching tabs preserves unfinished comments and decisions.
const reviewTabs = document.querySelector('.review-tabs');
if (reviewTabs) {
    const tabs = [...reviewTabs.querySelectorAll('[role=tab]')];
    function activate(tab) {
        for (const item of tabs) {
            const active = item === tab;
            item.setAttribute('aria-selected', String(active));
            item.tabIndex = active ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !active;
        }
    }
    tabs.forEach((tab, index) => {
        const panel = document.getElementById(tab.getAttribute('aria-controls'));
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tab.id);
        panel.tabIndex = 0;
        tab.onclick = () => activate(tab);
        tab.onkeydown = event => {
            const next = {ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: tabs.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            const target = tabs[(next + tabs.length) % tabs.length];
            target.focus();
            target.click();
        };
    });
    activate(tabs[0]);
    reviewTabs.hidden = false;
    const warning = document.querySelector('[data-review-warning]');
    if (warning) {
        const approval = warning.querySelector('[data-approve-anyway]');
        const form = document.querySelector('[data-review-form=decide]');
        const previous = document.querySelector('.previous-notes');
        warning.querySelector('[data-check-previous]').onclick = () => {
            document.getElementById('tab-notes').click();
            previous.open = true;
            previous.querySelector('summary').focus();
        };
        form.addEventListener('submit', event => {
            if (['shared', 'published'].includes(form.elements.decision.value) && !approval.checked) {
                event.preventDefault();
                warning.classList.add('error');
                approval.focus();
            }
        });
    }
}

// Search all readable revisions. The list holds only the first matches.
const referenceSearch = document.querySelector('[data-reference-search]');
if (referenceSearch) {
    const select = document.getElementById(referenceSearch.dataset.target);
    let timer;
    let request;
    referenceSearch.hidden = false;
    referenceSearch.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    referenceSearch.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            request?.abort();
            request = new AbortController();
            const url = new URL(referenceSearch.dataset.referenceSearch, location.href);
            url.searchParams.set('q', referenceSearch.value);
            try {
                const response = await fetch(url, {signal: request.signal, redirect: 'error'});
                if (!response.ok) return;
                const found = await response.json();
                const selected = select.selectedOptions[0];
                const options = found.filter(item => item.value !== selected?.value)
                    .map(item => new Option(item.text, item.value));
                const empty = selected?.value ? [new Option('—', '')] : [];
                select.replaceChildren(...empty, ...(selected ? [selected] : []), ...options);
            } catch { /* Keep the current list. */ }
        }, 250);
    });
}

// Only acknowledge the signed list of notifications actually shown on this page.
const noticeForm = document.querySelector('form[data-notices]');
if (noticeForm) {
    const bell = document.querySelector('.notices');
    const count = bell.querySelector('.notice-count');
    fetch(noticeForm.action, {
        method: 'POST', mode: 'same-origin', redirect: 'error', body: new FormData(noticeForm),
        headers: {'X-Requested-With': 'XMLHttpRequest'},
    }).then(response => {
        if (response.status !== 204) return;
        noticeForm.hidden = true;
        // The exact number behind 99+ is unknown until the next page load.
        if (!/^\d+$/.test(count.textContent)) return;
        const remaining = Number(count.textContent) - Number(noticeForm.dataset.notices);
        count.hidden = !remaining;
        count.textContent = remaining;
        bell.title = bell.dataset.label + (remaining ? ' · ' + remaining : '');
        bell.setAttribute('aria-label', bell.title);
    }).catch(() => { /* Keep the manual action available. */ });
}

const directPublish = document.querySelector('[data-direct-publish]');
if (directPublish) {
    const decision = directPublish.closest('form').querySelector('select[name="decision"]');
    const confirmation = directPublish.querySelector('input[type="checkbox"][name="construction"]');
    const updatePublication = () => {
        const publishing = decision.value === 'published';
        directPublish.hidden = !publishing;
        if (confirmation) {
            confirmation.required = publishing;
            if (!publishing) confirmation.checked = false;
        }
    };
    decision.addEventListener('change', updatePublication);
    updatePublication();
}

// Each construction can also be opened individually without JavaScript.
for (const view of document.querySelectorAll('.composites-view')) {
    const toggle = view.querySelector('[data-toggle-composites]');
    if (!toggle) continue;
    const cards = [...view.querySelectorAll('.composite-card')];
    const expanded = () => cards.every(card => card.open);
    const update = () => {
        toggle.textContent = expanded() ? 'Strni vse' : 'Razpri vse';
    };
    toggle.addEventListener('click', () => {
        const open = !expanded();
        for (const card of cards) card.open = open;
        update();
    });
    for (const card of cards) card.addEventListener('toggle', update);
    update();
    toggle.hidden = false;
}

// Never present a cached drawing status as a live check after losing connectivity.
const onlinePanel = document.querySelector('[data-online]');
if (onlinePanel) {
    const offline = () => {
        onlinePanel.querySelector('[data-offline]').hidden = false;
        for (const result of onlinePanel.querySelectorAll('[data-result]')) result.hidden = true;
    };
    if (!navigator.onLine) offline();
    window.addEventListener('offline', offline);
    window.addEventListener('online', () => location.reload());
    window.addEventListener('pageshow', event => {
        if (event.persisted && navigator.onLine) location.reload();
    });
}
