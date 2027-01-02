import { pictureShare } from './face-capture-quality.js';

/*
 * Better use of what the camera really saw. Nothing here changes a security limit or invents detail.
 * Do not crop, enlarge or brighten a face before the live-person check. That was tested, and it
 * made real people and photos harder to tell apart.
 */

/**
 * The detector shrinks the whole picture and loses a small face. Look at the middle on its own,
 * only to tell a far person to come closer. What it finds is never used for a scan.
 */
export function createFarFaceFinder({ everyMs = 350, farShare = .34 } = {}) {
    const view = document.createElement('canvas'), ctx = view.getContext('2d');
    let checkedAt = -Infinity, far = false;
    return {
        isFar(canvas, detect, now) {
            if (now - checkedAt < everyMs) return far;
            checkedAt = now;
            const { width, height } = canvas, side = Math.min(width, height) * .8;
            if (view.width !== 256) view.width = view.height = 256;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(canvas, (width - side) / 2, (height - side) / 2, side, side, 0, 0, 256, 256);
            const found = detect(view)?.detections || [];
            const box = found.length === 1 ? found[0].boundingBox : null, scale = side / 256;
            far = Boolean(box) && pictureShare({ width: box.width * scale / width, height: box.height * scale / height }) < farShare;
            return far;
        },
        clear() { far = false; },
        dispose() { view.width = 0; },
    };
}

/** Where `next` best matches `base`, both `size` × `size` greys: a shift in pixels, or null at the edge of the search. */
export function findShift(base, next, size, reach, start = { x: 0, y: 0 }) {
    const margin = reach + Math.max(Math.abs(start.x), Math.abs(start.y));
    const cost = (dx, dy) => {
        let sum = 0, n = 0;
        for (let y = margin; y < size - margin; y += 2) {
            for (let x = margin; x < size - margin; x += 2) {
                sum += Math.abs(base[y * size + x] - next[(y + dy) * size + x + dx]);
                n++;
            }
        }
        return n ? sum / n : Infinity;
    };
    let best = { x: start.x, y: start.y, cost: Infinity };
    for (let dy = start.y - reach; dy <= start.y + reach; dy++) {
        for (let dx = start.x - reach; dx <= start.x + reach; dx++) {
            const value = cost(dx, dy);
            if (value < best.cost) best = { x: dx, y: dy, cost: value };
        }
    }
    if (!Number.isFinite(best.cost) || Math.abs(best.x - start.x) >= reach || Math.abs(best.y - start.y) >= reach) return null;
    // The true minimum lies between whole pixels. Read it from the two neighbours.
    const between = (before, after) => {
        const bend = Math.max(before, after) - best.cost;
        return bend > 0 ? (before - after) / (2 * bend) : 0;
    };
    return {
        ...best,
        x: best.x + between(cost(best.x - 1, best.y), cost(best.x + 1, best.y)),
        y: best.y + between(cost(best.x, best.y - 1), cost(best.x, best.y + 1)),
    };
}

/** Detail that is not grain: variance of the Laplacian after a light blur. */
export function facialDetail(grey, width, height) {
    let smooth = grey;
    for (let pass = 0; pass < 2; pass++) {
        const out = new Float32Array(smooth);
        for (let y = 1; y < height - 1; y++) {
            for (let x = 1; x < width - 1; x++) {
                const i = y * width + x;
                out[i] = (4 * smooth[i] + 2 * (smooth[i - 1] + smooth[i + 1] + smooth[i - width] + smooth[i + width])
                    + smooth[i - width - 1] + smooth[i - width + 1] + smooth[i + width - 1] + smooth[i + width + 1]) / 16;
            }
        }
        smooth = out;
    }
    let sum = 0, squares = 0, n = 0;
    for (let y = 2; y < height - 2; y++) {
        for (let x = 2; x < width - 2; x++) {
            const i = y * width + x;
            const value = smooth[i - 1] + smooth[i + 1] + smooth[i - width] + smooth[i + width] - 4 * smooth[i];
            sum += value; squares += value * value; n++;
        }
    }
    return n ? squares / n - (sum / n) ** 2 : 0;
}

/** How much of the measured detail is only grain: half of what differs between two lined-up frames. */
function grainDetail(base, next, size, { x, y }) {
    const dx = Math.round(x), dy = Math.round(y), difference = new Float32Array(size * size);
    for (let row = Math.max(0, -dy); row < Math.min(size, size - dy); row++) {
        for (let column = Math.max(0, -dx); column < Math.min(size, size - dx); column++) {
            difference[row * size + column] = base[row * size + column] - next[(row + dy) * size + column + dx];
        }
    }
    return facialDetail(difference, size, size) / 2;
}

