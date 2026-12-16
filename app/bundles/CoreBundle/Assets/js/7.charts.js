//set global Chart defaults
if (typeof Chart != 'undefined') {
    // configure global Chart options
    Chart.defaults.elements.line.borderWidth = 2.5;
    Chart.defaults.elements.line.fill = true;
    Chart.defaults.elements.line.cubicInterpolationMode = 'monotone';
    Chart.defaults.elements.bar.borderRadius = 4;
    Chart.defaults.elements.bar.borderSkipped = false;
    Chart.defaults.elements.point.radius = 0;
    Chart.defaults.elements.point.hoverRadius = 6;
    Chart.defaults.elements.point.hitRadius = 20;
    Chart.defaults.elements.point.hoverBorderWidth = 3;
    Chart.defaults.plugins.tooltip.backgroundColor = '#161616';
    Chart.defaults.plugins.tooltip.padding = 12;
    Chart.defaults.plugins.tooltip.cornerRadius = 4;
    Chart.defaults.plugins.tooltip.boxPadding = 4;
    Chart.defaults.plugins.tooltip.usePointStyle = true;
    Chart.defaults.plugins.legend.labels.font = {size: 11};
    Chart.defaults.plugins.legend.labels.boxWidth = 8;
    Chart.defaults.plugins.legend.labels.boxHeight = 8;
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
    Chart.defaults.plugins.legend.labels.pointStyle = 'circle';
    const flatLegendLabels = (generateLabels) => function(chart) {
        return generateLabels.call(this, chart).map((label) => {
            if (chart.config.type === 'line') {
                label.fillStyle = label.strokeStyle;
            }
            label.lineWidth = 0;
            return label;
        });
    };
    Chart.defaults.plugins.legend.labels.generateLabels = flatLegendLabels(Chart.defaults.plugins.legend.labels.generateLabels);
    ['doughnut', 'pie'].forEach((type) => {
        const {labels} = Chart.overrides[type].plugins.legend;
        labels.generateLabels = flatLegendLabels(labels.generateLabels);
    });
    Chart.defaults.maintainAspectRatio = false;
    Chart.defaults.scale.ticks.padding = 10;
}

/**
 * Render the chart.js charts
 *
 * @param mQuery|string scope
 */
Mautic.renderCharts = function(scope) {
    var charts = [];
    if (!Mautic.chartObjects) Mautic.chartObjects = [];

    if (mQuery.type(scope) === 'string') {
        charts = mQuery(scope).find('canvas.chart');
    } else if (scope) {
        charts = scope.find('canvas.chart');
    } else {
        charts = mQuery('canvas.chart');
    }

    if (charts.length) {
        charts.each(function(index, canvas) {
            canvas = mQuery(canvas);
            if (!canvas.hasClass('chart-rendered')) {
                if (canvas.hasClass('line-chart')) {
                    Mautic.renderLineChart(canvas)
                } else if (canvas.hasClass('pie-chart')) {
                    Mautic.renderPieChart(canvas)
                } else if (canvas.hasClass('bar-chart')) {
                    Mautic.renderBarChart(canvas)
                } else if (canvas.hasClass('liefechart-bar-chart')) {
                    Mautic.renderLifechartBarChart(canvas)
                } else if (canvas.hasClass('simple-bar-chart')) {
                    Mautic.renderSimpleBarChart(canvas)
                } else if (canvas.hasClass('horizontal-bar-chart')) {
                    Mautic.renderHorizontalBarChart(canvas)
                } else if (canvas.hasClass('funnel-chart')) {
                    Mautic.renderFunnelChart(canvas)
                } else if (canvas.hasClass('hour-chart')) {
                    Mautic.renderHourChart(canvas)
                }
            }
            canvas.addClass('chart-rendered');
        });
    }
};

Mautic.chartGridStyle = {color: 'rgba(0, 0, 0, 0.06)', drawTicks: false};

