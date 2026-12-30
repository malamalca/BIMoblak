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
    const count = env.headings.get(slug) || 0;
    env.headings.set(slug, count + 1);
    tokens[i].attrSet('id', 'md-' + slug + (count ? '-' + count : ''));
    return renderer.renderToken(tokens, i, options);
};

export function render(source) {
    return md.render(source, {headings: new Map()});
}
