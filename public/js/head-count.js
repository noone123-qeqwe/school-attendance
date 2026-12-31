/**
 * Head count: the teacher types how many students are in the room and sees if the app has more or fewer.
 * A code can be sent to a friend outside, but a friend outside is not seen in the room.
 */
(function (global) {
    'use strict';

    const FIRST_NAMES = 5;
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
    const people = (n) => `${n} student${n === 1 ? '' : 's'}`;

    /** Allowed to leave or escaped: checked in, but not in the room anymore. */
    const hasLeft = (student) => student.is_checked_in && (student.released || student.raw_status === 'Escaped');
    const isInRoom = (student) => student.is_checked_in && !hasLeft(student);

    /** Just marked "Not here", and the list from the server does not show it yet. */
    const isLeavingList = (state, student) => Boolean(state.out[student.id]) && !state.out[student.id].gone;

    function newState(counted, students) {
        return { counted, known: students.filter(isInRoom).map((s) => s.id), added: [], here: [], out: {}, inRoom: students.filter(isInRoom).length };
    }

    /** Takes in what changed since the count. A student the teacher marks later was seen by the teacher, so the count grows with them. */
    function follow(state, students) {
        const next = { ...state, added: [...state.added] };
        let inRoom = state.inRoom;
        students.filter(isInRoom).forEach((s) => {
            if (state.known.includes(s.id) || next.added.includes(s.id) || state.out[s.id] || s.verification_method !== 'manual') return;
            if (inRoom >= expected(next, students)) next.added.push(s.id);
            else inRoom++;
        });
        next.out = Object.fromEntries(Object.entries(state.out).map(([id, was]) =>
            [id, was.gone || !students.some((s) => s.id === Number(id) && s.is_checked_in) ? { ...was, gone: true } : was]));
        next.inRoom = students.filter(isInRoom).length;
        return next;
    }

    function expected(state, students) {
        const left = students.filter((s) => hasLeft(s) && (state.known.includes(s.id) || state.added.includes(s.id))).length;
        return state.counted + state.added.length - left;
    }

    /** Why a name is worth calling first. Never a judgment: phones are wrong too. */
    function reason(state, student) {
        if (state.out[student.id]) return [5, 'Checked in again'];
        if (!state.known.includes(student.id) && student.verification_method !== 'manual') return [4, 'After your count'];
        if (student.location_warning) return [3.5, 'Check location'];
        if (student.status === 'Outside Area') return [3, 'Phone is outside'];
        if (student.needs_check) return [2, 'Phone not confirmed'];
        if (student.fingerprint_only) return [1.5, 'Fingerprint only'];
        return student.verification_method === 'manual' ? [0, 'Marked by you'] : [1, ''];
    }

    function namesToCall(state, students) {
        return students.filter((s) => isInRoom(s) && !isLeavingList(state, s) && !state.here.includes(s.id) && !state.added.includes(s.id))
            .map((student) => { const [rank, why] = reason(state, student); return { student, rank, why }; })
            .sort((a, b) => b.rank - a.rank || (parseFloat(b.student.distance) || 0) - (parseFloat(a.student.distance) || 0)
                || b.student.checked_in_at - a.student.checked_in_at || a.student.name.localeCompare(b.student.name));
    }

    class HeadCount {
        /** @param options.mark (studentId, status) => Promise<boolean> */
        constructor(root, options) {
            this.root = root;
            this.mark = options.mark;
            this.storage = options.storage || null;
            this.students = [];
            this.sessionId = null;
            this.state = null;
            this.showAll = false;
            this.shown = '';
            root.addEventListener('submit', (event) => {
                event.preventDefault();
                this.count(root.querySelector('input').value);
            });
            root.addEventListener('click', (event) => {
                const button = event.target.closest('[data-hc]');
                if (button) this.act(button.dataset.hc, Number(button.dataset.id), button);
            });
        }

        update(students, sessionId) {
            this.students = students;
            if (String(sessionId) !== String(this.sessionId)) {
                this.sessionId = sessionId;
                this.showAll = false;
                try { this.state = JSON.parse(this.storage?.getItem(this.key()) || 'null'); } catch (_) { this.state = null; }
            }
            if (this.state) this.save(follow(this.state, students));
            this.render();
        }

        key() { return `head-count-${this.sessionId}`; }

        save(state) {
            this.state = state;
            try {
                if (state) this.storage?.setItem(this.key(), JSON.stringify(state));
                else this.storage?.removeItem(this.key());
            } catch (_) { /* The count then lasts until the page is reloaded. */ }
        }

        count(value) {
            const number = Number(value);
            if (String(value).trim() === '' || !Number.isInteger(number) || number < 0 || number > 999) return;
            this.showAll = false;
            this.save(newState(number, this.students));
            this.render();
            this.root.querySelector('[data-hc-result]')?.focus?.();
        }

        async act(action, id, button) {
            const student = this.students.find((s) => s.id === id);
            if (action === 'again') { this.save(null); this.render(); this.root.querySelector('input')?.focus(); return; }
            if (action === 'all') { this.showAll = true; this.render(); return; }
            if (!student && !this.state?.out[id]) return;
            if (action === 'here') {
                // Counted already, or came in after the count and is seen now.
                const { [id]: again, ...out } = this.state.out;
                const counted = this.state.known.includes(id) && !again;
                this.save({ ...this.state, out, here: [...this.state.here, id], added: counted ? this.state.added : [...this.state.added, id] });
                this.render();
                return;
            }

            const was = this.state.out[id];
            const status = action === 'undo' ? was.status : 'Absent';
            button.disabled = true;
            // Kept before the answer, so a refresh in between already knows about it.
            const before = this.state;
            const out = { ...before.out };
            if (action === 'undo') delete out[id];
            else out[id] = { name: student.name, status: student.raw_status === 'Late' ? 'Late' : 'Present' };
            this.save({ ...before, out, known: action === 'undo' && !before.known.includes(id) ? [...before.known, id] : before.known });
            const done = await this.mark(id, status);
            if (!done) {
                const back = { ...this.state.out };
                if (was) back[id] = was; else delete back[id];
                this.save({ ...this.state, out: back });
            }
            button.disabled = false;
            this.render();
        }

        view() {
            if (!this.state) return { kind: 'ask' };
            const inRoom = this.students.filter((s) => isInRoom(s) && !isLeavingList(this.state, s)).length;
            const target = expected(this.state, this.students);
            const left = this.students.filter(hasLeft).length;
            const names = namesToCall(this.state, this.students);
            const out = Object.entries(this.state.out).map(([id, was]) => ({ id: Number(id), ...was }))
                .filter((was) => !was.gone || !this.students.some((s) => s.id === was.id && s.is_checked_in));
            return { kind: inRoom > target ? 'more' : inRoom < target ? 'fewer' : 'same', inRoom, target, left, names, out, diff: Math.abs(inRoom - target) };
        }

        render() {
            const html = this.html(this.view());
            if (html === this.shown) return;
            this.shown = html;
            this.root.innerHTML = html;
            this.root.querySelectorAll('img').forEach((img) => img.addEventListener('error', () => img.remove(), { once: true }));
        }

        html(view) {
            if (view.kind === 'ask') {
                return `<form class="hc-ask" novalidate>
                    <label class="hc-title" for="headCountInput">How many students do you see?</label>
                    <p class="hc-text">Count the room to see if someone checked in from outside. Mark students who could not check in first.</p>
                    <div class="hc-row"><input id="headCountInput" class="hc-input" type="number" inputmode="numeric" min="0" max="999" step="1" required autocomplete="off">
                    <button type="submit" class="lam-btn">Check</button></div></form>`;
            }
            const text = {
                same: 'The numbers match. You are done.',
                more: view.names.length
                    ? `${view.diff} too many. Someone checked in but may not be in the room. Call these names.`
                    : 'Everyone answered, but the numbers still do not match. Count the room again.',
                fewer: `${people(view.diff)} in the room ${view.diff === 1 ? 'has' : 'have'} not checked in.`,
            }[view.kind];
            const names = this.showAll ? view.names : view.names.slice(0, Math.max(FIRST_NAMES, view.diff));
            const rows = view.kind !== 'more' ? '' : `<ul class="hc-names">${names.map(({ student, why }) => `<li class="hc-name">
                ${this.photo(student)}
                <span class="hc-who"><strong>${escapeHtml(student.name)}</strong>${why ? `<span>${escapeHtml(why)}</span>` : ''}</span>
                <span class="hc-actions"><button type="button" class="lam-manual-act is-present" data-hc="here" data-id="${student.id}" aria-label="${escapeHtml(student.name)} is here">Here</button>
                <button type="button" class="lam-manual-act is-absent" data-hc="out" data-id="${student.id}" aria-label="${escapeHtml(student.name)} is not here">Not here</button></span></li>`).join('')}</ul>
                ${names.length < view.names.length ? `<button type="button" class="lam-btn" data-hc="all">Show all ${view.names.length} names</button>` : ''}`;
            const out = !view.out.length ? '' : `<ul class="hc-names hc-out">${view.out.map((s) => `<li class="hc-name">
                <span class="hc-who"><strong>${escapeHtml(s.name)}</strong><span>Marked absent</span></span>
                <span class="hc-actions"><button type="button" class="lam-manual-act" data-hc="undo" data-id="${s.id}" aria-label="Undo for ${escapeHtml(s.name)}">Undo</button></span></li>`).join('')}</ul>`;
            return `<div class="hc-result is-${view.kind}" data-hc-result tabindex="-1" role="status">
                <div class="hc-numbers"><span>In the room <strong>${view.target}</strong></span><span>In the app <strong>${view.inRoom}</strong></span>
                <button type="button" class="lam-btn" data-hc="again">Recount</button></div>
                <p class="hc-text">${escapeHtml(text)}${view.left ? ` ${people(view.left)} who left ${view.left === 1 ? 'is' : 'are'} not counted.` : ''}</p></div>
                ${view.kind === 'fewer' ? '<button type="button" class="lam-btn" data-lam-action="open-manual-checkin">Show who has not checked in</button>' : ''}${rows}${out}`;
        }

        photo(student) {
            const initials = escapeHtml(student.name.split(/\s+/).map((part) => part[0] || '').slice(0, 2).join('').toUpperCase());
            return student.selfie_url
                ? `<button type="button" class="hc-photo" data-lam-selfie-preview="${student.id}" aria-label="Photo of ${escapeHtml(student.name)}">${initials}<img src="${escapeHtml(student.selfie_url)}" alt=""></button>`
                : `<span class="hc-photo" aria-hidden="true">${initials}</span>`;
        }
    }

    global.HeadCount = HeadCount;
    if (typeof module !== 'undefined' && module.exports) module.exports = HeadCount;
})(typeof window !== 'undefined' ? window : globalThis);
