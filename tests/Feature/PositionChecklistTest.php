<?php

use App\Enums\Role;
use App\Models\Checklist;
use App\Models\Department;
use App\Models\Position;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->hk = Department::factory()->create(['name' => 'Housekeeping', 'auto_assign_at' => '00:00']);
    $this->eng = Department::factory()->create(['name' => 'Engineering']);
    $this->ra = Position::factory()->for($this->hk)->create(['name' => 'Room Attendant']);
    $this->pa = Position::factory()->for($this->hk)->create(['name' => 'Public Area']);
    Position::factory()->for($this->hk)->create(['name' => 'Tanpa tugas']);
    $this->raTasks = Task::factory()->for($this->ra)->count(3)->create();
    Task::factory()->for($this->pa)->count(2)->create();
    $this->tech = Position::factory()->for($this->eng)->create(['name' => 'Technician']);
    Task::factory()->for($this->tech)->create();
    $this->supervisor = User::factory()->hodOf($this->hk)->create();
});

it('creates one checklist per jabatan with tasks, only that jabatan tasks, without reading Absensi', function () {
    $this->artisan('checklist:auto-assign')->assertSuccessful();
    $this->artisan('checklist:auto-assign')->assertSuccessful();

    $today = Checklist::whereNull('employee_id')->whereDate('date', CarbonImmutable::today())->get();
    expect($today->pluck('position_name')->sort()->values()->all())->toBe(['Public Area', 'Room Attendant'])
        ->and($today->firstWhere('position_id', $this->ra->id)->items()->pluck('task_id')->sort()->values()->all())->toBe($this->raTasks->pluck('id')->sort()->values()->all());
});

it('shows the supervisor a card per jabatan and opens or creates it on tap', function () {
    loggedIn($this->supervisor);
    $this->get('/')->assertRedirect(route('checklists.today'));
    $this->get(route('fill.create'))->assertOk()->assertSee('Room Attendant')->assertSee('Public Area')->assertDontSee('Technician')->assertDontSee('Tanpa tugas');

    $date = CarbonImmutable::today()->toDateString();
    $this->post(route('fill.position'), ['position' => $this->ra->id, 'date' => $date])->assertRedirect();
    $this->post(route('fill.position'), ['position' => $this->ra->id, 'date' => $date])->assertRedirect();
    $checklist = Checklist::whereNull('employee_id')->sole();
    $this->get(route('checklists.fill', $checklist))->assertOk()->assertSee('Room Attendant');

    $item = $checklist->items()->first();
    $this->patchJson(route('checklists.items.update', [$checklist, $item]), ['status' => 'done'])->assertOk();
    expect($item->fresh()->status->value)->toBe('done');

    $this->post(route('fill.position'), ['position' => $this->tech->id, 'date' => $date])->assertForbidden();
    $this->get(route('checklists.show', $checklist))->assertOk()->assertDontSee('Tandai sudah direview');
});

it('keeps staff out of jabatan checklists', function () {
    $checklist = app(\App\Checklists\ChecklistService::class)->startForPosition($this->ra, CarbonImmutable::today(), null);
    $staff = userWithRole(Role::Staff);
    loggedIn($staff);
    $this->post(route('fill.position'), ['position' => $this->ra->id, 'date' => CarbonImmutable::today()->toDateString()])->assertForbidden();
    $this->get(route('checklists.show', $checklist))->assertForbidden();
});
