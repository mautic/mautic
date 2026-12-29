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

Mautic.initQuantitySteppers = function () {
    const HOLD_DELAY = 400;
    const HOLD_INTERVAL = 80;
    const HOLD_FAST_INTERVAL = 40;
    const HOLD_FAST_AFTER = 10;
    const FLASH_DURATION = 400;
    const ROLL_DISTANCE = 10;
    const ROLL_IN = {duration: 200, easing: 'cubic-bezier(0.22, 1, 0.36, 1)'};
    const ROLL_OUT = {duration: 120, easing: 'cubic-bezier(0.4, 0, 1, 1)'};
    const ROLL_REPEAT = {duration: 90, easing: 'ease-out'};
    const SHAKE = [0, -4, 4, -2, 2, 0];
    const SHAKE_DURATION = 300;
    const state = new WeakMap();
    const activeRepeats = new Set();
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function parts(root) {
        return {
            input: root.querySelector('.quantity-stepper__value'),
            field: root.querySelector('.quantity-stepper__field'),
            display: root.querySelector('.quantity-stepper__display'),
        };
    }

    function info(root) {
        if (!state.has(root)) {
            state.set(root, {timer: null, repeating: false, flash: null});
        }

        return state.get(root);
    }

    function bounds(input) {
        return {
            min: input.min === '' ? -Infinity : Number(input.min),
            max: input.max === '' ? Infinity : Number(input.max),
        };
    }

    function stepOf(input) {
        return Math.max(1, Math.round(Number(input.step)) || 1);
    }

    function clamp(input, number) {
        const {min, max} = bounds(input);

        return Math.min(max, Math.max(min, number));
    }

    function stepBase(input) {
        const {min} = bounds(input);
        const initial = input.getAttribute('value');

        if (Number.isFinite(min)) {
            return min;
        }

        return initial !== null && initial.trim() !== '' && Number.isFinite(Number(initial)) ? Number(initial) : 0;
    }

    function snap(input, number, direction) {
        const {max} = bounds(input);
        const step = stepOf(input);
        const base = stepBase(input);
        const current = Number(input.value) || 0;
        const ratio = (clamp(input, number) - base) / step;
        const next = base + (direction < 0 ? Math.floor(ratio) : Math.ceil(ratio)) * step;

        return next > max ? Math.min(max, Math.max(next - step, current)) : next;
    }

    function fromGrid(input, number, delta) {
        const step = stepOf(input);
        const base = stepBase(input);
        const ratio = (number - base) / step;
        const anchor = base + (delta < 0 ? Math.ceil(ratio) : Math.floor(ratio)) * step;

        return anchor + delta;
    }

    function format(template, value) {
        return template.replace('%value%', value);
    }

    function fit(input) {
        const field = input.closest('.quantity-stepper__field');
        const current = Number(field.style.getPropertyValue('--quantity-stepper-digits')) || 2;

        field.style.setProperty('--quantity-stepper-digits', Math.max(current, input.value.length));
    }

    function sync(root) {
        const {input} = parts(root);
        const {min, max} = bounds(input);
        const current = Number(input.value);

        fit(input);
        root.querySelectorAll('[data-quantity-step]').forEach((button) => {
            const blocked = Number(button.dataset.quantityStep) < 0 ? current <= min : current >= max;
            button.setAttribute('aria-disabled', blocked ? 'true' : 'false');
            button.classList.toggle('disabled', blocked);
        });
    }

    function roll(root, direction, text) {
        const {display} = parts(root);
        const previous = display.querySelector('.quantity-stepper__digit:not(.quantity-stepper__digit--exit)');
        const entering = document.createElement('span');
        entering.className = 'quantity-stepper__digit';
        entering.textContent = text;

        display.querySelectorAll('.quantity-stepper__digit--exit').forEach((node) => node.remove());
        if (previous) {
            previous.classList.add('quantity-stepper__digit--exit');
        }
        display.appendChild(entering);

        const instant = reducedMotion.matches || root.classList.contains('is-limit') || !entering.animate;
        if (instant || direction === 0) {
            if (previous) {
                previous.remove();
            }

            return;
        }

        const repeating = info(root).repeating;
        const offset = direction * ROLL_DISTANCE;
        const enterTiming = Object.assign({fill: 'both'}, repeating ? ROLL_REPEAT : ROLL_IN);
        const exitTiming = Object.assign({fill: 'both'}, repeating ? ROLL_REPEAT : ROLL_OUT);

        entering.animate([{transform: `translateY(${offset}px)`, opacity: 0}, {transform: 'translateY(0)', opacity: 1}], enterTiming);
        if (previous) {
            previous.animate([{transform: 'translateY(0)', opacity: 1}, {transform: `translateY(${-offset}px)`, opacity: 0}], exitTiming).onfinish = () => previous.remove();
        }
    }

    function flashLimit(root) {
        const data = info(root);
        const {field} = parts(root);

        root.classList.add('is-limit');
        if (!reducedMotion.matches && field.animate) {
            field.animate(SHAKE.map((x) => ({transform: `translateX(${x}px)`})), {duration: SHAKE_DURATION, easing: 'ease-in-out'});
        }
        clearTimeout(data.flash);
        data.flash = setTimeout(() => root.classList.remove('is-limit'), FLASH_DURATION);
    }

    function announce(root, text) {
        root.querySelector('[data-quantity-announcement]').textContent = text;
    }

    function setValue(root, next) {
        const {input} = parts(root);
        const current = Number(input.value) || 0;
        const direction = Math.sign(next - current);

        input.value = next;
        roll(root, direction, String(next));
        sync(root);
        input.dispatchEvent(new Event('input', {bubbles: true}));
        input.dispatchEvent(new Event('change', {bubbles: true}));
        announce(root, String(next));
    }

    function change(root, delta, announceLimit = true) {
        const {input} = parts(root);
        if (input.disabled || input.readOnly) {
            return false;
        }

        const current = Number(input.value) || 0;
        const {min, max} = bounds(input);
        const atLimit = (delta < 0 && current <= min) || (delta > 0 && current >= max);
        const next = atLimit ? current : snap(input, fromGrid(input, current, delta), delta);

        if (next === current) {
            flashLimit(root);
            if (announceLimit) {
                announce(root, format(delta < 0 ? root.dataset.minMessage : root.dataset.maxMessage, delta < 0 ? min : max));
            }

            return false;
        }

        setValue(root, next);

        return true;
    }

    function stop(root) {
        const data = info(root);
        clearTimeout(data.timer);
        data.timer = null;
        data.repeating = false;
        activeRepeats.delete(root);
    }

    function start(root, direction) {
        const data = info(root);
        const step = stepOf(parts(root).input);
        let count = 0;
        const tick = () => {
            data.repeating = true;
            if (!root.isConnected || !change(root, direction * step)) {
                stop(root);

                return;
            }
            count++;
            data.timer = setTimeout(tick, count >= HOLD_FAST_AFTER ? HOLD_FAST_INTERVAL : HOLD_INTERVAL);
        };

        stop(root);
        change(root, direction * step);
        data.timer = setTimeout(tick, HOLD_DELAY);
        activeRepeats.add(root);
    }

    function rootOf(target) {
        return target.closest && target.closest('[data-quantity-stepper]');
    }

    document.addEventListener('pointerdown', (event) => {
        const button = event.target.closest('[data-quantity-step]');
        const root = button && rootOf(button);
        if (!root || button.disabled || event.button > 0) {
            return;
        }
        event.preventDefault();
        start(root, Number(button.dataset.quantityStep));
    });

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-quantity-step]');
        const root = button && rootOf(button);
        if (root && event.detail === 0 && !button.disabled) {
            change(root, Number(button.dataset.quantityStep) * (stepOf(parts(root).input)));
        }
    });

    ['pointerup', 'pointercancel'].forEach((type) => {
        document.addEventListener(type, (event) => {
            const root = rootOf(event.target);
            if (root) {
                stop(root);
            }
        }, true);
    });

    document.addEventListener('pointerleave', (event) => {
        const button = event.target.closest && event.target.closest('[data-quantity-step]');
        if (button && !button.contains(event.relatedTarget)) {
            stop(rootOf(button));
        }
    }, true);

    const stopActiveRepeats = () => activeRepeats.forEach((root) => stop(root));

    window.addEventListener('blur', stopActiveRepeats);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stopActiveRepeats();
        }
    });

    document.addEventListener('keydown', (event) => {
        const root = rootOf(event.target);
        if (!root) {
            return;
        }

        const button = event.target.closest('[data-quantity-step]');
        if (button) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                change(root, Number(button.dataset.quantityStep) * (stepOf(parts(root).input)));
            }

            return;
        }

        const {input} = parts(root);
        if (input.disabled || input.readOnly) {
            return;
        }

        const step = stepOf(input);
        const {min, max} = bounds(input);
        const deltas = {ArrowUp: step, ArrowDown: -step, PageUp: step * 10, PageDown: -step * 10};

        if (event.key in deltas) {
            event.preventDefault();
            change(root, deltas[event.key]);
        } else if ((event.key === 'Home' && Number.isFinite(min)) || (event.key === 'End' && Number.isFinite(max))) {
            event.preventDefault();
            const target = event.key === 'Home' ? min : snap(input, max, -1);
            if (input.value === '' || target !== Number(input.value)) {
                setValue(root, target);
            }
        }
    });

    document.addEventListener('change', (event) => {
        const root = rootOf(event.target);
        const {input} = root ? parts(root) : {};
        if (!root || event.target !== input) {
            return;
        }

        if (input.value === '') {
            roll(root, 0, '');
            sync(root);

            return;
        }

        const typed = clamp(input, Math.round(Number(input.value) || 0));
        const shown = parts(root).display.querySelector('.quantity-stepper__digit:not(.quantity-stepper__digit--exit)');
        if (String(typed) !== input.value || !shown || input.value !== shown.textContent) {
            input.value = typed;
            roll(root, 0, String(typed));
            sync(root);
        }
    });

    document.addEventListener('input', (event) => {
        const root = rootOf(event.target);
        if (root && event.target === parts(root).input) {
            fit(event.target);
        }
    });

    function init(node) {
        if (node.nodeType !== 1) {
            return;
        }
        if (node.matches('[data-quantity-stepper]')) {
            sync(node);
        }
        node.querySelectorAll('[data-quantity-stepper]').forEach(sync);
    }

    document.addEventListener('DOMContentLoaded', () => {
        init(document.body);
        new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach(init)))
            .observe(document.body, {childList: true, subtree: true});
    });
};

