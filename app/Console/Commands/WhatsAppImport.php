<?php

namespace App\Console\Commands;

use App\Reports\WhatsAppRecap;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Impor manual ekspor chat WhatsApp ("Ekspor chat" > tanpa media, berkas _chat.txt) ke Laporan > Grup WhatsApp.
 * Ekspor tidak membawa ID pesan maupun reply, jadi ID dibuat dari isi (stabil: impor ulang tidak menggandakan)
 * dan semua pasangan done / copy hanya bisa dicocokkan lewat nomor kamar (tebakan).
 */
class WhatsAppImport extends Command
{
    protected $signature = 'whatsapp:impor {berkas : _chat.txt hasil ekspor WhatsApp} {--dari= : Y-m-d} {--sampai= : Y-m-d, bawaan kemarin (hari ini dicatat Aizen)} {--grup=impor-room-division : ID grup} {--label=Room Division}';

    protected $description = 'Impor berkas ekspor chat WhatsApp (manual) lalu rekap permintaan / kendala';

    public function handle(WhatsAppRecap $recap): int
    {
        $file = $this->argument('berkas');
        if (! is_file($file) || ! is_readable($file)) {
            $this->error('Berkas tidak ditemukan / tidak terbaca. Unggah _chat.txt (bukan .zip).');

            return self::INVALID;
        }
        $from = $this->option('dari') ?: '0000-01-01';
        $to = $this->option('sampai') ?: CarbonImmutable::yesterday()->toDateString();

        // Satu pesan = baris berawalan "[dd/mm/yy, hh.mm.ss] Nama: isi"; baris lain = lanjutan pesan sebelumnya.
        $head = '/^\x{200E}?\[(\d{2})\/(\d{2})\/(\d{2}), (\d{2})\.(\d{2})\.(\d{2})\] ([^:]+): (.*)$/u';
        $days = [];
        $seen = [];
        $last = null;
        $flush = function () use (&$last, &$days, &$seen, $from, $to) {
            if (! $last) {
                return;
            }
            [$date, $time, $sender, $body] = $last;
            $last = null;
            $body = trim(preg_replace(['/[\x{200E}\x{200F}\x{2060}\x{2068}\x{2069}]/u', '/<This message was edited>|\bimage omitted\b|\bvideo omitted\b|\bsticker omitted\b/u'], '', $body));
            if ($date < $from || $date > $to || $body === '') {
                return;
            }
            $key = sha1("$date $time $sender $body");
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $days[$date][] = ['t' => CarbonImmutable::parse("$date $time", config('app.timezone'))->timestamp, 'n' => $sender, 'i' => 'impor-'.$key.'-'.$seen[$key], 'm' => $body];
        };
        $label = (string) $this->option('label');
        foreach (new \SplFileObject($file) as $line) {
            $line = rtrim((string) $line, "\r\n");
            if (preg_match($head, $line, $m)) {
                $flush();
                // Baris sistem ("Messages and calls are end-to-end encrypted", "X added you") berpengirim nama grup.
                $last = str_contains($m[7], 'Room Division Coordination') ? null : ['20'.$m[3].'-'.$m[2].'-'.$m[1], "$m[4]:$m[5]:$m[6]", trim($m[7], " ~\u{200E}"), $m[8]];
            } elseif ($last) {
                $last[3] .= "\n".$line;
            }
        }
        $flush();

        $total = 0;
        ksort($days);
        foreach ($days as $date => $messages) {
            $total += $recap->store($date, [['id' => $this->option('grup'), 'label' => $label, 'messages' => $messages]]);
            $recap->process($date);
        }
        $this->info(count($days).' hari, '.$total.' pesan diimpor.');

        return self::SUCCESS;
    }
}
