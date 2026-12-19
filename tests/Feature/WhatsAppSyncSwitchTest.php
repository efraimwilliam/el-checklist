<?php

use App\Checklists\ChecklistSettings;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GuestRequest;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Reports\WhatsAppRecap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

// Sakelar Pengaturan > Sinkronisasi WhatsApp.
function waSwitchDay(): array
{
    $at = fn (string $time) => Carbon::parse("2026-11-29 $time", 'Asia/Makassar')->timestamp;

    return ['tanggal' => '2026-11-29', 'zona' => 'Asia/Makassar', 'grup' => [[
        'id' => '1203abc@g.us', 'label' => 'Room Division', 'messages' => [
            ['t' => $at('08:00:00'), 'n' => 'Eka FO', 'i' => 'A1', 'm' => '1206 req 2 mineral water *eka'],
            ['t' => $at('10:00:00'), 'n' => 'Eka FO', 'i' => 'C1', 'm' => '2217 AC nya tidak dingin, tamu menunggu di kamar'],
        ],
    ]]];
}

beforeEach(function () {
    config(['services.aizen.url' => 'https://aizen.test', 'services.aizen.token' => 'rahasia-uji-0123456789abcdef', 'services.aizen.sync_from' => '2026-11-01']);
    foreach (['1206', '1109', '2217', '1203'] as $i => $number) {
        Room::create(['number' => $number, 'sort' => $i]);
    }
    IssueCategory::firstOrCreate(['name' => 'AC'], ['sort' => 50]);
    Http::preventStrayRequests();
});

function waSwitch(bool $on): void
{
    app(ChecklistSettings::class)->setWhatsappSync($on);
}

it('is on by default and still pulls and records from WhatsApp', function () {
    expect(app(ChecklistSettings::class)->whatsappSync())->toBeTrue();
    Http::fake(['aizen.test/*' => Http::response(waSwitchDay())]);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();

    expect(RoomIssue::where('source', 'whatsapp')->count())->toBe(1)->and(GuestRequest::where('source', 'whatsapp')->count())->toBeGreaterThan(0);
});

it('does nothing and does not fail the schedule when switched off', function () {
    waSwitch(false);

    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful()->expectsOutputToContain('dimatikan');
    $this->artisan('whatsapp:tarik', ['--hari-ini' => true])->assertSuccessful()->expectsOutputToContain('dimatikan');

    Http::assertNothingSent();
    expect(WhatsAppMessage::count())->toBe(0)->and(RoomIssue::count())->toBe(0)->and(GuestRequest::count())->toBe(0);
});

it('refuses the manual chat import and the "Sinkron sekarang" button when switched off', function () {
    waSwitch(false);
    $file = tempnam(sys_get_temp_dir(), 'wa');
    file_put_contents($file, "[29/11/26, 08.00.00] Eka: 1206 req 2 mineral water\n");

    $this->artisan('whatsapp:impor', ['berkas' => $file, '--dari' => '2026-11-29', '--sampai' => '2026-11-29'])->assertSuccessful()->expectsOutputToContain('dimatikan');
    expect(WhatsAppMessage::count())->toBe(0);

    loggedIn(userWithRole(Role::Admin));
    $this->post(route('laporan.whatsapp.sync'))->assertSessionHasErrors('sync');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'aizen.test')); // loggedIn() memalsukan Http sendiri
});

it('stops copying stored messages into official records, keeps old records, and blocks AI approval', function () {
    Http::fake(['aizen.test/*' => Http::response(waSwitchDay())]);
    $this->artisan('whatsapp:tarik', ['tanggal' => '2026-11-29'])->assertSuccessful();
    $before = RoomIssue::count();
    expect($before)->toBe(1);

    waSwitch(false);
    $message = WhatsAppMessage::create(['group_id' => '1203abc@g.us', 'message_id' => 'Z1', 'date' => '2026-11-29', 'sent_at' => Carbon::parse('2026-11-29 12:00', 'Asia/Makassar'), 'body' => '1109 AC tidak dingin', 'ai_kind' => 'kendala', 'ai_room' => '1109', 'ai_at' => now()]);
    app(WhatsAppRecap::class)->process('2026-11-29');

    expect(RoomIssue::count())->toBe($before)->and($message->fresh()->kind)->toBe('issue'); // dibaca untuk laporan, tidak disalin ke data resmi
    loggedIn(userWithRole(Role::Hr));
    $this->post(route('laporan.whatsapp.ai-review', $message), ['verdict' => 'benar'])->assertNotFound();
    $this->get(route('laporan.whatsapp'))->assertOk()->assertSee('Sinkronisasi dimatikan'); // data lama tetap tampil
});

it('does not affect manual input from the web or the mobile API when switched off', function () {
    waSwitch(false);
    $fo = Department::factory()->create(['name' => 'Front Office']);
    $user = User::factory()->role(Role::Staff)->create(['employee_id' => Employee::factory()->for($fo)->create()->id]);
    $room = Room::firstWhere('number', '1206');
    $ac = IssueCategory::firstWhere('name', 'AC');

    loggedIn($user);
    $this->post(route('kamar.issues.store'), ['room_id' => $room->id, 'category_id' => $ac->id, 'source' => 'tamu', 'priority' => 'biasa', 'description' => 'AC bocor'])->assertRedirect();
    expect(RoomIssue::where('source', 'tamu')->count())->toBe(1);

    Sanctum::actingAs($user);
    $this->postJson('/api/v1/app/kendala', ['place_type' => 'room', 'room_id' => Room::firstWhere('number', '1109')->id, 'category_id' => $ac->id, 'source' => 'tamu', 'priority' => 'biasa', 'description' => 'AC tidak dingin'])->assertSuccessful();
    expect(RoomIssue::count())->toBe(2);
});

it('does not let anyone but Administrator change the switch', function (Role $role) {
    loggedIn(userWithRole($role));

    $this->put(route('admin.settings.whatsapp.update'), [])->assertForbidden();

    expect(app(ChecklistSettings::class)->whatsappSync())->toBeTrue()->and(AuditLog::where('action', 'whatsapp_sync.toggled')->count())->toBe(0);
})->with([Role::Hr, Role::Gm, Role::Hod, Role::Staff]);

it('lets Administrator change the switch and logs every real change', function () {
    loggedIn(userWithRole(Role::Admin));

    $this->put(route('admin.settings.whatsapp.update'), [])->assertRedirect(); // kotak tidak dicentang = mati
    expect(app(ChecklistSettings::class)->whatsappSync())->toBeFalse();
    $log = AuditLog::where('action', 'whatsapp_sync.toggled')->sole();
    expect($log->changes['status'])->toBe(['Menyala', 'Mati'])->and($log->user_id)->not->toBeNull();

    $this->get(route('admin.settings.edit'))->assertOk()->assertSee('Sinkronisasi WhatsApp')->assertSee('Mati');
    $this->put(route('admin.settings.whatsapp.update'), [])->assertRedirect(); // sama lagi: tidak dicatat dua kali
    $this->put(route('admin.settings.whatsapp.update'), ['whatsapp_sync' => '1'])->assertRedirect();
    expect(app(ChecklistSettings::class)->whatsappSync())->toBeTrue()->and(AuditLog::where('action', 'whatsapp_sync.toggled')->count())->toBe(2);
});