Mautic.initQuantitySteppers();

/**
 * Initialize data tables inside a container: sync selection, batch bar and zebra striping with the server-rendered state
 *
 * @param container Selector or element wrapping the data tables
 */
Mautic.initDataTable = function (container) {
    mQuery(container).find('[data-data-table]').addBack('[data-data-table]').each(function () {
        Mautic.updateDataTableSelection(this);
        Mautic.updateDataTableZebra(this);
        Mautic.updateDataTableExpandAll(this);
    });
};

Mautic.getDataTableRows = function (table) {
    return Array.from(table.querySelectorAll('tbody > tr[data-parent-row]'));
};

Mautic.getDataTableChildRow = function (row) {
    const button = row.querySelector('[data-data-table-expand]');

    return button ? document.getElementById(button.getAttribute('aria-controls')) : null;
};

Mautic.updateDataTableZebra = function (table) {
    Mautic.getDataTableRows(table).filter((row) => !row.hidden).forEach((row, index) => {
        row.classList.toggle('data-table__row--alt', index % 2 === 1);
    });
};

Mautic.setDataTableRowExpanded = function (table, row, expanded) {
    const button = row.querySelector('[data-data-table-expand]');
    const child = Mautic.getDataTableChildRow(row);

    if (!button || !child) {
        return;
    }

    button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    button.setAttribute('aria-label', table.dataset[expanded ? 'labelCollapse' : 'labelExpand']);
    row.classList.toggle('data-table__row--expanded', expanded);
    child.hidden = row.hidden || !expanded;
};

