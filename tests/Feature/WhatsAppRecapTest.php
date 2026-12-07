<?php

use App\Enums\Role;
use App\Models\GuestRequest;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const AIZEN_TOKEN = 'rahasia-uji-0123456789abcdef';

beforeEach(function () {
    config(['services.aizen.url' => 'https://aizen.test', 'services.aizen.token' => AIZEN_TOKEN]);
    foreach (['1206', '1109', '2217', '1203'] as $i => $number) {
        Room::create(['number' => $number, 'sort' => $i]);
    }
    IssueCategory::firstOrCreate(['name' => 'AC'], ['sort' => 50]);
    Http::preventStrayRequests();
});

/** Contoh log grup seperti yang dikirim Aizen (pesan asli grup Room Division). */
function aizenDay(): array
{
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $m = fn (string $time, string $id, string $name, string $text, ?string $q = null) => array_filter(['t' => $at($time), 'n' => $name, 'p' => '62811000', 'i' => $id, 'q' => $q, 'm' => $text]);

    return ['tanggal' => '2026-11-29', 'zona' => 'Asia/Makassar', 'grup' => [[
        'id' => '1203abc@g.us', 'label' => 'Room Division', 'messages' => [
            $m('08:00:00', 'A1', 'Eka FO', '1206 req 2 mineral water *eka'),
            $m('08:05:00', 'A2', 'Budi', 'copy', 'A1'),
            $m('08:20:00', 'A3', 'Budi', 'done pak', 'A1'),
            $m('09:00:00', 'B1', 'Sari', '1109 request 4 mw'),
            $m('09:10:00', 'B2', 'Komang', '1109 done *komang'),
            $m('10:00:00', 'C1', 'Eka FO', '2217 AC nya tidak dingin, tamu menunggu di kamar'),
            $m('10:02:00', 'D1', 'Eka FO', 'Arrival on 02/11/2026 : 6 Nights'),
            $m('10:03:00', 'D2', 'Budi', 'copy', 'D1'),
            $m('11:00:00', 'E1', 'Eka FO', '1203 req <script>alert(1)</script> towel'),
        ],
    ]]];
}

it('pulls a day from Aizen and pairs replies and room-number guesses', function () {
    Http::fake(['aizen.test/*' => Http::response(aizenDay())]);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful()->expectsOutputToContain('9 pesan');

    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer '.AIZEN_TOKEN) && $r['tanggal'] === '2026-11-29');
    $tasks = WhatsAppMessage::whereNotNull('kind')->orderBy('sent_at')->get()->keyBy('message_id');
    expect($tasks->keys()->all())->toBe(['A1', 'B1', 'C1', 'E1']);

    // Reply "copy" lalu "done": pasangan pasti.
    expect($tasks['A1'])->kind->toBe('request')->room->toBe('1206')->claimed_by->toBe('Budi')->done_by->toBe('Budi')->guessed->toBeFalse()
        ->and($tasks['A1']->claimed_at->format('H:i'))->toBe('08:05')->and($tasks['A1']->done_at->format('H:i'))->toBe('08:20');
    // "1109 done *komang" tanpa reply: dicocokkan dari kamar = tebakan, nama dari inisial.
    expect($tasks['B1'])->done_by->toBe('komang')->guessed->toBeTrue();
    // Kendala tanpa balasan: tetap terbuka. "copy" yang me-reply pesan bukan tugas diabaikan.
    expect($tasks['C1'])->kind->toBe('issue')->summary->toBe('AC')->claimed_at->toBeNull();

    // Tugas disalin ke tabel resmi bersumber WhatsApp; hanya pasangan pasti (reply) mengisi pengambil / penyelesai.
    $request = GuestRequest::where('room_id', Room::where('number', '1206')->value('id'))->first();
    expect($request)->source->toBe('whatsapp')->status->toBe('selesai')->reporter_name->toBe('eka')->claimer_name->toBe('Budi')->completer_name->toBe('Budi');
    expect($request->created_at->format('H:i'))->toBe('08:00')->and($request->minutesToDone())->toBe(20);
    expect(GuestRequest::where('room_id', Room::where('number', '1109')->value('id'))->value('status'))->toBe('baru'); // tebakan tidak dipakai
    expect(RoomIssue::first())->source->toBe('whatsapp')->status->toBe('baru')->and(RoomIssue::count())->toBe(1)->and(GuestRequest::count())->toBe(3);
});

it('syncs idempotently, mutes push and ignores days before the sync date', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);

    foreach ([1, 2] as $_) {
        $recap->store('2026-11-29', aizenDay()['grup']);
        $recap->process('2026-11-29');
    }
    expect(GuestRequest::count())->toBe(3)->and(RoomIssue::count())->toBe(1);
    $queued = (new \ReflectionProperty(\App\Push\AppPushNotifier::class, 'queued'))->getValue(app(\App\Push\AppPushNotifier::class));
    expect($queued)->toBe(['kendala' => [], 'permintaan' => []]);

    config(['services.aizen.sync_from' => '2026-12-01']);
    $recap->process('2026-11-29');
    expect(GuestRequest::count())->toBe(3);
});

