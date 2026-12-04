<script lang="ts" setup>
import { Head, useForm, usePoll } from '@inertiajs/vue3'
import moment from 'moment/min/moment-with-locales'
import { computed, ref } from 'vue'

import SheetDialog from '@/Components/dialogs/SheetDialog.vue'
import ProjectSessionListItem from '@/Components/ProjectSessionListItem.vue'
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle
} from '@/Components/ui/alert-dialog'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { Textarea } from '@/Components/ui/textarea'
import { EmptyState } from '@/Components/ui-custom/empty-state'
import BasicLayout from '@/Layouts/BasicLayout.vue'
import { formatMachineDate, secToFormat } from '@/lib/utils'
import { Enum, Project, Task, Timestamp } from '@/types'
import {
    BriefcaseBusiness,
    CircleCheckBig,
    CircleEqual,
    CircleSlash,
    Pencil,
    Play,
    Plus,
    Square,
    Timer,
    Trash2
} from '@lucide/vue'

defineOptions({
    layout: BasicLayout
})

const props = defineProps<{
    project: Project
    currencies: Enum
    tracking: { taskId: number | null } | null
}>()

type Session = { key: string; intervals: [Timestamp, ...Timestamp[]] }

type TimestampGroup = {
    key: string
    label: string
    duration: number
    billable: {
        paid: number
        open: number
        total: number
    }
    sessions: Session[]
}

const selectedTaskId = ref<number | null>(null)
const sessions = computed(() => {
    const result = new Map<string, Session>()
    for (const entry of props.project.timestamps ?? []) {
        const key = entry.run_id ?? `timestamp-${entry.id}`
        const session = result.get(key)
        if (session) {
            session.intervals.push(entry)
        } else {
            result.set(key, { key, intervals: [entry] })
        }
    }
    return Array.from(result.values())
})

const workTotals = computed(() => {
    const byTask = new Map<number, number>()
    let total = 0
    for (const entry of props.project.timestamps ?? []) {
        if (entry.type === 'work') {
            total += entry.duration
            if (entry.task_id !== null) {
                byTask.set(entry.task_id, (byTask.get(entry.task_id) ?? 0) + entry.duration)
            }
        }
    }
    return { total, byTask }
})

const timestampGroups = computed<TimestampGroup[]>(() => {
    const groups = new Map<string, TimestampGroup>()

    for (const session of sessions.value) {
        if (selectedTaskId.value !== null && session.intervals[0].task_id !== selectedTaskId.value) {
            continue
        }
        const date = moment(session.intervals.at(-1)?.started_at.date)
        const key = formatMachineDate(date, 'YYYY-MM')

        let group = groups.get(key)

        if (!group) {
            group = {
                key,
                duration: 0,
                billable: {
                    paid: 0,
                    open: 0,
                    total: 0
                },
                label: date.format('MMMM YYYY'),
                sessions: []
            }
            groups.set(key, group)
        }

        group.sessions.push(session)
        for (const interval of session.intervals) {
            if (interval.paid) {
                group.billable.paid += interval.billable_amount ?? 0
            } else {
                group.billable.open += interval.billable_amount ?? 0
            }
            group.duration += interval.duration
            group.billable.total += interval.billable_amount ?? 0
        }
    }

    return Array.from(groups.values())
})

const calcAmount = (paid: boolean) => {
    if (!props.project.hourly_rate) {
        return undefined
    }
    return (
        props.project.timestamps
            ?.filter((t) => t.paid === paid)
            .reduce((sum, t) => sum + (t.billable_amount ?? 0), 0) ?? 0
    )
}

const amountPaid = computed(() => calcAmount(true))
const amountOpen = computed(() => calcAmount(false))

const taskEditorOpen = ref(false)
const editing = ref<Task | null>(null)
const archiveOpen = ref(false)
const archiving = ref<Task | null>(null)
const taskForm = useForm({ name: '', description: '' })
const trackingForm = useForm({})
const archiveForm = useForm({})

