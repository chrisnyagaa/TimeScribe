<script lang="ts" setup>
import { EmptyState } from '@/Components/ui-custom/empty-state'
import { Button } from '@/Components/ui/button'
import BasicLayout from '@/Layouts/BasicLayout.vue'
import { useTimerDisplay } from '@/lib/useTimerDisplay'
import { secToFormat } from '@/lib/utils'
import { ActivityHistory, Project, Task, TimerReading } from '@/types'
import { Head, Link, router, usePoll } from '@inertiajs/vue3'
import {
    ChartColumnBig,
    ChevronDown,
    Coffee,
    Cog,
    PictureInPicture,
    Play,
    Plus,
    Sparkles,
    Square,
    Tag,
    X
} from '@lucide/vue'
import { useColorMode } from '@vueuse/core'
import { computed, onMounted, ref } from 'vue'

defineOptions({
    layout: BasicLayout
})

const props = defineProps<{
    currentType?: 'work' | 'break' | null
    timer: TimerReading
    breakTime: number
    currentProjectTime: number
    currentProject?: Project
    currentTask?: Task | null
    currentAppActivity?: ActivityHistory
    activeAppActivity: boolean
    updateAvailable: boolean
    projects?: Project[]
}>()

const { time, breakTime: breakTimeFormatted, elapsed, label } = useTimerDisplay(props)
const projectTimeFormatted = computed(() =>
    secToFormat(
        props.currentProjectTime + (props.currentType === 'work' && props.currentProject ? elapsed.value : 0),
        true
    )
)
const openProjectList = ref(false)
const expandedProject = ref<number | null>(null)
const timerProps = ['timer', 'breakTime', 'currentType', 'currentProject', 'currentTask', 'currentProjectTime']

const hideProjectList = () => {
    openProjectList.value = false
    expandedProject.value = null
}

const clearAutoFocus = () => {
    window.requestAnimationFrame(() => {
        const activeElement = document.activeElement

        if (activeElement instanceof HTMLElement && activeElement !== document.body) {
            activeElement.blur()
        }
    })
}

const showProjectList = () => {
    router.reload({
        only: ['projects'],
        onSuccess: () => {
            openProjectList.value = true
        }
    })
}

const reload = () => {
    router.flushAll()
    router.reload({
        only: openProjectList.value ? [...timerProps, 'projects'] : timerProps,
        showProgress: false,
        onFinish: clearAutoFocus
    })
}

if (window.Native) {
    window.Native.on('App\\Events\\TimerStarted', reload)
    window.Native.on('App\\Events\\TimerStopped', reload)
    window.Native.on('App\\Events\\ProjectChanged', reload)
    window.Native.on('App\\Events\\TimerDisplayChanged', reload)
    window.Native.on('Native\\Desktop\\Events\\MenuBar\\MenuBarShown', reload)
    window.Native.on('Native\\Desktop\\Events\\MenuBar\\MenuBarHidden', hideProjectList)
    window.Native.on('App\\Events\\MenubarProjectPickerRequested', showProjectList)
}

onMounted(clearAutoFocus)

usePoll(5000, { only: [...timerProps, 'currentAppActivity', 'updateAvailable'] })

const { state } = useColorMode()

const loading = ref(false)

router.on('start', () => {
    loading.value = true
})
router.on('finish', () => {
    loading.value = false
})

const startTracking = (project: Project, task?: Task) => {
    router.post(
        task
            ? route('project.tasks.start', { project: project.id, task: task.id })
            : route('menubar.set-project', { project: project.id }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: hideProjectList
        }
    )
}

const removeProject = () => {
    router.post(
        route('menubar.remove-project'),
        {},
        {
            preserveScroll: true,
            preserveState: true
        }
    )
}
</script>