Mautic.updateDataTableExpandAll = function (table) {
    const button = table.querySelector('[data-data-table-expand-all]');

    if (!button) {
        return;
    }

    const buttons = Array.from(table.querySelectorAll('[data-data-table-expand]'));
    const allExpanded = buttons.length > 0 && buttons.every((item) => item.getAttribute('aria-expanded') === 'true');

    button.setAttribute('aria-expanded', allExpanded ? 'true' : 'false');
    button.setAttribute('aria-label', table.dataset[allExpanded ? 'labelCollapseAll' : 'labelExpandAll']);
};

Mautic.setDataTableInputsChecked = function (table, inputs, checked) {
    table.dataset.bulkSelecting = 'true';
    inputs.forEach((input) => {
        input.checked = checked;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    });
    delete table.dataset.bulkSelecting;
    Mautic.updateDataTableSelection(table);
};

Mautic.updateDataTableSelection = function (table) {
    const checkboxes = Array.from(table.querySelectorAll('tbody [data-data-table-select]'));

    checkboxes.forEach((input) => {
        input.closest('tr').classList.toggle('data-table__row--selected', input.checked);
    });

    if (table.dataset.selection !== 'multi') {
        return;
    }

    const selected = checkboxes.filter((input) => input.checked && !input.disabled).length;
    const selectable = checkboxes.filter((input) => !input.disabled && !input.closest('tr').hidden);
    const visibleSelected = selectable.filter((input) => input.checked).length;
    const selectAll = table.querySelector('[data-data-table-select-all]');
    const batch = table.querySelector('.data-table__batch-actions');

    if (selectAll) {
        selectAll.checked = selectable.length > 0 && visibleSelected === selectable.length;
        selectAll.indeterminate = visibleSelected > 0 && visibleSelected < selectable.length;
    }

    if (batch) {
        batch.hidden = selected === 0;
        batch.querySelector('.data-table__batch-summary').textContent = (selected === 1 ? table.dataset.labelSelectedOne : table.dataset.labelSelected).replace('99999', selected);
    }
};