usePoll(5000, { only: ['modal', 'recording'] })

const editTask = (task: Task | null = null) => {
    editing.value = task
    taskForm.clearErrors()
    taskForm.name = task?.name ?? ''
    taskForm.description = task?.description ?? ''
    taskEditorOpen.value = true
}

const saveTask = () => {
    if (taskForm.processing || !taskForm.name.trim()) return

    const project = props.project.id
    const task = editing.value?.id
    taskForm.submit(
        task ? 'patch' : 'post',
        task ? route('project.tasks.update', { project, task }) : route('project.tasks.store', { project }),
        {
            preserveScroll: true,
            onSuccess: () => {
                taskEditorOpen.value = false
            }
        }
    )
}

const confirmArchive = (task: Task) => {
    archiving.value = task
    archiveOpen.value = true
}

const removeTask = () => {
    const task = archiving.value?.id
    if (task === undefined) return

    archiveForm.delete(route('project.tasks.destroy', { project: props.project.id, task }), {
        preserveScroll: true,
        onSuccess: () => {
            if (selectedTaskId.value === task) selectedTaskId.value = null
            archiveOpen.value = false
        }
    })
}

const toggleTracking = (task?: Task) => {
    const project = props.project.id
    const stop = props.tracking?.taskId === (task?.id ?? null)
    const url = task
        ? route(stop ? 'project.tasks.stop' : 'project.tasks.start', { project, task: task.id })
        : route(stop ? 'project.stop' : 'project.start', { project })
    trackingForm.post(url, { preserveScroll: true })
}
</script>

