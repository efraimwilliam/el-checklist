{{-- Formulir status pekerjaan (Done / Ongoing / Pending + foto + catatan + Lepas). Dipakai halaman detail dan panel samping; butuh $issue. --}}
{{-- Status pekerjaan di paling atas: yang mengambil langsung mengisinya. --}}
@can('work', $issue)
    <section class="card mb-6 border-gold-500/40 p-5">
        <h2 class="text-section">{{ __('Status pekerjaan') }}</h2>
        @if ($issue->claimer)
            <p class="mt-1 text-sm text-slate-500"><span class="font-semibold text-slate-700">{{ $issue->claimer->name() }}</span> {{ __('sedang mengerjakan kendala ini') }}@if ($issue->claimed_at) {{ __('sejak') }} {{ $issue->claimed_at->translatedFormat('d M Y H:i') }}@endif.</p>
        @endif
        <form method="POST" action="{{ route('kamar.issues.update', $issue) }}" enctype="multipart/form-data" class="mt-3 space-y-4" data-work-form>
            @csrf
            {{-- Tampilan sama dengan kartu checklist: tombol status bertumpuk (Done, Ongoing, Pending), lalu Kamera, Galeri, Catatan. Memakai kelas .cl-* yang sama. --}}
            <div data-view="card" class="space-y-4">
                <fieldset>
                    <legend class="sr-only">{{ __('Status') }}</legend>
                    <div class="cl-seg">
                        @foreach (['done' => 'Done', 'ongoing' => 'Ongoing', 'pending' => 'Pending'] as $value => $label)
                            <label>
                                <input type="radio" name="status" value="{{ $value }}" class="sr-only" @checked(old('status', $issue->status === 'tertunda' ? 'pending' : 'ongoing') === $value) required>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div class="cl-extras">
                    <div class="cl-actions">
                        <button type="button" class="cl-action" data-photo-pick="camera" aria-label="{{ __('Ambil foto dengan kamera') }}">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l1.5-2h7L17 8h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1Z"/><circle cx="12" cy="13" r="3.5"/></svg>
                            <span>{{ __('Kamera') }}</span>
                        </button>
                        <button type="button" class="cl-action" data-photo-pick="gallery" aria-label="{{ __('Pilih foto dari galeri') }}">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.5"/><path d="m21 16-5-5-8 8"/></svg>
                            <span>{{ __('Galeri') }}</span>
                        </button>
                        <button type="button" class="cl-action {{ filled(old('body')) ? 'has-note' : '' }}" data-note-toggle aria-pressed="{{ old('body') ? 'true' : 'false' }}">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9a2.1 2.1 0 0 0-3-3L5 17l-1 3Z"/><path d="m14 7 3 3"/></svg>
                            <span>{{ __('Catatan') }}</span>
                        </button>
                    </div>
                    <input type="file" accept="image/*" capture="environment" class="hidden" data-photo-input="camera" tabindex="-1">
                    <input type="file" accept="image/*" multiple class="hidden" data-photo-input="gallery" tabindex="-1">
                    <input type="file" name="photos[]" multiple class="hidden" data-photo-files tabindex="-1">
                    <div class="cl-thumbs" data-photo-thumbs aria-live="polite"></div>
                    <div class="{{ old('body') ? '' : 'hidden' }}" data-note-box>
                        <label for="work-body" class="label">{{ __('Catatan pekerjaan') }} <span class="font-normal text-slate-400">{{ __('(wajib bila Pending)') }}</span></label>
                        <textarea id="work-body" name="body" rows="3" maxlength="2000" class="input w-full" placeholder="{{ __('Apa yang sudah dikerjakan di kamar ini, atau alasan Pending. mis. freon diisi, menunggu suku cadang') }}">{{ old('body') }}</textarea>
                    </div>
                </div>
            </div>
            {{-- Simpan: tombol utama selebar kartu. Lepas jarang dipakai dan berisiko, jadi dibuat tenang di bawahnya (formulir terpisah lewat atribut form). --}}
            <div class="space-y-1 pt-1">
                <button class="btn-primary w-full">{{ __('Simpan') }}</button>
                @can('release', $issue)
                    <button type="submit" form="release-form" class="w-full rounded-full px-4 py-2.5 text-sm font-semibold text-slate-500 transition hover:bg-rose-50 hover:text-rose-700 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-gold-500" data-confirm-button="{{ __('Lepas pengambilan? Rekan lain bisa mengambil kendala ini.') }}">{{ __('Lepas pengambilan') }}</button>
                @endcan
            </div>
        </form>
        @can('release', $issue)
            <form id="release-form" method="POST" action="{{ route('kamar.issues.release', $issue) }}" class="hidden">@csrf</form>
        @endcan
    </section>
    <script>
        (() => {
            const form = document.querySelector('[data-work-form]');
            if (!form) return;
            const MAX = {{ \App\Rooms\RoomIssuePhotoService::MAX_PER_UPDATE }};
            const EDGE = 1280;
            const store = form.querySelector('[data-photo-files]');
            const thumbs = form.querySelector('[data-photo-thumbs]');
            const noteBox = form.querySelector('[data-note-box]');
            const noteButton = form.querySelector('[data-note-toggle]');
            const body = form.querySelector('#work-body');
            const pickers = [...form.querySelectorAll('[data-photo-pick]')];
            const removeLabel = @json(__('Hapus foto'));
            let files = [];

            // Foto dikecilkan di perangkat (sisi terpanjang 1280 px, JPEG) supaya unggahan ringan; server mengolah ulang lagi.
            const compress = (file) => new Promise((resolve) => {
                const url = URL.createObjectURL(file);
                const image = new Image();
                image.onload = () => {
                    const scale = Math.min(1, EDGE / Math.max(image.width, image.height));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(image.width * scale);
                    canvas.height = Math.round(image.height * scale);
                    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
                    URL.revokeObjectURL(url);
                    canvas.toBlob((blob) => resolve(blob ? new File([blob], 'foto.jpg', { type: 'image/jpeg' }) : file), 'image/jpeg', 0.8);
                };
                image.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
                image.src = url;
            });

            const render = () => {
                const transfer = new DataTransfer();
                files.forEach((file) => transfer.items.add(file));
                store.files = transfer.files;
                thumbs.replaceChildren(...files.map((file, index) => {
                    const wrap = document.createElement('div');
                    wrap.className = 'cl-photo';
                    const img = document.createElement('img');
                    img.src = URL.createObjectURL(file);
                    img.alt = '';
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.setAttribute('aria-label', removeLabel);
                    remove.textContent = '×';
                    remove.addEventListener('click', () => { files.splice(index, 1); render(); });
                    wrap.append(img, remove);
                    return wrap;
                }));
                pickers.forEach((button) => button.classList.toggle('hidden', files.length >= MAX));
            };

            const add = async (list) => {
                for (const file of list) {
                    if (files.length >= MAX) break;
                    if (file.type.startsWith('image/')) files.push(await compress(file));
                }
                render();
            };

            pickers.forEach((button) => button.addEventListener('click', () => form.querySelector(`[data-photo-input="${button.dataset.photoPick}"]`).click()));
            form.querySelectorAll('[data-photo-input]').forEach((input) => input.addEventListener('change', async () => { await add([...input.files]); input.value = ''; }));

            noteButton.addEventListener('click', () => {
                noteBox.classList.toggle('hidden');
                noteButton.setAttribute('aria-pressed', String(!noteBox.classList.contains('hidden')));
                if (!noteBox.classList.contains('hidden')) body.focus();
            });
            body.addEventListener('input', () => noteButton.classList.toggle('has-note', body.value.trim() !== ''));

            // Pending wajib beralasan: kolom catatan terbuka otomatis.
            const syncStatus = () => {
                const pending = form.querySelector('input[name="status"]:checked')?.value === 'pending';
                body.required = pending;
                if (pending) { noteBox.classList.remove('hidden'); noteButton.setAttribute('aria-pressed', 'true'); }
            };
            form.querySelectorAll('input[name="status"]').forEach((radio) => radio.addEventListener('change', syncStatus));
            syncStatus();
        })();
    </script>
@endcan
