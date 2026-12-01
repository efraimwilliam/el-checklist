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
    protected $signature = 'whatsapp:tarik {tanggal? : Y-m-d, bawaan kemarin (WITA)}';

    protected $description = 'Tarik log grup WhatsApp satu hari dari Aizen lalu rekap permintaan / kendala';

    public function handle(WhatsAppRecap $recap): int
    {
        if (! WhatsAppRecap::enabled()) {
            $this->line('AIZEN_EXPORT_TOKEN kosong: dilewati.');

            return self::SUCCESS;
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
