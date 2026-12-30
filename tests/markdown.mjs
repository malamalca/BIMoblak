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
