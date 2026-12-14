<x-mcp::app :title="$schoolName . ' — Finance Analytics'">
    <div
        x-data="{
            report: 'revenue_breakdown',
            loading: false,
            error: null,
            data: null,
            reports: [
                { key: 'revenue_breakdown', label: 'Revenue Breakdown' },
                { key: 'daily_collection', label: 'Daily Collection' },
                { key: 'outstanding_balances', label: 'Outstanding Balances' },
                { key: 'scholarship_summary', label: 'Scholarships' },
                { key: 'fully_paid', label: 'Fully Paid' },
                { key: 'transaction_provenance', label: 'Provenance' }
            ],
            init() {
                this.app = createMcpApp({ name: 'koakademy-finance-analytics', version: '1.0.0' });
                this.app.ontoolresult = (result) => {
                    this.loading = false;
                    if (result?.isError) {
                        this.error = result?.content?.[0]?.text || 'Unable to load financial report.';
                        return;
                    }
                    this.error = null;
                    this.data = result?.structuredContent || this.parseText(result);
                    if (this.data?.report) {
                        this.report = this.data.report;
                    }
                };
                this.app.connect();
            },
            parseText(result) {
                try {
                    return JSON.parse(result?.content?.[0]?.text || '{}');
                } catch {
                    return null;
                }
            },
            async loadReport(reportKey) {
                this.report = reportKey;
                this.loading = true;
                this.error = null;
                try {
                    const res = await this.app.callServerTool({
                        name: 'get-finance-analytics-report-tool',
                        arguments: { report: reportKey }
                    });
                    this.loading = false;
                    if (res?.isError) {
                        this.error = res?.content?.[0]?.text || 'Access denied or report failed.';
                        return;
                    }
                    this.data = res?.structuredContent || this.parseText(res);
                } catch (e) {
                    this.loading = false;
                    this.error = e?.message || 'Failed to refresh report.';
                }
            },
            scalarEntries(obj) {
                if (!obj || typeof obj !== 'object') return [];
                return Object.entries(obj).filter(([, v]) => typeof v !== 'object' || v === null);
            }
        }"
        class="p-4 space-y-4 text-sm"
        style="background: var(--color-background-primary, #ffffff); color: var(--color-text-primary, #111827);"
    >
        <div class="flex flex-wrap items-center justify-between gap-2 border-b pb-3" style="border-color: var(--color-border-primary, #e5e7eb);">
            <div>
                <h1 class="text-base font-semibold">{{ $schoolName }} — Finance Analytics</h1>
                <p class="text-xs opacity-70" x-text="data?.report ? 'Report: ' + data.report.replace(/_/g, ' ') : 'School-scoped collections & receivables'"></p>
            </div>
            <div class="flex flex-wrap gap-1">
                <template x-for="item in reports" :key="item.key">
                    <button
                        type="button"
                        @click="loadReport(item.key)"
                        class="px-2.5 py-1 rounded text-xs font-medium border transition"
                        :style="report === item.key
                            ? 'background: var(--color-text-primary, #111827); color: var(--color-background-primary, #ffffff); border-color: transparent;'
                            : 'background: var(--color-background-secondary, #f9fafb); color: var(--color-text-primary, #111827); border-color: var(--color-border-primary, #e5e7eb);'"
                        x-text="item.label"
                    ></button>
                </template>
            </div>
        </div>

        <template x-if="loading">
            <div class="py-8 text-center text-xs opacity-70">Running financial report...</div>
        </template>

        <template x-if="error">
            <div class="p-3 rounded border text-xs" style="border-color: #ef4444; color: #b91c1c;" x-text="error"></div>
        </template>

        <template x-if="!loading && !error && data">
            <div class="space-y-4">
                <template x-if="data.summary">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <template x-for="[key, val] in scalarEntries(data.summary)" :key="key">
                            <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                                <div class="text-xs opacity-70 capitalize" x-text="key.replace(/_/g, ' ')"></div>
                                <div class="text-base font-semibold mt-1 tabular-nums" x-text="val ?? '—'"></div>
                            </div>
                        </template>
                    </div>
                </template>

                <template x-if="data.summary?.breakdown && data.summary.breakdown.length">
                    <div class="space-y-1.5">
                        <h2 class="text-xs font-semibold uppercase tracking-wide opacity-70">Fee Category Breakdown</h2>
                        <template x-for="row in data.summary.breakdown" :key="row.key">
                            <div class="flex justify-between text-xs py-1 border-b" style="border-color: var(--color-border-primary, #e5e7eb);">
                                <span x-text="row.label"></span>
                                <span class="font-semibold tabular-nums" x-text="Number(row.total || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })"></span>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </template>
    </div>
</x-mcp::app>
