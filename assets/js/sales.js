/** Builds the sales dashboard charts, product ranking, and transaction controls. */
(function () {
  var dataElement = document.getElementById('salesDashboardData');
  if (!dataElement) return;

  var dashboardData;
  try {
    dashboardData = JSON.parse(dataElement.textContent || '{}');
  } catch (error) {
    console.error('Sales dashboard data could not be read.', error);
    return;
  }

  var colors = [
    '#74523a',
    '#b78c63',
    '#c9ad8f',
    '#8a9b79',
    '#9c746c',
    '#d2bd8c',
    '#607a79',
    '#a8a095',
  ];
  var money = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
  });
  var trendCanvas = document.getElementById('salesTrendChart');
  var categoryCanvas = document.getElementById('salesCategoryChart');
  var trendSummary = document.getElementById('salesTrendSummary');
  var trendDataPoints = document.getElementById('salesTrendDataPoints');
  var trendChart = null;
  var categoryChart = null;

  /** Parses a stored calendar date without converting it through the browser timezone. */
  function parseCalendarDate(value) {
    var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value || ''));
    if (!match) return null;
    var year = Number(match[1]);
    var month = Number(match[2]);
    var day = Number(match[3]);
    var date = new Date(0);
    date.setUTCHours(0, 0, 0, 0);
    date.setUTCFullYear(year, month - 1, day);
    if (
      date.getUTCFullYear() !== year ||
      date.getUTCMonth() !== month - 1 ||
      date.getUTCDate() !== day
    ) {
      return null;
    }
    return { key: match[0], date: date };
  }

  function calendarDateKey(date) {
    return (
      String(date.getUTCFullYear()).padStart(4, '0') +
      '-' +
      String(date.getUTCMonth() + 1).padStart(2, '0') +
      '-' +
      String(date.getUTCDate()).padStart(2, '0')
    );
  }

  function calendarDateLabel(date, options) {
    var formatOptions = Object.assign({ timeZone: 'UTC' }, options);
    return date.toLocaleDateString('en-PH', formatOptions);
  }

  /** Creates an hourly single-day series or one daily bucket per selected date. */
  function trendBuckets() {
    var singleDay = dashboardData.dateFrom === dashboardData.dateTo;
    var selectedDate = parseCalendarDate(dashboardData.dateFrom);
    if (!selectedDate || !parseCalendarDate(dashboardData.dateTo)) return [];

    if (singleDay) {
      var hourlyBuckets = new Map();
      (dashboardData.hourlyTrend || []).forEach(function (point) {
        var hour = Number(point.hour);
        if (!Number.isInteger(hour) || hour < 0 || hour > 23) return;
        hourlyBuckets.set(hour, {
          sales: Number(point.sales) || 0,
          orders: Number(point.orders) || 0,
        });
      });
      return Array.from({ length: 24 }, function (_, hour) {
        var bucket = hourlyBuckets.get(hour) || { sales: 0, orders: 0 };
        var timeLabel = new Date(Date.UTC(2000, 0, 1, hour)).toLocaleTimeString('en-PH', {
          hour: 'numeric',
          timeZone: 'UTC',
        });
        return {
          label: timeLabel,
          fullLabel:
            calendarDateLabel(selectedDate.date, {
              month: 'long',
              day: 'numeric',
              year: 'numeric',
            }) +
            ' · ' +
            timeLabel,
          sales: bucket.sales,
          orders: bucket.orders,
        };
      });
    }

    var dailyBuckets = new Map();
    (dashboardData.dailyTrend || []).forEach(function (point) {
      var date = parseCalendarDate(point.date);
      if (!date || date.key < dashboardData.dateFrom || date.key > dashboardData.dateTo) return;
      dailyBuckets.set(date.key, {
        sales: Number(point.sales) || 0,
        orders: Number(point.orders) || 0,
      });
    });
    var rangeEnd = parseCalendarDate(dashboardData.dateTo);
    if (!rangeEnd || selectedDate.date > rangeEnd.date) return [];
    var spansYears = selectedDate.date.getUTCFullYear() !== rangeEnd.date.getUTCFullYear();
    var buckets = [];
    for (
      var timestamp = selectedDate.date.getTime();
      timestamp <= rangeEnd.date.getTime();
      timestamp += 86400000
    ) {
      var date = new Date(timestamp);
      var key = calendarDateKey(date);
      var bucket = dailyBuckets.get(key) || { sales: 0, orders: 0 };
      buckets.push({
        label: calendarDateLabel(date, {
          month: 'short',
          day: 'numeric',
          year: spansYears ? '2-digit' : undefined,
        }),
        fullLabel: calendarDateLabel(date, {
          month: 'long',
          day: 'numeric',
          year: 'numeric',
        }),
        sales: bucket.sales,
        orders: bucket.orders,
      });
    }
    return buckets;
  }

  /** Rebuilds the sales trend chart and its accessible text summary. */
  function renderTrend() {
    var buckets = trendBuckets();
    var hasRecordedRevenue = buckets.some(function (bucket) {
      return bucket.sales > 0;
    });
    var totalOrders = buckets.reduce(function (sum, bucket) {
      return sum + bucket.orders;
    }, 0);
    var totalSales = buckets.reduce(function (sum, bucket) {
      return sum + bucket.sales;
    }, 0);
    var singleDay = dashboardData.dateFrom === dashboardData.dateTo;
    var periodLabel = singleDay ? 'hour' : 'date';
    var usesOrderCount =
      !hasRecordedRevenue &&
      totalOrders > 0;
    if (trendDataPoints) {
      trendDataPoints.replaceChildren();
      buckets.forEach(function (bucket) {
        var item = document.createElement('li');
        item.textContent = usesOrderCount
          ? bucket.fullLabel +
            ': ' +
            bucket.orders +
            ' confirmed order' +
            (bucket.orders === 1 ? '' : 's') +
            '.'
          : bucket.fullLabel +
            ': ' +
            money.format(bucket.sales) +
            ' across ' +
            bucket.orders +
            ' confirmed order' +
            (bucket.orders === 1 ? '' : 's') +
            '.';
        trendDataPoints.appendChild(item);
      });
    }
    if (trendSummary) {
      if (!buckets.length) {
        trendSummary.textContent = 'The selected date range is invalid or has no chart intervals.';
      } else if (!totalOrders) {
        trendSummary.textContent = 'No confirmed orders were recorded in this date range.';
      } else if (usesOrderCount) {
        var activeOrderBuckets = buckets.filter(function (bucket) {
          return bucket.orders > 0;
        });
        var peakOrderBucket = activeOrderBuckets.reduce(function (peak, bucket) {
          return bucket.orders > peak.orders ? bucket : peak;
        }, activeOrderBuckets[0]);
        trendSummary.textContent =
          totalOrders +
          ' confirmed order' +
          (totalOrders === 1 ? '' : 's') +
          ' recorded across ' +
          activeOrderBuckets.length +
          ' ' +
          periodLabel +
          (activeOrderBuckets.length === 1 ? '' : 's') +
          '. Revenue totals were not recorded. Peak activity: ' +
          peakOrderBucket.fullLabel +
          ' with ' +
          peakOrderBucket.orders +
          ' confirmed order' +
          (peakOrderBucket.orders === 1 ? '' : 's') +
          '.';
      } else {
        var activeSalesBuckets = buckets.filter(function (bucket) {
          return bucket.sales > 0;
        });
        var peakBucket = activeSalesBuckets.reduce(function (peak, bucket) {
          return bucket.sales > peak.sales ? bucket : peak;
        }, activeSalesBuckets[0]);
        trendSummary.textContent =
          'Total sales: ' +
          money.format(totalSales) +
          ' across ' +
          totalOrders +
          ' confirmed order' +
          (totalOrders === 1 ? '' : 's') +
          '. Sales were recorded on ' +
          activeSalesBuckets.length +
          ' ' +
          periodLabel +
          (activeSalesBuckets.length === 1 ? '' : 's') +
          '. Peak ' +
          (singleDay ? 'hour' : 'date') +
          ': ' +
          peakBucket.fullLabel +
          ' with ' +
          money.format(peakBucket.sales) +
          ' and ' +
          peakBucket.orders +
          ' confirmed order' +
          (peakBucket.orders === 1 ? '' : 's') +
          '.';
      }
    }
    if (!trendCanvas || typeof window.Chart !== 'function') return;
    if (trendChart) trendChart.destroy();
    trendChart = new window.Chart(trendCanvas, {
      type: 'line',
      data: {
        labels: buckets.map(function (bucket) {
          return bucket.label;
        }),
        datasets: [
          {
            label: usesOrderCount ? 'Confirmed orders' : 'Total sales (PHP)',
            data: buckets.map(function (bucket) {
              return usesOrderCount ? bucket.orders : bucket.sales;
            }),
            borderColor: '#74523a',
            backgroundColor: 'rgba(116, 82, 58, 0.12)',
            pointBackgroundColor: '#74523a',
            pointBorderColor: '#fffdf9',
            pointBorderWidth: 2,
            pointRadius: 4,
            pointHoverRadius: 6,
            fill: true,
            tension: 0.28,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            display: true,
            position: 'top',
            align: 'start',
            labels: { color: '#79695b', usePointStyle: true, boxWidth: 8, boxHeight: 8 },
          },
          tooltip: {
            callbacks: {
              title: function (items) {
                var bucket = buckets[items[0].dataIndex];
                return bucket.fullLabel;
              },
              label: function (context) {
                var bucket = buckets[context.dataIndex];
                return usesOrderCount
                  ? 'Confirmed orders: ' + bucket.orders
                  : [
                      'Total sales: ' + money.format(context.parsed.y),
                      'Confirmed orders: ' + bucket.orders,
                    ];
              },
            },
          },
        },
        scales: {
          x: {
            grid: { display: false },
            ticks: { color: '#79695b', maxRotation: 0, autoSkip: true, maxTicksLimit: 9 },
            title: {
              display: true,
              text: singleDay ? 'Hour of day' : 'Transaction date',
              color: '#79695b',
            },
          },
          y: {
            beginAtZero: true,
            grid: { color: 'rgba(105, 82, 62, 0.09)' },
            title: {
              display: true,
              text: usesOrderCount ? 'Confirmed orders' : 'Sales (PHP)',
              color: '#79695b',
            },
            ticks: {
              color: '#79695b',
              precision: usesOrderCount ? 0 : undefined,
              callback: function (value) {
                return usesOrderCount
                  ? Number(value).toLocaleString('en-PH')
                  : '₱' + Number(value).toLocaleString('en-PH');
              },
            },
          },
        },
      },
    });
  }

  /** Renders confirmed-order totals by product category. */
  function renderCategories() {
    if (!categoryCanvas || typeof window.Chart !== 'function') return;
    var categories = (dashboardData.categories || []).filter(function (category) {
      return Number(category.orders) > 0;
    });
    var legend = document.getElementById('salesCategoryLegend');
    if (legend) {
      Array.prototype.forEach.call(legend.children, function (item, index) {
        item.style.setProperty('--sales-swatch', colors[index % colors.length]);
      });
    }
    if (!categories.length) return;
    var chartWrap = categoryCanvas.parentElement;
    if (chartWrap) chartWrap.style.height = Math.max(180, categories.length * 38) + 'px';
    categoryChart = new window.Chart(categoryCanvas, {
      type: 'bar',
      data: {
        labels: categories.map(function (category) {
          return category.name;
        }),
        datasets: [
          {
            data: categories.map(function (category) {
              return category.orders;
            }),
            backgroundColor: categories.map(function (_, index) {
              return colors[index % colors.length];
            }),
            borderRadius: 5,
            barPercentage: 0.72,
            categoryPercentage: 0.8,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: 'y',
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: function (context) {
                var category = categories[context.dataIndex];
                var label =
                  ' ' + category.orders + ' confirmed order' + (category.orders === 1 ? '' : 's');
                if (Number(category.sales) > 0)
                  label += ' · ' + money.format(category.sales) + ' recorded sales';
                return label;
              },
            },
          },
        },
        scales: {
          x: {
            beginAtZero: true,
            ticks: {
              precision: 0,
              color: '#79695b',
            },
            grid: { color: 'rgba(105, 82, 62, 0.09)' },
          },
          y: {
            grid: { display: false },
            ticks: { color: '#79695b' },
          },
        },
      },
    });
  }

  /** Sorts product performance rows and refreshes their rank indicators. */
  function renderProductPerformance() {
    var table = document.getElementById('salesProductTable');
    var sort = document.getElementById('salesProductSort');
    if (!table || !sort) return;
    var body = table.tBodies[0];
    var rows = Array.prototype.slice.call(body.querySelectorAll('[data-sales-performance-row]'));
    var key = sort.value === 'revenue' ? 'revenue' : 'units';
    rows.sort(function (a, b) {
      var difference = Number(b.dataset[key]) - Number(a.dataset[key]);
      return difference || a.cells[1].textContent.localeCompare(b.cells[1].textContent);
    });
    rows.forEach(function (row, index) {
      row.cells[0].querySelector('.sales-rank').textContent = String(index + 1);
      var signal = row.querySelector('[data-sales-signal]');
      signal.textContent = '';
      signal.removeAttribute('data-signal');
      if (index === 0) {
        signal.textContent =
          key === 'units' ? 'Highest recorded units' : 'Highest recorded revenue';
        signal.dataset.signal = 'top';
      } else if (rows.length > 1 && index === rows.length - 1) {
        signal.textContent = key === 'units' ? 'Fewest recorded units' : 'Lowest recorded revenue';
        signal.dataset.signal = 'low';
      }
      body.appendChild(row);
    });
  }

  /** Wires transaction search and sortable columns. */
  function setupTransactions() {
    var body = document.getElementById('salesTransactionRows');
    if (!body) return;
    var search = document.getElementById('salesTransactionSearch');
    var empty = document.getElementById('salesNoTransactions');
    var rows = Array.prototype.slice.call(body.querySelectorAll('[data-sales-transaction-row]'));
    var sortKey = 'date';
    var descending = true;

    function update() {
      var query = (search ? search.value : '').trim().toLocaleLowerCase();
      var sorted = rows.slice().sort(function (a, b) {
        var first;
        var second;
        if (sortKey === 'id' || sortKey === 'total') {
          first = Number(a.dataset[sortKey]);
          second = Number(b.dataset[sortKey]);
        } else {
          first = a.dataset.date;
          second = b.dataset.date;
        }
        var result = typeof first === 'number' ? first - second : first.localeCompare(second);
        return descending ? -result : result;
      });
      var visible = 0;
      sorted.forEach(function (row) {
        var matches = (row.dataset.search || '').indexOf(query) !== -1;
        row.hidden = !matches;
        if (matches) visible += 1;
        body.appendChild(row);
      });
      if (empty) empty.hidden = visible > 0;
    }

    if (search) search.addEventListener('input', update);
    Array.prototype.forEach.call(
      document.querySelectorAll('[data-transaction-sort]'),
      function (button) {
        button.addEventListener('click', function () {
          var nextKey = button.dataset.transactionSort;
          if (sortKey === nextKey) descending = !descending;
          else {
            sortKey = nextKey;
            descending = nextKey !== 'id';
          }
          update();
        });
      },
    );
    update();
  }

  var productSort = document.getElementById('salesProductSort');
  if (productSort) productSort.addEventListener('change', renderProductPerformance);

  renderTrend();
  renderCategories();
  renderProductPerformance();
  setupTransactions();
})();
