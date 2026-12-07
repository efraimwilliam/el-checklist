{{-- Kendala yang sebenarnya permintaan tamu: pindahkan ke Permintaan tamu (kendalanya dihapus, tercatat di Log aplikasi).
     <details> + gaya sebaris supaya bekerja juga di panel samping yang dimuat lewat fetch (skrip di dalamnya tidak dijalankan). --}}
@can('convert', $issue)
    <details style="margin-top:1rem;border:1px solid #eee7d6;border-radius:.9rem;background:#fffdf8">
        <summary style="cursor:pointer;padding:.65rem .9rem;font-size:13px;font-weight:600;color:#8a4b2a">{{ __('Bukan kendala? Pindahkan ke Permintaan tamu') }}</summary>
        <form method="POST" action="{{ route('kamar.issues.convert', $issue) }}" data-confirm="{{ __('Pindahkan kendala #:id ke Permintaan tamu? Kendala ini dihapus (tercatat di Log aplikasi); pencatat dan waktu catatnya dipertahankan.', ['id' => $issue->id]) }}" data-confirm-title="{{ __('Pindahkan ke Permintaan tamu?') }}" data-confirm-ok="{{ __('Pindahkan') }}" data-confirm-tone="primary" style="display:grid;gap:.6rem;padding:0 .9rem .9rem">
            @csrf
            <label style="font-size:12px;color:#64748b">{{ __('Jenis permintaan') }}
                <select name="kind" required class="input" style="width:100%;margin-top:.2rem">
                    <option value="">{{ __('Pilih jenis') }}</option>
                    @foreach (\App\Models\GuestRequest::kinds()->labels(true) as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <div style="display:grid;grid-template-columns:5.5rem 1fr;gap:.6rem">
                <label style="font-size:12px;color:#64748b">{{ __('Jumlah') }}<input type="number" name="qty" min="1" max="20" value="1" class="input" style="width:100%;margin-top:.2rem"></label>
                <label style="font-size:12px;color:#64748b">{{ __('Nama barang (untuk Lainnya)') }}<input type="text" name="item_name" maxlength="80" class="input" style="width:100%;margin-top:.2rem"></label>
            </div>
            <label style="font-size:12px;color:#64748b">{{ __('Catatan') }}<textarea name="note" rows="2" maxlength="500" class="input" style="width:100%;margin-top:.2rem">{{ \Illuminate\Support\Str::limit((string) $issue->description, 500, '') }}</textarea></label>
            <p style="margin:0;font-size:12px;color:#64748b">{{ __('Tujuan departemen mengikuti jenis permintaannya.') }}</p>
            <button class="btn-primary btn-sm" style="justify-self:start">{{ __('Pindahkan') }}</button>
        </form>
    </details>
@endcan
