{{-- Papan "Checklist hari ini": satu kartu per jabatan. Ketuk kartu = langsung mengisi (checklist dibuat bila belum ada). --}}
<x-app-layout :title="__('Isi checklist')">
    <div class="mb-4">
        <h1 class="text-page">{{ $date->isSameDay($today) ? __('Checklist hari ini') : __('Checklist') }}</h1>
        <p class="mt-0.5 font-medium text-gold-700">{{ $date->translatedFormat('l, d F Y') }}</p>
    </div>

    <form method="GET" action="{{ route('fill.create') }}" class="mb-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="department" value="{{ $department?->id }}">
        <div class="flex items-end gap-1.5">
            <a href="{{ route('fill.create', ['date' => $date->subDay()->toDateString(), 'department' => $department?->id]) }}" class="hod-step" aria-label="{{ __('Hari sebelumnya') }}" title="{{ __('Hari sebelumnya') }}">‹</a>
            <div class="relative" data-date-field data-max="{{ $today->toDateString() }}" data-submit>
                <input type="hidden" name="date" value="{{ $date->toDateString() }}" data-date-value>
                <button type="button" class="input flex h-11 min-w-56 items-center gap-2 text-left" data-date-trigger aria-haspopup="dialog" aria-expanded="false"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8a6a2a" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg><span data-date-label>{{ $date->translatedFormat('l, d M Y') }}</span></button>
                <div class="cal-panel hidden" data-date-panel role="dialog" aria-label="{{ __('Pilih tanggal') }}"></div>
            </div>
            @if ($date->lt($today))
                <a href="{{ route('fill.create', ['date' => $date->addDay()->toDateString(), 'department' => $department?->id]) }}" class="hod-step" aria-label="{{ __('Hari berikutnya') }}" title="{{ __('Hari berikutnya') }}">›</a>
            @else
                <span class="hod-step opacity-30" aria-hidden="true">›</span>
            @endif
        </div>
        @unless ($date->isSameDay($today))
            <a href="{{ route('fill.create', ['department' => $department?->id]) }}" class="btn-secondary h-11">{{ __('Hari ini') }}</a>
        @endunless
        <noscript><button class="btn-secondary">{{ __('Tampilkan') }}</button></noscript>
    </form>

    @if ($departments->count() > 1)
        <nav class="mb-4 flex flex-wrap gap-2" aria-label="{{ __('Departemen') }}">
            @foreach ($departments as $option)
                <a href="{{ route('fill.create', ['date' => $date->toDateString(), 'department' => $option->id]) }}"
                   @class(['rounded-full px-4 py-2 text-sm font-semibold transition', 'bg-gold-600 text-white' => $option->id === $department?->id, 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-gold-50' => $option->id !== $department?->id])
                   @if ($option->id === $department?->id) aria-current="page" @endif>{{ $option->name }}</a>
            @endforeach
        </nav>
    @endif

    @if ($cards->isEmpty())
        <x-ui.empty-state :title="__('Belum ada jabatan dengan tugas')" :text="__('Tambahkan tugas per jabatan di menu Tugas > Tugas & jabatan.')" />
    @else
        @php
            $done = $cards->where('state', 'complete')->count();
            $states = [
                'empty' => [__('Belum diisi'), 'pill-neutral', 'bg-slate-300'],
                'partial' => [__('Sedang diisi'), 'pill-ongoing', 'bg-amber-500'],
                'complete' => [__('Lengkap'), 'pill-done', 'bg-emerald-600'],
            ];
        @endphp
        <p class="mb-3 text-sm text-slate-600">{{ __(':done dari :total jabatan lengkap', ['done' => $done, 'total' => $cards->count()]) }}</p>

        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($cards as $card)
                @php
                    [$label, $pill, $bar] = $states[$card['state']];
                    $percent = $card['total'] ? (int) round($card['filled'] / $card['total'] * 100) : 0;
                    $checklist = $card['checklist'];
                @endphp
                <form method="POST" action="{{ route('fill.position') }}" data-no-submit-lock>
                    @csrf
                    <input type="hidden" name="position" value="{{ $card['position']->id }}">
                    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                    <button class="card block w-full p-4 text-left transition hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-gold-500">
                        <span class="flex items-start justify-between gap-3">
                            <span class="min-w-0 text-lg font-semibold text-slate-900">{{ $card['position']->name }}</span>
                            <span class="{{ $pill }} shrink-0">{{ $label }}</span>
                        </span>
                        <span class="mt-3 block h-2 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                            <span class="block h-full rounded-full {{ $bar }}" style="width: {{ $percent }}%"></span>
                        </span>
                        <span class="mt-2 flex items-center justify-between gap-3 text-sm text-slate-500">
                            <span class="tabular-nums">{{ __(':filled / :total tugas', ['filled' => $card['filled'], 'total' => $card['total']]) }}</span>
                            @if ($checklist && $card['filled'] > 0 && $checklist->filler)
                                <span class="truncate">{{ $checklist->filler->name() }} · {{ $checklist->updated_at->format('H:i') }}</span>
                            @endif
                        </span>
                    </button>
                </form>
            @endforeach
        </div>
    @endif
</x-app-layout>
