<x-app-layout title="{{ __('Kendala') }}">
    @php
        $statusLabels = ['open' => __('Belum selesai'), 'all' => __('Semua'), ...\App\Models\RoomIssue::statusLabels()];
        $me = auth()->user();
        $placeType = old('place_type', $rooms->isEmpty() ? 'location' : 'room');
        // Tautan pintas (tombol + cepat, bookmark, QR): ?catat=1 membuka dialog, ?kamar= mengisi nomor kamar (harus ada di daftar).
        // Dibuka dari obrolan (?obrolan=ID, html.chat-tool): hanya dialognya; setelah disimpan kartunya terkirim ke percakapan itu.
        $chatThreadId = request()->input('obrolan', old('obrolan'));
        $openDialog = $errors->any() || request()->boolean('catat') || filled($chatThreadId);
        $presetRoom = $rooms->firstWhere('id', (int) old('room_id'))?->number ?? old('room_number', (string) request()->query('kamar', ''));
        $targetType = old('target_type', 'department');
        $segment = 'cursor-pointer rounded-full px-4 py-1.5 text-sm font-medium text-slate-600 transition has-checked:bg-white has-checked:text-slate-900 has-checked:shadow-sm has-focus-visible:ring-2 has-focus-visible:ring-gold-500';
    @endphp

    @unless (filled($chatThreadId))
    <x-ui.page-header :title="__('Kendala')" :subtitle="__('Catat kendala di kamar atau lokasi lain, teruskan ke departemen, jabatan, atau pegawai yang menangani, lalu catat pekerjaannya sampai selesai.')">
        <x-slot:actions><button type="button" class="btn-primary" data-open-issue-dialog>{{ __('+ Catat kendala') }}</button></x-slot:actions>
    </x-ui.page-header>

    @if ($newForMe && $status !== 'baru')
        <a href="{{ route('kamar.issues.index', ['status' => 'baru']) }}" class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 transition hover:bg-rose-100">
            <span class="text-sm text-rose-800"><span class="font-display text-2xl tabular-nums">{{ $newForMe }}</span> {{ __('kendala baru menunggu Anda') }}</span>
            <span class="text-sm font-semibold text-rose-800">{{ __('Lihat yang baru') }} &rarr;</span>
        </a>
    @endif

    {{-- Penyaring untuk atasan (HOD, HR, GM, Administrator). Pegawai (Staff) hanya mengisi kendala yang menjadi tugasnya, jadi tidak perlu.
         Berubah = daftar dimuat ulang lewat fetch (tanpa memuat ulang halaman); tanpa JavaScript tombol Terapkan muncul. --}}
    @if ($me->role !== \App\Enums\Role::Staff)
    <?php
        $statusTabs = ['open' => $statusLabels['open'], 'baru' => $statusLabels['baru'], 'dikerjakan' => $statusLabels['dikerjakan'], 'tertunda' => $statusLabels['tertunda'], 'selesai' => $statusLabels['selesai'], 'perlu_cek' => __('Perlu dicek'), 'all' => $statusLabels['all']];
        $hasFilter = $search || $departmentId || $categoryId || $status !== 'open';
    ?>
    <form method="GET" action="{{ route('kamar.issues.index') }}" data-issue-filters class="kf">
        <input type="hidden" name="urut" value="{{ $sort }}"><input type="hidden" name="arah" value="{{ $sort ? $dir : '' }}">
        <div class="kf-bar">
            <label class="kf-search">
                <span class="sr-only">{{ __('Cari lokasi') }}</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="q" value="{{ $search }}" maxlength="30" class="input" placeholder="{{ __('Cari kamar atau lokasi, mis. 305 / Lobby') }}" autocomplete="off">
            </label>
            <select name="department_id" class="input kf-select" aria-label="{{ __('Departemen penanggung jawab') }}">
                <option value="">{{ __('Semua departemen') }}</option>
                @foreach ($departments as $department)<option value="{{ $department->id }}" @selected($departmentId === $department->id)>{{ $department->name }}</option>@endforeach
            </select>
            <select name="category_id" class="input kf-select" aria-label="{{ __('Kategori') }}">
                <option value="">{{ __('Semua kategori') }}</option>
                @foreach ($categories as $category)<option value="{{ $category->id }}" @selected($categoryId === $category->id)>{{ $category->name }}</option>@endforeach
            </select>
            <select class="input kf-sortsel" data-sort-select aria-label="{{ __('Urutkan') }}">
                @foreach (['' => __('Urutan bawaan'), 'lokasi:asc' => __('Lokasi (kecil ke besar)'), 'lokasi:desc' => __('Lokasi (besar ke kecil)'), 'dicatat:desc' => __('Terbaru dicatat'), 'dicatat:asc' => __('Terlama dicatat'), 'kategori:asc' => __('Kategori (A-Z)'), 'diteruskan:asc' => __('Diteruskan ke (A-Z)'), 'status:asc' => __('Status (Baru dulu)'), 'status:desc' => __('Status (Done dulu)')] as $value => $label)
                    <option value="{{ $value }}" @selected(($sort ? $sort.':'.$dir : '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="button" class="kf-reset" data-filter-reset @unless ($hasFilter) hidden @endunless>{{ __('Hapus filter') }}</button>
            <noscript><button class="btn-primary btn-sm">{{ __('Terapkan') }}</button></noscript>
        </div>
        <div class="kf-tabs" role="radiogroup" aria-label="{{ __('Status') }}">
            @foreach ($statusTabs as $value => $label)
                <label class="kf-tab"><input type="radio" name="status" value="{{ $value }}" @checked($status === $value)>{{ $label }} <span class="kf-n" data-count="{{ $value }}">{{ $counts[$value] ?? 0 }}</span></label>
            @endforeach
        </div>
    </form>
    @endif

    {{-- Urutan dan ganti halaman memuat ulang hanya isi bagian ini (fetch), tanpa memuat ulang halaman. --}}
    <style>
        .it-meta, .kf-sortsel { display: none; }
        .it-forme { box-shadow: inset 4px 0 0 #f43f5e; }
        /* HP: baris tabel jadi kartu (judul kolom disembunyikan; urutan lewat pilihan "Urutkan" di toolbar). */
        @media (max-width: 767px) {
            .it-table td.it-sec { display: none; }
            .it-meta, .kf-sortsel { display: block; }
            .it-table thead { display: none; }
            .it-table, .it-table tbody, .it-table tr, .it-table td { display: block; }
            .it-table tr { position: relative; padding: .85rem 1rem; }
            .it-table td { padding: 0; }
            .it-table td.it-loc { padding-right: 6.5rem; }
            .it-table td.it-status { position: absolute; top: .85rem; right: 1rem; }
            .it-table td.it-desc { min-width: 0; margin-top: .35rem; }
        }
        [data-issue-list].is-loading { opacity: .55; transition: opacity .15s; pointer-events: none; }
        /* Toolbar filter: satu baris cari + dropdown, di bawahnya chip status berjumlah. */
        .kf { margin-bottom: 1.25rem; }
        .kf-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .625rem; }
        .kf-search { position: relative; display: block; flex: 1 1 16rem; min-width: 12rem; }
        .kf-search svg { position: absolute; left: .9rem; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none; }
        .kf-search .input { width: 100%; padding-left: 2.6rem; }
        .kf-select { flex: 0 1 13.5rem; min-width: 9.5rem; width: auto; }
        .kf-reset { border: 0; background: none; padding: .4rem .5rem; font-size: .875rem; font-weight: 600; color: #8a4b2a; cursor: pointer; }
        .kf-reset:hover { text-decoration: underline; }
        .kf-tabs { display: flex; gap: .5rem; margin-top: .75rem; overflow-x: auto; padding: .125rem .125rem .375rem; scrollbar-width: none; }
        .kf-tabs::-webkit-scrollbar { display: none; }
        .kf-tab { position: relative; display: inline-flex; align-items: center; gap: .45rem; flex: none; white-space: nowrap; cursor: pointer; border: 1px solid #e7dfce; border-radius: 9999px; background: #fff; padding: .4rem .5rem .4rem .9rem; font-size: .875rem; font-weight: 500; color: #475569; transition: background .12s, color .12s, border-color .12s; }
        .kf-tab:hover { background: #fbf6e9; }
        .kf-tab input { position: absolute; opacity: 0; pointer-events: none; }
        .kf-tab:has(input:checked) { border-color: #1f1a15; background: #1f1a15; color: #fff; }
        .kf-tab:has(input:focus-visible) { outline: 2px solid #c9a24a; outline-offset: 2px; }
        .kf-n { min-width: 1.5rem; border-radius: 9999px; background: #f1ece0; padding: .05rem .45rem; text-align: center; font-size: .72rem; font-weight: 600; color: #6b5f4a; font-variant-numeric: tabular-nums; }
        .kf-tab:has(input:checked) .kf-n { background: rgba(255, 255, 255, .18); color: #fff; }
        /* HP: dua dropdown berdampingan, pilihan urut satu baris (harus sesudah aturan dasar di atas). */
        @media (max-width: 767px) {
            .kf-select { box-sizing: border-box; min-width: 0; max-width: none; flex: 1 1 calc(50% - .35rem); }
            .kf-sortsel { box-sizing: border-box; flex: 1 1 100%; width: 100%; }
        }
    </style>
    @if (auth()->user()->role !== \App\Enums\Role::Staff)
        {{-- Pilih banyak kendala di daftar: formulir ini tidak ikut diganti saat daftar dimuat ulang (checkbox memakai form="bulk-form"). --}}
        <form id="bulk-form" method="POST" class="hidden" aria-hidden="true">@csrf</form>
        <div data-bulk-bar hidden class="card mb-3 flex flex-wrap items-center justify-between gap-3 border-gold-500/40 bg-gold-50 px-4 py-3">
            <p class="text-sm font-semibold text-slate-800"><span data-bulk-count>0</span> {{ __('kendala dipilih') }}</p>
            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" form="bulk-form" formaction="{{ route('kamar.issues.bulk', 'selesai') }}" class="btn-primary btn-sm" data-confirm-button="{{ __('Tandai kendala yang dipilih sebagai Done? Nama Anda tercatat sebagai penyelesai. Yang tidak punya hak dilewati.') }}">{{ __('Selesaikan') }}</button>
                @if (auth()->user()->role === \App\Enums\Role::Admin)
                    <button type="submit" form="bulk-form" formaction="{{ route('kamar.issues.bulk', 'hapus') }}" class="btn-secondary btn-sm !text-rose-700" data-confirm-button="{{ __('Hapus kendala yang dipilih beserta semua catatan dan fotonya? Tidak bisa dibatalkan, dan tercatat di Log aplikasi.') }}">{{ __('Hapus') }}</button>
                @endif
                <button type="button" class="btn-ghost btn-sm" data-bulk-clear>{{ __('Batal pilih') }}</button>
            </div>
        </div>
    @endif
    <section class="card mb-6 overflow-hidden" data-issue-list>
        @include('rooms.issues.partials.list')
    </section>

    @endunless

    <dialog id="issue-dialog" @if ($openDialog) data-autoopen @endif data-chat-tool-main aria-labelledby="issue-dialog-title" class="dialog-panel max-h-[calc(100dvh-2rem)] w-[min(40rem,calc(100vw-2rem))] overflow-y-auto">
        <form method="POST" action="{{ route('kamar.issues.store') }}" class="space-y-5 p-6">
            @csrf
            @if (filled($chatThreadId))<input type="hidden" name="obrolan" value="{{ $chatThreadId }}">@endif
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="issue-dialog-title" class="text-section">{{ __('Catat kendala') }}</h2>
                    <p class="text-sm text-slate-500">{{ __('Pilih lokasi, kategori, ke siapa diteruskan, lalu tulis kendalanya.') }}</p>
                </div>
                <button type="button" class="dialog-close" aria-label="{{ __('Tutup') }}" data-close-issue-dialog>×</button>
            </div>

            {{-- Lokasi: kamar (pilih nomor) atau lokasi lain (pilih saran atau ketik sendiri). --}}
            <fieldset class="space-y-3">
                <legend class="label">{{ __('Lokasi') }}</legend>
                <div class="inline-flex rounded-full bg-gold-100 p-1" role="group">
                    <label class="{{ $segment }}"><input type="radio" name="place_type" value="room" class="sr-only" @checked($placeType === 'room') @disabled($rooms->isEmpty())> {{ __('Kamar') }}</label>
                    <label class="{{ $segment }}"><input type="radio" name="place_type" value="location" class="sr-only" @checked($placeType === 'location')> {{ __('Lokasi lain') }}</label>
                </div>
                <div data-place="room">
                    <label for="issue-room-input" class="sr-only">{{ __('Kamar') }}</label>
                    {{-- Nomor kamar diketik (tanpa daftar pilihan); nomor yang cocok dengan Data kamar mengisi room_id, yang tidak ada diberi peringatan. --}}
                    <input id="issue-room-input" autocomplete="off" inputmode="numeric" required class="input w-full" placeholder="{{ __('Ketik nomor kamar, mis. 305') }}" name="room_number" value="{{ $presetRoom }}" aria-describedby="issue-room-error" data-room-input>
                    <input type="hidden" name="room_id" value="{{ old('room_id') }}" data-room-id>
                    <p id="issue-room-error" @class(['mt-1 text-sm text-rose-700', 'hidden' => ! $errors->has('room_id')]) data-room-error>{{ $errors->first('room_id') }}</p>
                    <p class="mt-1 hidden text-xs text-slate-500" data-room-hint></p>
                </div>
                <div data-place="location">
                    <label for="issue-location" class="sr-only">{{ __('Lokasi lain') }}</label>
                    <input id="issue-location" name="location" list="issue-location-list" autocomplete="off" required maxlength="120" class="input w-full" placeholder="{{ __('Pilih atau ketik lokasi, mis. Lobby') }}" value="{{ old('location') }}" data-location-input>
                    <datalist id="issue-location-list">
                        @foreach ($locations as $name)<option value="{{ $name }}"></option>@endforeach
                    </datalist>
                </div>
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="issue-category" class="label">{{ __('Kategori') }} <span class="font-normal text-slate-400">{{ __('(opsional)') }}</span></label>
                    <select id="issue-category" name="category_id" class="input w-full">
                        <option value="">{{ __('Pilih kategori') }}</option>
                        @foreach ($categories as $category)<option value="{{ $category->id }}" data-department="{{ $category->department_id }}" @selected((string) old('category_id', request()->query('kategori')) === (string) $category->id)>{{ $category->name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="issue-source" class="label">{{ __('Sumber laporan') }}</label>
                    <select id="issue-source" name="source" class="input w-full">
                        @foreach ($sources as $value => $label)<option value="{{ $value }}" @selected(old('source', 'tamu') === $value)>{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>

            {{-- Diteruskan ke: satu departemen (bawaan dari kategori), satu jabatan, atau satu pegawai. --}}
            <fieldset class="space-y-3">
                <legend class="label">{{ __('Diteruskan ke') }}</legend>
                <div class="inline-flex rounded-full bg-gold-100 p-1" role="group">
                    <label class="{{ $segment }}"><input type="radio" name="target_type" value="department" class="sr-only" @checked($targetType === 'department')> {{ __('Departemen') }}</label>
                    <label class="{{ $segment }}"><input type="radio" name="target_type" value="position" class="sr-only" @checked($targetType === 'position')> {{ __('Jabatan') }}</label>
                    <label class="{{ $segment }}"><input type="radio" name="target_type" value="employee" class="sr-only" @checked($targetType === 'employee')> {{ __('Pegawai') }}</label>
                </div>
                <div data-target="department">
                    <label for="issue-department" class="sr-only">{{ __('Departemen') }}</label>
                    <select id="issue-department" name="assigned_department_id" class="input w-full">
                        <option value="">{{ __('Sesuai kategori') }}</option>
                        @foreach ($departments as $department)<option value="{{ $department->id }}" @selected((string) old('assigned_department_id') === (string) $department->id)>{{ $department->name }}</option>@endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">{{ __('Semua pegawai departemen itu bisa mengambilnya.') }}</p>
                </div>
                <div data-target="position">
                    <label for="issue-position" class="sr-only">{{ __('Jabatan') }}</label>
                    <select id="issue-position" name="assigned_position_id" class="input w-full" required>
                        <option value="">{{ __('Pilih jabatan') }}</option>
                        @foreach ($positions->groupBy(fn ($p) => $p->department->name) as $departmentName => $group)
                            <optgroup label="{{ $departmentName }}">
                                @foreach ($group as $position)<option value="{{ $position->id }}" @selected((string) old('assigned_position_id') === (string) $position->id)>{{ $position->name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">{{ __('Pegawai dengan jabatan checklist itu yang bisa mengambilnya.') }}</p>
                </div>
                <div data-target="employee">
                    <label for="issue-employee" class="sr-only">{{ __('Pegawai') }}</label>
                    <select id="issue-employee" name="assigned_employee_id" class="input w-full" required>
                        <option value="">{{ __('Pilih pegawai') }}</option>
                        @foreach ($employees->groupBy(fn ($e) => $e->department->name) as $departmentName => $group)
                            <optgroup label="{{ $departmentName }}">
                                @foreach ($group as $employee)<option value="{{ $employee->id }}" @selected((string) old('assigned_employee_id') === (string) $employee->id)>{{ $employee->name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">{{ __('Hanya pegawai ini (dan atasannya) yang bisa mengambilnya.') }}</p>
                </div>
            </fieldset>

            {{-- Kendala serupa yang belum selesai: tambahkan laporan ke kendala itu (disarankan) atau buat kendala baru. --}}
            <input type="hidden" name="merge_into" value="{{ old('merge_into') }}" data-merge-into>
            <input type="hidden" name="force_new" value="{{ old('force_new', 0) }}" data-force-new>
            <div class="hidden rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm" data-duplicate role="status">
                <p class="font-semibold text-amber-900">{{ __('Sudah ada kendala serupa yang belum selesai') }}</p>
                <p class="mt-1 text-amber-900" data-duplicate-text></p>
                <div class="mt-3 space-y-2">
                    <label class="flex cursor-pointer items-start gap-2 text-slate-800"><input type="radio" name="duplicate_choice" value="merge" class="mt-1" checked data-duplicate-choice> <span><span class="font-medium">{{ __('Tambahkan laporan ke kendala itu') }}</span> <span class="text-slate-500">({{ __('disarankan, tidak ada kendala ganda') }})</span></span></label>
                    <label class="flex cursor-pointer items-start gap-2 text-slate-800"><input type="radio" name="duplicate_choice" value="new" class="mt-1" data-duplicate-choice> <span class="font-medium">{{ __('Buat kendala baru') }}</span></label>
                </div>
            </div>

            <div>
                <label for="issue-description" class="label">{{ __('Kendala') }}</label>
                <textarea id="issue-description" name="description" rows="4" required maxlength="2000" class="input w-full" placeholder="{{ __('Contoh: AC tidak dingin, tamu minta segera dicek') }}">{{ old('description', mb_substr((string) request()->query('deskripsi', ''), 0, 2000)) }}</textarea>
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="hidden" name="priority" value="biasa">
                <input type="checkbox" name="priority" value="mendesak" @checked(old('priority', request()->boolean('mendesak') ? 'mendesak' : null) === 'mendesak')> {{ __('Tandai mendesak') }}
            </label>

            @if ($errors->any() && ! $errors->has('duplicate'))
                <p class="rounded-xl bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ $errors->first() }}</p>
            @endif

            <div class="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                <button type="button" class="btn-secondary" data-close-issue-dialog>{{ __('Batal') }}</button>
                <button class="btn-primary" data-issue-submit>{{ __('Simpan kendala') }}</button>
            </div>
        </form>
    </dialog>

    <script>
        (() => {
            const dialog = document.getElementById('issue-dialog');
            const form = dialog.querySelector('form');
            const category = document.getElementById('issue-category');
            const department = document.getElementById('issue-department');
            const roomInput = document.querySelector('[data-room-input]');
            const roomId = document.querySelector('[data-room-id]');
            const roomHint = document.querySelector('[data-room-hint]');
            const locationInput = document.querySelector('[data-location-input]');
            const placeRadios = [...form.querySelectorAll('[name="place_type"]')];
            const targetRadios = [...form.querySelectorAll('[name="target_type"]')];
            const roomMap = @json($rooms->mapWithKeys(fn ($room) => [mb_strtolower($room->number) => ['id' => $room->id, 'hint' => trim(($room->floor ? __('Lantai').' '.$room->floor : '').($room->type ? ' · '.$room->type : ''))]]));
            const checked = (radios, fallback) => radios.find((radio) => radio.checked)?.value ?? fallback;
            const currentPlace = () => checked(placeRadios, 'location');
            const currentTarget = () => checked(targetRadios, 'department');

            // Hanya blok lokasi / tujuan yang dipilih yang aktif; yang lain dinonaktifkan supaya tidak ikut terkirim.
            const showOnly = (selector, key, value) => form.querySelectorAll(selector).forEach((block) => {
                const on = block.dataset[key] === value;
                block.classList.toggle('hidden', !on);
                block.querySelectorAll('input, select').forEach((field) => { field.disabled = !on; });
            });

            // Nomor yang diketik dicocokkan ke daftar kamar; kalau tidak ada, form menolak dengan pesan yang jelas.
            // Saat mengetik peringatan hilang bila cocok; saat pindah kolom / kirim, nomor yang tidak ada ditandai merah dan form ditolak.
            const roomError = document.querySelector('[data-room-error]');
            const roomMessage = @json(__('Kamar :number tidak ada di data kamar. Periksa lagi nomornya.'));
            const syncRoom = (show = false) => {
                const value = roomInput.value.trim();
                const match = roomMap[value.toLowerCase()];
                roomId.value = match ? match.id : '';
                roomHint.textContent = match ? match.hint : '';
                roomHint.classList.toggle('hidden', !match || !match.hint);
                const ok = Boolean(match) || value === '';
                roomInput.setCustomValidity(ok ? '' : roomMessage.replace(':number', value));
                roomInput.classList.toggle('!border-rose-400', !ok && (show === true || !roomError.classList.contains('hidden')));
                if (ok) roomError.classList.add('hidden');
                else if (show === true) { roomError.textContent = roomMessage.replace(':number', value); roomError.classList.remove('hidden'); }
            };
            roomInput.addEventListener('input', () => syncRoom(false));
            roomInput.addEventListener('change', () => syncRoom(true));
            form.addEventListener('submit', (event) => {
                if (currentPlace() !== 'room') return;
                syncRoom(true);
                if (!roomInput.checkValidity()) { event.preventDefault(); roomInput.focus(); }
            });

            // Cek kendala serupa (lokasi + kategori sama, belum selesai) setiap lokasi atau kategori berubah.
            const duplicateBox = document.querySelector('[data-duplicate]');
            const duplicateText = document.querySelector('[data-duplicate-text]');
            const mergeInto = document.querySelector('[data-merge-into]');
            const forceNew = document.querySelector('[data-force-new]');
            const submit = document.querySelector('[data-issue-submit]');
            const choices = [...document.querySelectorAll('[data-duplicate-choice]')];
            const labels = { save: @json(__('Simpan kendala')), merge: @json(__('Tambahkan laporan')), status: @json(__('status')), by: @json(__('diambil oleh')), unclaimed: @json(__('belum diambil')) };
            let duplicateId = null;
            let lastKey = '';
            let timer = null;

            const placeQuery = () => {
                if (currentPlace() === 'room') return roomId.value ? `room_id=${roomId.value}` : '';
                const name = locationInput.value.trim();
                return name ? `location=${encodeURIComponent(name)}` : '';
            };
            const applyChoice = () => {
                const merge = duplicateId !== null && choices.find((choice) => choice.checked)?.value === 'merge';
                mergeInto.value = merge ? duplicateId : '';
                forceNew.value = duplicateId !== null && !merge ? '1' : '0';
                submit.textContent = merge ? labels.merge : labels.save;
            };
            const checkDuplicate = async () => {
                const place = placeQuery();
                const key = `${place}|${category.value}`;
                if (key === lastKey) return;
                lastKey = key;
                duplicateId = null;
                duplicateBox.classList.add('hidden');
                if (!place || !category.value) { applyChoice(); return; }
                try {
                    const response = await fetch(@json(route('kamar.issues.duplicate')) + `?${place}&category_id=${category.value}`, { headers: { Accept: 'application/json' } });
                    const data = response.ok ? await response.json() : { found: false };
                    if (key !== lastKey) return; // pilihan sudah berubah lagi
                    if (data.found) {
                        duplicateId = data.id;
                        duplicateText.textContent = `${data.room} · ${data.category} · ${labels.status} ${data.status} · ${data.claimer ? labels.by + ' ' + data.claimer : labels.unclaimed} · ${data.since}. "${data.description}"`;
                        choices.forEach((choice) => { choice.checked = choice.value === (forceNew.value === '1' ? 'new' : 'merge'); });
                        duplicateBox.classList.remove('hidden');
                    }
                } catch (error) { /* tanpa pengecekan, server tetap meminta pilihan bila ada kendala serupa */ }
                applyChoice();
            };
            const checkDuplicateSoon = () => { clearTimeout(timer); timer = setTimeout(checkDuplicate, 350); };

            choices.forEach((choice) => choice.addEventListener('change', applyChoice));
            category.addEventListener('change', checkDuplicate);
            roomInput.addEventListener('input', checkDuplicateSoon);
            roomInput.addEventListener('change', checkDuplicate);
            locationInput.addEventListener('input', checkDuplicateSoon);
            locationInput.addEventListener('change', checkDuplicate);

            const applyPlace = () => { showOnly('[data-place]', 'place', currentPlace()); checkDuplicate(); };
            const applyTarget = () => showOnly('[data-target]', 'target', currentTarget());
            placeRadios.forEach((radio) => radio.addEventListener('change', applyPlace));
            targetRadios.forEach((radio) => radio.addEventListener('change', applyTarget));

            // Kategori mengisi departemen penanggung jawab bawaannya (bila diteruskan ke departemen); tetap bisa diganti.
            category.addEventListener('change', () => {
                const target = category.selectedOptions[0]?.dataset.department;
                if (target && currentTarget() === 'department') department.value = target;
            });

            document.querySelectorAll('[data-open-issue-dialog]').forEach((button) => button.addEventListener('click', () => dialog.showModal()));
            dialog.querySelectorAll('[data-close-issue-dialog]').forEach((button) => button.addEventListener('click', () => dialog.close()));

            syncRoom(roomInput.value.trim() !== '');
            applyPlace();
            applyTarget();
            if (dialog.hasAttribute('data-autoopen')) dialog.showModal();
        })();
    </script>

    {{-- Panel samping: ketuk baris = ringkasan, foto, riwayat, dan percakapan grup tanpa pindah halaman (Ctrl / Cmd + klik tetap membuka halaman penuh). Gaya sebaris supaya tidak bergantung pada build CSS. --}}
    <div data-issue-backdrop hidden style="position:fixed;inset:0;z-index:60;background:rgba(15,23,42,.35)"></div>
    <aside data-issue-panel hidden aria-label="{{ __('Detail kendala') }}" style="position:fixed;top:0;right:0;bottom:0;z-index:61;width:min(32rem,100vw);overflow-y:auto;background:#fff;box-shadow:-12px 0 32px rgba(15,23,42,.18)">
        <div data-issue-body></div>
    </aside>
    <script>
        // Filter, urutan kolom, dan pindah halaman tanpa memuat ulang halaman; tanpa JavaScript semuanya tetap bekerja sebagai halaman penuh.
        (() => {
            const list = document.querySelector('[data-issue-list]');
            if (!list) return;
            const form = document.querySelector('[data-issue-filters]');
            const base = location.pathname; // selalu sealamat dengan halaman (tanpa bergantung pada host di tautan)
            let seq = 0;
            const defaults = (p) => !((p.get('status') && p.get('status') !== 'open') || p.get('department_id') || p.get('category_id') || p.get('q'));
            // Isi form mengikuti alamat (dipakai saat tombol Kembali / hapus filter) dan tombol "Hapus filter" tampil hanya bila ada filter.
            const sync = (url) => {
                if (!form) return;
                const p = new URL(url, location.href).searchParams;
                form.querySelectorAll('input[name=status]').forEach((r) => { r.checked = r.value === (p.get('status') || 'open'); });
                form.elements.department_id.value = p.get('department_id') || '';
                form.elements.category_id.value = p.get('category_id') || '';
                form.elements.q.value = p.get('q') || '';
                form.elements.urut.value = p.get('urut') || '';
                form.elements.arah.value = p.get('urut') ? (p.get('arah') || '') : '';
                const sortSel = form.querySelector('[data-sort-select]');
                const key = p.get('urut') ? p.get('urut') + ':' + (p.get('arah') || 'asc') : '';
                sortSel.value = [...sortSel.options].some((o) => o.value === key) ? key : '';
                form.querySelector('[data-filter-reset]').hidden = defaults(p);
            };
            const load = (target, push) => {
                const u = new URL(target, location.href);
                const url = u.pathname + u.search; // relatif: pushState / fetch tidak pernah lintas asal
                const id = ++seq;
                list.classList.add('is-loading');
                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' })
                    .then((r) => (r.ok ? r.json() : Promise.reject()))
                    .then((data) => {
                        if (id !== seq) return; // klik yang lebih baru sudah berjalan
                        list.innerHTML = data.html;
                        Object.entries(data.counts || {}).forEach(([k, n]) => document.querySelectorAll('[data-count="' + k + '"]').forEach((el) => { el.textContent = n; }));
                        if (push) history.pushState({ issues: true }, '', url);
                        sync(url);
                        if (list.getBoundingClientRect().top < 0) list.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    })
                    .catch(() => { if (id === seq) window.location.href = url; })
                    .finally(() => { if (id === seq) list.classList.remove('is-loading'); });
            };
            // Alamat dari isi form: hanya yang bukan bawaan; urutan ikut, halaman kembali ke 1.
            const apply = () => {
                const p = new URLSearchParams();
                const status = form.querySelector('input[name=status]:checked')?.value;
                if (status && status !== 'open') p.set('status', status);
                ['department_id', 'category_id'].forEach((k) => { if (form.elements[k].value) p.set(k, form.elements[k].value); });
                const q = form.elements.q.value.trim();
                if (q) p.set('q', q);
                if (form.elements.urut.value) { p.set('urut', form.elements.urut.value); p.set('arah', form.elements.arah.value || 'asc'); }
                load(base + (p.toString() ? '?' + p : ''), true);
            };
            list.addEventListener('click', (e) => {
                const link = e.target.closest('a[data-issue-sort], nav[aria-label] a[href]');
                if (!link || !list.contains(link) || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
                e.preventDefault();
                load(link.href, true);
            });
            if (form) {
                let timer;
                form.addEventListener('change', (e) => {
                    if (e.target.matches('[data-sort-select]')) { // gabungan "kolom:arah" -> dua kolom tersembunyi
                        const [col, dir] = e.target.value.split(':');
                        form.elements.urut.value = col || '';
                        form.elements.arah.value = dir || '';
                        return apply();
                    }
                    if (e.target.name !== 'q') apply();
                });
                form.elements.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(apply, 350); });
                form.addEventListener('submit', (e) => { e.preventDefault(); clearTimeout(timer); apply(); });
                form.querySelector('[data-filter-reset]').addEventListener('click', () => load(base, true));
            }
            window.addEventListener('popstate', () => load(location.href, false));
        })();
    </script>

    <script>
        (() => {
            const panel = document.querySelector('[data-issue-panel]'), back = document.querySelector('[data-issue-backdrop]'), body = panel.querySelector('[data-issue-body]');
            const close = () => { panel.hidden = back.hidden = true; };
            const open = (url) => {
                body.innerHTML = '<p style="padding:1.5rem;color:#94a3b8;font-size:14px">{{ __('Memuat…') }}</p>';
                panel.hidden = back.hidden = false;
                panel.scrollTop = 0;
                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                    .then((r) => (r.ok ? r.text() : Promise.reject()))
                    .then((html) => { body.innerHTML = html;
                        // innerHTML tidak menjalankan <script>: formulir foto dan dialog obrolan di panel perlu dihidupkan lagi.
                        body.querySelectorAll('script').forEach((old) => { const s = document.createElement('script'); s.textContent = old.textContent; old.replaceWith(s); });
                        body.querySelector('[data-issue-close]')?.addEventListener('click', close); })
                    .catch(() => { body.innerHTML = '<p style="padding:1.5rem;font-size:14px;color:#64748b">{{ __('Detail tidak bisa dimuat. Muat ulang halaman.') }}</p>'; });
            };
            // Delegasi: baris yang diganti lewat fetch (urut / halaman) tetap bisa diketuk.
            document.addEventListener('click', (e) => {
                if (e.target.closest('input, label')) return; // centang di baris tidak membuka panel
                const row = e.target.closest('[data-issue-row]');
                if (!row || e.button !== 0) return;
                if (e.metaKey || e.ctrlKey || e.shiftKey) { // tab baru seperti biasa (di luar tautan: buka halaman penuhnya)
                    if (!e.target.closest('a')) window.open(row.dataset.href, '_blank', 'noopener');
                    return;
                }
                e.preventDefault();
                open(row.dataset.issueRow);
            });
            back.addEventListener('click', close);
            document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden) close(); });
        })();

        // Pilih banyak kendala: centang di baris, "pilih semua" di halaman ini, dan bilah tindakan. Daftar yang dimuat ulang menghapus pilihan.
        (() => {
            const bar = document.querySelector('[data-bulk-bar]');
            if (!bar) return;
            const count = () => {
                const picks = [...document.querySelectorAll('[data-issue-pick]')];
                const n = picks.filter((p) => p.checked).length;
                bar.querySelector('[data-bulk-count]').textContent = n;
                bar.hidden = n === 0;
                const all = document.querySelector('[data-issue-all]');
                if (all) { all.checked = picks.length > 0 && n === picks.length; all.indeterminate = n > 0 && n < picks.length; }
            };
            document.addEventListener('change', (e) => {
                if (e.target.matches('[data-issue-all]')) document.querySelectorAll('[data-issue-pick]').forEach((p) => { p.checked = e.target.checked; });
                if (e.target.matches('[data-issue-all], [data-issue-pick]')) count();
            });
            bar.querySelector('[data-bulk-clear]').addEventListener('click', () => {
                document.querySelectorAll('[data-issue-pick], [data-issue-all]').forEach((p) => { p.checked = false; p.indeterminate = false; });
                count();
            });
            // Daftar dimuat ulang (halaman / urut / filter): pilihan ikut hilang, jadi bilah disembunyikan lagi.
            new MutationObserver(count).observe(document.querySelector('[data-issue-list]'), { childList: true });
        })();
    </script>
</x-app-layout>
