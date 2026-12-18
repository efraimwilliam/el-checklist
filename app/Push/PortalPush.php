<?php

namespace App\Push;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meminta Portal mengirim notifikasi push ke aplikasi HP pegawai (aplikasi eL Sanur). Checklist yang menentukan SIAPA berhak
 * menerima; Portal hanya meneruskan ke HP yang terdaftar. HMAC-SHA256("timestamp.POST.path.body", PORTAL_GATEWAY_SECRET).
 * Dipanggil sesudah jawaban terkirim ke pengguna, jadi gagal tidak mengganggu apa pun (hanya dicatat).
 */
final class PortalPush
{
    private const PATH = '/api/integrations/checklist/notify';

    public static function enabled(): bool
    {
        return config('services.portal_gateway.url') !== '' && strlen((string) config('services.portal_gateway.secret')) >= 32;
    }

    /**
     * @param  list<string>  $usernames
     * @param  array{title: string, body: string, data?: array<string, string>}  $message
     */
    public static function send(array $usernames, array $message): void
    {
        if ($usernames === [] || ! self::enabled()) {
            return;
        }

        $body = (string) json_encode(['usernames' => array_values($usernames), 'title' => $message['title'], 'body' => $message['body'], 'data' => $message['data'] ?? []]);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [$timestamp, 'POST', self::PATH, $body]), (string) config('services.portal_gateway.secret'));

        try {
            $response = Http::timeout(8)->withHeaders(['X-Timestamp' => $timestamp, 'X-Signature' => $signature])->withBody($body, 'application/json')
                ->post(config('services.portal_gateway.url').self::PATH);
            if ($response->failed()) {
                Log::warning('portal.push', ['status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('portal.push', ['error' => $e->getMessage()]);
        }
    }
}
