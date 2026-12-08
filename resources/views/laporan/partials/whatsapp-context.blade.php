{{-- Linimasa percakapan satu kamar dari grup WhatsApp (App\Reports\WhatsAppContext). $context = hasil forRoom, $room = nomor kamar, $focus = id pesan yang sedang dibuka (opsional). Isi pesan tak tepercaya: di-escape dulu, baru penanda @ angka diberi gaya. Gaya inline supaya tidak bergantung pada build CSS. --}}
<?php
    // [label chip, warna aksen, latar kartu, warna chip (latar + teks)]: Kendala / Permintaan / Balasan dibuat jelas terbaca.
    $chipFor = function ($m) {
        if ($m->kind === 'issue') return [__('Kendala'), '#e11d48', '#fff1f2', ['#e11d48', '#ffffff']];
        if ($m->kind === 'request') return [__('Permintaan'), '#d97706', '#fffbeb', ['#f59e0b', '#ffffff']];

        return match ($m->category) {
            'checkout' => [__('Check-out'), '#0284c7', '#f0f9ff', ['#0ea5e9', '#ffffff']],
            'lost' => [__('Barang tertinggal'), '#7c3aed', '#f5f3ff', ['#8b5cf6', '#ffffff']],
            'reply' => [__('Balasan'), '#059669', '#ecfdf5', ['#10b981', '#ffffff']],
            'info' => [__('Info'), '#64748b', '#f8fafc', ['#94a3b8', '#ffffff']],
            'chronology' => [__('Chronology'), '#db2777', '#fdf2f8', ['#ec4899', '#ffffff']],
            default => [null, '#e2e8f0', '#ffffff', null],
        };
    };
    $byId = $context['messages']->keyBy('message_id');
    $body = fn (string $text) => preg_replace('~@\d{8,}~', '<span style="color:#94a3b8">@…</span>', e($text));
    $day = null;
?>
@if ($context['messages']->isEmpty())
    <p class="text-sm text-slate-500">{{ __('Tidak ada pesan di grup yang menyebut kamar :room pada rentang waktu ini.', ['room' => $room]) }}</p>
@else
    <ol style="list-style:none;margin:0;padding:0">
        @foreach ($context['messages'] as $m)
            <?php
                [$chip, $color, $tint, $chipColors] = $chipFor($m);
                $isFocus = ($focus ?? null) === $m->id;
                $isReply = (bool) $m->reply_to;
                $parent = $isReply ? $byId->get($m->reply_to) : null;
                // Hanya balasan ke pesan tugas (kendala / permintaan) yang disorot; balasan lain dibuat netral supaya mudah membedakan siapa membalas uraian kendala.
                $toTask = $parent && in_array($parent->kind, ['issue', 'request'], true);
                if ($isReply && ! $toTask) { [$chip, $color, $tint, $chipColors] = [null, '#cbd5e1', '#ffffff', null]; }
                if ($toTask) { [$color, $tint] = $parent->kind === 'issue' ? ['#be123c', '#ffe4e6'] : ['#b45309', '#fef3c7']; $chip = $parent->kind === 'issue' ? __('Balasan ke kendala') : __('Balasan ke permintaan'); $chipColors = [$color, '#ffffff']; }
                $date = $m->sent_at->toDateString();
                $newDay = $date !== $day;
                $day = $date;
            ?>
            @if ($newDay)
                <li style="text-align:center;margin:{{ $loop->first ? '0' : '.9rem' }} 0 .5rem;font-size:11px;font-weight:600;letter-spacing:.06em;color:#94a3b8;text-transform:uppercase">{{ $m->sent_at->translatedFormat('l, d M') }}</li>
            @endif
            <li style="display:flex;gap:.6rem;margin:.4rem 0 0 {{ $isReply ? '1.1rem' : '0' }};padding:.55rem .7rem;border-radius:.75rem;{{ $isFocus ? 'background:#faf6ea;border:1px solid #d9bf7a' : 'background:'.$tint.';border:1px solid '.($toTask ? $color : '#e8e2d4').($toTask ? ';box-shadow:0 1px 0 rgba(0,0,0,.04)' : '') }}">
                <span style="flex:none;width:5px;border-radius:5px;background:{{ $color }}"></span>
                <div style="flex:1;min-width:0">
                    <div style="display:flex;align-items:baseline;justify-content:space-between;gap:.5rem">
                        <span style="min-width:0;font-size:13px">
                            <strong style="color:#1e293b">{{ $m->sender ?? '—' }}</strong>
                            @if ($chip)<span style="margin-left:.35rem;display:inline-block;white-space:nowrap;border-radius:999px;background:{{ $chipColors[0] ?? '#f1f5f9' }};padding:2px 9px;font-size:11px;font-weight:700;color:{{ $chipColors[1] ?? '#475569' }}">{{ $chip }}</span>@endif
                            @if ($isFocus)<span style="margin-left:.25rem;display:inline-block;white-space:nowrap;border-radius:999px;background:#c9a24b;padding:1px 8px;font-size:11px;font-weight:600;color:#fff">{{ __('Pesan ini') }}</span>@endif
                        </span>
                        <span style="flex:none;font-size:12px;color:#94a3b8">{{ $m->sent_at->format('H:i') }}</span>
                    </div>
                    @if ($toTask)
                        <p style="margin:.35rem 0 0;padding:.3rem .55rem;border-left:3px solid {{ $color }};border-radius:.35rem;background:rgba(255,255,255,.75);font-size:12px;color:#475569;overflow-wrap:anywhere"><strong style="color:{{ $color }}">↳ {{ __('membalas') }} {{ $parent->sender ?? '—' }}:</strong> {{ \Illuminate\Support\Str::limit($parent->body, 110) }}</p>
                    @elseif ($isReply)
                        <p style="margin:.1rem 0 0;font-size:11px;color:#94a3b8">↳ {{ __('membalas') }} {{ $parent?->sender ?? __('pesan lain') }}</p>
                    @endif
                    @unless (\App\Reports\WhatsAppClassifier::isPlaceholder($m->body))
                        <p style="margin:.25rem 0 0;white-space:pre-line;overflow-wrap:anywhere;font-size:14px;color:#0f172a">{!! $body($m->body) !!}</p>
                    @endunless
                    @if ($context['photos']->get($m->group_id.'|'.$m->message_id))
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($context['photos']->get($m->group_id.'|'.$m->message_id) as $photo)
                                @if ($photo->kind === 'video')
                                    <video src="{{ route('laporan.whatsapp.photo', $photo) }}" controls preload="metadata" playsinline class="h-32 max-w-full rounded-lg bg-black"></video>
                                @else
                                    <a href="{{ route('laporan.whatsapp.photo', $photo) }}" data-photo-open data-alt="{{ __('Foto dari grup WhatsApp') }}"><img src="{{ route('laporan.whatsapp.photo', $photo) }}" alt="" loading="lazy" class="h-16 w-16 rounded-lg object-cover"></a>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
    @if ($context['truncated'])<p class="mt-2 text-xs text-slate-500">{{ __('Menampilkan :n pesan pertama.', ['n' => \App\Reports\WhatsAppContext::LIMIT]) }}</p>@endif
@endif
