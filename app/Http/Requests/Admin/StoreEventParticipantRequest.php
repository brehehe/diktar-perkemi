<?php

namespace App\Http\Requests\Admin;

use App\Models\Participant;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreEventParticipantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('event'));
    }

    public function rules(): array
    {
        $event = $this->route('event');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('participants', 'email')->whereNull('deleted_at')],
            'kenshi_id' => ['nullable', 'string', 'max:50', Rule::unique('participants', 'kenshi_id_number')->whereNull('deleted_at')],
            'phone' => ['nullable', 'string', 'max:50'],
            'origin' => ['required', 'string', 'max:255'],
            'dojo' => ['nullable', 'string', 'max:255'],
            'dan_level' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! Participant::isValidRankInput($value)) {
                        $fail('Tingkatan harus berupa KYU 1–8 (atau KYU 8 Pemula) maupun I–VIII DAN.');
                    }
                },
            ],
            'participant_track_id' => ['required', Rule::exists('participant_tracks', 'id')->where(fn ($query) => $query->whereNull('event_id')->orWhere('event_id', $event->id))],
            'rotation_group' => ['nullable', 'in:A1,A2'],
            'admin_status' => ['required', 'in:pending,verified'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'Email sudah terdaftar pada peserta lain.',
            'kenshi_id.unique' => 'Nomor Induk Kenshi (NIK) sudah terdaftar pada peserta lain.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $kenshiId = trim((string) $this->input('kenshi_id'));
        $rawRank = $this->filled('dan_level') ? $this->input('dan_level') : $this->input('dan_rank');
        $trimmedRank = is_scalar($rawRank) ? trim((string) $rawRank) : $rawRank;

        $this->merge([
            'kenshi_id' => $kenshiId === '' ? null : Str::upper($kenshiId),
            'dan_level' => $trimmedRank === '' ? null : $trimmedRank,
        ]);
    }
}
