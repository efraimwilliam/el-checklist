<?php

use App\Enums\Role;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppReview;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config(['services.aizen.url' => 'https://aizen.test', 'services.aizen.token' => 'rahasia-uji-0123456789abcdef', 'services.aizen.sync_from' => '2026-11-01']);
});

function waMsg(string $id, string $body, array $extra = []): WhatsAppMessage
{
    return WhatsAppMessage::create($extra + ['group_id' => 'g@g.us', 'message_id' => $id, 'date' => '2026-12-06', 'sent_at' => Carbon::parse('2026-12-06 10:00', 'Asia/Makassar'), 'sender' => 'Adi', 'body' => $body]);
}

it('queues only recorded messages and records one-tap verdicts', function () {
    $a = waMsg('A', 'Silend moldy 1213', ['kind' => 'issue', 'summary' => 'Dinding & cat', 'room' => '1213']);
    $b = waMsg('B', '2238 setup EB', ['kind' => 'request', 'summary' => 'Extra bed']);
    waMsg('C', 'Terima kasih pak', ['category' => 'chat']);
    waMsg('I', '[image received]', ['category' => 'chat']);

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Silend moldy 1213')->assertSee('2238 setup EB')
        ->assertDontSee('Terima kasih pak')->assertDontSee('[image received]');

    $this->post(route('laporan.whatsapp.review', $a), ['verdict' => 'benar'])->assertRedirect();
    $this->post(route('laporan.whatsapp.review', $b), ['verdict' => 'salah_jenis'])->assertRedirect();
    $this->post(route('laporan.whatsapp.review', $a), ['verdict' => 'benar'])->assertRedirect(); // ulang = ditimpa, bukan ganda

    expect(WhatsAppReview::count())->toBe(2)
        ->and(WhatsAppReview::firstWhere('whatsapp_message_id', $a->id))->is_correct->toBeTrue()->system_label->toBe('kendala')
        ->and(WhatsAppReview::firstWhere('whatsapp_message_id', $b->id))->is_correct->toBeFalse()->correct_label->toBe('salah_jenis');

    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('50%')->assertSee('Yang salah dibaca')->assertSee('Semua catatan dari grup sudah diperiksa');
    $this->post(route('laporan.whatsapp.review', $a), ['verdict' => 'lain'])->assertSessionHasErrors('verdict');

    // Halaman mengirim lewat fetch: jawaban JSON, tanpa redirect.
    $c = waMsg('D', '1209 lampu mati', ['kind' => 'issue']);
    $this->postJson(route('laporan.whatsapp.review', $c), ['verdict' => 'benar'])->assertOk()->assertJson(['ok' => true, 'verdict' => 'benar']);
});

it('does not let a GM review', function () {
    $m = waMsg('A', 'Wall moldy 1208', ['kind' => 'issue']);
    loggedIn(userWithRole(Role::Gm));
    $this->post(route('laporan.whatsapp.review', $m), ['verdict' => 'benar'])->assertNotFound();
    expect(WhatsAppReview::count())->toBe(0);
});

it('"Bukan tugas" deletes the official record and counts as a wrong reading', function () {
    $room = Room::create(['number' => '1208', 'sort' => 1]);
    $m = waMsg('A', 'Wall moldy 1208', ['kind' => 'issue', 'room' => '1208']);
    (new RoomIssue)->forceFill(['room_id' => $room->id, 'category_id' => IssueCategory::firstOrCreate(['name' => 'Lainnya'], ['sort' => 99])->id, 'description' => 'Wall moldy 1208',
        'status' => 'baru', 'source' => 'whatsapp', 'source_ref' => sha1('g@g.us|A'), 'priority' => 'biasa'])->save();
    loggedIn(userWithRole(Role::Admin));
    $this->post(route('laporan.whatsapp.review', $m), ['verdict' => 'bukan_tugas'])->assertRedirect();
    expect(RoomIssue::count())->toBe(0)
        ->and(WhatsAppReview::first())->system_label->toBe('kendala')->correct_label->toBe('bukan_tugas')->is_correct->toBeFalse()
        ->and($m->fresh())->category->toBe('dismissed');
});

it('treats Aizen media placeholders as chat, not unread', function () {
    expect(\App\Reports\WhatsAppClassifier::classify('[image received]', null, false))->toBe('chat')
        ->and(\App\Reports\WhatsAppClassifier::classify('[media]', null, false))->toBe('chat');
});

it('shows the accuracy page as a submenu of Grup WhatsApp', function () {
    loggedIn(userWithRole(Role::Admin));
    $this->get(route('laporan.whatsapp'))->assertOk()->assertSee('Rekap grup')->assertSee(route('laporan.whatsapp.accuracy'));
});

it('lists dictionary words that appear in wrongly read messages, admin can delete them', function () {
    \App\Models\QuickTerm::query()->delete();
    $term = \App\Models\QuickTerm::create(['group' => 'issue', 'target' => (string) IssueCategory::firstOrCreate(['name' => 'Perabot'])->id, 'term' => 'rusak']);
    $bad = waMsg('W1', 'kamar 1213 sudah rusak parah katanya', ['kind' => 'issue']);
    $good = waMsg('W2', 'AC 1214 rusak', ['kind' => 'issue']);
    WhatsAppReview::create(['whatsapp_message_id' => $bad->id, 'system_label' => 'kendala', 'correct_label' => 'salah_jenis', 'is_correct' => false]);
    WhatsAppReview::create(['whatsapp_message_id' => $good->id, 'system_label' => 'kendala', 'correct_label' => 'benar', 'is_correct' => true]);

    loggedIn(userWithRole(Role::Admin));
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Kata yang sering ada di pesan salah')->assertSee('rusak')->assertSee(route('admin.quick-terms.destroy', $term));

    $this->delete(route('admin.quick-terms.destroy', $term))->assertRedirect();
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertDontSee('Kata yang sering ada di pesan salah');
});

it('hides the delete button from HR on the dictionary words card', function () {
    \App\Models\QuickTerm::query()->delete();
    \App\Models\QuickTerm::create(['group' => 'issue', 'target' => (string) IssueCategory::firstOrCreate(['name' => 'Perabot'])->id, 'term' => 'rusak']);
    $bad = waMsg('W1', 'sudah rusak', ['kind' => 'issue']);
    WhatsAppReview::create(['whatsapp_message_id' => $bad->id, 'system_label' => 'kendala', 'correct_label' => 'salah_jenis', 'is_correct' => false]);

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Kata yang sering ada di pesan salah')->assertDontSee('Hapus dari kamus');
});
