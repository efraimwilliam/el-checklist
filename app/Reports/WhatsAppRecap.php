<?php

namespace App\Reports;

use App\Chat\QuickEntry;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Rekap harian grup WhatsApp: log grup DITARIK dari Aizen (GET {AIZEN_URL}/api/ekspor/grup?tanggal=, Bearer AIZEN_EXPORT_TOKEN),
 * disimpan di whatsapp_messages (unik per grup + ID pesan), lalu dibaca dengan QuickEntry + kamus ketik bebas:
 * permintaan / kendala = baris tugas; balasan "copy" / "done" (kata kamus kelompok claim / done, aturan ReplyAction::replyAction)
 * yang me-reply pesan tugas = pengambil / penyelesai; tanpa reply tapi menyebut kamar ("1206 done") = dicocokkan ke tugas
 * terbuka di kamar itu pada hari yang sama dan ditandai tebakan. Tidak pernah membuat guest_requests / room_issues.
 */
class WhatsAppRecap
{
    private const ROOM = '~(?:\b(?:kamar|kmr|room|rm)\s*)?(?<![\d/.:\-])#?(\d{3,4})(?![\d/.:\-])~iu';

    public function __construct(private QuickEntry $reader) {}

    public static function enabled(): bool
    {
        return filled(config('services.aizen.token'));
    }

    /** Tarik satu tanggal (Y-m-d) dari Aizen lalu olah. @return int jumlah pesan yang diterima */
    public function pull(string $date): int
    {
        $url = config('services.aizen.url');
        if ($url === '') {
            throw new RuntimeException('AIZEN_URL kosong.');
        }
        try {
            $response = Http::withToken((string) config('services.aizen.token'))->acceptJson()->connectTimeout(10)->timeout(60)
                ->get($url.'/api/ekspor/grup', ['tanggal' => $date]);
        } catch (ConnectionException) {
            throw new RuntimeException('Aizen tidak terjangkau (koneksi gagal / timeout).');
        }
        match (true) {
            $response->status() === 404 => throw new RuntimeException('Ditolak Aizen (404): token salah atau ekspor dimatikan.'),
            $response->status() === 400 => throw new RuntimeException('Ditolak Aizen (400): format tanggal salah.'),
            $response->status() === 429 => throw new RuntimeException('Ditolak Aizen (429): terlalu sering, coba lagi nanti.'),
            ! $response->successful() => throw new RuntimeException('Aizen menjawab HTTP '.$response->status().'.'),
            ! is_array($response->json('grup')) => throw new RuntimeException('Respons Aizen tidak terbaca.'),
            default => null,
        };

        $count = $this->store($date, $response->json('grup'));
        $this->process($date);

        return $count;
    }

    /** Simpan pesan mentah; tarik ulang tanggal yang sama memperbarui baris yang ada (unik grup + ID pesan). */
    public function store(string $date, array $groups): int
    {
        $now = now();
        $rows = [];
        foreach ($groups as $group) {
            $groupId = is_array($group) && is_string($group['id'] ?? null) ? mb_substr($group['id'], 0, 100) : '';
            if ($groupId === '' || ! is_array($group['messages'] ?? null)) {
                continue;
            }
            foreach ($group['messages'] as $message) {
                $id = $message['i'] ?? null;
                if (! is_array($message) || ! is_string($id) || $id === '' || ! is_numeric($message['t'] ?? null)) {
                    continue;
                }
                $text = fn (string $key, int $max) => is_string($message[$key] ?? null) && trim($message[$key]) !== '' ? mb_substr(trim($message[$key]), 0, $max) : null;
                $rows[] = [
                    'group_id' => $groupId,
                    'group_label' => is_string($group['label'] ?? null) ? mb_substr($group['label'], 0, 120) : null,
                    'message_id' => mb_substr($id, 0, 100),
                    'reply_to' => $text('q', 100),
                    'date' => $date,
                    'sent_at' => Carbon::createFromTimestamp((int) $message['t'], config('app.timezone')),
                    'sender' => $text('n', 120),
                    'body' => $text('m', 2000) ?? '',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            WhatsAppMessage::upsert($chunk, ['group_id', 'message_id'], ['group_label', 'reply_to', 'date', 'sent_at', 'sender', 'body', 'updated_at']);
        }

        return count($rows);
    }

    /** Baca ulang semua pesan satu tanggal (kamus bisa berubah sejak tarikan sebelumnya). */
    public function process(string $date): void
    {
        $messages = WhatsAppMessage::whereDate('date', $date)->orderBy('sent_at')->orderBy('id')->get();
        foreach ($messages as $message) {
            $message->fill(['kind' => null, 'room' => null, 'summary' => null, 'claimed_by' => null, 'claimed_at' => null, 'done_by' => null, 'done_at' => null, 'guessed' => false]);
            $read = $this->reader->read($message->body);
            if (in_array($read['type'], ['request', 'issue'], true)) {
                $message->fill(['kind' => $read['type'], 'room' => $read['room_number'], 'summary' => mb_substr($this->summary($read), 0, 200)]);
            }
        }

        $tasks = $messages->whereNotNull('kind');
        $byId = $tasks->keyBy(fn ($m) => $m->group_id.'|'.$m->message_id);
        foreach ($messages->whereNull('kind') as $reply) {
            preg_match_all(self::ROOM, $reply->body, $found);
            $action = $this->reader->replyAction(preg_replace(self::ROOM, ' ', $reply->body));
            if (! $action) {
                continue;
            }
            if ($reply->reply_to && ($task = $byId->get($reply->group_id.'|'.$reply->reply_to))) {
                $this->apply(collect([$task]), $reply, $action, false);
            } elseif ($found[1] !== []) {
                $open = $tasks->filter(fn ($t) => in_array($t->room, $found[1], true) && $t->sent_at->lte($reply->sent_at)
                    && $t->done_at === null && ($action === 'done' || $t->claimed_at === null));
                $this->apply($open, $reply, $action, true);
            }
        }

        $messages->filter->isDirty()->each->save();
    }

    /** Nama orang di pesan: inisial petugas di akhir ("*eka"), selain itu nama WA. */
    public static function who(WhatsAppMessage $message): ?string
    {
        return preg_match('/\*\s*([\p{L}.\-]+)\s*$/u', $message->body, $initial) ? $initial[1] : $message->sender;
    }

    private function apply(Collection $tasks, WhatsAppMessage $reply, string $action, bool $guess): void
    {
        $who = self::who($reply);
        foreach ($tasks as $task) {
            if ($action === 'done' && $task->done_at === null) {
                $task->fill(['done_by' => $who, 'done_at' => $reply->sent_at, 'claimed_by' => $task->claimed_by ?? $who, 'claimed_at' => $task->claimed_at ?? $reply->sent_at]);
            } elseif ($action === 'claim' && $task->claimed_at === null) {
                $task->fill(['claimed_by' => $who, 'claimed_at' => $reply->sent_at]);
            } else {
                continue;
            }
            $task->guessed = $task->guessed || $guess;
        }
    }

    private function summary(array $read): string
    {
        if ($read['type'] === 'issue') {
            return $read['category']?->name ?? '';
        }

        return collect($read['items'])->map(fn ($i) => ($i['quantity'] > 1 ? $i['quantity'].'× ' : '').($i['name'] ?: $i['label']))->implode(', ');
    }
}
