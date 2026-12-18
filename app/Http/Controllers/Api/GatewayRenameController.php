<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Portal memberi tahu bahwa pegawai ini baru mengganti username di Absensi, supaya Checklist langsung mengikuti
 * (bila tidak, sinkronisasi per jam yang memperbaruinya dan Checklist sempat menolak username baru).
 */
class GatewayRenameController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9][a-z0-9._-]*[a-z0-9]$/']]);
        $employee = $request->user()->employee;
        abort_unless($employee, 404);

        if (Employee::where('username', $data['username'])->whereKeyNot($employee->getKey())->exists()) {
            return response()->json(['message' => 'Username sudah dipakai pegawai lain di Checklist.'], 422);
        }
        $employee->forceFill(['username' => $data['username']])->save();

        return response()->json(['username' => $employee->username]);
    }
}
