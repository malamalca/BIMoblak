import MarkdownIt from 'markdown-it';

// Project documents are untrusted. Do not load remote resources or resolve NAS paths as portal URLs.
const md = new MarkdownIt({html: false});
md.renderer.rules.image = (tokens, i) => md.utils.escapeHtml(tokens[i].content || '🖼');
md.renderer.rules.link_open = (tokens, i, options, env, renderer) => {
    const link = tokens[i];
    const href = link.attrGet('href');
    if (/^https?:\/\//i.test(href)) {
        link.attrSet('target', '_blank');
        link.attrSet('rel', 'noopener noreferrer');
    } else if (href.startsWith('#')) {
        link.attrSet('href', '#md-' + href.slice(1));
    } else if (!/^mailto:/i.test(href)) {
        link.attrs = [];
    }
    return renderer.renderToken(tokens, i, options);
};
md.renderer.rules.heading_open = (tokens, i, options, env, renderer) => {
    const title = tokens[i + 1].children.map(t => t.content).join('');
    const slug = title.toLowerCase().trim().replace(/[^\p{L}\p{M}\p{N}\s_-]/gu, '').replace(/\s+/g, '-');
    // A generated suffix can equal the text of another heading.
    let id = slug, count = env.headings.get(slug) || 0;
    while (env.headings.has(id)) id = slug + '-' + ++count;
    env.headings.set(slug, count);
    if (id !== slug) env.headings.set(id, 0);
    tokens[i].attrSet('id', 'md-' + id);
    return renderer.renderToken(tokens, i, options);
};
// The content security policy blocks the inline styles used by markdown-it for column alignment.
md.renderer.rules.th_open = md.renderer.rules.td_open = (tokens, i, options, env, renderer) => {
    const align = /^text-align:(left|center|right)$/.exec(tokens[i].attrGet('style'))?.[1];
    if (align) tokens[i].attrs = [['class', 'align-' + align]];
    return renderer.renderToken(tokens, i, options);
};

export function render(source) {
    return md.render(source, {headings: new Map()});
}
