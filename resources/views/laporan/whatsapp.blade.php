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
        <div class="flex flex-wrap items-center gap-3 print:hidden">
        <form method="POST" action="{{ route('laporan.whatsapp.sync') }}" class="text-right">
            @csrf
            <x-ui.button variant="secondary">{{ __('Sinkron sekarang') }}</x-ui.button>
            <a href="{{ route('laporan.whatsapp.accuracy') }}" class="mt-1 block text-xs underline text-slate-600">{{ __('Akurasi pembacaan pesan') }}</a>
            <?php $lastPull = \Illuminate\Support\Facades\Cache::get('whatsapp.last_pull'); ?>
            <p class="mt-1 text-xs text-slate-500">{{ $lastPull ? __('Terakhir: :t', ['t' => \Illuminate\Support\Carbon::createFromTimestamp($lastPull, config('app.timezone'))->translatedFormat('d M H:i')]) : __('Belum pernah disinkron.') }}</p>
            <p class="text-xs {{ \App\Reports\WhatsAppRecap::syncing() ? 'text-slate-400' : 'font-medium text-rose-700' }}">{{ \App\Reports\WhatsAppRecap::syncing() ? __('Otomatis tiap 10 menit.') : __('Sinkronisasi dimatikan di Pengaturan.') }}</p>
            @error('sync')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
        </form>
        <form method="GET" action="{{ route('laporan.whatsapp') }}">
            <div class="relative w-max max-w-full" data-range-field data-max="{{ $today->toDateString() }}">
                <input type="hidden" name="from" value="{{ $from->toDateString() }}" data-range-from>
                <input type="hidden" name="to" value="{{ $to->toDateString() }}" data-range-to>
                <button type="button" class="input flex min-w-64 items-center gap-3 text-left" data-range-trigger aria-haspopup="dialog" aria-expanded="false"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8a6a2a" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg><span class="font-medium text-slate-800" data-range-label>{{ \App\Support\DateRange::label($from, $to) }}</span></button>
                <div class="cal-panel hidden" data-range-panel role="dialog" aria-label="{{ __('Pilih rentang tanggal') }}"></div>
            </div>
        </form>
        </div>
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
                            @foreach ([[$multiDay ? __('Waktu') : __('Jam'), ''], [__('Kamar'), ''], [__('Isi'), ''], [__('Pelapor'), ''], [__('Penanganan'), ''], [__('Durasi'), 'text-right'], [__('Status'), '']] as $i => [$label, $align])
                                <th class="{{ $th }} {{ $align }}" aria-sort="none"><button type="button" data-wa-sort="{{ $i }}" class="inline-flex items-center gap-1 font-semibold uppercase tracking-[0.08em] hover:text-slate-900" title="{{ __('Urutkan') }}">{{ $label }}<span data-sort-mark class="text-[10px] opacity-70" aria-hidden="true">↕</span></button></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($tasks as $task)
                            <?php
                                $record = $issues->get($refs[$task->id]) ?? $requests->get($refs[$task->id])?->first();
                                $isDone = $task->done_at || $record?->isDone();
                                $rank = $isDone ? 2 : ($task->claimed_at ? 1 : 0);
                                $seconds = $task->done_at ? max(0, $task->done_at->timestamp - $task->sent_at->timestamp) : '';
                            ?>
                            <tr class="cursor-pointer align-top hover:bg-gold-50" data-wa-row="{{ $task->id }}" tabindex="0" role="button" aria-label="{{ __('Lihat detail') }}">
                                <td data-v="{{ $task->sent_at->timestamp }}" class="{{ $th }} whitespace-nowrap tabular-nums">@if ($multiDay)<span class="block text-xs text-slate-500">{{ $task->sent_at->translatedFormat('D, d M') }}</span>@endif{{ $task->sent_at->format('H:i') }}</td>
                                <td data-v="{{ $task->room }}" class="{{ $th }} font-semibold tabular-nums">{{ $task->room }}</td>
                                <td data-v="{{ \Illuminate\Support\Str::lower($task->kind.' '.$task->summary) }}" class="{{ $th }} min-w-64">
                                    <p class="font-medium text-slate-900">{{ $task->kind === 'issue' ? __('Kendala') : __('Permintaan') }}: {{ $task->summary }}@if ($task->needs_review) <span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900" title="{{ __('Tidak terbaca kamus, dicatat karena menyebut nomor kamar. Periksa kategorinya, atau tandai Bukan tugas.') }}">{{ __('perlu dicek') }}</span>@endif</p>
                                    <p class="mt-0.5 whitespace-pre-line text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($task->body, 240) }}</p>
                                    @if ($photos->get($task->id))<p class="mt-1 inline-flex items-center gap-1 rounded-full bg-gold-50 px-2 py-0.5 text-xs font-medium text-slate-700"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-2h6l2 2h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>{{ $photos->get($task->id)->count() }} {{ __('foto / video') }}</p>@endif
                                    @if ($task->group_label)<p class="mt-0.5 text-xs text-slate-400">{{ $task->group_label }}</p>@endif
                                </td>
                                <td data-v="{{ \Illuminate\Support\Str::lower((string) $who($task)) }}" class="{{ $th }}">{{ $who($task) }}</td>
                                <td data-v="{{ $task->claimed_at ? \Illuminate\Support\Str::lower((string) $task->claimed_by) : '' }}" class="{{ $th }}">
                                    {{-- Satu nama bila yang mengambil = yang menyelesaikan (umumnya); selain itu dua baris. --}}
                                    @if (! $task->claimed_at)—
                                    @elseif ($task->done_at && $task->done_by === $task->claimed_by)<span class="font-medium text-slate-900">{{ $task->done_by ?? '—' }}</span>
                                        <span class="block text-xs tabular-nums text-slate-500">{{ __('ambil') }} {{ $task->claimed_at->format('H:i') }} · {{ __('selesai') }} {{ $task->done_at->format('H:i') }}</span>
                                    @else<span class="font-medium text-slate-900">{{ $task->claimed_by ?? '—' }}</span> <span class="text-xs tabular-nums text-slate-500">{{ __('ambil') }} {{ $task->claimed_at->format('H:i') }}</span>
                                        @if ($task->done_at)<span class="block"><span class="font-medium text-slate-900">{{ $task->done_by ?? '—' }}</span> <span class="text-xs tabular-nums text-slate-500">{{ __('selesai') }} {{ $task->done_at->format('H:i') }}</span></span>@endif
                                    @endif
                                </td>
                                <td data-v="{{ $seconds }}" class="{{ $th }} whitespace-nowrap text-right tabular-nums">{{ $duration($task->sent_at, $task->done_at) }}</td>
                                <td data-v="{{ $rank }}" class="{{ $th }} whitespace-nowrap">
                                    @if ($task->done_at || $record?->isDone())<x-ui.badge tone="done">{{ __('Selesai') }}</x-ui.badge>
                                    @elseif ($task->claimed_at)<x-ui.badge tone="ongoing">{{ __('Diambil') }}</x-ui.badge>
                                    @else<x-ui.badge tone="pending">{{ __('Terbuka') }}</x-ui.badge>@endif
                                    @if ($record)<span class="mt-1 block">@include('partials.completion-chip', ['record' => $record])</span>@endif
                                    @if ($task->guessed)<span class="ml-1 text-xs text-amber-800" title="{{ __('Dicocokkan dari nomor kamar, bukan dari balasan (reply).') }}">{{ __('tebakan') }}</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        <p class="mt-3 text-xs text-slate-500">{{ __('Durasi = dari pesan permintaan sampai "done". "Tebakan" = balasan tanpa reply yang dicocokkan dari nomor kamar pada hari yang sama; periksa bila ragu.') }}</p>
        @foreach ($tasks as $task)
            @php
                $ref = $refs[$task->id];
                $thread = $replies->get($task->group_id.'|'.$task->message_id, collect());
                $issue = $issues->get($ref);
                $official = $requests->get($ref, collect());
                $minutes = fn ($a, $b) => $b ? $duration($a, $b) : '—';
            @endphp
            <template data-wa-detail="{{ $task->id }}">
                <p class="text-xs text-slate-500">{{ $task->kind === 'issue' ? __('Kendala') : __('Permintaan') }} · {{ __('Kamar') }} {{ $task->room }}</p>
                <h2 class="mt-1 font-display text-xl text-slate-900">{{ $task->summary ?: '—' }}</h2>
                <div class="mt-2">
                    @if ($task->done_at)<x-ui.badge tone="done">{{ __('Selesai') }}</x-ui.badge>
                    @elseif ($task->claimed_at)<x-ui.badge tone="ongoing">{{ __('Diambil') }}</x-ui.badge>
                    @else<x-ui.badge tone="pending">{{ __('Terbuka') }}</x-ui.badge>@endif
                    @if ($task->guessed)<span class="ml-1 text-xs text-amber-800">{{ __('tebakan dari nomor kamar') }}</span>@endif
                </div>

                <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Pesan asli') }}</h3>
                <div class="mt-2 rounded-xl bg-gold-50 p-3 text-sm">
                    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $task->sender ?? '—' }}</span> · {{ $task->sent_at->translatedFormat('D, d M Y H:i') }}@if ($task->group_label) · {{ $task->group_label }}@endif</p>
                    <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ $task->body }}</p>
                </div>

                @if ($photos->get($task->id))
                    <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Foto dari grup') }}</h3>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($photos->get($task->id) as $photo)
                            @if ($photo->kind === 'video')
                                <video src="{{ route('laporan.whatsapp.photo', $photo) }}" controls preload="metadata" playsinline class="h-28 max-w-full rounded-lg bg-black"></video>
                            @else
                                <a href="{{ route('laporan.whatsapp.photo', $photo) }}" data-photo-open data-alt="{{ __('Foto dari grup WhatsApp') }}"><img src="{{ route('laporan.whatsapp.photo', $photo) }}" alt="" loading="lazy" class="h-20 w-20 rounded-lg object-cover"></a>
                            @endif
                        @endforeach
                    </div>
                @endif

                <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Penanganan') }}</h3>
                <dl class="mt-2 grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-xs text-slate-500">{{ __('Diambil') }}</dt><dd class="font-medium text-slate-900">{{ $task->claimed_at ? ($task->claimed_by ?? '—').' · '.$task->claimed_at->format('H:i') : '—' }}</dd></div>
                    <div><dt class="text-xs text-slate-500">{{ __('Selesai') }}</dt><dd class="font-medium text-slate-900">{{ $task->done_at ? ($task->done_by ?? '—').' · '.$task->done_at->format('H:i') : '—' }}</dd></div>
                    <div><dt class="text-xs text-slate-500">{{ __('Respons (sampai diambil)') }}</dt><dd class="font-medium text-slate-900">{{ $minutes($task->sent_at, $task->claimed_at) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">{{ __('Total sampai selesai') }}</dt><dd class="font-medium text-slate-900">{{ $minutes($task->sent_at, $task->done_at) }}</dd></div>
                </dl>

                @unless ($task->room)
                <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Balasan di grup') }}</h3>
                @forelse ($thread as $reply)
                    <div class="mt-2 rounded-xl border border-slate-200 p-3 text-sm">
                        <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $reply->sender ?? '—' }}</span> · {{ $reply->sent_at->format('H:i') }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ $reply->body }}</p>
                    </div>
                @empty
                    <p class="mt-2 text-sm text-slate-500">{{ $task->done_at ? __('Penyelesaian ditulis tanpa Reply (dicocokkan dari nomor kamar).') : __('Belum ada balasan (Reply) pada pesan ini.') }}</p>
                @endforelse
                @endunless

                @if ($task->room)
                    <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Percakapan di grup tentang kamar :room', ['room' => $task->room]) }}</h3>
                    <p class="mt-1 text-xs text-slate-500">{{ $thread->isNotEmpty() ? trans_choice(':n balasan (Reply) pada pesan ini.', $thread->count(), ['n' => $thread->count()]) : ($task->done_at ? __('Penyelesaian ditulis tanpa Reply (dicocokkan dari nomor kamar).') : __('Belum ada balasan (Reply) pada pesan ini.')) }} {{ __('Pesan yang menyebut kamar ini dan balasannya, urut jam; yang menjorok = balasan.') }}</p>
                    <div class="mt-2" data-wa-context="{{ route('laporan.whatsapp.context', $task->id) }}"><p class="text-sm text-slate-400">{{ __('Memuat…') }}</p></div>
                @endif

                <h3 class="mt-5 text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">{{ __('Tercatat di sistem') }}</h3>
                @if ($issue)
                    <p class="mt-2 text-sm text-slate-700">{{ __('Kendala') }} #{{ $issue->id }} · {{ \App\Models\RoomIssue::statusLabels()[$issue->status] ?? $issue->status }} @include('partials.completion-chip', ['record' => $issue])
                        @can('view', $issue) · <a class="font-medium text-gold-800 underline" href="{{ route('kamar.issues.show', $issue) }}">{{ __('Buka kendala') }}</a>@endcan</p>
                @elseif ($official->isNotEmpty())
                    <ul class="mt-2 text-sm text-slate-700">
                        @foreach ($official as $request)<li>{{ $request->label() }} · {{ \App\Models\GuestRequest::statusLabels()[$request->status] ?? $request->status }} @include('partials.completion-chip', ['record' => $request])</li>@endforeach
                    </ul>
                    @can('guest-requests')<a class="mt-1 inline-block text-sm font-medium text-gold-800 underline" href="{{ route('permintaan.index') }}">{{ __('Buka Permintaan tamu') }}</a>@endcan
                @endif
                @if ($canClose && ($issue || $official->isNotEmpty()))
                    <?php $first = $issue ?? $official->first(); $current = $first->isDone() ? 'selesai' : ($first->claimed_at ? 'diambil' : 'baru'); ?>
                    <button type="button" class="btn-secondary btn-sm mt-4" data-wa-edit-toggle>{{ __('Ubah status') }}</button>
                    <form method="POST" action="{{ route('laporan.whatsapp.status', $task->id) }}" class="mt-3 space-y-3 rounded-xl border border-slate-200 p-3" data-wa-edit hidden>
                        @csrf
                        <label class="block text-sm text-slate-600">{{ __('Status') }}
                            <select name="status" class="input mt-1" data-wa-status>
                                <option value="baru" @selected($current === 'baru')>{{ __('Terbuka (belum diambil)') }}</option>
                                <option value="diambil" @selected($current === 'diambil')>{{ __('Diambil / sedang dikerjakan') }}</option>
                                <option value="selesai" @selected($current === 'selesai')>{{ __('Selesai') }}</option>
                                <option value="bukan_tugas">{{ __('Bukan tugas (hapus dari Kendala / Permintaan)') }}</option>
                            </select>
                        </label>
                        <label class="block text-sm text-slate-600">{{ __('Diambil oleh') }}
                            <input type="text" name="claimer" maxlength="120" class="input mt-1" value="{{ $first->claimer?->name() ?? $first->claimer_name }}">
                        </label>
                        <label class="block text-sm text-slate-600">{{ __('Diselesaikan oleh') }}
                            <input type="text" name="completer" maxlength="120" class="input mt-1" value="{{ $first->completer?->name() ?? $first->completer_name }}">
                        </label>
                        <p class="text-xs text-slate-500">{{ __('Dipakai bila hasil bacaan dari grup keliru atau kabar selesai tidak ditulis di grup. "Selesai" dari sini dicatat sebagai ditandai manual dan tidak dihitung di durasi. Perubahan tercatat di Log aplikasi dan tidak ditimpa sinkron berikutnya.') }}</p>
                        <x-ui.button variant="primary" size="sm">{{ __('Simpan status') }}</x-ui.button>
                    </form>
                @endif
                @if (! $issue && $official->isEmpty())
                    <p class="mt-2 text-sm text-slate-500">{{ __('Belum tercatat di Kendala / Permintaan (di luar tanggal sinkron, kamar tidak dikenal, atau fitur mati).') }}</p>
                @endif
            </template>
        @endforeach

        {{-- Panel samping: gaya sebaris supaya tidak bergantung pada CSS yang perlu dibangun ulang. --}}
        <div data-wa-backdrop hidden style="position:fixed;inset:0;z-index:60;background:rgba(15,23,42,.35)"></div>
        <aside data-wa-panel hidden aria-label="{{ __('Detail pesan') }}" style="position:fixed;top:0;right:0;bottom:0;z-index:61;width:min(30rem,100vw);overflow-y:auto;background:#fff;box-shadow:-12px 0 32px rgba(15,23,42,.18);padding:1.25rem">
            <button type="button" data-wa-close class="btn-ghost btn-sm" style="float:right" aria-label="{{ __('Tutup') }}" title="{{ __('Tutup') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            <div data-wa-body style="clear:both;padding-top:.5rem"></div>
        </aside>
        <script>
            // Urutkan tabel per kolom (di browser): klik judul = naik, klik lagi = turun. Sel kosong selalu di bawah.
            (() => {
                const body = document.querySelector('[data-wa-row]')?.parentElement;
                if (!body) return;
                const rows = [...body.children];
                const initial = rows.map((row, i) => [row, i]);
                document.querySelectorAll('[data-wa-sort]').forEach((button) => button.addEventListener('click', () => {
                    const col = Number(button.dataset.waSort);
                    const dir = button.dataset.dir === 'asc' ? 'desc' : 'asc';
                    document.querySelectorAll('[data-wa-sort]').forEach((b) => {
                        delete b.dataset.dir;
                        b.querySelector('[data-sort-mark]').textContent = '↕';
                        b.closest('th').setAttribute('aria-sort', 'none');
                    });
                    button.dataset.dir = dir;
                    button.querySelector('[data-sort-mark]').textContent = dir === 'asc' ? '▲' : '▼';
                    button.closest('th').setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');
                    const value = (row) => row.children[col].dataset.v ?? '';
                    const compare = (a, b) => {
                        const [x, y] = [value(a[0]), value(b[0])];
                        if (x === '' || y === '') return x === y ? a[1] - b[1] : (x === '' ? 1 : -1);
                        const numeric = x !== '' && y !== '' && !isNaN(x) && !isNaN(y);
                        const result = numeric ? Number(x) - Number(y) : x.localeCompare(y, 'id');
                        return (dir === 'asc' ? result : -result) || a[1] - b[1];
                    };
                    [...initial].sort(compare).forEach(([row]) => body.appendChild(row));
                }));
            })();
        </script>
        <script>
            (() => {
                const panel = document.querySelector('[data-wa-panel]'), back = document.querySelector('[data-wa-backdrop]'), body = panel.querySelector('[data-wa-body]');
                const close = () => { panel.hidden = back.hidden = true; };
                const open = (id) => {
                    const tpl = document.querySelector('template[data-wa-detail="' + id + '"]');
                    if (!tpl) return;
                    body.replaceChildren(tpl.content.cloneNode(true));
                    panel.hidden = back.hidden = false;
                    panel.scrollTop = 0;
                    body.querySelectorAll('[data-wa-context]').forEach((el) => fetch(el.dataset.waContext, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                        .then((r) => (r.ok ? r.text() : Promise.reject()))
                        .then((html) => { el.innerHTML = html; })
                        .catch(() => { el.innerHTML = '<p class="text-sm text-slate-500">{{ __('Percakapan tidak bisa dimuat.') }}</p>'; }));
                };
                document.querySelectorAll('[data-wa-row]').forEach((row) => {
                    row.addEventListener('click', () => open(row.dataset.waRow));
                    row.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(row.dataset.waRow); } });
                });
                document.addEventListener('click', (e) => {
                    const t = e.target.closest('[data-wa-edit-toggle]');
                    if (t) t.nextElementSibling.hidden = !t.nextElementSibling.hidden;
                });
                back.addEventListener('click', close);
                panel.querySelector('[data-wa-close]').addEventListener('click', close);
                document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
            })();
        </script>
    @endif

    {{-- Pesan bukan tugas, dipilah otomatis (aturan di App\Reports\WhatsAppClassifier). "Belum terbaca" = bahan melengkapi Kamus ketik bebas. --}}
    @if ($others->isNotEmpty())
        <section class="mt-8 print:hidden" id="pesan-lain">
            <h2 class="text-section">{{ __('Pesan lain di grup') }}</h2>
            <p class="text-sm text-slate-500">{{ __('Pesan yang bukan permintaan atau kendala, dipilah otomatis. Barang tertinggal dan Chronology Report yang terbaca lengkap sudah disalin ke menu masing-masing.') }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach (\App\Reports\WhatsAppClassifier::labels() as $key => $label)
                    @if (($others[$key] ?? 0) > 0)
                        <a href="{{ route('laporan.whatsapp', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'kategori' => $key]) }}#pesan-lain"
                            class="rounded-full border px-3 py-1 text-sm {{ $category === $key ? 'border-gold-500 bg-gold-50 font-semibold text-slate-900' : 'border-slate-200 text-slate-700' }}">{{ $label }} <span class="tabular-nums text-slate-500">{{ $others[$key] }}</span></a>
                    @endif
                @endforeach
            </div>
            @if ($category)
                <div class="card mt-4 divide-y divide-slate-100">
                    @foreach ($otherMessages as $m)
                        <div class="p-4 text-sm">
                            <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('D, d M H:i') }}</p>
                            <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ \Illuminate\Support\Str::limit($m->body, 600) }}</p>
                        </div>
                    @endforeach
                </div>
                @if ($otherMessages->count() >= 200)<p class="mt-2 text-xs text-slate-500">{{ __('Menampilkan 200 pesan terbaru.') }}</p>@endif
            @endif
        </section>
    @endif
</x-app-layout>
