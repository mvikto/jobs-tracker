import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';

/** One change of Clippy's to the app's pages, as the server sends it. */
export type PageChange = {
    id: number;
    title: string;
    component: string | null;
    css: string | null;
    js: string | null;
    /** Above the whole app, so it is there one time and not in each window. */
    overlay: boolean;
    once: boolean;
    ran: boolean;
    enabled: boolean;
};

const NAMES: Record<string, string> = {
    Board: 'the board',
    'Cv/Index': 'the CV page',
    'Cv/Show': 'CV versions',
    'JobProfile/Edit': 'the job profile',
    'Jobs/Create': 'Add job',
    'Jobs/Show': 'job pages',
    'Replies/Index': 'Replies',
    'Sources/Index': 'Sources',
};
/** Where a change applies, in the app's own words. */
export const placeOf = ({ component }: Pick<PageChange, 'component'>) =>
    component === null
        ? 'on every page'
        : `on ${NAMES[component] ?? component.replace('settings/', 'Settings → ')}`;

/** The event a saved effect waits for, so it can be played again; PageCoder.php has it written out like this. */
export const eventOf = ({ js }: Pick<PageChange, 'js'>): string | null =>
    js?.match(/app\.on\(\s*window\s*,\s*(['"`])(clippy-[\w-]+)\1/)?.[2] ?? null;

const PAGE = "[data-slot='sidebar-inset']";
/** Clippy stays as he is, and what a script added is not looked at again. */
const HANDS_OFF = "[data-slot='clippy'], [data-clippy-added]";
const SOONEST = 1000;

/** What a script of Clippy's works with, as app/Clippy/PageCoder.php tells him. Stopping it takes it all back. */
const createApp = () => {
    const undo: (() => void)[] = [];
    let stopped = false;
    const cleanup = (fn: () => void) => {
        if (stopped) fn();
        else undo.push(fn);
    };

    return {
        app: {
            root: document.querySelector(PAGE) ?? document.body,
            each(selector: string, fn: (el: Element) => void) {
                const seen = new WeakSet<Element>();
                const look = () => {
                    for (const el of document.querySelectorAll(selector)) {
                        if (seen.has(el) || el.closest(HANDS_OFF)) continue;
                        seen.add(el);
                        fn(el);
                    }
                };
                look();
                const observer = new MutationObserver(look);
                observer.observe(document.body, {
                    childList: true,
                    subtree: true,
                });
                cleanup(() => observer.disconnect());
            },
            add(parent: Element, position: InsertPosition, html: string) {
                const holder = document.createElement('template');
                holder.innerHTML = html.trim();
                let el = holder.content.firstElementChild;
                if (!el || holder.content.childNodes.length > 1) {
                    el = document.createElement('div');
                    el.append(holder.content);
                }
                el.setAttribute('data-clippy-added', '');
                parent.insertAdjacentElement(position, el);
                cleanup(() => el.remove());

                return el;
            },
            on(
                target: EventTarget,
                event: string,
                fn: (event: Event) => void,
                options?: AddEventListenerOptions,
            ) {
                target.addEventListener(event, fn, options);
                cleanup(() => target.removeEventListener(event, fn, options));
            },
            every(ms: number, fn: () => void) {
                const timer = setInterval(fn, Math.max(SOONEST, ms));
                cleanup(() => clearInterval(timer));
            },
            visit: (...to: Parameters<typeof router.visit>) =>
                router.visit(...to),
            toast: (text: string) => void toast(String(text)),
            cleanup,
        },
        stop: () => {
            stopped = true;
            for (const fn of undo.splice(0).reverse()) {
                try {
                    fn();
                } catch (error) {
                    console.error(error);
                }
            }
        },
    };
};

const AsyncFunction = (async () => {}).constructor as new (
    ...source: string[]
) => (app: ReturnType<typeof createApp>['app']) => Promise<unknown>;

/** Runs a script on this page and returns what stops it. A mistake in it is shown, and leaves the page alone. */
export const runScript = ({
    title,
    js,
}: Pick<PageChange, 'title' | 'js'>): (() => void) => {
    const { app, stop } = createApp();
    const failed = (error: unknown) => {
        console.error(error);
        const why = error instanceof Error ? error.message : String(error);
        toast.error(`“${title}” hit a mistake: ${why}. Ask Clippy to fix it.`);
    };
    try {
        new AsyncFunction('app', js ?? '')(app).then((result) => {
            if (typeof result === 'function') {
                app.cleanup(result as () => void);
            }
        }, failed);
    } catch (error) {
        failed(error); // not even JavaScript
    }

    return stop;
};