Mautic.chartAxisBorder = {display: false, dash: [3, 3]};

Mautic.chartGradientFill = (datasets) => {
  datasets.forEach((dataset) => {
    const color = String(dataset.borderColor);
    if (!color.startsWith('rgba(') || !color.includes(',')) {
      return;
    }
    dataset.pointBackgroundColor = color;
    dataset.backgroundColor = ({chart}) => {
      const area = chart.chartArea;
      if (!area) {
        return;
      }
      const gradient = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
      const colorWithoutAlpha = color.slice(0, color.lastIndexOf(','));
      gradient.addColorStop(0, `${colorWithoutAlpha},0.35)`);
      gradient.addColorStop(1, `${colorWithoutAlpha},0)`);
      return gradient;
    };
  });
};

Mautic.chartTickLabel = (scale, value) => scale.getLabelForValue(value);

Mautic.chartYAxisTicks = (scale) => {
  scale.ticks = [scale.min, scale.min + (scale.max - scale.min) / 2, scale.max].map((value) => ({value}));
};

Mautic.chartYAxisTickLabel = (value, index, values) => {
  if (index === 0 || index === values.length - 1) {
    return value;
  }
  if (/^\d+\.5$/.test(value.toString())) {
    return '';
  }
  if (index === Math.floor(values.length / 2)) {
    return value !== 0.5 ? value : '';
  }
  return '';
};

/**
 * Render the chart.js line chart
 *
 * @param mQuery element canvas
 */
