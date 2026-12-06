<?php

namespace App\Reports;

use App\Models\LostItem;
use App\Models\RoomIssue;
use App\Models\RoomIssueUpdate;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPhoto;
use App\Support\PhotoReencoder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Foto grup WhatsApp (kontrak AIZEN-Ekspor-Foto-Checklist.md). Aizen mencantumkan foto di kolom `f`; WhatsAppRecap::store menyimpan barisnya
 * dan process() menandai yang TERKAIT tugas (pending). Di sini: unduh paling banyak LIMIT per jalan, olah ulang (GD, tanpa metadata), simpan
 * privat, lalu pasang: kendala = catatan riwayat + room_issue_photos, barang tertinggal = foto barangnya, permintaan = hanya tampil di panel.
 */
class WhatsAppPhotos
{
    public const LIMIT = 30;

    public const MAX_BYTES = 1_048_576;

    public const MAX_ATTEMPTS = 3;

    /** Video grup: hanya yang pendek dan kecil; tidak diolah ulang (tanpa ffmpeg), jadi dicek ukuran dan tanda berkas MP4. */
    public const VIDEO_MAX_SECONDS = 15;

    public const VIDEO_MAX_BYTES = 6_291_456;

    private function disk()
    {
        return Storage::disk(config('checklist.photos.disk'));
    }

    /** @return array{downloaded: int, failed: int} */
    public function run(): array
    {
        $result = ['downloaded' => 0, 'failed' => 0];
        $url = (string) config('services.aizen.url');
        if ($url !== '' && WhatsAppRecap::enabled()) {
            foreach (WhatsAppPhoto::where('status', 'pending')->where('attempts', '<', self::MAX_ATTEMPTS)->orderBy('sent_at')->limit(self::LIMIT)->get() as $photo) {
                $this->fetch($photo, $url) ? $result['downloaded']++ : $result['failed']++;
            }
        }
        foreach (WhatsAppPhoto::where('status', 'ok')->whereNull('attached_at')->get() as $photo) {
            $this->attach($photo);
        }

        return $result;
    }

    private function fetch(WhatsAppPhoto $photo, string $url): bool
    {
        try {
            $response = Http::withToken((string) config('services.aizen.token'))->connectTimeout(10)->timeout($photo->kind === 'video' ? 60 : 30)->get($url.'/api/ekspor/grup/'.($photo->kind === 'video' ? 'video' : 'foto').'/'.$photo->remote_id);
        } catch (ConnectionException) {
            return $this->fail($photo, 'koneksi gagal');
        }
        if ($response->status() === 404 || $response->status() === 400) {
            $photo->update(['status' => 'skipped', 'error' => 'tidak ada di Aizen (kedaluwarsa)']);

            return false;
        }
        if (! $response->successful()) {
            return $this->fail($photo, 'HTTP '.$response->status());
        }
        $body = $response->body();
        if ($photo->kind === 'video') {
            return $this->storeVideo($photo, $body);
        }
        if (strlen($body) > self::MAX_BYTES) {
            $photo->update(['status' => 'failed', 'error' => 'terlalu besar', 'attempts' => self::MAX_ATTEMPTS]);

            return false;
        }
        try {
            $jpeg = PhotoReencoder::fromString($body, 'photo');
        } catch (ValidationException) {
            $photo->update(['status' => 'failed', 'error' => 'bukan gambar', 'attempts' => self::MAX_ATTEMPTS]);

            return false;
        }
        $path = 'whatsapp-photos/'.$photo->date->format('Y-m-d').'/'.Str::uuid().'.jpg';
        $this->disk()->put($path, $jpeg);
        $photo->update(['status' => 'ok', 'path' => $path, 'sha256' => hash('sha256', $jpeg), 'error' => null]);

        return true;
    }

