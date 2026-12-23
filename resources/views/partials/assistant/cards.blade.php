{{-- One piece of evidence. `card` and `message` come from the loop around it;
     the types are the ones `App\Services\Assistant\Toolbox` makes. --}}

{{-- Readings: a list of instruments, worst first. ------------------------- --}}
<template x-if="card.type === 'readings'">
    <div x-data="assistantReadings(card, message)">
        <h4 class="assistant__card-title" x-text="card.title"></h4>
        <ul>
            <template x-for="row in visible" :key="row.station + row.metric">
                <li>
                    <a class="assistant__reading" :href="href(row)" :title="'Buka ' + row.label + ' di Analisa'">
                        <span class="status-dot" :style="`background:${color(row.status)}`" :title="row.status_label"></span>
                        <span class="min-w-0 flex-1 truncate">
                            <span class="text-mist-100" x-text="row.label"></span>
                            <span class="text-mist-400" x-text="row.station_name"></span>
                        </span>
                        {{-- In words as well: a colour alone says nothing to some readers. --}}
                        <span class="shrink-0 text-[11.5px]" :style="`color:${color(row.status)}`" x-show="row.status !== 'normal'" x-text="row.status_label"></span>
                        <span class="tnum shrink-0 text-right">
                            <b :style="row.status !== 'normal' && `color:${color(row.status)}`" x-text="row.value"></b>
                            <span class="text-mist-400" x-text="row.unit"></span>
                        </span>
                    </a>
                </li>
            </template>
        </ul>
        <button type="button" class="assistant__more" x-show="rows.length > limit" @click="all = !all" :aria-expanded="all"
                x-text="all ? 'Ringkas' : (limit ? (rows.length - limit) + ' bacaan lainnya' : 'Lihat ' + rows.length + ' bacaan')"></button>
    </div>
</template>

{{-- Chart ----------------------------------------------------------------- --}}
<template x-if="card.type === 'chart'">
    <div x-data="assistantChart(card)">
        <div class="flex items-baseline justify-between gap-3">
            <h4 class="assistant__card-title" x-text="card.title"></h4>
            <span class="tnum shrink-0 text-[11.5px] text-mist-400" x-text="card.range"></span>
        </div>
        <ul class="flex flex-wrap gap-x-4 gap-y-0.5 text-[11.5px] text-mist-300">
            <template x-for="(series, index) in card.series" :key="series.name">
                <li class="flex items-center gap-1.5">
                    <i class="h-[3px] w-3.5 rounded-full" :style="`background:${color(index)}`"></i>
                    <span x-text="series.name"></span>
                    <span class="text-mist-400" x-text="series.unit"></span>
                </li>
            </template>
        </ul>
        <div class="mt-1.5 h-44 w-full" data-chart x-ref="plot" role="img" :aria-label="'Grafik ' + card.title + ', ' + card.range"></div>
    </div>
</template>

{{-- Staff gauge ----------------------------------------------------------- --}}
<template x-if="card.type === 'gauge'">
    <div x-data="assistantGauge(card)">
        <div class="flex items-baseline justify-between gap-3">
            <h4 class="assistant__card-title"><span x-text="card.title"></span> <span class="font-normal text-mist-400" x-text="card.station"></span></h4>
            <span class="tnum shrink-0 text-[13px] text-mist-300"><b class="text-[17px]" :style="`color:${color(card.status)}`" x-text="card.formatted"></b> <span x-text="card.unit"></span></span>
        </div>

        <div class="staff" role="img"
             :aria-label="`${card.title} ${card.formatted} ${card.unit}` + (card.projected ? `, ${card.projected.caption}: ${card.projected.formatted} ${card.unit}` : '')">
            <template x-for="(band, index) in bands" :key="index">
                <span class="staff__band" :style="`left:${band.left}%;width:${band.width}%;--band:${band.color}`"></span>
            </template>
            <template x-if="card.projected">
                <span class="staff__path" :style="`left:${Math.min(at(card.value), at(card.projected.value))}%;width:${Math.abs(at(card.projected.value) - at(card.value))}%`"></span>
            </template>
            <span class="staff__now" :style="`left:${at(card.value)}%`"></span>
            <template x-if="card.projected">
                <span class="staff__then" :style="`left:${at(card.projected.value)}%;--band:${color(card.projected.status)}`"></span>
            </template>
        </div>

        <template x-if="card.projected">
            <p class="tnum mt-2 text-[12.5px] text-mist-200">
                <span x-text="card.projected.caption"></span>:
                <b :style="`color:${color(card.projected.status)}`" x-text="card.projected.formatted + ' ' + card.unit"></b>
            </p>
        </template>
        <ul class="tnum mt-1.5 flex flex-wrap gap-x-3.5 gap-y-0.5 text-[11.5px] text-mist-300">
            <template x-for="mark in limits" :key="mark.label">
                <li class="flex items-center gap-1.5">
                    <i class="h-2.5 w-[2px] rounded-full" :style="`background:${mark.label.startsWith('Batas') ? '#9db4cc' : color(mark.status)}`"></i>
                    <span x-text="mark.label + ' ' + mark.formatted"></span>
                </li>
            </template>
        </ul>
    </div>
