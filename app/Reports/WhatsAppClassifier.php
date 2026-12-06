<?php

namespace App\Reports;

/**
 * Memilah pesan grup yang BUKAN permintaan / kendala: lost (barang tertinggal), chronology (laporan kejadian tamu),
 * reply (copy / done yang menggerakkan tugas), checkout (FO mengabari check-out, HK mengecek barang tertinggal), info (kabar operasional: arrival, VIP, briefing, jadwal), chat (terima kasih, sapaan,
 * media, emoji), unknown (belum terbaca: bahan untuk melengkapi Kamus ketik bebas). Aturan sengaja sederhana dan tertulis di sini.
 */
final class WhatsAppClassifier
{
    public const CATEGORIES = ['lost', 'chronology', 'reply', 'info', 'chat', 'unknown', 'dismissed', 'checkout'];

    private const INFO = '~\b(arrival|arrivals|departure|departures|dep|arr|vip|house\s*count|occupancy|occ|forecast|briefing|reminder|fyi|info|infokan|jadwal|schedule|meeting|event|rooming|breakfast|group|grup|pax|check[\s-]?in|check[\s-]?out|late\s*checkout|early\s*check|wajib|mohon|harap|sop|handover|hand\s*over|shift|libur|cuti)\b~iu';

    /** FO mengabari check-out ("3166 co"): tim HK lalu mengecek kamar, apakah ada barang tertinggal. Bukan kendala. */
    private const CHECKOUT = '~\b(co|c/o|check[\s-]?out|checkout)\b~iu';

    /** Info FO ke HK untuk memperbarui status kamar di sistem ("updte status kmr"): bukan kendala. */
    private const ROOM_STATUS = '~\bupd\w*\s*status\b|\bstatus\s*(kmr|kamar|room|rm)\b~iu';

    private const CHAT = '~^\W*(thanks?|thank\s*you|thx|terima\s*kasih|makasih|trims|ok(e|ay)?|noted|siap|baik|sip|mantap|good\s*(morning|afternoon|evening|night)|selamat\s*(pagi|siang|sore|malam)|pagi|siang|sore|malam|sama[\s-]*sama|welcome|halo|hi|hello|amin|aamiin)\b[\W\w]{0,30}$~iu';

    /** @param string $type hasil QuickEntry::read: 'lost' atau lainnya; $acted = pesan ini menggerakkan tugas (copy / done) */
    public static function classify(string $body, ?string $type, bool $acted): string
    {
        if ($acted) {
            return 'reply';
        }
        if ($type === 'lost') {
            return 'lost';
        }
        if (self::isChronology($body)) {
            return 'chronology';
        }
        $plain = trim($body);
        if (! preg_match('/\p{L}{2}/u', $plain) || self::isPlaceholder($plain) || preg_match('~<?\s*(media|image|video|sticker|audio|document|gif)\s*omitted\s*>?~i', $plain) || str_starts_with($plain, '[Reaction:')) {
            return 'chat';
        }
        if (preg_match(self::CHECKOUT, $plain)) {
            return 'checkout';
        }
        if (preg_match(self::ROOM_STATUS, $plain) || preg_match(self::INFO, $plain)) {
            return 'info';
        }
        if (mb_strlen($plain) <= 60 && preg_match(self::CHAT, $plain)) {
            return 'chat';
        }

        return 'unknown';
    }

    /** Penanda media tanpa teks dari Aizen: "[media]", "[image received]", "[video received]", ... */
    public static function isPlaceholder(string $body): bool
    {
        return (bool) preg_match('~^\[(media|image|photo|video|audio|voice|sticker|document|gif)( received)?\]$~i', trim($body));
    }

    public static function isChronology(string $body): bool
    {
        return (bool) preg_match('/chronology\s*report/i', $body) || (preg_match('/guest\s*name\s*:/i', $body) && preg_match('/room\s*(number|no)\.?\s*:/i', $body));
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return ['lost' => __('Barang tertinggal'), 'chronology' => __('Chronology Report'), 'reply' => __('Balasan copy / done'), 'info' => __('Info operasional'), 'chat' => __('Obrolan biasa'), 'unknown' => __('Belum terbaca'), 'dismissed' => __('Ditandai bukan tugas'), 'checkout' => __('Check-out (HK cek barang tertinggal)')];
    }
}
