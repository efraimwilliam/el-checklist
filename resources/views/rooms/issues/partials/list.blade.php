{{-- Tabel daftar Kendala + paginasi. Dipakai halaman penuh dan dimuat ulang lewat fetch (urut / halaman) tanpa memuat ulang halaman. --}}
@php
    $tones = ['baru' => 'bg-rose-50 text-rose-700', 'dikerjakan' => 'bg-sky-50 text-sky-800', 'tertunda' => 'bg-amber-50 text-amber-800', 'selesai' => 'bg-emerald-50 text-emerald-800'];
    $labels = \App\Models\RoomIssue::statusLabels();
    $me = auth()->user();
    $th = 'px-4 py-3';
    // Judul kolom bisa diurutkan di server (berlaku untuk semua halaman, bukan hanya yang tampil). Klik pertama: A-Z (Dicatat: terbaru dulu), klik lagi: balik.
    $columns = [['lokasi', __('Lokasi'), ''], ['kategori', __('Kategori'), 'it-sec'], [null, __('Uraian'), ''], ['dicatat', __('Dicatat'), 'it-sec'], ['diteruskan', __('Diteruskan ke'), 'it-sec'], [null, __('Diambil'), 'it-sec'], ['status', __('Status'), '']];
    $sortUrl = function (string $key) use ($sort, $dir) {
        $next = $sort === $key ? ($dir === 'asc' ? 'desc' : 'asc') : ($key === 'dicatat' ? 'desc' : 'asc');

        return route('kamar.issues.index', array_merge(request()->except(['page', 'urut', 'arah']), ['urut' => $key, 'arah' => $next]));
    };
@endphp
@if ($issues->isEmpty())
    <?php $filtered = $search || $departmentId || $categoryId || $status !== 'open'; ?>
    <x-ui.empty-state class="m-4" :title="__('Tidak ada kendala.')" :text="$filtered ? __('Tidak ada yang cocok dengan filter ini. Ubah filter untuk melihat yang lain.') : __('Belum ada kendala yang belum selesai.')">
        @if ($filtered)<a href="{{ route('kamar.issues.index') }}" class="btn-secondary btn-sm">{{ __('Hapus filter') }}</a>@else<button type="button" class="btn-primary btn-sm" data-open-issue-dialog>{{ __('+ Catat kendala') }}</button>@endif
    </x-ui.empty-state>
