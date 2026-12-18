<?php

use App\Enums\Role;
use App\Models\Checklist;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GuestRequest;
use App\Models\IssueCategory;
use App\Models\Position;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const GW_SECRET = 'gateway-rahasia-uji-gateway-rahasia-0123';

/** Tanda tangan persis seperti gateway Portal: timestamp.METHOD.path?query.username.ip.body. */
function gateway(string $method, string $target, string $username, array $body = [], ?int $at = null, string $secret = GW_SECRET)
{
    $ts = (string) ($at ?? time());
    $raw = $body === [] ? '' : json_encode($body);
    $headers = ['X-Gateway-Timestamp' => $ts, 'X-Gateway-User' => $username, 'X-Gateway-Client-Ip' => '10.0.0.8', 'X-Gateway-Signature' => hash_hmac('sha256', implode('.', [$ts, $method, $target, mb_strtolower($username), '10.0.0.8', $raw]), $secret), 'Accept' => 'application/json'];

    return test()->call($method, $target, [], [], [], test()->transformHeadersToServerVars($headers) + ['CONTENT_TYPE' => 'application/json'], $raw);
}

beforeEach(function () {
    config(['services.portal_gateway.secret' => GW_SECRET]);
    $this->fo = Department::factory()->create(['name' => 'Front Office']);
    $this->hk = Department::factory()->create(['name' => 'Housekeeping']);
    Room::create(['number' => '1206', 'floor' => '1', 'sort' => 1]);
    $this->hkStaff = User::factory()->role(Role::Staff)->create(['employee_id' => Employee::factory()->for($this->hk)->create(['username' => 'sari.hk'])->id]);
    $this->foStaff = User::factory()->role(Role::Staff)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'budi.fo'])->id]);
});

it('answers 404 for every request that is not signed correctly', function () {
    $t = '/api/v1/gateway/badges';
    $this->getJson($t)->assertNotFound();
    gateway('GET', $t, 'sari.hk', secret: 'salah-salah-salah-salah-salah-salah-1')->assertNotFound();
    gateway('GET', $t, 'sari.hk', at: time() - 301)->assertNotFound();
    gateway('GET', $t, 'sari.hk')->assertOk();

    // Tanda tangan untuk pegawai lain tidak berlaku untuk username yang dikirim.
    $ts = (string) time();
    $this->withHeaders(['X-Gateway-Timestamp' => $ts, 'X-Gateway-User' => 'budi.fo', 'X-Gateway-Client-Ip' => '10.0.0.8', 'X-Gateway-Signature' => hash_hmac('sha256', "$ts.GET.$t.sari.hk.10.0.0.8.", GW_SECRET), 'Accept' => 'application/json'])->get($t)->assertNotFound();

    config(['services.portal_gateway.secret' => '']);
    gateway('GET', $t, 'sari.hk', secret: '')->assertNotFound();
});

it('refuses an employee without Checklist access with 403', function () {
    $t = '/api/v1/gateway/badges';
    gateway('GET', $t, 'tidak.ada')->assertForbidden();

    $this->hkStaff->forceFill(['is_active' => false])->save();
    gateway('GET', $t, 'sari.hk')->assertForbidden();
});

it('acts as the signed employee: Housekeeping sees and claims a guest request made by Front Office', function () {
    Sanctum::actingAs($this->foStaff);
    $this->postJson('/api/v1/app/permintaan', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'biasa'])->assertOk();
    $request = GuestRequest::firstOrFail();
    app('auth')->forgetGuards();

    gateway('GET', '/api/v1/gateway/permintaan', 'sari.hk')->assertOk()->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.can.claim', true);
    gateway('POST', "/api/v1/gateway/permintaan/{$request->id}/ambil", 'sari.hk')->assertOk();
    expect($request->fresh()->status)->toBe('diambil')->and($request->fresh()->claimed_by)->toBe($this->hkStaff->id);
});

