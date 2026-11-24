/**
 * Code block: keyboard access to horizontal scroll and animated expand/collapse.
 */
const scrollObserver = 'ResizeObserver' in window ? new ResizeObserver((entries) => entries.forEach(({target}) => {
    if (target.scrollWidth > target.clientWidth) target.setAttribute('tabindex', '0');
    else target.removeAttribute('tabindex');
})) : null;

const observedBodies = new Set();

const observeCodeBlocks = (root) => {
    if (!scrollObserver) return;

    observedBodies.forEach((body) => {
        if (body.isConnected) return;
        scrollObserver.unobserve(body);
        observedBodies.delete(body);
    });
    root.querySelectorAll('.code-block__body').forEach((body) => {
        observedBodies.add(body);
        scrollObserver.observe(body);
    });
};

observeCodeBlocks(document);
mQuery(document).on('mautic:onPageLoad:before', (event, container) => observeCodeBlocks(document.querySelector(container) || document));

document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-code-block-toggle]');
    if (!toggle) return;

    const block = toggle.closest('[data-code-block]');
    const body = block.querySelector('.code-block__body');
    const expanded = toggle.getAttribute('aria-expanded') !== 'true';
    const from = body.getBoundingClientRect().height;

    body.getAnimations().forEach((animation) => animation.cancel());
    block.querySelectorAll('[data-code-block-extra]').forEach((line) => {
        line.hidden = !expanded;
    });
    toggle.setAttribute('aria-expanded', String(expanded));
    toggle.querySelector('[data-code-block-label]').textContent = expanded ? toggle.dataset.less : toggle.dataset.more;

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    const to = body.getBoundingClientRect().height;
    if (from === to) return;

    const duration = parseFloat(getComputedStyle(body).getPropertyValue('--duration-productive')) || 0;
    body.style.overflow = 'hidden';
    const animation = body.animate({height: [`${from}px`, `${to}px`]}, {duration: duration * 2, easing: 'cubic-bezier(0.23, 1, 0.32, 1)'});
    const release = () => {
        if (!body.getAnimations().length) body.style.removeProperty('overflow');
    };
    animation.onfinish = animation.oncancel = release;
});

/**
 * Update the value, width and helper text of a progress bar
 *
 * @param container Selector or element wrapping the component
 * @param value     Current value
 * @param percent   Current percentage (0-100)
 * @param max       Maximum value, used for the helper text
 */
Mautic.updateProgressBar = function (container, value, percent, max) {
    const component = mQuery(container).find('.progress-component').addBack('.progress-component');
    const track = component.find('[role="progressbar"]');

    if (component.hasClass('progress-component--indeterminate')) {
        component.removeClass('progress-component--indeterminate');
    }

    track.attr({'aria-valuemin': 0, 'aria-valuemax': max, 'aria-valuenow': value});
    track.find('.progress-bar').css('width', percent + '%');
    component.find('.progress-component__helper-text').text(
        Mautic.translate('mautic.core.progress_bar.count', {current: value, total: max})
    );
};

/**
 * Update the arc and value text of a gauge
 *
 * @param container Selector or element wrapping the component
 * @param value     Percentage (0-100), or the amount when total is given
 * @param total     Optional total; the arc shows value/total
 */
Mautic.updateGauge = function (container, value, total) {
    const gauge = mQuery(container).find('.gauge').addBack('.gauge');
    const hasTotal = total > 0;
    const raw = hasTotal ? (parseFloat(value) || 0) / total * 100 : parseFloat(value) || 0;
    const percent = Math.round(Math.min(Math.max(raw, 0), 100) * 10) / 10;
    const chart = gauge.find('[role="meter"], [role="progressbar"]');
    const unit = gauge.attr('data-unit') || '';
    const number = hasTotal ? value : percent;
    const spoken = hasTotal ? Mautic.translate('mautic.core.gauge.of', {value: value, total: total}) : percent + unit;
    const text = mQuery('<span class="gauge__number"></span>').text(number);

    gauge.removeClass('gauge--loading');
    chart.removeAttr('aria-busy').attr({role: 'meter', 'aria-valuenow': percent, 'aria-valuetext': spoken});
    gauge.find('.gauge__arc').attr('stroke-dasharray', percent + ' 100');
    gauge.find('.gauge__value').empty().append(text)
        .append(hasTotal ? mQuery('<span class="gauge__total"></span>').text('/' + total) : (unit ? mQuery('<span class="gauge__unit"></span>').text(unit) : ''));
};

