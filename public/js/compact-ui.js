// Shared small controls for every role: three-dot menus, right-click menus, tooltips, filters and hidden details.
(() => {
    const canPopover = 'popover' in HTMLElement.prototype;
    const lists = '.action-menu-list';
    const isOpen = (list) => (canPopover ? list.matches(':popover-open') : list.classList.contains('is-open'));
    const triggerOf = (list) => list.closest('[data-action-menu]')?.querySelector('.action-menu-btn');
    const itemsOf = (list) => [...list.querySelectorAll('a[href], button:not(:disabled)')];
    let point = null;

    function place(list) {
        const anchor = triggerOf(list).getBoundingClientRect();
        const width = list.offsetWidth, height = list.offsetHeight, edge = 8;
        const at = point || { x: anchor.right - width, y: anchor.bottom + 6, up: anchor.top - 6 };
        const below = at.y + height + edge <= window.innerHeight;
        const top = below ? at.y : (at.up ?? at.y) - height;
        list.style.left = Math.max(edge, Math.min(at.x, window.innerWidth - width - edge)) + 'px';
        list.style.top = Math.max(edge, top) + 'px';
        list.classList.toggle('is-up', !below);
    }
    function shown(list, open) {
        triggerOf(list)?.setAttribute('aria-expanded', String(open));
        if (open) place(list); else point = null;
    }
    function close(list) {
        if (!isOpen(list)) return;
        if (canPopover) list.hidePopover();
        else { list.classList.remove('is-open'); shown(list, false); }
    }
    function open(list) {
        document.querySelectorAll(lists).forEach((other) => other !== list && close(other));
        if (canPopover) list.showPopover();
        else { list.classList.add('is-open'); shown(list, true); }
    }

    document.addEventListener('toggle', (event) => {
        if (event.target.matches?.(lists)) shown(event.target, event.newState === 'open');
    }, true);
    document.addEventListener('click', (event) => {
        const inside = event.target.closest(lists);
        // After the item's own handler, so its form or dialog still runs.
        const item = inside && event.target.closest('a, button');
        // An item that asks "Confirm?" in place keeps the menu open for the second press.
        if (item) setTimeout(() => item.dataset.confirmPending || close(inside), 0);
        if (canPopover || inside) return;
        const trigger = event.target.closest('.action-menu-btn');
        const list = trigger?.closest('[data-action-menu]').querySelector(lists);
        document.querySelectorAll(lists).forEach((other) => other !== list && close(other));
        if (list) (isOpen(list) ? close : open)(list);
    });
    document.addEventListener('keydown', (event) => {
        const menu = event.target.closest?.('[data-action-menu]');
        const list = menu?.querySelector(lists);
        if (!list) return;
        if (event.key === 'Escape' && isOpen(list)) {
            close(list);
            triggerOf(list).focus();
            return;
        }
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        if (!isOpen(list)) { if (event.key !== 'ArrowDown') return; open(list); }
        event.preventDefault();
        const items = itemsOf(list), at = items.indexOf(document.activeElement), last = items.length - 1;
        const next = { ArrowDown: at < last ? at + 1 : 0, ArrowUp: at > 0 ? at - 1 : last, Home: 0, End: last }[event.key];
        items[next]?.focus();
    });
    // The menu is pinned to the screen, so it closes when the page moves under it.
    ['scroll', 'resize'].forEach((name) => window.addEventListener(name, (event) => {
        document.querySelectorAll(lists).forEach((list) => { if (!(event.target instanceof Node && list.contains(event.target))) close(list); });
    }, { capture: true, passive: true }));

    // Right-click on a row opens the same menu where the pointer is.
    document.addEventListener('contextmenu', (event) => {
        if (event.shiftKey || event.pointerType === 'touch' || event.target.closest('a, button, input, select, textarea')) return;
        if (String(window.getSelection())) return;
        const list = event.target.closest('tr, [data-menu-row]')?.querySelector(lists);
        if (!list) return;
        event.preventDefault();
        close(list);
        point = { x: event.clientX, y: event.clientY };
        open(list);
    });

    /* ── Tooltips for icon-only controls ── */
    const tip = document.createElement('div');
    tip.className = 'icon-tip';
    tip.setAttribute('aria-hidden', 'true');
    let tipFor = null, wait = 0;
    const hideTip = () => {
        clearTimeout(wait);
        tip.classList.remove('is-on');
        if (tipFor?.dataset.tipTitle) { tipFor.title = tipFor.dataset.tipTitle; delete tipFor.dataset.tipTitle; }
        tipFor = null;
    };
    const showTip = (target, delay) => {
        const control = target.closest?.('button, a, summary');
        if (control === tipFor) return;
        hideTip();
        if (!control || control.offsetWidth > 52 || control.closest(lists) || control.getAttribute('aria-expanded') === 'true') return;
        const text = control.title || control.getAttribute('aria-label');
        if (!text || (!control.querySelector('svg, i') && !control.title)) return;
        tipFor = control;
        if (control.title) { control.dataset.tipTitle = control.title; control.removeAttribute('title'); }
        wait = setTimeout(() => {
            if (!control.isConnected) return;
            tip.textContent = text;
            document.body.append(tip);
            const box = control.getBoundingClientRect(), above = box.top > 44;
            tip.style.left = Math.max(8, Math.min(box.left + (box.width - tip.offsetWidth) / 2, window.innerWidth - tip.offsetWidth - 8)) + 'px';
            tip.style.top = (above ? box.top - tip.offsetHeight - 7 : box.bottom + 7) + 'px';
            tip.classList.add('is-on');
        }, delay);
    };
    if (window.matchMedia('(hover: hover)').matches) document.addEventListener('pointerover', (event) => showTip(event.target, 350));
    document.addEventListener('focusin', (event) => { if (event.target.matches(':focus-visible')) showTip(event.target, 0); });
    ['focusout', 'pointerdown', 'scroll', 'keydown'].forEach((name) => document.addEventListener(name, hideTip, true));

    /* ── Coloured circles: the first one and "+N"; hover, focus or tap lists them all ── */
    const circleRows = '.scal-marks, .tf-cal-mobile-dots, .af-cal-dots, [data-circle-stack]';
    const circlesIn = (row) => [...row.children].filter((circle) => !circle.hidden);
    const countCircles = (row) => {
        const [first, ...rest] = circlesIn(row);
        row.classList.add('circle-stack');
        [...row.children].forEach((circle) => circle.classList.toggle('is-first-circle', circle === first));
        if (rest.length) row.dataset.more = '+' + rest.length;
        else delete row.dataset.more;
    };
    const circleList = document.createElement('div');
    circleList.className = 'icon-tip circle-list';
    circleList.setAttribute('role', 'tooltip');
    let unfolded = null;
    const hideCircles = () => { unfolded = null; circleList.classList.remove('is-on'); circleList.remove(); };
    // Choosing a day scrolls to its details, so an open list stays with its circles until they leave the screen.
    const followCircles = () => {
        if (!unfolded) return;
        if (!unfolded.isConnected) unfolded = document.querySelector('[data-date="' + unfolded.dataset.day + '"] .circle-stack');
        const box = unfolded?.getBoundingClientRect();
        if (!box || box.bottom < 60 || box.top > window.innerHeight - 60) return hideCircles();
        circleList.style.left = Math.max(8, Math.min(box.left + (box.width - circleList.offsetWidth) / 2, window.innerWidth - circleList.offsetWidth - 8)) + 'px';
        circleList.style.top = (box.top > circleList.offsetHeight + 15 ? box.top - circleList.offsetHeight - 7 : box.bottom + 7) + 'px';
    };
    const showCircles = (row) => {
        const circles = row?.dataset.more ? circlesIn(row) : [];
        // On wide calendars the same marks are words, so there is nothing to unfold.
        if (!circles.length || getComputedStyle(row, '::after').content === 'none' || !row.offsetWidth) return hideCircles();
        circleList.replaceChildren(...circles.map((circle) => {
            const line = document.createElement('span'), dot = document.createElement('i'), look = getComputedStyle(circle);
            dot.style.background = look.backgroundColor;
            dot.style.borderRadius = look.borderRadius;
            dot.style.transform = look.transform;
            line.append(dot, circle.dataset.label || circle.textContent.trim());
            return line;
        }));
        row.dataset.day = row.closest('[data-date]')?.dataset.date || '';
        unfolded = row;
        document.body.append(circleList);
        followCircles();
        circleList.classList.add('is-on');
    };
    document.addEventListener('pointerover', (event) => { if (event.pointerType === 'mouse') showCircles(event.target.closest?.('.circle-stack')); });
    // First in line: choosing the day redraws the calendar right after.
    document.addEventListener('click', (event) => { const row = event.target.closest?.('.circle-stack'); if (row) showCircles(row); }, true);
    document.addEventListener('focusin', (event) => { if (event.target.matches(':focus-visible')) showCircles(event.target.querySelector('.circle-stack')); });
    ['focusout', 'pointerdown', 'keydown'].forEach((name) => document.addEventListener(name, hideCircles, true));
    document.addEventListener('scroll', followCircles, true);

    /* ── Phone filters: search stays, the rest opens from one button ── */
    const start = (run) => (document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', run) : run());
    // A row of tabs that scrolls sideways starts with the open tab in view.
    start(() => document.querySelectorAll('.tc-tab-nav, .sf-filter-pills, .pf-filter-pills, .teacher-report-navigation').forEach((row) => {
        const open = row.querySelector('.active, [aria-current]');
        if (open && row.scrollWidth > row.clientWidth) row.scrollLeft += open.getBoundingClientRect().left - row.getBoundingClientRect().left - 12;
    }));
    start(() => document.querySelectorAll('[data-circle-rows]').forEach((area) => {
        const recount = () => area.querySelectorAll(circleRows).forEach(countCircles);
        recount();
        new MutationObserver(recount).observe(area, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
    }));
    start(() => document.querySelectorAll('[data-compact-filters]').forEach((bar) => {
        // Everything but the search box moves behind the button.
        const extra = [...bar.children].filter((field) => field.type !== 'hidden' && !field.matches('.is-search') && !field.querySelector('input[type="search"], input[type="text"]'));
        // A lone Search button is no filter.
        if (!extra.some((field) => field.matches('select, input') || field.querySelector('select, input'))) return;
        const used = extra.filter((field) => [...field.querySelectorAll('select, input')].some((control) => new URLSearchParams(location.search).get(control.name))).length;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'filter-toggle';
        button.textContent = used ? `Filters (${used})` : 'Filters';
        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', () => button.setAttribute('aria-expanded', String(bar.classList.toggle('is-open'))));
        extra.forEach((field) => field.classList.add('is-extra'));
        extra[0].before(button);
        bar.classList.add('has-filter-toggle');
        // On computers, three or more filters beside a search box wait behind the button until one is used.
        const choices = extra.filter((field) => field.matches('select, input') || field.querySelector('select, input'));
        const search = bar.querySelector('.is-search, input[type="search"], input[name="search"], input[name="q"]');
        if (choices.length >= 3 && search) {
            bar.classList.add('is-many');
            const wide = matchMedia('(min-width: 768px)').matches;
            if (wide) button.textContent = `More ${button.textContent.toLowerCase()}`; // The form's own button already says Filter.
            if (used && wide) button.click();
        }
    }));
    // Lists marked data-show-first="3" show that many rows. Rows matching data-show-always, such as ones that need action, never hide.
    start(() => document.querySelectorAll('[data-show-first]').forEach((list) => {
        const always = list.dataset.showAlways;
        const extra = [...list.children].slice(Number(list.dataset.showFirst)).filter((row) => !(always && row.matches(always)));
        if (!extra.length) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'more-toggle';
        const set = (open) => {
            extra.forEach((row) => row.classList.toggle('is-beyond', !open));
            button.setAttribute('aria-expanded', String(open));
            button.textContent = open ? 'Show fewer' : `Show ${extra.length} more`;
        };
        button.addEventListener('click', () => set(button.getAttribute('aria-expanded') !== 'true'));
        set(false);
        list.after(button);
    }));
    // A field the browser rejects must be visible, or the form seems to do nothing.
    document.addEventListener('invalid', (event) => {
        for (let box = event.target.closest('details:not([open])'); box; box = box.parentElement?.closest('details:not([open])')) box.open = true;
    }, true);
})();
