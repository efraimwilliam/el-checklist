<x-app-layout title="{{ __('Akurasi pembacaan grup WhatsApp') }}">
    {{-- Isi pesan WhatsApp = data tak tepercaya: selalu {{ }}. --}}
    @php($labels = \App\Models\WhatsAppReview::labels())
    <div class="mb-5">
        <a href="{{ route('laporan.whatsapp') }}" class="link-back">{{ __('Grup WhatsApp') }}</a>
        <h1 class="text-page mt-2">{{ __('Akurasi pembacaan') }}</h1>
        <p class="text-sm text-slate-500">{{ __('Seberapa sering bacaan otomatis (kamus dan aturan) sama dengan penilaian Anda. Nilai beberapa pesan acak; angka dan contoh yang salah dipakai untuk memperbaiki kamus.') }}</p>
    </div>

    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Akurasi') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums text-slate-900">{{ $total ? round($correct / $total * 100) : '—' }}@if ($total)%@endif</p>
            <p class="mt-1 text-xs text-slate-500">{{ __(':n dari :t pesan dinilai benar', ['n' => $correct, 't' => $total]) }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Salah') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums {{ $total - $correct ? 'text-rose-700' : 'text-slate-900' }}">{{ $total - $correct }}</p>
        </div>
    </div>

    @if ($perLabel->isNotEmpty())
        <section class="card mb-6 overflow-hidden">
            <table class="min-w-full text-sm">
                <thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">
                    <tr><th class="px-4 py-3">{{ __('Dibaca sistem sebagai') }}</th><th class="px-4 py-3 text-right">{{ __('Dinilai') }}</th><th class="px-4 py-3 text-right">{{ __('Benar') }}</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($perLabel as $row)
                        <tr>
                            <td class="px-4 py-3 font-medium text-slate-900">{{ \App\Models\WhatsAppReview::labelName($row->system_label) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ $row->n }}</td>
                            <td class="px-4 py-3 text-right tabular-nums {{ (int) $row->ok === (int) $row->n ? 'text-emerald-700' : 'text-amber-800' }}">{{ round($row->ok / $row->n * 100) }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <section class="mb-8">
        <h2 class="text-section">{{ __('Nilai pesan acak') }}</h2>
        @if (! $canReview)
            <p class="text-sm text-slate-500">{{ __('Hanya Administrator, HR, atau HOD yang bisa menilai.') }}</p>
        @endif
        @if ($sample->isEmpty())
            <x-ui.empty-state :title="__('Tidak ada pesan yang menunggu dinilai.')" />
        @else
            <div class="card mt-3 divide-y divide-slate-100">
                @foreach ($sample as $m)
                    @php($system = \App\Models\WhatsAppReview::systemLabel($m))
                    <div class="p-4 text-sm">
                        <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('D, d M H:i') }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($m->body, 600) }}</p>
                        <p class="mt-2 text-xs text-slate-500">{{ __('Dibaca sistem:') }}
                            <span class="rounded-full bg-gold-50 px-2 py-0.5 font-medium text-slate-700">{{ \App\Models\WhatsAppReview::labelName($system) }}@if ($m->summary) · {{ $m->summary }}@endif</span></p>
                        @if ($canReview)
                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                @if ($system !== 'unknown')
                                    <form method="POST" action="{{ route('laporan.whatsapp.review', $m) }}">
                                        @csrf
                                        <input type="hidden" name="label" value="{{ $system }}">
                                        <x-ui.button variant="primary" size="sm">{{ __('Benar') }}</x-ui.button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('laporan.whatsapp.review', $m) }}" class="flex flex-wrap items-center gap-2">
                                    @csrf
                                    <select name="label" class="input" aria-label="{{ __('Yang benar') }}">
                                        @foreach ($labels as $key => $label)
                                            @if ($key !== $system)<option value="{{ $key }}">{{ $label }}</option>@endif
                                        @endforeach
                                    </select>
                                    <x-ui.button variant="secondary" size="sm">{{ __('Salah, yang benar ini') }}</x-ui.button>
                                </form>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-slate-500">{{ __('Muat ulang halaman untuk sampel baru.') }}</p>
        @endif
    </section>

    @if ($wrong->isNotEmpty())
        <section>
            <h2 class="text-section">{{ __('Yang salah dibaca') }}</h2>
            <p class="text-sm text-slate-500">{{ __('Contoh berlabel: bahan menambah kata ke Kamus ketik bebas.') }}</p>
            <div class="card mt-3 divide-y divide-slate-100">
                @foreach ($wrong as $r)
                    <div class="p-4 text-sm">
                        <p class="whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($r->message?->body ?? '', 400) }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ \App\Models\WhatsAppReview::labelName($r->system_label) }} → <span class="font-medium text-slate-700">{{ \App\Models\WhatsAppReview::labelName($r->correct_label) }}</span></p>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</x-app-layout>