it('lists only the signed employee\'s own checklists', function () {
    $position = Position::factory()->create(['department_id' => $this->hk->id]);
    $mine = makeChecklist($this->hkStaff->employee, $position, now()->toImmutable());
    makeChecklist($this->foStaff->employee, Position::factory()->create(['department_id' => $this->fo->id]), now()->toImmutable());

    gateway('GET', '/api/v1/gateway/checklists', 'sari.hk')->assertOk()->assertJsonCount(1, 'checklists')->assertJsonPath('checklists.0.id', $mine->id);
});

it('renames the signed employee in Checklist and refuses a name another employee has', function () {
    Employee::factory()->for($this->hk)->create(['username' => 'dipakai']);

    gateway('POST', '/api/v1/gateway/rename', 'sari.hk', ['username' => 'dipakai'])->assertStatus(422);
    gateway('POST', '/api/v1/gateway/rename', 'sari.hk', ['username' => 'Ab'])->assertStatus(422);
    expect($this->hkStaff->employee->fresh()->username)->toBe('sari.hk');

    gateway('POST', '/api/v1/gateway/rename', 'sari.hk', ['username' => 'sari.baru'])->assertOk()->assertJson(['username' => 'sari.baru']);
    expect($this->hkStaff->employee->fresh()->username)->toBe('sari.baru');

    // Username lama tidak lagi dikenali; yang baru dikenali.
    gateway('GET', '/api/v1/gateway/badges', 'sari.hk')->assertForbidden();
    gateway('GET', '/api/v1/gateway/badges', 'sari.baru')->assertOk();
});

it('creates a guest request through the gateway and lists the form options', function () {
    gateway('GET', '/api/v1/gateway/permintaan/form', 'budi.fo')->assertOk()->assertJsonStructure(['kinds', 'departments']);

    gateway('POST', '/api/v1/gateway/permintaan', 'budi.fo', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'biasa', 'note' => 'dua'])->assertOk();
    expect(GuestRequest::sole())->room_id->toBe(Room::first()->id)->requested_by->toBe($this->foStaff->id);

    gateway('POST', '/api/v1/gateway/permintaan', 'budi.fo', ['room' => '9999', 'kinds' => ['towel'], 'priority' => 'biasa'])->assertStatus(422)->assertJsonValidationErrors('room');
});

it('reports a room issue through the gateway and warns about an open duplicate', function () {
    $form = gateway('GET', '/api/v1/gateway/kendala/form', 'budi.fo')->assertOk()->assertJsonStructure(['rooms', 'categories', 'departments', 'locations', 'sources'])->json();
    $report = fn () => gateway('POST', '/api/v1/gateway/kendala', 'budi.fo', ['place_type' => 'room', 'room_id' => $form['rooms'][0]['id'], 'category_id' => $form['categories'][0]['id'], 'source' => $form['sources'][0]['key'], 'priority' => 'mendesak', 'description' => 'AC tidak dingin']);

    $report()->assertOk()->assertJsonStructure(['id', 'message']);
    expect(RoomIssue::count())->toBe(1);

    // Laporan kedua untuk tempat dan kategori yang sama tidak membuat kendala baru begitu saja.
    $report()->assertStatus(409)->assertJsonStructure(['message', 'duplicate' => ['id']]);
    expect(RoomIssue::count())->toBe(1);
});

it('saves extra tasks on the checklist and uploads, shows and deletes a task photo', function () {
    $position = Position::factory()->create(['department_id' => $this->hk->id]);
    Task::factory()->for($position)->count(2)->create();
    $checklist = makeChecklist($this->hkStaff->employee, $position, now()->toImmutable(), null);
    $item = $checklist->items()->firstOrFail();

    gateway('PATCH', "/api/v1/gateway/checklists/{$checklist->id}", 'sari.hk', ['extras' => [['title' => 'Bantu laundry', 'status' => 'done']]])->assertOk();
    expect($checklist->extraTasks()->pluck('title')->all())->toBe(['Bantu laundry']);

    $image = imagecreatetruecolor(20, 20);
    ob_start();
    imagejpeg($image);
    $base64 = base64_encode((string) ob_get_clean());

    $photoId = gateway('POST', "/api/v1/gateway/checklists/{$checklist->id}/items/{$item->id}/photos", 'sari.hk', ['photo' => $base64])->assertCreated()->json('photo.id');
    gateway('POST', "/api/v1/gateway/checklists/{$checklist->id}/items/{$item->id}/photos", 'sari.hk', ['photo' => base64_encode('bukan gambar')])->assertStatus(422);

    gateway('GET', "/api/v1/gateway/checklists/{$checklist->id}/photos/{$photoId}", 'sari.hk')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    // Pegawai lain tidak bisa mengubah checklist ini.
    gateway('POST', "/api/v1/gateway/checklists/{$checklist->id}/items/{$item->id}/photos", 'budi.fo', ['photo' => $base64])->assertForbidden();

    gateway('DELETE', "/api/v1/gateway/checklists/{$checklist->id}/photos/{$photoId}", 'sari.hk')->assertOk();
    expect($item->photos()->count())->toBe(0);
});

