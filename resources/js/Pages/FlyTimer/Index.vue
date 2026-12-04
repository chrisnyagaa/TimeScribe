<script lang="ts" setup>
import { Button } from '@/Components/ui/button'
import { useTimerDisplay } from '@/lib/useTimerDisplay'
import { Project, Task, TimerReading } from '@/types'
import { Head, Link, router, usePoll } from '@inertiajs/vue3'
import { Coffee, Play, Square, Tally2, X } from '@lucide/vue'
import { refThrottled, useColorMode } from '@vueuse/core'
import { computed, ref } from 'vue'

const props = defineProps<{
    timer: TimerReading
    breakTime: number
    currentType?: 'work' | 'break' | null
    currentProject?: Project
    currentTask?: Task | null
}>()

const { time, breakTime, label } = useTimerDisplay(props)
const showDailyBreak = computed(() => props.timer.mode === 'daily' && props.currentType === 'break')
const timerProps = ['timer', 'breakTime', 'currentType', 'currentProject', 'currentTask']

const reload = () => {
    router.flushAll()
    router.reload({
        only: timerProps,
        showProgress: false
    })
}

if (window.Native) {
    window.Native.on('App\\Events\\TimerStarted', reload)
    window.Native.on('App\\Events\\TimerStopped', reload)
    window.Native.on('App\\Events\\ProjectChanged', reload)
    window.Native.on('App\\Events\\TimerDisplayChanged', reload)
}

usePoll(5000, { only: timerProps })

useColorMode()

const showMenu = ref(false)
const useShowMenu = refThrottled(showMenu, 5000)
</script>

<template>
    <Head title="FlyTimer" />
    <div
        :class="{
            'opacity-10': !props.currentType && !useShowMenu,
            'opacity-50': props.currentType === 'break' && !useShowMenu,
            'ring-3 hover:ring-1': props.currentProject?.color
        }"
        :style="'--project-color: ' + (props.currentProject?.color ?? '#000000')"
        :title="props.currentTask?.name ?? props.currentProject?.name"
        class="bg-background ring-offset-background group relative flex h-full items-center justify-center overflow-clip rounded-full border ring-(--project-color) ring-offset-1 transition-all duration-500 ring-inset hover:opacity-100!"
    >
        <transition
            class="transform-gpu transition-all duration-1000"
            enter-from-class="opacity-0 scale-0 max-w-0"
            enter-to-class="opacity-100 scale-100 max-w-7"
            leave-from-class="opacity-100 scale-100 max-w-7"
            leave-to-class="opacity-0 scale-0 max-w-0"
        >
            <div class="text-2xl" v-if="props.currentProject?.icon">
                {{ props.currentProject.icon }}
            </div>
        </transition>

        <div class="relative h-full w-32">
            <transition
                class="absolute inset-0 flex transform-gpu flex-col items-center justify-center transition-all duration-1000"
                enter-from-class="opacity-0 scale-0"
                enter-to-class="opacity-100 scale-100"
                leave-from-class="opacity-100 scale-100"
                leave-to-class="opacity-0 scale-0"
            >
                <div class="max-w-full text-center" v-if="!showDailyBreak">
                    <div class="text-2xl leading-none font-bold tracking-tighter tabular-nums">
                        <bdi dir="ltr">{{ time }}</bdi>
                    </div>
                    <div class="text-muted-foreground truncate px-1 text-[0.70rem] uppercase">
                        {{ $t(label) }}
                        <span v-if="props.currentType === 'break'"> · {{ $t('app.break') }}</span>
                    </div>
                </div>
            </transition>
            <transition
                class="absolute inset-0 flex transform-gpu flex-col items-center justify-center transition-all duration-1000"
                enter-from-class="opacity-0 scale-0"
                enter-to-class="opacity-100 scale-100"
                leave-from-class="opacity-100 scale-100"
                leave-to-class="opacity-0 scale-0"
            >
                <div class="text-center" v-if="showDailyBreak">
                    <div class="text-2xl leading-none font-bold tracking-tighter tabular-nums">
                        <bdi dir="ltr">{{ breakTime }}</bdi>
                    </div>
                    <div class="text-muted-foreground clear-none text-[0.70rem] uppercase">
                        {{ $t('app.break') }}
                    </div>
                </div>
            </transition>
        </div>

        <div
            :class="{
                'scale-100! opacity-100!': showMenu
            }"
            class="bg-background absolute inset-2 start-6 flex scale-105 transform-gpu items-stretch rounded-full opacity-0 transition-all duration-500 group-hover:scale-100 group-hover:opacity-100"
        >
            <Button
                :as="Link"
                :href="route('fly-timer.storeStop')"
                class="h-full flex-1 rounded-s-full rounded-e-none ps-5! transition-colors"
                method="post"
                preserve-state
                size="lg"
                v-if="props.currentType"
                variant="destructive"
            >
                <Square />
            </Button>
            <Button
                :as="Link"
                :class="{
                    'rounded-full': !props.currentType,
                    'rounded-s-none rounded-e-full pe-5!': props.currentType
                }"
                :href="route('fly-timer.storeWork')"
                class="h-full flex-1 border border-transparent transition-colors"
                method="post"
                preserve-state
                size="lg"
                v-if="props.currentType !== 'work'"
            >
                <Play />
            </Button>
            <Button
                :as="Link"
                :href="route('fly-timer.storeBreak')"
                class="h-full flex-1 rounded-s-none rounded-e-full pe-5!"
                method="post"
                preserve-state
                size="lg"
                v-if="props.currentType === 'work'"
                variant="outline"
            >
                <Coffee />
            </Button>
        </div>
        <Link
            :href="route('window.fly-timer.close')"
            class="bg-background fixed end-0 top-0 flex size-4 items-center justify-center overflow-clip rounded-full opacity-0 transition-opacity delay-1000 duration-500 group-hover:opacity-100"
        >
            <X
                class="bg-destructive hover:bg-destructive/90 dark:bg-destructive/60 text-destructive-foreground size-4 p-0.5"
            />
        </Link>
        <div
            :class="{
                'opacity-100 [app-region:drag] ltr:translate-x-0 rtl:translate-x-0': useShowMenu || showMenu
            }"
            @mouseleave="showMenu = false"
            @mouseover="
                () => {
                    showMenu = true
                    useShowMenu = true
                }
            "
            class="text-muted-foreground fixed start-0 flex h-full w-6 transform-gpu items-center justify-end overflow-clip rounded-s-full rounded-e-none opacity-0 transition-all duration-500 group-hover:opacity-100 focus-visible:[app-region:drag] ltr:-translate-x-6 ltr:group-hover:translate-x-0 rtl:translate-x-6 rtl:group-hover:translate-x-0"
        >
            <Tally2 class="ltr:translate-x-2 rtl:-translate-x-2" />
        </div>
    </div>
</template>

<style>
html,
body {
    background: transparent !important;
}
</style>