Mautic.sortDataTable = function (table, button) {
    const th = button.closest('th');
    const direction = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : (th.getAttribute('aria-sort') === 'descending' ? 'none' : 'ascending');
    const index = Array.from(th.parentNode.children).indexOf(th);
    const body = table.querySelector('tbody');
    const anchor = body.querySelector('.data-table__empty-row');
    const rows = Mautic.getDataTableRows(table);

    rows.forEach((row, position) => {
        row.dataset.position = row.dataset.position || position;
    });

    table.querySelectorAll('thead th[aria-sort]').forEach((header) => header.setAttribute('aria-sort', 'none'));
    th.setAttribute('aria-sort', direction);

    const value = (row) => row.children[index].dataset.sortValue;
    const factor = direction === 'descending' ? -1 : 1;

    rows.sort((a, b) => {
        if (direction === 'none') {
            return a.dataset.position - b.dataset.position;
        }

        return factor * value(a).localeCompare(value(b), undefined, {numeric: true, sensitivity: 'base'});
    });

    rows.forEach((row) => {
        body.insertBefore(row, anchor);
        const child = Mautic.getDataTableChildRow(row);
        if (child) {
            body.insertBefore(child, anchor);
        }
    });

    Mautic.updateDataTableZebra(table);
};

Mautic.filterDataTable = function (table, query) {
    const needle = query.trim().toLowerCase();
    let visible = 0;

    Mautic.getDataTableRows(table).forEach((row) => {
        const match = needle === '' || row.textContent.toLowerCase().includes(needle);
        const child = Mautic.getDataTableChildRow(row);
        row.hidden = !match;
        if (child && !match) {
            child.hidden = true;
        } else if (child && match) {
            child.hidden = row.querySelector('[data-data-table-expand]').getAttribute('aria-expanded') !== 'true';
        }
        visible += match ? 1 : 0;
    });

    const emptyRow = table.querySelector('.data-table__empty-row');

    if (emptyRow) {
        emptyRow.hidden = visible > 0;
    }
    Mautic.updateDataTableZebra(table);
    Mautic.updateDataTableSelection(table);
};