/**
 * Draw and keep in sync the tick-based field sliders
 */
Mautic.initFieldSliders = function () {
    const padding = 12;
    const baseLength = 20;
    const peakLength = 32;
    const thumbLength = 40;
    const reducedMotion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : {matches: false};
    const state = new WeakMap();

    function numeric(value, fallback) {
        const number = parseFloat(value);

        return Number.isFinite(number) ? number : fallback;
    }

    function target(slider) {
        const {input, ticks} = slider;
        const min = numeric(input.min, 0);
        const range = numeric(input.max, 100) - min;

        return range > 0 ? Math.min(Math.max((numeric(input.value, min) - min) / range, 0), 1) * (ticks - 1) : 0;
    }

    function draw(slider) {
        const {canvas, ticks, lean, reach} = slider;
        const ratio = window.devicePixelRatio || 1;
        const width = canvas.clientWidth;
        const height = canvas.clientHeight;
        if (!width || !height) {
            return;
        }

        if (canvas.width !== Math.round(width * ratio) || canvas.height !== Math.round(height * ratio)) {
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
        }

        const style = getComputedStyle(canvas);
        const ctx = canvas.getContext('2d');
        const gap = (width - padding * 2) / (ticks - 1);
        const middle = height / 2;
        const rtl = style.direction === 'rtl';
        const position = rtl ? ticks - 1 - slider.shown : slider.shown;

        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, width, height);
        ctx.lineCap = 'round';
        ctx.lineWidth = 1.5;

        for (let i = 0; i < ticks; i++) {
            const distance = i - position;
            const closeness = Math.max(0, 1 - Math.abs(distance) / reach);
            const eased = closeness * closeness * (3 - 2 * closeness);
            const length = baseLength + (peakLength - baseLength) * eased;
            const angle = -Math.sign(distance) * lean * eased * Math.PI / 180;
            const active = rtl ? i >= position : i <= position;
            const activeDistance = rtl ? ticks - 1 - i : i;
            const activeRange = rtl ? ticks - 1 - position : position;
            const activeProgress = activeRange ? activeDistance / activeRange : 1;

            ctx.save();
            ctx.translate(padding + i * gap, middle);
            ctx.rotate(angle);
            ctx.globalAlpha = active ? 0.3 + 0.7 * activeProgress : 1;
            ctx.strokeStyle = active ? style.accentColor : style.color;
            ctx.beginPath();
            ctx.moveTo(0, -length / 2);
            ctx.lineTo(0, length / 2);
            ctx.stroke();
            ctx.restore();
        }

        ctx.strokeStyle = style.accentColor;
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.moveTo(padding + position * gap, middle - thumbLength / 2);
        ctx.lineTo(padding + position * gap, middle + thumbLength / 2);
        ctx.stroke();
    }

    function animate(slider) {
        const distance = slider.goal - slider.shown;

        if (reducedMotion.matches || Math.abs(distance) < 0.005) {
            slider.shown = slider.goal;
            slider.frame = null;
        } else {
            slider.shown += distance * 0.3;
            slider.frame = requestAnimationFrame(() => animate(slider));
        }

        draw(slider);
    }

    function update(slider) {
        const {input} = slider;
        slider.goal = target(slider);
        slider.number.textContent = input.value;
        input.setAttribute('aria-valuetext', input.value + (input.dataset.fieldSliderSuffix || ''));

        if (!slider.frame) {
            animate(slider);
        }
    }

    function setup(root) {
        if (state.has(root)) {
            return;
        }

        const slider = {
            root,
            input: root.querySelector('.field-slider__input'),
            canvas: root.querySelector('.field-slider__canvas'),
            number: root.querySelector('[data-field-slider-number]'),
            ticks: Math.max(2, Math.round(numeric(root.dataset.ticks, 41))),
            lean: numeric(root.dataset.lean, 30),
            reach: Math.max(1, numeric(root.dataset.reach, 4)),
            frame: null,
        };

        if (!slider.input || !slider.canvas || !slider.number) {
            return;
        }

        state.set(root, slider);
        slider.goal = slider.shown = target(slider);
        slider.input.addEventListener('input', () => update(slider));
        slider.input.addEventListener('change', () => update(slider));
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(() => draw(slider)).observe(slider.canvas);
        }
        update(slider);
    }

    function init(node) {
        if (node.nodeType !== 1) {
            return;
        }

        if (node.matches('[data-field-slider]')) {
            setup(node);
        }

        node.querySelectorAll('[data-field-slider]').forEach(setup);
    }

    document.addEventListener('DOMContentLoaded', () => {
        init(document.body);

        if (typeof MutationObserver !== 'undefined') {
            new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach(init)))
                .observe(document.body, {childList: true, subtree: true});
        }
    });
};

