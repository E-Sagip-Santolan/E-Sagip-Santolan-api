<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Operation;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PurgeExpiredDataCommand extends Command
{
    private const ID_RETENTION_DAYS = 30;

    private const INACTIVITY_ARCHIVE_MONTHS = 12;

    private const OPERATION_ARCHIVE_DAYS = 90;

    private const ACTIVITY_LOG_RETENTION_YEARS = 2;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'esagip:purge-expired-data
                            {--dry-run : Preview how many records match without modifying the database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Enforce RA 10173 retention rules across valid IDs, deleted accounts, sleeping volunteers, old operations, and activity logs';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = now()->utc();

        $counts = $dryRun
            ? $this->collectDryRunCounts($now)
            : DB::transaction(fn (): array => $this->applyRetentionRules($now));

        $prefix = $dryRun ? '[DRY RUN] ' : '';

        $this->line("{$prefix}Expired valid IDs purged (>".self::ID_RETENTION_DAYS." days): {$counts['id_documents']}");
        $this->line("{$prefix}Soft-deleted volunteers archived (>".User::SOFT_DELETE_RECOVERY_DAYS." days): {$counts['archived_deleted_volunteers']}");
        $this->line("{$prefix}Inactive volunteers archived (>".self::INACTIVITY_ARCHIVE_MONTHS." months): {$counts['archived_volunteers']}");
        $this->line("{$prefix}Completed/cancelled operations archived (>".self::OPERATION_ARCHIVE_DAYS." days): {$counts['archived_operations']}");
        $this->line("{$prefix}Activity logs deleted (>".self::ACTIVITY_LOG_RETENTION_YEARS." years): {$counts['deleted_activity_logs']}");

        if ($dryRun) {
            $this->info('Dry run complete. No changes were written.');
        } else {
            $this->info('RA 10173 retention purge complete.');
        }

        return self::SUCCESS;
    }

    /**
     * Count records eligible under each retention rule without mutating any data.
     *
     * @return array<string, int>
     */
    private function collectDryRunCounts(Carbon $now): array
    {
        return [
            'id_documents' => 0,
            'archived_deleted_volunteers' => $this->expiredSoftDeletedVolunteersQuery($now)->count(),
            'archived_volunteers' => $this->sleepingVolunteersQuery($now)->count(),
            'archived_operations' => $this->archivableOperationsQuery($now)->count(),
            'deleted_activity_logs' => $this->expiredActivityLogsQuery($now)->count(),
        ];
    }

    /**
     * Apply archive-only retention rules inside a single transaction (no volunteer/operation data purge).
     *
     * @return array<string, int>
     */
    private function applyRetentionRules(Carbon $now): array
    {
        // Archive-only policy: valid IDs are retained encrypted (admin access is restricted after 30 days).
        $idDocumentsCount = 0;

        $archivedDeletedCount = 0;
        $this->expiredSoftDeletedVolunteersQuery($now)
            ->chunkById(100, function ($volunteers) use ($now, &$archivedDeletedCount): void {
                foreach ($volunteers as $volunteer) {
                    $volunteer->forceFill([
                        'archived_at' => $now,
                        'archive_reason' => 'deactivated_60d',
                        'is_active' => false,
                    ])->save();

                    $volunteer->tokens()->delete();
                    $archivedDeletedCount++;
                }
            }, 'id');

        $archivedVolunteersCount = 0;
        $this->sleepingVolunteersQuery($now)
            ->chunkById(100, function ($volunteers) use ($now, &$archivedVolunteersCount): void {
                foreach ($volunteers as $volunteer) {
                    $volunteer->forceFill([
                        'archived_at' => $now,
                        'archive_reason' => 'inactivity_12m',
                        'is_active' => false,
                    ])->save();

                    $volunteer->tokens()->delete();
                    $archivedVolunteersCount++;
                }
            }, 'id');

        $archivedOperationsCount = $this->archivableOperationsQuery($now)->update([
            'archived_at' => $now,
            'archived_by' => null,
        ]);

        $deletedLogsCount = $this->expiredActivityLogsQuery($now)->delete();

        $counts = [
            'id_documents' => $idDocumentsCount,
            'archived_deleted_volunteers' => $archivedDeletedCount,
            'archived_volunteers' => $archivedVolunteersCount,
            'archived_operations' => (int) $archivedOperationsCount,
            'deleted_activity_logs' => (int) $deletedLogsCount,
        ];

        $details = sprintf(
            'Retention archive summary: id_documents=%d, archived_deleted_volunteers=%d, archived_volunteers=%d, archived_operations=%d, deleted_activity_logs=%d.',
            $counts['id_documents'],
            $counts['archived_deleted_volunteers'],
            $counts['archived_volunteers'],
            $counts['archived_operations'],
            $counts['deleted_activity_logs'],
        );

        ActivityLog::create([
            'user_id' => null,
            'action' => 'data_retention_purge',
            'module' => 'System',
            'details' => $details,
            'ip_address' => null,
            'created_at' => $now,
        ]);

        return $counts;
    }

    /**
     * Volunteer profiles whose ID image was uploaded and reviewed more than 30 days ago.
     */
    private function expiredIdProfilesQuery(Carbon $now): Builder
    {
        $cutoff = $now->copy()->subDays(self::ID_RETENTION_DAYS);

        return VolunteerProfile::query()
            ->where(function (Builder $hasId): void {
                $hasId->whereNotNull('id_document_data')
                    ->orWhereNotNull('id_document_mime')
                    ->orWhereNotNull('id_document_size')
                    ->orWhereNotNull('id_document_uploaded_at');
            })
            ->whereHas('user', function (Builder $users) use ($cutoff): void {
                $users->where('role', User::ROLE_VOLUNTEER)
                    ->where(function (Builder $decision) use ($cutoff): void {
                        $decision->where(function (Builder $approved) use ($cutoff): void {
                            $approved->where('status', User::STATUS_APPROVED)
                                ->where(function (Builder $timestamps) use ($cutoff): void {
                                    $timestamps->where('approved_at', '<=', $cutoff)
                                        ->orWhere(function (Builder $fallback) use ($cutoff): void {
                                            $fallback->whereNull('approved_at')
                                                ->where('updated_at', '<=', $cutoff);
                                        });
                                });
                        })->orWhere(function (Builder $rejected) use ($cutoff): void {
                            $rejected->where('status', User::STATUS_REJECTED)
                                ->where('updated_at', '<=', $cutoff);
                        });
                    });
            });
    }

    /**
     * Soft-deleted volunteers past the 60-day recovery window who are not yet anonymized.
     */
    private function expiredSoftDeletedVolunteersQuery(Carbon $now): Builder
    {
        $cutoff = $now->copy()->subDays(User::SOFT_DELETE_RECOVERY_DAYS);

        return User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<=', $cutoff)
            ->whereNull('archived_at')
            ->whereNull('anonymized_at');
    }

    /**
     * Active, unarchived volunteers with no recorded sign-in in the last 12 months.
     */
    private function sleepingVolunteersQuery(Carbon $now): Builder
    {
        $cutoff = $now->copy()->subMonths(self::INACTIVITY_ARCHIVE_MONTHS);

        return User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->where(function (Builder $activity) use ($cutoff): void {
                $activity->where('last_login_at', '<=', $cutoff)
                    ->orWhere(function (Builder $neverLoggedIn) use ($cutoff): void {
                        $neverLoggedIn->whereNull('last_login_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            });
    }

    /**
     * Unarchived completed, naturally ended, or cancelled operations older than 90 days.
     */
    private function archivableOperationsQuery(Carbon $now): Builder
    {
        $cutoff = $now->copy()->subDays(self::OPERATION_ARCHIVE_DAYS);

        return Operation::query()
            ->whereNull('archived_at')
            ->where(function (Builder $operations) use ($cutoff): void {
                $operations->where(function (Builder $ended) use ($cutoff): void {
                    $ended->whereIn('status', [Operation::STATUS_COMPLETED, Operation::STATUS_SCHEDULED])
                        ->where('ends_at', '<=', $cutoff);
                })->orWhere(function (Builder $cancelled) use ($cutoff): void {
                    $cancelled->where('status', Operation::STATUS_CANCELLED)
                        ->where('updated_at', '<=', $cutoff);
                });
            });
    }

    /**
     * Audit log entries older than 2 years.
     */
    private function expiredActivityLogsQuery(Carbon $now): Builder
    {
        $cutoff = $now->copy()->subYears(self::ACTIVITY_LOG_RETENTION_YEARS);

        return ActivityLog::query()->where('created_at', '<=', $cutoff);
    }
}
