<script lang="ts" setup>
import ProjectTimestampListItem from '@/Components/ProjectTimestampListItem.vue'
import { secToFormat } from '@/lib/utils'
import { Project, Timestamp } from '@/types'
import { ChevronDown } from '@lucide/vue'
import moment from 'moment/min/moment-with-locales'
import { computed } from 'vue'

const props = defineProps<{ project: Project; intervals: [Timestamp, ...Timestamp[]] }>()
const latest = computed(() => props.intervals[0])
const started = computed(() => (props.intervals.at(-1) ?? latest.value).started_at.date)
const duration = computed(() => props.intervals.reduce((sum, entry) => sum + entry.duration, 0))
</script>

<template>
    <div>
        <ProjectTimestampListItem :project="props.project" :timestamp="latest" v-if="props.intervals.length === 1" />
        <details class="group rounded-lg" v-else>
            <summary
                class="bg-sidebar flex cursor-pointer list-none flex-wrap items-center gap-2 rounded-lg p-2.5 [&::-webkit-details-marker]:hidden"
            >
                <ChevronDown class="text-muted-foreground size-4 shrink-0 transition-transform group-open:rotate-180" />
                <span class="grow text-sm">
                    <span class="block font-medium" v-if="latest.task">{{ latest.task.name }}</span>
                    <bdi>{{ moment(started, 'YYYY-MM-DD HH:mm:ss').format('L LT') }}</bdi>
                    <span class="text-muted-foreground px-1">–</span>
                    <bdi v-if="latest.ended_at">{{
                        moment(latest.ended_at.date, 'YYYY-MM-DD HH:mm:ss').format('L LT')
                    }}</bdi>
                    <span class="text-muted-foreground" v-else>{{ $t('app.now') }}</span>
                </span>
                <bdi class="shrink-0 text-sm font-medium tabular-nums" dir="ltr">{{ secToFormat(duration, true) }}</bdi>
            </summary>
            <div class="mt-1 space-y-1 ps-4">
                <ProjectTimestampListItem
                    :key="interval.id"
                    :project="props.project"
                    :timestamp="interval"
                    v-for="interval in props.intervals"
                />
            </div>
        </details>
    </div>
</template>