it('asks the Portal to push a new guest request and a new issue to the right employees, never the reporter', function () {
    config(['services.portal_gateway.url' => 'http://portal.test']);
    Http::fake(['portal.test/*' => Http::response(['sent' => 1])]);

    gateway('POST', '/api/v1/gateway/permintaan', 'budi.fo', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'mendesak'])->assertOk();

    Http::assertSent(function (Request $r) {
        $ts = $r->header('X-Timestamp')[0];

        return $r->url() === 'http://portal.test/api/integrations/checklist/notify'
            && hash_equals(hash_hmac('sha256', "{$ts}.POST./api/integrations/checklist/notify.".$r->body(), GW_SECRET), $r->header('X-Signature')[0])
            && $r['usernames'] === ['sari.hk']
            && str_contains($r['title'], '1206')
            && $r['data']['type'] === 'permintaan';
    });
});

it('does not call the Portal when push through the Portal is not configured', function () {
    Http::fake();

    gateway('POST', '/api/v1/gateway/permintaan', 'budi.fo', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'biasa'])->assertOk();

    Http::assertNothingSent();
});

function gwJpeg(): string
{
    $image = imagecreatetruecolor(20, 20);
    ob_start();
    imagejpeg($image);

    return base64_encode((string) ob_get_clean());
}

