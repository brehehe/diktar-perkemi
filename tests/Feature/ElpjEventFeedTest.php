<?php

use App\Models\Event;
use App\Models\EventFinance;
use App\Models\EventMandate;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('returns 401 when integration token is missing', function () {
    config(['elpj.token' => 'secret-token']);

    $this->getJson('/api/v1/elpj/events')->assertUnauthorized();
});

test('returns only ukt events and derives rab from actual expenses', function () {
    $this->travelTo('2026-10-09 12:00:00');
    config([
        'elpj.token' => 'secret-token',
        'elpj.source' => 'PRODAS',
        'elpj.allowed_event_types' => ['ukt', 'kenshi'],
    ]);
    $event = Event::create([
        'title' => 'Gashuku dan UKT Surabaya 2026',
        'slug' => 'gashuku-ukt-surabaya-2026',
        'start_date' => '2026-10-03',
        'end_date' => '2026-10-04',
        'location' => 'Surabaya',
        'organizer' => 'Pengkot PERKEMI Surabaya',
        'status' => 'open_registration',
        'event_type' => 'ukt',
    ]);
    EventMandate::create([
        'event_id' => $event->id,
        'letter_number' => '109/MDT-PB/X/2026',
        'title' => 'Surat Mandat Penguji UKT',
        'issued_at' => '2026-10-02',
        'valid_from' => '2026-10-03',
        'valid_until' => '2026-10-04',
    ]);
    EventFinance::create([
        'event_id' => $event->id,
        'type' => 'expense',
        'category' => 'consumption',
        'description' => 'Konsumsi peserta',
        'amount' => 6_500_000,
        'occurred_on' => '2026-10-04',
    ]);
    Event::create([
        'title' => 'Penataran yang tidak diekspor Prodas',
        'slug' => 'penataran-tidak-diekspor',
        'start_date' => '2026-09-24',
        'end_date' => '2026-09-27',
        'location' => 'Mojokerto',
        'status' => 'completed',
        'event_type' => 'penataran',
    ]);

    $response = $this->withToken('secret-token')->getJson('/api/v1/elpj/events');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.contract_version', 'event-lpj-v1')
        ->assertJsonPath('data.0.source', 'PRODAS')
        ->assertJsonPath('data.0.status', 'completed')
        ->assertJsonPath('data.0.mandate.number', '109/MDT-PB/X/2026')
        ->assertJsonPath('data.0.budget.derived_from_actuals', true)
        ->assertJsonPath('data.0.budget.total', 6_500_000)
        ->assertJsonPath('data.0.transactions.0.amount', 6_500_000);
});
