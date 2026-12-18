<?php

use App\Models\Event;
use App\Models\EventSessionType;
use App\Models\Participant;
use App\Models\ParticipantTrack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'Admin']);
});

test('admin can register and update participants with KYU, DAN, and empty ranks in master peserta', function () {
    $this->actingAs($this->admin)->post('/admin/master/peserta', [
        'name' => 'Kenshi Kyu Tujuh',
        'email' => 'kyu7@perkemi.test',
        'origin' => 'Jawa Timur / Kota Surabaya',
        'dojo' => 'Dojo Ketabang',
        'dan_level' => 'KYU 7',
    ])->assertSessionHasNoErrors();

    $kyuParticipant = Participant::where('email', 'kyu7@perkemi.test')->firstOrFail();
    expect($kyuParticipant->dan_rank)->toBe('KYU 7')
        ->and($kyuParticipant->dan_level)->toBeNull()
        ->and($kyuParticipant->rank_label)->toBe('KYU 7')
        ->and($kyuParticipant->isKyuRank())->toBeTrue()
        ->and($kyuParticipant->isYudansha())->toBeFalse();

    $this->actingAs($this->admin)->post('/admin/master/peserta', [
        'name' => 'Kenshi Pemula',
        'email' => 'pemula@perkemi.test',
        'origin' => 'Jawa Timur / Kota Surabaya',
        'dan_level' => 'KYU 8 (Pemula)',
    ])->assertSessionHasNoErrors();

    $pemula = Participant::where('email', 'pemula@perkemi.test')->firstOrFail();
    expect($pemula->dan_rank)->toBe('KYU 8 (Pemula)')
        ->and($pemula->rank_label)->toBe('KYU 8 (Pemula)');

    $this->actingAs($this->admin)->post('/admin/master/peserta', [
        'name' => 'Kenshi Yudansha',
        'email' => 'dan2@perkemi.test',
        'origin' => 'DKI Jakarta',
        'dan_level' => 'II-DAN',
    ])->assertSessionHasNoErrors();

    $danParticipant = Participant::where('email', 'dan2@perkemi.test')->firstOrFail();
    expect($danParticipant->dan_rank)->toBe('II-DAN')
        ->and($danParticipant->dan_level)->toBe(2)
        ->and($danParticipant->rank_label)->toBe('DAN II')
        ->and($danParticipant->isKyuRank())->toBeFalse()
        ->and($danParticipant->isYudansha())->toBeTrue();

    // Update KYU participant to KYU 6 and allow clearing rank to null
    $this->actingAs($this->admin)->post("/admin/master/peserta/{$kyuParticipant->id}", [
        'name' => $kyuParticipant->name,
        'email' => $kyuParticipant->email,
        'origin' => $kyuParticipant->origin,
        'dan_level' => 'KYU 6',
    ])->assertSessionHasNoErrors();

    expect($kyuParticipant->fresh()->dan_rank)->toBe('KYU 6');

    $this->actingAs($this->admin)->post("/admin/master/peserta/{$pemula->id}", [
        'name' => $pemula->name,
        'email' => $pemula->email,
        'origin' => $pemula->origin,
        'dan_level' => '',
    ])->assertSessionHasNoErrors();

    expect($pemula->fresh()->dan_rank)->toBeNull();
});

test('master peserta rejects invalid rank inputs', function () {
    $this->actingAs($this->admin)->post('/admin/master/peserta', [
        'name' => 'Kenshi Invalid',
        'email' => 'invalid-rank@perkemi.test',
        'origin' => 'Jawa Timur',
        'dan_level' => 'KYU 99',
    ])->assertSessionHasErrors('dan_level');

    $this->assertDatabaseMissing('participants', ['email' => 'invalid-rank@perkemi.test']);
});

