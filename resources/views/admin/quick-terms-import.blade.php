<x-app-layout title="{{ __('Impor kamus ketik bebas') }}">
    <?php
        $byGroup = collect($plan['terms'])->groupBy('group');
        $ok = $plan['errors'] === [];
    ?>
    <a href="{{ route('admin.quick-terms.index') }}" class="link-back"><span aria-hidden="true">‹</span> {{ __('Kamus ketik bebas') }}</a>
    <x-ui.page-header :title="__('Impor kamus ketik bebas')" :subtitle="$ok ? __('Periksa ringkasannya, lalu simpan. Impor hanya menambah; yang sudah ada dilewati.') : __('Ada kesalahan di berkas. Perbaiki lalu unggah lagi; belum ada yang disimpan.')" />

    @if (! $ok)
        <div class="card mb-6 border-rose-200 p-5">
            <h2 class="text-section text-rose-800">{{ count($plan['errors']) }} {{ __('kesalahan') }}</h2>
            <ul class="mt-2 space-y-1 text-sm text-rose-700">@foreach ($plan['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @else
        <div class="mb-6 grid grid-cols-2 gap-3 sm:max-w-3xl sm:grid-cols-4">
            <div class="card p-4"><p class="text-2xl font-semibold tabular-nums">{{ count($plan['terms']) }}</p><p class="text-sm text-slate-500">{{ __('kata baru') }}</p></div>
            <div class="card p-4"><p class="text-2xl font-semibold tabular-nums">{{ count($plan['kinds']) }}</p><p class="text-sm text-slate-500">{{ __('jenis permintaan baru') }}</p></div>
            <div class="card p-4"><p class="text-2xl font-semibold tabular-nums">{{ count($plan['categories']) }}</p><p class="text-sm text-slate-500">{{ __('kategori kendala baru') }}</p></div>
            <div class="card p-4"><p class="text-2xl font-semibold tabular-nums">{{ $plan['skipped'] }}</p><p class="text-sm text-slate-500">{{ __('sudah ada (dilewati)') }}</p></div>
        </div>

        @if ($plan['kinds'] || $plan['categories'])
            <section class="card mb-4 p-5">
                <h2 class="text-section">{{ __('Dibuat baru') }}</h2>
                <ul class="mt-2 space-y-1 text-sm text-slate-700">
                    @foreach ($plan['kinds'] as $kind)<li>🛎 {{ __('Jenis permintaan') }}: <b>{{ $kind['label'] }}</b></li>@endforeach
                    @foreach ($plan['categories'] as $category)<li>🛠 {{ __('Kategori kendala') }}: <b>{{ $category['name'] }}</b></li>@endforeach
                </ul>
            </section>
        @endif

        @foreach ($byGroup as $group => $rows)
            <section class="card mb-4 p-5">
                <h2 class="text-section">{{ $labels[$group] ?? $group }} <span class="text-sm font-normal text-slate-500">· {{ $rows->count() }}</span></h2>
                @foreach ($rows->groupBy('kind') as $kind => $items)
                    <p class="mt-3 text-sm text-slate-600">@if ($kind)<b>{{ $kind }}</b>: @endif{{ $items->pluck('term')->join(', ') }}</p>
                @endforeach
            </section>
        @endforeach

        @if (! $plan['terms'] && ! $plan['kinds'] && ! $plan['categories'])
            <x-ui.empty-state :title="__('Tidak ada yang baru.')" :text="__('Semua isi berkas sudah ada di kamus.')" />
        @else
            <form method="POST" action="{{ route('admin.quick-terms.import.save') }}" class="mt-6 flex gap-2">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <x-ui.button>{{ __('Simpan ke kamus') }}</x-ui.button>
                <a href="{{ route('admin.quick-terms.index') }}" class="btn-secondary">{{ __('Batal') }}</a>
            </form>
        @endif
    @endif
</x-app-layout>
