<x-app-layout title="{{ __('Riwayat checklist') }}">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <h1 class="text-page">{{ __('Riwayat checklist') }}</h1>
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <div>
                <span class="label" id="range-caption">{{ __('Tanggal') }}</span>
                <div class="relative" data-range-field data-max="{{ $today->toDateString() }}">
                    <input type="hidden" name="from" value="{{ $from->toDateString() }}" data-range-from>
                    <input type="hidden" name="to" value="{{ $to->toDateString() }}" data-range-to>
                    <button type="button" class="input flex min-w-64 items-center gap-2 text-left" data-range-trigger aria-haspopup="dialog" aria-expanded="false" aria-labelledby="range-caption">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8a6a2a" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>
                        <span data-range-label>{{ \App\Support\DateRange::label($from, $to) }}</span>
                    </button>
                    <div class="cal-panel hidden" data-range-panel role="dialog" aria-label="{{ __('Pilih rentang tanggal') }}"></div>
                </div>
            </div>
            @unless ($own)
            <div>
                <label class="label" for="department">{{ __('Departemen') }}</label>
                <select id="department" name="department" class="input" onchange="this.form.submit()">
                    <option value="">{{ __('Semua') }}</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}" @selected(($filters['department'] ?? null) == $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
            </div>
            @endunless
            <div>
                <label class="label" for="status">{{ __('Review') }}</label>
                <select id="status" name="status" class="input" onchange="this.form.submit()">
                    <option value="">{{ __('Semua') }}</option>
                    @foreach (\App\Enums\ChecklistStatus::cases() as $status)
                        <option value="{{ $status->value }}" @selected(($filters['status'] ?? null) === $status->value)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </div>
        </form>
        @unless ($own)
        <a href="{{ route('checklists.export', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'department' => $filters['department'] ?? null, 'status' => $filters['status'] ?? null]) }}" class="btn-secondary self-end">{{ __('Unduh Excel') }}</a>
        @endunless
    </div>

    <div class="card overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">
                <tr>
                    <th class="px-4 py-2.5 font-medium">{{ __('Staff') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Tanggal') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Jabatan') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Dicek oleh') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Skor') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Status tugas') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Review') }}</th>
                    <th class="px-4 py-2.5 font-medium">{{ __('Aksi') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($checklists as $checklist)
                    @php($counts = $checklist->counts())
                    <tr>
                        <td class="px-4 py-2.5">
                            <a href="{{ route('checklists.show', $checklist) }}" class="font-semibold text-slate-800 hover:text-sky-700">{{ $checklist->employee->name }}</a>
                            <span class="block text-xs text-slate-500">{{ $checklist->department->name }}</span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-2.5 text-slate-600">{{ $checklist->date->translatedFormat('d M Y') }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $checklist->position_name }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $checklist->checked_by ?? 'Diisi sendiri' }}</td>
                        <td class="px-4 py-2.5 font-semibold {{ ($checklist->score() ?? 0) >= 90 ? 'text-emerald-700' : (($checklist->score() ?? 0) >= 70 ? 'text-amber-800' : 'text-rose-700') }}">{{ $checklist->score() !== null ? $checklist->score().'%' : '—' }}</td>
                        <td class="px-4 py-2.5">
                            <div class="flex flex-wrap gap-1">
                                @unless ($checklist->isComplete() || $checklist->isReviewed())
                                    <span class="pill-neutral">Belum lengkap {{ $checklist->answeredCount() }}/{{ $checklist->items->count() }}</span>
                                @endunless
                                <span class="pill-done">{{ $counts['done'] }} Done</span>
                                @if ($counts['ongoing']) <span class="pill-ongoing">{{ $counts['ongoing'] }} Ongoing</span> @endif
                                @if ($counts['pending']) <span class="pill-pending">{{ $counts['pending'] }} Pending</span> @endif
                            </div>
                        </td>
                        <td class="px-4 py-2.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-status-badge :status="$checklist->status" />
                                @can('review', $checklist)
                                    <form method="POST" action="{{ route('checklists.review', $checklist) }}">
                                        @csrf
                                        <button class="btn-secondary !px-3 !py-1 text-xs">{{ __('Tandai direview') }}</button>
                                    </form>
                                @endcan
                            </div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-2.5">
                            <div class="flex items-center gap-1.5">
                                @if (auth()->user()->role !== \App\Enums\Role::Staff)
                                    <button type="button" class="btn-secondary !px-3 !py-1 text-xs" data-print-checklist="{{ route('checklists.show', $checklist) }}">{{ __('Cetak') }}</button>
                                    <button type="button" class="btn-secondary !px-3 !py-1 text-xs" data-print-checklist="{{ route('checklists.show', $checklist) }}" data-as-pdf>{{ __('PDF') }}</button>
                                @endif
                                @can('delete', $checklist)
                                    <form method="POST" action="{{ route('checklists.destroy', $checklist) }}" data-confirm="Hapus checklist {{ $checklist->employee->name }} ({{ $checklist->date->translatedFormat('d M Y') }})? Tindakan ini tidak bisa dibatalkan.">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="kembali" value="1">
                                        <button class="btn-secondary !px-3 !py-1 text-xs !text-rose-700">{{ __('Hapus') }}</button>
                                    </form>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="p-4">
                        <x-ui.empty-state :title="__('Belum ada checklist pada rentang tanggal ini.')" :text="__('Pilih rentang tanggal lain, atau ubah filter departemen dan status.')">
                            @can('fill-checklists')<a href="{{ route('fill.create') }}" class="btn-secondary btn-sm">{{ __('Isi checklist') }}</a>@endcan
                        </x-ui.empty-state>
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
<iframe data-print-frame title="{{ __('Cetak') }}" style="position:fixed;width:0;height:0;border:0;visibility:hidden" aria-hidden="true"></iframe>
<script>
    // Cetak / simpan PDF tanpa membuka halaman penuh: halaman checklist dimuat di iframe tersembunyi lalu dicetak (PDF = "Simpan sebagai PDF" di dialog cetak).
    (() => {
        const frame = document.querySelector('[data-print-frame]');
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-print-checklist]');
            if (!btn) return;
            btn.disabled = true;
            frame.onload = () => {
                btn.disabled = false;
                if (!frame.contentWindow.location.href.includes('/checklists/')) return;
                if (btn.hasAttribute('data-as-pdf') && window.toast) window.toast('{{ __('Pilih "Simpan sebagai PDF" di tujuan cetak.') }}');
                frame.contentWindow.focus();
                frame.contentWindow.print();
            };
            frame.src = btn.dataset.printChecklist;
        });
    })();
</script>
</x-app-layout>
