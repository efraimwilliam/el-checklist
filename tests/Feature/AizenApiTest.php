<?php

use App\Enums\ChecklistStatus;
use App\Enums\ItemStatus;
use App\Models\Checklist;
use App\Models\ChecklistItem;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GuestRequest;
use App\Models\IssueCategory;
use App\Models\LostItem;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\User;

const AIZEN_CL_SECRET = 'aizen-rahasia-uji-aizen-rahasia-uji-0123';

/** Tanda tangan persis seperti klien AIZEN: timestamp.METHOD.path?query.body (GET tanpa badan). */
function aizenCl(string $target, ?int $at = null, string $secret = AIZEN_CL_SECRET)
{
    $ts = (string) ($at ?? time());

    return test()->withHeaders(['X-Timestamp' => $ts, 'X-Signature' => hash_hmac('sha256', $ts.'.GET.'.$target.'.', $secret), 'Accept' => 'application/json'])->get($target);
}

beforeEach(function () {
    config(['services.aizen.secret' => AIZEN_CL_SECRET]);
    $this->travelTo('2026-12-03 15:00:00');
    $this->hk = Department::factory()->create(['name' => 'Housekeeping', 'code' => 'HK']);
    $this->fo = Department::factory()->create(['name' => 'Front Office', 'code' => 'FO']);
    $this->budi = User::factory()->create(['employee_id' => Employee::factory()->for($this->hk)->create(['name' => 'Budi HK'])->id]);
    $this->room = Room::create(['number' => '1206', 'floor' => '1', 'sort' => 1]);
    $this->ac = IssueCategory::create(['name' => 'AC uji', 'department_id' => $this->hk->id, 'sort' => 99]);
});

it('answers 404 for every request that is not signed correctly', function () {
    $t = '/api/v1/aizen/terbuka';
    $this->withHeaders(['Accept' => 'application/json'])->get($t)->assertNotFound();
    aizenCl($t, secret: 'salah-salah-salah-salah-salah-salah-1')->assertNotFound();
    aizenCl($t, time() - 301)->assertNotFound();
    aizenCl($t)->assertOk();

    config(['services.aizen.secret' => '']);
    aizenCl($t, secret: '')->assertNotFound();
});

it('lists read-only capabilities in the catalog', function () {
    $r = aizenCl('/api/v1/aizen/katalog')->assertOk()->json();

    expect($r['app'])->toBe('checklist')
        ->and(array_column($r['kemampuan'], 'kode'))->toBe(['ringkasan', 'terbuka', 'checklist', 'kamar', 'tertinggal'])
        ->and(array_unique(array_column($r['kemampuan'], 'jenis')))->toBe(['baca']);
});

it('lists open requests and issues without free-text descriptions', function () {
    GuestRequest::create(['room_id' => $this->room->id, 'kind' => 'mineral_water', 'quantity' => 2, 'priority' => 'mendesak', 'status' => 'baru', 'note' => 'tamu Pak Rahasia', 'source' => 'web', 'requested_by' => $this->budi->id]);
    GuestRequest::create(['room_id' => $this->room->id, 'kind' => 'towel', 'status' => 'selesai', 'source' => 'web', 'requested_by' => $this->budi->id]);
    RoomIssue::create(['room_id' => $this->room->id, 'category_id' => $this->ac->id, 'source' => 'staff', 'description' => 'AC bocor kamar Ibu Rahasia', 'priority' => 'biasa',
        'status' => 'dikerjakan', 'claimed_by' => $this->budi->id, 'claimed_at' => now(), 'reported_by' => $this->budi->id]);

    $r = aizenCl('/api/v1/aizen/terbuka')->assertOk()->json();

    expect($r['jumlah'])->toBe(['permintaan' => 1, 'kendala' => 1])
        ->and($r['permintaan'][0])->toMatchArray(['tempat' => 'Kamar 1206', 'jenis' => '2× Air mineral', 'status' => 'baru', 'mendesak' => true, 'pengambil' => null])
        ->and($r['kendala'][0])->toMatchArray(['tempat' => 'Kamar 1206', 'jenis' => 'AC uji', 'status' => 'dikerjakan', 'pengambil' => 'Budi HK']);
    expect(json_encode($r))->not->toContain('Rahasia')->not->toContain('description')->not->toContain('note');
});

it('summarizes a day with response times', function () {
    $mk = function (string $at, ?string $claim, ?string $done, string $status) {
        $r = GuestRequest::create(['room_id' => $this->room->id, 'kind' => 'towel', 'status' => $status, 'source' => 'web', 'requested_by' => $this->budi->id,
            'claimed_by' => $claim ? $this->budi->id : null, 'claimed_at' => $claim, 'completed_by' => $done ? $this->budi->id : null, 'completed_at' => $done]);
        GuestRequest::whereKey($r->id)->update(['created_at' => $at, 'updated_at' => $at]);
    };
    $mk('2026-12-03 09:00:00', '2026-12-03 09:10:00', '2026-12-03 09:30:00', 'selesai');
    $mk('2026-12-03 10:00:00', '2026-12-03 10:20:00', null, 'diambil');
    $mk('2026-12-02 10:00:00', null, null, 'baru'); // kemarin: tidak masuk angka hari ini, tetap terbuka
    RoomIssue::create(['room_id' => $this->room->id, 'category_id' => $this->ac->id, 'source' => 'staff', 'description' => 'x', 'priority' => 'biasa', 'status' => 'baru', 'reported_by' => $this->budi->id]);

    $r = aizenCl('/api/v1/aizen/ringkasan?tanggal=2026-12-03')->assertOk()->json();

    expect($r['permintaan'])->toBe(['dicatat' => 2, 'selesai' => 1, 'menit_sampai_diambil' => 15, 'menit_sampai_selesai' => 30])
        ->and($r['kendala'])->toMatchArray(['dicatat' => 1, 'baru' => 1, 'dikerjakan' => 0, 'tertunda' => 0, 'selesai' => 0])
        ->and($r['terbuka_sekarang'])->toBe(['permintaan' => 2, 'kendala' => 1]);
    expect(aizenCl('/api/v1/aizen/ringkasan')->json('tanggal'))->toBe('2026-12-03');
    aizenCl('/api/v1/aizen/ringkasan?tanggal=03-12-2026')->assertStatus(422);
});

