<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ElpjEventResource;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ElpjEventController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ElpjEventResource::collection(
            $this->query()->orderBy('start_date')->get(),
        )->additional($this->meta());
    }

    public function show(Event $event): ElpjEventResource
    {
        abort_unless($this->isAllowed($event), 404);

        return (new ElpjEventResource($this->query()->findOrFail($event->getKey())))
            ->additional($this->meta());
    }

    /** @return Builder<Event> */
    private function query(): Builder
    {
        return Event::query()
            ->when(
                config('elpj.allowed_event_types'),
                fn (Builder $query, array $types): Builder => $query->whereIn('event_type', $types),
            )
            ->with([
                'mandate',
                'sessions' => fn ($query) => $query->where('is_hidden', false),
                'eventParticipants.participant',
                'budgets.categoryMaster',
                'finances.categoryMaster',
                'activityRecords',
                'assessments',
            ])
            ->withCount(['attendances']);
    }

    private function isAllowed(Event $event): bool
    {
        $types = config('elpj.allowed_event_types', []);

        return $types === [] || in_array($event->event_type, $types, true);
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        return [
            'meta' => [
                'contract_version' => config('elpj.contract_version'),
                'source' => config('elpj.source'),
                'generated_at' => now()->toIso8601String(),
            ],
        ];
    }
}
