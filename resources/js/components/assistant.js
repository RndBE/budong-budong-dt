import { deleteJson, getJson, postJson, postStream } from '../lib/api.js';
import { disposeChart, seriesChart } from '../lib/charts.js';
import { relativeTime, statusColor } from '../lib/format.js';
import { renderMarkdown } from '../lib/markdown.js';

const REMEMBER = 'assistant';

/** A step is on screen this long before the next, or before the answer. */
const STEP_MS = 300;

/** A feed that has been silent this long is history, not "sekarang". */
const STALE_MS = 2 * 3600 * 1000;

const RANK = { bahaya: 4, siaga: 3, waspada: 2, offline: 1, normal: 0 };

const calm = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

/**
 * Web Speech API. The button is not drawn where the browser lacks it, nor over
 * plain http, where the browser has it and refuses the microphone.
 */
const Recogniser = window.isSecureContext ? window.SpeechRecognition ?? window.webkitSpeechRecognition : undefined;

/** Copy, also over plain http, where the clipboard API does not exist. */
async function copyText(text) {
    if (navigator.clipboard) {
        await navigator.clipboard.writeText(text);

        return true;
    }

    const field = Object.assign(document.createElement('textarea'), { value: text });
    const focused = document.activeElement;

    field.style.cssText = 'position:fixed;opacity:0';
    document.getElementById('assistant').append(field);
    field.select();

    const copied = document.execCommand('copy');

    field.remove();
    focused?.focus({ preventScroll: true });

    return copied;
}

/**
 * The next frame, or a tenth of a second when none comes: a window that is
 * covered draws no frames, and an answer must not stand still behind it.
 */
const soon = (task) => {
    let due = true;
    const once = () => {
        if (due) {
            due = false;
            task();
        }
    };

    window.requestAnimationFrame(once);
    window.setTimeout(once, 100);
};

/**
 * Read an event stream to its end, one `data:` object at a time.
 *
 * Resolves true only when the server said it was finished: a connection that
 * simply stopped looks exactly like a short answer otherwise.
 */
async function readEvents(body, onEvent) {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let finished = false;

    for (;;) {
        const { done, value } = await reader.read();

        if (done) {
            return finished;
        }

        buffer += decoder.decode(value, { stream: true });
        const lines = buffer.split('\n');
        buffer = lines.pop() ?? '';

        lines.forEach((line) => {
            if (!line.startsWith('data:')) {
                return;
            }

            const data = line.slice(5).trim();

            if (data === '[DONE]') {
                finished = true;

                return;
            }

            let event = null;

            try {
                event = JSON.parse(data);
            } catch {
                return;
            }

            onEvent(event);
        });
    }
}

const FAILURES = {
    401: 'Sesi berakhir. Muat ulang halaman lalu masuk lagi.',
    419: 'Sesi berakhir. Muat ulang halaman lalu masuk lagi.',
    422: 'Pertanyaannya terlalu panjang. Batasnya 2.000 karakter.',
    429: 'Terlalu banyak pertanyaan dalam waktu singkat. Coba lagi beberapa menit lagi.',
};

let serial = 0;

const line = (role, more = {}) => ({
    key: `m${serial += 1}`,
    id: null,
    role,
    text: '',
    html: '',
    shown: 0,
    steps: [],
    stepsShown: 0,
    cards: [],
    sources: [],
    suggestions: [],
    seconds: null,
    mode: null,
    error: null,
    stopped: false,
    thinking: false,
    // `live` is still arriving; `settled` has finished being written out.
    live: false,
    settled: true,
    at: Date.now(),
    ...more,
});

/**
 * The assistant: a store, because three places on every page reach it — the
 * button in the header, the panel itself, and whatever offers a question.
 *
 * Every page here is a new document, so the conversation lives on the server
 * and the browser only remembers which one is open. A chart is never kept on
 * this state; `assistantChart` draws it from the card and the chart library
 * holds the instance.
 */
