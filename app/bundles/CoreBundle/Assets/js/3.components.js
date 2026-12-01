(() => {
    if (window.Mautic && window.Mautic.HoldToConfirmButton) return;

    function emit(element, name, detail) {
        element.dispatchEvent(new CustomEvent(name, { bubbles: true, detail }));
    }
    function register(name, selector, create) {
        const controllers = new Map();
        const mount = (root = document) => {
            const candidates = Array.from(root.querySelectorAll(selector));
            if (root instanceof HTMLElement && root.matches(selector)) candidates.unshift(root);
            for (const element of candidates) {
                if (!controllers.has(element)) controllers.set(element, create(element));
            }
        };
        const cleanup = () => {
            for (const [element, controller] of controllers) {
                if (element.isConnected) continue;
                controller.destroy();
                controllers.delete(element);
            }
        };
        const start = () => {
            mQuery(document).on("mautic:onPageLoad:after.holdToConfirm", (_event, container) => {
                const root = typeof container === "string" ? document.querySelector(container) : container;
                mount(root || document);
                cleanup();
            });
            mount();
        };
        window.Mautic = window.Mautic || {};
        window.Mautic[name] = true;
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start, { once: true });
        else start();
    }
    class HoldToConfirmButton {
        constructor(element) {
            this.element = element;
            this.events = new AbortController();
            this.sources = new Set();
            this.pointerId = null;
            this.confirmed = false;
            this.button = element.querySelector("button");
            this.ring = element.querySelector(".hold-to-confirm__ring");
            this.progressCircle = element.querySelector(".hold-to-confirm__progress");
            this.idleLabel = element.querySelector("[data-idle-label]");
            this.confirmedLabel = element.querySelector("[data-confirmed-label]");
            this.confirmedText = this.confirmedLabel.textContent;
            this.status = element.querySelector('[role="status"]');
            this.duration = Number.isFinite(Number(element.dataset.duration)) ? Math.max(0, Number(element.dataset.duration)) : 1200;
            this.resetDelay = Number.isFinite(Number(element.dataset.resetDelay)) ? Math.max(0, Number(element.dataset.resetDelay)) : 1500;
            this.holdTimer = null;
            const options = { signal: this.events.signal };
            this.button.addEventListener("pointerdown", (event) => {
                if (event.button !== 0 || !event.isPrimary) return;
                if (this.pointerId !== null || this.button.disabled || this.confirmed) return;
                this.pointerId = event.pointerId;
                try {
                    this.button.setPointerCapture(event.pointerId);
                } catch (error) {
                    if (!(error instanceof DOMException)) throw error;
                }
                this.start("pointer");
            }, options);
            this.button.addEventListener("pointermove", (event) => {
                if (event.pointerId !== this.pointerId || !this.sources.has("pointer")) return;
                const bounds = this.button.getBoundingClientRect();
                if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
                    this.cancel("pointer");
                }
            }, options);
            for (const name of ["pointerup", "pointerleave", "pointercancel", "lostpointercapture"]) {
                this.button.addEventListener(name, (event) => {
                    if (event.pointerId === this.pointerId) this.cancel("pointer");
                }, options);
            }
            this.button.addEventListener("keydown", (event) => {
                if (event.key !== " " && event.key !== "Enter") return;
                event.preventDefault();
                if (!event.repeat) this.start("keyboard");
            }, options);
            this.button.addEventListener("keyup", (event) => {
                if (event.key !== " " && event.key !== "Enter") return;
                event.preventDefault();
                const released = this.sources.has("keyboard") && !this.confirmed;
                this.cancel("keyboard");
                if (released) this.openDialog();
            }, options);
            this.button.addEventListener("click", (event) => {
                if (event.detail === 0) this.openDialog();
            }, options);
            this.button.addEventListener("blur", () => this.cancel(), options);
            this.button.addEventListener("contextmenu", (event) => event.preventDefault(), options);
            window.addEventListener("blur", () => this.cancel(), options);
            document.addEventListener("visibilitychange", () => {
                if (document.hidden) this.cancel();
            }, options);
        }
        setProgress(value) {
            this.progressCircle.style.strokeDashoffset = String(1 - value);
            this.ring.style.opacity = String(Math.max(0, Math.min(1, value / 0.04)));
        }
        start(source) {
            if (!this.element.isConnected || this.button.disabled || this.confirmed) return;
            const alreadyHolding = this.sources.size > 0;
            this.sources.add(source);
            if (alreadyHolding) return;
            cancelAnimationFrame(this.frame);
            const progress = Math.max(0, Math.min(1, 1 - parseFloat(getComputedStyle(this.progressCircle).strokeDashoffset)));
            this.element.dataset.state = "holding";
            this.setProgress(progress);
            const start = performance.now();
            const duration = this.duration * (1 - progress);
            if (window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) {
                this.ring.style.opacity = "1";
                this.holdTimer = setTimeout(() => {
                    this.holdTimer = null;
                    this.complete();
                }, duration);
                return;
            }
            const tick = (now) => {
                const fraction = duration ? Math.max(0, Math.min(1, (now - start) / duration)) : 1;
                this.setProgress(progress + (1 - progress) * fraction);
                if (fraction < 1) this.frame = requestAnimationFrame(tick);
                else this.complete();
            };
            this.frame = requestAnimationFrame(tick);
        }
        cancel(source) {
            if (!source || source === "pointer") this.pointerId = null;
            if (source) this.sources.delete(source);
            else this.sources.clear();
            if (this.sources.size > 0) return;
            if (this.confirmed) return;
            clearTimeout(this.holdTimer);
            this.holdTimer = null;
            cancelAnimationFrame(this.frame);
            this.element.dataset.state = "idle";
            this.setProgress(0);
        }
        swapLabel(confirmed) {
            for (const [label, hidden] of [[this.idleLabel, confirmed], [this.confirmedLabel, !confirmed]]) {
                label.setAttribute("aria-hidden", String(hidden));
                label.classList.toggle("hold-to-confirm__label--out", hidden);
                label.classList.toggle("hold-to-confirm__label--in", !hidden);
            }
        }
        complete() {
            if (this.confirmed || !this.element.isConnected || this.button.disabled || document.hidden || this.sources.size === 0) return;
            this.confirmed = true;
            this.sources.clear();
            this.pointerId = null;
            this.setProgress(1);
            const owner = window.Mautic;
            const action = owner && owner[this.element.dataset.action];
            let failed = true;
            try {
                failed = typeof action === "function" && action.call(owner) === false;
            } finally {
                this.element.dataset.state = failed ? "error" : "confirmed";
                if (failed && this.element.dataset.errorLabel) this.confirmedLabel.textContent = this.element.dataset.errorLabel;
                this.swapLabel(true);
                this.status.textContent = this.confirmedLabel.textContent;
                this.button.setAttribute("aria-label", this.confirmedLabel.textContent || "");
                emit(this.element, failed ? "mautic:hold-to-confirm:error" : "mautic:hold-to-confirm:confirm", {});
                if (this.resetDelay > 0) this.resetTimer = setTimeout(() => this.reset(), this.resetDelay);
            }
        }
        reset() {
            const wasConfirmed = this.confirmed;
            this.confirmed = false;
            this.sources.clear();
            this.pointerId = null;
            clearTimeout(this.resetTimer);
            clearTimeout(this.holdTimer);
            this.holdTimer = null;
            this.element.dataset.state = "idle";
            if (wasConfirmed) this.swapLabel(false);
            this.confirmedLabel.textContent = this.confirmedText;
            this.status.textContent = "";
            this.button.setAttribute("aria-label", this.element.dataset.instructions
                .replace("%label%", this.idleLabel.textContent || "")
                .replace("%seconds%", (this.duration / 1000).toFixed(1).replace(/\.0$/, "")));
            cancelAnimationFrame(this.frame);
            this.setProgress(0);
        }
        destroy() {
            this.events.abort();
            cancelAnimationFrame(this.frame);
            clearTimeout(this.holdTimer);
            clearTimeout(this.resetTimer);
        }
        openDialog() {
            if (this.dialogPending || this.confirmed || this.button.disabled || !this.element.isConnected) return;
            this.cancel();
            this.dialogPending = true;
            const label = this.idleLabel.textContent.trim();
            const trigger = mQuery("<a>").attr({
                "data-confirm-text": mQuery("<div>").text(label).html(),
                "data-cancel-text": mauticLang["mautic.core.form.cancel"],
                "data-confirm-callback": "confirmHoldToConfirm",
            }).data("hold", this);
            Mautic.showConfirmation(trigger[0], label);
            mQuery(".confirmation-modal").last().one("hidden.bs.modal", () => {
                this.dialogPending = false;
                if (this.button.isConnected && !this.button.disabled) this.button.focus();
            });
        }
        confirmFromDialog() {
            this.dialogPending = false;
            if (this.confirmed || this.button.disabled || !this.element.isConnected) return;
            this.sources.add("dialog");
            this.complete();
            this.sources.delete("dialog");
        }
    }
    register("HoldToConfirmButton", '[data-component="hold-to-confirm"]', (element) => new HoldToConfirmButton(element));
    window.Mautic = window.Mautic || {};
    window.Mautic.confirmHoldToConfirm = function (action, dialogTrigger) {
        Mautic.dismissConfirmation();
        mQuery(dialogTrigger).data("hold").confirmFromDialog();
    };
})();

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

Mautic.initFieldSliders();
