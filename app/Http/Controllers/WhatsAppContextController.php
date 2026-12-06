<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppMessage;
use App\Reports\WhatsAppContext;
use App\Reports\WhatsAppRecap;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Potongan HTML linimasa konteks kamar untuk panel samping Grup WhatsApp (dimuat saat panel dibuka). */
class WhatsAppContextController extends Controller
{
    /** Rentang: sebelum pesan (check-out, info) sampai sesudah selesai (barang tertinggal, update status). */
    public const MARGIN_HOURS = 3;

    public function __invoke(WhatsAppMessage $whatsappMessage): View
    {
        Gate::authorize('view-checklists');
        abort_unless(WhatsAppRecap::enabled(), 404);
        $room = (string) $whatsappMessage->room;
        $end = $whatsappMessage->done_at && $whatsappMessage->done_at->gt($whatsappMessage->sent_at) ? $whatsappMessage->done_at : $whatsappMessage->sent_at;

        return view('laporan.partials.whatsapp-context', [
            'context' => $room === '' ? ['messages' => collect(), 'photos' => collect(), 'hits' => [], 'truncated' => false]
                : WhatsAppContext::forRoom($room, $whatsappMessage->sent_at->copy()->subHours(self::MARGIN_HOURS), $end->copy()->addHours(self::MARGIN_HOURS)),
            'room' => $room, 'focus' => $whatsappMessage->id,
        ]);
    }
}