document.addEventListener('click', (event) => {
    const target = event.target.closest('[data-data-table-expand], [data-data-table-expand-all], [data-data-table-sort], [data-data-table-server-sort], [data-data-table-cancel]');
    const table = target && target.closest('[data-data-table]');

    if (!table) {
        return;
    }

    if (target.matches('[data-data-table-expand]')) {
        Mautic.setDataTableRowExpanded(table, target.closest('tr'), target.getAttribute('aria-expanded') !== 'true');
        Mautic.updateDataTableExpandAll(table);
    } else if (target.matches('[data-data-table-expand-all]')) {
        const expand = target.getAttribute('aria-expanded') !== 'true';
        Mautic.getDataTableRows(table).forEach((row) => Mautic.setDataTableRowExpanded(table, row, expand));
        Mautic.updateDataTableExpandAll(table);
    } else if (target.matches('[data-data-table-sort]')) {
        Mautic.sortDataTable(table, target);
    } else if (target.matches('[data-data-table-server-sort]')) {
        if (!event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            Mautic.reorderTableData(target.dataset.sortList, target.dataset.sortField, 'list', target.dataset.target);
        }
    } else {
        Mautic.setDataTableInputsChecked(table, Array.from(table.querySelectorAll('tbody [data-data-table-select]:checked')), false);
        table.querySelector('[data-data-table-select-all]')?.focus();
    }
});

document.addEventListener('change', (event) => {
    const table = event.target.closest('[data-data-table]');

    if (!table || !event.target.matches('[data-data-table-select-all]')) {
        return;
    }

    const inputs = Array.from(table.querySelectorAll('tbody tr:not([hidden]) [data-data-table-select]:not(:disabled)'));
    Mautic.setDataTableInputsChecked(table, inputs, event.target.checked);
});

mQuery(document).off('change.dataTable').on('change.dataTable', '[data-data-table-select]', function () {
    const table = this.closest('[data-data-table]');

    if (table && table.dataset.bulkSelecting !== 'true') {
        Mautic.updateDataTableSelection(table);
    }
});

document.addEventListener('input', (event) => {
    const table = event.target.closest('[data-data-table]');

    if (table && event.target.matches('[data-data-table-search]')) {
        Mautic.filterDataTable(table, event.target.value);
    }
});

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
            if (!checked || !checked.offsetWidth) {
                return;
            }
            control.style.setProperty('--segmented-control-x', checked.offsetLeft + 'px');
            control.style.setProperty('--segmented-control-width', checked.offsetWidth + 'px');
            control.classList.add('is-initialized');

            if (control.scrollWidth > control.clientWidth) {
                const padding = window.getComputedStyle(control);
                const paddingLeft = parseFloat(padding.paddingLeft);
                const paddingRight = parseFloat(padding.paddingRight);
                const checkedLeft = checked.offsetLeft;
                const checkedRight = checkedLeft + checked.offsetWidth;
                const visibleLeft = control.scrollLeft + paddingLeft;
                const visibleRight = control.scrollLeft + control.clientWidth - paddingRight;

                if (checkedLeft < visibleLeft) {
                    control.scrollLeft = checkedLeft - paddingLeft;
                } else if (checkedRight > visibleRight) {
                    control.scrollLeft = checkedRight - control.clientWidth + paddingRight;
                }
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
                input.focus();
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
