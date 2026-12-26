<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Pause, Play } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { useActivity } from '@/composables/useActivity';
import { update } from '@/routes/ai-use';

/** Stops everything that spends Claude tokens, and starts it again. */
const { paused } = useActivity();
const saving = ref(false);
const toggle = () =>
    router.put(
        update().url,
        { paused: !paused.value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
        },
    );
</script>

<template>
    <Button
        type="button"
        size="sm"
        variant="outline"
        :class="
            paused
                ? [
                      'border-warning! bg-warning! text-warning-foreground!',
                      'hover:bg-warning/90! hover:text-warning-foreground!',
                  ]
                : ''
        "
        :disabled="saving"
        :title="
            paused
                ? 'Nothing uses your Claude tokens now. Resume to check the jobs and replies that wait.'
                : 'Stop job checks, replies, CV reading and Clippy from using your Claude tokens'
        "
        data-test="ai-use"
        @click="toggle"
    >
        <template v-if="paused"
            ><Play /><span
                ><span class="hidden sm:inline">AI paused · </span>Resume</span
            ></template
        >
        <template v-else><Pause />Pause AI</template>
    </Button>
</template>
