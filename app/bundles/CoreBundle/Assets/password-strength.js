let estimator;
const dictionary = ['mautic', 'user', 'lead', 'bundle', 'campaign', 'company'];

function render(meter, score) {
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
    const label = JSON.parse(meter.dataset.labels)[score];
    text.dataset.level = score;
    if (text.textContent === label) {
        return;
    }

    const outgoing = text.cloneNode(true);
    outgoing.dataset.level = previous;
    outgoing.removeAttribute('data-password-strength-text');
    text.textContent = label;

    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches && document.documentElement.getAttribute('reduce-motion') !== 'true') {
        text.parentElement.querySelector('[data-exiting]')?.remove();
        text.getAnimations().forEach((animation) => animation.cancel());
        outgoing.dataset.exiting = '';
        text.before(outgoing);
        const options = {duration: 280, easing: 'cubic-bezier(0.2, 0.75, 0.3, 1)'};
        outgoing.animate([{opacity: 1}, {opacity: 0, transform: `translateY(${-direction * 8}px)`}], options).onfinish = () => outgoing.remove();
        text.animate([{opacity: 0, transform: `translateY(${direction * 8}px)`}, {opacity: 1}], options);
    }

    const status = meter.querySelector('[data-password-strength-status]');
    status.textContent = status.dataset.template.replace('__strength__', () => label);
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
        render(meter, 0);
        return;
    }

    try {
        estimator ??= import('zxcvbn');
        const {default: estimate} = await estimator;
        if (input.isConnected && input.value) {
            render(meter, estimate(input.value.slice(0, 100), dictionary).score);
        }
    } catch {
        estimator = undefined;
        render(meter, 0);
    }
}

document.addEventListener('input', update);
document.addEventListener('focusin', update);
