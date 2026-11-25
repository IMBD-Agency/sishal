<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
    let salesChartInstance = null;
    let chartLabels = @json($sixDaysSalesChart['labels'] ?? []);
    let chartAmounts = @json($sixDaysSalesChart['amounts'] ?? []);
    let chartQuantities = @json($sixDaysSalesChart['quantities'] ?? []);
    let currentDatasetType = 'amount';

    document.addEventListener('DOMContentLoaded', function () {
        if (chartLabels && chartLabels.length > 0) {
            initSixDaysChart();
        } else {
            triggerAjaxFilter(true);
        }
    });

    function initSixDaysChart() {
        const ctx = document.getElementById('salesSixDaysChart').getContext('2d');
        const amountGradient = ctx.createLinearGradient(0, 0, 0, 300);
        amountGradient.addColorStop(0, 'rgba(37, 99, 235, 0.35)');
        amountGradient.addColorStop(1, 'rgba(37, 99, 235, 0.01)');

        salesChartInstance = new Chart(ctx, {
            type: 'line',
            data: {
                labels: chartLabels,
                datasets: [{
                    label: 'Sales Amount (৳)',
                    data: chartAmounts,
                    borderColor: '#2563eb',
                    backgroundColor: amountGradient,
                    borderWidth: 3,
                    fill: true,
                    tension: 0.35,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: '#2563eb',
                    pointBorderWidth: 3,
                    pointRadius: 6,
                    pointHoverRadius: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        titleFont: { size: 13, weight: 'bold' },
                        bodyFont: { size: 13 },
                        padding: 12,
                        cornerRadius: 10,
                        callbacks: {
                            label: function(context) {
                                let label = context.dataset.label || '';
                                if (label) label += ': ';
                                if (context.parsed.y !== null) {
                                    if (label.includes('Amount')) {
                                        label += '৳' + context.parsed.y.toLocaleString();
                                    } else {
                                        label += context.parsed.y.toLocaleString() + ' pcs';
                                    }
                                }
                                return label;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#64748b', font: { weight: '600', size: 11 } }
                    },
                    y: {
                        grid: { color: '#f1f5f9' },
                        ticks: {
                            color: '#64748b',
                            font: { size: 11 },
                            callback: function(value) {
                                return currentDatasetType === 'amount' ? ('৳' + value.toLocaleString()) : (value.toLocaleString() + ' pcs');
                            }
                        }
                    }
                }
            }
        });
    }

    function switchChartDataset(type) {
        currentDatasetType = type;
        const ctx = document.getElementById('salesSixDaysChart').getContext('2d');
        const btnAmount = document.getElementById('toggleChartAmount');
        const btnQty = document.getElementById('toggleChartQty');

        if (type === 'amount') {
            btnAmount.classList.add('active');
            btnQty.classList.remove('active');

            const amountGradient = ctx.createLinearGradient(0, 0, 0, 300);
            amountGradient.addColorStop(0, 'rgba(37, 99, 235, 0.35)');
            amountGradient.addColorStop(1, 'rgba(37, 99, 235, 0.01)');

            salesChartInstance.data.datasets[0] = {
                label: 'Sales Amount (৳)',
                data: chartAmounts,
                borderColor: '#2563eb',
                backgroundColor: amountGradient,
                borderWidth: 3,
                fill: true,
                tension: 0.35,
                pointBackgroundColor: '#ffffff',
                pointBorderColor: '#2563eb',
                pointBorderWidth: 3,
                pointRadius: 6,
                pointHoverRadius: 8
            };
        } else {
            btnQty.classList.add('active');
            btnAmount.classList.remove('active');

            const qtyGradient = ctx.createLinearGradient(0, 0, 0, 300);
            qtyGradient.addColorStop(0, 'rgba(16, 185, 129, 0.35)');
            qtyGradient.addColorStop(1, 'rgba(16, 185, 129, 0.01)');

            salesChartInstance.data.datasets[0] = {
                label: 'Sales Quantity (pcs)',
                data: chartQuantities,
                borderColor: '#10b981',
                backgroundColor: qtyGradient,
                borderWidth: 3,
                fill: true,
                tension: 0.35,
                pointBackgroundColor: '#ffffff',
                pointBorderColor: '#10b981',
                pointBorderWidth: 3,
                pointRadius: 6,
                pointHoverRadius: 8
            };
        }

        salesChartInstance.update();
    }

    function selectBranchFilter(branchId) {
        document.getElementById('branchSelect').value = branchId;
        triggerAjaxFilter();
    }

    function toggleOverlays(show) {
        document.querySelectorAll('.sa-card-overlay').forEach(el => {
            if (show) el.classList.add('active');
            else el.classList.remove('active');
        });
    }

    function formatNumber(num) {
        return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(num || 0);
    }

    function formatCurrency(num) {
        return new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(num || 0);
    }

    function triggerAjaxFilter(isInitial = false, isRefresh = false) {
        const branchId = document.getElementById('branchSelect').value;
        const range = document.getElementById('rangeSelect').value;

        const branchSelectText = document.getElementById('branchSelect').options[document.getElementById('branchSelect').selectedIndex].text;
        const branchFilterEl = document.getElementById('branchFilterLabel');
        if (branchFilterEl) {
            branchFilterEl.innerHTML = `<i class="fas fa-filter me-1"></i> ${branchSelectText}`;
        }

        const refreshIcon = document.getElementById('refreshIcon');
        if (isRefresh && refreshIcon) {
            refreshIcon.classList.add('fa-spin');
        }

        if (!isInitial) {
            toggleOverlays(true);
        }

        let baseUrl = `{{ route('erp.super_admin.dashboard.data') }}?branch_id=${branchId}&range=${range}`;
        if (isRefresh) {
            baseUrl += `&refresh=1`;
        }

        const fetchOptions = {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        };

        // Stage 1: Load fast summary sections (Today Sales, 6-Days Chart, Top Products) immediately
        fetch(`${baseUrl}&section=summary`, fetchOptions)
            .then(response => response.json())
            .then(res => {
                if (res.success && res.data) {
                    updateDashboardDOM(res.data);
                }
            })
            .catch(err => {
                console.error('Failed to update dashboard summary via AJAX', err);
            })
            .finally(() => {
                // Stage 2: Load heavy multi-month Statements in background without blocking top cards
                fetch(`${baseUrl}&section=statements`, fetchOptions)
                    .then(response => response.json())
                    .then(res => {
                        if (res.success && res.data) {
                            updateDashboardDOM(res.data);
                        }
                    })
                    .catch(err => {
                        console.error('Failed to update dashboard statements via AJAX', err);
                    })
                    .finally(() => {
                        toggleOverlays(false);
                        if (refreshIcon) {
                            refreshIcon.classList.remove('fa-spin');
                        }
                    });
            });
    }

    function updateDashboardDOM(data) {
        // Update Timeframe Badge in Branch Sales Statement
        const rangeVal = document.getElementById('rangeSelect').value;
        let badgeText = '6 Months Qty Overview';
        if (rangeVal === 'this_year') badgeText = '12 Months Overview (This Year)';
        else if (rangeVal === 'this_quarter') badgeText = '3 Months Overview (This Quarter)';
        else if (rangeVal === 'today') badgeText = 'Today (6 Months Trend)';
        else if (rangeVal === 'this_month') badgeText = 'This Month (6 Months Trend)';
        const badgeEl = document.getElementById('branchStatementTimeframeBadge');
        if (badgeEl) badgeEl.innerText = badgeText;

        // 1. Today's Sales Branch Wise
        if (data.todaySalesBranchWise) {
            let tbodyHtml = '';
            data.todaySalesBranchWise.branches.forEach(bw => {
                tbodyHtml += `
                <tr>
                    <td class="fw-bold text-dark">
                        <i class="fas fa-building text-primary me-2 opacity-75"></i>${bw.branch_name}
                    </td>
                    <td class="text-center">
                        <span class="badge bg-light text-dark border px-2 py-1">${formatNumber(bw.today_qty)} pcs</span>
                    </td>
                    <td class="text-end fw-bold text-dark">৳${formatCurrency(bw.today_amount)}</td>
                    <td class="text-center">
                        <span class="badge bg-light text-dark border px-2 py-1">${formatNumber(bw.month_qty)} pcs</span>
                    </td>
                    <td class="text-end fw-bold text-success">৳${formatCurrency(bw.month_amount)}</td>
                </tr>`;
            });
            document.getElementById('todaySalesTableBody').innerHTML = tbodyHtml;

            const t = data.todaySalesBranchWise.total;
            document.getElementById('todaySalesTableFoot').innerHTML = `
            <tr>
                <td>TOTAL</td>
                <td class="text-center">${formatNumber(t.today_qty)} pcs</td>
                <td class="text-end text-primary">৳${formatCurrency(t.today_amount)}</td>
                <td class="text-center">${formatNumber(t.month_qty)} pcs</td>
                <td class="text-end text-success">৳${formatCurrency(t.month_amount)}</td>
            </tr>`;
        }

        // 2. 6 Days Sales Chart
        if (data.sixDaysSalesChart) {
            chartLabels = data.sixDaysSalesChart.labels;
            chartAmounts = data.sixDaysSalesChart.amounts;
            chartQuantities = data.sixDaysSalesChart.quantities;

            const skeletonEl = document.getElementById('salesChartSkeleton');
            const containerEl = document.getElementById('salesChartContainer');
            if (skeletonEl) skeletonEl.style.display = 'none';
            if (containerEl) containerEl.style.display = 'block';

            if (!salesChartInstance) {
                initSixDaysChart();
            } else {
                salesChartInstance.data.labels = chartLabels;
                switchChartDataset(currentDatasetType);
            }
        }

        // 3. Top Selling Products
        if (data.topSellingProducts) {
            let tpBody = '';
            data.topSellingProducts.forEach(tp => {
                const rankClass = tp.rank == 1 ? 'rank-1' : (tp.rank == 2 ? 'rank-2' : (tp.rank == 3 ? 'rank-3' : 'rank-other'));
                tpBody += `
                <tr>
                    <td class="text-center">
                        <span class="rank-badge ${rankClass}">${tp.rank}</span>
                    </td>
                    <td>
                        <div class="fw-bold text-dark">${tp.product}</div>
                    </td>
                    <td>
                        <span class="badge bg-light text-dark border px-2 py-1"><i class="fas fa-code-branch me-1 text-primary"></i>${tp.branch}</span>
                    </td>
                    <td class="text-center fw-semibold">${formatNumber(tp.sold_qty)} pcs</td>
                    <td class="text-end fw-bold text-dark">৳${formatCurrency(tp.sales_amount)}</td>
                </tr>`;
            });
            document.getElementById('topSellingTableBody').innerHTML = tpBody;
        }

        // 4. Branch Sales Statement
        if (data.branchSalesStatement) {
            let mHead = '<th>Branch</th>';
            data.branchSalesStatement.months.forEach(m => {
                mHead += `<th class="text-end">${m}</th>`;
            });
            mHead += '<th class="text-end">Year Qty</th>';
            mHead += '<th class="text-end">Total Value</th>';
            mHead += '<th class="text-end">Total Cost</th>';
            mHead += '<th class="text-end">Total Profit</th>';
            mHead += '<th class="text-end">Profit %</th>';
            mHead += '<th class="text-end">Markup %</th>';
            document.getElementById('branchStatementHead').innerHTML = mHead;

            let mBody = '';
            data.branchSalesStatement.rows.forEach(r => {
                mBody += `<tr><td class="fw-bold text-dark">${r.branch}</td>`;
                r.months.forEach(mv => {
                    mBody += `<td class="text-end">${formatNumber(mv)} pcs</td>`;
                });
                const pctClass = r.profit_pct >= 25 ? 'bg-success-subtle text-success border border-success-subtle' : (r.profit_pct >= 10 ? 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle');
                mBody += `<td class="text-end fw-bold text-dark">${formatNumber(r.year_total)} pcs</td>`;
                mBody += `<td class="text-end fw-bold text-primary">৳${formatCurrency(r.total_value)}</td>`;
                mBody += `<td class="text-end fw-bold text-secondary">৳${formatCurrency(r.total_cost ?? 0)}</td>`;
                mBody += `<td class="text-end fw-bold text-success">৳${formatCurrency(r.total_profit)}</td>`;
                const markupClass = (r.markup_pct ?? 0) >= 30 ? 'bg-primary-subtle text-primary border border-primary-subtle' : ((r.markup_pct ?? 0) >= 15 ? 'bg-info-subtle text-info-emphasis border border-info-subtle' : 'bg-secondary-subtle text-secondary border border-secondary-subtle');
                mBody += `<td class="text-end fw-bold"><span class="badge ${pctClass} px-2 py-1">${r.profit_pct}%</span></td>`;
                mBody += `<td class="text-end fw-bold"><span class="badge ${markupClass} px-2 py-1">${r.markup_pct ?? 0}%</span></td></tr>`;
            });
            document.getElementById('branchStatementBody').innerHTML = mBody;

            let mFoot = '<tr><td>TOTAL</td>';
            data.branchSalesStatement.totals.months.forEach(tv => {
                mFoot += `<td class="text-end text-dark">${formatNumber(tv)} pcs</td>`;
            });
            mFoot += `<td class="text-end text-dark fw-bold">${formatNumber(data.branchSalesStatement.totals.year_total)} pcs</td>`;
            mFoot += `<td class="text-end text-primary fw-bold fs-6">৳${formatCurrency(data.branchSalesStatement.totals.total_value)}</td>`;
            mFoot += `<td class="text-end text-secondary fw-bold fs-6">৳${formatCurrency(data.branchSalesStatement.totals.total_cost ?? 0)}</td>`;
            mFoot += `<td class="text-end text-success fw-bold fs-6">৳${formatCurrency(data.branchSalesStatement.totals.total_profit)}</td>`;
            mFoot += `<td class="text-end fw-bold fs-6"><span class="badge bg-primary px-2 py-1">${data.branchSalesStatement.totals.profit_pct}%</span></td>`;
            mFoot += `<td class="text-end fw-bold fs-6"><span class="badge bg-dark text-white px-2 py-1">${data.branchSalesStatement.totals.markup_pct ?? 0}%</span></td></tr>`;
            document.getElementById('branchStatementFoot').innerHTML = mFoot;
        }

        // 5. Net Sales & Profit Statement
        if (data.grossSalesStatement) {
            let gHead = '<th>Financial Metric</th>';
            data.grossSalesStatement.months.forEach(m => {
                gHead += `<th class="text-end">${m}</th>`;
            });
            gHead += '<th class="text-end">Year Total</th>';
            document.getElementById('grossStatementHead').innerHTML = gHead;

            let gBody = '';
            Object.keys(data.grossSalesStatement.rows).forEach(key => {
                const row = data.grossSalesStatement.rows[key];
                const trClass = key === 'net_profit' ? 'table-light fw-bold' : (key === 'gross_profit' ? 'bg-light-subtle' : '');
                const tdClass = key === 'net_profit' ? 'text-success' : (key === 'gross_profit' ? 'text-primary' : (key === 'operating_expenses' ? 'text-danger' : (key === 'other_income' ? 'text-info' : (key === 'net_markup_pct' ? 'text-primary' : 'text-dark'))));
                let iconPrefix = '';
                if (key === 'operating_expenses') iconPrefix = '<i class="fas fa-wallet text-danger me-1 opacity-75"></i>';
                else if (key === 'net_profit') iconPrefix = '<i class="fas fa-trophy text-success me-1"></i>';
                else if (key === 'gross_profit') iconPrefix = '<i class="fas fa-coins text-primary me-1"></i>';
                else if (key === 'other_income') iconPrefix = '<i class="fas fa-hand-holding-usd text-info me-1"></i>';
                else if (key === 'net_markup_pct') iconPrefix = '<i class="fas fa-percentage text-primary me-1"></i>';
                else if (key === 'net_profit_pct') iconPrefix = '<i class="fas fa-chart-pie text-success me-1"></i>';

                gBody += `<tr class="${trClass}"><td class="fw-bold ${tdClass}">${iconPrefix}${row.label}</td>`;

                row.values.forEach(val => {
                    if (row.format === 'qty') {
                        gBody += `<td class="text-end"><span class="fw-semibold text-secondary">${formatNumber(val)} pcs</span></td>`;
                    } else if (row.format === 'currency') {
                        gBody += `<td class="text-end">৳${formatCurrency(val)}</td>`;
                    } else if (row.format === 'currency_expense') {
                        gBody += `<td class="text-end"><span class="text-danger fw-semibold">৳${formatCurrency(val)}</span></td>`;
                    } else if (row.format === 'currency_highlight') {
                        gBody += `<td class="text-end"><span class="text-primary fw-bold">৳${formatCurrency(val)}</span></td>`;
                    } else if (row.format === 'currency_net') {
                        const netClass = val >= 0 ? 'amount-positive' : 'amount-negative';
                        gBody += `<td class="text-end"><span class="${netClass} fw-bold">৳${formatCurrency(val)}</span></td>`;
                    } else if (row.format === 'percent') {
                        const pillClass = val >= 25 ? 'profit-pill-high' : (val >= 10 ? 'profit-pill-mid' : 'profit-pill-low');
                        gBody += `<td class="text-end"><span class="profit-pill ${pillClass}">${val}%</span></td>`;
                    }
                });

                if (row.format === 'qty') {
                    gBody += `<td class="text-end fw-bold text-dark">${formatNumber(row.year_total)} pcs</td>`;
                } else if (row.format === 'currency') {
                    gBody += `<td class="text-end fw-bold">৳${formatCurrency(row.year_total)}</td>`;
                } else if (row.format === 'currency_expense') {
                    gBody += `<td class="text-end fw-bold text-danger">৳${formatCurrency(row.year_total)}</td>`;
                } else if (row.format === 'currency_highlight') {
                    gBody += `<td class="text-end fw-bold text-primary">৳${formatCurrency(row.year_total)}</td>`;
                } else if (row.format === 'currency_net') {
                    const netClass = row.year_total >= 0 ? 'amount-positive' : 'amount-negative';
                    gBody += `<td class="text-end fw-bold"><span class="${netClass} fs-6">৳${formatCurrency(row.year_total)}</span></td>`;
                } else if (row.format === 'percent') {
                    const pillClass = row.year_total >= 25 ? 'profit-pill-high' : (row.year_total >= 10 ? 'profit-pill-mid' : 'profit-pill-low');
                    gBody += `<td class="text-end fw-bold"><span class="profit-pill ${pillClass} fs-6">${row.year_total}%</span></td>`;
                }
                gBody += '</tr>';
            });
            document.getElementById('grossStatementBody').innerHTML = gBody;
        }

        // 6. Expense Statement
        if (data.expenseStatement) {
            let eHead = '<th>Branch</th>';
            data.expenseStatement.months.forEach(m => {
                eHead += `<th class="text-end">${m}</th>`;
            });
            eHead += '<th class="text-end">Year Total</th>';
            document.getElementById('expenseStatementHead').innerHTML = eHead;

            let eBody = '';
            const expenseRows = data.expenseStatement.branches || data.expenseStatement.categories || [];
            expenseRows.forEach(bRow => {
                const rowLabel = bRow.branch || bRow.category || '';
                eBody += `<tr><td class="fw-bold text-dark"><i class="fas fa-building text-danger me-2 opacity-75"></i>${rowLabel}</td>`;
                bRow.months.forEach(mv => {
                    eBody += `<td class="text-end">৳${formatCurrency(mv)}</td>`;
                });
                eBody += `<td class="text-end fw-bold text-danger">৳${formatCurrency(bRow.year_total)}</td></tr>`;
            });
            document.getElementById('expenseStatementBody').innerHTML = eBody;

            let eFoot = '<tr><td>TOTAL EXPENSE</td>';
            data.expenseStatement.total.months.forEach(tv => {
                eFoot += `<td class="text-end text-danger fw-bold">৳${formatCurrency(tv)}</td>`;
            });
            eFoot += `<td class="text-end text-danger fs-6 fw-extrabold">৳${formatCurrency(data.expenseStatement.total.year_total)}</td></tr>`;
            document.getElementById('expenseStatementFoot').innerHTML = eFoot;
        }
    }
</script>