/** Reject coarse structural motion (head turn/nod/occlusion) while ignoring pixel-level ISO grain. */
function structuralMismatch(base, next, size, { x, y }, maxBlockDiff = 24) {
    const dx = Math.round(x), dy = Math.round(y), block = 8;
    let diffSum = 0, blocks = 0;
    for (let by = block; by <= size - 2 * block; by += block) {
        if (by + dy < 0 || by + dy + block > size) continue;
        for (let bx = block; bx <= size - 2 * block; bx += block) {
            if (bx + dx < 0 || bx + dx + block > size) continue;
            let bSum = 0, nSum = 0;
            for (let r = 0; r < block; r++) {
                const bRow = (by + r) * size + bx, nRow = (by + dy + r) * size + bx + dx;
                for (let c = 0; c < block; c++) {
                    bSum += base[bRow + c];
                    nSum += next[nRow + c];
                }
            }
            diffSum += Math.abs(bSum - nSum) / (block * block);
            blocks++;
        }
    }
    return blocks > 0 && (diffSum / blocks) > maxBlockDiff;
}

/**
 * Averages the chosen picture with the next few camera frames, lined up on the face. Grain differs
 * between frames and fades, while the face stays. Real people became easier to confirm in weak
 * light, and phone photos became harder to pass. A head that moved keeps its original picture.
 */
export function createFrameStack({ video, wait, extra = 3, maxMs = 280, minDetail = .7 }) {
    const make = () => { const el = document.createElement('canvas'); return { el, ctx: el.getContext('2d', { willReadFrequently: true }) }; };
    const frame = make(), patch = make(), original = make();
    const grey = (source, box, size) => {
        if (patch.el.width !== size) patch.el.width = patch.el.height = size;
        patch.ctx.imageSmoothingQuality = 'high';
        patch.ctx.drawImage(source, box.x, box.y, box.width, box.height, 0, 0, size, size);
        const { data } = patch.ctx.getImageData(0, 0, size, size), out = new Float32Array(size * size);
        for (let i = 0; i < out.length; i++) out[i] = data[i * 4] * .299 + data[i * 4 + 1] * .587 + data[i * 4 + 2] * .114;
        return out;
    };
    return {
        /** `picture` shows the whole video frame. `face` is the face box in it. Returns how many frames were used. */
        async improve(picture, face, signal, hints = null) {
            signal?.throwIfAborted();
            let targetExtra = extra;
            if (hints && typeof hints === 'object') {
                const noise = Number.isFinite(hints.noiseRatio) ? hints.noiseRatio : Infinity;
                const luma = Number.isFinite(hints.faceLuma) ? hints.faceLuma : 0;
                if ((noise < 1.38 && luma >= 115) || (hints.speedTier === 'slow' && noise < 1.65 && luma >= 92)) {
                    targetExtra = 0;
                } else if (noise < 2.05 && luma >= 82) {
                    targetExtra = Math.min(extra, 1);
                }
            }
            if (targetExtra <= 0) return 1;
            const { width, height } = picture, ctx = picture.getContext('2d');
            for (const { el } of [frame, original]) if (el.width !== width || el.height !== height) { el.width = width; el.height = height; }
            original.ctx.drawImage(picture, 0, 0);
            const coarse = grey(picture, face, 64);
            let fine = null;
            const end = performance.now() + maxMs;
            let last = video.currentTime, used = 1, grain = Infinity;
            for (let taken = 0; taken < targetExtra;) {
                signal?.throwIfAborted();
                if (performance.now() >= end || document.hidden) break;
                if (video.currentTime === last) { await wait(6, signal); continue; }
                last = video.currentTime;
                taken++;
                frame.ctx.drawImage(video, 0, 0, width, height);
                const nextCoarse = grey(frame.el, face, 64);
                const rough = findShift(coarse, nextCoarse, 64, 6);
                if (!rough || structuralMismatch(coarse, nextCoarse, 64, rough)) continue;
                fine ||= grey(original.el, face, 160);
                const next = grey(frame.el, face, 160);
                const shift = findShift(fine, next, 160, 4,
                    { x: Math.round(rough.x * 2.5), y: Math.round(rough.y * 2.5) });
                if (!shift) continue;
                used++;
                grain = Math.min(grain, grainDetail(fine, next, 160, shift));
                ctx.globalAlpha = 1 / used;
                ctx.drawImage(frame.el, -shift.x * face.width / 160, -shift.y * face.height / 160);
                ctx.globalAlpha = 1;
            }
            // Fading grain also lowers the measured detail. Compare only what belongs to the face.
            if (used > 1 && facialDetail(grey(picture, face, 160), 160, 160) - grain / used
                < minDetail * (facialDetail(fine, 160, 160) - grain)) {
                ctx.drawImage(original.el, 0, 0);
                return 1;
            }
            return used;
        },
        dispose() { frame.el.width = patch.el.width = original.el.width = 0; },
    };
}