it('is idempotent when the same day is pulled again', function () {
    Http::fake(['aizen.test/*' => Http::response(aizenDay())]);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();

    expect(WhatsAppMessage::count())->toBe(9)->and(WhatsAppMessage::where('message_id', 'A1')->value('done_by'))->toBe('Budi');
});

it('fails cleanly on a wrong token without leaking it', function (int $status, string $text) {
    Http::fake(['aizen.test/*' => Http::response(['error' => 'x'], $status)]);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertFailed()->expectsOutputToContain($text)->doesntExpectOutputToContain(AIZEN_TOKEN);
    expect(WhatsAppMessage::count())->toBe(0);
})->with([[404, 'token salah'], [429, 'terlalu sering'], [500, 'HTTP 500']]);

it('does nothing when the token is empty and rejects bad dates', function () {
    config(['services.aizen.token' => '']);
    $this->artisan('whatsapp:tarik')->assertSuccessful()->expectsOutputToContain('dilewati');
    Http::assertNothingSent();

    config(['services.aizen.token' => AIZEN_TOKEN]);
    $this->artisan('whatsapp:tarik', ['tanggal' => '29-11-2026'])->assertExitCode(2);
    $this->artisan('whatsapp:tarik', ['tanggal' => now()->addDays(2)->toDateString()])->assertExitCode(2);
});

it('shows the daily recap page under Laporan with message text escaped', function () {
    loggedIn(userWithRole(Role::Admin));
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');

    $this->get(route('laporan.whatsapp', ['from' => '2026-11-28', 'to' => '2026-11-30']))->assertOk()->assertSee('Waktu')
        ->assertSee('1206');
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertOk()
        ->assertSee('Pesan asli')->assertSee('Percakapan di grup tentang kamar')->assertSee('Tercatat di sistem')
        ->assertSee('Grup WhatsApp')->assertSee('1206')->assertSee('komang')->assertSee('tebakan')->assertSee('Terbuka')
        ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
});

it('is not for staff', function () {
    loggedIn(userWithRole(Role::Staff));
    $this->get(route('laporan.whatsapp'))->assertForbidden();
});

it('hides the recap page when the token is empty', function () {
    config(['services.aizen.token' => '']);
    loggedIn(userWithRole(Role::Admin));
    $this->get(route('laporan.whatsapp'))->assertNotFound();
});

it('imports a WhatsApp chat export idempotently, joining multi-line messages', function () {
    $file = tempnam(sys_get_temp_dir(), 'wa');
    file_put_contents($file, implode("\n", [
        "[16/02/26, 09.58.52] eL Sanur - Room Division Coordination: \u{200E}Messages and calls are end-to-end encrypted.",
        '[29/11/26, 08.00.00] eL Front Office/Call Center: 1206 req 2 mineral water',
        'thank youu',
        '*eka',
        "\u{200E}[29/11/26, 08.20.00] ~\u{202F}Budi: 1206 Done \u{200E}image omitted",
        '[30/11/26, 08.00.00] ~ Budi: 1109 Done',
    ]));

    foreach ([1, 2] as $_) {
        $this->artisan('whatsapp:impor', ['berkas' => $file, '--sampai' => '2026-11-29'])->assertSuccessful()->expectsOutputToContain('1 hari, 2 pesan');
    }

    expect(WhatsAppMessage::count())->toBe(2);
    expect(WhatsAppMessage::where('room', '1206')->first())->summary->toBe('2× Air mineral')->done_by->toBe('Budi')->guessed->toBeTrue();
    expect(WhatsAppMessage::where('body', 'like', '%thank youu%')->exists())->toBeTrue();
    unlink($file);
});

it('never guesses a copy / done that has neither a reply nor a room number', function () {
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $m = fn (string $time, string $id, string $name, string $text) => ['t' => $at($time), 'n' => $name, 'i' => $id, 'm' => $text];
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        $m('18:25:00', 'X1', 'FO', 'Team dibantu check AC 1206, guest report it is not working *galih'),
        $m('18:27:00', 'X3', 'Aji', 'Copy'),
        $m('18:50:00', 'X4', 'Aji', 'Done'),
        $m('19:00:00', 'X5', 'Budi', 'Done'),
        $m('19:01:00', 'R1', 'Aji', '[Reaction: 🔥 to AC2E79BF57D1EE9D56DB7FACD1206BC7C]'),
    ]]]);
    $recap->process('2026-11-29');
    expect(WhatsAppMessage::where('message_id', 'R1')->value('kind'))->toBeNull(); // reaksi emoji bukan tugas

    $task = WhatsAppMessage::where('message_id', 'X1')->first();
    expect($task)->kind->toBe('issue')->claimed_at->toBeNull()->done_at->toBeNull()->guessed->toBeFalse();
});

