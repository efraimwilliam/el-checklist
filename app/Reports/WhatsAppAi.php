<?php

namespace App\Reports;

use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Usulan AI untuk pesan grup yang aturan kata tidak yakin (kategori unknown / perlu dicek): Aizen memilah lewat
 * POST {AIZEN_URL}/api/ekspor/pilah (Bearer AIZEN_EXPORT_TOKEN). Hanya USULAN: tidak mencatat apa pun ke data resmi
 * sebelum manusia menilai Benar (lihat ReportController::reviewWhatsappAi). Gagal = pesan dicoba lagi pada tarikan berikutnya.
 */
class WhatsAppAi
{
    public const KINDS = ['kendala', 'permintaan', 'tertinggal', 'balasan', 'chronology', 'info', 'obrolan'];

    private const BATCH = 20;

    public static function enabled(): bool
    {
        return (bool) config('services.aizen.ai') && WhatsAppRecap::enabled() && WhatsAppRecap::syncing();
    }

    /** @return int jumlah pesan yang mendapat usulan */
    public function run(int $limit = 40): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $messages = WhatsAppMessage::where('date', '>=', (string) config('services.aizen.sync_from'))->whereNull('dismissed_at')->whereNull('ai_at')
            ->whereNull('kind')->where(fn ($q) => $q->where('category', 'unknown')->orWhere('needs_review', true))
            ->where('body', '!=', '')->orderByDesc('sent_at')->limit($limit)->get();
        $done = 0;
        foreach ($messages->chunk(self::BATCH) as $chunk) {
            $parents = WhatsAppMessage::whereIn('message_id', $chunk->pluck('reply_to')->filter())->get()->keyBy(fn ($m) => $m->group_id.'|'.$m->message_id);
            $payload = $chunk->map(fn ($m) => [
                'id' => $m->id, 'pesan' => mb_substr($m->body, 0, 400),
                'induk' => ($p = $parents->get($m->group_id.'|'.$m->reply_to)) ? mb_substr($p->body, 0, 300) : null,
            ])->values()->all();
            try {
                $response = Http::withToken((string) config('services.aizen.token'))->acceptJson()->connectTimeout(10)->timeout(120)
                    ->post(config('services.aizen.url').'/api/ekspor/pilah', ['pesan' => $payload]);
            } catch (ConnectionException) {
                break; // Aizen tidak terjangkau: sisanya dicoba lagi nanti
            }
            if (! $response->successful() || ! is_array($response->json('hasil'))) {
                break;
            }
            $byId = $chunk->keyBy('id');
            foreach ($response->json('hasil') as $item) {
                $message = is_array($item) ? $byId->get($item['id'] ?? null) : null;
                if (! $message || ! in_array($item['jenis'] ?? null, self::KINDS, true)) {
                    continue; // jawaban rusak / mengarang id: dibuang, pesan dicoba lagi
                }
                $message->forceFill([
                    'ai_kind' => $item['jenis'],
                    'ai_category' => is_string($item['kategori_kendala'] ?? null) ? mb_substr($item['kategori_kendala'], 0, 60) : null,
                    'ai_room' => is_scalar($item['kamar'] ?? null) && preg_match('/^\d{3,4}$/', (string) $item['kamar']) ? (string) $item['kamar'] : null,
                    'ai_confidence' => is_numeric($item['yakin'] ?? null) ? min(1, max(0, round((float) $item['yakin'], 2))) : null,
                    'ai_reason' => is_string($item['alasan'] ?? null) ? mb_substr($item['alasan'], 0, 160) : null,
                    'ai_at' => now(),
                ])->save();
                $done++;
            }
        }

        return $done;
    }
}
