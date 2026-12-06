<x-app-layout title="{{ __('Akurasi pembacaan pesan') }}">
    {{-- Isi pesan WhatsApp = data tak tepercaya: selalu {{ }}. --}}
    <?php $correct = $verdicts['benar'] ?? 0; ?>
    <div class="mb-5">
        <a href="{{ route('laporan.whatsapp') }}" class="link-back">{{ __('Grup WhatsApp') }}</a>
        <h1 class="text-page mt-2">{{ __('Akurasi pembacaan pesan') }}</h1>
        <p class="text-sm text-slate-500">{{ __('Periksa pesan grup yang tercatat otomatis sebagai kendala, permintaan, atau barang tertinggal. Satu ketukan per pesan: Benar, Bukan tugas (catatannya langsung dihapus), atau Salah jenis.') }}</p>
    </div>

    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Akurasi') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $total ? round($correct / $total * 100).'%' : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">{{ __(':n dari :t catatan benar', ['n' => $correct, 't' => $total]) }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Bukan tugas') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums {{ ($verdicts['bukan_tugas'] ?? 0) ? 'text-rose-700' : 'text-slate-900' }}">{{ $verdicts['bukan_tugas'] ?? 0 }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Salah jenis') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums {{ ($verdicts['salah_jenis'] ?? 0) ? 'text-amber-800' : 'text-slate-900' }}">{{ $verdicts['salah_jenis'] ?? 0 }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Belum diperiksa') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $remaining }}</p>
        </div>
    </div>

    <section class="mb-8">
        <h2 class="text-section">{{ __('Periksa hasil catat') }}</h2>
        @unless ($canReview)
            <p class="text-sm text-slate-500">{{ __('Hanya Administrator, HR, atau HOD yang bisa memeriksa.') }}</p>
        @endunless
        @if ($queue->isEmpty())
            <x-ui.empty-state :title="__('Semua catatan dari grup sudah diperiksa.')" />
        @else
            <div class="card mt-3 divide-y divide-slate-100">
                @foreach ($queue as $m)
                    <?php $system = \App\Models\WhatsAppReview::systemLabel($m); ?>
                    <div class="p-4 text-sm">
                        <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('D, d M H:i') }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($m->body, 600) }}</p>
                        <p class="mt-2 text-xs text-slate-500">{{ __('Tercatat sebagai:') }}
                            <span class="rounded-full bg-gold-50 px-2 py-0.5 font-medium text-slate-700">{{ \App\Models\WhatsAppReview::labelName($system) }}@if ($m->summary) · {{ $m->summary }}@endif @if ($m->room) · {{ __('kamar :n', ['n' => $m->room]) }}@endif</span>
                            @if ($m->needs_review)<span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-900">{{ __('perlu dicek') }}</span>@endif
                        </p>
                        @if ($canReview)
                            <div class="mt-3 grid grid-cols-3 gap-2">
                                @foreach (['benar' => 'primary', 'bukan_tugas' => 'danger', 'salah_jenis' => 'secondary'] as $verdict => $variant)
                                    <form method="POST" action="{{ route('laporan.whatsapp.review', $m) }}"
                                        @if ($verdict === 'bukan_tugas') data-confirm="{{ __('Hapus catatan resmi dari pesan ini? Pesan tidak akan dibaca lagi sebagai tugas.') }}" @endif>
                                        @csrf
                                        <input type="hidden" name="verdict" value="{{ $verdict }}">
                                        <x-ui.button :variant="$variant" size="sm" class="w-full justify-center whitespace-nowrap px-2">{{ \App\Models\WhatsAppReview::verdicts()[$verdict] }}</x-ui.button>
                                    </form>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            @if ($remaining > $queue->count())<p class="mt-2 text-xs text-slate-500">{{ __('Menampilkan :n dari :t. Sisanya muncul setelah ini diperiksa.', ['n' => $queue->count(), 't' => $remaining]) }}</p>@endif
        @endif
    </section>

    @if ($wrong->isNotEmpty())
        <section>
            <h2 class="text-section">{{ __('Yang salah dibaca') }}</h2>
            <p class="text-sm text-slate-500">{{ __('Bahan memperbaiki Kamus ketik bebas.') }}</p>
            <div class="card mt-3 divide-y divide-slate-100">
                @foreach ($wrong as $r)
                    <div class="p-4 text-sm">
                        <p class="whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($r->message?->body ?? '', 400) }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ __('Tercatat sebagai') }} {{ \App\Models\WhatsAppReview::labelName($r->system_label) }} → <span class="font-medium text-slate-700">{{ \App\Models\WhatsAppReview::labelName($r->correct_label) }}</span></p>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</x-app-layout>
