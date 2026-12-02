let estimator;
const dictionary = ['mautic', 'user', 'lead', 'bundle', 'campaign', 'company'];

function render(meter, score, hasValue) {
    const previous = Number(meter.dataset.score);
    const direction = score > previous ? 1 : -1;
    if (score !== previous) {
        const low = Math.min(previous, score);
        const high = Math.max(previous, score);
        meter.querySelectorAll('.password-strength__segment').forEach((segment, index) => {
            const order = direction > 0 ? index - low : high - 1 - index;
            segment.style.setProperty('--password-strength-delay', `${index >= low && index < high ? order * 60 : 0}ms`);
            segment.classList.toggle('is-filled', index < score);
        });
        meter.dataset.score = score;
    }

    const text = meter.querySelector('[data-password-strength-text]');
    const label = hasValue ? JSON.parse(meter.dataset.labels)[score] : '';
    if (text.textContent === label) {
        return;
    }

    text.textContent = label;
    text.style.setProperty('--password-strength-shift', `${direction * 8}px`);
    text.classList.remove('is-entering');
    void text.offsetWidth;
    text.classList.add('is-entering');

    const status = meter.querySelector('[data-password-strength-status]');
    status.textContent = label ? status.dataset.template.replace('__strength__', () => label) : '';
}

async function update(event) {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-password-strength')) {
        return;
    }

    const meter = document.getElementById(`${input.id}-strength`);
    if (!meter) {
        return;
    }

    if (!input.value) {
        render(meter, 0, false);
        return;
    }

    try {
        estimator ??= import('zxcvbn');
        const {default: estimate} = await estimator;
        if (input.isConnected && input.value) {
            render(meter, estimate(input.value.slice(0, 100), dictionary).score, true);
        }
    } catch {
        estimator = undefined;
        render(meter, 0, false);
    }
}

document.addEventListener('input', update);
document.addEventListener('focusin', update);
