<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Participant extends Model
{
    use HasFactory, SoftDeletes;

    /** @var array<int, string> */
    public const KYU_RANKS = [
        'KYU 8 (Pemula)',
        'KYU 8',
        'KYU 7',
        'KYU 6',
        'KYU 5',
        'KYU 4',
        'KYU 3',
        'KYU 2',
        'KYU 1',
    ];

    /** @var array<int, string> */
    public const DAN_RANKS = [
        'I-DAN',
        'II-DAN',
        'III-DAN',
        'IV-DAN',
        'V-DAN',
        'VI-DAN',
        'VII-DAN',
        'VIII-DAN',
    ];

    /** @var array<int, string> */
    private const ARABIC_TO_ROMAN_DAN = [
        1 => 'I',
        2 => 'II',
        3 => 'III',
        4 => 'IV',
        5 => 'V',
        6 => 'VI',
        7 => 'VII',
        8 => 'VIII',
    ];

    /** @var array<string, int> */
    private const ROMAN_TO_ARABIC_DAN = [
        'I' => 1,
        'II' => 2,
        'III' => 3,
        'IV' => 4,
        'V' => 5,
        'VI' => 6,
        'VII' => 7,
        'VIII' => 8,
    ];

    protected $fillable = [
        'event_id',
        'user_id',
        'name',
        'kenshi_id_number',
        'kenshi_id',
        'email',
        'phone',
        'origin_province',
        'origin_city',
        'origin',
        'origin_dojo',
        'dojo',
        'dan_rank',
        'dan_level',
        'birth_date',
        'birth_place',
        'gender',
        'address',
        'occupation',
        'occupation_phone',
        'last_certificate',
        'last_certificate_number',
        'target_certification',
        'simperkemi_data',
        'photo_path',
        'notes',
        'admin_notes',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'simperkemi_data' => 'array',
    ];

    protected $appends = [
        'kenshi_id',
        'origin',
        'dojo',
        'admin_notes',
        'dan_level',
        'dan_roman',
        'rank_label',
        'photo_url',
    ];

    /**
     * Event this participant belongs to (nullable for national/master diktar).
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function eventParticipants(): HasMany
    {
        return $this->hasMany(EventParticipant::class);
    }

    public function latestEventParticipant(): HasOne
    {
        return $this->hasOne(EventParticipant::class)->latestOfMany();
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_participants')
            ->withPivot([
                'id',
                'track_code',
                'rotation_group',
                'admin_status',
                'attendance_status',
                'attendance_records',
                'graduation_status',
                'certificate_number',
                'certificate_issued_at',
                'transcript_number',
                'transcript_issued_at',
                'score_theory',
                'score_practice',
                'evaluation_notes',
                'has_seen_welcome',
            ])
            ->withTimestamps();
    }

    public function registrationForms(): HasMany
    {
        return $this->hasMany(EventRegistrationForm::class);
    }

    public function integrityPacts(): HasMany
    {
        return $this->hasMany(EventIntegrityPact::class);
    }

    public function latestIntegrityPact(): HasOne
    {
        return $this->hasOne(EventIntegrityPact::class)->latestOfMany();
    }

    public function getKenshiIdAttribute(): ?string
    {
        return $this->kenshi_id_number;
    }

    public function setKenshiIdAttribute(?string $value): void
    {
        $this->kenshi_id_number = $value;
    }

    public function setKenshiIdNumberAttribute(?string $value): void
    {
        $normalizedValue = trim((string) $value);

        $this->attributes['kenshi_id_number'] = $normalizedValue === ''
            ? null
            : Str::upper($normalizedValue);
    }

    public function getOriginAttribute(): string
    {
        if ($this->origin_province && $this->origin_city) {
            return "{$this->origin_province} / {$this->origin_city}";
        }

        return $this->origin_province ?? $this->origin_city ?? '-';
    }

    public function setOriginAttribute(?string $value): void
    {
        if ($value && str_contains($value, '/')) {
            $parts = explode('/', $value, 2);
            $this->attributes['origin_province'] = trim($parts[0]);
            $this->attributes['origin_city'] = trim($parts[1]);
        } else {
            $this->attributes['origin_province'] = $value;
        }
    }

    public function getDojoAttribute(): ?string
    {
        return $this->origin_dojo;
    }

    public function setDojoAttribute(?string $value): void
    {
        $this->attributes['origin_dojo'] = $value;
    }

    public function getAdminNotesAttribute(): ?string
    {
        return $this->notes;
    }

    public function setAdminNotesAttribute(?string $value): void
    {
        $this->attributes['notes'] = $value;
    }

    /**
     * Ensure a portal User account (role: Peserta) is linked for this participant when NIK and email exist.
     */
    public function ensurePortalAccount(): ?User
    {
        if ($this->user_id || empty($this->email) || empty($this->kenshi_id_number)) {
            return $this->user;
        }

        $nik = trim((string) $this->kenshi_id_number);
        $user = User::query()->where('email', $this->email)->first();

        if (! $user) {
            $user = User::create([
                'name' => $this->name,
                'email' => $this->email,
                'password' => Hash::make($nik),
                'role' => 'Peserta',
                'email_verified_at' => now(),
            ]);
        } elseif ($user->role !== 'Peserta' || $user->participants()->exists()) {
            return null;
        }

        $this->update(['user_id' => $user->id]);

        return $user;
    }

    /**
     * Restore a matching soft-deleted participant (by email or kenshi_id_number) or create a new one.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function restoreOrCreate(array $attributes): self
    {
        $email = $attributes['email'] ?? null;
        $kenshiId = $attributes['kenshi_id_number'] ?? null;

        $trashed = self::onlyTrashed()
            ->where(function (Builder $query) use ($email, $kenshiId): void {
                if ($email) {
                    $query->where('email', $email);
                }
                if ($kenshiId) {
                    if ($email) {
                        $query->orWhere('kenshi_id_number', $kenshiId);
                    } else {
                        $query->where('kenshi_id_number', $kenshiId);
                    }
                }
            })
            ->first();

        if ($trashed) {
            $trashed->restore();
            $trashed->update($attributes);

            return $trashed->refresh();
        }

        return self::create($attributes);
    }

    /**
     * Normalize any supported KYU or DAN rank input into canonical storage format.
     */
    public static function normalizeRank(int|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) preg_replace('/\s+/', ' ', (string) $value));
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            $num = (int) $trimmed;
            if ($num < 1 || $num > 10) {
                return null;
            }

            return isset(self::ARABIC_TO_ROMAN_DAN[$num])
                ? self::ARABIC_TO_ROMAN_DAN[$num].'-DAN'
                : "{$num}-DAN";
        }

        $upper = Str::upper($trimmed);

        if (preg_match('/^KYU[-\s]?8\s*\(?PEMULA\)?$/', $upper)) {
            return 'KYU 8 (Pemula)';
        }

        if (preg_match('/^KYU[-\s]?([1-8])$/', $upper, $matches) || preg_match('/^([1-8])[-\s]?KYU$/', $upper, $matches)) {
            return 'KYU '.$matches[1];
        }

        if (
            preg_match('/^(I|II|III|IV|V|VI|VII|VIII|10|[1-9])(?:\s*-\s*|\s+)DAN$/', $upper, $matches)
            || preg_match('/^DAN(?:\s*-\s*|\s+)(I|II|III|IV|V|VI|VII|VIII|10|[1-9])$/', $upper, $matches)
        ) {
            $token = $matches[1];
            if (ctype_digit($token)) {
                $num = (int) $token;

                return isset(self::ARABIC_TO_ROMAN_DAN[$num])
                    ? self::ARABIC_TO_ROMAN_DAN[$num].'-DAN'
                    : "{$num}-DAN";
            }

            return $token.'-DAN';
        }

        return null;
    }

    /**
     * Determine whether the participant holds a KYU rank.
     */
    public function isKyuRank(): bool
    {
        return (bool) ($this->dan_rank && preg_match('/\bKYU\b/i', $this->dan_rank));
    }

    /**
     * Determine whether the participant holds a DAN rank (Yudansha).
     */
    public function isYudansha(): bool
    {
        if (! $this->dan_rank || $this->isKyuRank()) {
            return false;
        }

        return is_numeric(trim($this->dan_rank)) || (bool) preg_match('/\bDAN\b/i', $this->dan_rank);
    }

    /**
     * Determine whether an incoming rank input is valid (or empty).
     */
    public static function isValidRankInput(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return self::normalizeRank($value) !== null;
    }

    /**
     * Filter participants by KYU or DAN rank filter value.
     */
    public function scopeWithRankFilter(Builder $query, string $filter, string $likeOp = 'like'): Builder
    {
        $trimmed = trim($filter);
        if ($trimmed === '') {
            return $query;
        }

        $upper = Str::upper($trimmed);

        if ($upper === 'ALL_KYU') {
            return $query->whereRaw("UPPER(dan_rank) LIKE '%KYU%'");
        }

        if ($upper === 'ALL_DAN') {
            return $query->whereNotNull('dan_rank')
                ->whereRaw("UPPER(dan_rank) NOT LIKE '%KYU%'");
        }

        $normalized = self::normalizeRank($trimmed);
        if ($normalized === null) {
            return $query->where('dan_rank', $likeOp, "%{$trimmed}%");
        }

        if (Str::startsWith($normalized, 'KYU')) {
            return $query->whereRaw('UPPER(dan_rank) = ?', [Str::upper($normalized)]);
        }

        $roman = str_replace('-DAN', '', $normalized);
        $arabic = self::ROMAN_TO_ARABIC_DAN[$roman] ?? $roman;
        $variants = array_values(array_unique([
            $normalized,
            "{$roman} DAN",
            "{$arabic}-DAN",
            "{$arabic} DAN",
            (string) $arabic,
        ]));

        return $query->where(function (Builder $q) use ($variants): void {
            foreach ($variants as $idx => $variant) {
                if ($idx === 0) {
                    $q->whereRaw('UPPER(dan_rank) = ?', [Str::upper($variant)]);
                } else {
                    $q->orWhereRaw('UPPER(dan_rank) = ?', [Str::upper($variant)]);
                }
            }
        });
    }

    public function getDanLevelAttribute(): ?int
    {
        if (! $this->dan_rank || $this->isKyuRank()) {
            return null;
        }
        if (is_numeric($this->dan_rank)) {
            return (int) $this->dan_rank;
        }

        $clean = strtoupper(trim((string) preg_replace('/(?:\s*-\s*|\s+)DAN$/iu', '', trim($this->dan_rank))));

        return self::ROMAN_TO_ARABIC_DAN[$clean] ?? ((int) filter_var($clean, FILTER_SANITIZE_NUMBER_INT) ?: null);
    }

    public function setDanLevelAttribute(int|string|null $value): void
    {
        $normalized = self::normalizeRank($value);
        if ($normalized !== null) {
            $this->attributes['dan_rank'] = $normalized;

            return;
        }

        $trimmed = trim((string) $value);
        $this->attributes['dan_rank'] = $trimmed === '' ? null : $trimmed;
    }

    public function getDanRomanAttribute(): ?string
    {
        if (! $this->dan_rank) {
            return null;
        }

        $cleaned = trim((string) preg_replace('/(?:\s*-\s*|\s+)DAN$/iu', '', trim($this->dan_rank)));
        $arabicToRoman = [
            '1' => 'I',
            '2' => 'II',
            '3' => 'III',
            '4' => 'IV',
            '5' => 'V',
            '6' => 'VI',
            '7' => 'VII',
            '8' => 'VIII',
        ];

        return $arabicToRoman[$cleaned] ?? $cleaned;
    }

    public function getRankLabelAttribute(): ?string
    {
        if (! $this->dan_rank) {
            return null;
        }

        if ($this->isKyuRank()) {
            return self::normalizeRank($this->dan_rank) ?? trim($this->dan_rank);
        }

        $roman = $this->dan_roman;

        return $roman ? "DAN {$roman}" : trim($this->dan_rank);
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (empty($this->photo_path)) {
            return null;
        }

        if (Str::startsWith($this->photo_path, ['http://', 'https://', '/'])) {
            return $this->photo_path;
        }

        return Storage::disk('public')->url($this->photo_path);
    }
}
