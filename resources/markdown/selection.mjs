// A triple click on the last paragraph ends in the element after the document. Keep only the part inside.
export function selectedRange(body, selected) {
    if (selected.isCollapsed || selected.rangeCount !== 1) return null;
    const range = selected.getRangeAt(0).cloneRange();
    if (!range.intersectsNode(body)) return null;
    if (!body.contains(range.startContainer)) range.setStart(body, 0);
    if (!body.contains(range.endContainer)) range.setEnd(body, body.childNodes.length);
    return range;
}

// Range.toString and textContent both concatenate text nodes, independent of wrapping or font size.
export function selection(body, selected) {
    const range = selectedRange(body, selected);
    if (!range) return null;
    const quote = range.toString();
    if (!quote.trim()) return null;
    const before = range.cloneRange();
    before.selectNodeContents(body);
    before.setEnd(range.startContainer, range.startOffset);
    return {start: before.toString().length, quote};
}

// Split overlapping annotations at their boundaries, retaining every thread on shared text.
export function segments(text, anchors) {
    const edges = [];
    for (const [id, {start, quote}] of anchors) {
        const end = start + quote.length;
        if (text.slice(start, end) !== quote) continue;
        edges.push({at: start, id, open: true}, {at: end, id, open: false});
    }
    const result = [];
    const active = new Set();
    let start = 0;
    for (const {at, id, open} of edges.sort((a, b) => a.at - b.at)) {
        if (start < at && active.size) result.push({start, end: at, ids: [...active]});
        if (open) active.add(id);
        else active.delete(id);
        start = at;
    }
    return result;
}

export function drawMarks(body, anchors, resolved) {
    for (const mark of body.querySelectorAll('mark')) mark.replaceWith(mark.textContent);
    body.normalize();
    const spans = segments(body.textContent, anchors);
    const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
    let node, offset = 0, index = 0;
    const pieces = [];
    while (index < spans.length && (node = walker.nextNode())) {
        const end = offset + node.length;
        while (index < spans.length && spans[index].start < end) {
            const span = spans[index];
            // An element between table cells would become an extra cell.
            if (!node.parentNode.matches('table, thead, tbody, tr')) {
                pieces.push({
                    node, start: Math.max(span.start - offset, 0),
                    end: Math.min(span.end, end) - offset, ids: span.ids,
                });
            }
            if (span.end > end) break;
            index++;
        }
        offset = end;
    }
    // Work backwards so splitting a node preserves the earlier offsets.
    for (const {node, start, end, ids} of pieces.reverse()) {
        const range = document.createRange();
        range.setStart(node, start);
        range.setEnd(node, end);
        const mark = document.createElement('mark');
        mark.dataset.notes = ids.join(' ');
        mark.classList.toggle('resolved', ids.every(id => resolved.has(id)));
        mark.classList.toggle('draft', ids.includes('draft'));
        range.surroundContents(mark);
    }
}