    private function storeVideo(WhatsAppPhoto $photo, string $body): bool
    {
        // MP4 / MOV sah: kotak "ftyp" ada di byte 4-8. Jenis dari isi, bukan dari header Content-Type.
        if (strlen($body) > self::VIDEO_MAX_BYTES || substr($body, 4, 4) !== 'ftyp') {
            $photo->update(['status' => 'failed', 'error' => strlen($body) > self::VIDEO_MAX_BYTES ? 'terlalu besar' : 'bukan video', 'attempts' => self::MAX_ATTEMPTS]);

            return false;
        }
        $path = 'whatsapp-photos/'.$photo->date->format('Y-m-d').'/'.Str::uuid().'.mp4';
        $this->disk()->put($path, $body);
        $photo->update(['status' => 'ok', 'path' => $path, 'sha256' => hash('sha256', $body), 'error' => null]);

        return true;
    }

    private function fail(WhatsAppPhoto $photo, string $reason): bool
    {
        $photo->update(['attempts' => $photo->attempts + 1, 'error' => $reason, 'status' => $photo->attempts + 1 >= self::MAX_ATTEMPTS ? 'failed' : 'pending']);
        Log::warning('whatsapp foto gagal', ['remote' => $photo->remote_id, 'alasan' => $reason]);

        return false;
    }

    /** Pasang foto yang sudah terunduh ke tugasnya (bila baris resminya sudah ada; kalau belum, dicoba lagi jalan berikutnya). */
    private function attach(WhatsAppPhoto $photo): void
    {
        if ($photo->kind === 'video' && $photo->role === 'lost') {
            $photo->update(['attached_at' => now()]); // video barang tertinggal belum dipasang (hanya foto yang jadi foto barang)

            return;
        }
        $target = $photo->target_message_id ? WhatsAppMessage::find($photo->target_message_id) : null;
        if (! $target) {
            return;
        }
        $ref = sha1($target->group_id.'|'.$target->message_id);
        $sender = WhatsAppMessage::where('group_id', $photo->group_id)->where('message_id', $photo->message_id)->first();
        $who = $sender ? WhatsAppRecap::who($sender) : null;

        if ($photo->role === 'lost') {
            $item = LostItem::firstWhere('source_ref', $ref);
            if (! $item) {
                return;
            }
            if (! $item->photo_path) {
                $path = 'lost-items/'.Str::uuid().'.jpg';
                $this->disk()->copy($photo->path, $path);
                $item->forceFill(['photo_path' => $path])->save();
            }
        } elseif ($issue = RoomIssue::firstWhere('source_ref', $ref)) {
            $video = $photo->kind === 'video';
            $what = $video ? 'Video' : 'Foto';
            $update = (new RoomIssueUpdate)->forceFill(['room_issue_id' => $issue->id, 'user_id' => null, 'kind' => 'foto_wa',
                'body' => ($photo->role === 'reply' ? "$what balasan dari grup WhatsApp" : "$what laporan dari grup WhatsApp").($who ? ' ('.$who.')' : ''), 'created_at' => $photo->sent_at]);
            $update->save();
            $path = "room-issue-photos/{$issue->id}/".Str::uuid().($video ? '.mp4' : '.jpg');
            $this->disk()->copy($photo->path, $path);
            $update->photos()->create(['path' => $path, 'size' => $this->disk()->size($path), 'created_by' => null, 'kind' => $video ? 'video' : 'photo']);
        } elseif (! \App\Models\GuestRequest::where('source_ref', 'like', $ref.'#%')->exists()) {
            return; // belum ada baris resmi: coba lagi nanti
        }
        $photo->update(['attached_at' => now()]);
    }

    /** Hapus berkas foto yang lebih tua dari $days hari (barisnya tetap, status jadi skipped). @return int */
    public function prune(int $days): int
    {
        $count = 0;
        WhatsAppPhoto::where('status', 'ok')->where('sent_at', '<', now()->subDays($days))->each(function (WhatsAppPhoto $photo) use (&$count) {
            $photo->path && $this->disk()->delete($photo->path);
            $photo->update(['status' => 'skipped', 'path' => null, 'error' => 'dihapus (masa simpan)']);
            $count++;
        });

        return $count;
    }

    public function contents(WhatsAppPhoto $photo): ?string
    {
        return $photo->path && $this->disk()->exists($photo->path) ? $this->disk()->get($photo->path) : null;
    }
}
