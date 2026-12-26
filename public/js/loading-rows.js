// Placeholder rows for lists that load after the page opens (styles: css/loading-rows.css).
// When real content takes their place, it fades in once. Later refreshes of the same list do not fade.
(() => {
    const HIDDEN_MS = 180; // Matches the delay before the rows become visible.
    const watching = new WeakSet();

    function watch(list) {
        if (watching.has(list)) return;
        watching.add(list);
        const startedAt = performance.now();
        const observer = new MutationObserver(() => {
            if (list.querySelector(':scope > .loading-rows')) return;
            observer.disconnect();
            watching.delete(list);
            if (performance.now() - startedAt < HIDDEN_MS) return;
            list.classList.add('loading-settled');
            setTimeout(() => list.classList.remove('loading-settled'), 250);
        });
        observer.observe(list, { childList: true });
    }

    function show(list, label, kind, rows = 3) {
        if (!list || list.querySelector(':scope > .loading-rows')) return;
        const box = document.createElement('div');
        box.className = 'loading-rows is-' + kind;
        box.setAttribute('role', 'status');
        const text = document.createElement('span');
        text.className = 'loading-rows-label';
        text.textContent = label;
        box.append(text);
        for (let i = 0; i < rows; i++) {
            const row = document.createElement('div');
            row.className = 'loading-row';
            row.setAttribute('aria-hidden', 'true');
            row.innerHTML = '<i class="loading-row-mark"></i><span class="loading-row-text"><i></i><i></i></span>';
            box.append(row);
        }
        list.replaceChildren(box);
        watch(list);
    }

    window.LoadingRows = { show };
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.loading-rows').forEach((box) => watch(box.parentElement));
    });
})();
