<?php

use App\Enums\Role;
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

it('records a review, computes accuracy, and offers only unreviewed messages', function () {
    $a = waMsg('A', 'Silend moldy 1213', ['kind' => 'issue', 'summary' => 'Dinding & cat']);
    $b = waMsg('B', 'hk bsa dbntu update status kmr', ['category' => 'info']);
    $c = waMsg('C', 'Perbaiki wall entarance 1207', ['category' => 'unknown']);
    waMsg('R', '[Reaction: 👍 to X]'); // tidak masuk sampel

    loggedIn(userWithRole(Role::Hr));
    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('Silend moldy 1213')->assertDontSee('Reaction');

    $this->post(route('laporan.whatsapp.review', $a), ['label' => 'kendala'])->assertRedirect();
    $this->post(route('laporan.whatsapp.review', $b), ['label' => 'chat'])->assertRedirect(); // sistem: info, benar: bukan tugas
    $this->post(route('laporan.whatsapp.review', $a), ['label' => 'kendala'])->assertRedirect(); // ulang = ditimpa, bukan ganda

    expect(WhatsAppReview::count())->toBe(2)
        ->and(WhatsAppReview::firstWhere('whatsapp_message_id', $a->id))->is_correct->toBeTrue()
        ->and(WhatsAppReview::firstWhere('whatsapp_message_id', $b->id))->is_correct->toBeFalse()->system_label->toBe('info');

    $this->get(route('laporan.whatsapp.accuracy'))->assertOk()->assertSee('50%')->assertSee('Perbaiki wall entarance 1207')
        ->assertSee('Yang salah dibaca')->assertDontSee('Silend moldy 1213');
    $this->post(route('laporan.whatsapp.review', $c), ['label' => 'tidak-ada'])->assertSessionHasErrors('label');
});

it('does not let a GM review', function () {
    $m = waMsg('A', 'Wall moldy 1208', ['kind' => 'issue']);
    loggedIn(userWithRole(Role::Gm));
    $this->post(route('laporan.whatsapp.review', $m), ['label' => 'kendala'])->assertNotFound();
    expect(WhatsAppReview::count())->toBe(0);
});

it('records "Bukan tugas" as a wrong reading', function () {
    $m = waMsg('A', 'Wall moldy 1208', ['kind' => 'issue']);
    loggedIn(userWithRole(Role::Admin));
    $this->post(route('laporan.whatsapp.status', $m), ['status' => 'bukan_tugas'])->assertRedirect();
    expect(WhatsAppReview::first())->system_label->toBe('kendala')->correct_label->toBe('chat')->is_correct->toBeFalse();
});
