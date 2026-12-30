import assert from 'node:assert/strict';
import test from 'node:test';
import {render} from '../resources/markdown/render.mjs';
import {segments} from '../resources/markdown/selection.mjs';

test('Markdown headings, fragment links, tables and code', () => {
    const html = render('# Načrt A\n\n[skok](#načrt-a)\n\n| A | B |\n|---|---|\n| **prvo** | `<b>` |');
    assert.match(html, /<h1 id="md-načrt-a">Načrt A<\/h1>/);
    assert.match(html, /href="#md-na%C4%8Drt-a"/i);
    assert.match(html, /<table>/);
    assert.match(html, /<strong>prvo<\/strong>/);
    assert.match(html, /<code>&lt;b&gt;<\/code>/);
});

test('Heading IDs stay unique when a suffix equals another heading', () => {
    const ids = source => [...render(source).matchAll(/id="([^"]+)"/g)].map(match => match[1]);
    assert.deepEqual(ids('# A\n# A\n# A-1\n# A'), ['md-a', 'md-a-1', 'md-a-1-1', 'md-a-2']);
    assert.deepEqual(ids('# A-1\n# A\n# A'), ['md-a-1', 'md-a', 'md-a-2']);
});

test('Column alignment uses classes allowed by the content security policy', () => {
    const html = render('| A | B | C | D |\n|:--|:-:|--:|---|\n| 1 | 2 | 3 | 4 |');
    assert.doesNotMatch(html, /style=/);
    assert.match(html, /<th class="align-left">A<\/th>\n<th class="align-center">B<\/th>\n<th class="align-right">C<\/th>\n<th>D</);
    assert.match(html, /<td class="align-right">3<\/td>\n<td>4</);
});

test('A document cannot execute raw HTML or fetch images and relative paths', () => {
    const html = render('<script>alert(1)</script>\n\n![photo](https://example.org/a.png)\n\n' +
        '[bad](javascript:alert(1)) [local](/logout) [remote](//example.org) [ok](https://example.org)');
    assert.doesNotMatch(html, /<(script|img)\b|href="(javascript:|\/)/i);
    assert.match(html, /&lt;script&gt;/);
    assert.match(html, /photo/);
    assert.match(html, /href="https:\/\/example.org" target="_blank" rel="noopener noreferrer"/);
});

test('Repeated text, surrogate pairs, overlaps and a stale quote', () => {
    const spans = segments('Ž😀 abc abc\nč', [
        ['1', {start: 8, quote: 'abc'}],
        ['2', {start: 9, quote: 'bc\nč'}],
        ['3', {start: 0, quote: 'abc'}],
    ]);
    assert.deepEqual(spans, [
        {start: 8, end: 9, ids: ['1']},
        {start: 9, end: 11, ids: ['1', '2']},
        {start: 11, end: 13, ids: ['2']},
    ]);
});
