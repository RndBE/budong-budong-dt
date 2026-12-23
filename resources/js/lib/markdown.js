/**
 * Markdown to HTML, for text that came out of a language model.
 *
 * Everything is escaped before anything is recognised, so no tag in the input
 * can reach the page; what this adds back is a short list of its own. Links
 * only ever point inside this site: an address the model made up, or was
 * talked into, stays text.
 */

const escape = (text) => text.replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));

/**
 * A tag with an attribute is set aside the moment it is made and put back last.
 *
 * Left in the text it is only more text to the patterns that follow: one of
 * them found brackets inside an address, dropped the quote that closed it, and
 * the rest of the line became attributes of the page.
 */
function inline(text) {
    const kept = [];
    const hold = (html) => `\u0000${kept.push(html) - 1}\u0000`;

    return escape(text)
        // Code first: nothing inside it is markup.
        .replace(/`([^`]+)`/g, (_, code) => hold(`<code>${code}</code>`))
        // No backslash either: a browser reads "/\\host" as "//host".
        .replace(/\[([^\]]+)\]\((\/(?!\/)[^\s()[\]\\\u0000]*)\)/g, (_, words, address) => `${hold(`<a href="${address}">`)}${words}${hold('</a>')}`)
        // Anywhere else: the words, without the address.
        .replace(/\[([^\]]+)\]\((?:[^()]|\([^()]*\))*\)/g, '$1')
        .replace(/\*\*(?=\S)(.+?)(?<=\S)\*\*/g, '<strong>$1</strong>')
        .replace(/(^|[^*\w])\*(?=[^\s*])([^*]+?)(?<=\S)\*(?![*\w])/g, '$1<em>$2</em>')
        .replace(/\u0000(\d+)\u0000/g, (_, index) => kept[index]);
}

const cells = (row) => row.trim().replace(/^\||\|$/g, '').split('|').map((cell) => cell.trim());

// A column of figures lines up on its right edge, like any other table here.
const figure = (cell) => /^[+\-–−]?[\d.,]+(\s?\S{0,8})?$/.test(cell.replace(/\*/g, ''));

function table(rows) {
    const [head, , ...body] = rows.map(cells);
    const numeric = head.map((_, column) => body.length > 0 && body.every((row) => !row[column] || row[column] === '-' || figure(row[column])));
    const row = (values, tag) => `<tr>${head.map((_, column) => `<${tag}${numeric[column] ? ' class="num"' : ''}>${inline(values[column] ?? '')}</${tag}>`).join('')}</tr>`;

    return `<div class="answer-table"><table><thead>${row(head, 'th')}</thead><tbody>${body.map((values) => row(values, 'td')).join('')}</tbody></table></div>`;
}

const ITEM = /^(\s*)(?:[-*•]|(\d+)[.)])\s+(.*)$/;
const divider = (line = '') => line.includes('--') && /^[\s|:-]+$/.test(line);

/** Consecutive list lines, nested one level by their indent. */
function list(lines) {
    let html = '';
    const open = [];

    lines.forEach((line) => {
        const [, indent, number, text] = ITEM.exec(line);
        const depth = indent.length >= 2 ? 1 : 0;
        const tag = number ? 'ol' : 'ul';

        while (open.length > depth + 1) {
            html += `</li></${open.pop()}>`;
        }

        if (open.length === depth + 1) {
            html += '</li>';
        } else {
            open.push(tag);
            // A list the model broke off and resumed keeps its count.
            html += number && Number(number) > 1 ? `<ol start="${Number(number)}">` : `<${tag}>`;
        }

        html += `<li>${inline(text)}`;
    });

    while (open.length) {
        html += `</li></${open.pop()}>`;
    }

    return html;
}

/**
 * Tidy the end of a text that is still being written: a bold run that has not
 * closed yet is closed, and a table without its divider row waits for it.
 * Otherwise every answer flickers through its own punctuation.
 */
function settle(text) {
    const lines = text.split('\n');
    let last = lines.length - 1;

    while (last > 0 && /^\s*\|/.test(lines[last - 1])) {
        last -= 1;
    }

    if (/^\s*\|/.test(lines[last]) && !divider(lines[last + 1])) {
        lines.splice(last);
    }

    const tail = lines.length - 1;
    const stars = (lines[tail]?.match(/\*\*/g) ?? []).length;

    if (stars % 2) {
        lines[tail] = lines[tail].endsWith('**') ? lines[tail].slice(0, -2) : `${lines[tail].replace(/\*$/, '')}**`;
    }

    return lines.join('\n');
}

export function renderMarkdown(source, { partial = false } = {}) {
    // The marks `inline` sets tags aside with are its own to write.
    const text = source.replace(/[\r\u0000]/g, '');
    const lines = (partial ? settle(text) : text).split('\n');
    const html = [];
    let at = 0;

    const run = (test) => {
        const from = at;

        while (at < lines.length && test(lines[at], at - from)) {
            at += 1;
        }

        return lines.slice(from, at);
    };

    while (at < lines.length) {
        const line = lines[at];
        const heading = /^\s*(#{1,4})\s+(.+?)\s*#*$/.exec(line);

        if (!line.trim()) {
            at += 1;
        } else if (heading) {
            // The panel has a title already, so an answer starts a level down.
            const level = heading[1].length <= 2 ? 3 : 4;
            html.push(`<h${level}>${inline(heading[2])}</h${level}>`);
            at += 1;
        } else if (/^\s*(?:-{3,}|\*{3,})\s*$/.test(line)) {
            html.push('<hr>');
            at += 1;
        } else if (line.includes('|') && divider(lines[at + 1])) {
            html.push(table(run((row) => row.includes('|'))));
        } else if (ITEM.test(line)) {
            html.push(list(run((row) => ITEM.test(row))));
        } else if (/^\s*>/.test(line)) {
            html.push(`<blockquote>${run((row) => /^\s*>/.test(row)).map((row) => inline(row.replace(/^\s*>\s?/, ''))).join('<br>')}</blockquote>`);
        } else {
            const paragraph = run((row, index) => row.trim() && (index === 0 || !(ITEM.test(row) || /^\s*(?:#{1,4}\s|>|\|)/.test(row))));
            html.push(`<p>${paragraph.map(inline).join('<br>')}</p>`);
        }
    }

    return html.join('');
}
