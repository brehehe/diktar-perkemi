<?php

namespace App\Http\Resources\Api\V1;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ElpjEventResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $budgetLines = $this->budgetLines();
        $expenseTransactions = $this->finances->where('type', 'expense')->values();
        $incomeTransactions = $this->finances->where('type', 'income')->values();
        $participants = $this->eventParticipants;
        $passedParticipants = $participants->where('graduation_status', 'passed')->count();

        return [
            'source' => (string) config('elpj.source'),
            'external_id' => (string) $this->id,
            'slug' => $this->slug,
            'event_type' => $this->event_type,
            'title' => $this->title,
            'description' => $this->description,
            'location' => $this->location,
            'organizer' => $this->organizer,
            'status' => $this->normalizedStatus(),
            'starts_on' => $this->start_date?->toDateString(),
            'ends_on' => $this->end_date?->toDateString(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'mandate' => $this->mandatePayload(),
            'planning' => [
                'activity_type' => $this->isUkt() ? 'UJIAN' : 'PENATARAN',
                'objective' => $this->description ?: 'Melaksanakan kegiatan sesuai mandat dan program kerja PERKEMI.',
                'output' => $this->isUkt()
                    ? 'Ujian kenaikan tingkat kenshi terlaksana dan hasil peserta terdokumentasi.'
                    : 'Penataran pelatih, penguji, dan wasit terlaksana sesuai kurikulum.',
                'outcome' => $this->isUkt()
                    ? 'Kompetensi dan kenaikan tingkat kenshi terukur melalui hasil ujian.'
                    : 'Kompetensi pelatih, penguji, dan wasit meningkat dan terstandardisasi.',
                'target_participants' => max(1, (int) ($this->quota ?: $participants->count())),
                'resources' => array_values(array_filter([
                    $this->organizer,
                    $this->location,
                    $this->learning_method,
                ])),
                'risks' => [[
                    'risk' => 'Perubahan data pelaksanaan belum tersinkron ke e-LPJ.',
                    'mitigation' => 'Sinkronisasi API otomatis dan pemeriksaan akhir sebelum LPJ diajukan.',
                ]],
            ],
            'budget' => [
                'currency' => 'IDR',
                'derived_from_actuals' => $this->budgets->where('type', 'expense')->isEmpty(),
                'lines' => $budgetLines,
                'total' => $budgetLines->sum('subtotal'),
            ],
            'sessions' => $this->sessions->map(fn ($session): array => [
                'external_id' => (string) $session->id,
                'title' => $session->topic,
                'description' => $session->subtopic,
                'location' => $session->room ?: $this->location,
                'starts_at' => $this->sessionDateTime($session->date, $session->start_time),
                'ends_at' => $this->sessionDateTime($session->date, $session->end_time, $session->start_time),
                'status' => $session->status,
            ])->values(),
            'participants' => $participants->map(function ($eventParticipant): array {
                $participant = $eventParticipant->participant;

                return [
                    'external_id' => (string) $eventParticipant->id,
                    'name' => $participant?->name ?: 'Peserta #'.$eventParticipant->id,
                    'email' => $participant?->email,
                    'phone' => $participant?->phone,
                    'organization' => $participant?->origin_dojo ?: $participant?->origin_city ?: $participant?->origin_province,
                    'attendance_status' => $this->attendanceStatus($eventParticipant->attendance_status),
                    'metadata' => [
                        'participant_id' => $eventParticipant->participant_id,
                        'track_code' => $eventParticipant->track_code,
                        'graduation_status' => $eventParticipant->graduation_status,
                        'score_theory' => $eventParticipant->score_theory,
                        'score_practice' => $eventParticipant->score_practice,
                        'certificate_number' => $eventParticipant->certificate_number,
                    ],
                ];
            })->values(),
            'transactions' => $expenseTransactions->map(fn ($finance): array => [
                'external_id' => (string) $finance->id,
                'reference_number' => sprintf('EVT-%s-FIN-%s', $this->id, $finance->id),
                'account_code' => Str::upper((string) $finance->category),
                'description' => $finance->description,
                'transaction_date' => $finance->occurred_on?->toDateString() ?: $this->end_date?->toDateString(),
                'amount' => (float) $finance->amount,
                'currency' => 'IDR',
            ])->values(),
            'execution_records' => $this->activityRecords->map(fn ($record): array => [
                'external_id' => (string) $record->id,
                'title' => $record->title,
                'details' => $record->notes,
                'type' => $record->kind ?: $record->activity_type,
                'occurred_at' => ($record->occurred_on ?: $this->end_date)?->toDateString(),
            ])->values(),
            'summary' => [
                'registered_participants' => $participants->count(),
                'passed_participants' => $passedParticipants,
                'sessions' => $this->sessions->count(),
                'attendance_records' => (int) $this->attendances_count,
                'expense_total' => (float) $expenseTransactions->sum('amount'),
                'income_total' => (float) $incomeTransactions->sum('amount'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function mandatePayload(): array
    {
        $number = $this->mandate?->letter_number ?: $this->extractMandateNumber();

        return [
            'number' => $number ?: sprintf('%s-EVENT-%s', config('elpj.source'), $this->id),
            'title' => $this->mandate?->title ?: 'Mandat '.$this->title,
            'description' => $this->mandate?->source_references
                ? implode("\n", $this->mandate->source_references)
                : $this->description,
            'issued_at' => ($this->mandate?->issued_at ?: $this->start_date)?->toDateString(),
            'expires_at' => ($this->mandate?->valid_until ?: $this->end_date)?->toDateString(),
        ];
    }

    private function extractMandateNumber(): ?string
    {
        if (! preg_match('/(?:No\.?\s*)?([0-9]{2,}\/[A-Z0-9.-]+(?:\/[A-Z0-9.-]+)+\/[0-9]{4})/iu', (string) $this->description, $matches)) {
            return null;
        }

        return Str::upper($matches[1]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function budgetLines(): Collection
    {
        $plannedExpenses = $this->budgets->where('type', 'expense')->values();

        if ($plannedExpenses->isNotEmpty()) {
            return $plannedExpenses->map(fn ($line, int $index): array => [
                'line_number' => $index + 1,
                'account_code' => Str::upper((string) $line->category),
                'description' => $line->item_name,
                'quantity' => (float) $line->quantity,
                'unit' => $line->unit,
                'unit_cost' => (float) $line->unit_price,
                'subtotal' => (float) $line->amount,
            ]);
        }

        return $this->finances
            ->where('type', 'expense')
            ->groupBy('category')
            ->values()
            ->map(function (Collection $items, int $index): array {
                $first = $items->first();
                $total = (float) $items->sum('amount');

                return [
                    'line_number' => $index + 1,
                    'account_code' => Str::upper((string) $first->category),
                    'description' => $first->categoryMaster?->name ?: Str::headline((string) $first->category),
                    'quantity' => 1,
                    'unit' => 'paket',
                    'unit_cost' => $total,
                    'subtotal' => $total,
                ];
            });
    }

    private function sessionDateTime(mixed $date, ?string $time, ?string $startsAt = null): ?string
    {
        if ($date === null || $time === null) {
            return null;
        }

        $dateString = $date->toDateString();
        $value = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $dateString.' '.substr($time, 0, 5).':00', config('app.timezone'));

        if ($startsAt !== null && substr($time, 0, 5) <= substr($startsAt, 0, 5)) {
            $value = $value->addDay();
        }

        return $value->toIso8601String();
    }

    private function attendanceStatus(?string $status): string
    {
        return match (Str::lower((string) $status)) {
            'present', 'hadir', 'attended', 'complete', 'completed' => 'PRESENT',
            'absent', 'tidak_hadir', 'no_show' => 'ABSENT',
            'excused', 'izin' => 'EXCUSED',
            default => 'REGISTERED',
        };
    }

    private function normalizedStatus(): string
    {
        if (in_array($this->status, ['cancelled', 'canceled'], true)) {
            return 'cancelled';
        }

        if ($this->end_date?->endOfDay()->isPast()) {
            return 'completed';
        }

        return $this->status;
    }
}