<template>
    <Head title="Menubar" />

    <!-- Prevent focus on page load -->
    <button class="opacity-0" type="button"></button>

    <div class="bg-background flex h-dvh flex-col select-none">
        <div class="fixed inset-x-0 top-0 flex justify-end">
            <Button
                :as="Link"
                :href="
                    route('window.updater.open', {
                        darkMode: state === 'dark' ? 1 : 0
                    })
                "
                class="text-primary flex flex-1 items-center justify-start gap-2 py-2 text-sm"
                preserve-scroll
                preserve-state
                v-if="props.updateAvailable"
                variant="ghost"
            >
                <Sparkles class="size-4" />
                {{ $t('app.update available') }}
            </Button>
            <div>
                <Button
                    :as="Link"
                    :href="route('window.fly-timer.open')"
                    preserve-scroll
                    preserve-state
                    size="icon"
                    variant="ghost"
                >
                    <PictureInPicture />
                </Button>
                <Button
                    :as="Link"
                    :href="
                        route('window.settings.open', {
                            darkMode: state === 'dark' ? 1 : 0
                        })
                    "
                    preserve-scroll
                    preserve-state
                    size="icon"
                    variant="ghost"
                >
                    <Cog />
                </Button>
            </div>
        </div>
        <div
            :class="{
                'pt-8': props.currentType !== 'work' || !props.currentAppActivity || props.updateAvailable,
                'pt-0': props.currentType === 'work' && props.currentAppActivity && !props.updateAvailable
            }"
            class="flex shrink-0 grow flex-col items-center justify-center transition-all duration-1000"
        >
            <div
                :class="{
                    'opacity-50': props.currentType === 'break'
                }"
                class="text-center transition-opacity duration-1000"
            >
                <div
                    :class="{
                        'mb-2 h-10 scale-100 opacity-100': props.currentType === 'work' && props.currentAppActivity,
                        'mb-0 h-0 scale-0 opacity-0': props.currentType !== 'work' || !props.currentAppActivity
                    }"
                    class="flex items-center justify-center gap-2 overflow-hidden transition-all duration-1000"
                >
                    <img
                        :src="props.currentAppActivity.app_icon"
                        alt="App-Icon"
                        class="pointer-events-none size-10"
                        v-if="props.currentAppActivity?.app_icon"
                    />
                    <span>
                        {{ props.currentAppActivity?.app_name }}
                    </span>
                </div>

                <div
                    :class="{
                        'text-4xl': props.currentType !== 'break',
                        'text-2xl': props.currentType === 'break'
                    }"
                    class="font-bold tracking-tighter tabular-nums transition-all duration-1000"
                >
                    <bdi dir="ltr">{{ time }}</bdi>
                </div>
                <div
                    :class="{
                        'text-[0.70rem]': props.currentType !== 'break',
                        'text-[0.50rem]': props.currentType === 'break'
                    }"
                    class="text-muted-foreground uppercase transition-all duration-1000"
                >
                    {{ $t(label) }}
                    <span v-if="props.timer.mode === 'session' && props.currentType === 'break'">
                        · {{ $t('app.break') }}</span
                    >
                </div>
            </div>
            <transition
                class="transform-gpu transition-all duration-1000"
                enter-from-class="opacity-0 scale-0 h-0"
                enter-to-class="opacity-100 scale-100 h-14"
                leave-from-class="opacity-100 scale-100 h-14"
                leave-to-class="opacity-0 scale-0 h-0"
            >
                <div class="text-center" v-if="props.currentType === 'break' && props.timer.mode !== 'session'">
                    <div class="text-4xl font-bold tracking-tighter tabular-nums transition-all duration-1000">
                        {{ breakTimeFormatted }}
                    </div>
                    <div class="text-muted-foreground text-[0.70rem] uppercase transition-all duration-1000">
                        {{ $t('app.break') }}
                    </div>
                </div>
            </transition>
        </div>
        <div class="flex flex-col overflow-hidden">
            <Transition
                class="transform-gpu overflow-clip transition-all duration-1000"
                enter-from-class="opacity-80 max-h-0"
                enter-to-class="opacity-100 max-h-14"
                leave-from-class="opacity-100 max-h-14"
                leave-to-class="opacity-80 max-h-0"
            >
                <div class="px-2" v-if="props.currentProject">
                    <div
                        :style="'--project-color: ' + (props.currentProject.color ?? '#000000')"
                        class="transition-color mt-2 flex h-9 shrink-0 items-center gap-2 rounded-md border-s-6 border-s-(--project-color) bg-(--project-color)/10 ps-2 text-sm font-medium duration-1000 dark:bg-(--project-color)/20"
                    >
                        <button
                            @click="showProjectList"
                            class="flex min-w-0 flex-1 items-center gap-2 text-start"
                            type="button"
                        >
                            <div class="flex h-9 shrink-0 items-center text-xl" v-if="props.currentProject.icon">
                                {{ props.currentProject.icon }}
                            </div>
                            <span :title="props.currentTask?.name ?? props.currentProject.name" class="me-auto min-w-0">
                                <span
                                    :class="{ 'text-muted-foreground text-xs': props.currentTask }"
                                    class="block truncate"
                                    >{{ props.currentProject.name }}</span
                                >
                                <span class="block truncate leading-tight" v-if="props.currentTask">{{
                                    props.currentTask.name
                                }}</span>
                            </span>
                            <span class="text-muted-foreground shrink-0 tabular-nums">{{ projectTimeFormatted }}</span>
                        </button>
                        <Button
                            @click="removeProject"
                            class="ms-auto me-0.5 px-2! shadow-none"
                            size="sm"
                            variant="outline"
                        >
                            <X class="size-4" />
                        </Button>
                    </div>
                </div>
            </Transition>
            <Transition
                class="transform-gpu transition-all duration-500"
                enter-from-class="opacity-80 translate-y-full"
                enter-to-class="opacity-100 translate-y-0"
                leave-from-class="opacity-100 translate-y-0"
                leave-to-class="opacity-80 translate-y-full"
            >
                <div
                    class="bg-background absolute inset-0 flex grow flex-col overflow-hidden"
                    v-if="props.projects && openProjectList"
                >
                    <div class="flex items-center justify-between px-2 py-2">
                        <div class="text-muted-foreground text-sm">{{ $t('app.projects') }}</div>
                        <Button @click="openProjectList = false" class="px-2!" size="sm" variant="outline">
                            <X />
                        </Button>
                    </div>
                    <div class="scroll-shadow-y flex grow flex-col gap-1 overflow-y-auto">
                        <template :key="project.id" v-for="project in props.projects">
                            <div
                                :style="'--project-color: ' + (project.color ?? '#000000')"
                                class="mx-2 flex h-9 items-center gap-2 rounded-md border-s-6 border-s-(--project-color) bg-(--project-color)/10 py-1 ps-2 text-sm font-medium dark:bg-(--project-color)/20"
                            >
                                <div class="flex h-9 shrink-0 items-center text-xl" v-if="project.icon">
                                    {{ project.icon }}
                                </div>
                                <button
                                    :aria-expanded="expandedProject === project.id"
                                    @click="expandedProject = expandedProject === project.id ? null : project.id"
                                    class="flex min-w-0 flex-1 items-center justify-between gap-1 text-start"
                                    type="button"
                                    v-if="project.tasks?.length"
                                >
                                    <span class="truncate">{{ project.name }}</span>
                                    <ChevronDown
                                        :class="{ 'rotate-180': expandedProject === project.id }"
                                        class="size-4 shrink-0 transition-transform"
                                    />
                                </button>
                                <span class="flex-1 truncate" v-else>{{ project.name }}</span>
                                <Button
                                    :aria-label="$t('app.track project')"
                                    :disabled="
                                        loading ||
                                        (props.currentType === 'work' &&
                                            props.currentProject?.id === project.id &&
                                            !props.currentTask)
                                    "
                                    :title="$t('app.track project')"
                                    @click="startTracking(project)"
                                    class="ms-auto me-0.5 px-2! shadow-none"
                                    size="sm"
                                    variant="outline"
                                >
                                    <Play class="size-4" />
                                </Button>
                            </div>
                            <div class="ms-6 me-2 space-y-1" v-if="expandedProject === project.id">
                                <div
                                    :key="task.id"
                                    class="bg-muted flex min-h-8 items-center gap-2 rounded-md ps-2 pe-0.5 text-sm"
                                    v-for="task in project.tasks"
                                >
                                    <span :title="task.name" class="flex-1 truncate">{{ task.name }}</span>
                                    <Button
                                        :aria-label="$t('app.track task')"
                                        :disabled="
                                            loading ||
                                            (props.currentType === 'work' && props.currentTask?.id === task.id)
                                        "
                                        :title="$t('app.track task')"
                                        @click="startTracking(project, task)"
                                        size="sm"
                                        variant="ghost"
                                    >
                                        <Play class="size-4" />
                                    </Button>
                                </div>
                            </div>
                        </template>

                        <Button
                            :as="Link"
                            :href="
                                route('window.new-project.open', {
                                    darkMode: state === 'dark' ? 1 : 0
                                })
                            "
                            class="mx-2 mb-2"
                            preserve-scroll
                            preserve-state
                            size="sm"
                            v-if="props.projects.length"
                            variant="secondary"
                        >
                            <Plus class="size-4" />
                            {{ $t('app.create new project') }}
                        </Button>

                        <div class="px-2 text-sm" v-if="props.projects.length === 0">
                            <EmptyState
                                :action-href="
                                    route('window.new-project.open', {
                                        darkMode: state === 'dark' ? 1 : 0
                                    })
                                "
                                :action-label="$t('app.create new project')"
                                :description="$t('app.create a new project to track project times.')"
                                :icon="Tag"
                                :title="$t('app.no projects created')"
                                class="h-auto grow p-4 text-sm!"
                            />
                        </div>
                    </div>
                </div>
            </Transition>
        </div>
        <div>
            <div class="flex gap-2 p-2">
                <Button
                    :as="Link"
                    :href="
                        route('window.overview.open', {
                            darkMode: state === 'dark' ? 1 : 0
                        })
                    "
                    class="flex-1 shrink-0"
                    preserve-scroll
                    preserve-state
                    size="sm"
                    variant="outline"
                >
                    <ChartColumnBig />
                    {{ $t('app.overview') }}
                </Button>
                <Button
                    @click="showProjectList"
                    class="border-2 border-dashed !px-2 shadow-none"
                    size="sm"
                    variant="outline"
                >
                    <Tag class="size-4" />
                </Button>
            </div>
            <div class="bg-muted dark:bg-muted/60 flex gap-2 p-2">
                <Button
                    :as="Link"
                    :disabled="loading"
                    :href="route('menubar.storeWork')"
                    @click="router.flushAll()"
                    class="flex-1 shrink-0 px-0 disabled:opacity-100"
                    method="POST"
                    preserve-scroll
                    preserve-state
                    size="lg"
                    v-if="props.currentType === null"
                >
                    <Play />
                    {{ $t('app.start') }}
                </Button>
                <Button
                    :as="Link"
                    :disabled="loading"
                    :href="route('menubar.storeStop')"
                    @click="router.flushAll()"
                    class="flex-1 shrink-0 px-0 disabled:opacity-100"
                    method="POST"
                    preserve-scroll
                    preserve-state
                    size="lg"
                    v-if="props.currentType !== null"
                    variant="destructive"
                >
                    <Square />
                    {{ $t('app.stop') }}
                </Button>
                <Button
                    :as="Link"
                    :disabled="loading"
                    :href="route('menubar.storeBreak')"
                    @click="router.flushAll()"
                    class="flex-1 shrink-0 px-0 disabled:opacity-100"
                    method="POST"
                    preserve-scroll
                    preserve-state
                    size="lg"
                    v-if="props.currentType === 'work'"
                    variant="outline"
                >
                    <Coffee />
                    {{ $t('app.break') }}
                </Button>
                <Button
                    :as="Link"
                    :disabled="loading"
                    :href="route('menubar.storeWork')"
                    @click="router.flushAll()"
                    class="flex-1 shrink-0 px-0 disabled:opacity-100"
                    method="POST"
                    preserve-scroll
                    preserve-state
                    size="lg"
                    v-if="props.currentType === 'break'"
                >
                    <Play />
                    {{ $t('app.continue') }}
                </Button>
            </div>
        </div>
    </div>
</template>
