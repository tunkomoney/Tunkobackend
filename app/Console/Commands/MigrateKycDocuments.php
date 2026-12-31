<?php

namespace App\Console\Commands;

use App\Models\Kyc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MigrateKycDocuments extends Command
{
    protected $signature = 'kyc:migrate-documents {--apply : Copy after integrity checks (default is dry-run)}';
    protected $description = 'Dry-run or copy legacy public KYC files into private local storage without deleting originals';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $checked = $copied = $alreadyPrivate = $missing = $conflicts = 0;
        $source = Storage::disk('public');
        $target = Storage::disk('local');

        foreach (Kyc::query()->cursor() as $kyc) {
            foreach (['id_front', 'id_back', 'selfie'] as $field) {
                $path = $kyc->{$field};
                if (!$path) {
                    continue;
                }
                $checked++;
                if (!$this->safeLegacyPath($path)) {
                    $missing++;
                    continue;
                }

                if ($target->exists($path)) {
                    if ($source->exists($path)
                        && !hash_equals(hash('sha256', $source->get($path)), hash('sha256', $target->get($path)))) {
                        $conflicts++;
                    } else {
                        $alreadyPrivate++;
                    }
                    continue;
                }
                if (!$source->exists($path)) {
                    $missing++;
                    continue;
                }

                $sourceBytes = $source->get($path);
                if ($apply) {
                    $target->put($path, $sourceBytes);
                    if (!$target->exists($path) || !hash_equals(hash('sha256', $sourceBytes), hash('sha256', $target->get($path)))) {
                        $target->delete($path);
                        $conflicts++;
                        continue;
                    }
                    $copied++;
                }
            }
        }

        $this->line(($apply ? 'Apply' : 'Dry-run').' complete. Checked: '.$checked.'; copied: '.$copied.'; already private: '.$alreadyPrivate.'; missing/invalid: '.$missing.'; conflicts: '.$conflicts.'.');
        return ($missing + $conflicts) > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function safeLegacyPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        return !str_starts_with($normalized, '/')
            && !preg_match('#(^|/)\.\.(/|$)#', $normalized)
            && (str_starts_with($normalized, 'kyc/documents/') || str_starts_with($normalized, 'kyc/selfies/'));
    }
}
