{{-- Ringkasan satu kendala untuk panel samping daftar Kendala. Isi pengguna / pesan grup tak tepercaya: selalu {{ }} (gaya sebaris, tidak bergantung build CSS). --}}
<?php
    $labels = \App\Models\RoomIssue::statusLabels();
    $tones = ['baru' => ['#fff1f2', '#be123c'], 'dikerjakan' => ['#f0f9ff', '#075985'], 'tertunda' => ['#fffbeb', '#92400e'], 'selesai' => ['#ecfdf5', '#065f46']];
    [$toneBg, $toneFg] = $tones[$issue->status] ?? ['#f1f5f9', '#334155'];
    $claimed = $issue->claimed_by !== null || in_array($issue->status, ['dikerjakan', 'tertunda', 'selesai'], true);
    $working = in_array($issue->status, ['dikerjakan', 'tertunda'], true);
    $steps = [
        [__('Dicatat'), true, $issue->created_at],
        [__('Diambil'), $claimed, $issue->claimed_at],
        [$issue->status === 'tertunda' ? 'Pending' : 'Ongoing', $working || $issue->isDone(), null],
        ['Done', $issue->isDone(), $issue->completed_at],
    ];
    $sets = $issue->photoSets();
    $history = $issue->updates->reject(fn ($u) => $u->kind === 'foto_wa');
    $small = 'font-size:11px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:#94a3b8;margin:1.4rem 0 .5rem';
?>
<?php $iconButton = 'inline-flex h-10 w-10 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-600 shadow-sm transition hover:border-slate-300 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-gold-500'; ?>
<div style="position:sticky;top:0;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.7rem 1.1rem;background:#fff;border-bottom:1px solid #eee7d6">
    <div class="flex items-center gap-2">
        @can('chat')
            <button type="button" data-share-open class="{{ $iconButton }}" title="{{ __('Kirim ke obrolan') }}" aria-label="{{ __('Kirim ke obrolan') }}">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 016.5 3h11A2.5 2.5 0 0120 5.5v8a2.5 2.5 0 01-2.5 2.5H10l-4.5 4v-4A1.5 1.5 0 014 14.5v-9z" stroke-linejoin="round"/><path d="M8 8h8M8 11.5h5" stroke-linecap="round"/></svg>
            </button>
        @endcan
        <a href="{{ route('kamar.issues.chronology', $issue) }}" class="{{ $iconButton }}" title="{{ __('Cetak riwayat') }}" aria-label="{{ __('Cetak riwayat') }}">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M7 9V3h10v6M7 17H5a2 2 0 01-2-2v-4a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2h-2M7 14h10v7H7z" stroke-linejoin="round"/></svg>
        </a>
        @can('chronology-reports')
            <a href="{{ route('chronology.create', ['kendala' => $issue->id]) }}" class="{{ $iconButton }}" title="{{ __('Buat Chronology Report') }}" aria-label="{{ __('Buat Chronology Report') }}">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M14 3H6a2 2 0 00-2 2v14a2 2 0 002 2h12a2 2 0 002-2V9l-6-6z" stroke-linejoin="round"/><path d="M14 3v6h6M8 13h8M8 17h5" stroke-linecap="round"/></svg>
            </a>
        @endcan
        @can('delete', $issue)
            <form method="POST" action="{{ route('kamar.issues.destroy', $issue) }}" data-confirm="{{ __('Hapus kendala #:id (:place)? Semua catatan pekerjaan dan fotonya ikut terhapus. Penghapusan tercatat di Log aplikasi dan tidak bisa dibatalkan.', ['id' => $issue->id, 'place' => $issue->placeTitle()]) }}">
                @csrf
                @method('DELETE')
                <button class="{{ $iconButton }} hover:!border-rose-200 hover:!bg-rose-50 hover:!text-rose-700" title="{{ __('Hapus kendala') }}" aria-label="{{ __('Hapus kendala') }}">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v5M14 11v5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
            </form>
        @endcan
    </div>
    <button type="button" data-issue-close aria-label="{{ __('Tutup') }}" style="font-size:22px;line-height:1;color:#64748b;padding:.1rem .5rem">×</button>
