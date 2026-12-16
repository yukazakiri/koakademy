<x-mcp::app :title="$schoolName . ' — Executive Analytics'">
    <div
        x-data="{
            category: 'overview',
            loading: false,
            error: null,
            data: null,
            categories: [
                { key: 'overview', label: 'Overview' },
                { key: 'enrollment', label: 'Enrollment' },
                { key: 'demographics', label: 'Demographics' },
                { key: 'clearance', label: 'Clearance' },
                { key: 'faculty', label: 'Faculty' },
                { key: 'retention_attrition', label: 'Retention & Attrition' },
                { key: 'data_quality_digest', label: 'Data Quality' }
            ],
            init() {
                this.app = createMcpApp({ name: 'koakademy-executive-analytics', version: '1.0.0' });
                this.app.ontoolresult = (result) => {
                    this.loading = false;
                    if (result?.isError) {
                        this.error = result?.content?.[0]?.text || 'Unable to load analytics.';
                        return;
                    }
                    this.error = null;
                    this.data = result?.structuredContent || this.parseText(result);
                    if (this.data?.category) {
                        this.category = this.data.category;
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
            async loadCategory(cat) {
                this.category = cat;
                this.loading = true;
                this.error = null;
                try {
                    const res = await this.app.callServerTool({
                        name: 'get-campus-analytics-tool',
                        arguments: { category: cat }
                    });
                    this.loading = false;
                    if (res?.isError) {
                        this.error = res?.content?.[0]?.text || 'Access denied or query failed.';
                        return;
                    }
                    this.data = res?.structuredContent || this.parseText(res);
                } catch (e) {
                    this.loading = false;
                    this.error = e?.message || 'Failed to refresh analytics.';
                }
            },
            entries(obj) {
                if (!obj || typeof obj !== 'object') return [];
                return Object.entries(obj).filter(([, v]) => typeof v !== 'object' || v === null);
            }
        }"
        class="p-4 space-y-4 text-sm"
        style="background: var(--color-background-primary, #ffffff); color: var(--color-text-primary, #111827);"
    >
        <div class="flex flex-wrap items-center justify-between gap-2 border-b pb-3" style="border-color: var(--color-border-primary, #e5e7eb);">
            <div>
                <h1 class="text-base font-semibold">{{ $schoolName }} ({{ $schoolCode }})</h1>
                <p class="text-xs opacity-70" x-text="data?.academic_period?.label || 'Live Institutional Analytics'"></p>
            </div>
            <div class="flex flex-wrap gap-1">
                <template x-for="item in categories" :key="item.key">
                    <button
                        type="button"
                        @click="loadCategory(item.key)"
                        class="px-2.5 py-1 rounded text-xs font-medium border transition"
                        :style="category === item.key
                            ? 'background: var(--color-text-primary, #111827); color: var(--color-background-primary, #ffffff); border-color: transparent;'
                            : 'background: var(--color-background-secondary, #f9fafb); color: var(--color-text-primary, #111827); border-color: var(--color-border-primary, #e5e7eb);'"
                        x-text="item.label"
                    ></button>
                </template>
            </div>
        </div>

        <template x-if="loading">
            <div class="py-8 text-center text-xs opacity-70">Loading live analytics...</div>
        </template>

        <template x-if="error">
            <div class="p-3 rounded border text-xs" style="border-color: #ef4444; color: #b91c1c;" x-text="error"></div>
        </template>

        <template x-if="!loading && !error && data">
            <div class="space-y-4">
                <template x-if="data.headline_metrics">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <template x-for="[key, val] in entries(data.headline_metrics)" :key="key">
                            <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                                <div class="text-xs opacity-70 capitalize" x-text="key.replace(/_/g, ' ')"></div>
                                <div class="text-lg font-semibold mt-1 tabular-nums" x-text="val ?? '—'"></div>
                            </div>
                        </template>
                    </div>
                </template>

                <template x-if="!data.headline_metrics">
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                        <template x-for="[key, val] in entries(data)" :key="key">
                            <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                                <div class="text-xs opacity-70 capitalize" x-text="key.replace(/_/g, ' ')"></div>
                                <div class="text-base font-semibold mt-1 tabular-nums" x-text="val ?? 'N/A'"></div>
                            </div>
                        </template>
                    </div>
                </template>

                <template x-if="data.by_program && data.by_program.length">
                    <div class="space-y-2">
                        <h2 class="text-xs font-semibold uppercase tracking-wide opacity-70">By Program</h2>
                        <div class="space-y-1.5">
                            <template x-for="row in data.by_program.slice(0, 10)" :key="row.label">
                                <div class="flex items-center justify-between text-xs py-1 border-b" style="border-color: var(--color-border-primary, #e5e7eb);">
                                    <span x-text="row.label + (row.title ? ' — ' + row.title : '')"></span>
                                    <span class="font-semibold tabular-nums" x-text="row.value"></span>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <template x-if="data.flags && Object.keys(data.flags).length">
                    <div class="space-y-2">
                        <h2 class="text-xs font-semibold uppercase tracking-wide opacity-70">Data Quality Flags</h2>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                            <template x-for="[key, val] in Object.entries(data.flags)" :key="key">
                                <div class="p-2.5 rounded border text-xs" style="border-color: var(--color-border-primary, #e5e7eb);">
                                    <div class="opacity-70 capitalize" x-text="key.replace(/_/g, ' ')"></div>
                                    <div class="font-semibold mt-0.5 tabular-nums" x-text="typeof val === 'object' ? (val?.count ?? JSON.stringify(val)) : val"></div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <template x-if="data.unavailable && Object.keys(data.unavailable).length">
                    <div class="p-3 rounded border text-xs opacity-80" style="border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="font-semibold mb-1">Unavailable Metrics</div>
                        <template x-for="[key, msg] in Object.entries(data.unavailable)" :key="key">
                            <div><strong x-text="key"></strong>: <span x-text="msg"></span></div>
                        </template>
                    </div>
                </template>
            </div>
        </template>

        <template x-if="!loading && !error && !data">
            <div class="py-6 text-center text-xs opacity-70">
                Select a category above or run <code>get-campus-analytics-tool</code> to populate metrics.
            </div>
        </template>
    </div>
</x-mcp::app>
