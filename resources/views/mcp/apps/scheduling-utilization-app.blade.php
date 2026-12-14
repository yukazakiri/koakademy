<x-mcp::app :title="$schoolName . ' — Scheduling & Room Utilization'">
    <div
        x-data="{
            loading: false,
            error: null,
            data: null,
            init() {
                this.app = createMcpApp({ name: 'koakademy-scheduling-utilization', version: '1.0.0' });
                this.app.ontoolresult = (result) => {
                    this.loading = false;
                    if (result?.isError) {
                        this.error = result?.content?.[0]?.text || 'Unable to load scheduling analytics.';
                        return;
                    }
                    this.error = null;
                    this.data = result?.structuredContent || this.parseText(result);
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
            async refresh() {
                this.loading = true;
                this.error = null;
                try {
                    const res = await this.app.callServerTool({
                        name: 'get-scheduling-analytics-tool',
                        arguments: {}
                    });
                    this.loading = false;
                    if (res?.isError) {
                        this.error = res?.content?.[0]?.text || 'Refresh failed.';
                        return;
                    }
                    this.data = res?.structuredContent || this.parseText(res);
                } catch (e) {
                    this.loading = false;
                    this.error = e?.message || 'Refresh failed.';
                }
            }
        }"
        class="p-4 space-y-4 text-sm"
        style="background: var(--color-background-primary, #ffffff); color: var(--color-text-primary, #111827);"
    >
        <div class="flex items-center justify-between border-b pb-3" style="border-color: var(--color-border-primary, #e5e7eb);">
            <div>
                <h1 class="text-base font-semibold">{{ $schoolName }} — Scheduling & Room Utilization</h1>
                <p class="text-xs opacity-70" x-text="data?.academic_period ? (data.academic_period.school_year + ' · Semester ' + data.academic_period.semester) : 'Live conflict & capacity overview'"></p>
            </div>
            <button
                type="button"
                @click="refresh()"
                class="px-3 py-1 rounded text-xs font-medium border"
                style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);"
            >Refresh</button>
        </div>

        <template x-if="error">
            <div class="p-3 rounded border text-xs" style="border-color: #ef4444; color: #b91c1c;" x-text="error"></div>
        </template>

        <template x-if="data">
            <div class="space-y-4">
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="text-xs opacity-70">Total Classes</div>
                        <div class="text-lg font-semibold mt-1 tabular-nums" x-text="data.summary?.total_classes ?? 0"></div>
                    </div>
                    <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="text-xs opacity-70">Conflicts</div>
                        <div class="text-lg font-semibold mt-1 tabular-nums" x-text="data.summary?.conflicts_count ?? 0"></div>
                    </div>
                    <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="text-xs opacity-70">Avg Room Util</div>
                        <div class="text-lg font-semibold mt-1 tabular-nums" x-text="(data.utilization?.average_room_utilization_pct ?? 0) + '%'"></div>
                    </div>
                    <div class="p-3 rounded border" style="background: var(--color-background-secondary, #f9fafb); border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="text-xs opacity-70">Unscheduled</div>
                        <div class="text-lg font-semibold mt-1 tabular-nums" x-text="data.summary?.unscheduled_classes_count ?? 0"></div>
                    </div>
                </div>

                <template x-if="data.conflicts && data.conflicts.length">
                    <div class="space-y-2">
                        <h2 class="text-xs font-semibold uppercase tracking-wide opacity-70">Active Schedule Conflicts</h2>
                        <div class="space-y-1.5">
                            <template x-for="(c, idx) in data.conflicts.slice(0, 15)" :key="idx">
                                <div class="p-2.5 rounded border text-xs flex flex-wrap justify-between gap-2" style="border-color: var(--color-border-primary, #e5e7eb);">
                                    <div>
                                        <span class="font-semibold uppercase" x-text="(c.conflict_types || [c.conflict_type]).join(', ')"></span>
                                        — <span x-text="c.day + ' ' + c.time"></span>
                                    </div>
                                    <div class="opacity-80" x-text="(c.class_1?.subject_code || '') + ' (' + (c.class_1?.section || '') + ') vs ' + (c.class_2?.subject_code || '') + ' (' + (c.class_2?.section || '') + ')'"></div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </template>
    </div>
</x-mcp::app>