</div>
<div style="padding:1.1rem 1.25rem 2rem">
    <p style="display:flex;flex-wrap:wrap;align-items:center;gap:.4rem;font-size:12px">
        <span style="border-radius:999px;background:{{ $toneBg }};color:{{ $toneFg }};padding:2px 10px;font-weight:700">{{ $labels[$issue->status] ?? $issue->status }}</span>
        @if ($issue->priority === 'mendesak')<span style="border-radius:999px;background:#e11d48;color:#fff;padding:2px 10px;font-weight:700">{{ __('Mendesak') }}</span>@endif
        @if ($issue->recurrence > 1)<span style="border-radius:999px;background:#fef3c7;color:#78350f;padding:2px 10px;font-weight:700">{{ __('Berulang ke-:n', ['n' => $issue->recurrence]) }}</span>@endif
        @include('partials.completion-chip', ['record' => $issue])
        @if ($issue->needs_check_at)<span style="border-radius:999px;background:#fef3c7;color:#92400e;padding:2px 10px;font-weight:700">{{ __('Perlu dicek manual') }}</span>@endif
        <span style="color:#94a3b8">#{{ $issue->id }}</span>
    </p>
    <h2 class="font-display" style="margin:.5rem 0 0;font-size:24px;color:#0f172a">{{ $issue->placeTitle() }}</h2>
    <p style="margin:.15rem 0 0;font-size:13px;color:#64748b">@if ($issue->room?->floor){{ __('Lantai') }} {{ $issue->room->floor }} · @endif{{ $issue->category?->name ?? __('Tanpa kategori') }}</p>

    <p style="margin:.9rem 0 0;font-size:15px;line-height:1.5;color:#0f172a;white-space:pre-line;overflow-wrap:anywhere">{{ $issue->description }}</p>

    @if ($issue->isDone())
        <p style="margin:.9rem 0 0;font-size:13px;color:#065f46">✓ {{ __('Diselesaikan oleh') }} <strong>{{ $issue->completer?->name() ?? $issue->completer_name ?? '—' }}</strong>@if ($issue->completed_at) · {{ $issue->completed_at->translatedFormat('d M H:i') }}@endif</p>
    @endif
    @cannot('work', $issue)
    @can('finish', $issue)
        <form method="POST" action="{{ route('kamar.issues.finish', $issue) }}" data-confirm="{{ __('Tandai kendala ini selesai (Done)? Nama Anda tercatat sebagai penyelesai.') }}" style="margin:.9rem 0 0;display:flex;gap:.5rem;align-items:center">
            @csrf
            <input type="text" name="body" maxlength="2000" placeholder="{{ __('Catatan (opsional)') }}" style="flex:1;min-width:0;border:1px solid #e2e8f0;border-radius:.6rem;padding:.45rem .7rem;font-size:13px">
            <button class="btn-primary btn-sm">{{ __('Selesaikan') }}</button>
        </form>
    @endcan
    @endcannot

    <ol style="list-style:none;margin:1rem 0 0;padding:0;display:grid;grid-template-columns:repeat(4,1fr);gap:.3rem">
        @foreach ($steps as [$label, $done, $at])
            <li style="min-width:0">
                <span style="display:block;height:5px;border-radius:5px;background:{{ $done ? ($issue->status === 'tertunda' && $label === 'Pending' ? '#fbbf24' : '#10b981') : '#e2e8f0' }}"></span>
                <span style="display:block;margin-top:.3rem;font-size:12px;color:{{ $done ? '#0f172a' : '#94a3b8' }}">{{ $label }}</span>
                @if ($at)<span style="display:block;font-size:11px;color:#94a3b8">{{ $at->translatedFormat('d M H:i') }}</span>@endif
            </li>
        @endforeach
    </ol>

    <dl style="margin:1rem 0 0;display:grid;grid-template-columns:1fr 1fr;gap:.75rem 1rem;font-size:13px">
        <div><dt style="color:#94a3b8;font-size:11px">{{ __('Sumber') }}</dt><dd style="margin:0;font-weight:600;color:#1e293b">{{ $issue->sourceName() }}</dd></div>
        <div><dt style="color:#94a3b8;font-size:11px">{{ __('Dicatat oleh') }}</dt><dd style="margin:0;font-weight:600;color:#1e293b">{{ $issue->reporter?->employee?->name ?? $issue->reporter_name ?? '—' }}</dd></div>
        <div><dt style="color:#94a3b8;font-size:11px">{{ __('Diteruskan ke') }}</dt><dd style="margin:0;font-weight:600;color:#1e293b">{{ $issue->targetLabel() }}</dd></div>
        <div><dt style="color:#94a3b8;font-size:11px">{{ __('Ditangani') }}</dt><dd style="margin:0;font-weight:600;color:#1e293b">{{ $issue->claimer?->name() ?? $issue->claimer_name ?? '—' }}</dd></div>
    </dl>
    @include('rooms.issues.partials.convert')
    @include('rooms.issues.partials.category')

    @if ($issue->isDone())
        @can('reopen', $issue)
            <form method="POST" action="{{ route('kamar.issues.reopen', $issue) }}" style="margin:1rem 0 0">@csrf<button class="btn-secondary">{{ __('Buka kembali') }}</button></form>
        @endcan
    @endif
    <div style="margin-top:1rem">
        @include('rooms.issues.partials.work-form')
        @include('rooms.issues.partials.claim')
    </div>
    <p style="margin:1rem 0 0;font-size:13px"><a href="{{ $issue->room_id ? route('kamar.room', $issue->room) : route('kamar.place', ['nama' => $issue->location]) }}" style="color:#0369a1">{{ __('Track record :place', ['place' => $issue->placeTitle()]) }} →</a></p>

    @if ($sets['before']->isNotEmpty() || $sets['after']->isNotEmpty())
        <p style="{{ $small }}">{{ __('Foto') }}</p>
        @foreach (['before' => __('Sebelum'), 'after' => $issue->isDone() ? __('Sesudah (Done)') : __('Sesudah')] as $set => $title)
            @if ($sets[$set]->isNotEmpty())
                <p style="margin:.4rem 0 .3rem;font-size:12px;color:#64748b">{{ $title }} · {{ $sets[$set]->count() }}</p>
                <div style="display:flex;flex-wrap:wrap;gap:.4rem">@foreach ($sets[$set] as $photo)<a href="{{ route('kamar.issues.photo', [$issue, $photo]) }}" data-photo-open data-alt="{{ $title }}"><img src="{{ route('kamar.issues.photo', [$issue, $photo]) }}" alt="{{ $title }}" loading="lazy" style="width:4.5rem;height:4.5rem;object-fit:cover;border-radius:.6rem;border:1px solid #e2e8f0"></a>@endforeach</div>
            @endif
        @endforeach
    @endif

    @if ($history->isNotEmpty())
        <p style="{{ $small }}">{{ __('Riwayat pekerjaan') }}</p>
        <ol style="list-style:none;margin:0;padding:0">
            @foreach ($history as $u)
                <li style="padding:.4rem 0;border-bottom:1px solid #f1ede0;font-size:13px;color:#1e293b">
                    {{ $u->body }}
                    <span style="display:block;font-size:11px;color:#94a3b8">{{ $u->user?->employee?->name ?? __('Sistem') }} · {{ $u->created_at->translatedFormat('d M H:i') }}</span>
                </li>
            @endforeach
        </ol>
    @endif

    @if ($waContext)
        <p style="{{ $small }}">{{ __('Percakapan di grup tentang kamar :room', ['room' => $issue->room->number]) }}</p>
        @include('laporan.partials.whatsapp-context', ['context' => $waContext, 'room' => $issue->room->number, 'focus' => null])
    @endif
</div>
@include('chat.partials.share-dialog', ['action' => route('chat.share-issue', $issue), 'subtitle' => $issue->placeTitle().' · '.($issue->category?->name ?? __('Tanpa kategori')), 'preselect' => []])
