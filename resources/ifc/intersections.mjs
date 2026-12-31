// All bounds are in rebased viewer metres. Use double precision for placed
// vertices, including instances with mirrored or millimetre-scale placements.
function partSolid({Mesh64, Manifold}, {positions, stride, indices, matrix: m}) {
    const vertices = new Float64Array(3 * positions.length / stride);
    for (let i = 0, j = 0; i < positions.length; i += stride) {
        const x = positions[i], y = positions[i + 1], z = positions[i + 2];
        for (let k = 0; k < 3; k++) {
            vertices[j++] = m[k] * x + m[k + 4] * y + m[k + 8] * z + m[k + 12];
        }
    }
    // IFC duplicates vertices at normal seams. Weld up to one micrometre.
    const create = triVerts => new Manifold(new Mesh64({
        numProp: 3, vertProperties: vertices, triVerts,
    }).merge(1e-6));
    const solid = create(indices);
    if (solid.volume() >= 0) return solid;
    solid.delete();
    return create(indices.slice().reverse());
}

function elementSolid(kernel, element, skipped) {
    const solids = [];
    try {
        for (const part of element.parts) {
            try {
                const solid = partSolid(kernel, part);
                if (solid.volume() > 0) solids.push(solid);
                else {
                    solid.delete();
                    skipped.add(element);
                }
            } catch (error) {
                if (!(error instanceof kernel.ManifoldError)) throw error;
                skipped.add(element);
            }
        }
        if (solids.length < 2) return solids.pop();
        // A single IFC element can have several overlapping material parts.
        return kernel.Manifold.union(solids);
    } finally {
        for (const solid of solids) solid.delete();
    }
}

function overlaps(a, b) {
    for (let i = 0; i < 3; i++) {
        if (a.max[i] <= b.min[i] || b.max[i] <= a.min[i]) return false;
    }
    return true;
}

// Sweep along the longest project axis. Only construct solids for candidates
// and release them as soon as the sweep passes their far face.
export function intersections(kernel, {elements, scope, minimum}, progress = () => {}, limit = 5000) {
    const span = [0, 1, 2].map(i => {
        let min = Infinity, max = -Infinity;
        for (const item of elements) {
            min = Math.min(min, item.min[i]);
            max = Math.max(max, item.max[i]);
        }
        return max - min;
    });
    const axis = span.indexOf(Math.max(...span));
    const sorted = elements.slice().sort((a, b) => a.min[axis] - b.min[axis]);
    const active = new Set(), cache = new Map(), skipped = new Set(), hits = [];
    const result = {hits, truncated: false, failed: 0};
    // Keep the optional 3D overlays bounded even with thousands of complex hits.
    let remainingBytes = 16 * 1024 * 1024;
    function solid(item) {
        if (!cache.has(item)) cache.set(item, elementSolid(kernel, item, skipped));
        return cache.get(item);
    }
    function check(a, b) {
        const first = solid(a), second = solid(b);
        if (!first || !second) return;
        const common = first.intersect(second);
        try {
            const volume = common.volume() * 1e6;
            if (volume > 1e-6 && volume >= minimum) {
                const {min, max} = common.boundingBox();
                const hit = {a: [a.id, a.express], b: [b.id, b.express], volume, min, max};
                if (12 * (common.numTri() + common.numVert()) <= remainingBytes) {
                    const {vertProperties, triVerts} = common.getMesh();
                    hit.surface = {positions: vertProperties, indices: triVerts};
                    remainingBytes -= vertProperties.byteLength + triVerts.byteLength;
                }
                hits.push(hit);
            }
        } catch (error) {
            if (!(error instanceof kernel.ManifoldError)) throw error;
            result.failed++;
        } finally {
            common.delete();
        }
    }
    try {
        let percent = -1;
        sweep: for (const [index, b] of sorted.entries()) {
            const next = Math.floor(index * 100 / sorted.length);
            if (next !== percent) {
                percent = next;
                progress(percent);
            }
            for (const a of active) {
                if (a.max[axis] <= b.min[axis]) {
                    active.delete(a);
                    cache.get(a)?.delete();
                    cache.delete(a);
                    continue;
                }
                if (scope === 'between' && a.id === b.id) continue;
                if (scope === 'within' && a.id !== b.id) continue;
                if (!overlaps(a, b)) continue;
                check(a, b);
                if (hits.length >= limit) {
                    result.truncated = true;
                    break sweep;
                }
            }
            active.add(b);
        }
    } finally {
        for (const solid of cache.values()) solid?.delete();
    }
    hits.sort((a, b) => b.volume - a.volume);
    result.skipped = [...skipped].map(item => [item.id, item.express]);
    return result;
}
