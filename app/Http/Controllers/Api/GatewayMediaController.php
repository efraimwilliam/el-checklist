<?php

namespace App\Http\Controllers\Api;

use App\Chat\ChatPoster;
use App\Http\Controllers\Controller;
use App\Http\Controllers\LostItemController;
use App\Http\Controllers\RoomIssueController;
use App\Models\RoomIssue;
use App\Rooms\RoomIssuePhotoService;
use App\Support\Base64Photo;
use App\Support\PhotoReencoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Foto untuk Barang Tertinggal dan pembaruan kendala dari aplikasi HP lewat gateway Portal: foto base64 di JSON diubah jadi berkas
 * unggahan, lalu controller web yang sama bekerja seperti biasa (validasi, izin, pengolahan ulang foto).
 */
class GatewayMediaController extends Controller
{
    public function storeLost(Request $request, LostItemController $lost, ChatPoster $poster): JsonResponse
    {
        if (is_string($photo = $request->input('photo')) && $photo !== '') {
            $request->json()->remove('photo');
            $request->files->set('photo', Base64Photo::toUpload($photo));
        }

        return $lost->store($request, $poster);
    }

    /** Status kendala dengan foto bukti (maks. 3): "photos" berisi daftar base64. */
    public function progress(Request $request, RoomIssue $issue, RoomIssueController $issues): JsonResponse
    {
        $photos = $request->input('photos');
        if (is_array($photos)) {
            $request->json()->remove('photos');
            $request->files->set('photos', array_map(fn ($b64) => Base64Photo::toUpload((string) $b64, 'photos'), array_slice(array_values($photos), 0, 10)));
        }

        return $issues->progress($request, $issue);
    }

    /**
     * Catat kendala dengan foto laporan (maks. 3): "photos" berisi daftar base64. Foto diperiksa lebih dulu (yang bukan gambar menggagalkan
     * pencatatan); setelah kendala (atau laporan tambahan ke kendala lama) tercatat, foto menempel pada satu catatan riwayat "Foto laporan".
     */
    public function storeIssue(Request $request, RoomIssueController $issues, ChatPoster $poster, RoomIssuePhotoService $photoService): JsonResponse
    {
        $files = array_map(
            fn ($b64) => Base64Photo::toUpload((string) $b64, 'photos'),
            array_slice(array_values((array) $request->input('photos', [])), 0, RoomIssuePhotoService::MAX_PER_UPDATE),
        );
        foreach ($files as $file) {
            PhotoReencoder::jpeg($file, 'photos');
        }
        $request->json()->remove('photos');

        $response = $issues->store($request, $poster);
        $id = $response instanceof JsonResponse && $response->getStatusCode() === 200 ? ($response->getData(true)['id'] ?? null) : null;
        if ($id && $files !== [] && $issue = RoomIssue::find($id)) {
            $user = $request->user();
            $update = $issue->updates()->create(['user_id' => $user->id, 'department_id' => $user->checklistDepartmentId(), 'body' => __('Foto laporan.'), 'kind' => 'laporan']);
            foreach ($files as $file) {
                $photoService->store($update, $file, $user);
            }
        }

        return $response;
    }
}
