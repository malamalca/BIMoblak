import {Vector3} from 'three';
import {toIfc} from './annotations.mjs';
import {clashCsv, clashElements} from './clashes.mjs';

const pageSize = 10;

export function createClashPanel(root, api, visibleModels, origin, show, reset) {
    const panel = root.querySelector('.ifc-clashes'), labels = panel.dataset;
    const get = selector => panel.querySelector(selector);
    const scope = get('[data-scope]'), minimum = get('[data-min-volume]');
    const run = get('[data-check-clashes]'), cancel = get('[data-cancel-check]');
    const status = get('[data-check-status]'), warning = get('[data-clash-warning]');
    const list = get('[data-clash-list]'), download = get('[data-clash-export]');
    const pages = get('.clash-pages'), back = get('[data-clash-prev]'), next = get('[data-clash-next]');
    const filter = get('[data-clash-filter]'), heading = get('.clash-heading');
    const focus = root.querySelector('.clash-focus'), restore = focus.querySelector('[data-clash-reset]');
    const previousHit = focus.querySelector('[data-previous-hit]'), nextHit = focus.querySelector('[data-next-hit]');
    const format = new Intl.NumberFormat(document.documentElement.lang || undefined, {maximumSignificantDigits: 6});
    let worker, selected, rows = [], matches = [], page = 0, current = -1;

    function volumeLabel(volume) {
        return volume >= 10000 ? format.format(volume / 1e6) + ' m³' : format.format(volume) + ' cm³';
    }

    function deselect() {
        selected?.setAttribute('aria-pressed', 'false');
        selected = null;
        focus.hidden = true;
        current = -1;
    }

    function select(index) {
        if (index === current) return reset();
        const row = matches[index];
        show(row);
        current = index;
        if (page !== Math.floor(index / pageSize)) {
            page = Math.floor(index / pageSize);
            render();
        }
        selected = list.children[index % pageSize];
        selected.setAttribute('aria-pressed', 'true');
        focus.hidden = false;
        previousHit.disabled = index === 0;
        nextHit.disabled = index === matches.length - 1;
        focus.querySelector('[data-hit-number]').textContent = (index + 1) + ' / ' + matches.length;
        for (const side of ['a', 'b']) {
            const item = row[side], badge = focus.querySelector('[data-hit-' + side + ']');
            badge.textContent = side.toUpperCase() + ' · ' + item.type + ' #' + item.express;
            badge.title = item.model + ' · ' + item.name;
        }
        focus.querySelector('[data-hit-volume]').textContent = volumeLabel(row.volume);
        root.querySelector('canvas').scrollIntoView({block: 'nearest'});
    }

    function render() {
        list.replaceChildren();
        heading.hidden = !matches.length;
        pages.hidden = matches.length <= pageSize;
        pages.querySelector('span').textContent = (page + 1) + ' / ' + Math.ceil(matches.length / pageSize);
        back.disabled = page === 0;
        next.disabled = (page + 1) * pageSize >= matches.length;
        const start = page * pageSize;
        for (const [offset, row] of matches.slice(start, start + pageSize).entries()) {
            const button = document.createElement('button');
            button.type = 'button';
            button.setAttribute('aria-pressed', 'false');
            const rank = document.createElement('small');
            rank.textContent = start + offset + 1;
            button.append(rank);
            for (const item of [row.a, row.b]) {
                const element = document.createElement('span'), model = document.createElement('small');
                element.textContent = item.name || item.type;
                model.textContent = [item.name && item.type, '#' + item.express, item.model].filter(Boolean).join(' · ');
                element.title = model.textContent + ' · ' + item.guid;
                element.append(model);
                button.append(element);
            }
            const volume = document.createElement('strong');
            volume.textContent = volumeLabel(row.volume);
            button.append(volume);
            button.onclick = () => select(start + offset);
            list.append(button);
        }
    }

    filter.oninput = () => {
        if (selected) reset();
        const term = filter.value.trim().toLowerCase();
        matches = term ? rows.filter(row => row.a.search.includes(term) || row.b.search.includes(term)) : rows;
        page = 0;
        status.textContent = labels.count + ' · ' + (term ? matches.length + ' / ' : '') + rows.length;
        download.disabled = !matches.length;
        render();
    };

    function report({hits, truncated, failed, skipped}, models, count) {
        const names = new Map(models.map(model => [model.children[0].userData.id, model.name]));
        const items = new Map();
        function identify([id, express]) {
            const key = id + ':' + express;
            if (!items.has(key)) {
                const item = api.GetLine(id, express);
                const info = {
                    id, express, model: names.get(id), type: api.GetNameFromTypeCode(api.GetLineType(id, express)),
                    name: String(item?.Name?.value ?? ''), guid: String(item?.GlobalId?.value ?? ''),
                };
                info.search = [info.model, info.type, '#' + express, info.name, info.guid].join(' ').toLowerCase();
                items.set(key, info);
            }
            return items.get(key);
        }
        rows = hits.map(({a, b, min, max, volume, surface}) => {
            const center = new Vector3().fromArray(min).lerp(new Vector3().fromArray(max), 0.5);
            return {a: identify(a), b: identify(b), volume, min, max, surface, point: toIfc(center, origin)};
        });
        const messages = [];
        if (truncated) messages.push(labels.limit);
        if (failed) messages.push(labels.failed + ' · ' + failed);
        if (skipped.length) messages.push(labels.skipped + ' · ' + skipped.length);
        if (messages.length) {
            warning.hidden = false;
            warning.querySelector('summary').textContent = messages.join(' / ');
            warning.querySelector('div').textContent = skipped.map(([id, express]) =>
                names.get(id) + ' #' + express).join(', ');
        }
        if (!count) status.textContent = labels.none;
        else if (rows.length || messages.length) status.textContent = labels.count + ' · ' + rows.length;
        else status.textContent = labels.empty;
        matches = rows;
        download.disabled = false;
        filter.hidden = download.hidden = !rows.length;
        render();
    }

    function stop() {
        worker?.terminate();
        worker = null;
        run.hidden = false;
        cancel.hidden = true;
    }
    function invalidate() {
        stop();
        if (selected) reset();
        rows = matches = [];
        filter.value = '';
        heading.hidden = filter.hidden = true;
        page = 0;
        list.replaceChildren();
        status.textContent = warning.querySelector('div').textContent = '';
        warning.open = false;
        warning.hidden = download.hidden = pages.hidden = true;
    }
    function failed() {
        invalidate();
        status.textContent = labels.error;
    }
    run.onclick = () => {
        if (!minimum.reportValidity()) return;
        invalidate();
        const models = visibleModels();
        run.hidden = true;
        cancel.hidden = false;
        status.textContent = labels.running;
        try {
            const url = new URL('clash-worker.js', import.meta.url);
            url.search = new URL(import.meta.url).search;
            const task = worker = new Worker(url, {type: 'module'});
            const elements = clashElements(api, models);
            const count = elements.length;
            task.onerror = task.onmessageerror = () => { if (worker === task) failed(); };
            task.onmessage = ({data}) => {
                if (worker !== task) return;
                if (data.error) return failed();
                if (data.progress !== undefined) {
                    status.textContent = labels.running + ' ' + data.progress + '%';
                    return;
                }
                stop();
                try {
                    report(data.result, models, count);
                } catch {
                    failed();
                }
            };
            task.postMessage({elements, scope: scope.value, minimum: minimum.valueAsNumber});
        } catch {
            failed();
        }
    };
    cancel.onclick = scope.onchange = minimum.oninput = invalidate;
    restore.onclick = reset;
    previousHit.onclick = () => select(current - 1);
    nextHit.onclick = () => select(current + 1);
    back.onclick = () => { if (selected) reset(); page--; render(); };
    next.onclick = () => { if (selected) reset(); page++; render(); };
    download.onclick = () => {
        const link = document.createElement('a');
        link.download = 'IFC-clashes.csv';
        link.href = URL.createObjectURL(new Blob([clashCsv(matches)], {type: 'text/csv;charset=utf-8'}));
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };
    function layersChanged(loading = false) {
        invalidate();
        const count = visibleModels().length;
        root.querySelector('[data-model-count]').textContent = count + ' / ' + root.querySelectorAll('[data-src]').length;
        run.disabled = loading || !count;
        scope.disabled = loading || count < 2;
        scope.value = count < 2 ? 'within' : 'between';
    }
    return {layersChanged, deselect};
}
