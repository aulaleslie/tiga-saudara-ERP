<?php

namespace Modules\Product\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Services\SerialDispatchLinkRepairService;

class RepairStaleDispatchLinksCommand extends Command
{
    protected $signature = 'serials:repair-stale-dispatch-links
        {--serial-id=* : Repeatable product_serial_numbers.id filter}
        {--apply : Apply eligible repairs (defaults to read-only dry-run)}
        {--actor= : Required for --apply: existing user ID or email}
        {--reason= : Required for --apply: non-empty operational reason}';

    protected $description = 'Inspect and optionally clear proven obsolete current dispatch links on active repurchased serials.';

    public function handle(SerialDispatchLinkRepairService $repairService): int
    {
        $apply = (bool) $this->option('apply');
        $rawSerialIds = (array) $this->option('serial-id');
        $serialIds = [];

        foreach ($rawSerialIds as $rawId) {
            if (! is_numeric($rawId) || (int) $rawId <= 0) {
                $this->error("Invalid --serial-id value: {$rawId}");

                return self::FAILURE;
            }
            $serialIds[] = (int) $rawId;
        }
        $serialIds = array_values(array_unique($serialIds));

        $actor = null;
        $reason = trim((string) ($this->option('reason') ?? ''));

        if ($apply) {
            $actorInput = trim((string) ($this->option('actor') ?? ''));
            if ($actorInput === '') {
                $this->error('--actor is required when --apply is specified.');

                return self::FAILURE;
            }

            $actor = is_numeric($actorInput)
                ? User::query()->find((int) $actorInput)
                : User::query()->where('email', $actorInput)->first();

            if (! $actor) {
                $this->error("Actor not found: {$actorInput}");

                return self::FAILURE;
            }

            if ($reason === '') {
                $this->error('--reason must be a non-empty string when --apply is specified.');

                return self::FAILURE;
            }
        }

        $query = ProductSerialNumber::query()->orderBy('id');
        if ($serialIds !== []) {
            $query->whereIn('id', $serialIds);
        } else {
            $query->where('status', ProductSerialNumber::STATUS_ACTIVE)
                ->whereNotNull('dispatch_detail_id');
        }

        $scanned = 0;
        $eligible = 0;
        $repaired = 0;
        $skipped = 0;
        $rows = [];

        $query->chunkById(100, function ($serials) use ($apply, $actor, $reason, $repairService, &$scanned, &$eligible, &$repaired, &$skipped, &$rows) {
            foreach ($serials as $serial) {
                $scanned++;
                if ($apply) {
                    $result = $repairService->repair((int) $serial->getKey(), $actor, $reason);
                    $eval = $result['evaluation'];
                    if ($result['status'] === 'repaired') {
                        $eligible++;
                        $repaired++;
                        $rows[] = [
                            $eval['serial_id'],
                            $eval['serial_number'],
                            $eval['old_dispatch_detail_id'] ?? '-',
                            $eval['supporting_source_type'] ? class_basename($eval['supporting_source_type']) . '#' . $eval['supporting_source_id'] : '-',
                            'REPAIRED (audit#' . $result['audit_id'] . ')',
                            '-',
                        ];
                    } else {
                        $skipped++;
                        $rows[] = [
                            $eval['serial_id'] ?? $serial->getKey(),
                            $eval['serial_number'] ?? $serial->serial_number,
                            $eval['old_dispatch_detail_id'] ?? '-',
                            $eval['supporting_source_type'] ? class_basename($eval['supporting_source_type']) . '#' . $eval['supporting_source_id'] : '-',
                            'SKIPPED',
                            $eval['skip_reason'] ?? 'unknown',
                        ];
                    }
                } else {
                    $eval = $repairService->evaluate($serial, lock: false);
                    if ($eval['eligible']) {
                        $eligible++;
                        $rows[] = [
                            $eval['serial_id'],
                            $eval['serial_number'],
                            $eval['old_dispatch_detail_id'] ?? '-',
                            $eval['supporting_source_type'] ? class_basename($eval['supporting_source_type']) . '#' . $eval['supporting_source_id'] : '-',
                            'ELIGIBLE (dry-run)',
                            '-',
                        ];
                    } else {
                        $skipped++;
                        $rows[] = [
                            $eval['serial_id'],
                            $eval['serial_number'],
                            $eval['old_dispatch_detail_id'] ?? '-',
                            $eval['supporting_source_type'] ? class_basename($eval['supporting_source_type']) . '#' . $eval['supporting_source_id'] : '-',
                            'SKIPPED',
                            $eval['skip_reason'] ?? 'unknown',
                        ];
                    }
                }
            }
        });

        $mode = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info("Mode: {$mode} | Scanned: {$scanned} | Eligible: {$eligible} | Repaired: {$repaired} | Skipped: {$skipped}");

        if ($rows !== []) {
            $this->table(
                ['Serial ID', 'Serial Number', 'Old Dispatch Detail', 'Supporting Acquisition', 'Outcome', 'Skip Reason'],
                $rows
            );
        }

        return self::SUCCESS;
    }
}
