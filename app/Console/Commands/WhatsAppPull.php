<?php

namespace App\Console\Commands;

use App\Reports\WhatsAppRecap;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Menarik log grup WhatsApp satu hari dari Aizen untuk Laporan > Grup WhatsApp. Aizen menyimpan log 30 hari. */
class WhatsAppPull extends Command
{
    protected $signature = 'whatsapp:tarik {tanggal? : Y-m-d, bawaan kemarin (WITA)} {--hari-ini : Tarik hari ini (dan kemarin bila belum lewat pukul 02.00, supaya pesan menjelang tengah malam ikut utuh); dipakai jadwal berkala}';

    protected $description = 'Tarik log grup WhatsApp satu hari dari Aizen lalu rekap permintaan / kendala';

    public function handle(WhatsAppRecap $recap): int
    {
        if (! WhatsAppRecap::enabled()) {
            $this->line('AIZEN_EXPORT_TOKEN kosong: dilewati.');

            return self::SUCCESS;
        }
        if (! WhatsAppRecap::syncing()) { // bukan kegagalan: jadwal tidak boleh dianggap error saat sengaja dimatikan
            $this->line('Sinkronisasi WhatsApp dimatikan di Pengaturan: dilewati.');

            return self::SUCCESS;
        }
        if ($this->option('hari-ini')) {
            $dates = array_filter([CarbonImmutable::today()->toDateString(), now()->hour < 2 ? CarbonImmutable::yesterday()->toDateString() : null]);
            $status = self::SUCCESS;
            foreach ($dates as $day) {
                $status = max($status, $this->call('whatsapp:tarik', ['tanggal' => $day]));
            }

            return $status;
        }
        $input = $this->argument('tanggal');
        $date = $input === null ? CarbonImmutable::yesterday() : rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', $input), null, false);
        if (! $date || $date->toDateString() !== ($input ?? $date->toDateString()) || $date->isFuture()) {
            $this->error('Tanggal harus Y-m-d dan tidak di masa depan.');

            return self::INVALID;
        }

        try {
            $count = $recap->pull($date->toDateString());
        } catch (RuntimeException $e) {
            Log::warning('whatsapp:tarik gagal', ['tanggal' => $date->toDateString(), 'alasan' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$date->toDateString()}: {$count} pesan diterima.");

        return self::SUCCESS;
    }
}
