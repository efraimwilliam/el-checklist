{{-- Penanda cara selesai / menunggu konfirmasi untuk Permintaan tamu / Kendala ($record). --}}
@if ($record->completion === 'auto')
    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700" title="{{ __('Sudah diambil lebih dari :h jam tanpa kabar selesai di grup, jadi ditutup sistem.', ['h' => $record::AUTO_CLOSE_HOURS]) }}">{{ __('Selesai otomatis (sistem)') }}</span>
@elseif ($record->completion === 'manual')
    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700" title="{{ __('Ditandai selesai oleh :name tanpa konfirmasi di grup.', ['name' => $record->completer?->name() ?? '—']) }}">{{ __('Ditandai selesai manual') }}</span>
@elseif ($record->awaitingConfirmation())
    <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-900" title="{{ __('Sudah diambil, belum ada kabar selesai. Ditutup sistem :h jam setelah diambil.', ['h' => $record::AUTO_CLOSE_HOURS]) }}">{{ __('Menunggu konfirmasi') }}</span>
@endif
