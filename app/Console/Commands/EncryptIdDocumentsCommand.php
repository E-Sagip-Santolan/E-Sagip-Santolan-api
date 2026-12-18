<?php

namespace App\Console\Commands;

use App\Models\VolunteerProfile;
use Illuminate\Console\Command;

class EncryptIdDocumentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'esagip:encrypt-id-documents
                            {--dry-run : Preview how many legacy plaintext valid IDs would be encrypted}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Encrypt any remaining legacy plaintext valid ID documents at rest using AES-256';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $encrypted = 0;
        $alreadyEncrypted = 0;
        $skippedInvalid = 0;

        VolunteerProfile::query()
            ->whereNotNull('id_document_data')
            ->where('id_document_data', '!=', '')
            ->chunkById(100, function ($profiles) use ($dryRun, &$encrypted, &$alreadyEncrypted, &$skippedInvalid): void {
                foreach ($profiles as $profile) {
                    $raw = (string) $profile->id_document_data;

                    if (VolunteerProfile::isEncryptedPayload($raw)) {
                        $alreadyEncrypted++;

                        continue;
                    }

                    $binary = base64_decode($raw, true);

                    if ($binary === false || $binary === '') {
                        $skippedInvalid++;

                        continue;
                    }

                    if (! $dryRun) {
                        $profile->forceFill([
                            'id_document_data' => VolunteerProfile::encryptDocumentBinary($binary),
                        ])->save();
                    }

                    $encrypted++;
                }
            }, 'id');

        $prefix = $dryRun ? '[DRY RUN] ' : '';

        $this->line("{$prefix}Legacy valid IDs encrypted: {$encrypted}");
        $this->line("{$prefix}Already encrypted skipped: {$alreadyEncrypted}");
        $this->line("{$prefix}Invalid payloads skipped: {$skippedInvalid}");

        $this->info($dryRun ? 'Dry run complete. No changes were written.' : 'Valid ID encryption backfill complete.');

        return self::SUCCESS;
    }
}
