<?php

namespace App\Http\Controllers\Api;

use App\Checklists\ChecklistPhotoService;
use App\Checklists\ChecklistService;
use App\Http\Controllers\Controller;
use App\Models\Checklist;
use App\Models\ChecklistItem;
use App\Support\Base64Photo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Foto bukti tugas dari aplikasi HP lewat gateway Portal. Foto dikirim base64 di JSON (badan multipart tidak bisa ditandatangani
 * gateway); selebihnya sama dengan ChecklistPhotoController: izin, batas jumlah foto, dan pengodean ulang lewat ChecklistPhotoService.
 */
class GatewayPhotoController extends Controller
{
    public function __construct(private ChecklistPhotoService $photos, private ChecklistService $checklists) {}

    public function store(Request $request, Checklist $checklist, ChecklistItem $item): JsonResponse
    {
        Gate::authorize('update', $checklist);
        $data = $request->validate(['photo' => ['required', 'string']]);

        $file = Base64Photo::toUpload($data['photo']);
        try {
            $photo = $this->photos->store($item, $file, $request->user());
        } finally {
            @unlink($file->getRealPath());
        }
        $checklist->touch();

        return response()->json(['ok' => true, 'photo' => ['id' => $photo->id], 'progress' => $this->checklists->progress($checklist)], 201);
    }
}
