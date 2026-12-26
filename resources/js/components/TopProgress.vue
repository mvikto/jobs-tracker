<script setup lang="ts">
import { computed } from 'vue';
import ProgressBar from '@/components/ProgressBar.vue';
import { useActivity } from '@/composables/useActivity';

/** The thin bar across the top of every page while the app works in the background. */
const { activity } = useActivity();
const tasks = computed(() => activity.value?.tasks ?? []);
const main = computed(
    () => tasks.value.find((t) => t.percent !== null) ?? tasks.value[0],
);
</script>

<template>
    <ProgressBar
        v-if="main"
        :percent="main.percent"
        :label="main.label"
        class="fixed! inset-x-0 top-0 z-50 h-1 rounded-none"
        data-test="top-progress"
    />
</template>