Mautic.renderLineChart = function(canvas) {
    var data = JSON.parse(canvas.text());
    if (!data.labels.length || !data.datasets.length) return;
    Mautic.chartGradientFill(data.datasets);
    var chart = new Chart(canvas, {
        type: 'line',
        data: data,
        options: {
            interaction: {
                mode: 'index',
                intersect: false
            },
            layout: {padding: {top: 8}},
            scales: {
                x: {
                    grid: {
                        display: false
                    },
                    ticks: {
                        maxRotation: 0,
                        callback: function(value, index, values) {
                            if (index === 0 || index === values.length - 1) {
                                return Mautic.chartTickLabel(this, value);
                            }
                            return '';
                        }
                    }
                },
                y: {
                    beginAtZero: true,
                    afterBuildTicks: Mautic.chartYAxisTicks,
                    border: Mautic.chartAxisBorder,
                    grid: Mautic.chartGridStyle,
                    ticks: {
                        callback: Mautic.chartYAxisTickLabel
                    }
                }
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

Mautic.renderHourChart = function(canvas) {
    const data = JSON.parse(canvas.text());
    Mautic.chartGradientFill(data.datasets);
    const chart = new Chart(canvas, {
        type: 'line',
        data,
        options: {
            interaction: {mode: 'index', intersect: false},
            layout: {padding: {top: 8}},
            scales: {
                x: {
                    grid: {display: false},
                    ticks: {
                        autoSkip: true,
                        maxTicksLimit: 6,
                        maxRotation: 0,
                        callback: function(value) {
                            return Mautic.chartTickLabel(this, value).split(' - ')[0];
                        }
                    }
                },
                y: {
                    beginAtZero: true,
                    afterBuildTicks: Mautic.chartYAxisTicks,
                    border: Mautic.chartAxisBorder,
                    grid: Mautic.chartGridStyle,
                    ticks: {
                        callback: Mautic.chartYAxisTickLabel
                    }
                }
            }
        }
    });
    Mautic.chartObjects.push(chart);
};


/**
 * Render the chart.js pie chart
 *
 * @param mQuery element canvas
 */
Mautic.renderPieChart = function(canvas) {
    var data = JSON.parse(canvas.text());
    const options = {};
    var disableLegend = canvas.attr('data-disable-legend');
    if (typeof disableLegend !== 'undefined' && disableLegend !== false) {
        options.plugins = {legend: {display: false}};
    }
    var chart = new Chart(canvas, {
        type: 'pie',
        data: data,
        options: options
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Render the chart.js bar chart
 *
 * @param mQuery element canvas
 */
Mautic.renderBarChart = function(canvas) {
    var data = JSON.parse(canvas.text());
    var chart = new Chart(canvas, {
        type: 'bar',
        data: data,
        options: {
            interaction: {
                mode: 'index',
                intersect: true
            },
            datasets: {
                bar: {barPercentage: 0.9}
            },
            scales: {
                x: {border: {display: false}, grid: {display: false}},
                y: {border: Mautic.chartAxisBorder, grid: Mautic.chartGridStyle, ticks: {maxTicksLimit: 4}}
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Render the chart.js bar chart
 *
 * @param mQuery element canvas
 */
Mautic.renderLifechartBarChart = function(canvas) {
    var canvasWidth = mQuery(canvas).parent().width();
    var barWidth    = (canvasWidth < 300) ? 5 : 25;
    var data = JSON.parse(canvas.text());
    var chart = new Chart(canvas, {
        type: 'bar',
        data: data,
        options: {
            interaction: {
                mode: 'index',
                intersect: true
            },
            datasets: {
                bar: {barThickness: barWidth}
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Render the chart.js simple bar chart
 *
 * @param mQuery element canvas
 */
Mautic.renderSimpleBarChart = function(canvas) {
    var data = JSON.parse(canvas.text());
    var chart = new Chart(canvas, {
        type: 'bar',
        data: data,
        options: {
            scales: {
                x: {
                    stacked: false,
                    ticks: {font: {size: 9}},
                    grid: {display: false}
                },
                y: {
                    display: false,
                    stacked: false,
                    beginAtZero: true,
                    ticks: {display: false},
                    grid: {display: false}
                }
            },
            plugins: {
                legend: {display: false}
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Render the chart.js funnel chart
 *
 * @param mQuery element canvas
 */
Mautic.renderFunnelChart = function(canvas) {
    const data = JSON.parse(canvas.text());
    const values = data.datasets[0].data;
    const labels = data.labels;
    const max = Math.max(...values);
    const themed = getComputedStyle(canvas[0]);
    const textPrimary = themed.getPropertyValue('--text-primary').trim();
    const textSecondary = themed.getPropertyValue('--text-secondary').trim();
    const brightness = (hex) => {
        const value = parseInt(hex.replace('#', ''), 16);
        return ((value >> 16) * 299 + ((value >> 8) & 255) * 587 + (value & 255) * 114) / 1000;
    };
    const darkTheme = brightness(textPrimary) > 128;
    const palette = darkTheme
        ? ['#a6c8ff', '#78a9ff', '#4589ff', '#3a7bf0']
        : ['#0f62fe', '#0043ce', '#002d9c', '#001d6c', '#001141'];
    const color = (i) => palette[Math.min(i, palette.length - 1)];
    const gap = 4;
    const bounds = (bar) => {
        const props = bar.getProps(['x', 'y', 'base', 'width'], true);
        const [top, bottom] = [props.y, props.base].sort((a, b) => a - b);
        return {left: props.x - props.width / 2, right: props.x + props.width / 2, top, bottom};
    };
    const funnel = {
        id: 'funnel',
        beforeDatasetsDraw(chart) {
            const {ctx} = chart;
            const bars = chart.getDatasetMeta(0).data;
            ctx.save();
            bars.forEach((bar, i) => {
                const current = bounds(bar);
                const height = current.bottom - current.top;
                const next = i < bars.length - 1 ? bounds(bars[i + 1]) : {top: current.top + height * 0.325, bottom: current.bottom - height * 0.325};
                const right = current.right - gap;
                const middle = (current.left + right) / 2;
                const path = new Path2D();
                path.moveTo(current.left, current.top);
                path.bezierCurveTo(middle, current.top, middle, next.top, right, next.top);
                path.lineTo(right, next.bottom);
                path.bezierCurveTo(middle, next.bottom, middle, current.bottom, current.left, current.bottom);
                path.closePath();
                ctx.fillStyle = color(i);
                ctx.fill(path);
                bar.inRange = (x, y) => ctx.isPointInPath(path, x * chart.currentDevicePixelRatio, y * chart.currentDevicePixelRatio);
            });
            ctx.restore();
        },
        afterDatasetsDraw(chart) {
            const {ctx, chartArea} = chart;
            const family = Chart.defaults.font.family;
            ctx.save();
            ctx.textBaseline = 'top';
            ctx.textAlign = 'left';
            chart.getDatasetMeta(0).data.forEach((bar, i) => {
                const {left, right} = bounds(bar);
                const x = left + (i ? 10 : 0);
                const width = right - x - gap;
                ctx.save();
                ctx.beginPath();
                ctx.rect(x, chartArea.top, width, 40);
                ctx.clip();
                ctx.fillStyle = textPrimary;
                ctx.font = `600 16px ${family}`;
                ctx.fillText(values[i].toLocaleString(), x, chartArea.top);
                ctx.fillStyle = textSecondary;
                ctx.font = `12px ${family}`;
                const share = i && values[i - 1] ? ` · ${Math.round(values[i] / values[i - 1] * 100)}%` : '';
                let name = labels[i];
                while (name.length > 1 && ctx.measureText(name + share).width > width) {
                    name = `${name.slice(0, -2).trimEnd()}…`;
                }
                const text = name + share;
                ctx.fillText(text, x, chartArea.top + 22);
                ctx.restore();
            });
            ctx.restore();
        }
    };
    const chart = new Chart(canvas, {
        type: 'bar',
        plugins: [funnel],
        data: {
            labels: labels,
            datasets: [{
                label: data.datasets[0].label,
                data: values.map((value) => [-value / 2, value / 2]),
                backgroundColor: 'transparent',
                categoryPercentage: 1,
                barPercentage: 1
            }]
        },
        options: {
            layout: {padding: {top: 10}},
            scales: {
                x: {display: false},
                y: {display: false, min: -max * 0.51, max: max * 0.8}
            },
            plugins: {
                legend: {display: false},
                tooltip: {
                    displayColors: false,
                    callbacks: {
                        title: (items) => labels[items[0].dataIndex],
                        label: (context) => `${data.datasets[0].label}: ${values[context.dataIndex].toLocaleString()}`
                    }
                }
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Render the chart.js horizontal bar chart
 *
 * @param mQuery element canvas
 */
Mautic.renderHorizontalBarChart = function(canvas) {
    var data = JSON.parse(canvas.text());
    var chart = new Chart(canvas, {
        type: 'bar',
        data: data,
        options: {
            indexAxis: 'y',
            datasets: {
                bar: {barPercentage: 0.5}
            },
            scales: {
                x: {
                    display: true,
                    stacked: false,
                    beginAtZero: true,
                    grid: {display: false},
                    ticks: {font: {size: 8}, stepSize: 5}
                },
                y: {
                    stacked: false,
                    grid: {display: false},
                    ticks: {font: {size: 9}}
                }
            },
            plugins: {
                legend: {display: false},
                tooltip: {
                    bodyFont: {size: 9},
                    bodySpacing: 0,
                    callbacks: {
                        title: () => '',
                        label: (context) => `${context.parsed.x}: ${context.label}`
                    }
                }
            }
        }
    });
    Mautic.chartObjects.push(chart);
};

/**
 * Initialize graph date range selectors
 */
Mautic.initDateRangePicker = function (fromId, toId) {
    var dateFrom = mQuery(fromId);
    var dateTo = mQuery(toId);

    if (dateFrom.length && dateTo.length) {
        dateFrom.datetimepicker({
            format: 'M j, Y',
            onShow: function (ct) {
                this.setOptions({
                    maxDate: dateTo.val() ? new Date(dateTo.val()) : false
                });
            },
            timepicker: false,
            scrollMonth: false,
            scrollInput: false
        });

        dateTo.datetimepicker({
            format: 'M j, Y',
            onShow: function (ct) {
                this.setOptions({
                    maxDate: new Date(),
                    minDate: dateFrom.val() ? new Date(dateFrom.val()) : false
                });
            },
            timepicker: false,
            scrollMonth: false,
            scrollInput: false
        });
    }
};

Mautic.setDateRange = (option) => {
  const today = new Date();
  const dayInMilliseconds = 24 * 60 * 60 * 1000;
  let fromDate;
  let toDate;

  switch (option) {
    case 'today':
      fromDate = today;
      toDate = today;
      break;
    case 'yesterday':
      fromDate = new Date(today.getTime() - dayInMilliseconds);
      toDate = fromDate;
      break;
    default:
      if (typeof option !== 'number') {
        console.error('Invalid date range option.');

        return;
      }

      fromDate = new Date(today.getTime() - (option * dayInMilliseconds));
      toDate = today;
  }

  const dateFromInput = document.getElementById('daterange_date_from');
  const dateToInput = document.getElementById('daterange_date_to');
  const applyButton = document.getElementById('daterange_apply');

  if (!dateFromInput || !dateToInput || !applyButton) {
    console.error('Date range inputs are missing.');

    return;
  }

  dateFromInput.value = Mautic.formatDate(fromDate);
  dateToInput.value = Mautic.formatDate(toDate);
  applyButton.click();
};

Mautic.formatDate = (date) => {
  const monthNames = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec'
  ];

  return `${monthNames[date.getMonth()]} ${date.getDate()}, ${date.getFullYear()}`;
};

document.addEventListener('click', (event) => {
  if (!(event.target instanceof Element)) {
    return;
  }

  const dateRangeTrigger = event.target.closest('[data-date-range-option]');

  if (!dateRangeTrigger) {
    return;
  }

  event.preventDefault();

  const option = dateRangeTrigger.dataset.dateRangeOption;
  const dateRangeOption = /^\d+$/.test(option) ? Number(option) : option;

  Mautic.setDateRange(dateRangeOption);
});

/**
 * Helper function to timeframe based graphs
 *
 * @param element
 * @param action
 * @param query
 * @param callback
 */
Mautic.getChartData = function(element, action, query, callback) {
    var element = mQuery(element);
    var wrapper = element.closest('ul');
    var button  = mQuery('#time-scopes .button-label');
    wrapper.find('a').removeClass('bg-primary text-on-color');
    element.addClass('bg-primary text-on-color');
    button.text(element.text());

    // Append action
    query = query + '&action=' + action;

    mQuery.ajax({
        showLoadingBar: true,
        url: mauticAjaxUrl,
        type: 'POST',
        data: query,
        dataType: "json",
        success: function (response) {
            if (response.success) {
                Mautic.stopPageLoadingBar();
                if (typeof callback == 'function') {
                    callback(response);
                } else if(typeof window["Mautic"][callback] !== 'undefined') {
                    window["Mautic"][callback].apply('window', [response]);
                }
            }
        },
        error: function (request, textStatus, errorThrown) {
            Mautic.processAjaxError(request, textStatus, errorThrown);
        }
    });
};

/**
 * Emulates empty data object if doughnut/pie chart data are empty.
 *
 *
 * @param data
 */
Mautic.emulateNoDataForPieChart = function (data) {
    var dataEmpty = true;
    mQuery.each(data, function (i, part) {
        if (part.value) {
            dataEmpty = false;
        }
    });
    if (dataEmpty) {
        data = [{
            value: 1,
            color: "#efeeec",
            highlight: "#EBEBEB",
            label: "No data"
        }];
    }
    return data;
};
