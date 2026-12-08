{{-- Ringkasan satu permintaan tamu untuk panel samping daftar Permintaan. Isi pengguna / pesan grup tak tepercaya: selalu {{ }} (gaya sebaris, tidak bergantung build CSS). --}}
<?php
    $labels = \App\Models\GuestRequest::statusLabels();
    $tones = ['baru' => ['#fff1f2', '#be123c'], 'diambil' => ['#f0f9ff', '#075985'], 'selesai' => ['#ecfdf5', '#065f46']];
    [$toneBg, $toneFg] = $tones[$item->status] ?? ['#f1f5f9', '#334155'];
    $claimed = $item->status !== 'baru';
    $steps = [[__('Dicatat'), true, $item->created_at], [__('Diambil'), $claimed, $item->claimed_at], ['Done', $item->isDone(), $item->completed_at]];
    $waiting = $item->status === 'baru' ? (int) $item->created_at->diffInMinutes(now()) : null;
    $dt = 'color:#94a3b8;font-size:11px';
    $dd = 'margin:0;font-weight:600;color:#1e293b';
?>
<div style="position:sticky;top:0;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.8rem 1.1rem;background:#fff;border-bottom:1px solid #eee7d6">
    <span style="font-size:13px;color:#64748b">{{ __('Permintaan tamu') }} #{{ $item->id }}</span>
    <button type="button" data-request-close aria-label="{{ __('Tutup') }}" style="font-size:22px;line-height:1;color:#64748b;padding:.1rem .5rem">×</button>
</div>
<div style="padding:1.1rem 1.25rem 2rem">
    <p style="display:flex;flex-wrap:wrap;align-items:center;gap:.4rem;font-size:12px">
        <span style="border-radius:999px;background:{{ $toneBg }};color:{{ $toneFg }};padding:2px 10px;font-weight:700">{{ $labels[$item->status] ?? $item->status }}</span>
        @if ($item->priority === 'mendesak')<span style="border-radius:999px;background:#e11d48;color:#fff;padding:2px 10px;font-weight:700">{{ __('Mendesak') }}</span>@endif
        @include('partials.completion-chip', ['record' => $item])
        @if ($waiting !== null)<span style="color:{{ $waiting >= 30 ? '#be123c' : ($waiting >= 15 ? '#92400e' : '#64748b') }};font-weight:600">{{ __('menunggu :n mnt', ['n' => $waiting]) }}</span>@endif
    </p>
    <h2 class="font-display" style="margin:.5rem 0 0;font-size:24px;color:#0f172a">{{ __('Kamar') }} {{ $item->room->number }}</h2>
    <p style="margin:.15rem 0 0;font-size:13px;color:#64748b">@if ($item->room->floor){{ __('Lantai') }} {{ $item->room->floor }} · @endif{{ $item->label() }}</p>

    @if ($item->note)<p style="margin:.9rem 0 0;font-size:15px;line-height:1.5;color:#0f172a;white-space:pre-line;overflow-wrap:anywhere">{{ $item->note }}</p>@endif

    @if ($item->isDone())
        <p style="margin:.9rem 0 0;font-size:13px;color:#065f46">✓ {{ __('Diselesaikan oleh') }} <strong>{{ $item->completer?->name() ?? $item->completer_name ?? '—' }}</strong>@if ($item->completed_at) · {{ $item->completed_at->translatedFormat('d M H:i') }}@endif @if ($item->minutesToDone() !== null)({{ __('selesai dalam :n mnt', ['n' => $item->minutesToDone()]) }})@endif</p>
    @endif

    <div style="margin:1rem 0 0;display:flex;flex-wrap:wrap;gap:.5rem">
        @can('claim', $item)
            <form method="POST" action="{{ route('permintaan.claim', $item) }}">@csrf<button class="btn-secondary">{{ __('Saya ambil') }}</button></form>
        @endcan
        @can('complete', $item)
            <form method="POST" action="{{ route('permintaan.complete', $item) }}">@csrf<button class="btn-primary">{{ __('Selesai') }}</button></form>
        @endcan
        @can('release', $item)
            <form method="POST" action="{{ route('permintaan.release', $item) }}">@csrf<button class="btn-secondary">{{ __('Lepas') }}</button></form>
        @endcan
        @can('delete', $item)
            <form method="POST" action="{{ route('permintaan.destroy', $item) }}" data-confirm="{{ __('Permintaan :kind di Kamar :room dihapus permanen.', ['kind' => $item->label(), 'room' => $item->room->number]) }}" data-confirm-title="{{ __('Hapus permintaan ini?') }}" data-confirm-ok="{{ __('Hapus') }}">@csrf @method('DELETE')<button class="btn-secondary" style="color:#be123c">{{ __('Hapus') }}</button></form>
        @endcan
    </div>

    <ol style="list-style:none;margin:1.1rem 0 0;padding:0;display:grid;grid-template-columns:repeat(3,1fr);gap:.3rem">
        @foreach ($steps as [$label, $done, $at])
            <li style="min-width:0">
                <span style="display:block;height:5px;border-radius:5px;background:{{ $done ? '#10b981' : '#e2e8f0' }}"></span>
                <span style="display:block;margin-top:.3rem;font-size:12px;color:{{ $done ? '#0f172a' : '#94a3b8' }}">{{ $label }}</span>
                @if ($at)<span style="display:block;font-size:11px;color:#94a3b8">{{ $at->translatedFormat('d M H:i') }}</span>@endif
            </li>
        @endforeach
    </ol>

    <dl style="margin:1rem 0 0;display:grid;grid-template-columns:1fr 1fr;gap:.75rem 1rem;font-size:13px">
        <div><dt style="{{ $dt }}">{{ __('Sumber') }}</dt><dd style="{{ $dd }}">{{ $item->source === 'whatsapp' ? 'WhatsApp' : __('Aplikasi') }}</dd></div>
        <div><dt style="{{ $dt }}">{{ __('Dicatat oleh') }}</dt><dd style="{{ $dd }}">{{ $item->requester?->employee?->name ?? $item->reporter_name ?? '—' }}</dd></div>
        <div><dt style="{{ $dt }}">{{ __('Diteruskan ke') }}</dt><dd style="{{ $dd }}">{{ $item->department?->name ?? __('Belum ditugaskan') }}</dd></div>
        <div><dt style="{{ $dt }}">{{ __('Diambil oleh') }}</dt><dd style="{{ $dd }}">{{ $item->claimer?->name() ?? $item->claimer_name ?? '—' }}@if ($item->minutesToClaim() !== null) ({{ $item->minutesToClaim() }} {{ __('mnt') }})@endif</dd></div>
    </dl>

    @if ($waContext)
        <p style="font-size:11px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:#94a3b8;margin:1.4rem 0 .5rem">{{ __('Percakapan di grup tentang kamar :room', ['room' => $item->room->number]) }}</p>
        @include('laporan.partials.whatsapp-context', ['context' => $waContext, 'room' => $item->room->number, 'focus' => null])
    @endif
</div>
