<?php

namespace App\Reports;

use App\Chat\QuickEntry;
use App\Models\GuestRequest;
use App\Models\RoomIssue;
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
    /** Kata bernada masalah untuk laporan berkamar yang tidak terbaca kamus (shortcut: daftar kata, tambah bila ada laporan yang terlewat). */
    private const PROBLEM = '~(?<![\p{L}])(rusak|mati|macet|bocor|bau|kotor|noda|jamur|moldy|retak|pecah|lepas|copot|patah|longgar|tidak|ga|gak|nggak|belum|kurang|habis|hilang|error|trouble|problem|issue|masalah|komplain|complain|keluhan|broken|leak\w*|damage\w*|dirty|stain\w*|stuck|missing|not|no|need\w*|perlu|butuh|tolong|mohon\s*bantu|clog\w*|mampet|seret|berisik|bising|panas|dingin|lembab|ngadat|konslet|korslet|putus|goyang|oleng|baret|sobek)(?![\p{L}])~iu';

    private const ROOM = '~(?:\b(?:kamar|kmr|room|rm)\s*)?(?<![\d/.:\-])#?(\d{3,4})(?![\d/.:\-])~iu';

    public function __construct(private QuickEntry $reader) {}

    public static function enabled(): bool
    {
        return filled(config('services.aizen.token'));
    }

    /** Sakelar Pengaturan > Sinkronisasi WhatsApp: mati = tidak menarik, tidak mengimpor, tidak membuat baris resmi baru. */
    public static function syncing(): bool
    {
        return app(\App\Checklists\ChecklistSettings::class)->whatsappSync();
    }

    /** Tarik satu tanggal (Y-m-d) dari Aizen lalu olah. @return int jumlah pesan yang diterima (0 bila sakelar mati) */
    public function pull(string $date): int
    {
        if (! self::syncing()) {
            return 0;
        }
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

        $count = $this->store($date, $response->json('grup'), in_array('foto', (array) $response->json('fitur'), true));
        $this->process($date);
        try {
            app(WhatsAppAi::class)->run(); // usulan AI tidak boleh menggagalkan tarikan teks
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            app(WhatsAppPhotos::class)->run(); // foto tidak boleh menggagalkan tarikan teks
        } catch (\Throwable $e) {
            report($e);
        }
        \Illuminate\Support\Facades\Cache::forever('whatsapp.last_pull', now()->timestamp);

        return $count;
    }

    /** Simpan pesan mentah; tarik ulang tanggal yang sama memperbarui baris yang ada (unik grup + ID pesan). */
    public function store(string $date, array $groups, bool $withPhotos = false): int
    {
        $now = now();
        $rows = [];
        $photoRows = [];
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
                    'aliases' => is_array($message['a'] ?? null) ? json_encode(array_values(array_unique(array_filter(array_map(fn ($a) => is_string($a) && $a !== '' ? mb_substr($a, 0, 100) : null, $message['a']))))) : null,
                    'date' => $date,
                    'sent_at' => Carbon::createFromTimestamp((int) $message['t'], config('app.timezone')),
                    'sender' => $text('n', 120),
                    'body' => $text('m', 2000) ?? '',
                    'media' => in_array($message['u'] ?? null, ['foto', 'video', 'audio', 'dokumen', 'stiker'], true) ? $message['u'] : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                // Foto (kontrak foto): hanya bila Aizen menyatakan fitur foto aktif; id wajib 16 heksa.
                foreach ($withPhotos && is_array($message['f'] ?? null) ? $message['f'] : [] as $photo) {
                    if (is_array($photo) && is_string($photo['id'] ?? null) && preg_match('/^[a-f0-9]{16}$/', $photo['id'])) {
                        $video = ($photo['k'] ?? null) === 'video';
                        if ($video && ((int) ($photo['d'] ?? 0) < 1 || (int) $photo['d'] > WhatsAppPhotos::VIDEO_MAX_SECONDS || (int) ($photo['b'] ?? 0) > WhatsAppPhotos::VIDEO_MAX_BYTES)) {
                            continue; // video terlalu panjang / besar: tidak pernah diunduh
                        }
                        $photoRows[] = ['group_id' => $groupId, 'message_id' => mb_substr($id, 0, 100), 'remote_id' => $photo['id'], 'kind' => $video ? 'video' : 'photo', 'seconds' => $video ? (int) $photo['d'] : null, 'date' => $date, 'bytes' => (int) ($photo['b'] ?? 0),
                            'sent_at' => Carbon::createFromTimestamp((int) $message['t'], config('app.timezone')), 'status' => 'new', 'created_at' => $now, 'updated_at' => $now];
                    }
                }
            }
        }
        foreach (array_chunk($photoRows, 500) as $chunk) {
            \App\Models\WhatsAppPhoto::upsert($chunk, ['group_id', 'remote_id'], ['updated_at']); // baris yang sudah ada tidak di-reset
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            WhatsAppMessage::upsert($chunk, ['group_id', 'message_id'], ['group_label', 'reply_to', 'aliases', 'date', 'sent_at', 'sender', 'body', 'media', 'updated_at']);
        }

        return count($rows);
    }

    /** Baca ulang semua pesan satu tanggal (kamus bisa berubah sejak tarikan sebelumnya). */
    public function process(string $date): void
    {
        $messages = WhatsAppMessage::whereDate('date', $date)->orderBy('sent_at')->orderBy('id')->get();
        $reads = [];
        foreach ($messages as $message) {
            $message->fill(['kind' => null, 'room' => null, 'summary' => null, 'claimed_by' => null, 'claimed_at' => null, 'done_by' => null, 'done_at' => null, 'guessed' => false, 'category' => null, 'needs_review' => false]);
            if ($message->dismissed_at) { // ditandai "Bukan tugas" oleh atasan: tidak dibaca lagi
                $message->category = 'dismissed';

                continue;
            }
            // Reaksi emoji ke pesan lain ('[Reaction: 🔥 to AC2E79...]') bukan pesan kerja; ID-nya bisa terbaca sebagai 'AC' + nomor kamar.
            $read = str_starts_with($message->body, '[Reaction:') ? ['type' => null] : $this->reader->read($message->body);
            if ($read['type'] === 'lost') {
                $reads[$message->id] = $read;
            }
            if ($read['type'] === null && ($read['room'] ?? null) && $this->unreadReport($message->body, $read)) {
                // Laporan berkamar yang tidak terbaca kamus (mis. "Repaint wall moldy 1208" + foto): tetap dicatat sebagai kendala Lainnya, perlu dicek.
                $read = ['type' => 'issue', 'category' => \App\Models\IssueCategory::where('name', 'Lainnya')->first(), 'priority' => 'biasa'] + $read;
                $message->needs_review = true;
            }
            // Usulan AI yang sudah dinilai Benar oleh manusia (kendala dengan kamar dikenal): dicatat seperti bacaan kamus.
            if ($read['type'] === null && $message->ai_verdict === 'benar' && $message->ai_kind === 'kendala' && ($room = $this->aiRoom($message))) {
                $read = ['type' => 'issue', 'room' => $room, 'room_number' => $room->number, 'priority' => 'biasa', 'items' => [], 'warnings' => [],
                    'category' => \App\Models\IssueCategory::where('is_active', true)->where('name', $message->ai_category)->first() ?? \App\Models\IssueCategory::where('name', 'Lainnya')->first()];
            }
            if (in_array($read['type'], ['request', 'issue'], true)) {
                $reads[$message->id] = $read;
                $message->fill(['kind' => $read['type'], 'room' => $read['room_number'], 'summary' => mb_substr($this->summary($read), 0, 200)]);
            }
        }

        $acted = [];
        $tasks = $messages->whereNotNull('kind');
        $byId = $this->taskLookup($messages, $tasks);
        foreach ($messages->whereNull('kind') as $reply) {
            if (str_starts_with($reply->body, '[Reaction:')) {
                continue;
            }
            preg_match_all(self::ROOM, $reply->body, $found);
            $action = $this->reader->replyAction(preg_replace(self::ROOM, ' ', $reply->body));
            if (! $action) {
                continue;
            }
            $acted[$reply->id] = true;
            if ($reply->reply_to && ($task = $byId->get($reply->group_id.'|'.$reply->reply_to))) { // id pesan atau alias (induk album)
                $this->apply(collect([$task]), $reply, $action, false);
            } elseif ($found[1] !== []) {
                $open = $tasks->filter(fn ($t) => in_array($t->room, $found[1], true) && $t->sent_at->lte($reply->sent_at)
                    && $t->done_at === null && ($action === 'done' || $t->claimed_at === null));
                $this->apply($open, $reply, $action, true);
            }
        }

        foreach ($messages->whereNull('kind')->where('category', '!=', 'dismissed') as $other) {
            $other->category = WhatsAppClassifier::classify($other->body, ($reads[$other->id]['type'] ?? null), isset($acted[$other->id]));
        }

        $messages->filter->isDirty()->each->save();
        if (! self::syncing()) { // pesan tetap dibaca untuk laporan Grup WhatsApp, tetapi tidak disalin ke data resmi
            return;
        }
        $this->sync($tasks, $reads, $date);
        $this->syncOthers($messages->whereIn('category', ['lost', 'chronology']), $reads, $date);
        $this->markPhotos($messages, $tasks, $date);
    }

    /** Tugas menurut "grup|id" pesannya DAN "grup|alias": balasan pada album foto merujuk ID induk album, yang dibawa pesan album (kolom `a` Aizen). */
    private function taskLookup(Collection $messages, Collection $tasks): Collection
    {
        $lookup = $tasks->keyBy(fn ($m) => $m->group_id.'|'.$m->message_id);
        foreach ($messages as $m) {
            foreach ($m->aliases ?? [] as $alias) {
                // Tugas itu sendiri, atau saudara albumnya yang berbagi alias dengan sebuah tugas.
                $owner = $tasks->first(fn ($t) => $t->group_id === $m->group_id && in_array($alias, $t->aliases ?? [], true));
                if ($owner && ! $lookup->has($m->group_id.'|'.$alias)) {
                    $lookup->put($m->group_id.'|'.$alias, $owner);
                }
            }
        }

        return $lookup;
    }

    /**
     * Salin tugas ke Permintaan tamu / Kendala resmi (sumber "whatsapp"), mulai AIZEN_SYNC_FROM. Hanya kamar yang dikenal; kunci source_ref
     * (grup + ID pesan) membuat tarik / impor ulang tidak menggandakan. Pengambil / penyelesai hanya dari pasangan pasti (reply), bukan tebakan,
     * dan status hanya maju (tidak menimpa yang diubah orang di aplikasi). Tugas lama yang tidak terbaca Done tetap Baru.
     */
    private function sync(Collection $tasks, array $reads, string $date): void
    {
        if ($date < (string) config('services.aizen.sync_from')) {
            return;
        }
        foreach ($tasks as $task) {
            $read = $reads[$task->id] ?? null;
            if (! $read || ! $read['room']) {
                continue;
            }
            $ref = sha1($task->group_id.'|'.$task->message_id);
            $common = ['room_id' => $read['room']->id, 'source' => 'whatsapp', 'priority' => $read['priority'], 'reporter_name' => mb_substr((string) self::who($task), 0, 120)];
            $note = mb_substr($task->body, 0, 500);
            if ($read['type'] === 'issue') {
                if (GuestRequest::where('source_ref', 'like', $ref.'#%')->exists()) {
                    continue; // sudah dipindah jadi permintaan oleh atasan
                }
                $issue = RoomIssue::firstWhere('source_ref', $ref) ?? $this->stamp(new RoomIssue, $task, $common + [
                    'source_ref' => $ref, 'category_id' => $read['category']?->id, 'description' => mb_substr($task->body, 0, 2000), 'status' => RoomIssue::STATUS_NEW,
                    'assigned_department_id' => $read['category']?->department_id, 'recurrence' => RoomIssue::nextRecurrence($read['room']->id, null, $read['category']?->id),
                ]);
                $this->advance($issue, $task, RoomIssue::STATUS_WORKING, RoomIssue::STATUS_DONE);

                continue;
            }
            foreach (array_values($read['items']) as $i => $item) {
                $request = GuestRequest::firstWhere('source_ref', $ref.'#'.$i) ?? $this->stamp(new GuestRequest, $task, $common + [
                    'source_ref' => $ref.'#'.$i, 'kind' => $item['kind'], 'item_name' => $item['name'] ?? null, 'note' => $note, 'status' => GuestRequest::STATUS_NEW,
                    'quantity' => GuestRequest::kinds()->hasQuantity($item['kind']) ? $item['quantity'] : 1,
                    'assigned_department_id' => GuestRequest::kinds()->departmentFor($item['kind']),
                ]);
                $this->advance($request, $task, GuestRequest::STATUS_CLAIMED, GuestRequest::STATUS_DONE);
            }
        }
    }

    /**
     * Tandai foto yang TERKAIT tugas untuk diunduh (pending) dan abaikan sisanya: foto pada pesan tugas itu sendiri (task), foto yang
     * me-Reply pesan tugas (reply), foto pada pesan barang tertinggal (lost). Foto lepas tanpa kaitan tidak diunduh.
     */
    private function markPhotos(Collection $messages, Collection $tasks, string $date): void
    {
        if ($date < (string) config('services.aizen.sync_from')) {
            return;
        }
        $byKey = $messages->keyBy(fn ($m) => $m->group_id.'|'.$m->message_id);
        $taskKeys = $this->taskLookup($messages, $tasks);
        foreach (\App\Models\WhatsAppPhoto::whereDate('date', $date)->whereIn('status', ['new', 'ignored', 'pending'])->get() as $photo) {
            $message = $byKey->get($photo->group_id.'|'.$photo->message_id);
            $target = null;
            $role = null;
            if ($message && $message->kind) {
                [$target, $role] = [$message, 'task'];
            } elseif ($message && $message->reply_to && ($parent = $taskKeys->get($photo->group_id.'|'.$message->reply_to))) {
                [$target, $role] = [$parent, 'reply'];
            } elseif ($message && $message->category === 'lost') {
                [$target, $role] = [$message, 'lost'];
            }
            $photo->forceFill($target ? ['status' => 'pending', 'role' => $role, 'target_message_id' => $target->id] : ['status' => 'ignored', 'role' => null, 'target_message_id' => null])->save();
        }
    }

    /**
     * Barang tertinggal dan Chronology Report dari grup disalin ke tabel resmi (sumber whatsapp, mulai AIZEN_SYNC_FROM, kunci source_ref).
     * Chronology hanya dibuat sebagai DRAFT tanpa penulis akun, dan hanya bila nama tamu, tanggal menginap, dan poin terbaca lengkap;
     * selebihnya tetap terlihat di daftar "Pesan lain" untuk disalin tangan. Barang tertinggal butuh kamar yang dikenal.
     */
    private function syncOthers(Collection $messages, array $reads, string $date): void
    {
        if ($date < (string) config('services.aizen.sync_from')) {
            return;
        }
        foreach ($messages as $m) {
            $ref = sha1($m->group_id.'|'.$m->message_id);
            $stamp = ['created_at' => $m->sent_at, 'updated_at' => $m->sent_at];
            $who = mb_substr((string) self::who($m), 0, 120);
            if ($m->category === 'lost') {
                $read = $reads[$m->id] ?? null;
                if ($read && $read['room'] && ! \App\Models\LostItem::where('source_ref', $ref)->exists()) {
                    (new \App\Models\LostItem)->forceFill(['room_id' => $read['room']->id, 'description' => mb_substr($read['description'] ?: $m->body, 0, 200), 'status' => \App\Models\LostItem::STATUS_STORED,
                        'found_at' => $m->sent_at, 'source' => 'whatsapp', 'source_ref' => $ref, 'reporter_name' => $who] + $stamp)->save();
                }

                continue;
            }
            if (\App\Models\ChronologyReport::where('source_ref', $ref)->exists()) {
                continue;
            }
            $result = \App\Chronology\ReportRecorder::draftFromText(null, $m->body);
            if ($result['report']) {
                // Penulis laporan = nama di penutup teks ("Warm regards, *Eka*"), selain itu pengirim pesan.
                $author = \App\Chronology\ReportParser::parse($m->body)['author'];
                $result['report']->forceFill(['source' => 'whatsapp', 'source_ref' => $ref, 'reporter_name' => mb_substr($author ?: $who, 0, 120)] + $stamp)->save();
            }
        }
    }

    /** Buat baris baru dengan waktu dicatat = waktu pesan (bukan waktu tarikan), supaya analisis jam / hari benar. */
    private function stamp(RoomIssue|GuestRequest $model, WhatsAppMessage $task, array $attributes): RoomIssue|GuestRequest
    {
        $model->forceFill($attributes + ['created_at' => $task->sent_at, 'updated_at' => $task->sent_at])->save();

        return $model;
    }

    private function advance(RoomIssue|GuestRequest $record, WhatsAppMessage $task, string $claimed, string $done): void
    {
        if ($record->status_edited_at !== null || $task->guessed || ($record->status === $done && ($record->completion === null || ! $task->done_at))) {
            return;
        }
        if ($task->done_at) {
            $record->forceFill(['status' => $done, 'completed_at' => $task->done_at, 'completer_name' => $task->done_by, 'completion' => null, 'completed_by' => null, 'claimed_at' => $record->claimed_at ?? $task->claimed_at ?? $task->done_at, 'claimer_name' => $record->claimer_name ?? $task->claimed_by ?? $task->done_by]);
        } elseif ($task->claimed_at && $record->status === 'baru') {
            $record->forceFill(['status' => $claimed, 'claimed_at' => $task->claimed_at, 'claimer_name' => $task->claimed_by]);
        }
        $record->isDirty() && $record->save();
    }

    /** Pesan berkamar yang bukan balasan copy / done, bukan info / obrolan / barang tertinggal / chronology = laporan yang belum dikenal kamus. */
    private function aiRoom(WhatsAppMessage $message): ?\App\Models\Room
    {
        return $message->ai_room ? \App\Models\Room::where('number', $message->ai_room)->where('is_active', true)->first() : null;
    }

    private function unreadReport(string $body, array $read): bool
    {
        // Tanpa kata bernada masalah, pesan berkamar hanya menyebut kamar (kabar, pertanyaan, koordinasi): bukan kendala.
        if (! preg_match(self::PROBLEM, $body)) {
            return false;
        }
        if (str_starts_with($body, '[Reaction:') || WhatsAppClassifier::isPlaceholder($body) || $this->reader->replyAction(preg_replace(self::ROOM, ' ', $body))) {
            return false;
        }

        return WhatsAppClassifier::classify($body, $read['type'], false) === 'unknown';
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