it('records, lists and resolves lost items through the gateway, with an optional photo', function () {
    gateway('POST', '/api/v1/gateway/tertinggal', 'budi.fo', ['room' => '1206', 'description' => 'Dompet hitam', 'stored_at' => 'Lemari FO'])->assertOk()->assertJsonStructure(['id', 'message']);
    gateway('POST', '/api/v1/gateway/tertinggal', 'budi.fo', ['location' => 'Lobby', 'description' => 'Payung', 'photo' => gwJpeg()])->assertOk();
    gateway('POST', '/api/v1/gateway/tertinggal', 'budi.fo', ['description' => 'Tanpa tempat'])->assertStatus(422)->assertJsonValidationErrors('room');
    gateway('POST', '/api/v1/gateway/tertinggal', 'budi.fo', ['room' => '1206', 'description' => 'x', 'photo' => base64_encode('bukan gambar')])->assertStatus(422)->assertJsonValidationErrors('photo');

    $items = gateway('GET', '/api/v1/gateway/tertinggal', 'budi.fo')->assertOk()->json('items');
    expect($items)->toHaveCount(2)->and(collect($items)->pluck('place')->all())->toContain('Lobby')
        ->and(collect($items)->firstWhere('description', 'Payung')['has_photo'])->toBeTrue();

    $wallet = collect($items)->firstWhere('description', 'Dompet hitam');
    gateway('POST', "/api/v1/gateway/tertinggal/{$wallet['id']}/status", 'budi.fo', ['status' => 'diambil'])->assertStatus(422)->assertJsonValidationErrors('resolution_note');
    gateway('POST', "/api/v1/gateway/tertinggal/{$wallet['id']}/status", 'budi.fo', ['status' => 'diambil', 'resolution_note' => 'Diambil Pak Made'])->assertOk();
    gateway('GET', '/api/v1/gateway/tertinggal?status=disimpan', 'budi.fo')->assertJsonCount(1, 'items');

    $withPhoto = collect($items)->firstWhere('description', 'Payung');
    gateway('GET', "/api/v1/gateway/tertinggal/{$withPhoto['id']}/foto", 'budi.fo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    gateway('GET', "/api/v1/gateway/tertinggal/{$wallet['id']}/foto", 'budi.fo')->assertNotFound();
});

it('attaches proof photos when an issue is finished or postponed from the gateway', function () {
    $category = IssueCategory::first();
    $issue = RoomIssue::create(['room_id' => Room::first()->id, 'category_id' => $category->id, 'source' => 'staff', 'description' => 'AC', 'priority' => 'biasa', 'status' => 'dikerjakan', 'reported_by' => $this->foStaff->id, 'assigned_department_id' => $this->hk->id, 'claimed_by' => $this->hkStaff->id, 'claimed_at' => now()]);

    gateway('POST', "/api/v1/gateway/kendala/{$issue->id}/status", 'sari.hk', ['status' => 'done', 'body' => 'Sudah diperbaiki', 'photos' => [gwJpeg(), gwJpeg()]])->assertOk();
    expect($issue->fresh()->status)->toBe('selesai')->and($issue->updates()->latest('id')->first()->photos()->count())->toBe(2);

    $again = RoomIssue::create(['room_id' => Room::first()->id, 'category_id' => $category->id, 'source' => 'staff', 'description' => 'Lampu', 'priority' => 'biasa', 'status' => 'dikerjakan', 'reported_by' => $this->foStaff->id, 'assigned_department_id' => $this->hk->id, 'claimed_by' => $this->hkStaff->id, 'claimed_at' => now()]);
    gateway('POST', "/api/v1/gateway/kendala/{$again->id}/status", 'sari.hk', ['status' => 'done', 'photos' => [gwJpeg(), gwJpeg(), gwJpeg(), gwJpeg()]])->assertStatus(422)->assertJsonValidationErrors('photos');
    gateway('POST', "/api/v1/gateway/kendala/{$again->id}/status", 'sari.hk', ['status' => 'done', 'photos' => ['bukan gambar']])->assertStatus(422);
    expect($again->fresh()->status)->toBe('dikerjakan');
});

it('reports an issue with photos, then finds it by search and date, and shows the history of the same room', function () {
    $form = gateway('GET', '/api/v1/gateway/kendala/form', 'budi.fo')->assertOk()->json();
    $base = ['place_type' => 'room', 'room_id' => $form['rooms'][0]['id'], 'category_id' => $form['categories'][0]['id'], 'source' => $form['sources'][0]['key'], 'priority' => 'mendesak', 'description' => 'AC bocor'];

    // Foto yang bukan gambar menggagalkan pencatatan sebelum kendala dibuat.
    gateway('POST', '/api/v1/gateway/kendala', 'budi.fo', $base + ['photos' => ['bukan gambar']])->assertStatus(422);
    expect(RoomIssue::count())->toBe(0);

    $id = gateway('POST', '/api/v1/gateway/kendala', 'budi.fo', $base + ['photos' => [gwJpeg(), gwJpeg()]])->assertOk()->json('id');
    expect(RoomIssue::find($id)->updates()->first()->photos()->count())->toBe(2);

    $first = gateway('GET', '/api/v1/gateway/kendala', 'budi.fo')->assertOk()->json('issues.0');
    expect($first['photo_count'])->toBe(2)->and($first['photo'])->not->toBeNull();
    gateway('GET', "/api/v1/gateway/kendala/{$id}/foto/{$first['photo']}", 'budi.fo')->assertOk();

    gateway('GET', '/api/v1/gateway/kendala?q=1206', 'budi.fo')->assertOk()->assertJsonCount(1, 'issues');
    gateway('GET', '/api/v1/gateway/kendala?q=bocor', 'budi.fo')->assertOk()->assertJsonCount(1, 'issues');
    gateway('GET', '/api/v1/gateway/kendala?q=zzzz', 'budi.fo')->assertOk()->assertJsonCount(0, 'issues');
    gateway('GET', '/api/v1/gateway/kendala?tanggal='.now()->toDateString(), 'budi.fo')->assertOk()->assertJsonCount(1, 'issues');
    gateway('GET', '/api/v1/gateway/kendala?tanggal=2020-01-01', 'budi.fo')->assertOk()->assertJsonCount(0, 'issues');

    $old = RoomIssue::create(['room_id' => $form['rooms'][0]['id'], 'category_id' => $form['categories'][0]['id'], 'source' => 'staff', 'description' => 'Lampu mati', 'priority' => 'biasa', 'status' => 'selesai', 'reported_by' => $this->foStaff->id]);
    $history = gateway('GET', "/api/v1/gateway/kendala/{$id}", 'budi.fo')->assertOk()->json('issue.place_history');
    expect(collect($history)->pluck('id')->all())->toBe([$old->id]);
});

it('lets an HOD see and open position checklists of their department, and keeps Staff out', function () {
    $gsa = Position::factory()->for($this->fo)->create(['name' => 'GSA']);
    Task::factory()->for($gsa)->create(['title' => 'Cek lobby']);
    $room = Position::factory()->for($this->hk)->create(['name' => 'Room Attendant']);
    Task::factory()->for($room)->create(['title' => 'Cek minibar']);
    $hod = User::factory()->role(Role::Hod)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'made.hod'])->id]);
    $hod->departments()->attach($this->fo);

    gateway('GET', '/api/v1/gateway/jabatan', 'budi.fo')->assertForbidden();

    $board = gateway('GET', '/api/v1/gateway/jabatan', 'made.hod')->assertOk()->json();
    expect($board['departments'])->toHaveCount(1)->and($board['cards'])->toHaveCount(1)
        ->and($board['cards'][0])->toMatchArray(['name' => 'GSA', 'checklist_id' => null, 'total' => 1, 'filled' => 0])
        ->and($board['can_start'])->toBeTrue();

    $id = gateway('POST', '/api/v1/gateway/jabatan/mulai', 'made.hod', ['position' => $gsa->id, 'date' => now()->toDateString()])->assertOk()->json('id');
    gateway('POST', '/api/v1/gateway/jabatan/mulai', 'made.hod', ['position' => $gsa->id, 'date' => now()->toDateString()])->assertOk()->assertJsonPath('id', $id);
    gateway('GET', '/api/v1/gateway/jabatan', 'made.hod')->assertJsonPath('cards.0.checklist_id', $id);
    gateway('GET', "/api/v1/gateway/checklists/$id", 'made.hod')->assertOk()->assertJsonPath('checklist.position', 'GSA')->assertJsonCount(1, 'checklist.items');

    // Jabatan departemen lain dan hari esok ditolak.
    gateway('POST', '/api/v1/gateway/jabatan/mulai', 'made.hod', ['position' => $room->id, 'date' => now()->toDateString()])->assertForbidden();
    gateway('POST', '/api/v1/gateway/jabatan/mulai', 'made.hod', ['position' => $gsa->id, 'date' => now()->addDay()->toDateString()])->assertStatus(422);
});