it('purges imported WhatsApp messages only, or everything with --semua', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        ['t' => 1795000000, 'n' => 'FO', 'i' => 'impor-abc-1', 'm' => '1206 req 2 mw'],
        ['t' => 1795000100, 'n' => 'FO', 'i' => 'A1', 'm' => '1109 req 2 mw'],
    ]]]);

    $this->artisan('whatsapp:hapus', ['--ya' => true])->assertSuccessful();
    expect(WhatsAppMessage::pluck('message_id')->all())->toBe(['A1']);

    $this->artisan('whatsapp:hapus', ['--ya' => true, '--semua' => true])->assertSuccessful();
    expect(WhatsAppMessage::count())->toBe(0);

    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    $this->artisan('whatsapp:hapus', ['--ya' => true, '--semua' => true])->assertSuccessful();
    expect(GuestRequest::count())->toBe(3); // pesan saja
    $this->artisan('whatsapp:hapus', ['--ya' => true, '--resmi' => true])->assertSuccessful();
    expect(GuestRequest::count())->toBe(0)->and(RoomIssue::count())->toBe(0);
});

it('syncs now from the report page, limited to once per 20 seconds, and shows Aizen errors', function () {
    loggedIn(userWithRole(Role::Admin));
    Http::fake(['aizen.test/*' => Http::sequence()->push(aizenDay())->push([], 404)]);

    $this->post(route('laporan.whatsapp.sync'))->assertRedirect()->assertSessionHas('status');
    Http::assertSent(fn ($r) => $r['tanggal'] === now()->toDateString());
    expect(WhatsAppMessage::count())->toBe(9);

    $this->post(route('laporan.whatsapp.sync'))->assertSessionHasErrors('sync'); // terlalu cepat

    \Illuminate\Support\Facades\Cache::forget('whatsapp.sync.lock');
    $this->post(route('laporan.whatsapp.sync'))->assertSessionHasErrors('sync');
    $this->get(route('laporan.whatsapp'))->assertSee('Sinkron sekarang');
});

it('does not let staff sync', function () {
    loggedIn(userWithRole(Role::Staff));
    $this->post(route('laporan.whatsapp.sync'))->assertForbidden();
});

it('marks taken-but-unconfirmed WhatsApp tasks as waiting, then auto-closes them, and a real done replaces it', function () {
    Http::fake(['aizen.test/*' => Http::response(aizenDay())]);
    $this->travelTo(Carbon::parse('2026-11-29 11:00', 'Asia/Makassar'));
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $day = aizenDay();
    $day['grup'][0]['messages'][] = ['t' => Carbon::parse('2026-11-29 10:05', 'Asia/Makassar')->timestamp, 'n' => 'Aji', 'i' => 'C2', 'q' => 'C1', 'm' => 'copy'];
    $recap->store('2026-11-29', $day['grup']);
    $recap->process('2026-11-29');
    $issue = RoomIssue::first();
    expect($issue)->status->toBe('dikerjakan')->and($issue->awaitingConfirmation())->toBeFalse();

    $this->travelTo(Carbon::parse('2026-11-30 11:00', 'Asia/Makassar'));
    expect($issue->fresh()->awaitingConfirmation())->toBeTrue();
    $this->artisan('whatsapp:tutup-otomatis')->assertSuccessful()->expectsOutputToContain('0 permintaan');

    $this->travelTo(Carbon::parse('2026-12-01 11:00', 'Asia/Makassar'));
    $this->artisan('whatsapp:tutup-otomatis')->assertSuccessful();
    $issue->refresh();
    expect($issue)->status->toBe('selesai')->completion->toBe('auto')->and($issue->completed_at->format('Y-m-d H:i'))->toBe('2026-12-01 10:05');

    // Kabar selesai sungguhan dari grup mengganti tutup otomatis.
    $day['grup'][0]['messages'][] = ['t' => Carbon::parse('2026-11-29 12:00', 'Asia/Makassar')->timestamp, 'n' => 'Aji', 'i' => 'C3', 'q' => 'C1', 'm' => 'done'];
    $recap->store('2026-11-29', $day['grup']);
    $recap->process('2026-11-29');
    expect($issue->fresh())->completion->toBeNull()->completer_name->toBe('Aji');
});

