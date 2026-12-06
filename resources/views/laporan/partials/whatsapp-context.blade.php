{{-- Linimasa konteks satu kamar dari grup WhatsApp (App\Reports\WhatsAppContext). $context = hasil forRoom, $room = nomor kamar, $focus = id pesan yang sedang dibuka (opsional). Isi pesan tak tepercaya: selalu {{ }}. --}}
<?php $labels = \App\Reports\WhatsAppClassifier::labels(); ?>
@if ($context['messages']->isEmpty())
    <p class="text-sm text-slate-500">{{ __('Tidak ada pesan di grup yang menyebut kamar :room pada rentang waktu ini.', ['room' => $room]) }}</p>
@else
    <ol class="space-y-2">
        @foreach ($context['messages'] as $m)
            <?php $chip = $m->kind === 'issue' ? __('Kendala') : ($m->kind === 'request' ? __('Permintaan') : ($m->category && $m->category !== 'unknown' && $m->category !== 'chat' ? ($labels[$m->category] ?? null) : null)); ?>
            <li class="rounded-xl border p-3 text-sm {{ ($focus ?? null) === $m->id ? 'border-gold-500 bg-gold-50' : 'border-slate-200' }}" @if (! isset($context['hits'][$m->id])) style="margin-left:1rem" @endif>
                <p class="text-xs text-slate-500">
                    <span class="font-medium text-slate-700">{{ $m->sender ?? '—' }}</span> · {{ $m->sent_at->translatedFormat('d M H:i') }}@if ($m->reply_to) · {{ __('membalas') }}@endif
                    @if ($chip)<span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700">{{ $chip }}</span>@endif
                </p>
                @unless (\App\Reports\WhatsAppClassifier::isPlaceholder($m->body))
                    <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ $m->body }}</p>
                @endunless
                @if ($context['photos']->get($m->group_id.'|'.$m->message_id))
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($context['photos']->get($m->group_id.'|'.$m->message_id) as $photo)
                            <a href="{{ route('laporan.whatsapp.photo', $photo) }}" data-photo-open data-alt="{{ __('Foto dari grup WhatsApp') }}"><img src="{{ route('laporan.whatsapp.photo', $photo) }}" alt="" loading="lazy" class="h-16 w-16 rounded-lg object-cover"></a>
                        @endforeach
                    </div>
                @endif
            </li>
        @endforeach
    </ol>
    @if ($context['truncated'])<p class="mt-2 text-xs text-slate-500">{{ __('Menampilkan :n pesan pertama.', ['n' => \App\Reports\WhatsAppContext::LIMIT]) }}</p>@endif
@endif
