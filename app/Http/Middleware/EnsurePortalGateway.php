<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gateway mobile di Portal memanggil Checklist atas nama seorang pegawai (server ke server).
 * Header: X-Gateway-Timestamp (maks. 5 menit dari sekarang), X-Gateway-User (username pegawai) dan
 * X-Gateway-Signature = HMAC-SHA256("timestamp.METHOD.path?query.username.body", PORTAL_GATEWAY_SECRET).
 * Rahasia kosong atau kurang dari 32 huruf = gateway mati; semua kegagalan tanda tangan dijawab 404 seolah rute tidak ada.
 * Hak akses tetap dari Gate/Policy yang sama dengan web: pegawai tanpa akses Checklist dijawab 403.
 */
class EnsurePortalGateway
{
    private const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.portal_gateway.secret');
        $timestamp = (string) $request->header('X-Gateway-Timestamp');
        $username = mb_strtolower(trim((string) $request->header('X-Gateway-User')));
        $ip = (string) $request->header('X-Gateway-Client-Ip');
        $query = (string) $request->server->get('QUERY_STRING', '');
        $target = $request->getPathInfo().($query !== '' ? '?'.$query : '');
        $expected = hash_hmac('sha256', implode('.', [$timestamp, $request->getMethod(), $target, $username, $ip, $request->getContent()]), $secret !== '' ? $secret : 'x');

        $valid = strlen($secret) >= 32
            && ctype_digit($timestamp)
            && abs(time() - (int) $timestamp) <= self::TOLERANCE_SECONDS
            && $username !== ''
            && hash_equals($expected, (string) $request->header('X-Gateway-Signature'));

        abort_unless($valid, 404);

        $user = User::query()->whereHas('employee', fn ($employees) => $employees->where('username', $username))->first();
        abort_unless($user?->canUseApp(), 403, __('Anda belum memiliki akses ke aplikasi ini. Hubungi HR / Administrator.'));

        Log::info('gateway.api', ['path' => $request->getPathInfo(), 'user' => $username]);
        $request->setUserResolver(fn () => $user);
        Auth::setUser($user);

        return $next($request);
    }
}