it('gives GM a summary of today with open issues and requests, and refuses Staff', function () {
    $gm = User::factory()->role(Role::Gm)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'gm.satu'])->id]);
    gateway('GET', '/api/v1/gateway/ringkasan', 'budi.fo')->assertForbidden();

    $form = gateway('GET', '/api/v1/gateway/kendala/form', 'budi.fo')->assertOk()->json();
    gateway('POST', '/api/v1/gateway/kendala', 'budi.fo', ['place_type' => 'room', 'room_id' => $form['rooms'][0]['id'], 'category_id' => $form['categories'][0]['id'], 'source' => $form['sources'][0]['key'], 'priority' => 'mendesak', 'description' => 'AC bocor'])->assertOk();
    Sanctum::actingAs($this->foStaff);
    $this->postJson('/api/v1/app/permintaan', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'biasa'])->assertOk();
    app('auth')->forgetGuards();

    $summary = gateway('GET', '/api/v1/gateway/ringkasan', 'gm.satu')->assertOk()->json();
    expect($summary['date'])->toBe(today()->toDateString())
        ->and($summary['issues'])->toMatchArray(['new' => 1, 'urgent' => 1])
        ->and($summary['requests'])->toMatchArray(['new' => 1, 'claimed' => 0])
        ->and($summary)->toHaveKeys(['checklist', 'departments', 'top_pending']);
});

