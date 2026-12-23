/** Run with `node --test tests/js`. */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { renderMarkdown } from '../../resources/js/lib/markdown.js';

test('nothing in the text becomes a tag of its own', () => {
    for (const attack of [
        '<img src=x onerror=alert(1)>',
        '**<script>alert(1)</script>**',
        '| <b>a</b> | b |\n|---|---|\n| <svg onload=x> | 1 |',
        '`<iframe src=//evil>`',
        '- <a href="javascript:alert(1)">x</a>',
    ]) {
        assert.doesNotMatch(renderMarkdown(attack), /<(?:img|script|svg|iframe|a|b)\b/i, attack);
    }
});

test('links stay inside the site', () => {
    assert.equal(renderMarkdown('[Analisa](/analisa?stasiun=v-notch)'), '<p><a href="/analisa?stasiun=v-notch">Analisa</a></p>');

    for (const href of ['https://evil.example', '//evil.example', 'javascript:alert(1)', 'data:text/html,x']) {
        assert.equal(renderMarkdown(`[klik](${href})`), '<p>klik</p>', href);
    }

    // An attribute cannot be broken out of.
    assert.doesNotMatch(renderMarkdown('[x](/a"onmouseover="alert(1))'), /"onmouseover/);
});

/** What is left of the page once the tags this renderer may write are taken out. */
const strange = (html) => html.replace(
    /<\/?(?:strong|em|code|p|br|ul|ol|li|h3|h4|table|thead|tbody|tr|th|td|div|hr|blockquote|a)>|<a href="\/(?!\/)[^"<>\s\\]*">|<t[hd] class="num">|<div class="answer-table">|<ol start="\d+">/g, '',
);

test('no text can write an attribute', () => {
    for (const attack of [
        "[a](/[b](c) d)[e](/x-init=window.pwned='1'+\")",
        '[a](/`"onclick=1 `)', '[`x`](/a)[b](/`c`"x-init=1)', '[a](/b\u00000\u0000"x=1)', '[x](/\\evil.example)', '[x](/\t/evil.example)',
    ]) {
        assert.doesNotMatch(strange(renderMarkdown(attack)), /[<>]/, attack);
    }

    // The same rule, over text nobody thought of.
    const pieces = ['[', ']', '(', ')', '/', '//', '\\', '"', "'", '`', '*', '**', '|', '--', '\n', ' ', '#', '- ', '1. ', '> ', '<b>', 'x-init=1', 'a', '\u0000', '0', '&', '[a](/b)', '](/'];
    let seed = 7;
    const next = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;

    for (let run = 0; run < 40000; run += 1) {
        const text = Array.from({ length: 3 + Math.floor(next() * 22) }, () => pieces[Math.floor(next() * pieces.length)]).join('');

        for (const partial of [false, true]) {
            assert.doesNotMatch(strange(renderMarkdown(text, { partial })), /[<>]/, JSON.stringify(text));
        }
    }
});

test('no text can hold the page up', () => {
    for (const unit of ['-', '[', '*', '**a ', '`', '(', '[a](', '# ', ' ', '|', '1. ', '> ']) {
        const text = `a | b\n${unit.repeat(Math.ceil(6000 / unit.length))}x`;
        const from = performance.now();

        renderMarkdown(text, { partial: true });
        assert.ok(performance.now() - from < 400, `${JSON.stringify(unit)} took ${Math.round(performance.now() - from)} ms`);
    }
});

test('answers keep their shape', () => {
    assert.equal(renderMarkdown('**93,46 mdpl**, naik *9 cm*.'), '<p><strong>93,46 mdpl</strong>, naik <em>9 cm</em>.</p>');
    assert.equal(renderMarkdown('- satu\n- dua'), '<ul><li>satu</li><li>dua</li></ul>');
    assert.equal(renderMarkdown('- satu\n  - anak\n- dua'), '<ul><li>satu<ul><li>anak</li></ul></li><li>dua</li></ul>');
    assert.equal(renderMarkdown('1. a\n2. b'), '<ol><li>a</li><li>b</li></ol>');
    assert.equal(renderMarkdown('Awal:\n- butir'), '<p>Awal:</p><ul><li>butir</li></ul>');
    assert.match(renderMarkdown('## Catatan'), /^<h3>Catatan<\/h3>$/);
    // 2 * 3 * 4 is arithmetic.
    assert.equal(renderMarkdown('2 * 3 * 4'), '<p>2 * 3 * 4</p>');
});

test('figures in a table are set right, words are not', () => {
    const html = renderMarkdown('| Parameter | Nilai |\n|---|---|\n| Inflow | 7,99 m³/s |\n| Outflow | -21,05 m³/s |');

    assert.match(html, /<th>Parameter<\/th><th class="num">Nilai<\/th>/);
    assert.match(html, /<td class="num">-21,05 m³\/s<\/td>/);
});

test('a half-written answer does not show its punctuation', () => {
    assert.equal(renderMarkdown('Nilainya **93,4', { partial: true }), '<p>Nilainya <strong>93,4</strong></p>');
    assert.equal(renderMarkdown('Nilainya **', { partial: true }), '<p>Nilainya </p>');
    assert.equal(renderMarkdown('Tabel:\n\n| Parameter | Ni', { partial: true }), '<p>Tabel:</p>');
});
