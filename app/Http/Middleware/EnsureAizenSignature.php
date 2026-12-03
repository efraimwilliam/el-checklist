<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permintaan baca-saja dari bot AIZEN: X-Timestamp (maks. 5 menit dari sekarang) dan
 * X-Signature = HMAC-SHA256("timestamp.METHOD.path?query.body", AIZEN_API_SECRET). Berbeda dari EnsurePortalSignature: METHOD dan
 * QUERY ikut ditandatangani, karena semua endpoint AIZEN memakai ?tanggal=. Query dibaca MENTAH (apa adanya yang dikirim).
 * Rahasia kosong = API mati; semua kegagalan dijawab 404 seolah rute tidak ada. Pembatasan IP dipasang di nginx, bukan di sini
 * (Laravel tidak mengatur proxy tepercaya di sini, jadi $request->ip() di belakang nginx tidak bisa diandalkan).
 */
class EnsureAizenSignature
{
    private const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.aizen.secret');
        $timestamp = (string) $request->header('X-Timestamp');
        $query = (string) $request->server->get('QUERY_STRING', '');
        $target = $request->getPathInfo().($query !== '' ? '?'.$query : '');
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getMethod().'.'.$target.'.'.$request->getContent(), $secret !== '' ? $secret : 'x');

        $valid = strlen($secret) >= 32
            && ctype_digit($timestamp)
            && abs(time() - (int) $timestamp) <= self::TOLERANCE_SECONDS
            && hash_equals($expected, (string) $request->header('X-Signature'));

        abort_unless($valid, 404);
        Log::info('aizen.api', ['path' => $request->getPathInfo(), 'user' => substr((string) $request->header('X-Aizen-User'), 0, 40)]);

        return $next($request);
    }
}
