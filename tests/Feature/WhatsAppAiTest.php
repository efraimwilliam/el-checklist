<?php

use App\Enums\Role;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use App\Reports\WhatsAppAi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.aizen.url' => 'https://aizen.test', 'services.aizen.token' => 'rahasia-uji-0123456789abcdef', 'services.aizen.sync_from' => '2026-11-01', 'services.aizen.ai' => true]);
});

function aiMsg(string $id, string $body, array $extra = []): WhatsAppMessage
{
    return WhatsAppMessage::create($extra + ['group_id' => 'g@g.us', 'message_id' => $id, 'date' => '2026-12-06', 'sent_at' => Carbon::parse('2026-12-06 10:00', 'Asia/Makassar'), 'sender' => 'Adi', 'body' => $body, 'category' => 'unknown']);
}

it('asks Aizen once for unsure messages, sends the parent text, and stores only suggestions', function () {
    $parent = aiMsg('P', 'Tolong cek 2137', ['category' => 'chat']);
    $a = aiMsg('A', 'Di bantu mulai menghitam 2137', ['reply_to' => 'P']);
    aiMsg('K', 'Kendala dari kamus', ['kind' => 'issue']); // sudah terbaca aturan: tidak ditanyakan
    Http::fake(['aizen.test/api/ekspor/pilah' => Http::response(['hasil' => [
        ['id' => $a->id, 'jenis' => 'kendala', 'kategori_kendala' => 'Dinding & cat', 'kamar' => '2137', 'yakin' => 0.8, 'alasan' => 'menghitam = jamur'],
        ['id' => 999999, 'jenis' => 'kendala'], // id mengarang: dibuang
    ]])]);

    expect(app(WhatsAppAi::class)->run())->toBe(1);
    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer rahasia-uji-0123456789abcdef') && count($r['pesan']) === 1 && $r['pesan'][0]['induk'] === 'Tolong cek 2137');
    expect($a->fresh())->ai_kind->toBe('kendala')->ai_room->toBe('2137')->ai_category->toBe('Dinding & cat')->ai_confidence->toBe(0.8)->ai_verdict->toBeNull()->kind->toBeNull()
        ->and(RoomIssue::count())->toBe(0);

    app(WhatsAppAi::class)->run(); // satu pesan dinilai sekali
    Http::assertSentCount(1);
});

it('leaves messages untouched when Aizen is down, answers badly, or AI is off', function () {
    $a = aiMsg('A', 'Toilet ngeblok');
    Http::fake(['aizen.test/api/ekspor/pilah' => Http::response('', 503)]);
    expect(app(WhatsAppAi::class)->run())->toBe(0)->and($a->fresh()->ai_at)->toBeNull();

    Http::fake(['aizen.test/api/ekspor/pilah' => Http::response(['hasil' => [['id' => $a->id, 'jenis' => 'ngawur']]])]);
    expect(app(WhatsAppAi::class)->run())->toBe(0)->and($a->fresh()->ai_at)->toBeNull();

    config(['services.aizen.ai' => false]);
    Http::fake();
    expect(app(WhatsAppAi::class)->run())->toBe(0);
    Http::assertNothingSent();
});

it('records a Kendala only after a human says Benar and the room is known', function () {
    $room = Room::create(['number' => '2137', 'sort' => 1]);
    $cat = IssueCategory::firstOrCreate(['name' => 'Dinding & cat'], ['sort' => 1]);
    $a = aiMsg('A', 'Di bantu mulai menghitam 2137', ['ai_kind' => 'kendala', 'ai_category' => 'Dinding & cat', 'ai_room' => '2137', 'ai_confidence' => 0.8, 'ai_at' => now()]);
    $noRoom = aiMsg('B', 'Team eng toilet kitchen ngeblok', ['ai_kind' => 'kendala', 'ai_confidence' => 0.9, 'ai_at' => now()]);
    $wrong = aiMsg('C', 'Bantu follow up', ['ai_kind' => 'kendala', 'ai_room' => '2137', 'ai_confidence' => 0.6, 'ai_at' => now()]);

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Usulan AI')->assertSee('menghitam 2137')->assertSee('Dinding &amp; cat', false);

    $this->postJson(route('laporan.whatsapp.ai-review', $a), ['verdict' => 'benar'])->assertOk();
    $this->post(route('laporan.whatsapp.ai-review', $noRoom), ['verdict' => 'benar'])->assertRedirect();
    $this->post(route('laporan.whatsapp.ai-review', $wrong), ['verdict' => 'salah'])->assertRedirect();

    $issue = RoomIssue::sole();
    expect($issue)->room_id->toBe($room->id)->category_id->toBe($cat->id)->source->toBe('whatsapp')
        ->and($a->fresh())->kind->toBe('issue')->ai_verdict->toBe('benar')
        ->and($noRoom->fresh())->kind->toBeNull()->ai_verdict->toBe('benar')
        ->and($wrong->fresh())->kind->toBeNull()->ai_verdict->toBe('salah');

    $this->post(route('laporan.whatsapp.ai-review', $a), ['verdict' => 'benar'])->assertNotFound(); // sudah dinilai
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Akurasi AI: 67%');
    app(\App\Reports\WhatsAppRecap::class)->process('2026-12-06'); // tarik ulang tidak menggandakan
    expect(RoomIssue::count())->toBe(1);
});

it('does not let a GM rate AI suggestions', function () {
    $a = aiMsg('A', 'AC bocor 1101', ['ai_kind' => 'kendala', 'ai_room' => '1101', 'ai_at' => now()]);
    loggedIn(userWithRole(Role::Gm));
    $this->post(route('laporan.whatsapp.ai-review', $a), ['verdict' => 'benar'])->assertNotFound();
    expect($a->fresh()->ai_verdict)->toBeNull();
});
