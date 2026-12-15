(() => {
    const tabList = document.querySelector('[data-cal-workspace-tabs]');
    if (!tabList) return;

    const tabs = Array.from(tabList.querySelectorAll('[data-cal-workspace-tab]'));
    if (tabs.length === 0) return;

    const panels = new Map(tabs.map((tab) => [
        tab.dataset.calWorkspaceTab,
        document.getElementById(tab.getAttribute('aria-controls')),
    ]));

    const requestedTab = window.location.hash === '#attendance-records'
        ? 'records'
        : tabList.dataset.initialTab;
    let selectedTab = tabs.some((tab) => tab.dataset.calWorkspaceTab === requestedTab)
        ? requestedTab
        : tabs[0].dataset.calWorkspaceTab;

    function sync() {
        const isStacked = window.matchMedia('(max-width: 1120px)').matches;

        tabs.forEach((tab) => {
            const active = tab.dataset.calWorkspaceTab === selectedTab;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.setAttribute('tabindex', active ? '0' : '-1');

            const panel = panels.get(tab.dataset.calWorkspaceTab);
            if (panel) panel.hidden = isStacked && !active;
        });
    }

    function activate(tab, moveFocus = false) {
        if (!tab || !tabs.includes(tab)) return;

        selectedTab = tab.dataset.calWorkspaceTab;
        sync();
        if (moveFocus) tab.focus();
    }

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', (event) => {
            const index = tabs.indexOf(tab);
            let nextTab = null;

            if (event.key === 'ArrowRight') nextTab = tabs[(index + 1) % tabs.length];
            else if (event.key === 'ArrowLeft') nextTab = tabs[(index - 1 + tabs.length) % tabs.length];
            else if (event.key === 'Home') nextTab = tabs[0];
            else if (event.key === 'End') nextTab = tabs[tabs.length - 1];
            else return;

            event.preventDefault();
            activate(nextTab, true);
        });
    });

    window.addEventListener('resize', sync);
    sync();
})();
