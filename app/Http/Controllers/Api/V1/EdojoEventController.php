<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CbtExamAttempt;
use App\Models\Event;
use App\Models\EventParticipant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EdojoEventController extends Controller
{
    public function index(): JsonResponse
    {
        $events = Event::query()
            ->withCount('eventParticipants')
            ->orderByDesc('start_date')
            ->get(['id', 'title', 'slug', 'type', 'start_date', 'end_date', 'location', 'status']);

        return response()->json([
            'source' => 'prodas.smart-perkemi.id',
            'events' => $events,
        ]);
    }

    public function scores(Request $request, string $slug): JsonResponse
    {
        $event = Event::where('slug', $slug)->firstOrFail();

        $eventParticipants = EventParticipant::query()
            ->where('event_id', $event->id)
            ->with(['participant', 'assessments'])
            ->get();

        $cbtAttempts = CbtExamAttempt::query()
            ->where('event_id', $event->id)
            ->with('package:id,title,exam_type')
            ->get()
            ->groupBy('participant_id');

        $records = $eventParticipants->map(function (EventParticipant $ep) use ($cbtAttempts): array {
            $participant = $ep->participant;
            $participantCbt = $participant
                ? ($cbtAttempts->get($participant->id) ?? collect())->map(fn (CbtExamAttempt $a): array => [
                    'package_title' => $a->package?->title,
                    'exam_type' => $a->package?->exam_type,
                    'total_score' => $a->total_score !== null ? (float) $a->total_score : null,
                    'is_passed' => (bool) $a->is_passed,
                    'submitted_at' => $a->submitted_at?->toIso8601String(),
                ])->values()->all()
                : [];

            return [
                'event_participant_id' => $ep->id,
                'track_code' => $ep->track_code,
                'graduation_status' => $ep->graduation_status,
                'attendance_status' => $ep->attendance_status,
                'score_theory' => $ep->score_theory !== null ? (float) $ep->score_theory : null,
                'score_practice' => $ep->score_practice !== null ? (float) $ep->score_practice : null,
                'final_grade' => $ep->final_grade,
                'certificate_number' => $ep->certificate_number,
                'participant' => $participant ? [
                    'id' => $participant->id,
                    'name' => $participant->name,
                    'kenshi_id_number' => $participant->kenshi_id_number,
                    'dan_rank' => $participant->dan_rank,
                    'origin_dojo' => $participant->origin_dojo,
                    'origin_city' => $participant->origin_city,
                    'origin_province' => $participant->origin_province,
                    'birth_date' => $participant->birth_date?->toDateString(),
                ] : null,
                'assessments' => $ep->assessments->map(fn ($ass): array => [
                    'category' => $ass->category,
                    'subtotal_dasar' => $ass->subtotal_dasar !== null ? (float) $ass->subtotal_dasar : null,
                    'subtotal_pribadi' => $ass->subtotal_pribadi !== null ? (float) $ass->subtotal_pribadi : null,
                    'total_score' => $ass->total_score !== null ? (float) $ass->total_score : null,
                    'is_passed' => (bool) $ass->is_passed,
                    'examiner_name' => $ass->examiner_name,
                    'scores' => $ass->scores,
                ])->values()->all(),
                'cbt_attempts' => $participantCbt,
            ];
        })->values();

        return response()->json([
            'source' => 'prodas.smart-perkemi.id',
            'event' => [
                'id' => $event->id,
                'title' => $event->title,
                'slug' => $event->slug,
                'type' => $event->type,
                'start_date' => $event->start_date?->toDateString(),
                'end_date' => $event->end_date?->toDateString(),
                'location' => $event->location,
            ],
            'records' => $records,
        ]);
    }
}