it('reports checklist progress per department', function () {
    $mk = function (Department $d, string $name, array $statuses, ChecklistStatus $st = ChecklistStatus::Saved) {
        $c = Checklist::create(['employee_id' => Employee::factory()->for($d)->create(['name' => $name])->id, 'department_id' => $d->id, 'position_name' => 'Room Attendant', 'date' => '2026-12-03', 'status' => $st]);
        foreach ($statuses as $i => $s) {
            ChecklistItem::create(['checklist_id' => $c->id, 'title' => "T$i", 'sort' => $i, 'status' => $s]);
        }
    };
    $mk($this->hk, 'Ayu', [ItemStatus::Done, ItemStatus::Done, ItemStatus::Pending, null], ChecklistStatus::HodReviewed);
    $mk($this->hk, 'Citra', [ItemStatus::Done, ItemStatus::Ongoing]);
    $mk($this->fo, 'Dewi', [ItemStatus::Done]);

    $r = aizenCl('/api/v1/aizen/checklist?tanggal=2026-12-03')->assertOk()->json();
    expect($r['jumlah_checklist'])->toBe(3)->and(array_keys($r['departemen']))->toBe(['Front Office', 'Housekeeping']);
    $hk = $r['departemen']['Housekeeping'];
    expect($hk)->toMatchArray(['checklist' => 2, 'skor_rata' => 50, 'done' => 3, 'ongoing' => 1, 'pending' => 1, 'belum_diisi' => 1, 'direview_hod' => 1, 'direview_gm_hr' => 0])
        ->and($hk['dengan_pending'])->toBe([['nama' => 'Ayu', 'jabatan' => 'Room Attendant', 'pending' => 1]]);

    $only = aizenCl('/api/v1/aizen/checklist?tanggal=2026-12-03&departemen=hk')->json();
    expect(array_keys($only['departemen']))->toBe(['Housekeeping'])->and($only['jumlah_checklist'])->toBe(2);
    expect(aizenCl('/api/v1/aizen/checklist?tanggal=2026-12-04')->json('jumlah_checklist'))->toBe(0);
});

it('shows one room\'s last 7 days and tells when the room does not exist', function () {
    $recent = RoomIssue::create(['room_id' => $this->room->id, 'category_id' => $this->ac->id, 'source' => 'staff', 'description' => 'rahasia deskripsi', 'priority' => 'biasa', 'status' => 'baru', 'reported_by' => $this->budi->id]);
    $old = RoomIssue::create(['room_id' => $this->room->id, 'category_id' => $this->ac->id, 'source' => 'staff', 'description' => 'lama', 'priority' => 'biasa', 'status' => 'selesai', 'reported_by' => $this->budi->id]);
    RoomIssue::whereKey($recent->id)->update(['created_at' => '2026-12-01 08:00:00']);
    RoomIssue::whereKey($old->id)->update(['created_at' => '2026-11-20 08:00:00']);
    GuestRequest::create(['room_id' => $this->room->id, 'kind' => 'towel', 'status' => 'baru', 'source' => 'web', 'requested_by' => $this->budi->id]);

    $r = aizenCl('/api/v1/aizen/kamar?cari=1206')->assertOk()->json();
    expect($r['ditemukan'])->toBeTrue()->and($r['kendala'])->toHaveCount(1)->and($r['kendala'][0]['jenis'])->toBe('AC uji')->and($r['permintaan'])->toHaveCount(1);
    expect(json_encode($r))->not->toContain('rahasia');
    expect(aizenCl('/api/v1/aizen/kamar?cari=9999')->json())->toMatchArray(['ditemukan' => false, 'kendala' => [], 'permintaan' => []]);
    aizenCl('/api/v1/aizen/kamar')->assertStatus(422);
});

it('lists stored lost items', function () {
    LostItem::create(['room_id' => $this->room->id, 'description' => 'Dompet hitam', 'status' => LostItem::STATUS_STORED, 'found_by' => $this->budi->id, 'found_at' => '2026-12-01 10:00:00', 'source' => 'web']);
    LostItem::create(['room_id' => $this->room->id, 'description' => 'Sudah diambil', 'status' => 'diambil', 'found_by' => $this->budi->id, 'found_at' => '2026-12-01 10:00:00', 'source' => 'web']);

    $r = aizenCl('/api/v1/aizen/tertinggal')->assertOk()->json();

    expect($r['jumlah'])->toBe(1)->and($r['barang'][0])->toBe(['tempat' => 'Kamar 1206', 'barang' => 'Dompet hitam', 'hari_disimpan' => 2]);
});
