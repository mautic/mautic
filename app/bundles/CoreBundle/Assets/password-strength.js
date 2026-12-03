const rules = [
    (value) => [...value].length >= 6,
    (value) => /\p{Lu}/u.test(value),
    (value) => /[0-9]/.test(value),
    (value) => /[^\p{L}\p{N}\p{M}\s]/u.test(value),
];
const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
const fillAnimations = new WeakMap();

function spring(stiffness, damping, frame, distance = 1) {
    const frequency = Math.sqrt(stiffness - damping ** 2 / 4);
    const frames = [];
    let duration = 0;
    let previous = 0;
    for (; duration < 1000; duration += 10) {
        const time = duration / 1000;
        const progress = 1 - Math.exp(-damping / 2 * time) * (
            Math.cos(frequency * time) + damping / (2 * frequency) * Math.sin(frequency * time)
        );
        if (Math.abs(1 - progress) * distance <= 0.005 && Math.abs(progress - previous) * distance * 100 <= 0.01) {
            break;
        }
        frames.push(frame(progress));
        previous = progress;
    }
    frames.push(frame(1));
    return {frames, duration};
}

function render(meter, score) {
    const previous = Number(meter.dataset.score);
    const direction = score > previous ? 1 : -1;
    if (score === previous) {
        return;
    }

    const reduced = motion.matches || document.documentElement.getAttribute('reduce-motion') === 'true';
    const low = Math.min(previous, score);
    const high = Math.max(previous, score);
    meter.dataset.score = score;
    [...meter.querySelectorAll('.password-strength__segment')].slice(low, high).forEach((segment, index) => {
        const fill = segment.firstElementChild;
        const scale = reduced ? 0 : new DOMMatrixReadOnly(getComputedStyle(fill).transform).a;
        const target = Number(direction > 0);
        fillAnimations.get(fill)?.cancel();
        segment.classList.toggle('is-filled', Boolean(target));
        if (!reduced) {
            const order = direction > 0 ? index : high - low - 1 - index;
            const {frames, duration} = spring(500, 32, (progress) => ({
                transform: `scaleX(${scale + (target - scale) * progress})`,
            }));
            fillAnimations.set(fill, fill.animate(frames, {duration, delay: order * 60, fill: 'backwards'}));
        }
    });

    const text = meter.querySelector('[data-password-strength-text]');
    const label = JSON.parse(meter.dataset.labels)[score];
    text.dataset.level = score;
    if (text.textContent === label) {
        return;
    }

    const outgoing = text.cloneNode(true);
    outgoing.dataset.level = previous;
    outgoing.removeAttribute('data-password-strength-text');
    text.textContent = label;

    text.parentElement.querySelector('[data-exiting]')?.remove();
    text.getAnimations().filter((animation) => animation.effect?.getKeyframes().some((frame) => 'opacity' in frame)).forEach((animation) => animation.cancel());
    if (!reduced) {
        outgoing.dataset.exiting = '';
        text.before(outgoing);
        const enter = spring(400, 30, (progress) => ({
            opacity: progress,
            transform: `translateY(calc(var(--spacing-03) * ${(1 - progress) * direction}))`,
        }), 8);
        const exit = spring(400, 30, (progress) => ({
            opacity: 1 - progress,
            transform: `translateY(calc(var(--spacing-03) * ${-progress * direction}))`,
        }), 8);
        outgoing.animate(exit.frames, exit.duration).onfinish = () => outgoing.remove();
        text.animate(enter.frames, enter.duration);
    }

    const status = meter.querySelector('[data-password-strength-status]');
    status.textContent = status.dataset.template.replace('__strength__', () => label);
}

function update(event) {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-password-strength')) {
        return;
    }

    const meter = document.getElementById(`${input.id}-strength`);
    if (meter) {
        const satisfied = rules.map((rule) => rule(input.value));
        meter.querySelectorAll('[data-password-criterion]').forEach((criterion, index) => {
            criterion.classList.toggle('is-satisfied', satisfied[index]);
            criterion.querySelector('.visually-hidden').hidden = !satisfied[index];
        });
        render(meter, satisfied.filter(Boolean).length);
    }
}

document.addEventListener('input', update);
document.addEventListener('focusin', update);