test('master peserta stats and filters distinguish KYU and DAN accurately', function () {
    Participant::create([
        'name' => 'Peserta Kyu 7',
        'email' => 'filter-kyu7@perkemi.test',
        'origin_province' => 'Jawa Timur',
        'dan_rank' => 'KYU 7',
    ]);
    Participant::create([
        'name' => 'Peserta Kyu 8 Pemula',
        'email' => 'filter-pemula@perkemi.test',
        'origin_province' => 'Jawa Timur',
        'dan_rank' => 'KYU 8 (Pemula)',
    ]);
    Participant::create([
        'name' => 'Peserta Dan I',
        'email' => 'filter-dan1@perkemi.test',
        'origin_province' => 'DKI Jakarta',
        'dan_rank' => 'I-DAN',
    ]);
    Participant::create([
        'name' => 'Peserta Dan II',
        'email' => 'filter-dan2@perkemi.test',
        'origin_province' => 'DKI Jakarta',
        'dan_rank' => 'II-DAN',
    ]);

    $this->actingAs($this->admin)->get('/admin/master/peserta')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Participants/Index')
            ->where('stats.total_participants', 4)
            ->where('stats.yudansha_count', 2)
            ->where('stats.kyusha_count', 2)
        );

    $this->actingAs($this->admin)->get('/admin/master/peserta?dan_level=ALL_KYU')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('participants.data', 2)
        );

    $this->actingAs($this->admin)->get('/admin/master/peserta?dan_level=ALL_DAN')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('participants.data', 2)
        );

    $this->actingAs($this->admin)->get('/admin/master/peserta?dan_level=KYU+7')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('participants.data', 1)
            ->where('participants.data.0.email', 'filter-kyu7@perkemi.test')
            ->where('participants.data.0.rank_label', 'KYU 7')
        );

    // Filtering I-DAN must not match II-DAN
    $this->actingAs($this->admin)->get('/admin/master/peserta?dan_level=I-DAN')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('participants.data', 1)
            ->where('participants.data.0.email', 'filter-dan1@perkemi.test')
            ->where('participants.data.0.rank_label', 'DAN I')
        );
});

test('master peserta csv template, import, and export support KYU and DAN ranks', function () {
    $templateResponse = $this->actingAs($this->admin)->get('/admin/master/peserta/format-impor');
    $templateResponse->assertOk();
    expect($templateResponse->streamedContent())->toContain('KYU 7');

    $csvContent = implode("\n", [
        'kenshi_id,name,email,phone,dan_level,origin,dojo,track_code,admin_notes',
        'KNS-KYU-01,Ani Kyu Enam,ani.kyu6@perkemi.test,081111111,KYU-6,Jawa Timur,Dojo Ketabang,,',
        'KNS-KYU-02,Budi Pemula,budi.pemula@perkemi.test,081222222,KYU 8 (Pemula),Jawa Timur,Dojo Ketabang,,',
        'KNS-DAN-01,Candra Dan Tiga,candra.dan3@perkemi.test,081333333,3,DKI Jakarta,Dojo Pusat,,',
    ]);

    $file = UploadedFile::fake()->createWithContent('peserta.csv', $csvContent);

    $this->actingAs($this->admin)->post('/admin/master/peserta/impor', [
        'file' => $file,
    ])->assertSessionHasNoErrors();

    expect(Participant::where('email', 'ani.kyu6@perkemi.test')->value('dan_rank'))->toBe('KYU 6')
        ->and(Participant::where('email', 'budi.pemula@perkemi.test')->value('dan_rank'))->toBe('KYU 8 (Pemula)')
        ->and(Participant::where('email', 'candra.dan3@perkemi.test')->value('dan_rank'))->toBe('III-DAN');

    $exportResponse = $this->actingAs($this->admin)->get('/admin/master/peserta/ekspor?dan_level=ALL_KYU');
    $exportResponse->assertOk();
    $exportedCsv = $exportResponse->streamedContent();
    expect($exportedCsv)->toContain('KYU 6')
        ->toContain('KYU 8 (Pemula)')
        ->not->toContain('DAN III');
});

test('admin can create a new KYU participant directly within an event', function () {
    $event = Event::create([
        'title' => 'UKT Kota Surabaya',
        'slug' => 'ukt-kota-surabaya-test',
        'start_date' => '2026-10-10',
        'end_date' => '2026-10-11',
        'place' => 'Surabaya',
        'organizer' => 'PERKEMI Surabaya',
        'event_type' => 'ukt',
        'status' => 'active',
    ]);
    $track = ParticipantTrack::create([
        'event_id' => $event->id,
        'code' => 'KYU-6',
        'name' => 'Ujian Ke Tingkat Kyu 6',
        'color' => '#0B63CE',
        'is_active' => true,
    ]);

    $this->actingAs($this->admin)->post("/admin/event/{$event->id}/peserta-baru", [
        'name' => 'Kenshi UKT Baru',
        'email' => 'ukt-baru@perkemi.test',
        'origin' => 'Jawa Timur',
        'dojo' => 'Dojo Surabaya',
        'dan_level' => 'KYU 7',
        'participant_track_id' => $track->id,
        'rotation_group' => 'A1',
        'admin_status' => 'verified',
    ])->assertSessionHasNoErrors();

    $participant = Participant::where('email', 'ukt-baru@perkemi.test')->firstOrFail();
    expect($participant->dan_rank)->toBe('KYU 7')
        ->and($participant->rank_label)->toBe('KYU 7');
});

