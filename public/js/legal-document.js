(() => {
    const page = document.querySelector('.legal-wrapper');
    if (!page) return;
    page.querySelector('[data-legal-print]').addEventListener('click', () => window.print());

    // Use the published headings, including edits made in the admin portal.
    const contents = page.querySelector('.legal-toc');
    const nav = contents.querySelector('nav');
    const article = page.querySelector('article');
    const headings = article.querySelectorAll(article.querySelector('h2') ? 'h2' : 'h3');
    for (const heading of headings) {
        const label = heading.textContent.trim();
        if (!label) continue;
        const target = heading.closest('.policy-section[id]') || heading;
        if (!target.id) target.id = 'legal-section-' + (nav.childElementCount + 1);
        const link = document.createElement('a');
        link.textContent = label;
        link.href = '#' + encodeURIComponent(target.id);
        nav.append(link);
    }
    if (!nav.childElementCount) return;
    contents.hidden = false;
    let wide;
    const layout = new ResizeObserver(([entry]) => {
        const next = entry.contentRect.width >= 860;
        if (next === wide) return;
        wide = next;
        contents.open = wide;
    });
    layout.observe(page);
})();
