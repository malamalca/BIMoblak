import {alignment} from './difference.mjs';
import {renderPair} from './render.mjs';
import {viewport} from './viewport.mjs';

export function compare(dialog, current, page, open) {
    const session = new AbortController();
    const {signal} = session;
    const find = name => dialog.querySelector('[data-' + name + ']');
    const on = (el, type, fn) => el.addEventListener(type, fn, {signal});
    const click = (name, fn) => on(find(name), 'click', fn);
    const base = find('base'), before = find('before'), after = find('after');
    const screen = find('screen'), message = find('message'), list = find('list');
    const modes = [...dialog.querySelectorAll('[data-mode]')];
    const compact = matchMedia('(max-width: 980px)');
    const view = viewport(screen, signal, refresh, picked);
    let load, task, earlier, pages, frame, detail, render, crop, timer, bounds;
    let mode = 'diff', tool = '', points = [], matrix = null, area = null, selected = -1;
    const labels = () => [base.selectedOptions[0].text, find('current').textContent];
    const showPanel = show => {
        dialog.querySelector('#compare-panel').hidden = !show;
        find('panel').setAttribute('aria-expanded', String(show));
    };
    const collapse = () => { if (compact.matches) showPanel(false); };

    function displayMode() {
        if (tool === 'align') return points.length < 2 ? 'old' : 'new';
        return tool === 'area' ? 'new' : mode;
    }

    function sync() {
        const ready = !!frame;
        const active = displayMode();
        for (const button of modes) {
            button.disabled = !ready || !!tool;
            button.setAttribute('aria-pressed', String(button.dataset.mode === active));
            if (button.dataset.mode === 'old') button.textContent = labels()[0];
        }
        find('left').textContent = labels()[0];
        find('diff').hidden = active !== 'diff' || !!tool;
        find('opacity').hidden = active !== 'overlay';
        find('reset').hidden = !matrix || !!tool;
        find('clear').hidden = !area || !!tool;
        find('cancel').hidden = !tool;
        for (const name of ['align', 'select', 'clear', 'reset']) find(name).disabled = !ready || !!tool;
        for (const name of ['fit', 'minus', 'plus']) find(name).disabled = !ready;
        before.disabled = after.disabled = !earlier;
        const count = frame?.boxes.length || 0;
        find('prev').disabled = find('next').disabled = !count || !!tool;
        find('index').textContent = selected < 0 ? String(count) : (selected + 1) + ' / ' + count;
        find('empty').hidden = !ready || !!count || !!tool;
        list.hidden = !!tool;
        screen.dataset.tool = tool;
        screen.classList.toggle('picking', !!tool);
        const prompt = points.length < 2 ? 'first' : 'second';
        message.textContent = !ready ? dialog.dataset.loading : tool === 'align' ?
            labels()[Number(points.length >= 2)] + ' · ' + dialog.dataset[prompt] + ' (' + (points.length % 2 + 1) + '/2)' :
            dialog.dataset[tool || 'help'];
    }

    function paint() {
        const aligning = tool === 'align';
        const second = points.length >= 2;
        return view.draw(frame, detail, {
            mode: displayMode(),
            alpha: find('alpha').value / 100, labels: labels(), selected,
            points: second ? points.slice(2) : points, area: aligning ? null : area,
            mark: !tool && find('boxes').checked,
        });
    }

    function stopCrop() {
        clearTimeout(timer);
        crop?.abort();
        detail = null;
    }

    function refresh() {
        if (!frame) return;
        stopCrop();
        const {rect, target, zoom} = paint();
        find('zoom').textContent = Math.round(100 * zoom) + '%';
        if (target <= frame.scale * 1.05 || rect.w <= 0 || rect.h <= 0) return;
        timer = setTimeout(async () => {
            crop = new AbortController();
            const job = crop.signal;
            try {
                const result = await renderPair(pages, rect, target, tool === 'align' ? null : matrix, area, job);
                if (job.aborted) return;
                detail = result;
                paint();
            } catch {
                if (!job.aborted) message.textContent = dialog.dataset.error;
            }
        }, 180);
    }

    function jump(index) {
        if (tool || !frame?.boxes.length) return;
        const count = frame.boxes.length;
        selected = (index + count) % count;
        list.querySelector('[aria-current]')?.removeAttribute('aria-current');
        // Large scans can yield thousands of regions. Populate a small moving window.
        if (!list.querySelector('[data-item="' + selected + '"]')) thumbnails();
        const item = list.querySelector('[data-item="' + selected + '"]');
        item.setAttribute('aria-current', 'true');
        item.scrollIntoView({block: 'nearest'});
        collapse();
        sync();
        view.focus(frame.boxes[selected]);
        screen.focus({preventScroll: true});
    }

    function thumbnails() {
        list.replaceChildren();
        const first = Math.max(0, Math.min(selected - 30, frame.boxes.length - 80));
        for (let i = first; i < Math.min(first + 80, frame.boxes.length); i++) {
            const box = frame.boxes[i], button = document.createElement('button');
            button.type = 'button';
            button.dataset.item = i;
            const preview = document.createElement('canvas');
            preview.width = 184;
            preview.height = 96;
            const ctx = preview.getContext('2d');
            ctx.fillStyle = 'white';
            ctx.fillRect(0, 0, 184, 96);
            const factor = Math.min(164 / box.w, 76 / box.h, frame.scale);
            ctx.translate(92, Math.max(48, 80 - box.h * factor / 2));
            ctx.scale(factor, factor);
            ctx.drawImage(frame.diff, -box.x - box.w / 2, -box.y - box.h / 2,
                frame.width / frame.scale, frame.height / frame.scale);
            const description = document.createElement('span');
            const status = document.createElement('small');
            status.className = box.kind;
            status.textContent = list.dataset[box.kind];
            description.append(list.dataset.label + ' ' + (i + 1), status);
            button.append(preview, description);
            list.append(button);
        }
    }

    function clear() {
        render?.abort();
        stopCrop();
        frame = null;
        selected = -1;
        list.replaceChildren();
        screen.width = 0;
        find('zoom').textContent = '';
        sync();
    }

    async function rebuild() {
        clear();
        render = new AbortController();
        const job = render.signal;
        try {
            const pairPages = await Promise.all([earlier.getPage(+before.value), current.getPage(+after.value)]);
            if (job.aborted) return;
            pages?.forEach(p => { if (!pairPages.includes(p)) p.cleanup(); });
            pages = pairPages;
            const views = pages.map(p => p.getViewport({scale: 1}));
            const extent = matrix && tool !== 'align' ? [views[1]] : views;
            bounds = {x: 0, y: 0, w: Math.max(...extent.map(v => v.width)), h: Math.max(...extent.map(v => v.height))};
            const pair = await renderPair(pages, bounds, null, tool === 'align' ? null : matrix, area, job);
            if (job.aborted) return;
            frame = pair;
            view.fit(bounds);
            thumbnails();
            sync();
            refresh();
        } catch {
            if (!job.aborted) message.textContent = dialog.dataset.error;
        }
    }

    function pageChanged() {
        for (const input of [before, after]) {
            input.value = Math.min(+input.max, Math.max(1, Math.trunc(input.valueAsNumber) || 1));
        }
        tool = '';
        points = [];
        matrix = area = null;
        rebuild();
    }

    function release() {
        load?.abort();
        clear();
        pages?.forEach(p => p.cleanup());
        earlier = null;
        pages = null;
        task?.destroy().catch(() => {});
        task = null;
    }

    async function changeFile() {
        tool = '';
        points = [];
        matrix = area = null;
        find('earlier').hidden = true;
        release();
        sync();
        load = new AbortController();
        const job = load.signal;
        try {
            const response = await fetch(base.value, {
                mode: 'same-origin', redirect: 'error', cache: 'no-store', signal: job,
                headers: {'X-CDE-Preview': 'pdf'},
            });
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/octet-stream')) {
                throw new Error('Download unavailable');
            }
            const data = await response.arrayBuffer();
            if (job.aborted) return;
            task = open(data);
            const file = await task.promise;
            if (job.aborted) return;
            earlier = file;
            find('earlier').hidden = file.numPages === 1;
            before.max = find('count').textContent = file.numPages;
            before.value = Math.min(+after.value, file.numPages);
            pageChanged();
        } catch {
            if (!job.aborted) message.textContent = dialog.dataset.error;
        }
    }

    function picked(p) {
        if (!frame) return;
        if (tool === 'area') {
            area = p;
        } else if (tool === 'align') {
            const prev = points.at(-1);
            if (points.length % 2 && Math.hypot(p.x - prev.x, p.y - prev.y) < Math.max(bounds.w, bounds.h) / 100) {
                message.textContent = dialog.dataset.distance;
                return;
            }
            points.push(p);
            if (points.length < 4) {
                if (points.length === 2) view.fit(bounds);
                sync();
                refresh();
                return;
            }
            matrix = alignment(points, points.slice(2));
            area = null;
        } else {
            if (mode === 'diff') {
                const index = frame.boxes.findIndex(b => p.x >= b.x && p.x <= b.x + b.w && p.y >= b.y && p.y <= b.y + b.h);
                if (index >= 0) jump(index);
            }
            return;
        }
        points = [];
        tool = '';
        mode = 'diff';
        rebuild();
    }

    function cancel() {
        const restore = tool === 'align' && matrix;
        tool = '';
        points = [];
        if (!frame) {
            if (earlier) rebuild();
            return;
        }
        if (restore) rebuild();
        else { sync(); refresh(); }
    }

    click('align', () => {
        tool = 'align';
        collapse();
        if (matrix) rebuild();
        else { view.fit(bounds); sync(); refresh(); }
    });
    click('select', () => {
        tool = 'area';
        collapse();
        sync();
        refresh();
    });
    click('cancel', cancel);
    click('reset', () => { collapse(); matrix = null; rebuild(); });
    click('clear', () => { collapse(); area = null; rebuild(); });
    click('fit', () => { view.fit(bounds); refresh(); });
    click('plus', () => view.changeZoom(1.4));
    click('minus', () => view.changeZoom(1 / 1.4));
    click('prev', () => jump(selected < 0 ? -1 : selected - 1));
    click('next', () => jump(selected + 1));
    click('panel', () => showPanel(find('panel').getAttribute('aria-expanded') !== 'true'));
    click('close', () => dialog.close());
    on(list, 'click', event => {
        const button = event.target.closest('button');
        if (button) jump(+button.dataset.item);
    });
    on(find('alpha'), 'input', event => {
        find('value').textContent = event.target.value + '%';
        if (frame) paint();
    });
    on(find('boxes'), 'change', () => { if (frame) paint(); });
    on(base, 'change', changeFile);
    on(before, 'change', pageChanged);
    on(after, 'change', pageChanged);
    for (const button of modes) {
        on(button, 'click', () => {
            mode = button.dataset.mode;
            sync();
            refresh();
            screen.focus();
        });
    }
    on(dialog, 'keydown', event => {
        if (!frame || event.target.matches('input,select')) return;
        if (event.key === 'Escape' && tool) {
            event.preventDefault();
            cancel();
        } else if (!tool && ['ArrowLeft', 'ArrowRight'].includes(event.key)) {
            event.preventDefault();
            if (event.key === 'ArrowLeft') jump(selected < 0 ? -1 : selected - 1);
            else jump(selected + 1);
        } else if (event.code === 'Space' && !tool && !event.target.matches('button')) {
            event.preventDefault();
            if (event.repeat) return;
            mode = mode === 'old' ? 'new' : 'old';
            sync();
            refresh();
        } else if (event.key === '+' || event.key === '-') {
            event.preventDefault();
            event.stopPropagation();
            view.changeZoom(event.key === '+' ? 1.4 : 1 / 1.4);
        }
    });
    const observer = new ResizeObserver(refresh);
    on(compact, 'change', () => showPanel(!compact.matches));
    on(dialog, 'close', () => {
        observer.disconnect();
        session.abort();
        release();
    });
    after.max = find('total').textContent = current.numPages;
    base.selectedIndex = 0;
    after.value = page;
    find('later').hidden = current.numPages === 1;
    showPanel(!compact.matches);
    dialog.showModal();
    screen.focus();
    observer.observe(screen);
    changeFile();
}