it('lets HR edit the status of a WhatsApp task, shows it on the page and keeps it through a re-sync', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    $message = WhatsAppMessage::where('message_id', 'C1')->first();

    $hr = userWithRole(Role::Hr);
    loggedIn($hr);
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertSee('Ubah status');
    $this->post(route('laporan.whatsapp.status', $message), ['status' => 'selesai', 'claimer' => 'Aji', 'completer' => 'Aji'])->assertRedirect();
    $issue = RoomIssue::first();
    expect($issue)->status->toBe('selesai')->completion->toBe('manual')->completed_by->toBe($hr->id)->claimer_name->toBe('Aji')->completer_name->toBe('Aji');
    expect($issue->status_edited_at)->not->toBeNull();

    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertOk()->assertSee('Aji');
    $this->get(route('kamar.issues.index', ['status' => 'selesai']))->assertSee('Ditandai selesai manual');

    // Tarik ulang tidak menimpa hasil edit.
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    expect($issue->fresh())->status->toBe('selesai')->completion->toBe('manual');

    // Kembali ke Baru membersihkan pengambil dan penyelesai.
    $this->post(route('laporan.whatsapp.status', $message), ['status' => 'baru'])->assertRedirect();
    expect($issue->fresh())->status->toBe('baru')->claimed_at->toBeNull()->completer_name->toBeNull()->completion->toBeNull();
    $this->post(route('laporan.whatsapp.status', $message), ['status' => 'rusak'])->assertSessionHasErrors('status');
});

it('does not let GM edit the status of a WhatsApp task', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    loggedIn(userWithRole(Role::Gm));
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertDontSee('Ubah status');
    $this->post(route('laporan.whatsapp.status', WhatsAppMessage::where('message_id', 'C1')->first()), ['status' => 'selesai'])->assertForbidden();
});

it('shows the insight report with findings built from WhatsApp-sourced tasks', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    loggedIn(userWithRole(Role::Admin));

    $this->get(route('laporan.insight', ['from' => '2026-11-29', 'to' => '2026-11-29']))->assertOk()
        ->assertSee('Insight operasional')->assertSee('Median sampai diambil')->assertSee('Budi')->assertSee('1206')->assertSee('Air mineral');
    $this->get(route('laporan.insight', ['from' => '2026-01-01', 'to' => '2026-01-02']))->assertOk()->assertSee('Belum ada permintaan atau kendala');
});

it('keeps the insight report away from staff', function () {
    loggedIn(userWithRole(Role::Staff));
    $this->get(route('laporan.insight'))->assertForbidden();
});

it('writes findings only when the data supports them', function () {
    $room = Room::where('number', '1206')->first();
    foreach (range(1, 12) as $i) {
        $at = Carbon::parse('2026-11-29 09:'.sprintf('%02d', $i), 'Asia/Makassar');
        $r = new GuestRequest;
        $r->forceFill(['room_id' => $room->id, 'kind' => 'water', 'source' => 'whatsapp', 'status' => 'selesai', 'completion' => $i <= 9 ? 'auto' : null, 'claimed_at' => $at->copy()->addMinutes(40), 'claimer_name' => 'Budi',
            'completed_at' => $at->copy()->addHours(24), 'created_at' => $at, 'updated_at' => $at])->save();
    }
    $report = app(\App\Reports\InsightReport::class)->build(userWithRole(Role::Admin), Carbon::parse('2026-11-29')->toImmutable(), Carbon::parse('2026-11-29')->toImmutable(), true, true);

    expect($report['kpi'])->toMatchArray(['total' => 12, 'confirmed' => 3, 'auto' => 9, 'confirm_rate' => 25, 'claim_median' => 40]);
    expect(implode(' ', $report['findings']))->toContain('Paling sibuk pukul 09.00')->toContain('Hanya 25%')->toContain('di atas target');
    expect($report['by_staff'][0])->toMatchArray(['name' => 'Budi', 'taken' => 12, 'auto' => 9]);
});

it('sorts non-task messages and copies lost items and complete chronology drafts to the official tables', function () {
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $m = fn (string $time, string $id, string $name, string $text) => ['t' => $at($time), 'n' => $name, 'i' => $id, 'm' => $text];
    $chronology = "*CHRONOLOGY REPORT*\nGuest Name : Mr Smith\nRoom Number : 1206\nNationality : British\nLength of stay : 27 November 2026 - 30 November 2026\nSource of Booking : Booking.com\n\n1. Guest complained about noise at 22.00.\n2. Security checked the floor.\n\nWarm regards,\n*Eka*";
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        $m('08:00:00', 'T1', 'FO', '1203 dompet tertinggal di laci'),
        $m('09:00:00', 'T2', 'FO', $chronology),
        $m('09:30:00', 'T3', 'FO', 'Arrival on 02/11/2026 : 6 Nights VIP'),
        $m('09:40:00', 'T4', 'HK', 'Thank you'),
        $m('09:50:00', 'T5', 'HK', 'Besok kita bahas soal itu ya'),
        $m('10:00:00', 'T6', 'FO', 'Guest Name : Mrs Jones Room Number : 1109 komplain tapi tanpa poin'),
    ]]]);
    $recap->process('2026-11-29');
    $categories = WhatsAppMessage::pluck('category', 'message_id')->all();

    expect($categories)->toBe(['T1' => 'lost', 'T2' => 'chronology', 'T3' => 'info', 'T4' => 'chat', 'T5' => 'unknown', 'T6' => 'chronology']);
    expect(\App\Models\LostItem::first())->source->toBe('whatsapp')->room_id->toBe(Room::where('number', '1203')->value('id'))->status->toBe('disimpan');
    $report = \App\Models\ChronologyReport::first();
    expect(\App\Models\ChronologyReport::count())->toBe(1) // T6 tidak lengkap: tidak dibuat
        ->and($report)->source->toBe('whatsapp')->status->toBe('draft')->author_id->toBeNull()->reporter_name->toBe('Eka')
        ->and($report->entries)->toHaveCount(2)->and($report->guests->first()->name)->toBe('Mr Smith');

    $recap->process('2026-11-29'); // ulang: tidak ganda
    expect(\App\Models\LostItem::count())->toBe(1)->and(\App\Models\ChronologyReport::count())->toBe(1);

    loggedIn(userWithRole(Role::Admin));
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29', 'kategori' => 'unknown']))->assertOk()->assertSee('Pesan lain di grup')->assertSee('Besok kita bahas');
    $this->get(route('chronology.show', $report))->assertOk()->assertSee('Eka');
});