</template>

{{-- A place on the dam ---------------------------------------------------- --}}
<template x-if="card.type === 'station'">
    <button type="button" class="assistant__place" @click="$store.assistant.visit(card)">
        <img :src="card.thumb" alt="" loading="lazy" x-show="card.thumb">
        <span class="assistant__place-text">
            <span class="flex items-center gap-2">
                <span class="status-dot" :style="`background:${window.statusColor(card.status)}`"></span>
                <b x-text="card.name"></b>
            </span>
            <span class="text-mist-200" x-text="card.zone + ', ' + card.status_label.toLowerCase()"></span>
        </span>
        <span class="assistant__place-go">
            Lihat 360°
            <x-icon name="arrow-right" class="size-4"/>
        </span>
    </button>
</template>

{{-- Something to take away ------------------------------------------------- --}}
<template x-if="card.type === 'download'">
    <div class="flex items-center gap-3 py-1" x-data="assistantDownload(card)">
        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-white/7 text-brand-300"><x-icon name="document" class="size-[18px]"/></span>
        <span class="min-w-0 flex-1">
            <span class="line-clamp-2 text-[13px] leading-snug text-mist-100" x-text="card.detail"></span>
            <span class="block text-[11.5px] text-state-siaga" x-show="state === 'failed'" x-cloak>Laporan gagal dibuat. Coba lagi.</span>
        </span>
        <template x-if="card.kind === 'csv'">
            <a class="assistant__act" :href="card.href" download><x-icon name="download" class="size-4"/> <span x-text="card.label"></span></a>
        </template>
        <template x-if="card.kind === 'report'">
            <button type="button" class="assistant__act" :disabled="state === 'busy'" @click="make()">
                <x-icon name="download" class="size-4"/>
                <span x-text="{ idle: card.label, busy: 'Menyusun laporan…', done: 'Unduh lagi', failed: 'Coba lagi' }[state]"></span>
            </button>
        </template>
    </div>
</template>

{{-- A request that has not been sent --------------------------------------- --}}
<template x-if="card.type === 'ticket'">
    <form x-data="assistantTicket(card)" @submit.prevent.stop="send()">
        <h4 class="assistant__card-title"><span x-text="state === 'sent' ? 'Permintaan terkirim' : 'Draf permintaan perawatan'"></span>
            <span class="font-normal text-mist-400" x-text="card.station_name"></span></h4>

        <template x-if="state === 'sent'">
            <p class="text-[13px] text-mist-200"><span x-text="title"></span>. <a class="font-semibold text-brand-300 hover:text-white" href="{{ route('maintenance') }}">Buka di Perawatan</a></p>
        </template>

        <div x-show="state !== 'sent'" class="mt-1 grid gap-2">
            <label class="assistant__input">
                <span>Judul</span>
                <input type="text" maxlength="160" required x-model="title">
            </label>
            <label class="assistant__input">
                <span>Uraian untuk teknisi</span>
                <textarea rows="5" maxlength="2000" x-model="body"></textarea>
            </label>
            <div class="flex items-end justify-between gap-3">
                <label class="assistant__input w-36">
                    <span>Prioritas</span>
                    <select x-model="priority">
                        <option value="rendah">Rendah</option>
                        <option value="normal">Normal</option>
                        <option value="tinggi">Tinggi</option>
                    </select>
                </label>
                <button type="submit" class="assistant__act" :disabled="state === 'busy' || !title.trim()">
                    <x-icon name="send" class="size-4"/>
                    <span x-text="state === 'busy' ? 'Mengirim…' : 'Kirim permintaan'"></span>
                </button>
            </div>
            <p class="text-[12px] text-state-siaga" x-show="state === 'failed'" x-cloak>Permintaan gagal dikirim. Periksa isiannya lalu coba lagi.</p>
        </div>
    </form>
</template>
