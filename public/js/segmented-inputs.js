/**
 * Keep deletion natural in one-character OTP and PIN inputs.
 * Plain text, password, search, and textarea controls retain browser-native editing.
 */
(() => {
    const segmentedInputs = [
        '.sf-otp-box',
        '.af-otp-digit',
        '.otp-digit',
        '.otp-box',
        '.account-otp-input',
        '.email-otp-digit',
        '.otp-digit-s',
        '.ts-otp-input',
        '.pf-otp-box',
        '.adm-otp-digit',
        '.adm-email-otp-digit',
    ].join(',');

    const segmentedGroups = [
        '.sf-otp-row',
        '.af-otp-inputs',
        '.otp-inputs',
        '.otp-container',
        '.account-otp-grid',
        '.ts-otp-grid',
        '.pf-otp-row',
        '.adm-otp-grid',
    ].join(',');
    const keydownBeforeInput = new WeakMap();

    function getSegmentedGroup(input) {
        if (!(input instanceof HTMLInputElement) || !input.matches(segmentedInputs)) return null;

        const group = input.closest(segmentedGroups);
        if (!group) return null;

        const boxes = Array.from(group.querySelectorAll('input:not([type="hidden"])'))
            .filter((box) => box.matches(segmentedInputs) && !box.disabled && !box.readOnly);

        return boxes.length > 1 && boxes.includes(input) ? { group, boxes } : null;
    }

    function deleteAcrossSegment(input, direction) {
        const context = getSegmentedGroup(input);
        if (!context) return false;

        const index = context.boxes.indexOf(input);
        const adjacent = context.boxes[index + direction];
        if (adjacent && adjacent.value) {
            adjacent.value = '';
            adjacent.dispatchEvent(new Event('input', { bubbles: true }));
        }

        if (adjacent) {
            try {
                adjacent.focus({ preventScroll: true });
            } catch {
                adjacent.focus();
            }
        }

        return adjacent || input;
    }

    function handleKeydown(event) {
        if (event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key !== 'Backspace' && event.key !== 'Delete') return;

        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.value || input.selectionStart !== input.selectionEnd) return;

        const direction = event.key === 'Backspace' ? -1 : 1;
        const nextInput = deleteAcrossSegment(input, direction);
        if (!nextInput) return;

        const handled = { direction, time: performance.now(), inputs: [input, nextInput] };
        handled.inputs.forEach((box) => keydownBeforeInput.set(box, handled));
        event.preventDefault();
        event.stopImmediatePropagation();
    }

    function handleBeforeInput(event) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement)) return;

        let direction = 0;
        if (event.inputType === 'deleteContentBackward') direction = -1;
        if (event.inputType === 'deleteContentForward') direction = 1;
        if (!direction) return;

        const handledKeydown = keydownBeforeInput.get(input);
        if (handledKeydown && handledKeydown.direction === direction && performance.now() - handledKeydown.time < 12) {
            handledKeydown.inputs.forEach((box) => {
                if (keydownBeforeInput.get(box) === handledKeydown) keydownBeforeInput.delete(box);
            });
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (handledKeydown) {
            handledKeydown.inputs.forEach((box) => {
                if (keydownBeforeInput.get(box) === handledKeydown) keydownBeforeInput.delete(box);
            });
        }

        if (input.value || input.selectionStart !== input.selectionEnd || !deleteAcrossSegment(input, direction)) return;

        event.preventDefault();
        event.stopImmediatePropagation();
    }

    document.addEventListener('keydown', handleKeydown, true);
    document.addEventListener('beforeinput', handleBeforeInput, true);
})();
