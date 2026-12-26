<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { EyeOff, SendHorizontal, Trash2, X } from '@lucide/vue';
import {
    defaultDocument,
    defaultWindow,
    useEventListener,
    useSessionStorage,
} from '@vueuse/core';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';
import ChangeCard from '@/components/clippy/ChangeCard.vue';
import ClippyFigure from '@/components/clippy/ClippyFigure.vue';
import { Button } from '@/components/ui/button';
import { useActivity } from '@/composables/useActivity';
import { refreshPageChanges } from '@/composables/usePageChanges';
import { api, ApiError } from '@/lib/api';
import { frontPage, tell } from '@/lib/framed';
import type { PageChange } from '@/lib/pageApp';
import { outlineOf } from '@/lib/pageOutline';
import { edit as claudeSettings } from '@/routes/claude-settings';
import { destroy, index, store, toggle } from '@/routes/clippy';
import { run } from '@/routes/page-changes';

/** The easter egg is on: Clippy is scared of it. */
defineProps<{ alarmed: boolean }>();

type Message = {
    id: number;
    role: 'user' | 'assistant';
    status: 'pending' | 'answering' | 'done' | 'failed';
    text: string | null;
    change: PageChange | null;
};
type Chat = { messages: Message[]; unavailable: string | null };

const { paused } = useActivity();
// Still open after the page was loaded again, which undoing a script does.
const open = useSessionStorage('clippy-open', false, { initOnMounted: true });
const loaded = ref(false);
const messages = ref<Message[]>([]);
const unavailable = ref<string | null>(null);
const draft = ref('');
const problem = ref('');
const sending = ref(false);
const list = useTemplateRef('list');
const field = useTemplateRef('field');
const figure = useTemplateRef('figure');
const panel = useTemplateRef('panel');

const ideas = [
    'Which job should I apply to first?',
    'What should I ask in an interview?',
    'Make the job cards more compact',
];

const last = computed(() => messages.value.at(-1));
const waiting = computed(
    () =>
        last.value?.status === 'pending' || last.value?.status === 'answering',
);
const blocked = computed(() => paused.value || !!unavailable.value);
/** The first half of the answer is there: now he writes the change it announced. */
const writing = computed(
    () => last.value?.status === 'answering' && !!last.value.text,
);
const answer = computed(() =>
    writing.value ? 'working' : waiting.value ? 'thinking' : null,
);

// The chat is beside him wherever he stands, on the side with the most room.
const MARGIN = 8;
const LOW = 300;
const placePanel = () => {
    const el = panel.value;
    const box = figure.value?.box();
    // In the Windows 95 theme the owner may have pulled it loose.
    if (!el || !box || 'floating' in el.dataset) return;
    const vw = document.documentElement.clientWidth;
    const floor =
        document.querySelector<HTMLElement>('[data-slot=taskbar]')
            ?.offsetHeight ?? 0;
    const vh = window.innerHeight - floor;
    const over = box.top - 2 * MARGIN;
    const under = vh - box.bottom - 2 * MARGIN;
    const { style, offsetWidth: w } = el;
    const beside =
        Math.max(over, under) < LOW &&
        Math.max(box.left, vw - box.right) > w + 2 * MARGIN;
    const right = beside
        ? box.left > vw - box.right
            ? vw - box.left + MARGIN
            : vw - box.right - w - MARGIN
        : vw - box.right;
    style.right = `${Math.max(MARGIN, Math.min(vw - w - MARGIN, right))}px`;
    const up = beside || over >= under;
    style.top = up ? '' : `${box.bottom + MARGIN}px`;
    style.bottom = up
        ? `${floor + (beside ? MARGIN : vh - box.top + MARGIN)}px`
        : '';
    style.maxHeight = `min(34rem, ${beside ? vh - 2 * MARGIN : up ? over : under}px)`;
};
useEventListener(defaultWindow, 'resize', () => placePanel());

