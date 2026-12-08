{{-- Ubah kategori kendala dari panel samping (hak: policy changeCategory). Butuh $issue, $categories. --}}
@can('changeCategory', $issue)
    <details style="margin-top:1rem;border:1px solid #eee7d6;border-radius:.9rem;background:#fffdf8">
        <summary style="cursor:pointer;padding:.65rem .9rem;font-size:13px;font-weight:600;color:#8a4b2a">{{ __('Ubah kategori') }}</summary>
        <form method="POST" action="{{ route('kamar.issues.category', $issue) }}" style="display:grid;gap:.6rem;padding:0 .9rem .9rem">
            @csrf
            @method('PATCH')
            <label style="font-size:12px;color:#64748b">{{ __('Kategori') }}
                <select name="category_id" required style="width:100%;margin-top:.2rem;border:1px solid #e2e8f0;border-radius:.6rem;padding:.45rem .6rem;font-size:13px">
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected($category->id === $issue->category_id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </label>
            <p style="margin:0;font-size:12px;color:#64748b">{{ __('Departemen penanggung jawab tidak ikut berpindah. Perubahan tercatat di riwayat.') }}</p>
            <button class="btn-primary btn-sm" style="justify-self:start">{{ __('Simpan kategori') }}</button>
        </form>
    </details>
@endcan