test('soft-deleted participant can be re-registered via event peserta-baru and master peserta', function () {
    $event = Event::create([
        'title' => 'UKT Surabaya Ke-4',
        'slug' => 'ukt-surabaya-ke-4-restore-test',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-02',
        'place' => 'Surabaya',
        'organizer' => 'PERKEMI Surabaya',
        'event_type' => 'ukt',
        'status' => 'active',
    ]);
    $track = ParticipantTrack::create([
        'event_id' => $event->id,
        'code' => 'KYU-6',
        'name' => 'Ujian Ke Tingkat Kyu 6',
        'color' => '#0B63CE',
        'is_active' => true,
    ]);

    $deleted = Participant::create([
        'name' => 'Clairine Lama',
        'email' => 'kenshi.263130127002@ukt.perkemi-surabaya.id',
        'kenshi_id_number' => '26.3.13.01.27.002',
        'origin_province' => 'Jawa Timur',
    ]);
    $deleted->delete();

    $this->actingAs($this->admin)->post("/admin/event/{$event->id}/peserta-baru", [
        'name' => 'Clairine Beatrix Elena Lauren',
        'email' => 'clairinebeatrix@ukt.perkemi-surabaya.id',
        'kenshi_id' => '26.3.13.01.27.002',
        'origin' => 'Jawa Timur / Surabaya',
        'dojo' => 'Petra Surabaya',
        'dan_level' => 'KYU 7',
        'participant_track_id' => $track->id,
        'rotation_group' => 'A1',
        'admin_status' => 'verified',
    ])->assertSessionHasNoErrors();

    $restored = Participant::findOrFail($deleted->id);
    expect($restored->deleted_at)->toBeNull()
        ->and($restored->name)->toBe('Clairine Beatrix Elena Lauren')
        ->and($restored->email)->toBe('clairinebeatrix@ukt.perkemi-surabaya.id');
});

test('event rundown sessionTypes excludes KEHADIRAN_AWAL and prevents accidental 403', function () {
    EventSessionType::firstOrCreate(['code' => 'KEHADIRAN_AWAL'], ['name' => 'Registrasi & Kehadiran Awal']);
    EventSessionType::firstOrCreate(['code' => 'PLENO'], ['name' => 'Upacara Tradisi & Pleno']);

    $event = Event::create([
        'title' => 'UKT Rundown Test',
        'slug' => 'ukt-rundown-test',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-02',
        'place' => 'Surabaya',
        'organizer' => 'PERKEMI Surabaya',
        'event_type' => 'ukt',
        'status' => 'active',
    ]);

    $this->actingAs($this->admin)->get("/admin/rundown?event_id={$event->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('sessionTypes', fn ($types) => collect($types)->every(
                fn ($t) => ! in_array($t['code'], ['KEHADIRAN_AWAL', 'KEHADIRAN_HARIAN'], true)
            ))
        );

    $awalType = EventSessionType::where('code', 'KEHADIRAN_AWAL')->firstOrFail();

    $this->actingAs($this->admin)->post("/admin/event/{$event->id}/sesi", [
        'day_number' => 1,
        'session_number' => 'Sesi 1',
        'event_session_type_id' => $awalType->id,
        'start_time' => '08:00',
        'end_time' => '09:00',
        'duration_jp' => 1,
        'topic' => 'Sesi Uji',
        'status' => 'scheduled',
    ])->assertSessionHasErrors('event_session_type_id');
});

test('creating participant with NIK auto-provisions portal account using NIK as username and password', function () {
    $this->actingAs($this->admin)->post('/admin/master/peserta', [
        'name' => 'Kenshi Login NIK',
        'email' => 'login-nik@perkemi.test',
        'kenshi_id' => '26.3.13.01.99.001',
        'origin' => 'Jawa Timur / Surabaya',
        'dan_level' => 'KYU 7',
    ])->assertSessionHasNoErrors();

    $participant = Participant::where('email', 'login-nik@perkemi.test')->firstOrFail();
    expect($participant->user_id)->not->toBeNull();

    auth()->logout();

    $this->post('/login', [
        'email' => '26.3.13.01.99.001',
        'password' => '26.3.13.01.99.001',
    ])->assertRedirect('/event-saya');

    $this->assertAuthenticatedAs($participant->user);
});
