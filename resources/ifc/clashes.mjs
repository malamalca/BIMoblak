import {Box3} from 'three';
import {IFCELEMENT, IFCFEATUREELEMENTSUBTRACTION, IFCVIRTUALELEMENT} from 'web-ifc';

// Keep the viewer's buffers attached. Structured cloning shares repeated references
// within the message, so instanced parts only copy their geometry once per run.
export function clashElements(api, models) {
    const elements = [];
    for (const model of models) {
        model.updateMatrixWorld(true);
        const id = model.children[0].userData.id;
        const physical = new Set(api.GetLineIDsWithType(id, IFCELEMENT, true));
        for (const type of [IFCFEATUREELEMENTSUBTRACTION, IFCVIRTUALELEMENT]) {
            for (const express of api.GetLineIDsWithType(id, type, true)) physical.delete(express);
        }
        const groups = new Map();
        for (const mesh of model.children) {
            const {express} = mesh.userData;
            if (!physical.has(express)) continue;
            if (!groups.has(express)) groups.set(express, {box: new Box3(), parts: []});
            const group = groups.get(express);
            const geometry = mesh.geometry, position = geometry.attributes.position;
            if (!geometry.boundingBox) geometry.computeBoundingBox();
            group.box.union(geometry.boundingBox.clone().applyMatrix4(mesh.matrixWorld));
            group.parts.push({
                positions: position.array, stride: position.data?.stride ?? 3,
                indices: geometry.index.array, matrix: mesh.matrixWorld.elements,
            });
        }
        for (const [express, {box, parts}] of groups) {
            elements.push({id, express, parts, min: box.min.toArray(), max: box.max.toArray()});
        }
    }
    return elements;
}

export function clashCsv(rows) {
    const fields = ['Model', 'ExpressID', 'GlobalId', 'IFC', 'Name'];
    const header = ['A', 'B'].flatMap(side => fields.map(field => side + ' ' + field));
    header.push('cm³', 'IFC X (m)', 'IFC Y (m)', 'IFC Z (m)');
    const values = item => [item.model, item.express, item.guid, item.type, item.name];
    function cell(value) {
        if (typeof value === 'number') return String(value);
        // Model and element names are untrusted spreadsheet input.
        const safe = /^[\s\u0000-\u001f]*[=+@-]/.test(value) ? "'" + value : value;
        return '"' + safe.replaceAll('"', '""') + '"';
    }
    return '\ufeff' + [header, ...rows.map(({a, b, volume, point}) =>
        [...values(a), ...values(b), volume, ...point])].map(row => row.map(cell).join(',')).join('\r\n');
}
