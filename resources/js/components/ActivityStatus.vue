<script setup lang="ts">
import { computed } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import { useActivity } from '@/composables/useActivity';

/** Says in words what the bar at the top of the page is about. */
const { activity } = useActivity();
const tasks = computed(() => activity.value?.tasks ?? []);
const text = (t: { label: string; percent: number | null }) =>
    t.percent === null ? t.label : `${t.label} (${t.percent}%)`;
</script>

<template>
    <p
        v-if="tasks.length"
        class="flex min-w-0 items-center gap-2 text-sm text-muted-foreground"
        :title="tasks.map(text).join('\n')"
        data-test="activity-status"
    >
        <Spinner class="size-4 shrink-0 text-primary" />
        <span class="truncate">{{ text(tasks[0]) }}</span>
        <span v-if="tasks.length > 1" class="shrink-0"
            >+{{ tasks.length - 1 }}</span
        >
    </p>
</template>
