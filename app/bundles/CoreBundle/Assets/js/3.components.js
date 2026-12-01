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
    const target = event.target.closest('[data-data-table-expand], [data-data-table-expand-all], [data-data-table-sort], [data-data-table-cancel]');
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
    } else {
        table.querySelectorAll('tbody [data-data-table-select]:checked').forEach((input) => {
            input.checked = false;
            input.dispatchEvent(new Event('change', {bubbles: true}));
        });
        Mautic.updateDataTableSelection(table);
    }
});

document.addEventListener('change', (event) => {
    const table = event.target.closest('[data-data-table]');

    if (!table || !event.target.matches('[data-data-table-select-all]')) {
        return;
    }

    const checked = event.target.checked;
    table.querySelectorAll('tbody tr:not([hidden]) [data-data-table-select]:not(:disabled)').forEach((input) => {
        input.checked = checked;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    });
    Mautic.updateDataTableSelection(table);
});

mQuery(document).off('change.dataTable').on('change.dataTable', '[data-data-table-select]', function () {
    const table = this.closest('[data-data-table]');

    if (table) {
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

Mautic.initFieldSliders();