<template>
    <Head title="Project show" />
    <SheetDialog :close="$t('app.close')" scrollable size="lg">
        <template #title>
            <div class="flex items-end justify-between gap-4 not-rtl:pr-10 rtl:pl-10">
                <div
                    :style="'--project-color: ' + (props.project.color ?? '#000000')"
                    class="inline-flex h-9 items-center justify-center gap-2 rounded-md bg-(--project-color)/10 p-4 text-sm font-medium not-rtl:border-l-6 not-rtl:border-l-(--project-color) rtl:border-r-6 rtl:border-r-(--project-color) dark:bg-(--project-color)/20"
                >
                    <div class="flex shrink-0 items-center text-xl" v-if="props.project.icon">
                        {{ props.project.icon }}
                    </div>
                    <div class="line-clamp-1">
                        {{ props.project.name }}
                    </div>
                </div>
                <div class="flex shrink-0 gap-2" v-if="props.project.hourly_rate && props.project.currency">
                    <div>
                        <span class="text-xs">{{ $t('app.open') }}</span>
                        <div class="text-background flex items-center gap-2 rounded bg-stone-500 px-2 py-1" dir="ltr">
                            <CircleSlash class="size-5" />
                            <span class="text-sm tabular-nums">
                                <bdi>
                                    {{
                                        amountOpen?.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                    </div>
                    <div>
                        <span class="text-xs">{{ $t('app.paid') }}</span>
                        <div class="text-background flex items-center gap-2 rounded bg-emerald-500 px-2 py-1" dir="ltr">
                            <CircleCheckBig class="size-5" />
                            <span class="text-sm tabular-nums">
                                <bdi>
                                    {{
                                        amountPaid?.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                    </div>
                    <div>
                        <span class="text-xs">{{ $t('app.total') }}</span>
                        <div class="text-background flex items-center gap-2 rounded bg-blue-500 px-2 py-1" dir="ltr">
                            <CircleEqual class="size-5" />
                            <span class="text-sm tabular-nums">
                                <bdi>
                                    {{
                                        props.project.billable_amount?.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        <section aria-labelledby="project-tasks" class="mb-5 space-y-3 pb-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-baseline gap-2">
                    <h2 class="text-sm font-semibold" id="project-tasks">{{ $t('app.tasks') }}</h2>
                    <span class="text-muted-foreground text-xs">
                        {{ $t('app.work hours') }}
                        <bdi class="ms-1 tabular-nums" dir="ltr">{{ secToFormat(workTotals.total) }}</bdi>
                    </span>
                </div>
                <div class="flex flex-wrap gap-2" v-if="!props.project.archived_at">
                    <Button
                        :disabled="trackingForm.processing"
                        :variant="props.tracking?.taskId === null ? 'destructive' : 'secondary'"
                        @click="toggleTracking()"
                        size="sm"
                        type="button"
                    >
                        <Square v-if="props.tracking?.taskId === null" />
                        <Play v-else />
                        {{ $t(props.tracking?.taskId === null ? 'app.stop' : 'app.track project') }}
                    </Button>
                    <Button @click="editTask()" size="sm" type="button" variant="outline">
                        <Plus /> {{ $t('app.create task') }}
                    </Button>
                </div>
            </div>

            <div class="bg-sidebar space-y-3 rounded-lg p-3" v-if="taskEditorOpen && !props.project.archived_at">
                <h3 class="text-sm font-semibold">{{ $t(editing ? 'app.edit task' : 'app.create task') }}</h3>
                <div class="space-y-1">
                    <label class="text-sm" for="project-task-name">{{ $t('app.task name') }}</label>
                    <Input
                        @keydown.enter.prevent="saveTask"
                        id="project-task-name"
                        maxlength="255"
                        v-model="taskForm.name"
                    />
                    <p class="text-destructive text-xs" role="alert" v-if="taskForm.errors.name">
                        {{ taskForm.errors.name }}
                    </p>
                </div>
                <div class="space-y-1">
                    <label class="text-sm" for="project-task-description">{{ $t('app.description') }}</label>
                    <Textarea id="project-task-description" rows="2" v-model="taskForm.description" />
                    <p class="text-destructive text-xs" role="alert" v-if="taskForm.errors.description">
                        {{ taskForm.errors.description }}
                    </p>
                </div>
                <div class="flex justify-end gap-2">
                    <Button @click="taskEditorOpen = false" size="sm" type="button" variant="ghost">{{
                        $t('app.cancel')
                    }}</Button>
                    <Button
                        :disabled="taskForm.processing || !taskForm.name.trim()"
                        @click="saveTask"
                        size="sm"
                        type="button"
                        >{{ $t('app.save') }}</Button
                    >
                </div>
            </div>

            <div
                :key="task.id"
                class="bg-sidebar flex flex-wrap items-center gap-2 rounded-lg px-3 py-2"
                v-for="task in props.project.tasks"
            >
                <div class="min-w-0 flex-1">
                    <div :title="task.name" class="truncate text-sm font-medium">{{ task.name }}</div>
                    <p :title="task.description" class="text-muted-foreground truncate text-xs" v-if="task.description">
                        {{ task.description }}
                    </p>
                </div>
                <bdi class="text-muted-foreground shrink-0 text-sm tabular-nums" dir="ltr">{{
                    secToFormat(workTotals.byTask.get(task.id) ?? 0)
                }}</bdi>
                <Button
                    :aria-pressed="selectedTaskId === task.id"
                    :variant="selectedTaskId === task.id ? 'secondary' : 'ghost'"
                    @click="selectedTaskId = selectedTaskId === task.id ? null : task.id"
                    size="sm"
                    type="button"
                    >{{ $t('app.sessions') }}</Button
                >
                <template v-if="!props.project.archived_at">
                    <Button
                        :aria-label="$t(props.tracking?.taskId === task.id ? 'app.stop' : 'app.track task')"
                        :disabled="trackingForm.processing"
                        :title="$t(props.tracking?.taskId === task.id ? 'app.stop' : 'app.track task')"
                        :variant="props.tracking?.taskId === task.id ? 'destructive' : 'secondary'"
                        @click="toggleTracking(task)"
                        size="sm"
                        type="button"
                    >
                        <Square v-if="props.tracking?.taskId === task.id" />
                        <Play v-else />
                    </Button>
                    <Button
                        :aria-label="$t('app.edit task')"
                        :title="$t('app.edit task')"
                        @click="editTask(task)"
                        size="sm"
                        type="button"
                        variant="ghost"
                    >
                        <Pencil />
                    </Button>
                    <Button
                        :aria-label="$t('app.archive task')"
                        :title="$t('app.archive task')"
                        @click="confirmArchive(task)"
                        size="sm"
                        type="button"
                        variant="ghost"
                        ><Trash2
                    /></Button>
                </template>
            </div>
        </section>

        <AlertDialog v-model:open="archiveOpen">
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{{ $t('app.archive task') }}</AlertDialogTitle>
                    <AlertDialogDescription>{{
                        $t('app.archiving this task keeps its recorded sessions.')
                    }}</AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>{{ $t('app.cancel') }}</AlertDialogCancel>
                    <Button
                        :disabled="archiveForm.processing"
                        @click="removeTask"
                        type="button"
                        variant="destructive"
                        >{{ $t('app.archive task') }}</Button
                    >
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>

        <div class="mb-3 flex items-center justify-between gap-2" v-if="selectedTaskId !== null">
            <h2 class="truncate text-sm font-semibold">
                {{ props.project.tasks?.find((task) => task.id === selectedTaskId)?.name }}
            </h2>
            <Button @click="selectedTaskId = null" size="sm" type="button" variant="outline">{{
                $t('app.all sessions')
            }}</Button>
        </div>

        <template :key="group.key" v-for="group in timestampGroups">
            <div class="bg-background sticky top-0 z-10 flex items-end justify-between pb-2">
                <span class="text-lg">
                    {{ group.label }}
                </span>
                <div class="flex gap-4">
                    <template v-if="props.project.hourly_rate && props.project.currency">
                        <div class="flex items-center gap-2 text-stone-500" dir="ltr">
                            <CircleSlash class="size-4" />
                            <span class="text-xs tabular-nums">
                                <bdi>
                                    {{
                                        group.billable.open.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                        <div class="flex items-center gap-2 text-emerald-500" dir="ltr">
                            <CircleCheckBig class="size-4" />
                            <span class="text-xs tabular-nums">
                                <bdi>
                                    {{
                                        group.billable.paid.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                        <div class="flex items-center gap-2 text-blue-500" dir="ltr">
                            <CircleEqual class="size-4" />
                            <span class="text-xs tabular-nums">
                                <bdi>
                                    {{
                                        group.billable.total.toLocaleString($page.props.js_locale, {
                                            style: 'currency',
                                            currency: props.project.currency,
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2
                                        })
                                    }}
                                </bdi>
                            </span>
                        </div>
                    </template>
                    <div class="text-muted-foreground flex items-center gap-2" dir="ltr">
                        <Timer class="size-4" />
                        <span class="text-xs tabular-nums">
                            <bdi>
                                {{
                                    group.duration > 59
                                        ? secToFormat(group.duration, false, true, true)
                                        : group.duration.toFixed(0)
                                }}
                                {{ group.duration > 59 ? $t('app.h') : $t('app.s') }}
                            </bdi>
                        </span>
                    </div>
                </div>
            </div>
            <div class="space-y-1 *:last:mb-10 last:*:last:mb-0">
                <ProjectSessionListItem
                    :intervals="session.intervals"
                    :key="session.key"
                    :project="props.project"
                    v-for="session in group.sessions"
                />
            </div>
        </template>
        <EmptyState
            :description="selectedTaskId === null ? $t('app.no work hours recorded for this project yet') : ''"
            :icon="BriefcaseBusiness"
            :title="$t('app.no hours recorded yet')"
            v-if="timestampGroups.length === 0"
        />
    </SheetDialog>
</template>
