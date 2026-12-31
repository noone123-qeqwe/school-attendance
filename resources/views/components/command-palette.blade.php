{{-- Search window (Ctrl K): a search box and a short list of pages. --}}
<div class="cmd-palette-overlay" id="cmdPaletteOverlay" role="dialog" aria-modal="true" aria-label="Search">
    <div class="cmd-palette" id="cmdPalette">
        {{-- Mobile drag handle / grabber --}}
        <div class="cmd-palette-grabber d-md-none" id="cmdPaletteGrabber"></div>

        {{-- Top Search Bar --}}
        <div class="cmd-palette-header">
            <div class="cmd-palette-search-box">
                <i class="bi bi-search cmd-palette-search-icon" aria-hidden="true"></i>
                <input type="text" class="cmd-palette-input" id="cmdPaletteInput"
                       placeholder="Search pages…"
                       autocomplete="off" spellcheck="false"
                       aria-label="Search pages and actions">
                <button type="button" class="cmd-palette-clear-btn" id="cmdPaletteClearBtn" style="display:none;" title="Clear search" aria-label="Clear search">
                    <i class="bi bi-x-circle-fill" aria-hidden="true"></i>
                </button>
            </div>
            <kbd class="cmd-palette-kbd d-none d-md-inline-flex" title="Press Escape to close">ESC</kbd>
            <button type="button" class="cmd-palette-close-btn" id="cmdPaletteCloseBtn" aria-label="Close search" title="Close (ESC)">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>

        {{-- Palette Body --}}
        <div class="cmd-palette-body" id="cmdPaletteBody">
            <span id="cmdPaletteLiveStatus" class="cmd-sr-only" role="status" aria-live="polite" aria-atomic="true"></span>

            <div class="cmd-palette-group" id="cmdPaletteMainGroup">
                <div class="cmd-palette-group-label" id="cmdPaletteGroupLabel">Pages</div>
                <div id="cmdPaletteItems" class="cmd-palette-items-list"></div>
            </div>

            <div class="cmd-palette-empty" id="cmdPaletteEmpty" style="display:none;">
                <div class="cmd-empty-title" id="cmdEmptyTitle">No page found</div>
                <div class="cmd-empty-desc">Try a shorter word, like “class” or “report”.</div>
                <div class="cmd-empty-actions" id="cmdEmptyActions">
                    <button type="button" class="cmd-empty-reset-btn" id="cmdEmptyClearBtn">Clear search</button>
                </div>
            </div>
        </div>

        {{-- Desktop Footer --}}
        <div class="cmd-palette-footer d-none d-md-flex">
            <div class="cmd-palette-footer-hints">
                <span><kbd>↑</kbd><kbd>↓</kbd> Navigate</span>
                <span><kbd>↵</kbd> Select</span>
                <span><kbd>ESC</kbd> Close</span>
            </div>
        </div>
    </div>
</div>