/**
 * Position the sliding indicator of segmented controls under the checked option
 *
 * @param container Selector or element wrapping the controls
 */
Mautic.initSegmentedControl = function (container) {
    mQuery(container).find('.segmented-control').addBack('.segmented-control').each(function () {
        const control = this;
        const update = () => {
            const checked = control.querySelector('.btn-check:checked + .btn');
            if (!checked) {
                return;
            }
            control.style.setProperty('--segmented-control-x', checked.offsetLeft + 'px');
            control.style.setProperty('--segmented-control-width', checked.offsetWidth + 'px');
            if (checked.offsetWidth) {
                control.classList.add('is-initialized');
            }
        };

        if (control.dataset.segmentedControlReady) {
            update();
            return;
        }
        control.dataset.segmentedControlReady = 'true';

        update();
        control.addEventListener('change', update);

        if (control.classList.contains('segmented-control--draggable')) {
            Mautic.initSegmentedControlDrag(control);
        }
        if (window.ResizeObserver) {
            new ResizeObserver(update).observe(control);
        }
    });
};

/**
 * Let the user press the selected option and drag across the others
 *
 * @param control Segmented control element
 */
Mautic.initSegmentedControlDrag = function (control) {
    let pointerId = null;
    let drag = null;

    const move = (clientX) => {
        const x = clientX - drag.origin;
        let target = drag.target;
        let distance = Infinity;
        for (const segment of drag.segments) {
            if (segment.input.disabled) {
                continue;
            }
            const gap = Math.max(segment.left - x, x - segment.left - segment.width, 0);
            if (gap < distance) {
                target = segment;
                distance = gap;
            }
        }
        if (target === drag.target) {
            return;
        }
        delete drag.target.label.dataset.segmentedControlPreview;
        target.label.dataset.segmentedControlPreview = 'true';
        drag.target = target;
        control.style.setProperty('--segmented-control-drag-x', `${target.left}px`);
        control.style.setProperty('--segmented-control-drag-width', `${target.width}px`);
    };

    control.addEventListener('pointerdown', (event) => {
        const checked = control.querySelector('.btn-check:checked + .btn');
        if (pointerId !== null || event.button !== 0 || !checked || !checked.contains(event.target)) {
            return;
        }
        const rect = checked.getBoundingClientRect();
        const segments = Array.from(control.querySelectorAll('.btn-check + .btn'), (label) => ({
            label,
            input: label.previousElementSibling,
            left: label.offsetLeft,
            width: label.offsetWidth,
        }));
        control.setPointerCapture(event.pointerId);
        pointerId = event.pointerId;
        drag = {
            segments,
            target: segments.find((segment) => segment.input.checked),
            origin: rect.left - checked.offsetLeft,
        };
        checked.dataset.segmentedControlPreview = 'true';
        control.dataset.segmentedControlDragging = 'true';
    });

    control.addEventListener('pointermove', (event) => {
        if (event.pointerId === pointerId) {
            move(event.clientX);
        }
    });

    const stop = (event) => {
        if (event.pointerId === pointerId) {
            const {input, label} = drag.target;
            delete label.dataset.segmentedControlPreview;
            pointerId = null;
            drag = null;
            if (event.type === 'pointerup' && !input.checked && !input.disabled) {
                input.checked = true;
                input.dispatchEvent(new Event('change', {bubbles: true}));
            }
            delete control.dataset.segmentedControlDragging;
            control.style.removeProperty('--segmented-control-drag-x');
            control.style.removeProperty('--segmented-control-drag-width');
        }
    };
    control.addEventListener('pointerup', stop);
    control.addEventListener('pointercancel', stop);
    control.addEventListener('lostpointercapture', stop);
};

Mautic.initFieldSliders();
