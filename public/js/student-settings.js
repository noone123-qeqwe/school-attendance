/**
 * Student Settings Navigation — Desktop Single-Column & Mobile iOS-Style Grouped Hub Drill-Down
 */
(function () {
    'use strict';

    const root = document.querySelector('[data-student-settings]');
    if (!root) return;

    const validPages = ['family', 'credentials', 'biometrics', 'device', 'recovery', 'preferences'];
    const firstPage = 'credentials';
    const aliases = {
        security: 'credentials',
        'security-all': 'credentials',
        'security-credentials': 'credentials',
        'change-email': 'credentials',
        'change-password': 'credentials',
        'change-phone': 'credentials',
        passkeys: 'biometrics',
        fingerprint: 'biometrics',
        face: 'biometrics',
        'security-biometrics': 'biometrics',
        'security-device': 'device',
        'security-recovery': 'recovery',
    };

    const returnKey = 'student_settings_return_' + root.dataset.studentSettings;
    const isMobile = () => window.matchMedia('(max-width: 767.98px)').matches;
    let started = false;
    const mobileBackBtn = document.getElementById('sfMobileSettingsBackBtn');

    function setMobileView(view) {
        root.dataset.mobileView = view;
        if (mobileBackBtn) mobileBackBtn.hidden = view !== 'detail';
    }

    function focusMobilePageHeading() {
        const heading = root.querySelector('.sf-settings-panel.active .sf-settings-head :is(h1, h2)');
        if (!heading) return;
        heading.setAttribute('tabindex', '-1');
        heading.focus({ preventScroll: true });
    }

    window.studentSettingsRememberReturn = function () {
        try {
            sessionStorage.setItem(returnKey, root.dataset.studentView || firstPage);
        } catch (e) {}
    };

    function navigate(requested, options = {}) {
        let page = aliases[requested] || requested;
        if (!validPages.includes(page)) page = firstPage;

        root.dataset.studentView = page;

        // Update desktop sidebar & mobile triggers active state
        document.querySelectorAll('[data-settings-page]').forEach((btn) => {
            const match = btn.dataset.settingsPage === page;
            btn.classList.toggle('active', match);
            if (match) btn.setAttribute('aria-current', 'page');
            else btn.removeAttribute('aria-current');
        });

        // Show active panel
        root.querySelectorAll('.sf-settings-panel').forEach((panel) => {
            const match = panel.dataset.panelKey === page || panel.id === 'tab-' + page;
            panel.classList.toggle('active', match);
        });

        // Mobile drill-down into detail view when explicitly navigated or deep-linked
        if (options.openDetail !== false && (options.fromClick || options.fromHash || options.fromFeedback)) {
            setMobileView('detail');
        }

        if (page === 'device' && typeof window.checkDeviceBindingStatus === 'function') {
            window.checkDeviceBindingStatus();
        }

        if (options.push || (started && !options.fromHistory)) {
            try {
                history.replaceState(null, '', '#tab-' + page);
            } catch (e) {}
        }

        if (options.scrollTop) {
            const mainEl = document.getElementById('mainContent');
            if (mainEl && typeof mainEl.scrollTo === 'function') {
                mainEl.scrollTo({ top: 0, behavior: 'auto' });
            }
            window.scrollTo({ top: 0, behavior: 'auto' });
        }

        if (isMobile() && root.dataset.mobileView === 'detail'
            && (options.fromClick || options.fromHash || options.fromHistory)) {
            focusMobilePageHeading();
        }

        started = true;
        return page;
    }

    window.studentSettingsNavigate = navigate;

    // Sidebar and Mobile Hub item clicks
    document.addEventListener('click', (event) => {
        const navBtn = event.target.closest('[data-settings-page]');
        if (!navBtn) return;
        event.preventDefault();
        navigate(navBtn.dataset.settingsPage, { push: true, fromClick: true, scrollTop: true });
    });

    // Mobile "Back to Settings" button
    if (mobileBackBtn) {
        mobileBackBtn.addEventListener('click', () => {
            setMobileView('hub');
            try {
                history.replaceState(null, '', window.location.pathname + window.location.search);
            } catch (e) {}
            const mainEl = document.getElementById('mainContent');
            if (mainEl && typeof mainEl.scrollTo === 'function') {
                mainEl.scrollTo({ top: 0, behavior: 'auto' });
            }
            window.scrollTo({ top: 0, behavior: 'auto' });
            root.querySelector('.sf-mobile-settings-hub [data-settings-page="' + root.dataset.studentView + '"]')
                ?.focus({ preventScroll: true });
        });
    }

    // Remember active section & guard against double-submits across form POST redirects
    root.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement && event.target.checkValidity()) {
            window.studentSettingsRememberReturn();
            const submitBtn = event.target.querySelector('button[type="submit"]');
            if (submitBtn && !submitBtn.disabled) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Saving…';
            }
        }
    });

    function syncFromHash() {
        const raw = location.hash.replace(/^#(?:tab-)?/, '');
        if (raw === 'profile') {
            // Old links to the profile details, which now live on their own page.
            location.replace(root.dataset.profileUrl);
        } else if (raw) {
            navigate(raw, { fromHistory: true, fromHash: true });
        } else if (isMobile()) {
            setMobileView('hub');
        }
    }

    window.addEventListener('hashchange', syncFromHash);
    window.addEventListener('popstate', syncFromHash);

    document.addEventListener('DOMContentLoaded', () => {
        let returned = null;
        try {
            returned = sessionStorage.getItem(returnKey);
            sessionStorage.removeItem(returnKey);
        } catch (e) {}

        if (root.dataset.settingsFeedback === 'true') {
            const dest = ['settingsPhoneError', 'settingsEmailError', 'settingsPasswordError'].some((key) => root.dataset[key] === 'true')
                ? 'credentials'
                : (returned || firstPage);
            navigate(dest, { fromFeedback: true });

            if (root.dataset.settingsEmailError === 'true' && root.dataset.settingsEmailAddressError !== 'true') {
                const s1 = document.getElementById('emailStep1');
                const s2 = document.getElementById('emailStep2');
                if (s1 && s2) { s1.style.display = 'none'; s2.style.display = 'block'; }
            }
            if (root.dataset.settingsPasswordError === 'true') {
                const p1 = document.getElementById('otpStep1');
                const p2 = document.getElementById('otpStep2');
                if (p1 && p2) { p1.style.display = 'none'; p2.style.display = 'block'; }
            }
        } else if (location.hash) {
            syncFromHash();
        } else {
            navigate(firstPage, { openDetail: false });
            if (isMobile()) {
                setMobileView('hub');
            }
        }
    }, { once: true });
})();
