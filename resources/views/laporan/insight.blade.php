<x-app-layout title="{{ __('Insight operasional') }}">
    @php
        $kpi = $report['kpi'];
        $minutes = fn ($v) => $v === null ? '—' : $v.' '.__('mnt');
        $pct = fn ($v) => $v === null ? '—' : $v.'%';
        $hourMax = max(1, max($report['by_hour']));
        $dayMax = max(1, max($report['by_weekday']));
        $dayNames = [1 => __('Sen'), 2 => __('Sel'), 3 => __('Rab'), 4 => __('Kam'), 5 => __('Jum'), 6 => __('Sab'), 7 => __('Min')];
        $th = 'px-4 py-3';
        $delta = fn ($d) => $d > 0 ? '▲ '.$d : ($d < 0 ? '▼ '.abs($d) : '—');
    @endphp

    @include('laporan.partials.head', ['picker' => true, 'heading' => __('Insight operasional'), 'action' => route('laporan.insight')])

    @if ($kpi['total'] === 0)
        <x-ui.empty-state :title="__('Belum ada permintaan atau kendala pada rentang ini.')" :text="__('Data masuk dari grup WhatsApp (Laporan > Grup WhatsApp) dan dari menu Kendala / Permintaan tamu.')" />
    @else
        {{-- Temuan otomatis --}}
        @if ($report['findings'])
            <section class="card mb-6 p-5">
                <h2 class="text-section">{{ __('Temuan') }}</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-700">
                    @foreach ($report['findings'] as $finding)<li>{{ $finding }}</li>@endforeach
                </ul>
            </section>
        @endif

        <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Tugas') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $kpi['total'] }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $kpi['requests'] }} {{ __('permintaan') }} · {{ $kpi['issues'] }} {{ __('kendala') }} · {{ __('periode lalu') }} {{ $kpi['previous_total'] }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $kpi['whatsapp'] }} {{ __('dari WhatsApp') }} · {{ $kpi['open'] }} {{ __('masih terbuka') }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Median sampai diambil') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $minutes($kpi['claim_median']) }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $pct($kpi['fast_rate']) }} {{ __('diambil dalam :n mnt', ['n' => $target]) }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Median penyelesaian') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $minutes($kpi['work_median']) }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ __('Dari diambil sampai selesai; hanya yang dikonfirmasi.') }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Selesai dikonfirmasi') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums {{ ($kpi['confirm_rate'] ?? 100) < 70 ? 'text-amber-800' : 'text-emerald-700' }}">{{ $pct($kpi['confirm_rate']) }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $kpi['confirmed'] }} {{ __('dikonfirmasi') }} · {{ $kpi['auto'] }} {{ __('otomatis') }} · {{ $kpi['manual'] }} {{ __('manual') }}@if ($kpi['awaiting']) · {{ $kpi['awaiting'] }} {{ __('menunggu konfirmasi') }}@endif</p>
            </div>
        </div>

        {{-- Beban --}}
        <div class="mb-6 grid gap-4 lg:grid-cols-2">
            <section class="card p-5">
                <h2 class="text-section">{{ __('Per jam') }}</h2>
                <div class="mt-3 flex h-32 items-end gap-0.5" role="img" aria-label="{{ __('Jumlah tugas per jam') }}">
                    @foreach ($report['by_hour'] as $hour => $count)
                        <div class="flex-1" title="{{ sprintf('%02d.00', $hour) }} · {{ $count }}" style="height:{{ max(2, (int) round($count / $hourMax * 100)) }}%;background:{{ $count === $hourMax ? '#8a6a2a' : '#d9c28f' }};border-radius:2px 2px 0 0"></div>
                    @endforeach
                </div>
                <div class="mt-1 flex justify-between text-[11px] tabular-nums text-slate-400"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div>
            </section>
            <section class="card p-5">
                <h2 class="text-section">{{ __('Per hari') }}</h2>
                <div class="mt-3 flex h-32 items-end gap-2">
                    @foreach ($report['by_weekday'] as $day => $count)
                        <div class="flex flex-1 flex-col items-center justify-end gap-1" style="height:100%">
                            <span class="text-xs tabular-nums text-slate-500">{{ $count }}</span>
                            <div class="w-full" style="height:{{ max(2, (int) round($count / $dayMax * 80)) }}%;background:{{ $count === $dayMax ? '#8a6a2a' : '#d9c28f' }};border-radius:2px 2px 0 0"></div>
                            <span class="text-xs text-slate-500">{{ $dayNames[$day] }}</span>
                        </div>
                    @endforeach
                </div>
            </section>
        </div>

        {{-- Properti dan tamu --}}
        <div class="mb-6 grid gap-4 lg:grid-cols-2">
            @if ($report['categories'])
                <section class="card overflow-hidden">
                    <h2 class="text-section px-5 pt-5">{{ __('Kendala per kategori') }}</h2>
                    <table class="mt-2 min-w-full text-sm"><thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500"><tr><th class="{{ $th }}">{{ __('Kategori') }}</th><th class="{{ $th }} text-right">{{ __('Jumlah') }}</th><th class="{{ $th }} text-right">{{ __('vs lalu') }}</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">@foreach ($report['categories'] as $row)<tr><td class="{{ $th }}">{{ $row['label'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['count'] }}</td><td class="{{ $th }} text-right tabular-nums {{ $row['delta'] > 0 ? 'text-rose-700' : 'text-slate-500' }}">{{ $delta($row['delta']) }}</td></tr>@endforeach</tbody></table>
                </section>
            @endif
            @if ($report['kinds'])
                <section class="card overflow-hidden">
                    <h2 class="text-section px-5 pt-5">{{ __('Permintaan per jenis') }}</h2>
                    <table class="mt-2 min-w-full text-sm"><thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500"><tr><th class="{{ $th }}">{{ __('Jenis') }}</th><th class="{{ $th }} text-right">{{ __('Jumlah') }}</th><th class="{{ $th }} text-right">{{ __('vs lalu') }}</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">@foreach ($report['kinds'] as $row)<tr><td class="{{ $th }}">{{ $row['label'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['count'] }}</td><td class="{{ $th }} text-right tabular-nums {{ $row['delta'] > 0 ? 'text-rose-700' : 'text-slate-500' }}">{{ $delta($row['delta']) }}</td></tr>@endforeach</tbody></table>
                </section>
            @endif
            @if ($report['rooms'])
                <section class="card overflow-hidden lg:col-span-2">
                    <h2 class="text-section px-5 pt-5">{{ __('Kamar paling sering muncul') }}</h2>
                    <table class="mt-2 min-w-full text-sm"><thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500"><tr><th class="{{ $th }}">{{ __('Kamar') }}</th><th class="{{ $th }} text-right">{{ __('Kendala') }}</th><th class="{{ $th }} text-right">{{ __('Permintaan') }}</th><th class="{{ $th }}">{{ __('Paling sering') }}</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">@foreach ($report['rooms'] as $row)<tr><td class="{{ $th }} font-semibold tabular-nums">{{ $row['room'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['issues'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['requests'] }}</td><td class="{{ $th }}">{{ $row['top'] }}</td></tr>@endforeach</tbody></table>
                </section>
            @endif
        </div>

        {{-- Petugas dan departemen --}}
        @if ($report['by_staff'])
            <section class="card mb-6 overflow-hidden">
                <h2 class="text-section px-5 pt-5">{{ __('Petugas') }}</h2>
                <p class="px-5 text-xs text-slate-500">{{ __('Nama dari yang mengambil tugas. Median dihitung dari tugas yang punya data waktu.') }}</p>
                <div class="overflow-x-auto"><table class="mt-2 min-w-full text-sm"><thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500"><tr><th class="{{ $th }}">{{ __('Nama') }}</th><th class="{{ $th }} text-right">{{ __('Diambil') }}</th><th class="{{ $th }} text-right">{{ __('Dikonfirmasi') }}</th><th class="{{ $th }} text-right">{{ __('Otomatis') }}</th><th class="{{ $th }} text-right">{{ __('Manual') }}</th><th class="{{ $th }} text-right">{{ __('Terbuka') }}</th><th class="{{ $th }} text-right">{{ __('Median diambil') }}</th><th class="{{ $th }} text-right">{{ __('Median kerja') }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">@foreach ($report['by_staff'] as $row)<tr><td class="{{ $th }} font-medium">{{ $row['name'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['taken'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['confirmed'] }}</td><td class="{{ $th }} text-right tabular-nums {{ $row['auto'] ? 'text-amber-800' : 'text-slate-400' }}">{{ $row['auto'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['manual'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['open'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $minutes($row['claim']) }}</td><td class="{{ $th }} text-right tabular-nums">{{ $minutes($row['work']) }}</td></tr>@endforeach</tbody></table></div>
            </section>
        @endif
        <section class="card mb-6 overflow-hidden">
            <h2 class="text-section px-5 pt-5">{{ __('Departemen tujuan') }}</h2>
            <div class="overflow-x-auto"><table class="mt-2 min-w-full text-sm"><thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500"><tr><th class="{{ $th }}">{{ __('Departemen') }}</th><th class="{{ $th }} text-right">{{ __('Tugas') }}</th><th class="{{ $th }} text-right">{{ __('Terbuka') }}</th><th class="{{ $th }} text-right">{{ __('Median diambil') }}</th><th class="{{ $th }} text-right">{{ __('Dikonfirmasi') }}</th></tr></thead>
                <tbody class="divide-y divide-slate-100">@foreach ($report['by_department'] as $row)<tr><td class="{{ $th }} font-medium">{{ $row['name'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['count'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $row['open'] }}</td><td class="{{ $th }} text-right tabular-nums">{{ $minutes($row['claim']) }}</td><td class="{{ $th }} text-right tabular-nums">{{ $pct($row['confirm_rate']) }}</td></tr>@endforeach</tbody></table></div>
        </section>
        <p class="text-xs text-slate-500">{{ __('Durasi hanya dari selesai yang dikonfirmasi di grup. Tugas yang ditutup sistem atau ditandai manual dihitung terpisah dan tidak masuk median.') }}</p>
    @endif
</x-app-layout>