const scrollDown = async () => {
    await nextTick();
    list.value?.scrollTo({ top: list.value.scrollHeight });
};
const take = (chat: Chat) => {
    const waited = waiting.value;
    const wrote = writing.value;
    messages.value = chat.messages;
    unavailable.value = chat.unavailable;
    loaded.value = true;
    void scrollDown();
    if (waited && !waiting.value) answered(wrote);
};
/** He just finished: he shows it, and what he changed takes effect. */
const answered = (wrote: boolean) => {
    const { status, change } = last.value ?? {};
    if (status === 'failed') {
        figure.value?.feel('sad', 5000);
        figure.value?.say('That did not work…');
    } else if (change) {
        figure.value?.feel('proud', 4000);
        figure.value?.say('Ta-da!');
        if (change.once) void runOnce(change);
    } else {
        figure.value?.feel('happy', 2600);
        figure.value?.say('I have an answer!');
    }
    // Also without a new change: he may have switched off an old one.
    if (change || wrote) refreshPageChanges();
};
const runOnce = async (change: PageChange) => {
    try {
        const { run: go } = await api<{ run: boolean }>(run(change.id), {
            again: change.ran,
        });
        if (!go) return;
        change.ran = true;
        tell(change.overlay ? window : frontPage(), {
            kind: 'run',
            change: { title: change.title, js: change.js },
        });
    } catch (error) {
        say(error);
    }
};
const say = (error: unknown) =>
    (problem.value =
        error instanceof ApiError
            ? error.message
            : 'The app does not answer. Is it still running?');

// Asks for the answer only while one is on its way, and less often the longer it takes.
let timer: ReturnType<typeof setTimeout> | undefined;
const waited = ref(0);
const follow = (delay = 1200) => {
    clearTimeout(timer);
    if (!waiting.value) return;
    timer = setTimeout(async () => {
        waited.value += delay;
        try {
            take(await api<Chat>(index()));
            problem.value = '';
        } catch (error) {
            say(error);
        }
        follow(Math.min(Math.round(delay * 1.25), 5000));
    }, delay);
};
// Its worker starts with the app; an old one left running does not know about the chat.
const noWorker = computed(
    () => last.value?.status === 'pending' && waited.value > 15_000,
);
const progress = computed(() =>
    waited.value > 45_000
        ? 'still writing it; a big change takes a few minutes…'
        : 'changing the page…',
);
onBeforeUnmount(() => clearTimeout(timer));

/** The name of the page shown there, such as Jobs/Show. */
const pageOf = (shown: Window): string | null =>
    shown.document.documentElement.dataset.page ?? null;

const send = async (text = draft.value) => {
    if (!text.trim() || sending.value || waiting.value || blocked.value) return;
    sending.value = true;
    problem.value = '';
    waited.value = 0;
    try {
        const front = frontPage();
        take(
            await api<Chat>(store(), {
                text,
                page: pageOf(front),
                outline: outlineOf(
                    front.document.querySelector(
                        '[data-slot=sidebar-wrapper]',
                    ) ?? front.document.body,
                ),
            }),
        );
        draft.value = '';
        follow();
    } catch (error) {
        say(error);
    } finally {
        sending.value = false;
        field.value?.focus();
    }
};
const clear = async () => {
    clearTimeout(timer);
    problem.value = '';
    try {
        take(await api<Chat>(destroy()));
    } catch (error) {
        say(error);
    }
};
const hide = () =>
    router.patch(
        toggle().url,
        { enabled: false },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                toast.info(
                    'Clippy is hidden. Bring it back in Settings → Appearance.',
                ),
        },
    );

const load = async () => {
    if (loaded.value) return;
    try {
        take(await api<Chat>(index()));
    } catch (error) {
        say(error);
    }
};
const reload = async () => {
    loaded.value = false;
    await load();
};
onMounted(() => nextTick(placePanel));

watch(open, async (on) => {
    if (!on) {
        figure.value?.focus();
        return;
    }
    await nextTick();
    placePanel();
    await load();
    void scrollDown();
    field.value?.focus();
    follow();
});
useEventListener(defaultDocument, 'keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && open.value) open.value = false;
});
</script>

