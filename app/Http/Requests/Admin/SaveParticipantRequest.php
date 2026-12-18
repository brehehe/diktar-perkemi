<?php

namespace App\Http\Requests\Admin;

use App\Models\Participant;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SaveParticipantRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isAdmin() || in_array($user->role, ['Diktar', 'Penyelenggara'], true));
    }

    public function rules(): array
    {
        $participant = $this->route('participant');

        return [
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('participants', 'email')->ignore($participant)->whereNull('deleted_at')],
            'kenshi_id' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('participants', 'kenshi_id_number')->ignore($participant)->whereNull('deleted_at'),
            ],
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
            'admin_notes' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'remove_photo' => ['nullable', 'boolean'],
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