it('pulls today automatically on a schedule and also yesterday right after midnight', function () {
    Http::fake(['aizen.test/*' => Http::response(['tanggal' => 'x', 'grup' => []])]);

    $this->travelTo(Carbon::parse('2026-12-04 12:00', config('app.timezone')));
    $this->artisan('whatsapp:tarik', ['--hari-ini' => true])->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['tanggal'] === '2026-12-04');

    $this->travelTo(Carbon::parse('2026-12-05 00:40', config('app.timezone')));
    $this->artisan('whatsapp:tarik', ['--hari-ini' => true])->assertSuccessful();
    Http::assertSentCount(3);
    Http::assertSent(fn ($r) => $r['tanggal'] === '2026-12-04');

    expect(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($e) => str_contains($e->command, 'whatsapp:tarik') && str_contains($e->command, '--hari-ini') && $e->expression === '*/10 * * * *'))->toBeTrue();
});

function waJpeg(int $w = 40, int $h = 30): string
{
    $im = imagecreatetruecolor($w, $h);
    ob_start();
    imagejpeg($im);

    return (string) ob_get_clean();
}

it('downloads only task-related WhatsApp photos, attaches them to the issue and keeps everything idempotent', function () {
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $day = ['tanggal' => '2026-11-29', 'zona' => 'Asia/Makassar', 'fitur' => ['foto'], 'grup' => [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        ['t' => $at('10:00:00'), 'n' => 'FO', 'i' => 'P1', 'm' => '2217 AC nya tidak dingin', 'u' => 'foto', 'f' => [['id' => 'aaaaaaaaaaaaaaaa', 'b' => 5000]]],
        ['t' => $at('10:10:00'), 'n' => 'Aji', 'i' => 'P2', 'q' => 'P1', 'm' => '[media]', 'u' => 'foto', 'f' => [['id' => 'bbbbbbbbbbbbbbbb', 'b' => 5000]]],
        ['t' => $at('10:20:00'), 'n' => 'Aji', 'i' => 'P3', 'm' => '[media]', 'u' => 'foto', 'f' => [['id' => 'cccccccccccccccc', 'b' => 5000]]], // foto lepas
        ['t' => $at('10:30:00'), 'n' => 'FO', 'i' => 'P4', 'm' => '1203 dompet tertinggal', 'u' => 'foto', 'f' => [['id' => 'dddddddddddddddd', 'b' => 5000], ['id' => 'not-a-valid-id', 'b' => 1]]],
        ['t' => $at('10:40:00'), 'n' => 'Aji', 'i' => 'P5', 'm' => 'video', 'u' => 'video'],
    ]]]];
    Http::fake(['aizen.test/api/ekspor/grup/foto/*' => Http::response(waJpeg()), 'aizen.test/*' => Http::response($day)]);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful(); // ulang

    expect(\App\Models\WhatsAppPhoto::pluck('status', 'remote_id')->all())->toBe(['aaaaaaaaaaaaaaaa' => 'ok', 'bbbbbbbbbbbbbbbb' => 'ok', 'cccccccccccccccc' => 'ignored', 'dddddddddddddddd' => 'ok']);
    Http::assertSentCount(2 + 3); // 2 tarikan teks + 3 foto, hanya sekali
    expect(WhatsAppMessage::where('message_id', 'P5')->value('media'))->toBe('video');

    $issue = RoomIssue::first();
    expect($issue->updates()->where('kind', 'foto_wa')->count())->toBe(2);
    $photo = \App\Models\RoomIssuePhoto::first();
    expect(\Illuminate\Support\Facades\Storage::disk('local')->exists($photo->path))->toBeTrue();
    expect(\App\Models\LostItem::first()->photo_path)->not->toBeNull();

    loggedIn(userWithRole(Role::Admin));
    $remote = \App\Models\WhatsAppPhoto::where('remote_id', 'aaaaaaaaaaaaaaaa')->first();
    $this->get(route('laporan.whatsapp.photo', $remote))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertOk()->assertSee('Foto dari grup')->assertSee('2 foto');
    $this->get(route('kamar.issues.show', $issue))->assertOk()->assertSee('Foto laporan dari grup WhatsApp')->assertSee('Foto balasan dari grup WhatsApp')->assertSee('Sebelum · 2');

    // Diambil 10:05: foto laporan 10:00 = sebelum, foto balasan 10:10 = sesudah.
    $issue->forceFill(['claimed_at' => Carbon::parse('2026-11-29 10:05', 'Asia/Makassar')])->save();
    $sets = $issue->fresh()->photoSets();
    expect($sets['before'])->toHaveCount(1)->and($sets['after'])->toHaveCount(1);
    $this->get(route('kamar.issues.show', $issue))->assertSee('Sebelum · 1')->assertSee('Sesudah · 1');

    // Hapus semua + tarik ulang: kendala, barang tertinggal, dan foto dipasang lagi (foto diunduh ulang dari Aizen).
    $this->artisan('whatsapp:hapus', ['--ya' => true, '--semua' => true, '--resmi' => true])->assertSuccessful();
    expect(WhatsAppMessage::count() + RoomIssue::count() + \App\Models\LostItem::count() + \App\Models\WhatsAppPhoto::count() + \App\Models\RoomIssuePhoto::count())->toBe(0);
    Http::fake(['aizen.test/api/ekspor/grup/foto/*' => Http::response(waJpeg()), 'aizen.test/*' => Http::response($day)]); // loggedIn() memalsukan Http sendiri
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    expect(RoomIssue::first()->updates()->where('kind', 'foto_wa')->count())->toBe(2)->and(\App\Models\LostItem::first()->photo_path)->not->toBeNull();

    // Masa simpan: berkas dihapus.
    expect(app(\App\Reports\WhatsAppPhotos::class)->prune(0))->toBe(3);
});

