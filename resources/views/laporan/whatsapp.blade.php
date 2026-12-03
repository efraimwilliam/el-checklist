<x-app-layout title="{{ __('Rekap grup WhatsApp') }}">
    {{-- Isi pesan WhatsApp = data tak tepercaya: selalu {{ }}. --}}
    @php
        $who = fn ($task) => \App\Reports\WhatsAppRecap::who($task) ?? '—';
        $done = $tasks->whereNotNull('done_at');
        $claimed = $tasks->whereNull('done_at')->whereNotNull('claimed_at');
        $open = $tasks->whereNull('claimed_at');
        $th = 'px-4 py-3';
        $multiDay = ! $from->isSameDay($to);
        $duration = function ($from, $to) {
            if (! $to) {
                return '—';
            }
            $minutes = (int) $from->diffInMinutes($to);

            return $minutes >= 60 ? intdiv($minutes, 60).' '.__('j').' '.($minutes % 60).' '.__('mnt') : $minutes.' '.__('mnt');
        };
    @endphp

    <div class="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-page">{{ __('Grup WhatsApp') }}</h1>
            <p class="text-sm text-slate-500">{{ __('Permintaan dan kendala yang ditulis di grup kerja, dibaca otomatis dari log Aizen.') }}</p>
        </div>
        <form method="GET" action="{{ route('laporan.whatsapp') }}" class="print:hidden">
            <div class="relative w-max max-w-full" data-range-field data-max="{{ $today->toDateString() }}">
                <input type="hidden" name="from" value="{{ $from->toDateString() }}" data-range-from>
                <input type="hidden" name="to" value="{{ $to->toDateString() }}" data-range-to>
                <button type="button" class="input flex min-w-64 items-center gap-3 text-left" data-range-trigger aria-haspopup="dialog" aria-expanded="false"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8a6a2a" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg><span class="font-medium text-slate-800" data-range-label>{{ \App\Support\DateRange::label($from, $to) }}</span></button>
                <div class="cal-panel hidden" data-range-panel role="dialog" aria-label="{{ __('Pilih rentang tanggal') }}"></div>
            </div>
        </form>
    </div>

    @if ($tasks->isEmpty())
        <x-ui.empty-state :title="__('Belum ada permintaan / kendala dari grup WhatsApp pada rentang ini.')"
            :text="$messages ? __(':n pesan tersimpan, tidak ada yang terbaca sebagai permintaan atau kendala.', ['n' => $messages]) : __('Log ditarik dari Aizen tiap pukul 00.30 untuk hari sebelumnya.')" />
    @else
        <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Tugas dari grup') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $tasks->count() }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $tasks->where('kind', 'request')->count() }} {{ __('permintaan') }} · {{ $tasks->where('kind', 'issue')->count() }} {{ __('kendala') }} · {{ __('dari :n pesan', ['n' => $messages]) }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Selesai') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-emerald-700">{{ $done->count() }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Diambil, belum selesai') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums text-amber-800">{{ $claimed->count() }}</p>
            </div>
            <div class="card p-4">
                <p class="text-xs text-slate-500">{{ __('Masih terbuka') }}</p>
                <p class="mt-1 font-display text-3xl tabular-nums {{ $open->isEmpty() ? 'text-slate-900' : 'text-rose-700' }}">{{ $open->count() }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ __(':n dicocokkan dari nomor kamar (tebakan)', ['n' => $tasks->where('guessed', true)->count()]) }}</p>
            </div>
        </div>

        <section class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">
                        <tr>
                            <th class="{{ $th }}">{{ $multiDay ? __('Waktu') : __('Jam') }}</th><th class="{{ $th }}">{{ __('Kamar') }}</th><th class="{{ $th }}">{{ __('Isi') }}</th>
                            <th class="{{ $th }}">{{ __('Pelapor') }}</th><th class="{{ $th }}">{{ __('Penanganan') }}</th>
                            <th class="{{ $th }} text-right">{{ __('Durasi') }}</th><th class="{{ $th }}">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($tasks as $task)
                            <tr class="align-top">
                                <td class="{{ $th }} whitespace-nowrap tabular-nums">@if ($multiDay)<span class="block text-xs text-slate-500">{{ $task->sent_at->translatedFormat('D, d M') }}</span>@endif{{ $task->sent_at->format('H:i') }}</td>
                                <td class="{{ $th }} font-semibold tabular-nums">{{ $task->room }}</td>
                                <td class="{{ $th }} min-w-64">
                                    <p class="font-medium text-slate-900">{{ $task->kind === 'issue' ? __('Kendala') : __('Permintaan') }}: {{ $task->summary }}</p>
                                    <p class="mt-0.5 whitespace-pre-line text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($task->body, 240) }}</p>
                                    @if ($task->group_label)<p class="mt-0.5 text-xs text-slate-400">{{ $task->group_label }}</p>@endif
                                </td>
                                <td class="{{ $th }}">{{ $who($task) }}</td>
                                <td class="{{ $th }}">
                                    {{-- Satu nama bila yang mengambil = yang menyelesaikan (umumnya); selain itu dua baris. --}}
                                    @if (! $task->claimed_at)—
                                    @elseif ($task->done_at && $task->done_by === $task->claimed_by)<span class="font-medium text-slate-900">{{ $task->done_by ?? '—' }}</span>
                                        <span class="block text-xs tabular-nums text-slate-500">{{ __('ambil') }} {{ $task->claimed_at->format('H:i') }} · {{ __('selesai') }} {{ $task->done_at->format('H:i') }}</span>
                                    @else<span class="font-medium text-slate-900">{{ $task->claimed_by ?? '—' }}</span> <span class="text-xs tabular-nums text-slate-500">{{ __('ambil') }} {{ $task->claimed_at->format('H:i') }}</span>
                                        @if ($task->done_at)<span class="block"><span class="font-medium text-slate-900">{{ $task->done_by ?? '—' }}</span> <span class="text-xs tabular-nums text-slate-500">{{ __('selesai') }} {{ $task->done_at->format('H:i') }}</span></span>@endif
                                    @endif
                                </td>
                                <td class="{{ $th }} whitespace-nowrap text-right tabular-nums">{{ $duration($task->sent_at, $task->done_at) }}</td>
                                <td class="{{ $th }} whitespace-nowrap">
                                    @if ($task->done_at)<x-ui.badge tone="done">{{ __('Selesai') }}</x-ui.badge>
                                    @elseif ($task->claimed_at)<x-ui.badge tone="ongoing">{{ __('Diambil') }}</x-ui.badge>
                                    @else<x-ui.badge tone="pending">{{ __('Terbuka') }}</x-ui.badge>@endif
                                    @if ($task->guessed)<span class="ml-1 text-xs text-amber-800" title="{{ __('Dicocokkan dari nomor kamar, bukan dari balasan (reply).') }}">{{ __('tebakan') }}</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        <p class="mt-3 text-xs text-slate-500">{{ __('Durasi = dari pesan permintaan sampai "done". "Tebakan" = balasan tanpa reply yang dicocokkan dari nomor kamar pada hari yang sama; periksa bila ragu.') }}</p>
    @endif
</x-app-layout>
