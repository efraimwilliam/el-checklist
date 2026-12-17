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
            <p class="mt-1 font-display text-3xl tabular-nums text-slate-900" data-stat="accuracy">{{ $total ? round($correct / $total * 100).'%' : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500"><span data-stat="benar">{{ $correct }}</span> {{ __('dari') }} <span data-stat="total">{{ $total }}</span> {{ __('catatan benar') }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Bukan tugas') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums {{ ($verdicts['bukan_tugas'] ?? 0) ? 'text-rose-700' : 'text-slate-900' }}" data-stat="bukan_tugas">{{ $verdicts['bukan_tugas'] ?? 0 }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Salah jenis') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums {{ ($verdicts['salah_jenis'] ?? 0) ? 'text-amber-800' : 'text-slate-900' }}" data-stat="salah_jenis">{{ $verdicts['salah_jenis'] ?? 0 }}</p>
        </div>
        <div class="card p-4">
            <p class="text-xs text-slate-500">{{ __('Belum diperiksa') }}</p>
            <p class="mt-1 font-display text-3xl tabular-nums text-slate-900" data-stat="remaining">{{ $remaining }}</p>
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
            <div class="card mt-3 divide-y divide-slate-100" data-review-list>
                @foreach ($queue as $m)
                    <?php $system = \App\Models\WhatsAppReview::systemLabel($m); ?>
                    <div class="p-4 text-sm" data-review-row>
                        <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('D, d M H:i') }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($m->body, 600) }}</p>
                        <p class="mt-2 text-xs text-slate-500">{{ __('Tercatat sebagai:') }}
                            <span class="rounded-full bg-gold-50 px-2 py-0.5 font-medium text-slate-700">{{ \App\Models\WhatsAppReview::labelName($system) }}@if ($m->summary) · {{ $m->summary }}@endif @if ($m->room) · {{ __('kamar :n', ['n' => $m->room]) }}@endif</span>
                            @if ($m->needs_review)<span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-900">{{ __('perlu dicek') }}</span>@endif
                        </p>
                        @if ($canReview)
                            <div class="mt-3 grid grid-cols-3 gap-2">
                                @foreach (['benar' => 'primary', 'bukan_tugas' => 'danger', 'salah_jenis' => 'secondary'] as $verdict => $variant)
                                    <form method="POST" action="{{ route('laporan.whatsapp.review', $m) }}" data-review-form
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

    @if ($aiOn || $aiQueue->isNotEmpty() || $aiStats->isNotEmpty())
        <?php $aiRight = $aiStats['benar'] ?? 0; $aiAll = $aiStats->sum(); ?>
        <section class="mb-8">
            <h2 class="text-section">{{ __('Usulan AI') }}</h2>
            <p class="text-sm text-slate-500">{{ __('Pesan yang tidak yakin dibaca aturan kata dinilai AI (Aizen). Ini hanya usulan: tidak dicatat sebelum Anda menekan Benar. Benar pada kendala dengan kamar yang dikenal langsung mencatatnya ke Kendala; permintaan dan barang tertinggal dicatat manual.') }}
                @if ($aiAll)<span class="font-medium text-slate-700">{{ __('Akurasi AI: :p% (:b dari :t usulan benar).', ['p' => round($aiRight / $aiAll * 100), 'b' => $aiRight, 't' => $aiAll]) }}</span>@endif</p>
            @if ($aiQueue->isEmpty())
                <x-ui.empty-state :title="__('Belum ada usulan AI yang menunggu.')" />
            @else
                <div class="card mt-3 divide-y divide-slate-100" data-ai-list>
                    @foreach ($aiQueue as $m)
                        <div class="p-4 text-sm" data-ai-row>
                            <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('D, d M H:i') }}</p>
                            <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($m->body, 600) }}</p>
                            <p class="mt-2 text-xs text-slate-500">{{ __('Usulan AI:') }}
                                <span class="rounded-full bg-gold-50 px-2 py-0.5 font-medium text-slate-700">{{ ucfirst($m->ai_kind) }}@if ($m->ai_category) · {{ $m->ai_category }}@endif @if ($m->ai_room) · {{ __('kamar :n', ['n' => $m->ai_room]) }}@endif · {{ round(($m->ai_confidence ?? 0) * 100) }}%</span>
                                @if ($m->ai_reason)<span class="ml-1 text-slate-500">{{ $m->ai_reason }}</span>@endif
                            </p>
                            @if ($canReview)
                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    @foreach (['benar' => 'primary', 'salah' => 'secondary'] as $verdict => $variant)
                                        <form method="POST" action="{{ route('laporan.whatsapp.ai-review', $m) }}" data-ai-form>
                                            @csrf
                                            <input type="hidden" name="verdict" value="{{ $verdict }}">
                                            <x-ui.button :variant="$variant" size="sm" class="w-full justify-center">{{ $verdict === 'benar' ? __('Benar') : __('Salah') }}</x-ui.button>
                                        </form>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    @if ($culprits->isNotEmpty())
        <section class="mb-8">
            <h2 class="text-section">{{ __('Kata yang sering ada di pesan salah') }}</h2>
            <p class="text-sm text-slate-500">{{ __('Kata kamus yang ikut terbaca di pesan yang dinilai Salah jenis / Bukan tugas. Bila "di pesan benar" kecil, kata itu biang salahnya: hapus dari kamus.') }}</p>
            <div class="card mt-3 divide-y divide-slate-100">
                @foreach ($culprits as $c)
                    <div class="flex flex-wrap items-start justify-between gap-3 p-4 text-sm">
                        <div class="min-w-0">
                            <p><span class="rounded-full bg-gold-50 px-2 py-0.5 font-semibold text-slate-900">{{ $c['term']->term }}</span>
                                <span class="text-xs text-slate-500">{{ __('kelompok') }} {{ $c['term']->group }}</span></p>
                            <p class="mt-1 text-xs text-slate-500">{{ __('Di pesan salah:') }} <span class="font-semibold text-rose-700">{{ $c['wrong'] }}</span> · {{ __('di pesan benar:') }} <span class="font-semibold text-emerald-700">{{ $c['right'] }}</span></p>
                            <p class="mt-1 break-words text-xs text-slate-600">“{{ \Illuminate\Support\Str::limit($c['sample'], 160) }}”</p>
                        </div>
                        @if ($canEditTerms)
                            <div class="flex gap-2">
                                <a class="btn-ghost btn-sm" href="{{ route('admin.quick-terms.index', ['coba' => \Illuminate\Support\Str::limit($c['sample'], 200, '')]) }}">{{ __('Coba di kamus') }}</a>
                                <form method="POST" action="{{ route('admin.quick-terms.destroy', $c['term']) }}" data-confirm="{{ __('Hapus kata ini dari kamus?') }}">
                                    @csrf @method('DELETE')
                                    <x-ui.button variant="danger" size="sm">{{ __('Hapus dari kamus') }}</x-ui.button>
                                </form>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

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
    {{-- Penilaian dikirim lewat fetch: baris hilang dan angka di atas diperbarui tanpa memuat ulang (posisi gulir tetap). --}}
    <script>
        // Usulan AI: dikirim lewat fetch, lalu halaman dimuat ulang (Benar bisa menambah catatan resmi dan mengubah angka).
        document.addEventListener('submit', async (event) => {
            const form = event.target.closest?.('[data-ai-form]');
            if (!form) return;
            event.preventDefault();
            const row = form.closest('[data-ai-row]');
            row.querySelectorAll('button').forEach((b) => (b.disabled = true));
            try {
                const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok) throw new Error(String(response.status));
                location.reload();
            } catch {
                row.querySelectorAll('button').forEach((b) => (b.disabled = false));
                window.toast?.('{{ __('Gagal menyimpan. Coba lagi.') }}', { tone: 'danger' });
            }
        });
    </script>
    <script>
        (() => {
            const list = document.querySelector('[data-review-list]');
            if (!list) return;
            const stat = (key) => document.querySelector(`[data-stat="${key}"]`);
            const bump = (key, by) => { const el = stat(key); if (el) el.textContent = String(Number(el.textContent) + by); };
            document.addEventListener('submit', async (event) => {
                const form = event.target.closest?.('[data-review-form]');
                if (!form || (form.dataset.confirm && form.dataset.confirmed !== '1')) return; // dialog konfirmasi menangani dulu
                event.preventDefault();
                const row = form.closest('[data-review-row]');
                row.querySelectorAll('button').forEach((b) => (b.disabled = true));
                try {
                    const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    if (!response.ok) throw new Error(String(response.status));
                    const verdict = new FormData(form).get('verdict');
                    bump(verdict, 1);
                    bump('total', 1);
                    bump('remaining', -1);
                    const correct = Number(stat('benar').textContent), total = Number(stat('total').textContent);
                    stat('accuracy').textContent = total ? Math.round((correct / total) * 100) + '%' : '—';
                    row.remove();
                    if (!list.querySelector('[data-review-row]')) location.reload(); // sisa antrean berikutnya
                } catch {
                    row.querySelectorAll('button').forEach((b) => (b.disabled = false));
                    delete form.dataset.confirmed;
                    window.toast?.('{{ __('Gagal menyimpan. Coba lagi.') }}', { tone: 'danger' });
                }
            });
        })();
    </script>
</x-app-layout>
