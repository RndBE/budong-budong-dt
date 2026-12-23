{{-- The assistant.

     It takes the summary column's place on the right and the page makes room
     (`app-frame--assistant` widens `--panel-w`), because half of what it says
     is about what is on the page: covering the dam to talk about the dam would
     be a poor trade. Below xl it slides over, and on a phone it is the screen.

     The panel is one opaque plate, not `.glass`: it slides, and nothing that
     moves here may carry a backdrop filter. --}}
<aside class="assistant chrome-scale" id="assistant" x-data x-cloak
       x-init="$store.assistant.boot(@js([
           'name' => config('assistant.name'),
           {{-- A section comes back escaped, and this one is not going into HTML. --}}
           'page' => trim(html_entity_decode($__env->yieldContent('title', 'Digital Twin'), ENT_QUOTES)),
           'mode' => \App\Services\Assistant\Assistant::mode(),
       ]))"
       :class="{ 'assistant--open': $store.assistant.open, 'assistant--wide': $store.assistant.wide, 'assistant--ready': $store.assistant.ready }"
       :inert="!$store.assistant.open"
       :aria-hidden="!$store.assistant.open"
       aria-label="{{ config('assistant.name') }}"
       x-effect="$store.assistant.open; $store.assistant.cover()" @resize.window.debounce.150ms="$store.assistant.cover()"
       @keydown.escape.stop="$store.assistant.close()">

    <header class="assistant__head">
        <x-reservoir class="size-9"/>
        <div class="min-w-0 flex-1 leading-tight">
            <h2 class="truncate text-[15px] font-bold text-white">{{ config('assistant.name') }}</h2>
            {{-- Which brain is answering is said plainly: a rule engine and a
                 language model deserve different amounts of trust. --}}
            <p class="mt-0.5 truncate text-[11.5px] text-mist-300"
               x-text="$store.assistant.busy ? 'Sedang bekerja…' : ($store.assistant.mode === 'model' ? 'Membaca data langsung' : 'Mode lokal, tanpa model bahasa')"></p>
        </div>

        <button type="button" class="assistant__tool" title="Riwayat percakapan" aria-label="Riwayat percakapan"
                :aria-pressed="$store.assistant.view === 'history'" @click="$store.assistant.browse()">
            <x-icon name="history" class="size-[18px]"/>
        </button>
        <button type="button" class="assistant__tool" title="Percakapan baru" aria-label="Percakapan baru"
                :disabled="!$store.assistant.messages.length && $store.assistant.view === 'chat'" @click="$store.assistant.fresh()">
            <x-icon name="plus" class="size-[18px]"/>
        </button>
        <button type="button" class="assistant__tool assistant__widen"
                :title="$store.assistant.wide ? 'Persempit' : 'Perlebar'" :aria-label="$store.assistant.wide ? 'Persempit panel' : 'Perlebar panel'"
                :aria-pressed="$store.assistant.wide" @click="$store.assistant.widen()">
            <x-icon name="expand" class="size-4"/>
        </button>
        <button type="button" class="assistant__tool" title="Tutup" aria-label="Tutup asisten" @click="$store.assistant.close()">
            <x-icon name="x" class="size-[18px]"/>
        </button>
    </header>

    {{-- Earlier conversations ------------------------------------------- --}}
    <div class="assistant__log" id="assistant-history" tabindex="-1" x-show="$store.assistant.view === 'history'" x-cloak>
        <h3 class="mb-2 text-[13px] font-semibold text-white">Percakapan sebelumnya</h3>
        <p class="py-2 text-[13px] text-state-siaga" role="alert" x-show="$store.assistant.trouble" x-text="$store.assistant.trouble"></p>

        <template x-if="$store.assistant.threads === null && !$store.assistant.threadsFailed">
            <p class="py-3 text-[13px] text-mist-300">Memuat…</p>
        </template>
        <template x-if="$store.assistant.threadsFailed">
            <p class="py-3 text-[13px] text-state-siaga">Riwayat gagal dimuat. Tutup lalu buka lagi untuk mencoba ulang.</p>
        </template>
        <template x-if="$store.assistant.threads?.length === 0">
            <p class="py-3 text-[13px] text-mist-300">Belum ada. Pertanyaan pertama Anda akan tersimpan di sini.</p>
        </template>

        <ul>
            <template x-for="thread in ($store.assistant.threads ?? [])" :key="thread.id">
                <li class="group flex items-center gap-1 border-b border-white/7">
                    <button type="button" class="min-w-0 flex-1 py-3 text-left" @click="$store.assistant.load(thread.id)">
                        <span class="block truncate text-[13.5px] font-medium text-mist-100 group-hover:text-white" x-text="thread.title"></span>
                        <span class="block text-[11.5px] text-mist-400" x-text="$store.assistant.when(thread.at)"></span>
                    </button>
                    {{-- There is no getting one back, so the bin asks once. --}}
                    <button type="button" class="assistant__tool" title="Hapus percakapan"
                            :class="$store.assistant.doomed === thread.id && 'is-asking'"
                            :aria-label="($store.assistant.doomed === thread.id ? 'Tekan lagi untuk menghapus: ' : 'Hapus percakapan: ') + thread.title"
                            @click="$store.assistant.forget(thread.id)" @blur="$store.assistant.doomed = null">
                        <x-icon name="trash" class="size-4" x-show="$store.assistant.doomed !== thread.id"/>
                        <span x-show="$store.assistant.doomed === thread.id" x-cloak>Hapus?</span>
                    </button>
                </li>
            </template>
        </ul>
    </div>

    {{-- The conversation ------------------------------------------------- --}}
    <div class="assistant__log" id="assistant-log" role="log" aria-live="off" tabindex="0" aria-label="Percakapan"
         x-show="$store.assistant.view === 'chat'" :aria-busy="$store.assistant.busy"
         @scroll.passive="$store.assistant.scrolled($el)">

        {{-- Opening: already an answer, then what else to ask from here. --}}
        <template x-if="!$store.assistant.messages.length && !$store.assistant.loading">
            <div class="assistant__opening">
                <x-reservoir class="size-20"/>

                <p class="assistant__brief">
                    <span x-text="$store.assistant.greeting + '.'"></span>
                    <template x-if="$store.assistant.brief">
                        <span>
                            Muka air waduk
                            <b class="tnum" :style="`color:${window.statusColor($store.assistant.brief.status)}`" x-text="$store.assistant.brief.level"></b>,
                            <span x-text="$store.assistant.brief.place"></span>
                            <b :style="`color:${window.statusColor($store.assistant.brief.alertStatus)}`" x-text="$store.assistant.brief.alerts"></b>
                            <b class="text-state-siaga" x-show="$store.assistant.brief.silence" x-text="$store.assistant.brief.silence"></b>
                        </span>
                    </template>
                </p>

                <ul class="mt-5">
                    <template x-for="opener in $store.assistant.openers" :key="opener.text">
                        <li>
                            <button type="button" class="assistant__opener" @click="$store.assistant.ask(opener.text)">
                                <span x-text="opener.text"></span>
                                <x-icon name="arrow-up" class="size-4 rotate-45"/>
                            </button>
                        </li>
                    </template>
                </ul>
            </div>
        </template>

        <template x-for="message in $store.assistant.messages" :key="message.key">
            <div class="assistant__turn">
                <template x-if="message.role === 'user'">
                    <p class="assistant__question" x-text="message.text"></p>
                </template>

                <template x-if="message.role === 'assistant'">
                    <article>
                        {{-- What was looked at. Written out while it happens,
                             folded to one line once the answer is there. --}}
                        <template x-if="!message.settled && message.shown === 0 && !message.error">
                            <ol class="assistant__steps">
                                <template x-for="(step, index) in message.steps.slice(0, message.stepsShown)" :key="index">
                                    <li :class="index === message.stepsShown - 1 && 'is-now'" x-text="step"></li>
                                </template>
                                <template x-if="message.stepsShown === 0 || message.thinking">
                                    <li class="is-now" x-text="message.stepsShown === 0 ? 'Memahami pertanyaan' : 'Menganalisis hasilnya'"></li>
                                </template>
                            </ol>
                        </template>

                        <template x-if="(message.settled || message.shown > 0) && message.steps.length">
                            <details class="assistant__trace">
                                <summary>
                                    <x-icon name="check" class="size-3.5 text-state-normal"/>
                                    <span x-text="message.steps.length + ' langkah' + (message.seconds ? ' dalam ' + message.seconds.toLocaleString('id-ID') + ' detik' : '')"></span>
                                    <x-icon name="chevron-down" class="size-3 transition"/>
                                </summary>
                                <ol class="assistant__steps">
                                    <template x-for="(step, index) in message.steps" :key="index">
                                        <li x-text="step"></li>
                                    </template>
                                </ol>
                            </details>
                        </template>

                        {{-- Evidence, above the words that lean on it. Each card
                             waits for its own step and then stays: taken out and
                             put back by a later one, a chart is drawn again and
                             a ticket loses what was typed into it. --}}
                        <template x-for="card in message.cards.filter((card) => message.settled || message.stepsShown >= card.after)" :key="card.key">
                            <div class="assistant__card">
                                @include('partials.assistant.cards')
                            </div>
                        </template>

                        <div class="answer" :class="!message.settled && message.shown > 0 && 'answer--writing'" x-html="message.html"></div>

                        <template x-if="message.settled && (message.error || message.stopped)">
                            <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px]" :class="message.error ? 'text-state-siaga' : 'text-mist-400'">
                                <span x-text="message.error ?? 'Jawaban dihentikan.'"></span>
                                <button type="button" class="font-semibold text-brand-300 hover:text-white" @click="$store.assistant.retry()"
                                        x-show="message === $store.assistant.messages.at(-1)">Tanya lagi</button>
                            </p>
                        </template>

                        <template x-if="message.settled && message.text">
                            <footer class="assistant__foot" x-data="assistantCopy(message)">
                                <template x-if="message.sources.length">
                                    <p class="min-w-0 flex-1">
                                        Dibaca dari
                                        <template x-for="(source, index) in message.sources.slice(0, 4)" :key="source.station">
                                            <span><span x-show="index > 0">, </span><a :href="'/analisa?' + new URLSearchParams({ stasiun: source.station, parameter: source.metric, tampilan: 'analisa', rentang: '7d' })"
                                                :title="(source.read ?? [source.label]).join(', ') + (source.at ? ', pukul ' + source.at : '')" x-text="source.name"></a></span>
                                        </template><span x-show="message.sources.length > 4" x-text="' dan ' + (message.sources.length - 4) + ' lainnya'"></span>
                                    </p>
                                </template>
                                <button type="button" class="assistant__tool ml-auto" :title="copied ? 'Tersalin' : 'Salin jawaban'"
                                        :aria-label="copied ? 'Tersalin' : 'Salin jawaban'" @click="copy()">
                                    <x-icon name="copy" class="size-4" x-show="!copied"/>
                                    <x-icon name="check" class="size-4 text-state-normal" x-show="copied" x-cloak/>
                                </button>
                            </footer>
                        </template>

                        <template x-if="message.settled && message.suggestions.length && message === $store.assistant.messages.at(-1)">
                            <div class="mt-3 flex flex-wrap gap-2">
                                <template x-for="idea in message.suggestions" :key="idea">
                                    <button type="button" class="assistant__idea" x-text="idea" @click="$store.assistant.ask(idea)"></button>
                                </template>
                            </div>
                        </template>
                    </article>
                </template>
            </div>
        </template>
    </div>

    <p class="sr-only" aria-live="polite" x-text="$store.assistant.announcement"></p>

    {{-- Asking ----------------------------------------------------------- --}}
    <form class="assistant__ask" x-show="$store.assistant.view === 'chat'" @submit.prevent.stop="$store.assistant.submit()">
        <button type="button" class="assistant__down" x-show="!$store.assistant.following && $store.assistant.messages.length" x-cloak
                title="Ke jawaban terbaru" aria-label="Ke jawaban terbaru" @click="$store.assistant.toBottom()">
            <x-icon name="arrow-down" class="size-4"/>
        </button>

        <div class="assistant__field">
            {{-- Sixteen pixels on touch screens: iOS zooms the page into any
                 field set smaller than that. --}}
            <textarea id="assistant-field" rows="1" maxlength="2000" enterkeyhint="send"
                      aria-label="Pertanyaan untuk {{ config('assistant.name') }}"
                      :placeholder="$store.assistant.listening ? 'Mendengarkan…' : 'Tanya tentang ' + $store.assistant.contextLabel"
                      x-model="$store.assistant.draft"
                      x-effect="$store.assistant.draft; $nextTick(() => { $el.style.height = 'auto'; $el.style.overflowY = $el.scrollHeight > 132 ? 'auto' : 'hidden'; $el.style.height = Math.min($el.scrollHeight, 132) + 'px' })"
                      @keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); $store.assistant.submit() }"></textarea>

            <button type="button" class="assistant__tool" x-show="$store.assistant.canListen" x-cloak
                    :class="$store.assistant.listening && 'is-listening'"
                    :title="$store.assistant.listening ? 'Berhenti merekam' : 'Tanya dengan suara'"
                    :aria-label="$store.assistant.listening ? 'Berhenti merekam' : 'Tanya dengan suara'"
                    :aria-pressed="$store.assistant.listening" @click="$store.assistant.listen()">
                <x-icon name="mic" class="size-[18px]"/>
            </button>

            <button type="submit" class="assistant__send" x-show="!$store.assistant.busy" title="Kirim" aria-label="Kirim pertanyaan"
                    :disabled="!$store.assistant.draft.trim()">
                <x-icon name="arrow-up" class="size-[18px]"/>
            </button>
            <button type="button" class="assistant__send" x-show="$store.assistant.busy" x-cloak title="Hentikan jawaban" aria-label="Hentikan jawaban"
                    @click="$store.assistant.halt()">
                <x-icon name="stop" class="size-[18px]"/>
            </button>
        </div>

        <p class="mt-2 text-center text-[12px] text-state-siaga" role="alert" x-show="$store.assistant.trouble" x-text="$store.assistant.trouble" x-cloak></p>
        <p class="mt-2 text-center text-[11px] text-mist-400" x-show="!$store.assistant.trouble">Asisten bisa keliru. Cek angka penting di Analisa &amp; Grafik sebelum bertindak.</p>
    </form>
</aside>
