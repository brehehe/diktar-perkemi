<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\EventActivityRecord;
use App\Models\EventFinance;
use App\Models\EventIntegrityPact;
use App\Models\EventMandate;
use App\Models\EventRegistrationForm;
use App\Models\Material;
use App\Models\Participant;
use App\Models\Setting;
use App\Models\Speaker;
use App\Models\User;
use App\Services\ImageWebpService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MigrateMediaToStorageWebp extends Command
{
    protected $signature = 'media:migrate-to-storage-webp
        {--dry-run : Simulasikan migrasi tanpa mengubah file atau database}
        {--quality=82 : Kualitas kompresi WebP (1-100)}
        {--max-dimension=1920 : Lebar/tinggi maksimal gambar dalam piksel}
        {--delete-public : Hapus file sumber di public/ setelah dipindahkan ke storage}';

    protected $description = 'Pindahkan file database dari public/ ke storage/, kompres & konversi gambar ke WebP, lalu update database otomatis.';

    /** @var array<string, int> */
    private array $stats = [
        'migrated_from_public' => 0,
        'converted_to_webp' => 0,
        'db_updated' => 0,
        'skipped' => 0,
        'missing' => 0,
    ];

    /** @var array<int, string> */
    private array $publicFilesToDelete = [];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $quality = max(10, min(100, (int) $this->option('quality')));
        $maxDimension = max(0, (int) $this->option('max-dimension'));
        $deletePublic = (bool) $this->option('delete-public');

        $this->info($dryRun ? '=== DRY RUN: Simulasi Migrasi Media ke Storage & WebP ===' : '=== Memulai Migrasi Media ke Storage & WebP ===');

        $this->processHeroSettings($dryRun, $quality, $maxDimension);
        $this->processMaterials($dryRun, $quality, $maxDimension);
        $this->processParticipantsAndUsers($dryRun, $quality, $maxDimension);
        $this->processSpeakers($dryRun, $quality, $maxDimension);
        $this->processEventMandates($dryRun);
        $this->processEventBannersAndSignatures($dryRun, $quality, $maxDimension);
        $this->processEventActivities($dryRun, $quality, $maxDimension);
        $this->processEventFinances($dryRun, $quality, $maxDimension);
        $this->processRegistrationFormsAndPacts($dryRun, $quality, $maxDimension);

        if (! $dryRun && $deletePublic && $this->publicFilesToDelete !== []) {
            $deleted = 0;
            foreach (array_unique($this->publicFilesToDelete) as $fullPath) {
                if (is_file($fullPath) && @unlink($fullPath)) {
                    $deleted++;
                }
            }
            $this->info("File lama di public/ yang dihapus: {$deleted}");
        }

        $this->newLine();
        $this->table(
            ['Metrik', 'Jumlah'],
            [
                ['Dipindahkan dari public/ -> storage/', $this->stats['migrated_from_public']],
                ['Dikonversi ke .webp', $this->stats['converted_to_webp']],
                ['Baris database diperbarui', $this->stats['db_updated']],
                ['Dilewati (sudah sesuai / non-gambar)', $this->stats['skipped']],
                ['File tidak ditemukan di disk', $this->stats['missing']],
            ]
        );

        return self::SUCCESS;
    }

    private function processHeroSettings(bool $dryRun, int $quality, int $maxDimension): void
    {
        $keys = ['hero_book_1_image', 'hero_book_2_image', 'hero_book_3_image'];

        foreach ($keys as $key) {
            $setting = Setting::query()->where('key', $key)->first();
            if (! $setting || ! filled($setting->value)) {
                continue;
            }

            $value = trim((string) $setting->value);
            $newValue = $this->migrateOrConvertPublicWebReference(
                $value,
                'hero',
                $dryRun,
                $quality,
                $maxDimension,
                allowDeletePublic: str_starts_with($value, '/images/hero/'),
            );

            if ($newValue !== null && $newValue !== $value) {
                if (! $dryRun) {
                    $setting->update(['value' => $newValue]);
                }
                $this->stats['db_updated']++;
                $this->line("  [settings:{$key}] {$value} -> {$newValue}");
            }
        }
    }

    private function processMaterials(bool $dryRun, int $quality, int $maxDimension): void
    {
        Material::query()->whereNotNull('cover_path')->chunkById(100, function ($materials) use ($dryRun, $quality, $maxDimension): void {
            foreach ($materials as $material) {
                $value = trim((string) $material->cover_path);
                if ($value === '') {
                    continue;
                }

                $keepFullUrl = str_starts_with($value, 'http://') || str_starts_with($value, 'https://');
                $newValue = $this->migrateOrConvertPublicWebReference(
                    $value,
                    'covers',
                    $dryRun,
                    $quality,
                    $maxDimension,
                    allowDeletePublic: ! in_array(ltrim($value, '/'), ['images/cover-1.jpg', 'images/cover-2.jpg', 'images/cover-3.jpg'], true),
                    returnFullUrl: $keepFullUrl,
                );

                if ($newValue !== null && $newValue !== $value) {
                    if (! $dryRun) {
                        $material->update(['cover_path' => $newValue]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [materials#{$material->id}] {$value} -> {$newValue}");
                }
            }
        });
    }

    private function processParticipantsAndUsers(bool $dryRun, int $quality, int $maxDimension): void
    {
        Participant::withTrashed()->whereNotNull('photo_path')->chunkById(100, function ($participants) use ($dryRun, $quality, $maxDimension): void {
            foreach ($participants as $participant) {
                $oldPath = ltrim((string) $participant->photo_path, '/');
                if ($oldPath === '') {
                    continue;
                }

                $newPath = $this->convertDiskImage($oldPath, 'public', $dryRun, $quality, $maxDimension);
                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $participant->update(['photo_path' => $newPath]);
                        if ($participant->user_id) {
                            User::query()->where('id', $participant->user_id)->update(['avatar_path' => $newPath]);
                        }
                        User::query()->where('avatar_path', $oldPath)->update(['avatar_path' => $newPath]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [participants#{$participant->id}] {$oldPath} -> {$newPath}");
                }
            }
        });

        User::query()->whereNotNull('avatar_path')->chunkById(100, function ($users) use ($dryRun, $quality, $maxDimension): void {
            foreach ($users as $user) {
                $oldPath = ltrim((string) $user->avatar_path, '/');
                if ($oldPath === '' || str_starts_with($oldPath, 'http://') || str_starts_with($oldPath, 'https://')) {
                    continue;
                }

                $newPath = $this->convertDiskImage($oldPath, 'public', $dryRun, $quality, $maxDimension);
                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $user->update(['avatar_path' => $newPath]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [users#{$user->id}] {$oldPath} -> {$newPath}");
                }
            }
        });
    }

    private function processSpeakers(bool $dryRun, int $quality, int $maxDimension): void
    {
        Speaker::query()->whereNotNull('avatar_path')->chunkById(100, function ($speakers) use ($dryRun, $quality, $maxDimension): void {
            foreach ($speakers as $speaker) {
                $value = trim((string) $speaker->avatar_path);
                if ($value === '' || str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
                    continue;
                }

                $newPath = $this->convertDiskImage(ltrim($value, '/'), 'public', $dryRun, $quality, $maxDimension);
                if ($newPath !== null && $newPath !== ltrim($value, '/')) {
                    if (! $dryRun) {
                        $speaker->update(['avatar_path' => $newPath]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [speakers#{$speaker->id}] {$value} -> {$newPath}");
                }
            }
        });
    }

    private function processEventMandates(bool $dryRun): void
    {
        EventMandate::query()->whereNotNull('document_path')->chunkById(50, function ($mandates) use ($dryRun): void {
            foreach ($mandates as $mandate) {
                if ($mandate->document_disk !== 'public_path') {
                    $this->stats['skipped']++;

                    continue;
                }

                $relativePublic = ltrim((string) $mandate->document_path, '/');
                $fullPublic = public_path($relativePublic);
                if (! is_file($fullPublic)) {
                    $this->stats['missing']++;
                    $this->warn("  [event_mandates#{$mandate->id}] File public/ tidak ditemukan: {$relativePublic}");

                    continue;
                }

                $targetPath = "event-mandates/{$mandate->event_id}/".basename($relativePublic);
                if (! $dryRun) {
                    $bytes = file_get_contents($fullPublic);
                    if ($bytes !== false) {
                        Storage::disk('local')->put($targetPath, $bytes);
                        $mandate->update([
                            'document_disk' => 'local',
                            'document_path' => $targetPath,
                        ]);
                        $this->publicFilesToDelete[] = $fullPublic;
                    }
                }

                $this->stats['migrated_from_public']++;
                $this->stats['db_updated']++;
                $this->line("  [event_mandates#{$mandate->id}] public/{$relativePublic} -> local:{$targetPath}");
            }
        });
    }

    private function processEventBannersAndSignatures(bool $dryRun, int $quality, int $maxDimension): void
    {
        Event::withTrashed()->chunkById(50, function ($events) use ($dryRun, $quality, $maxDimension): void {
            foreach ($events as $event) {
                $updates = [];

                if (filled($event->banner_path)) {
                    $banner = trim((string) $event->banner_path);
                    $newBanner = $this->migrateOrConvertPublicWebReference($banner, 'banners', $dryRun, $quality, $maxDimension);
                    if ($newBanner !== null && $newBanner !== $banner) {
                        $updates['banner_path'] = $newBanner;
                        $this->line("  [events#{$event->id}.banner_path] {$banner} -> {$newBanner}");
                    }
                }

                $sigSettings = $event->certificate_signature_settings;
                if (is_array($sigSettings) && ! empty($sigSettings['signature_path'])) {
                    $oldSig = ltrim((string) $sigSettings['signature_path'], '/');
                    $newSig = $this->convertDiskImage($oldSig, 'public', $dryRun, max($quality, 90), 1200);
                    if ($newSig !== null && $newSig !== $oldSig) {
                        $sigSettings['signature_path'] = $newSig;
                        $updates['certificate_signature_settings'] = $sigSettings;
                        $this->line("  [events#{$event->id}.signature_path] {$oldSig} -> {$newSig}");
                    }
                }

                if ($updates !== []) {
                    if (! $dryRun) {
                        $event->update($updates);
                    }
                    $this->stats['db_updated']++;
                }
            }
        });
    }

    private function processEventActivities(bool $dryRun, int $quality, int $maxDimension): void
    {
        EventActivityRecord::query()->whereNotNull('file_path')->chunkById(100, function ($records) use ($dryRun, $quality, $maxDimension): void {
            foreach ($records as $record) {
                $oldPath = ltrim((string) $record->file_path, '/');
                $newPath = $this->convertDiskImage($oldPath, 'local', $dryRun, $quality, $maxDimension);

                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $record->update([
                            'file_path' => $newPath,
                            'file_mime' => 'image/webp',
                        ]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [event_activity_records#{$record->id}] {$oldPath} -> {$newPath}");
                }
            }
        });
    }

    private function processEventFinances(bool $dryRun, int $quality, int $maxDimension): void
    {
        EventFinance::query()->whereNotNull('evidence_path')->chunkById(100, function ($finances) use ($dryRun, $quality, $maxDimension): void {
            foreach ($finances as $finance) {
                $oldPath = ltrim((string) $finance->evidence_path, '/');
                $newPath = $this->convertDiskImage($oldPath, 'local', $dryRun, $quality, $maxDimension);

                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $finance->update(['evidence_path' => $newPath]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [event_finances#{$finance->id}] {$oldPath} -> {$newPath}");
                }
            }
        });
    }

    private function processRegistrationFormsAndPacts(bool $dryRun, int $quality, int $maxDimension): void
    {
        EventRegistrationForm::query()->whereNotNull('file_path')->chunkById(100, function ($forms) use ($dryRun, $quality, $maxDimension): void {
            foreach ($forms as $form) {
                $oldPath = ltrim((string) $form->file_path, '/');
                $newPath = $this->convertDiskImage($oldPath, 'public', $dryRun, $quality, $maxDimension);

                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $form->update([
                            'file_path' => $newPath,
                            'file_size' => Storage::disk('public')->size($newPath),
                        ]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [event_registration_forms#{$form->id}] {$oldPath} -> {$newPath}");
                }
            }
        });

        EventIntegrityPact::query()->whereNotNull('file_path')->chunkById(100, function ($pacts) use ($dryRun, $quality, $maxDimension): void {
            foreach ($pacts as $pact) {
                $oldPath = ltrim((string) $pact->file_path, '/');
                $newPath = $this->convertDiskImage($oldPath, 'public', $dryRun, $quality, $maxDimension);

                if ($newPath !== null && $newPath !== $oldPath) {
                    if (! $dryRun) {
                        $pact->update([
                            'file_path' => $newPath,
                            'file_size' => Storage::disk('public')->size($newPath),
                        ]);
                    }
                    $this->stats['db_updated']++;
                    $this->line("  [event_integrity_pacts#{$pact->id}] {$oldPath} -> {$newPath}");
                }
            }
        });
    }

    /**
     * Handle web URLs or /images/... or /storage/... references pointing to public disk.
     */
    private function migrateOrConvertPublicWebReference(
        string $value,
        string $targetDirectory,
        bool $dryRun,
        int $quality,
        int $maxDimension,
        bool $allowDeletePublic = true,
        bool $returnFullUrl = false,
    ): ?string {
        $pathPart = parse_url($value, PHP_URL_PATH) ?: $value;
        $pathPart = '/'.ltrim($pathPart, '/');

        // Case 1: Already in /storage/...
        if (str_starts_with($pathPart, '/storage/')) {
            $relative = ltrim(substr($pathPart, strlen('/storage/')), '/');
            $newRelative = $this->convertDiskImage($relative, 'public', $dryRun, $quality, $maxDimension);
            if ($newRelative === null || $newRelative === $relative) {
                return null;
            }

            return $returnFullUrl ? Storage::disk('public')->url($newRelative) : '/storage/'.$newRelative;
        }

        // Case 2: Located in public/ (e.g. /images/...)
        if (str_starts_with($pathPart, '/images/') || str_starts_with($pathPart, '/pdf/')) {
            $fullPublic = public_path(ltrim($pathPart, '/'));
            if (! is_file($fullPublic)) {
                $this->stats['missing']++;
                $this->warn("  File public/ tidak ditemukan: {$pathPart}");

                return null;
            }

            $baseName = pathinfo($fullPublic, PATHINFO_FILENAME);
            $ext = strtolower(pathinfo($fullPublic, PATHINFO_EXTENSION));
            $targetDirectory = trim($targetDirectory, '/');

            if (in_array($ext, ImageWebpService::IMAGE_EXTENSIONS, true)) {
                $targetRelative = "{$targetDirectory}/{$baseName}.webp";
                if (! $dryRun) {
                    $raw = @file_get_contents($fullPublic);
                    $orientation = ImageWebpService::readExifOrientation($fullPublic);
                    if ($raw === false) {
                        $this->stats['missing']++;

                        return null;
                    }
                    $converted = ImageWebpService::convertRawBytesToWebp($raw, $targetRelative, 'public', $quality, $maxDimension, $orientation);
                    if ($converted === null) {
                        return null;
                    }
                    if ($allowDeletePublic) {
                        $this->publicFilesToDelete[] = $fullPublic;
                    }
                }
                $this->stats['migrated_from_public']++;
                $this->stats['converted_to_webp']++;

                return $returnFullUrl ? Storage::disk('public')->url($targetRelative) : '/storage/'.$targetRelative;
            }

            $targetRelative = "{$targetDirectory}/".basename($fullPublic);
            if (! $dryRun) {
                $raw = @file_get_contents($fullPublic);
                if ($raw !== false) {
                    Storage::disk('public')->put($targetRelative, $raw);
                    if ($allowDeletePublic) {
                        $this->publicFilesToDelete[] = $fullPublic;
                    }
                }
            }
            $this->stats['migrated_from_public']++;

            return $returnFullUrl ? Storage::disk('public')->url($targetRelative) : '/storage/'.$targetRelative;
        }

        $this->stats['skipped']++;

        return null;
    }

    private function convertDiskImage(
        string $relativePath,
        string $disk,
        bool $dryRun,
        int $quality,
        int $maxDimension,
    ): ?string {
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '') {
            return null;
        }

        if (! Storage::disk($disk)->exists($relativePath)) {
            $this->stats['missing']++;

            return null;
        }

        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (! in_array($ext, ImageWebpService::IMAGE_EXTENSIONS, true)) {
            $this->stats['skipped']++;

            return null;
        }

        if ($ext === 'webp') {
            $this->stats['skipped']++;

            return $relativePath;
        }

        $targetPath = preg_replace('/\.[^.]+$/', '', $relativePath).'.webp';

        if (! $dryRun) {
            $converted = ImageWebpService::convertStoredImageToWebp($relativePath, $disk, $quality, $maxDimension, deleteOriginal: true);
            if ($converted === null) {
                return null;
            }
            $targetPath = $converted;
        }

        $this->stats['converted_to_webp']++;

        return $targetPath;
    }
}
