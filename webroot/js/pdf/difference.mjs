// Coordinates are in the rotated PDF viewport at scale 1, independent of screen zoom.
export function alignment([p, q], [r, s]) {
    const x = q.x - p.x, y = q.y - p.y, u = s.x - r.x, v = s.y - r.y;
    const length = x * x + y * y;
    if (!length || !(u * u + v * v)) return null;
    const a = (x * u + y * v) / length, b = (x * v - y * u) / length;
    return [a, b, -b, a, r.x - a * p.x + b * p.y, r.y - b * p.x - a * p.y];
}

export function rectangle(a, b) {
    return {x: Math.min(a.x, b.x), y: Math.min(a.y, b.y), w: Math.abs(a.x - b.x), h: Math.abs(a.y - b.y)};
}

// Flood-fill neighbouring occupied cells. Keep the actual ink bounds, not the cell edges.
function regions(cells, columns, rows, scale) {
    const boxes = [];
    for (let i = 0; i < cells.length; i++) {
        if (!cells[i]) continue;
        const stack = [i];
        let left = Infinity, top = Infinity, right = 0, bottom = 0, count = 0, additions = 0;
        while (stack.length) {
            const index = stack.pop(), cell = cells[index];
            if (!cell) continue;
            cells[index] = null;
            count += cell.count;
            additions += cell.additions;
            left = Math.min(left, cell.left);
            right = Math.max(right, cell.right);
            top = Math.min(top, cell.top);
            bottom = Math.max(bottom, cell.bottom);
            const x = index % columns, y = Math.floor(index / columns);
            for (let v = Math.max(0, y - 1); v <= Math.min(rows - 1, y + 1); v++) {
                for (let u = Math.max(0, x - 1); u <= Math.min(columns - 1, x + 1); u++) {
                    if (cells[v * columns + u]) stack.push(v * columns + u);
                }
            }
        }
        if (count >= 4) boxes.push({
            x: left / scale, y: top / scale, w: (right - left + 1) / scale, h: (bottom - top + 1) / scale,
            kind: additions === count ? 'added' : additions === 0 ? 'removed' : 'changed',
        });
    }
    return boxes;
}

// Reuse the earlier RGBA buffer for output. Both inputs have an opaque white PDF background.
export function difference({before, after, width, height, scale, area, overview}) {
    const size = Math.max(8, Math.round(Math.max(width, height) / 160));
    const columns = Math.ceil(width / size), rows = Math.ceil(height / size);
    const cells = overview ? new Array(columns * rows) : null;
    const left = area ? area.x : 0, top = area ? area.y : 0;
    const right = area ? left + area.w : width, bottom = area ? top + area.h : height;
    for (let y = 0, i = 0; y < height; y++) {
        for (let x = 0; x < width; x++, i += 4) {
            const dr = before[i] - after[i], dg = before[i + 1] - after[i + 1], db = before[i + 2] - after[i + 2];
            const delta = Math.max(Math.abs(dr), Math.abs(dg), Math.abs(db));
            const inside = x >= left && x < right && y >= top && y < bottom;
            if (inside && delta > 28) {
                // Darker ink is an addition. Hue-only edits also remain visible.
                const added = dr * 3 + dg * 6 + db >= 0;
                const strength = Math.min(1, delta / 155);
                before[i] = 255 - strength * (added ? 255 : 50);
                before[i + 1] = 255 - strength * (added ? 125 : 225);
                before[i + 2] = 255 - strength * (added ? 180 : 205);
                if (cells) {
                    const index = Math.floor(y / size) * columns + Math.floor(x / size);
                    const cell = cells[index] ??= {left: x, right: x, top: y, bottom: y, count: 0, additions: 0};
                    cell.left = Math.min(cell.left, x);
                    cell.right = Math.max(cell.right, x);
                    cell.bottom = y;
                    cell.count++;
                    if (added) cell.additions++;
                }
            } else {
                const ink = 255 - Math.min(after[i], after[i + 1], after[i + 2]);
                before[i] = before[i + 1] = before[i + 2] = 255 - ink * (inside ? .62 : .16);
            }
        }
    }
    return {pixels: before, boxes: cells ? regions(cells, columns, rows, scale) : null};
}
