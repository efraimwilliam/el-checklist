{{-- Pengambil: satu orang per kendala. Dipakai halaman detail dan panel samping; butuh $issue. --}}
{{-- Pengambil: satu orang per kendala, supaya tidak ada dua pegawai yang mengerjakan hal yang sama. --}}
@if (! $issue->isDone())
    @if ($issue->claimer)
        @cannot('work', $issue)
            <section class="card mb-6 flex items-center gap-3 border-sky-200 bg-sky-50/60 p-4">
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-sky-100 text-sky-700" aria-hidden="true"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6" stroke-linecap="round"/></svg></span>
                <p class="text-sm text-sky-900"><span class="font-semibold">{{ $issue->claimer->name() }}</span> {{ __('sedang mengerjakan kendala ini') }}@if ($issue->claimed_at) {{ __('sejak') }} {{ $issue->claimed_at->translatedFormat('d M Y H:i') }}@endif.</p>
            </section>
        @endcannot
    @else
        @can('claim', $issue)
            <section class="card mb-6 border-gold-500/40 bg-gold-50 p-5">
                <p class="font-semibold text-slate-900">{{ __('Belum ada yang mengambil') }}</p>
                <p class="mt-0.5 text-sm text-slate-600">{{ __('Ambil bila Anda yang akan mengerjakannya, supaya rekan lain tahu.') }}</p>
                <form method="POST" action="{{ route('kamar.issues.claim', $issue) }}" class="mt-3">
                    @csrf
                    <button class="btn-primary w-full sm:w-auto" data-confirm-button="{{ __('Anda yang akan mengerjakan kendala di :place ini? Rekan lain akan melihat nama Anda.', ['place' => $issue->placeTitle()]) }}">{{ __('Saya ambil') }}</button>
                </form>
            </section>
        @endcan
    @endif
@endif