export default function registerAssistant(Alpine, { whenPageIsActive }) {
    let request = null;
    let recogniser = null;
    let nextStepAt = 0;
    // Bumped by every question and every thread opened. A thread that arrives
    // after something newer was asked for is dropped, not drawn over it.
    let latest = 0;

    Alpine.store('assistant', {
        ready: false,
        open: false,
        wide: false,
        view: 'chat',
        name: 'Asisten',
        page: '',
        mode: 'local',

        messages: [],
        conversation: null,
        loading: false,
        busy: false,
        draft: '',
        threads: null,
        threadsFailed: false,
        /** The conversation whose bin was pressed once; the second press deletes it. */
        doomed: null,

        /** Something that went wrong outside an answer, said where the reader is looking. */
        trouble: null,

        listening: false,
        canListen: Boolean(Recogniser),

        /** False once the reader scrolls up, so new words do not pull them down. */
        following: true,

        /** Said to a screen reader when an answer is complete, not word by word. */
        announcement: '',

        boot({ name, page, mode }) {
            this.name = name;
            this.page = page;
            this.mode = mode;
        },

        /** The page is the one being looked at: read what was left again, and fetch it. */
        arrive() {
            this.restore();
            this.ready = true;

            if (this.conversation) {
                this.load(this.conversation, { quiet: true });
            }
        },

        restore() {
            try {
                const kept = JSON.parse(window.sessionStorage.getItem(REMEMBER) ?? '{}');

                this.conversation = kept.conversation ?? null;
                this.wide = Boolean(kept.wide);
                // On a phone the panel is the whole screen, and a page that
                // opens covered by a chat is a page nobody can see.
                this.open = Boolean(kept.open) && window.innerWidth >= 1280;
            } catch {
                // Private mode: it works, it just does not carry over.
            }
        },

        remember() {
            try {
                window.sessionStorage.setItem(REMEMBER, JSON.stringify({
                    open: this.open, wide: this.wide, conversation: this.conversation,
                }));
            } catch {
                // As above.
            }
        },

        /** The page beside the panel changed width: charts and the stage measure again. */
        reflow() {
            Alpine.nextTick(() => {
                window.dispatchEvent(new Event('resize'));
                window.setTimeout(() => window.dispatchEvent(new Event('resize')), 340);
            });
        },

        /* ------------------------------------------------ open and close */

        show() {
            if (this.open) {
                return;
            }

            this.open = true;
            this.following = true;
            this.remember();
            this.reflow();

            Alpine.nextTick(() => {
                this.toBottom();

                this.focusField();
            });
        },

        /**
         * Into the field, or into the log on a touch screen, where the field
         * would throw the keyboard over everything. Called wherever the control
         * that was pressed goes away with the press: focus that falls out of
         * the panel takes the Escape key with it.
         */
        focusField() {
            const target = window.matchMedia('(pointer: fine)').matches ? 'assistant-field' : 'assistant-log';

            window.setTimeout(() => document.getElementById(target)?.focus({ preventScroll: true }), 60);
        },

        /** On a phone the panel is the whole screen, and what it covers is out of reach too. */
        cover() {
            const covered = this.open && window.innerWidth < 640;

            // The summary column looks after itself; its own binding is there.
            document.querySelectorAll('.app-frame > :not(#assistant, script, [\\:inert])').forEach((element) => {
                element.inert = covered;
            });
        },

        close() {
            if (!this.open) {
                return;
            }

            this.open = false;
            this.view = 'chat';
            this.cover();
            recogniser?.abort();
            this.remember();
            this.reflow();
            document.getElementById('assistant-launcher')?.focus({ preventScroll: true });
        },

        toggle() {
            return this.open ? this.close() : this.show();
        },

        widen() {
            this.wide = !this.wide;
            this.remember();
            this.reflow();
        },

        /* ---------------------------------------------------- the opening */

        tile(metric) {
            return Alpine.store('site').dashboard?.primary?.find((tile) => tile.metric === metric) ?? null;
        },

        /**
         * How full the reservoir is, 0 to 1, between its minimum and its flood
         * level. It is the level drawn inside the assistant's own mark.
         */
        get fill() {
            const dam = Alpine.store('site').dashboard?.dam;
            const level = this.tile('water_level')?.value;

            if (!dam || level === null || level === undefined) {
                return 0.62;
            }

            const { minimum_water_level: low, flood_water_level: high } = dam;

            return Math.min(0.96, Math.max(0.12, (level - low) / (high - low)));
        },

        get greeting() {
            const hour = Number((Alpine.store('site').clock.time ?? '12').slice(0, 2));

            return hour < 11 ? 'Selamat pagi' : hour < 15 ? 'Selamat siang' : hour < 18 ? 'Selamat sore' : 'Selamat malam';
        },

        /**
         * The first thing the panel says is already an answer: how the
         * reservoir stands and whether anything is asking for attention.
         */
        get brief() {
            const { dashboard } = Alpine.store('site');
            const level = this.tile('water_level');

            if (!dashboard || level?.value === null || level?.value === undefined) {
                return null;
            }

            const normal = dashboard.dam.normal_water_level;
            const gap = Math.abs(level.value - normal);
            const distance = gap < 1
                ? `${Math.round(gap * 100)} cm`
                : `${gap.toLocaleString('id-ID', { maximumFractionDigits: 2 })} m`;
            const standing = dashboard.alerts.filter((alert) => !alert.is_resolved);
            const worst = [...standing].sort((a, b) => (RANK[b.level] ?? 0) - (RANK[a.level] ?? 0))[0];

            return {
                level: `${level.value.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} mdpl`,
                status: level.status,
                place: `${distance} ${level.value < normal ? 'di bawah' : 'di atas'} muka air normal.`,
                alerts: standing.length === 0
                    ? 'Tidak ada peringatan aktif.'
                    : `${standing.length} peringatan belum ditangani.`,
                alertStatus: worst?.level ?? 'normal',
                silence: Date.now() - new Date(level.recorded_at).getTime() > STALE_MS
                    ? `Bacaan terakhir ${relativeTime(level.recorded_at)}, bukan keadaan sekarang.`
                    : null,
            };
        },

        /** What is worth asking from here. */
        get openers() {
            const viewer = Alpine.store('viewer');
            const path = window.location.pathname;
            const may = (ability) => Alpine.store('site').can(ability);

            if (path.startsWith('/digital-twin') && viewer.open && viewer.station) {
                const main = viewer.station.metrics.find((metric) => metric.is_primary) ?? viewer.station.metrics[0];
                const name = viewer.station.short_name;

                return [
                    { icon: 'activity', text: `Bagaimana kondisi ${name} sekarang?` },
                    main && { icon: 'chart-line', text: `Tren ${main.label.toLowerCase()} 7 hari terakhir` },
                    main && { icon: 'search', text: `Kenapa ${main.label.toLowerCase()} berubah?` },
                    may('maintenance.request') && { icon: 'wrench', text: `Buatkan tiket pemeriksaan untuk ${name}` },
                ].filter(Boolean);
            }

            const everywhere = [
                { icon: 'shield-check', text: 'Bagaimana kondisi bendungan sekarang?' },
                { icon: 'rain', text: 'Kalau hujan 100 mm malam ini, muka air jadi berapa?' },
                { icon: 'gauge', text: 'Parameter mana yang paling dekat ke ambang?' },
                { icon: 'search', text: 'Apa pengaruh hujan ke debit rembesan?' },
                { icon: 'document', text: 'Buatkan catatan serah terima shift' },
            ];

            const here = {
                '/digital-twin': [{ icon: 'cube', text: 'Tunjukkan lokasi V-Notch' }, { icon: 'deformation', text: 'Patok mana yang bergeser paling jauh?' }],
                '/analisa': [{ icon: 'chart-line', text: 'Bandingkan muka air waduk dan rembesan 14 hari terakhir' }],
                '/peringatan': [{ icon: 'bell', text: 'Jelaskan peringatan 30 hari terakhir dan tindak lanjutnya' }],
                '/perawatan': [{ icon: 'wrench', text: 'Pekerjaan perawatan mana yang paling mendesak?' }],
                '/laporan': [{ icon: 'document', text: 'Buatkan laporan PDF 7 hari terakhir' }],
                '/sensor': [{ icon: 'sensor', text: 'Logger mana yang baterainya paling lemah?' }],
            }[Object.keys({ '/digital-twin': 1, '/analisa': 1, '/peringatan': 1, '/perawatan': 1, '/laporan': 1, '/sensor': 1 }).find((prefix) => path.startsWith(prefix))] ?? [];

            return [...here, ...everywhere].slice(0, 5);
        },

        /** Where the reader is, sent along so "ini" and "di sini" mean something. */
        context() {
            const viewer = Alpine.store('viewer');
            const query = new URLSearchParams(window.location.search);

            if (window.location.pathname.startsWith('/digital-twin')) {
                return {
                    title: this.page,
                    station: viewer.open ? viewer.code : null,
                    metric: viewer.open ? viewer.activeMetric : null,
                };
            }

            const station = query.get('stasiun');

            return {
                title: this.page,
                station: station && station !== 'semua' ? station : null,
                metric: query.get('parameter'),
                range: query.get('rentang'),
            };
        },

        get contextLabel() {
            const viewer = Alpine.store('viewer');

            return viewer.open && viewer.station ? viewer.station.short_name : this.page;
        },

        /* --------------------------------------------------------- asking */

        submit() {
            if (this.busy || !this.draft.trim()) {
                return;
            }

            // Not `stop()`: that hands over one last result, into a field that
            // has just been emptied.
            recogniser?.abort();
            this.ask(this.draft);
        },

        async ask(text, { retry = false } = {}) {
            const question = String(text ?? '').trim();

            if (!question || this.busy) {
                return;
            }

            latest += 1;
            this.view = 'chat';
            this.draft = '';
            this.trouble = null;
            this.loading = false;
            this.following = true;
            this.busy = true;
            // Said each time, or the next "Jawaban selesai." is no news.
            this.announcement = 'Asisten sedang bekerja.';
            this.show();
            this.focusField();

            this.messages.push(
                line('user', { text: question }),
                line('assistant', { live: true, settled: false, mode: this.mode }),
            );

            // Through the store, so Alpine sees every change made to it.
            const answer = this.messages[this.messages.length - 1];

            nextStepAt = 0;
            this.write(answer);
            Alpine.nextTick(() => this.toBottom());
            request = new AbortController();

            try {
                const response = await postStream('/api/assistant/chat', {
                    message: question,
                    conversation: this.conversation,
                    retry,
                    page: this.context(),
                }, request.signal);

                if (!response.ok) {
                    throw Object.assign(new Error(), {
                        said: FAILURES[response.status] ?? 'Server sedang bermasalah. Coba lagi sebentar lagi.',
                    });
                }

                const finished = await readEvents(response.body, (event) => this.receive(answer, event));

                if (!finished && !answer.error) {
                    answer.error = 'Koneksi terputus sebelum jawaban selesai.';
                }
            } catch (error) {
                if (request?.signal.aborted) {
                    answer.stopped = true;
                } else {
                    answer.error = error.said ?? 'Tidak bisa menjangkau server. Periksa koneksi lalu coba lagi.';
                }
            } finally {
                answer.live = false;
                answer.thinking = false;
                this.busy = false;
                request = null;
            }
        },

        receive(answer, event) {
            if (event.start) {
                this.conversation = event.start.conversation;
                this.threads = null;
                answer.mode = event.start.mode;
                this.remember();
            }

            if (event.mode) {
                answer.mode = event.mode;
                this.mode = event.mode;
            }

            if (event.step) {
                answer.thinking = false;
                answer.steps.push(event.step);
            }

            if (event.thinking) {
                answer.thinking = true;
            }

            if (event.card) {
                // It waits for the steps that led to it, and for no later one.
                answer.cards.push({ ...event.card, key: `${answer.key}c${answer.cards.length}`, after: answer.steps.length });
                this.pointCamera(event.card);
            }

            if (event.token) {
                answer.thinking = false;
                answer.text += event.token;
            }

            if (event.error) {
                answer.error = event.error;
            }

            if (event.done) {
                Object.assign(answer, {
                    id: event.done.id,
                    mode: event.done.mode,
                    seconds: event.done.seconds,
                    sources: event.done.sources ?? [],
                    suggestions: event.done.suggestions ?? [],
                });
                this.mode = event.done.mode;
            }
        },

        /**
         * Write an answer out at a readable pace.
         *
         * Words arrive in bursts — a paragraph at once from the built-in
         * analyst, a handful at a time from a model — and a page that jumps by
         * paragraphs is hard to read along with. Each frame shows a share of
         * what is waiting, so it never falls behind. Steps come first, one by
         * one, because what was looked at is part of the answer.
         */
        write(answer) {
            let before = performance.now();

            const tick = () => {
                const now = performance.now();
                const elapsed = Math.min(400, now - before);

                before = now;

                if (answer.stepsShown < answer.steps.length && now >= nextStepAt) {
                    answer.stepsShown += 1;
                    nextStepAt = now + (calm() ? 0 : STEP_MS);
                    this.keepUp();
                }

                const ready = answer.stepsShown >= answer.steps.length && now >= nextStepAt;
                const waiting = answer.text.length - answer.shown;

                if (ready && waiting > 0) {
                    // By the clock, not by the frame: a machine that draws ten
                    // frames a second still keeps up with the answer.
                    answer.shown += calm() || document.hidden
                        ? waiting
                        : Math.ceil(Math.max(elapsed * 0.09, waiting * (1 - Math.exp(-elapsed / 380))));
                    answer.html = renderMarkdown(answer.text.slice(0, answer.shown), {
                        partial: answer.live || answer.shown < answer.text.length,
                    });
                    this.keepUp();
                }

                if (answer.live || answer.stepsShown < answer.steps.length || answer.shown < answer.text.length) {
                    soon(tick);

                    return;
                }

                answer.html = renderMarkdown(answer.text);
                answer.settled = true;
                this.announcement = answer.error ?? 'Jawaban selesai.';
                this.keepUp();
            };

            soon(tick);
        },

        stop() {
            request?.abort();
        },

        /** The stop button goes as it is pressed; whoever pressed it lands in the field. */
        halt() {
            this.stop();
            this.focusField();
        },

        /** Ask the last question again, in place of the answer that failed. */
        retry() {
            const last = this.messages.findLastIndex((message) => message.role === 'user');

            if (last < 0 || this.busy) {
                return;
            }

            const [question] = this.messages.splice(last);

            this.ask(question.text, { retry: true });
        },

        /** On the stage a station is shown by turning the camera to it. */
        pointCamera(card) {
            if (card.type === 'station' && window.location.pathname.startsWith('/digital-twin') && !Alpine.store('viewer').open
                && Alpine.store('site').markerByCode(card.code)) {
                window.dispatchEvent(new CustomEvent('focus-station', { detail: card.code }));
            }
        },

        visit(card) {
            if (window.location.pathname.startsWith('/digital-twin')) {
                Alpine.store('viewer').open360(card.code);

                if (window.innerWidth < 1280) {
                    this.close();
                }

                return;
            }

            window.location.href = card.href;
        },

        /* -------------------------------------------------- conversations */

        async load(id, { quiet = false } = {}) {
            const mine = (latest += 1);

            // What was said so far is kept on the server, like any other stop.
            this.stop();
            this.loading = true;
            this.trouble = null;

            try {
                const { data } = await getJson(`/api/assistant/conversations/${id}`);

                if (mine !== latest) {
                    return;
                }

                this.conversation = id;
                this.messages = data.map((message) => line(message.role, {
                    ...message,
                    html: message.role === 'assistant' ? renderMarkdown(message.text) : '',
                    shown: message.text.length,
                    steps: message.steps ?? [],
                    stepsShown: (message.steps ?? []).length,
                    cards: (message.cards ?? []).map((card, index) => ({ ...card, key: `h${message.id}c${index}` })),
                    at: new Date(message.at).getTime(),
                }));

                // The page changed while an answer was being written.
                if (this.messages.at(-1)?.role === 'user') {
                    this.messages.push(line('assistant', { stopped: true }));
                }

                this.view = 'chat';
                this.following = true;
                this.remember();
                Alpine.nextTick(() => this.toBottom());
            } catch (error) {
                // Deleted, or somebody else's: start clean. Anything else is a
                // bad moment for the server, and the conversation is still
                // there on the next page.
                if (mine === latest && error.status === 404) {
                    this.fresh({ quiet });
                } else if (mine === latest) {
                    this.trouble = 'Percakapan gagal dimuat. Coba buka lagi.';
                }
            } finally {
                if (mine === latest) {
                    this.loading = false;
                }
            }

            if (!quiet) {
                this.focusField();
            }
        },

        fresh({ quiet = false } = {}) {
            latest += 1;
            this.stop();
            this.messages = [];
            this.conversation = null;
            this.view = 'chat';
            this.draft = '';
            this.loading = false;
            this.trouble = null;
            this.remember();

            if (!quiet) {
                this.focusField();
            }
        },

        async browse() {
            this.view = this.view === 'history' ? 'chat' : 'history';

            if (this.view === 'chat') {
                Alpine.nextTick(() => this.toBottom());

                return;
            }

            this.threadsFailed = false;
            this.trouble = null;

            try {
                this.threads = (await getJson('/api/assistant/conversations')).data;
            } catch {
                // An empty list and a list that did not load are not the same
                // news, and only one of them means nothing was kept.
                this.threadsFailed = true;
            }
        },

        async forget(id) {
            if (this.doomed !== id) {
                this.doomed = id;

                return;
            }

            this.doomed = null;
            this.trouble = null;

            // Or the rest of the answer lands in a conversation that is gone.
            if (id === this.conversation) {
                this.stop();
            }

            try {
                await deleteJson(`/api/assistant/conversations/${id}`);
            } catch {
                this.trouble = 'Percakapan gagal dihapus. Coba lagi.';

                return;
            }

            this.threads = (this.threads ?? []).filter((thread) => thread.id !== id);

            if (id === this.conversation) {
                this.messages = [];
                this.conversation = null;
                this.remember();
            }

            document.getElementById('assistant-history')?.focus({ preventScroll: true });
        },

        when: (iso) => relativeTime(iso),

        /* -------------------------------------------------------- the log */

        log: () => document.getElementById('assistant-log'),

        toBottom() {
            const log = this.log();

            if (log) {
                log.scrollTop = log.scrollHeight;
                this.following = true;
            }
        },

        /**
         * Follow the answer down, but never past the question it belongs to.
         *
         * Chasing the last line of a long answer leaves the reader at the end
         * of something they have not read yet. Once the question is at the top
         * the page holds still and the rest is there to scroll to.
         */
        keepUp() {
            if (this.following) {
                Alpine.nextTick(() => {
                    const log = this.log();
                    const question = [...(log?.querySelectorAll('.assistant__question') ?? [])].at(-1);

                    if (question && this.following) {
                        const top = question.getBoundingClientRect().top - log.getBoundingClientRect().top + log.scrollTop;

                        log.scrollTop = Math.min(log.scrollHeight - log.clientHeight, top - 12);
                    }
                });
            }
        },

        scrolled(log) {
            this.following = log.scrollHeight - log.scrollTop - log.clientHeight < 72;
        },

        /* ---------------------------------------------------------- voice */

        listen() {
            if (this.listening) {
                recogniser?.stop();

                return;
            }

            recogniser = new Recogniser();
            recogniser.lang = 'id-ID';
            recogniser.interimResults = true;

            const before = this.draft ? `${this.draft.trim()} ` : '';

            recogniser.onresult = (event) => {
                this.draft = before + Array.from(event.results, (result) => result[0].transcript).join(' ');
            };
            recogniser.onend = () => {
                this.listening = false;
            };
            recogniser.onerror = ({ error }) => {
                if (error !== 'aborted' && error !== 'no-speech') {
                    this.trouble = 'Mikrofon tidak bisa dipakai. Periksa izinnya di browser.';
                }
            };
            this.trouble = null;
            recogniser.start();
            this.listening = true;
        },
    });

    /*
    | Before Alpine draws anything, so a panel left open on the last page is
    | simply there on this one instead of arriving again. A prerendered page
    | was built earlier: it reads the state once more when it is opened, and
    | only then asks for the conversation.
    */
    Alpine.store('assistant').restore();
    whenPageIsActive(() => Alpine.store('assistant').arrive());

    /* ------------------------------------------------------------ the cards */

    /**
     * Readings: whatever is out of line first, the rest folded after five.
     *
     * Beside another card they fold up altogether. A gauge or a chart is what
     * the answer leans on then, and a list of numbers above it only pushes the
     * answer off the screen.
     */
    Alpine.data('assistantReadings', (card, message) => ({
        all: false,
        // Older answers can hold the same reading twice, and two rows under one
        // key lose one of them.
        rows: [...new Map(card.items.map((row) => [row.station + row.metric, row])).values()]
            .sort((a, b) => (RANK[b.status] ?? 0) - (RANK[a.status] ?? 0)),
        color: statusColor,

        get limit() {
            return message.cards.length > 1 ? this.rows.filter((row) => row.status !== 'normal').slice(0, 5).length : 5;
        },

        get visible() {
            return this.all ? this.rows : this.rows.slice(0, this.limit);
        },

        href: (row) => `/analisa?${new URLSearchParams({ stasiun: row.station, parameter: row.metric, tampilan: 'analisa', rentang: '7d' })}`,
    }));

    Alpine.data('assistantChart', (card) => ({
        color: (index) => ['#47a6ff', '#34d399', '#fbbf24', '#c084fc'][index % 4],

        init() {
            this.$nextTick(() => this.draw());
        },

        async draw() {
            const plot = this.$refs.plot;

            if (!plot) {
                return;
            }

            const two = card.units.length > 1;

            await seriesChart(plot, card.series, {
                units: card.units,
                thresholds: card.thresholds,
                compact: true,
                zoom: false,
                legend: false,
                grid: { top: 12, right: two ? 44 : 10, bottom: 22, left: 44 },
            });
        },

        destroy() {
            if (this.$refs.plot) {
                disposeChart(this.$refs.plot);
            }
        },
    }));

    /**
     * A staff gauge laid on its side: the band the reading stands in, the
     * limits ahead of it, and where a scenario would put it.
     */
    Alpine.data('assistantGauge', (card) => ({
        color: statusColor,

        get scale() {
            const upper = card.marks.filter((mark) => mark.side === 'atas').map((mark) => mark.value);
            const lower = card.marks.filter((mark) => mark.side === 'bawah').map((mark) => mark.value);
            const points = [card.value, card.projected?.value].filter((value) => value !== null && value !== undefined);
            const top = Math.max(...upper, ...points);
            const bottom = Math.min(...points);
            // The floor of the normal band only matters to a reading near it;
            // drawn every time it squeezes the limits that do into one corner.
            const near = lower.find((value) => bottom - value < (top - bottom) * 0.5 || bottom < value);
            const low = near !== undefined ? Math.min(near, bottom) : bottom - (top - bottom) * 0.35;
            const pad = (top - low) * 0.05 || 1;

            return { low: near !== undefined ? low - pad : low, high: top + pad };
        },

        at(value) {
            const { low, high } = this.scale;

            return Math.min(100, Math.max(0, ((value - low) / (high - low)) * 100));
        },

        /** Coloured stretches between the limits, left to right. */
        get bands() {
            const marks = [...card.marks].sort((a, b) => a.value - b.value);
            const edges = [
                { from: this.scale.low, status: marks[0]?.side === 'bawah' ? 'waspada' : 'normal' },
                ...marks.map((mark) => ({ from: mark.value, status: mark.side === 'bawah' ? 'normal' : mark.status })),
            ];

            return edges.map((edge, index) => {
                const left = this.at(edge.from);

                return { left, width: Math.max(0, this.at(edges[index + 1]?.from ?? this.scale.high) - left), color: statusColor(edge.status) };
            }).filter((band) => band.width > 0);
        },

        get limits() {
            return card.marks.filter((mark) => mark.value >= this.scale.low && mark.value <= this.scale.high);
        },
    }));

    Alpine.data('assistantDownload', (card) => ({
        state: 'idle',

        async make() {
            this.state = 'busy';

            try {
                const { data } = await postJson('/api/reports', card.payload);

                window.location.href = `/api/reports/${data.id}/download`;
                this.state = 'done';
            } catch {
                this.state = 'failed';
            }
        },
    }));

    /**
     * A maintenance request the assistant drafted. Nothing leaves until the
     * reader presses the button, and what leaves is what they see: every field
     * is theirs to change.
     */
    Alpine.data('assistantTicket', (card) => ({
        title: card.title,
        priority: card.priority,
        body: card.body,
        state: 'idle',

        // Remembered by what was drafted, or reloading the page offers it
        // again. Not by message: one answer can carry two drafts, and one can
        // be sent before the answer has an id.
        slip: `assistant.sent.${Alpine.store('assistant').conversation}.${card.station}.${card.title}`,

        init() {
            if (window.localStorage.getItem(this.slip)) {
                this.state = 'sent';
            }
        },

        async send() {
            if (!this.title.trim()) {
                return;
            }

            this.state = 'busy';

            try {
                await postJson('/api/maintenance/requests', {
                    title: this.title.trim(),
                    station: card.station,
                    type: card.kind,
                    priority: this.priority,
                    body: this.body.trim() || null,
                });

                this.state = 'sent';
                window.localStorage.setItem(this.slip, '1');
            } catch {
                this.state = 'failed';
            }
        },
    }));

    Alpine.data('assistantCopy', (message) => ({
        copied: false,

        async copy() {
            this.copied = await copyText(message.text.replace(/\*\*/g, '')).catch(() => false);
            window.setTimeout(() => {
                this.copied = false;
            }, 1600);
        },
    }));
}