it('does nothing about photos when Aizen does not announce the photo feature or sends bad files', function () {
    $at = Carbon::parse('2026-11-29 10:00', 'Asia/Makassar')->timestamp;
    $msg = ['t' => $at, 'n' => 'FO', 'i' => 'Q1', 'm' => '2217 AC nya tidak dingin', 'u' => 'foto', 'f' => [['id' => 'eeeeeeeeeeeeeeee', 'b' => 10]]];
    $announce = false;
    $photoReply = [200, 'bukan gambar'];
    Http::fake(function ($request) use (&$announce, &$photoReply, $msg) {
        if (str_contains($request->url(), '/foto/')) {
            return Http::response($photoReply[1], $photoReply[0]);
        }

        return Http::response(['fitur' => $announce ? ['foto'] : [], 'grup' => [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [$msg]]]]);
    });
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    expect(\App\Models\WhatsAppPhoto::count())->toBe(0); // fitur tidak diumumkan Aizen

    // Fitur aktif tapi berkasnya bukan gambar / terlalu besar / kedaluwarsa.
    $announce = true;
    foreach ([[[200, 'bukan gambar'], 'failed'], [[404, ''], 'skipped'], [[200, str_repeat('x', 1_100_000)], 'failed']] as [$reply, $expected]) {
        \App\Models\WhatsAppPhoto::query()->delete();
        $photoReply = $reply;
        $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
        expect(\App\Models\WhatsAppPhoto::value('status'))->toBe($expected);
    }
    expect(\App\Models\RoomIssuePhoto::count())->toBe(0);
});

it('records every room report from the group: dictionary words for walls / loose parts, the rest as an issue that needs review', function () {
    foreach (['1208', '1110', '1213', '1209', '3166'] as $number) {
        Room::create(['number' => $number, 'sort' => 9]);
    }
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $m = fn (string $time, string $id, string $text) => ['t' => $at($time), 'n' => 'AdiKusuma', 'i' => $id, 'm' => $text, 'u' => 'foto'];
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        $m('10:59:00', 'W1', 'Silend moldy 1213 vc ea'),
        $m('11:22:00', 'W2', 'Repaint wall moldy 1208'),
        $m('11:36:00', 'W3', 'Engg 1110 lepas'),
        $m('11:40:00', 'W4', '1206 tamu komplain kurang nyaman'),
        $m('11:42:00', 'W4b', '1206 sudah dicek bareng tamu ya'),
        $m('11:45:00', 'W5', 'Arrival 1206 VIP jam 2'),
        $m('11:50:00', 'W6', '1208 done'),
        $m('11:55:00', 'W7', 'hk bsa dbntu 1208 1209 updte status kmr'),
        $m('11:56:00', 'W8', "3166 co *skma\ncek 1 kunci dkmr"),
    ]]]);
    $recap->process('2026-11-29');
    $rows = WhatsAppMessage::get()->keyBy('message_id');

    expect($rows['W1'])->kind->toBe('issue')->summary->toBe('Dinding & cat')->needs_review->toBeFalse()
        ->and($rows['W2'])->summary->toBe('Dinding & cat')
        ->and($rows['W3'])->summary->toBe('Perabot')
        ->and($rows['W4'])->kind->toBe('issue')->summary->toBe('Lainnya')->needs_review->toBeTrue()
        ->and($rows['W4b'])->kind->toBeNull()->needs_review->toBeFalse()
        ->and($rows['W5'])->kind->toBeNull()->category->toBe('info')
        ->and($rows['W6'])->kind->toBeNull()->category->toBe('reply')
        ->and($rows['W7'])->kind->toBeNull()->category->toBe('info')->needs_review->toBeFalse()
        ->and($rows['W8'])->kind->toBeNull()->category->toBe('checkout');
    expect(RoomIssue::count())->toBe(4);

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertSee('perlu dicek');
    $this->post(route('laporan.whatsapp.status', $rows['W4']), ['status' => 'bukan_tugas'])->assertRedirect();
    expect(RoomIssue::count())->toBe(3)->and($rows['W4']->fresh())->category->toBe('dismissed')->kind->toBeNull();

    $recap->process('2026-11-29'); // tarikan ulang tidak menghidupkannya lagi
    expect(RoomIssue::count())->toBe(3)->and($rows['W4']->fresh()->category)->toBe('dismissed');
});

