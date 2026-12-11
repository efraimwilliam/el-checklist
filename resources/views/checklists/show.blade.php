<x-app-layout :title="'Checklist '.$checklist->title()">
    @php
        $counts = $checklist->counts();
        $total = $checklist->items->count();
        $score = $checklist->score();
        $scoreClass = $score === null ? 'text-slate-400' : ($score >= 90 ? 'text-emerald-700' : ($score >= 70 ? 'text-amber-800' : 'text-rose-700'));
    @endphp

    <div class="card mb-4 p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-page">{{ $checklist->title() }}</h1>
                <p class="mt-1 text-sm text-slate-500">@unless ($checklist->isPerPosition()){{ $checklist->position_name }} · @endunless{{ $checklist->department->name }}</p>
            </div>
            @if ($checklist->isReviewed() || $checklist->isHodReviewed())
                <x-status-badge :status="$checklist->status" />
            @else
                <span class="{{ $checklist->isComplete() ? 'pill-done' : 'pill-neutral' }}">{{ $checklist->isComplete() ? __('Lengkap') : __('Belum lengkap') }}</span>
            @endif
        </div>

        <dl class="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="label !mb-0.5">{{ __('Tanggal') }}</dt><dd>{{ $checklist->date->translatedFormat('d M Y') }}</dd></div>
            @unless ($checklist->isPerPosition())
                <div><dt class="label !mb-0.5">{{ __('Dicek oleh') }}</dt><dd>{{ $checklist->checked_by ?? 'Diisi sendiri' }}</dd></div>
            @endunless
            <div>
                <dt class="label !mb-0.5">{{ __('Skor') }}</dt>
                <dd><span class="font-display text-2xl {{ $scoreClass }}">{{ $score !== null ? $score.'%' : '—' }}</span> <span class="text-slate-500">({{ $counts['done'] }}/{{ $total }} Done)</span></dd>
            </div>
            <div><dt class="label !mb-0.5">{{ __('Disimpan') }}</dt><dd>{{ $checklist->updated_at->format('Y-m-d H:i:s') }}@if ($checklist->filler) <span class="text-slate-500">oleh {{ $checklist->filler->name() }}</span>@endif</dd></div>
            @if ($checklist->isReviewed() || $checklist->isHodReviewed())
                <div class="lg:col-span-4">
                    <dt class="label !mb-0.5">{{ __('Review') }}</dt>
                    <dd>{{ $checklist->status->label() }} {{ $checklist->reviewer?->name() ?? '—' }}, {{ $checklist->reviewed_at?->format('d M Y H:i') }}</dd>
                </div>
            @endif
        </dl>

        <div class="mt-4 flex flex-wrap gap-2">
            <span class="pill-done">{{ $counts['done'] }} Done</span>
            <span class="pill-ongoing">{{ $counts['ongoing'] }} Ongoing</span>
            <span class="pill-pending">{{ $counts['pending'] }} Pending</span>
        </div>
    </div>

    <div class="card px-5 py-3">
        @php($number = 0)
        @foreach ($checklist->items->groupBy(fn ($item) => $item->section ?? '') as $section => $items)
            <div class="{{ $loop->first ? '' : 'mt-3 border-t border-slate-200 pt-3' }}">
                @if ($section !== '' || $checklist->items->pluck('section')->filter()->isNotEmpty())
                    <div class="flex items-center justify-between py-2 text-xs font-semibold uppercase tracking-[0.1em]">
                        <span class="text-gold-600">{{ $section !== '' ? $section : __('Tugas') }}</span>
                        <span class="text-slate-400">{{ $items->count() }} tugas</span>
                    </div>
                @endif
                @foreach ($items as $item)
                    @php($number++)
                    <div class="border-t border-slate-100 py-2.5 first:border-t-0">
                        <div class="flex items-start justify-between gap-4">
                            <p class="text-base leading-snug text-slate-800"><span class="mr-0.5 font-semibold tabular-nums text-slate-400">{{ $number }}.</span> {{ $item->title }}</p>
                            <x-status-badge :status="$item->status" class="shrink-0" />
                        </div>
                        @foreach ($item->parameters->where('type', '!=', 'status')->filter(fn ($p) => filled($p->value)) as $parameter)
                            <p class="mt-1 text-sm text-slate-600">{{ $parameter->name }}: <span class="font-semibold tabular-nums text-slate-900">{{ $parameter->type === 'checkbox' ? __('Ya') : $parameter->value }}{{ $parameter->unit ? ' '.$parameter->unit : '' }}</span></p>
                        @endforeach
                        @if ($item->note)
                            <p class="mt-1 text-sm text-slate-500">Catatan: {{ $item->note }}</p>
                        @endif
                        @if ($item->photos->isNotEmpty())
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($item->photos as $photo)
                                    <a href="{{ $photo->url() }}" data-photo-open data-alt="Foto tugas {{ $number }}" class="cl-photo"><img src="{{ $photo->url() }}" alt="Foto tugas {{ $number }}" loading="lazy"></a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>

    @if ($checklist->extraTasks->isNotEmpty())
        <div class="card mt-4 px-5 py-3">
            <h2 class="py-2 font-display text-xl">{{ __('Tugas tambahan') }}</h2>
            @foreach ($checklist->extraTasks as $extra)
                <div class="flex items-start justify-between gap-4 border-t border-slate-100 py-2.5">
                    <div>
                        <p class="text-base text-slate-800">{{ $extra->title }}</p>
                        @if ($extra->note) <p class="mt-1 text-sm text-slate-500">Catatan: {{ $extra->note }}</p> @endif
                    </div>
                    <x-status-badge :status="$extra->status" class="shrink-0" />
                </div>
            @endforeach
        </div>
    @endif

    @if ($checklist->note)
        <div class="card mt-4 p-5 text-sm"><span class="font-medium">{{ __('Catatan umum:') }}</span> {{ $checklist->note }}</div>
    @endif

    <div class="mt-4 flex flex-wrap items-center justify-between gap-2 print:hidden">
        <div class="flex flex-wrap gap-2">
            @if ($canEdit)
                <a href="{{ route('checklists.fill', $checklist) }}" class="btn-secondary">{{ __('Edit') }}</a>
            @endif
            @can('chat')
                <a href="{{ route('chat.checklist', $checklist) }}" class="btn-secondary">{{ __('Obrolan') }}</a>
                <button type="button" class="btn-secondary" data-share-open>{{ __('Kirim ke obrolan') }}</button>
            @endcan
            @if (auth()->user()->role !== \App\Enums\Role::Staff)
                <button type="button" onclick="window.print()" class="btn-secondary">{{ __('Cetak') }}</button>
            @endif
            @if ($canDelete)
                <form method="POST" action="{{ route('checklists.destroy', $checklist) }}" data-confirm="Hapus checklist ini? Tindakan ini tidak bisa dibatalkan.">
                    @csrf
                    @method('DELETE')
                    <button class="btn-secondary !text-rose-700">{{ __('Hapus') }}</button>
                </form>
            @endif
        </div>
        @if (! $checklist->isReviewed() && ! $checklist->isComplete())
            <p class="text-sm text-amber-800">Belum lengkap ({{ $checklist->answeredCount() }} / {{ $total }} tugas terisi).</p>
        @elseif ($canReview)
            <form method="POST" action="{{ route('checklists.review', $checklist) }}">
                @csrf
                <button class="btn-primary">{{ __('Tandai sudah direview') }}</button>
            </form>
        @endif
        @if ($canUnreview)
            <form method="POST" action="{{ route('checklists.unreview', $checklist) }}" data-confirm="Batalkan review HOD? Checklist bisa diubah lagi dan perlu direview ulang.">
                @csrf
                <button class="btn-secondary">{{ __('Batalkan review') }}</button>
            </form>
        @endif
    </div>

    @php($owner = $checklist->employee?->user)
    @include('chat.partials.share-dialog', [
        'action' => route('chat.share-checklist', $checklist),
        'subtitle' => $checklist->title().' · '.$checklist->position_name.' · '.$checklist->date->format('d M Y'),
        'preselect' => $owner && $owner->id !== auth()->id() ? [$owner->id] : [],
    ])
</x-app-layout>