it('shows GM the tasks of a department today, with the unfinished ones, but not Staff or an HOD of another department', function () {
    $gsa = Position::factory()->for($this->fo)->create(['name' => 'GSA']);
    Task::factory()->for($gsa)->create(['title' => 'Cek lobby', 'sort' => 1]);
    Task::factory()->for($gsa)->create(['title' => 'Buka kasir', 'sort' => 2]);
    $gm = User::factory()->role(Role::Gm)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'gm.dua'])->id]);
    $hod = User::factory()->role(Role::Hod)->create(['employee_id' => Employee::factory()->for($this->hk)->create(['username' => 'made.hk'])->id]);
    $hod->departments()->attach($this->hk);
    $url = "/api/v1/gateway/ringkasan/{$this->fo->id}";

    gateway('GET', $url, 'budi.fo')->assertForbidden();
    gateway('GET', $url, 'made.hk')->assertForbidden();

    // Belum dibuka: semua tugas belum diisi.
    $before = gateway('GET', $url, 'gm.dua')->assertOk()->json();
    expect($before['positions'])->toHaveCount(1)->and($before['positions'][0])->toMatchArray(['name' => 'GSA', 'started' => false, 'total' => 2, 'done' => 0])
        ->and(collect($before['positions'][0]['tasks'])->pluck('status')->all())->toBe([null, null]);

    // HOD departemen ini membuka checklist dan menyelesaikan satu tugas.
    $fo = User::factory()->role(Role::Hod)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'ketut.hod'])->id]);
    $fo->departments()->attach($this->fo);
    $id = gateway('POST', '/api/v1/gateway/jabatan/mulai', 'ketut.hod', ['position' => $gsa->id, 'date' => now()->toDateString()])->assertOk()->json('id');
    $item = Checklist::findOrFail($id)->items()->orderBy('sort')->first();
    gateway('PATCH', "/api/v1/gateway/checklists/{$id}/items/{$item->id}", 'ketut.hod', ['status' => 'done'])->assertOk();

    $after = gateway('GET', $url, 'gm.dua')->assertOk()->json();
    expect($after['positions'][0])->toMatchArray(['started' => true, 'total' => 2, 'done' => 1])
        ->and(collect($after['positions'][0]['tasks'])->pluck('status')->all())->toBe(['done', null]);
});

it('gives GM the room-issue insight (top categories, repeat rooms, heatmap) and refuses Staff and HOD', function () {
    $gm = User::factory()->role(Role::Gm)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'gm.tiga'])->id]);
    $hod = User::factory()->role(Role::Hod)->create(['employee_id' => Employee::factory()->for($this->hk)->create(['username' => 'made.hk2'])->id]);
    $hod->departments()->attach($this->hk);
    $form = gateway('GET', '/api/v1/gateway/kendala/form', 'budi.fo')->assertOk()->json();
    gateway('POST', '/api/v1/gateway/kendala', 'budi.fo', ['place_type' => 'room', 'room_id' => $form['rooms'][0]['id'], 'category_id' => $form['categories'][0]['id'], 'source' => $form['sources'][0]['key'], 'priority' => 'mendesak', 'description' => 'AC bocor'])->assertOk();

    gateway('GET', '/api/v1/gateway/wawasan/kendala', 'budi.fo')->assertForbidden();
    gateway('GET', '/api/v1/gateway/wawasan/kendala', 'made.hk2')->assertForbidden();

    $insight = gateway('GET', '/api/v1/gateway/wawasan/kendala?hari=7', 'gm.tiga')->assertOk()->json();
    expect($insight['days'])->toBe(7)->and($insight['total'])->toBe(1)->and($insight['open'])->toBe(1)
        ->and($insight['categories'][0]['count'])->toBe(1)
        ->and(collect($insight['floors'])->flatMap(fn ($f) => $f['rooms'])->firstWhere('number', '1206'))->toMatchArray(['count' => 1, 'urgent' => 1]);
    gateway('GET', '/api/v1/gateway/wawasan/kendala?hari=999', 'gm.tiga')->assertOk()->assertJsonPath('days', 30);
    gateway('GET', '/api/v1/gateway/ringkasan', 'gm.tiga')->assertOk()->assertJsonPath('analytics', true);
});