it('shows the group conversation around a room in the side panel and on the issue page, only to supervisors', function () {
    Room::create(['number' => '1208', 'sort' => 9]);
    Room::create(['number' => '1209', 'sort' => 9]);
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        ['t' => $at('09:30:00'), 'n' => 'FO', 'i' => 'C1', 'm' => '1208 co *skma cek 1 kunci dkmr'],
        ['t' => $at('10:00:00'), 'n' => 'FO', 'i' => 'C2', 'm' => '1208 AC tidak dingin'],
        ['t' => $at('10:05:00'), 'n' => 'Aji', 'i' => 'C3', 'q' => 'C2', 'm' => 'Copy'],
        ['t' => $at('10:30:00'), 'n' => 'HK', 'i' => 'C4', 'm' => 'Tertinggal 1208 dompet hitam'],
        ['t' => $at('10:40:00'), 'n' => 'FO', 'i' => 'C5', 'm' => '1209 co'],
        ['t' => $at('10:45:00'), 'n' => 'Aji', 'i' => 'C6', 'm' => '[Reaction: 👍 to C2]'],
    ]]]);
    $recap->process('2026-11-29');
    $task = WhatsAppMessage::where('message_id', 'C2')->first();
    $issue = RoomIssue::first();

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp.context', $task))->assertOk()
        ->assertSeeInOrder(['1208 co', '1208 AC tidak dingin', 'Copy', 'Tertinggal 1208 dompet hitam'])->assertDontSee('1209 co')->assertDontSee('Reaction');
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertOk()->assertSee('data-wa-context', false);
    $this->get(route('kamar.issues.show', $issue))->assertOk()->assertSee('Percakapan di grup WhatsApp')->assertSee('1208 co');
});

it('hides the WhatsApp conversation from staff', function () {
    Room::create(['number' => '1208', 'sort' => 9]);
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [['t' => Carbon::parse('2026-11-29 10:00', 'Asia/Makassar')->timestamp, 'n' => 'FO', 'i' => 'D1', 'm' => '1208 AC tidak dingin']]]]);
    $recap->process('2026-11-29');
    $task = WhatsAppMessage::first();
    $issue = RoomIssue::first();

    loggedIn(userWithRole(Role::Staff));
    $this->get(route('laporan.whatsapp.context', $task))->assertForbidden();
    $this->get(route('kamar.issues.show', $issue))->assertDontSee('Percakapan di grup WhatsApp');
});

