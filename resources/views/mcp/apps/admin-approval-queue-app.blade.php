<x-mcp::app :title="$schoolName . ' — Admin Action Queues'">
    <div
        x-data="{
            loading: false,
            error: null,
            data: null,
            activeQueue: null,
            init() {
                this.app = createMcpApp({ name: 'koakademy-admin-approval-queue', version: '1.0.0' });
                this.app.ontoolresult = (result) => {
                    this.loading = false;
                    if (result?.isError) {
                        this.error = result?.content?.[0]?.text || 'Unable to load queues.';
                        return;
                    }
                    this.error = null;
                    this.data = result?.structuredContent || this.parseText(result);
                    const keys = Object.keys(this.data?.queues || {});
                    if (!this.activeQueue && keys.length) {
                        this.activeQueue = keys[0];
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
            async refresh() {
                this.loading = true;
                this.error = null;
                try {
                    const res = await this.app.callServerTool({
                        name: 'list-admin-action-queues-tool',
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
            },
            askToTriage(queueName) {
                this.app.sendMessage('Please help me triage the ' + queueName.replace(/_/g, ' ') + ' queue using preview before any commit.');
            }
        }"
        class="p-4 space-y-4 text-sm"
        style="background: var(--color-background-primary, #ffffff); color: var(--color-text-primary, #111827);"
    >
        <div class="flex items-center justify-between border-b pb-3" style="border-color: var(--color-border-primary, #e5e7eb);">
            <div>
                <h1 class="text-base font-semibold">{{ $schoolName }} — Action Queues</h1>
                <p class="text-xs opacity-70" x-text="data ? ('Total pending items in your scope: ' + (data.total_pending ?? 0)) : 'Unified administrative triage inbox'"></p>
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

        <template x-if="data && data.queues">
            <div class="space-y-4">
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                    <template x-for="[key, queue] in Object.entries(data.queues)" :key="key">
                        <button
                            type="button"
                            @click="activeQueue = key"
                            class="p-3 rounded border text-left transition"
                            :style="activeQueue === key
                                ? 'background: var(--color-text-primary, #111827); color: var(--color-background-primary, #ffffff); border-color: transparent;'
                                : 'background: var(--color-background-secondary, #f9fafb); color: var(--color-text-primary, #111827); border-color: var(--color-border-primary, #e5e7eb);'"
                        >
                            <div class="text-xs opacity-75 capitalize" x-text="key.replace(/_/g, ' ')"></div>
                            <div class="text-lg font-semibold mt-1 tabular-nums" x-text="queue.pending_count ?? 0"></div>
                        </button>
                    </template>
                </div>

                <template x-if="activeQueue && data.queues[activeQueue]">
                    <div class="space-y-2 border-t pt-3" style="border-color: var(--color-border-primary, #e5e7eb);">
                        <div class="flex items-center justify-between">
                            <h2 class="text-xs font-semibold uppercase tracking-wide opacity-75" x-text="activeQueue.replace(/_/g, ' ') + ' (' + (data.queues[activeQueue].pending_count ?? 0) + ')'"></h2>
                            <button
                                type="button"
                                @click="askToTriage(activeQueue)"
                                class="px-2.5 py-1 rounded text-xs font-medium border"
                                style="border-color: var(--color-border-primary, #e5e7eb);"
                            >Ask Agent to Triage</button>
                        </div>
                        <template x-if="!(data.queues[activeQueue].items || []).length">
                            <div class="text-xs opacity-70 py-4 text-center">No pending items in this queue.</div>
                        </template>
                        <div class="space-y-1.5">
                            <template x-for="(item, idx) in (data.queues[activeQueue].items || [])" :key="idx">
                                <div class="p-2.5 rounded border text-xs flex flex-wrap justify-between gap-2" style="border-color: var(--color-border-primary, #e5e7eb);">
                                    <div class="font-medium" x-text="item.summary || item.student_name || item.subject || ('#' + item.id)"></div>
                                    <div class="opacity-75" x-text="item.status || item.detail || ''"></div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </template>
    </div>
</x-mcp::app>
