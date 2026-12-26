<?php

namespace Modules\Pos\Console;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Modules\Pos\Services\PosSplitPaymentRepairService;
use Modules\Setting\Entities\Setting;

class PosRepairSplitPaymentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'pos:repair-split-payments
        {--setting= : Originating business setting ID (optional for dry-run scan; required for --apply)}
        {--transaction=* : Repeatable explicit POS transaction ID or code (exactly one required for --apply)}
        {--from= : Inclusive start posting date YYYY-MM-DD (dry-run scan only)}
        {--to= : Inclusive end posting date YYYY-MM-DD (dry-run scan only)}
        {--chunk=100 : Checkout chunk size for bounded scan (1-500)}
        {--limit= : Optional cap on detailed items returned in dry-run output}
        {--include-clean : Include clean split checkouts in dry-run items output}
        {--json : Emit machine-readable JSON output}
        {--apply : Apply reviewed correction for one explicitly selected transaction (default is read-only dry-run)}
        {--actor= : Numeric User ID attributing the repair action (required with --apply)}
        {--reason= : Non-empty audit reason (required with --apply)}
        {--expected-fingerprint= : Reviewed preview evidence fingerprint (required with --apply)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Read-only historical audit (default) and explicitly selected audited repair for inherited POS split-payment duplications';

    public function handle(PosSplitPaymentRepairService $service): int
    {
        $apply = (bool) $this->option('apply');
        $asJson = (bool) $this->option('json');
        $settingOption = $this->option('setting');
        $fromOption = $this->option('from');
        $toOption = $this->option('to');
        $chunkOption = $this->option('chunk');
        $limitOption = $this->option('limit');
        $includeClean = (bool) $this->option('include-clean');

        $rawTransactions = (array) $this->option('transaction');
        $transactions = array_values(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $rawTransactions),
            static fn (string $v): bool => $v !== ''
        ));

        // Validate optional/required --setting
        $settingId = null;
        if ($settingOption !== null && trim((string) $settingOption) !== '') {
            if (! is_numeric($settingOption) || (int) $settingOption <= 0) {
                return $this->failWithMessage('Option --setting must be a positive integer business setting ID.', $asJson);
            }
            $settingId = (int) $settingOption;
            if (! Setting::query()->whereKey($settingId)->exists()) {
                return $this->failWithMessage("Business setting ID {$settingId} does not exist.", $asJson);
            }
        }

        // Validate date options
        $from = null;
        $to = null;
        if ($fromOption !== null && trim((string) $fromOption) !== '') {
            try {
                $from = Carbon::createFromFormat('Y-m-d', trim((string) $fromOption))->toDateString();
            } catch (\Throwable) {
                return $this->failWithMessage('Option --from must use YYYY-MM-DD format.', $asJson);
            }
        }
        if ($toOption !== null && trim((string) $toOption) !== '') {
            try {
                $to = Carbon::createFromFormat('Y-m-d', trim((string) $toOption))->toDateString();
            } catch (\Throwable) {
                return $this->failWithMessage('Option --to must use YYYY-MM-DD format.', $asJson);
            }
        }
        if ($from !== null && $to !== null && $from > $to) {
            return $this->failWithMessage('Option --from cannot be later than --to.', $asJson);
        }

        if ($apply) {
            return $this->handleApply($service, $settingId, $transactions, $from, $to, $asJson);
        }

        // Dry-run mode (default, 100% read-only)
        $chunkSize = is_numeric($chunkOption) ? (int) $chunkOption : 100;
        if ($chunkSize < 1 || $chunkSize > 500) {
            return $this->failWithMessage('Option --chunk must be between 1 and 500.', $asJson);
        }

        $limit = null;
        if ($limitOption !== null && trim((string) $limitOption) !== '') {
            if (! is_numeric($limitOption) || (int) $limitOption <= 0) {
                return $this->failWithMessage('Option --limit must be a positive integer.', $asJson);
            }
            $limit = (int) $limitOption;
        }

        $report = $service->audit([
            'setting_id' => $settingId,
            'transactions' => $transactions,
            'from' => $from,
            'to' => $to,
            'chunk_size' => $chunkSize,
            'include_clean' => $includeClean || ($transactions !== []),
            'limit' => $limit,
        ]);

        if ($asJson) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->renderDryRunReport($report);
        }

        return 0;
    }

    /**
     * @param  array<int, string>  $transactions
     */
    protected function handleApply(
        PosSplitPaymentRepairService $service,
        ?int $settingId,
        array $transactions,
        ?string $from,
        ?string $to,
        bool $asJson
    ): int {
        if ($from !== null || $to !== null) {
            return $this->failWithMessage(
                'Date range filters (--from / --to) cannot be used with --apply. Select one explicit --transaction.',
                $asJson
            );
        }

        if ($settingId === null) {
            return $this->failWithMessage(
                'Originating business setting must be explicitly specified via --setting=<id> when using --apply.',
                $asJson
            );
        }

        if (count($transactions) !== 1) {
            return $this->failWithMessage(
                'Exactly one explicit --transaction=<id|code> must be specified per --apply invocation.',
                $asJson
            );
        }

        $actorOption = $this->option('actor');
        if ($actorOption === null || trim((string) $actorOption) === '' || ! is_numeric($actorOption) || (int) $actorOption <= 0) {
            return $this->failWithMessage('A valid numeric User ID must be specified via --actor=<id> when applying.', $asJson);
        }
        $actorId = (int) $actorOption;
        if (! User::query()->whereKey($actorId)->exists()) {
            return $this->failWithMessage("Actor user ID {$actorId} does not exist.", $asJson);
        }

        $reasonOption = $this->option('reason');
        $reason = $reasonOption !== null ? trim((string) $reasonOption) : '';
        if ($reason === '') {
            return $this->failWithMessage('A non-empty audit reason must be specified via --reason="<text>" when applying.', $asJson);
        }

        $fingerprintOption = $this->option('expected-fingerprint');
        $expectedFingerprint = $fingerprintOption !== null ? trim((string) $fingerprintOption) : '';
        if ($expectedFingerprint === '') {
            return $this->failWithMessage(
                'A reviewed preview fingerprint must be specified via --expected-fingerprint=<sha256> when applying.',
                $asJson
            );
        }

        try {
            $result = $service->apply(
                transactionIdOrCode: $transactions[0],
                settingId: $settingId,
                actorId: $actorId,
                reason: $reason,
                expectedFingerprint: $expectedFingerprint
            );

            if ($asJson) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            } else {
                $this->renderApplyResult($result);
            }

            return 0;
        } catch (\Throwable $e) {
            return $this->failWithMessage($e->getMessage(), $asJson);
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    protected function renderDryRunReport(array $report): void
    {
        $summary = $report['summary'] ?? [];
        $cls = $summary['classifications'] ?? [];

        $this->line('POS Split Payment Duplication Audit (DRY-RUN / READ-ONLY)');
        $this->line(str_repeat('=', 80));
        $this->table(
            ['Metric', 'Count / Value'],
            [
                ['Scanned Split Checkouts', (int) ($summary['scanned_checkouts'] ?? 0)],
                ['Verified Repairable Checkouts', (int) ($cls[PosSplitPaymentRepairService::CLASSIFICATION_VERIFIED_REPAIRABLE] ?? 0)],
                ['Verified Repairable Payments (distinct rows)', (int) ($summary['verified_repairable_payments'] ?? 0)],
                ['Manual Review Checkouts', (int) ($cls[PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW] ?? 0)],
                ['Manual Review Suspect Payments', (int) ($summary['manual_review_suspect_payments'] ?? 0)],
                ['Clean Checkouts', (int) ($cls[PosSplitPaymentRepairService::CLASSIFICATION_CLEAN] ?? 0)],
                ['Already Repaired Checkouts', (int) ($cls[PosSplitPaymentRepairService::CLASSIFICATION_ALREADY_REPAIRED] ?? 0)],
                ['Zero-Total Candidate Sales', (int) ($summary['zero_total_candidate_sales'] ?? 0)],
                ['Positive-Total Zero-Alloc Candidate Sales', (int) ($summary['positive_total_zero_alloc_candidate_sales'] ?? 0)],
                ['Total Proposed Invalidation Amount', number_format((float) ($summary['total_proposed_invalidation_amount'] ?? 0), 2)],
            ]
        );

        $items = $report['items'] ?? [];
        if ($items === []) {
            $this->info('No candidate checkouts matched the current filter.');
            return;
        }

        $rows = [];
        foreach ($items as $item) {
            $invIds = array_column($item['proposed_invalidations'] ?? [], 'sale_payment_id');
            $rows[] = [
                $item['pos_transaction_id'] ?? '-',
                $item['pos_checkout_id'] ?? '-',
                $item['setting_id'] ?? '-',
                strtoupper((string) ($item['classification'] ?? '')),
                implode(',', $invIds) ?: '-',
                number_format((float) ($item['current_summary']['effective_paid'] ?? 0), 2),
                number_format((float) ($item['proposed_summary']['effective_paid'] ?? 0), 2),
                number_format((float) ($item['proposed_summary']['live_due'] ?? 0), 2),
                substr((string) ($item['evidence_fingerprint'] ?? ''), 0, 16) . '...',
            ];
        }

        $this->table(
            ['Trx #', 'Checkout #', 'Setting', 'Classification', 'Invalidate Pmt IDs', 'Curr Paid', 'Prop Paid', 'Prop Due', 'Fingerprint'],
            $rows
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function renderApplyResult(array $result): void
    {
        if (! empty($result['already_repaired'])) {
            $this->info(sprintf(
                'POS Transaction #%s (Checkout #%s) is ALREADY REPAIRED (Audit #%s). No changes applied.',
                $result['pos_transaction_id'] ?? '-',
                $result['pos_checkout_id'] ?? '-',
                $result['audit_id'] ?? '-'
            ));
            return;
        }

        $this->info(sprintf(
            'Repair APPLIED for POS Transaction #%s (Checkout #%s) | Audit #%s',
            $result['pos_transaction_id'] ?? '-',
            $result['pos_checkout_id'] ?? '-',
            $result['audit_id'] ?? '-'
        ));
        $this->line('Invalidated Payment IDs: ' . implode(', ', $result['invalidated_payment_ids'] ?? []));
        $this->line('Retained Payment IDs: ' . (implode(', ', $result['retained_payment_ids'] ?? []) ?: 'none'));
        $after = $result['after_values']['pos_settlement'] ?? [];
        $this->line(sprintf(
            'Post-Repair POS Settlement: Paid=%s | Due=%s | Status=%s',
            number_format((float) ($after['effective_paid'] ?? 0), 2),
            number_format((float) ($after['live_due'] ?? 0), 2),
            (string) ($after['payment_status'] ?? '')
        ));
    }

    protected function failWithMessage(string $message, bool $asJson): int
    {
        if ($asJson) {
            $this->line(json_encode([
                'ok' => false,
                'error' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->error($message);
        }

        return 1;
    }
}
