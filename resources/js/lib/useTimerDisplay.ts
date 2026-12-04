import { secToFormat } from '@/lib/utils'
import { TimerDisplayMode, TimerReading } from '@/types'
import { useIntervalFn } from '@vueuse/core'
import { computed, ref } from 'vue'

export const timerDisplayLabels: Record<TimerDisplayMode, string> = {
    daily: 'app.daily total',
    session: 'app.current session',
    task: 'app.current task',
    project: 'app.current project'
}

export function useTimerDisplay(props: {
    timer: TimerReading
    currentType?: 'work' | 'break' | null
    breakTime: number
}) {
    const clock = ref(Date.now())
    useIntervalFn(() => {
        clock.value = Date.now()
    }, 1000)
    const elapsed = computed(() => Math.max(0, Math.floor((clock.value - props.timer.sampledAt) / 1000)))
    const time = computed(() =>
        props.timer.seconds === null
            ? '—'
            : secToFormat(props.timer.seconds + (props.timer.ticking ? elapsed.value : 0))
    )
    const breakTime = computed(() =>
        secToFormat(props.breakTime + (props.currentType === 'break' ? elapsed.value : 0), true)
    )
    const label = computed(() => {
        if (props.timer.seconds === null) {
            return props.timer.mode === 'task' ? 'app.no task selected' : 'app.no project selected'
        }

        return props.timer.mode === 'daily' ? 'app.work hours' : timerDisplayLabels[props.timer.mode]
    })

    return { elapsed, time, breakTime, label }
}