<template>
    <div class="contents" data-slot="clippy" data-test="clippy">
        <section
            v-if="open"
            ref="panel"
            role="dialog"
            aria-label="Chat with Clippy"
            data-slot="clippy-panel"
            :class="[
                'fixed right-4 bottom-32 z-30 flex w-88 max-w-[calc(100vw-1rem)] flex-col rounded-xl border',
                'bg-popover text-sm text-popover-foreground shadow-xl',
            ]"
        >
            <header class="flex items-center gap-1 border-b py-1.5 pr-1.5 pl-4">
                <h2 class="flex-1 font-medium">Clippy</h2>
                <Button
                    v-if="messages.length"
                    variant="ghost"
                    size="icon-sm"
                    title="Clear the chat"
                    aria-label="Clear the chat"
                    data-test="clippy-clear"
                    @click="clear"
                    ><Trash2
                /></Button>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    title="Hide Clippy (bring it back in Settings → Appearance)"
                    aria-label="Hide Clippy"
                    data-test="clippy-hide"
                    @click="hide"
                    ><EyeOff
                /></Button>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    title="Close"
                    aria-label="Close the chat"
                    @click="open = false"
                    ><X
                /></Button>
            </header>

            <div
                ref="list"
                data-slot="clippy-chat"
                class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto p-4"
                aria-live="polite"
            >
                <p data-slot="clippy-says">
                    It looks like you're hunting for a job. Would you like help
                    with that?
                </p>
                <template v-for="m in messages" :key="m.id">
                    <p
                        v-if="m.role === 'user'"
                        :class="[
                            'max-w-[85%] self-end rounded-lg bg-primary px-3 py-2',
                            'break-words whitespace-pre-wrap text-primary-foreground',
                        ]"
                    >
                        {{ m.text }}
                    </p>
                    <p
                        v-else-if="m.status === 'done'"
                        class="max-w-[90%] self-start rounded-lg bg-muted px-3 py-2 break-words whitespace-pre-wrap"
                    >
                        {{ m.text }}
                    </p>
                    <p
                        v-else-if="m.status === 'failed'"
                        :class="[
                            'max-w-[90%] self-start rounded-lg border border-danger/50',
                            'bg-danger-soft px-3 py-2 break-words text-danger',
                        ]"
                    >
                        {{ m.text ?? 'The answer never came. Ask again.' }}
                    </p>
                    <p v-else class="self-start text-muted-foreground">
                        {{
                            m.text
                                ? `${m.text} (${progress})`
                                : 'Clippy is thinking…'
                        }}
                    </p>
                    <ChangeCard
                        v-if="m.change"
                        :change="m.change"
                        @run="runOnce(m.change)"
                        @switched="reload"
                        @failed="say"
                    />
                </template>
                <p v-if="noWorker" class="text-warning">
                    I can't answer right now: the part of the app that talks to
                    Claude for me isn't running. Close Jobs Tracker and start it
                    again, and I'll answer this.
                </p>
                <div
                    v-if="loaded && !messages.length && !blocked"
                    class="flex flex-wrap gap-2"
                >
                    <Button
                        v-for="idea in ideas"
                        :key="idea"
                        variant="outline"
                        size="sm"
                        @click="send(idea)"
                        >{{ idea }}</Button
                    >
                </div>
            </div>

            <div class="grid gap-2 border-t p-3">
                <p v-if="paused" class="text-warning">
                    AI use is paused, so I keep quiet. Resume it with the button
                    at the top of the page.
                </p>
                <p v-else-if="unavailable" class="text-warning">
                    {{ unavailable }}
                    <Link :href="claudeSettings()" class="underline"
                        >Open Claude settings</Link
                    >
                </p>
                <p v-if="problem" class="text-danger" role="alert">
                    {{ problem }}
                </p>
                <form class="flex items-end gap-2" @submit.prevent="send()">
                    <textarea
                        ref="field"
                        v-model="draft"
                        rows="1"
                        maxlength="1000"
                        placeholder="Ask Clippy…"
                        aria-label="Your message"
                        data-slot="textarea"
                        :disabled="blocked"
                        :class="[
                            'field-sizing-content max-h-32 min-h-9 min-w-0 flex-1 resize-none rounded-md border',
                            'border-input bg-card px-3 py-1.5 text-base outline-none md:text-sm dark:bg-input/30',
                            'placeholder:text-muted-foreground disabled:opacity-50',
                            'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50',
                        ]"
                        @keydown.enter.exact.prevent="send()"
                    />
                    <Button
                        size="icon"
                        title="Send"
                        aria-label="Send"
                        :disabled="
                            blocked || sending || waiting || !draft.trim()
                        "
                        ><SendHorizontal
                    /></Button>
                </form>
                <p class="text-xs text-muted-foreground">
                    Uses your Claude tokens. Undo changes here or in Settings →
                    Appearance.
                </p>
            </div>
        </section>

        <ClippyFigure
            ref="figure"
            :open="open"
            :alarmed="alarmed"
            :paused="paused"
            :answer="answer"
            :typing="open && !!draft.trim()"
            :trouble="!!problem || noWorker || !!unavailable"
            @press="open = !open"
            @moved="placePanel"
        />
    </div>
</template>