it('downloads short task-related WhatsApp videos only, validates them as MP4 and serves them with Range support', function () {
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;
    $mp4 = "\0\0\0\x18ftypmp42".str_repeat('x', 200);
    $day = ['tanggal' => '2026-11-29', 'zona' => 'Asia/Makassar', 'fitur' => ['foto'], 'grup' => [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        ['t' => $at('10:00:00'), 'n' => 'FO', 'i' => 'V1', 'm' => '2217 AC nya tidak dingin', 'u' => 'video', 'f' => [['id' => 'aaaaaaaaaaaaaaa1', 'k' => 'video', 'b' => 900000, 'd' => 12]]],
        ['t' => $at('10:10:00'), 'n' => 'Aji', 'i' => 'V2', 'q' => 'V1', 'm' => '[media]', 'u' => 'video', 'f' => [['id' => 'aaaaaaaaaaaaaaa2', 'k' => 'video', 'b' => 900000, 'd' => 16]]], // terlalu panjang
        ['t' => $at('10:20:00'), 'n' => 'Aji', 'i' => 'V3', 'q' => 'V1', 'm' => '[media]', 'u' => 'video', 'f' => [['id' => 'aaaaaaaaaaaaaaa3', 'k' => 'video', 'b' => 7000000, 'd' => 10]]], // terlalu besar
        ['t' => $at('10:30:00'), 'n' => 'Aji', 'i' => 'V4', 'm' => '[media]', 'u' => 'video', 'f' => [['id' => 'aaaaaaaaaaaaaaa4', 'k' => 'video', 'b' => 900000, 'd' => 9]]], // lepas, tanpa Reply
        ['t' => $at('10:40:00'), 'n' => 'Aji', 'i' => 'V5', 'q' => 'V1', 'm' => '[media]', 'u' => 'video', 'f' => [['id' => 'aaaaaaaaaaaaaaa5', 'k' => 'video', 'b' => 900000, 'd' => 9]]], // bukan MP4
    ]]]];
    $served = [];
    Http::fake(function ($request) use ($day, $mp4, &$served) {
        if (str_contains($request->url(), '/video/')) {
            $served[] = basename($request->url());

            return Http::response(str_ends_with($request->url(), '5') ? 'bukan video' : $mp4);
        }

        return Http::response($day);
    });

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful(); // ulang

    expect(\App\Models\WhatsAppPhoto::pluck('status', 'remote_id')->all())->toBe(['aaaaaaaaaaaaaaa1' => 'ok', 'aaaaaaaaaaaaaaa4' => 'ignored', 'aaaaaaaaaaaaaaa5' => 'failed']);
    expect($served)->toBe(['aaaaaaaaaaaaaaa1', 'aaaaaaaaaaaaaaa5']); // hanya yang sah, sekali

    // Video kendala (V1) dipasang ke riwayat kendala sebagai video, sekali.
    $issue = RoomIssue::first();
    $videoPhoto = \App\Models\RoomIssuePhoto::where('kind', 'video')->first();
    expect($issue->updates()->where('kind', 'foto_wa')->count())->toBe(1)->and($videoPhoto)->not->toBeNull();
    expect(\Illuminate\Support\Facades\Storage::disk('local')->exists($videoPhoto->path))->toBeTrue();

    loggedIn(userWithRole(Role::Admin));
    $video = \App\Models\WhatsAppPhoto::where('remote_id', 'aaaaaaaaaaaaaaa1')->first();
    $this->get(route('laporan.whatsapp.photo', $video))->assertOk()->assertHeader('Content-Type', 'video/mp4');
    $this->get(route('laporan.whatsapp.photo', $video), ['Range' => 'bytes=0-9'])->assertStatus(206);
    $this->get(route('laporan.whatsapp', ['tanggal' => '2026-11-29']))->assertOk()->assertSee('<video', false)->assertSee('1 foto / video');
    $this->get(route('kamar.issues.show', $issue))->assertOk()->assertSee('<video', false)->assertSee('Video laporan dari grup WhatsApp');
    $this->get(route('kamar.issues.photo', [$issue, $videoPhoto]))->assertOk()->assertHeader('Content-Type', 'video/mp4');
});

it('pairs a Done reply that points at the album parent id (alias) with the captioned kendala', function () {
    Room::create(['number' => '3158', 'sort' => 9]);
    IssueCategory::firstOrCreate(['name' => 'Lainnya'], ['sort' => 99]);
    $at = fn (string $t) => Carbon::parse("2026-12-03 $t", 'Asia/Makassar')->timestamp;
    app(\App\Reports\WhatsAppRecap::class)->store('2026-12-03', [['id' => 'g@g.us', 'label' => 'RD', 'messages' => [
        ['t' => $at('09:28:00'), 'n' => 'Pris', 'i' => 'IMG1', 'm' => '[image received]', 'a' => ['PARENT1']],
        ['t' => $at('09:28:10'), 'n' => 'Pris', 'i' => 'CAP1', 'm' => '3158 segera follow up wall moldy dekat tanggal', 'a' => ['PARENT1']],
        ['t' => $at('10:11:00'), 'n' => 'Aji', 'i' => 'RPL1', 'q' => 'PARENT1', 'm' => 'Done'],
    ]]]);
    app(\App\Reports\WhatsAppRecap::class)->process('2026-12-03');

    expect(WhatsAppMessage::where('message_id', 'CAP1')->first())->kind->toBe('issue')->done_by->toBe('Aji')->guessed->toBeFalse();
    expect(RoomIssue::firstOrFail()->status)->toBe(RoomIssue::STATUS_DONE);
});

it('does not recreate a WhatsApp issue that was converted to a guest request', function () {
    $recap = app(\App\Reports\WhatsAppRecap::class);
    $recap->store('2026-11-29', aizenDay()['grup']);
    $recap->process('2026-11-29');
    $issue = RoomIssue::firstOrFail();
    loggedIn(userWithRole(Role::Admin));
    $this->post(route('kamar.issues.convert', $issue), ['kind' => GuestRequest::kinds()->active()->keys()->first()])->assertRedirect(route('permintaan.index'));

    $recap->process('2026-11-29');
    expect(RoomIssue::count())->toBe(0)->and(GuestRequest::where('source_ref', sha1('1203abc@g.us|C1').'#0')->count())->toBe(1);
});