@else
    <div class="overflow-x-auto">
        <table class="it-table min-w-full text-sm">
            <thead class="bg-gold-50 text-left text-xs font-semibold uppercase tracking-[0.08em] text-slate-500">
                <tr>
                    @if ($me->role !== \App\Enums\Role::Staff)
                        <th class="{{ $th }} w-10"><input type="checkbox" data-issue-all aria-label="{{ __('Pilih semua di halaman ini') }}" class="h-4 w-4 accent-gold-600"></th>
                    @endif
                    @foreach ($columns as [$key, $label, $cls])
                        <th class="{{ $th }} {{ $cls }}" @if ($key) aria-sort="{{ $sort === $key ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif>
                            @if ($key)
                                <a href="{{ $sortUrl($key) }}" data-issue-sort class="inline-flex items-center gap-1 font-semibold uppercase tracking-[0.08em] hover:text-slate-900" title="{{ __('Urutkan') }}">{{ $label }}<span class="text-[10px] opacity-70" aria-hidden="true">{{ $sort === $key ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></a>
                            @else
                                {{ $label }}
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($issues as $issue)
                    @php
                        $forMe = $issue->status === 'baru' && $issue->isForUser($me);
                        $forMeLabel = $issue->assigned_employee_id !== null && $issue->assigned_employee_id === $me->employee_id ? __('Untuk Anda') : ($issue->assigned_position_id !== null && $issue->assigned_position_id === $me->employee?->checklist_position_id ? __('Untuk jabatan Anda') : __('Untuk departemen Anda'));
                        $reporter = $issue->reporter?->employee?->name ?? $issue->reporter_name ?? __('Pengguna dihapus');
                        $claimer = $issue->claimer?->name() ?? $issue->claimer_name;
                    @endphp
                    <tr class="cursor-pointer align-top hover:bg-amber-50/50 {{ $forMe ? 'it-forme bg-rose-50/40' : '' }}" data-issue-row="{{ route('kamar.issues.panel', $issue) }}" data-href="{{ route('kamar.issues.show', $issue) }}">
                        @if ($me->role !== \App\Enums\Role::Staff)
                            <td class="{{ $th }}"><input type="checkbox" name="ids[]" value="{{ $issue->id }}" form="bulk-form" data-issue-pick aria-label="{{ __('Pilih kendala') }} #{{ $issue->id }}" class="h-4 w-4 accent-gold-600"></td>
                        @endif
                        <td class="{{ $th }} it-loc">
                            <a href="{{ route('kamar.issues.show', $issue) }}" class="whitespace-nowrap text-base font-semibold text-slate-900 hover:underline">{{ $issue->placeTitle() }}</a>
                            @if ($issue->room?->floor)<span class="block text-xs text-slate-500">{{ __('Lantai') }} {{ $issue->room->floor }}</span>@endif
                            <span class="mt-1 flex flex-wrap items-center gap-1">
                                @if (! $issue->room_id)<span class="rounded-full bg-sky-50 px-2.5 py-0.5 text-xs text-sky-800">{{ __('Lokasi lain') }}</span>@endif
                                @if ($issue->priority === 'mendesak')<span class="rounded-full bg-rose-600 px-2.5 py-0.5 text-xs font-semibold text-white">{{ __('Mendesak') }}</span>@endif
                                @if ($issue->recurrence > 1)<span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-900">{{ __('Berulang ke-:n', ['n' => $issue->recurrence]) }}</span>@endif
                                @if ($forMe)<span class="rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-rose-700 ring-1 ring-rose-200">{{ $forMeLabel }}</span>@endif
                            </span>
                        </td>
                        <td class="{{ $th }} it-sec">@if ($issue->category)<span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs text-slate-700">{{ $issue->category->name }}</span>@else<span class="text-slate-400">—</span>@endif</td>
                        <td class="{{ $th }} it-desc min-w-64">
                            <p class="text-slate-700">{{ \Illuminate\Support\Str::limit($issue->description, 140) }}</p>
                            <span class="mt-1 flex flex-wrap items-center gap-1">@include('partials.completion-chip', ['record' => $issue])@if ($issue->source === 'whatsapp')<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800">WhatsApp</span>@endif</span>
                            {{-- Di HP kolom samping disembunyikan; ringkasannya pindah ke sini. --}}
                            <p class="it-meta mt-1 text-xs text-slate-500">{{ $issue->category?->name ? $issue->category->name.' · ' : '' }}{{ $issue->created_at->translatedFormat('d M Y H:i') }} · {{ $reporter }} · {{ $issue->targetLabel() }}@if ($claimer) · <span class="font-medium text-sky-800">{{ __('Diambil') }} {{ $claimer }}</span>@elseif (! $issue->isDone()) · {{ __('Belum diambil') }}@endif</p>
                        </td>
                        <td class="{{ $th }} it-sec whitespace-nowrap tabular-nums">{{ $issue->created_at->translatedFormat('d M Y H:i') }}<span class="block text-xs text-slate-500">{{ $reporter }}</span></td>
                        <td class="{{ $th }} it-sec">{{ $issue->targetLabel() }}</td>
                        <td class="{{ $th }} it-sec">@if ($claimer)<span class="font-medium text-sky-800">{{ $claimer }}</span>@elseif (! $issue->isDone())<span class="text-slate-400">{{ __('Belum diambil') }}</span>@else<span class="text-slate-400">—</span>@endif</td>
                        <td class="{{ $th }} it-status"><span class="inline-block rounded-full px-3 py-1 text-xs font-semibold {{ $tones[$issue->status] }}">{{ $labels[$issue->status] }}</span>@if ($issue->needs_check_at)<span class="mt-1 block text-xs font-semibold text-amber-800" title="{{ __('Tiga hari tanpa kegiatan. Tidak dihitung belum selesai sampai ada catatan atau perubahan.') }}">{{ __('Perlu dicek manual') }}</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <x-ui.pagination :paginator="$issues" :unit="__('kendala')" />
@endif