<script nonce="{{ csp_nonce() }}">
(function() {
    'use strict';

    // ── Role-aware Navigation & Actions ──
    var navItems = [];

    @auth
        @if(Auth::user()->isAdmin())
            navItems = @json(\App\Support\AdminNavigation::searchItems(Auth::user()));
        @elseif(Auth::user()->isTeacher())
            navItems = [
                { id: 'dashboard', label: 'Dashboard', hint: 'Teacher command canvas & live classes', icon: 'bi-grid-fill', color: '#ffd166', bg: 'rgba(255, 209, 102, 0.12)', category: 'navigation', badge: 'Home', url: '{{ route("teacher.dashboard") }}' },
                { id: 'qr', label: 'Live QR Attendance', hint: 'Choose a class & open attendance QR', icon: 'bi-qr-code-scan', color: '#34d399', bg: 'rgba(52, 211, 153, 0.12)', category: 'action', badge: 'Live', url: '{{ route("teacher.classroom.index", ["task" => "attendance"]) }}' },
                { id: 'classroom', label: 'My Classes', hint: 'Classes, student lists, attendance records & sessions', icon: 'bi-journal-bookmark-fill', color: '#38bdf8', bg: 'rgba(56, 189, 248, 0.12)', category: 'academic', badge: 'Classes', url: '{{ route("teacher.classroom.index") }}' },
                { id: 'attendance', label: 'Class Attendance Records', hint: 'Choose a class to manage attendance records', icon: 'bi-clipboard-check-fill', color: '#fde68a', bg: 'rgba(253, 230, 138, 0.12)', category: 'academic', badge: 'Records', url: '{{ route("teacher.classroom.index", ["task" => "records"]) }}' },
                { id: 'excuses', label: 'Excuse Reviews', hint: 'Review submitted student excuses', icon: 'bi-file-earmark-text-fill', color: '#f59e0b', bg: 'rgba(245, 158, 11, 0.12)', category: 'action', badge: 'Reviews', url: '{{ route("teacher.excuse.reviews") }}' },
                { id: 'corrections', label: 'Correction Requests', hint: 'Review student attendance adjustments', icon: 'bi-pencil-square', color: '#fb923c', bg: 'rgba(251, 146, 60, 0.12)', category: 'action', badge: 'Adjustments', url: '{{ route("teacher.corrections") }}' },
                { id: 'absent', label: 'Absent Report', hint: 'Review missed classes and send warnings', icon: 'bi-person-x-fill', color: '#f87171', bg: 'rgba(248, 113, 113, 0.12)', category: 'academic', badge: 'Report', url: '{{ route("teacher.absent") }}' },
                { id: 'students', label: 'Students', hint: 'Browse enrolled student profiles & notes', icon: 'bi-people-fill', color: '#60a5fa', bg: 'rgba(96, 165, 250, 0.12)', category: 'academic', badge: 'Directory', url: '{{ route("teacher.students") }}' },
                { id: 'reports', label: 'Attendance Reports', hint: 'Generate PDF, CSV & Excel exports', icon: 'bi-graph-up-arrow', color: '#2dd4bf', bg: 'rgba(45, 212, 191, 0.12)', category: 'academic', badge: 'Analytics', url: '{{ route("teacher.reports") }}' },
                { id: 'calendar', label: 'School Calendar', hint: 'Academic holidays, exams & events', icon: 'bi-calendar-event-fill', color: '#4ade80', bg: 'rgba(74, 222, 128, 0.12)', category: 'navigation', badge: 'Calendar', url: '{{ route("teacher.calendar") }}' },
                { id: 'my-excuses', label: 'My Excuses', hint: 'Submit or track teacher excuses', icon: 'bi-file-earmark-person-fill', color: '#a78bfa', bg: 'rgba(167, 139, 250, 0.12)', category: 'navigation', badge: 'Excuses', url: '{{ route("teacher.excuses") }}' },
                { id: 'notifications', label: 'Notifications', hint: 'Alerts and system updates', icon: 'bi-bell-fill', color: '#fb7185', bg: 'rgba(251, 113, 133, 0.12)', category: 'navigation', badge: 'Alerts', url: '{{ route("teacher.notifications") }}' },
                { id: 'profile', label: 'My Profile', hint: 'Account credentials, passkeys & settings', icon: 'bi-person-circle', color: '#cbd5e1', bg: 'rgba(203, 213, 225, 0.12)', category: 'system', badge: 'Account', url: '{{ route("teacher.profile") }}' }
            ];
        @elseif(Auth::user()->role === 'parent')
            @php
                $parentPaletteChildId = request('child_id') ?: session(\App\Support\ParentNavigation::selectionKey(Auth::user()));
            @endphp
            navItems = @json(\App\Support\ParentNavigation::searchItems($parentPaletteChildId ? (int) $parentPaletteChildId : null));
        @else
            navItems = [
                { id: 'dashboard', label: 'Dashboard', hint: 'Student home & daily overview', icon: 'bi-grid-fill', color: '#D4AF37', bg: 'transparent', category: 'navigation', badge: 'Home', url: '{{ route("home") }}' },
                { id: 'code', label: 'Enter check-in code', hint: 'Type the 6-digit code or scan the QR code', icon: 'bi-qr-code-scan', color: '#4ADE80', bg: 'transparent', category: 'action', badge: 'Check-in', action: 'openScanner', url: '{{ route("mobile.scan", ["open_code" => 1]) }}' },
                { id: 'classes', label: 'My Classes', hint: 'Enrolled classes, teachers & rooms', icon: 'bi-folder-fill', color: '#7DD3FC', bg: 'transparent', category: 'academic', badge: 'Classes', url: '{{ route("student.classes") }}' },
                { id: 'schedule', label: 'My Schedule', hint: 'Weekly timetable & scheduled classes', icon: 'bi-calendar-week-fill', color: '#D4AF37', bg: 'transparent', category: 'academic', badge: 'Schedule', url: '{{ route("student.schedule") }}' },
                { id: 'calendar', label: 'Attendance & School Calendar', hint: 'Detailed attendance records, clock-in history, school events, and holidays', icon: 'bi-calendar-check-fill', color: '#FBBF24', bg: 'transparent', category: 'academic', badge: 'Calendar', url: '{{ route("student.calendar") }}' },
                { id: 'excuses', label: 'Excuses', hint: 'Submit absence excuse & check status', icon: 'bi-file-earmark-medical-fill', color: '#FBBF24', bg: 'transparent', category: 'action', badge: 'Excuses', url: '{{ route("excuses") }}' },
                { id: 'notifications', label: 'Notifications', hint: 'Class announcements & attendance warnings', icon: 'bi-bell-fill', color: '#F87171', bg: 'transparent', category: 'navigation', badge: 'Alerts', url: '{{ route("notifications") }}' },
                { id: 'settings', label: 'Settings', hint: 'Account preferences, security & profile', icon: 'bi-gear-fill', color: '#ACA099', bg: 'transparent', category: 'system', badge: 'Account', url: '{{ route("settings") }}' }
            ];
        @endif
    @endauth

    var overlay = document.getElementById('cmdPaletteOverlay');
    var palette = document.getElementById('cmdPalette');
    var input = document.getElementById('cmdPaletteInput');
    var clearBtn = document.getElementById('cmdPaletteClearBtn');
    var closeBtn = document.getElementById('cmdPaletteCloseBtn');
    var grabber = document.getElementById('cmdPaletteGrabber');
    var bodyEl = document.getElementById('cmdPaletteBody');
    var itemsContainer = document.getElementById('cmdPaletteItems');
    var mainGroup = document.getElementById('cmdPaletteMainGroup');
    var groupLabel = document.getElementById('cmdPaletteGroupLabel');
    var liveStatus = document.getElementById('cmdPaletteLiveStatus');
    var emptyState = document.getElementById('cmdPaletteEmpty');
    var emptyTitle = document.getElementById('cmdEmptyTitle');
    var emptyClearBtn = document.getElementById('cmdEmptyClearBtn');
    var activeIndex = -1;
    var viewportRaf = null;
    var viewportListenersAttached = false;
    var SHORT_LIST = 6;

    function showCount(query, count) {
        if (groupLabel) groupLabel.textContent = query ? 'Results' : 'Pages';
        if (mainGroup) mainGroup.style.display = count === 0 ? 'none' : '';
        if (emptyState) emptyState.style.display = count === 0 ? 'flex' : 'none';
        if (emptyTitle && count === 0) emptyTitle.textContent = 'No page found for "' + query + '"';
        if (liveStatus) {
            liveStatus.textContent = !query ? '' : (count === 0 ? 'No page found' : count + (count === 1 ? ' result' : ' results'));
        }
    }

    function syncViewportMetrics() {
        if (!overlay.classList.contains('active')) return;
        var vv = window.visualViewport;
        if (!vv) {
            overlay.style.removeProperty('--cmd-vv-height');
            overlay.style.removeProperty('--cmd-vv-top');
            overlay.style.removeProperty('--cmd-bottom-inset');
            return;
        }
        var vvHeight = Math.max(240, Math.round(vv.height));
        var vvTop = Math.max(0, Math.round(vv.offsetTop));
        var layoutHeight = window.innerHeight || document.documentElement.clientHeight || vvHeight;
        var keyboardOpen = (layoutHeight - vvHeight) > 120;
        overlay.style.setProperty('--cmd-vv-height', vvHeight + 'px');
        overlay.style.setProperty('--cmd-vv-top', (keyboardOpen ? vvTop : 0) + 'px');
        overlay.style.setProperty('--cmd-bottom-inset', keyboardOpen ? '8px' : 'max(12px, var(--sab, env(safe-area-inset-bottom, 12px)))');
        document.body.classList.toggle('keyboard-open', keyboardOpen);
    }

    function scheduleViewportSync() {
        if (viewportRaf) return;
        viewportRaf = window.requestAnimationFrame(function() {
            viewportRaf = null;
            syncViewportMetrics();
        });
    }

    function attachViewportListeners() {
        // In the portal, CSS follows the shared viewport and keyboard state.
        // Keep standalone embeds working when the shell script is absent.
        if (window.__ocViewportLock) return;
        syncViewportMetrics();
        if (viewportListenersAttached) return;
        viewportListenersAttached = true;
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', scheduleViewportSync);
            window.visualViewport.addEventListener('scroll', scheduleViewportSync);
        }
        window.addEventListener('resize', scheduleViewportSync);
    }

    function detachViewportListeners() {
        if (viewportRaf) {
            window.cancelAnimationFrame(viewportRaf);
            viewportRaf = null;
        }
        if (viewportListenersAttached) {
            viewportListenersAttached = false;
            if (window.visualViewport) {
                window.visualViewport.removeEventListener('resize', scheduleViewportSync);
                window.visualViewport.removeEventListener('scroll', scheduleViewportSync);
            }
            window.removeEventListener('resize', scheduleViewportSync);
        }
        overlay.style.removeProperty('--cmd-vv-height');
        overlay.style.removeProperty('--cmd-vv-top');
        overlay.style.removeProperty('--cmd-bottom-inset');
        if (!window.__ocViewportLock) document.body.classList.remove('keyboard-open');
    }

    function safePaletteUrl(raw) {
        var url = String(raw || '').trim();
        if (!url) return '#';
        if (url.startsWith('/') && !url.startsWith('//')) return url;
        if (/^https?:\/\//i.test(url)) return url;
        return '#';
    }

    function safeIconClass(raw) {
        var icon = String(raw || '').trim();
        return /^bi-[a-z0-9-]+$/i.test(icon) ? icon : 'bi-compass';
    }

    function safeCssColor(raw, fallback) {
        var val = String(raw || '').trim();
        if (val === 'transparent') return 'transparent';
        if (/^#[0-9a-f]{3,8}$/i.test(val)) return val;
        if (/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i.test(val)) return val;
        return fallback;
    }

    // Render items with highlight
    function renderItems(items, container, query) {
        container.innerHTML = '';

        items.forEach(function(item, i) {
            var a = document.createElement('a');
            a.href = safePaletteUrl(item.url);
            a.className = 'cmd-palette-item';
            a.setAttribute('data-index', i);

            var labelHtml = query ? highlightMatch(item.label, query) : escapeHtml(item.label);
            var hintHtml = query ? highlightMatch(item.hint, query) : escapeHtml(item.hint);
            var itemColor = safeCssColor(item.color, '#ffd166');
            var itemBg = safeCssColor(item.bg, 'rgba(255, 209, 102, 0.12)');
            var borderColor = /^#[0-9a-f]{6}$/i.test(itemColor) ? (itemColor + '33') : 'rgba(255, 209, 102, 0.2)';

            a.innerHTML = `
                <div class="cmd-palette-item-icon" style="background:${itemBg}; color:${itemColor}; border-color:${borderColor};">
                    <i class="bi ${safeIconClass(item.icon)}"></i>
                </div>
                <div class="cmd-palette-item-text">
                    <div class="cmd-palette-item-label">${labelHtml}</div>
                    ${item.hint && item.hint !== item.label ? `<div class="cmd-palette-item-hint">${hintHtml}</div>` : ''}
                </div>
                <i class="bi bi-arrow-right-short cmd-palette-item-arrow"></i>
            `;

            a.addEventListener('click', function(e) {
                if (item.action === 'openScanner' && typeof window.openStudentScanner === 'function') {
                    e.preventDefault();
                    closePalette();
                    window.openStudentScanner('code');
                    return;
                }
                saveRecent(item);
                if (window.triggerHaptic) window.triggerHaptic('light');
            });

            container.appendChild(a);
        });
    }

    // Highlighting matching characters with gold pill mark
    function highlightMatch(text, query) {
        if (!query) return escapeHtml(text);
        var escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        var regex = new RegExp('(' + escaped + ')', 'gi');
        return escapeHtml(text).replace(regex, '<mark style="background:rgba(255,209,102,0.25);color:#ffd166;font-weight:800;border-radius:4px;">$1</mark>');
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Fuzzy search scoring
    function fuzzyScore(text, query) {
        text = text.toLowerCase();
        query = query.toLowerCase();
        if (text.includes(query)) return 100 + (text.startsWith(query) ? 50 : 0);

        var score = 0;
        var index = 0;
        for (var i = 0; i < query.length; i++) {
            var charIndex = text.indexOf(query[i], index);
            if (charIndex === -1) return 0;
            score += 1 / (charIndex - index + 1);
            index = charIndex + 1;
        }
        return score;
    }

    // Before typing: the last pages opened, then the main pages. After that, whatever matches.
    function filterItems(query) {
        var q = (query || '').trim();

        if (clearBtn) {
            clearBtn.style.display = q.length > 0 ? 'flex' : 'none';
        }

        if (!q) {
            var list = shortList();
            renderItems(list, itemsContainer);
            showCount('', list.length);
            activeIndex = -1;
            updateActive();
            return;
        }

        // Score and sort items
        var scored = navItems.map(function(item) {
            var labelScore = fuzzyScore(item.label, q);
            var hintScore = fuzzyScore(item.hint, q);
            var badgeScore = item.badge ? fuzzyScore(item.badge, q) : 0;
            // Other words people may type, such as "subject" for a class.
            var wordScore = item.keywords ? fuzzyScore(item.keywords, q) : 0;
            var maxScore = Math.max(labelScore, hintScore, badgeScore, wordScore);
            return { item: item, score: maxScore };
        }).filter(function(obj) {
            return obj.score > 0;
        }).sort(function(a, b) {
            return b.score - a.score;
        });

        var filtered = scored.map(function(obj) { return obj.item; });

        renderItems(filtered, itemsContainer, q);
        showCount(q, filtered.length);
        activeIndex = -1;
        updateActive();
    }

    if (emptyClearBtn) {
        emptyClearBtn.addEventListener('click', function() {
            input.value = '';
            if (bodyEl) bodyEl.scrollTop = 0;
            filterItems('');
            input.focus({ preventScroll: true });
        });
    }

    // Pages opened from here before. Only pages this account still has are listed.
    function getRecent() {
        try {
            var saved = JSON.parse(localStorage.getItem('cmdPaletteRecent_v2') || '[]');
            return Array.isArray(saved) ? saved : [];
        } catch(e) { return []; }
    }

    function saveRecent(item) {
        var recent = getRecent().filter(function(r) { return r && r.url !== item.url; });
        recent.unshift({ url: item.url });
        try {
            localStorage.setItem('cmdPaletteRecent_v2', JSON.stringify(recent.slice(0, SHORT_LIST)));
        } catch(e) {}
    }

    function shortList() {
        var recent = getRecent().map(function(r) {
            return navItems.find(function(item) { return r && item.url === r.url; });
        }).filter(Boolean).slice(0, 3);
        var rest = navItems.filter(function(item) { return recent.indexOf(item) === -1; });
        return recent.concat(rest).slice(0, SHORT_LIST);
    }

    // Keyboard navigation
    function getAllItems() {
        return overlay.querySelectorAll('.cmd-palette-items-list .cmd-palette-item');
    }

    function updateActive() {
        var items = getAllItems();
        items.forEach(function(el, i) {
            el.classList.toggle('active', i === activeIndex);
        });
        if (items[activeIndex]) {
            items[activeIndex].scrollIntoView({ block: 'nearest' });
        }
    }

    // Open / Close actions (0ms instant for keyboard shortcuts; smooth for touch/pointer)
    function openPalette(triggerSource) {
        var isKeyboard = triggerSource === 'keyboard';
        if (isKeyboard) {
            overlay.setAttribute('data-instant', 'true');
        } else {
            overlay.removeAttribute('data-instant');
        }
        overlay.classList.add('active');
        document.body.classList.add('cmd-palette-open');
        document.documentElement.style.overflow = 'hidden';
        document.body.style.overflow = 'hidden';
        input.value = '';
        if (bodyEl) bodyEl.scrollTop = 0;
        filterItems('');
        activeIndex = -1;
        attachViewportListeners();
        if (!isKeyboard && window.triggerHaptic) window.triggerHaptic('medium');
        if (isKeyboard) {
            input.focus({ preventScroll: true });
        } else {
            setTimeout(function() { input.focus({ preventScroll: true }); }, 40);
        }
    }

    function closePalette(triggerSource) {
        if (triggerSource === 'keyboard') {
            overlay.setAttribute('data-instant', 'true');
        } else {
            overlay.removeAttribute('data-instant');
        }
        overlay.classList.remove('active');
        document.body.classList.remove('cmd-palette-open');
        document.documentElement.style.overflow = '';
        document.body.style.overflow = '';
        detachViewportListeners();
        activeIndex = -1;
    }

    // Event listeners
    if (clearBtn) {
        clearBtn.addEventListener('click', function() {
            input.value = '';
            if (bodyEl) bodyEl.scrollTop = 0;
            filterItems('');
            input.focus({ preventScroll: true });
        });
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            closePalette();
        });
    }

    if (grabber) {
        grabber.addEventListener('click', function() {
            closePalette();
        });
    }

    input.addEventListener('input', function() {
        if (bodyEl) bodyEl.scrollTop = 0;
        filterItems(this.value);
    });

    overlay.addEventListener('click', function(e) {
        if (e.target === overlay) closePalette();
    });

    document.addEventListener('keydown', function(e) {
        // Cmd+K or Ctrl+K shortcut (Raycast 0ms instant toggle)
        if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            if (overlay.classList.contains('active')) {
                closePalette('keyboard');
            } else {
                openPalette('keyboard');
            }
            return;
        }

        if (!overlay.classList.contains('active')) return;

        if (e.key === 'Escape') {
            e.preventDefault();
            closePalette('keyboard');
        } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            var items = getAllItems();
            activeIndex = Math.min(activeIndex + 1, items.length - 1);
            updateActive();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIndex = Math.max(activeIndex - 1, -1);
            updateActive();
        } else if (e.key === 'Enter') {
            e.preventDefault();
            var all = getAllItems();
            if (all[activeIndex]) {
                all[activeIndex].click();
            } else if (all[0]) {
                all[0].click();
            }
        }
    });

    // Wire universal search bars to trigger command palette
    var saasSearch = document.querySelector('.saas-search-input:not(#studentSearchInput)');
    if (saasSearch) {
        saasSearch.addEventListener('focus', function(e) {
            var isInForm = e.target.closest('form');
            if (!isInForm) {
                e.target.blur();
                openPalette();
            }
        });
    }

    // Expose globally
    window.openCommandPalette = openPalette;
    window.closeCommandPalette = closePalette;
})();
</script>
