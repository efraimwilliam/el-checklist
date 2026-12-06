<?php

namespace App\Reports;

use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPhoto;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Linimasa konteks satu kamar dari grup WhatsApp: pesan yang menyebut nomor kamar dalam rentang waktu, ditambah balasan (reply) ke pesan itu
 * dan pesan induk yang dibalasnya, urut jam. Dipakai panel Grup WhatsApp dan halaman detail kendala supaya orang membaca ceritanya
 * ("3166 co", "cek 1 kunci", "Tertinggal 3165", foto) tanpa sistem menebak makna tiap pesan. Isi pesan = data tak tepercaya.
 */
final class WhatsAppContext
{
    public const LIMIT = 60;

    /** @return array{messages: Collection<int, WhatsAppMessage>, photos: Collection<string, Collection<int, WhatsAppPhoto>>, hits: array<int, true>} */
    public static function forRoom(string $room, CarbonInterface $from, CarbonInterface $to): array
    {
        $pattern = '~(?<![\d/.:\-])#?'.preg_quote($room, '~').'(?![\d/.:\-])~u';
        $hits = WhatsAppMessage::whereBetween('sent_at', [$from, $to])->where('body', 'like', '%'.$room.'%')
            ->where('body', 'not like', '[Reaction:%')->orderBy('sent_at')->limit(300)->get()
            ->filter(fn (WhatsAppMessage $m) => preg_match($pattern, $m->body))->values();

        $replies = $hits->isEmpty() ? collect() : WhatsAppMessage::whereIn('reply_to', $hits->pluck('message_id'))->whereBetween('sent_at', [$from, $to->copy()->addDay()])->get();
        $parents = $hits->pluck('reply_to')->filter()->unique()->values();
        $parents = $parents->isEmpty() ? collect() : WhatsAppMessage::whereIn('message_id', $parents)->get();

        $all = $hits->concat($replies)->concat($parents)->unique('id')->sortBy('sent_at')->values();
        $photos = $all->isEmpty() ? collect() : WhatsAppPhoto::where('status', 'ok')->whereIn('message_id', $all->pluck('message_id'))->orderBy('sent_at')->get()
            ->groupBy(fn (WhatsAppPhoto $p) => $p->group_id.'|'.$p->message_id);
        // Pesan kosong makna ("[image received]") hanya ditampilkan bila membawa foto yang tersimpan; reaksi emoji tidak pernah.
        $all = $all->reject(fn (WhatsAppMessage $m) => str_starts_with($m->body, '[Reaction:')
            || (WhatsAppClassifier::isPlaceholder($m->body) && ! $photos->has($m->group_id.'|'.$m->message_id)))->values();

        return ['messages' => $all->take(self::LIMIT), 'photos' => $photos, 'hits' => $hits->pluck('id')->flip()->map(fn () => true)->all(), 'truncated' => $all->count() > self::LIMIT];
    }
}