it('gives GM the Insight and guest-request reports, and refuses Staff', function () {
    $gm = User::factory()->role(Role::Gm)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'gm.empat'])->id]);
    Sanctum::actingAs($this->foStaff);
    $this->postJson('/api/v1/app/permintaan', ['room' => '1206', 'kinds' => ['towel'], 'priority' => 'biasa'])->assertOk();
    app('auth')->forgetGuards();

    foreach (['insight', 'permintaan'] as $report) {
        gateway('GET', "/api/v1/gateway/wawasan/{$report}", 'budi.fo')->assertForbidden();
    }

    $insight = gateway('GET', '/api/v1/gateway/wawasan/insight', 'gm.empat')->assertOk()->json();
    expect($insight['days'])->toBe(7)->and($insight['kpi']['requests'])->toBe(1)->and($insight['kpi']['open'])->toBe(1)
        ->and($insight['by_hour'])->toHaveCount(24)->and($insight)->toHaveKeys(['findings', 'by_staff', 'rooms']);

    $requests = gateway('GET', '/api/v1/gateway/wawasan/permintaan?hari=30', 'gm.empat')->assertOk()->json();
    expect($requests['days'])->toBe(30)->and($requests['kpi']['total'])->toBe(1)->and($requests['by_kind'][0]['count'])->toBe(1)
        ->and($requests['waiting'])->toHaveCount(1)->and($requests['waiting'][0]['room'])->toBe('1206');
});

it('gives GM the Problems and Monthly reports from checklist data, and refuses Staff', function () {
    $gsa = Position::factory()->for($this->fo)->create(['name' => 'GSA']);
    Task::factory()->for($gsa)->create(['title' => 'Cek lobby', 'sort' => 1]);
    $gm = User::factory()->role(Role::Gm)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'gm.lima'])->id]);
    $hod = User::factory()->role(Role::Hod)->create(['employee_id' => Employee::factory()->for($this->fo)->create(['username' => 'ketut.fo'])->id]);
    $hod->departments()->attach($this->fo);
    foreach (['masalah', 'bulanan'] as $report) {
        gateway('GET', "/api/v1/gateway/wawasan/{$report}", 'budi.fo')->assertForbidden();
    }

    $id = gateway('POST', '/api/v1/gateway/jabatan/mulai', 'ketut.fo', ['position' => $gsa->id, 'date' => now()->toDateString()])->assertOk()->json('id');
    $item = Checklist::findOrFail($id)->items()->first();
    gateway('PATCH', "/api/v1/gateway/checklists/{$id}/items/{$item->id}", 'ketut.fo', ['status' => 'pending', 'note' => 'Kunci hilang'])->assertOk();

    $problems = gateway('GET', '/api/v1/gateway/wawasan/masalah', 'gm.lima')->assertOk()->json();
    expect($problems['ranked'][0])->toMatchArray(['title' => 'Cek lobby', 'pending' => 1])
        ->and($problems['reasons'][0]['note'])->toBe('Kunci hilang')
        ->and($problems['heatmap']['labels'])->toHaveCount(7)->and($problems)->toHaveKeys(['chronic', 'streak', 'count']);

    DB::table('report_snapshots')->insert(['date' => now()->subMonth()->startOfMonth()->toDateString(), 'department_id' => $this->fo->id, 'position_name' => 'GSA', 'checklists' => 20, 'items' => 100, 'done' => 80, 'ongoing' => 5, 'pending' => 10, 'blank' => 5, 'created_at' => now(), 'updated_at' => now()]);
    $monthly = gateway('GET', '/api/v1/gateway/wawasan/bulanan', 'gm.lima')->assertOk()->json();
    expect($monthly['months'][0])->toMatchArray(['month' => now()->subMonth()->format('Y-m'), 'score' => 80])
        ->and($monthly['month'])->toBe($monthly['months'][0]['month'])->and($monthly['departments'][0])->toMatchArray(['name' => $this->fo->name, 'score' => 80]);
});
