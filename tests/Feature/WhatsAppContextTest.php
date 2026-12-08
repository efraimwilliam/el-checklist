<?php

use App\Enums\Role;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use App\Reports\WhatsAppRecap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.aizen.url' => 'https://aizen.test', 'services.aizen.token' => 'rahasia-uji-0123456789abcdef']);
    foreach (['2217', '1203'] as $i => $number) {
        Room::create(['number' => $number, 'sort' => $i]);
    }
    IssueCategory::firstOrCreate(['name' => 'AC'], ['sort' => 50]);
    Http::preventStrayRequests();
});

/** Satu hari grup: check-out, kendala AC, balasan, info kamar lain, reaksi, lalu barang tertinggal di kamar yang sama. */
function seedContextDay(): void
{
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $m = fn (string $time, string $id, string $name, string $text, ?string $q = null) => array_filter(['t' => $at($time), 'n' => $name, 'i' => $id, 'q' => $q, 'm' => $text]);
    app(WhatsAppRecap::class)->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        $m('09:30:00', 'K1', 'FO', '2217 co *skma cek 1 kunci dkmr'),
        $m('10:00:00', 'K2', 'FO', '2217 AC nya tidak dingin <b>tamu</b>'),
        $m('10:05:00', 'K3', 'Budi', 'copy', 'K2'),
        $m('10:10:00', 'K4', 'FO', '1203 arrival VIP jam 2'),
        $m('10:11:00', 'K5', 'Budi', '[Reaction: 👍 to K2]'),
        $m('11:00:00', 'K6', 'HK', 'Tertinggal 2217 dompet hitam'),
        $m('23:00:00', 'K7', 'FO', '2217 pesan jauh di malam hari'),
    ]]]);
    app(WhatsAppRecap::class)->process('2026-11-29');
}

it('shows the room conversation in the side panel endpoint: nearby messages, replies, no other rooms, no reactions, escaped', function () {
    seedContextDay();
    loggedIn(userWithRole(Role::Hr));
    $task = WhatsAppMessage::where('message_id', 'K2')->firstOrFail();

    $html = $this->get(route('laporan.whatsapp.context', $task))->assertOk()
        ->assertSee('2217 co *skma cek 1 kunci dkmr')->assertSee('copy')->assertSee('Tertinggal 2217 dompet hitam')
        ->assertDontSee('1203 arrival')->assertDontSee('Reaction')
        ->assertDontSee('<b>tamu</b>', false)->assertSee('&lt;b&gt;tamu&lt;/b&gt;', false)
        ->assertDontSee('pesan jauh di malam hari'); // di luar rentang 3 jam sesudah pesan
    expect($html)->not->toBeNull();
});

it('keeps the room conversation away from Staff', function () {
    seedContextDay();
    loggedIn(userWithRole(Role::Staff));
    $this->get(route('laporan.whatsapp.context', WhatsAppMessage::where('message_id', 'K2')->firstOrFail()))->assertForbidden();
});

it('adds the WhatsApp conversation to a WhatsApp issue page for managers', function () {
    seedContextDay();
    $issue = RoomIssue::firstOrFail();
    loggedIn(userWithRole(Role::Hr));
    $this->get(route('kamar.issues.show', $issue))->assertOk()
        ->assertSee('Percakapan di grup WhatsApp')->assertSee('2217 co *skma cek 1 kunci dkmr')->assertDontSee('1203 arrival');
});

it('serves the issue side panel with summary and the group conversation, and refuses people who cannot view the issue', function () {
    seedContextDay();
    $issue = RoomIssue::firstOrFail();
    loggedIn(userWithRole(Role::Hr));
    $this->get(route('kamar.issues.panel', $issue))->assertOk()
        ->assertSee('Kamar 2217')->assertSee('Percakapan di grup tentang kamar 2217')->assertSee('Balasan ke kendala')->assertSee('membalas FO:')->assertSee('2217 co *skma cek 1 kunci dkmr');
});

it('refuses the issue side panel to a user who cannot see the issue', function () {
    seedContextDay();
    $issue = RoomIssue::firstOrFail();
    loggedIn(userWithRole(Role::Staff));
    $this->get(route('kamar.issues.panel', $issue))->assertForbidden();
});

it('lets HR finish an unclaimed issue from the side panel and shows who finished it', function () {
    seedContextDay();
    $issue = RoomIssue::firstOrFail();
    $issue->update(['claimed_by' => null, 'claimed_at' => null, 'status' => RoomIssue::STATUS_NEW, 'completed_at' => null, 'completed_by' => null, 'completer_name' => null]);

    $hr = userWithRole(Role::Hr);
    loggedIn($hr);
    $this->get(route('kamar.issues.panel', $issue))->assertSee('Selesaikan');
    $this->post(route('kamar.issues.finish', $issue), ['body' => 'Sudah dicek'])->assertRedirect();
    expect($issue->fresh()->isDone())->toBeTrue()->and($issue->fresh()->completed_by)->toBe($hr->id);
    $this->get(route('kamar.issues.panel', $issue))->assertSee('Diselesaikan oleh')->assertDontSee('Selesaikan</button>', false);
});

it('refuses finishing an issue from the side panel to Staff', function () {
    seedContextDay();
    loggedIn(userWithRole(Role::Staff));
    $this->post(route('kamar.issues.finish', RoomIssue::firstOrFail()))->assertForbidden();
});
