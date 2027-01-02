import {rectangle} from './difference.mjs';

export function viewport(canvas, signal, refresh, picked) {
    const ctx = canvas.getContext('2d');
    let bounds, zoom, center, drag, split, ratio, width, height, scale, dx, dy;
    const clamp = (n, max) => Math.max(0, Math.min(n, max));

    function fit(rect) {
        bounds = rect;
        center = {x: rect.w / 2, y: rect.h / 2};
        drag = null;
        zoom = 1;
    }

    function layout() {
        width = canvas.clientWidth / (split ? 2 : 1);
        height = canvas.clientHeight;
        ratio = Math.min(devicePixelRatio, 2, Math.sqrt(5000000 / Math.max(1, canvas.clientWidth * height)));
        scale = Math.min(Math.max(1, width - 32) / bounds.w, Math.max(1, height - 32) / bounds.h) * zoom;
        center.x = clamp(center.x, bounds.w);
        center.y = clamp(center.y, bounds.h);
        dx = width / 2 - center.x * scale;
        dy = height / 2 - center.y * scale;
    }

    function focus(box) {
        center = {x: box.x + box.w / 2, y: box.y + box.h / 2};
        zoom = Math.max(1, Math.min(12, .48 * Math.min(width / box.w, height / box.h) * zoom / scale));
        refresh();
    }

    function crop() {
        const x = Math.max(0, -dx / scale), y = Math.max(0, -dy / scale);
        return {x, y, w: Math.min(bounds.w, (width - dx) / scale) - x,
            h: Math.min(bounds.h, (height - dy) / scale) - y};
    }

    function point(event) {
        const rect = canvas.getBoundingClientRect();
        const x = event.clientX - rect.left;
        return {x: ((split && x >= width ? x - width : x) - dx) / scale,
            y: (event.clientY - rect.top - dy) / scale};
    }

    function changeZoom(factor, event) {
        if (!bounds) return;
        const next = Math.min(32, Math.max(1, zoom * factor));
        if (event) {
            const p = point(event);
            center.x += (p.x - center.x) * (1 - zoom / next);
            center.y += (p.y - center.y) * (1 - zoom / next);
        }
        zoom = next;
        if (zoom === 1) fit(bounds);
        refresh();
    }

    canvas.addEventListener('wheel', event => {
        event.preventDefault();
        changeZoom(event.deltaY < 0 ? 1.2 : 1 / 1.2, event);
    }, {signal, passive: false});
    canvas.addEventListener('pointerdown', event => {
        if (!bounds || !canvas.width || !event.isPrimary || event.button) return;
        canvas.setPointerCapture(event.pointerId);
        drag = {p: point(event), x: event.clientX, y: event.clientY, center: {...center}};
    }, {signal});
    canvas.addEventListener('pointermove', event => {
        if (!drag || !canvas.width || !event.isPrimary) return;
        const x = event.clientX - drag.x, y = event.clientY - drag.y;
        if (Math.hypot(x, y) > 3) drag.moved = true;
        if (canvas.dataset.tool === 'area') {
            drag.end = point(event);
        } else if (drag.moved) {
            center = {x: drag.center.x - x / scale, y: drag.center.y - y / scale};
        }
        refresh();
    }, {signal});
    canvas.addEventListener('pointerup', event => {
        if (!drag || !canvas.width || !event.isPrimary) return;
        const {p, moved} = drag;
        drag = null;
        const inside = pt => ({x: clamp(pt.x, bounds.w), y: clamp(pt.y, bounds.h)});
        if (canvas.dataset.tool === 'area') {
            const box = rectangle(inside(p), inside(point(event)));
            if (box.w * scale > 5 && box.h * scale > 5) picked(box);
            else refresh();
        } else if (!moved && p.x >= 0 && p.x <= bounds.w && p.y >= 0 && p.y <= bounds.h) {
            picked(p);
        }
    }, {signal});
    canvas.addEventListener('pointercancel', () => { drag = null; refresh(); }, {signal});

    function outline(box, color, pad = 0, stroke = 1.5) {
        ctx.strokeStyle = color;
        ctx.lineWidth = stroke;
        ctx.strokeRect(dx + box.x * scale - pad, dy + box.y * scale - pad, box.w * scale + 2 * pad, box.h * scale + 2 * pad);
    }

    function draw(frame, detail, {mode, alpha, labels, points, area, selected, mark}) {
        split = mode === 'split';
        layout();
        const w = Math.round(canvas.clientWidth * ratio), h = Math.round(height * ratio);
        if (canvas.width !== w || canvas.height !== h) {
            canvas.width = w;
            canvas.height = h;
        }
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, canvas.clientWidth, height);
        ctx.font = '600 13px system-ui';
        for (let side = 0; side < (split ? 2 : 1); side++) {
            ctx.save();
            ctx.translate(width * side, 0);
            ctx.beginPath();
            ctx.rect(0, 0, width, height);
            ctx.clip();
            const paint = layer => {
                const args = [dx + layer.x * scale, dy + layer.y * scale,
                    layer.width * scale / layer.scale, layer.height * scale / layer.scale];
                const current = mode === 'new' || (split && side);
                ctx.drawImage(mode === 'diff' ? layer.diff : current ? layer.current : layer.old, ...args);
                if (mode === 'overlay') {
                    ctx.globalAlpha = alpha;
                    ctx.drawImage(layer.current, ...args);
                    ctx.globalAlpha = 1;
                }
            };
            paint(frame);
            if (detail) paint(detail);
            if (mode === 'diff' && mark) {
                frame.boxes.forEach((box, i) => outline(box, i === selected ? '#145de6' : '#be7519', i === selected ? 10 : 5,
                    i === selected ? 3 : 1.25));
            }
            if (area) outline(area, '#175cce', 0, 2);
            if (drag?.end) outline(rectangle(drag.p, drag.end), '#175cce', 0, 2);
            points.forEach(({x, y}, i) => {
                const u = dx + x * scale, v = dy + y * scale;
                ctx.beginPath();
                ctx.arc(u, v, 10, 0, 2 * Math.PI);
                ctx.fillStyle = '#175cce';
                ctx.fill();
                ctx.fillStyle = 'white';
                ctx.fillText(String(i + 1), u - 4, v + 4);
            });
            if (split) {
                ctx.fillStyle = '#243449';
                ctx.fillRect(0, 0, ctx.measureText(labels[side]).width + 20, 26);
                ctx.fillStyle = 'white';
                ctx.fillText(labels[side], 10, 18);
                ctx.fillStyle = '#a4b0bf';
                ctx.fillRect(0, 0, 1, height);
            }
            ctx.restore();
        }
        return {zoom, target: scale * ratio, rect: crop()};
    }
    return {draw, fit, focus, changeZoom};
}
