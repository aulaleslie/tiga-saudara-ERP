<?php

namespace Modules\Pos\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Pos\Entities\PosSupervisorOtpState;
use PragmaRX\Google2FA\Google2FA;

class PosOtpVerificationService
{
    public const DEFAULT_WINDOW_SECONDS = 300; // 5 minutes
    public const DEFAULT_PAIR_MAX_ATTEMPTS = 5;
    public const DEFAULT_CASHIER_MAX_ATTEMPTS = 20;
    public const TOTP_DRIFT_WINDOW = 1; // ±1 time step (30s each)

    private Google2FA $google2fa;

    public function __construct(?Google2FA $google2fa = null)
    {
        $this->google2fa = $google2fa ?? new Google2FA();
    }

    public function pairMaxAttempts(): int
    {
        return max(1, (int) config('pos.otp.pair_max_attempts', self::DEFAULT_PAIR_MAX_ATTEMPTS));
    }

    public function cashierMaxAttempts(): int
    {
        return max(1, (int) config('pos.otp.cashier_max_attempts', self::DEFAULT_CASHIER_MAX_ATTEMPTS));
    }

    public function windowSeconds(): int
    {
        return max(1, (int) config('pos.otp.window_seconds', self::DEFAULT_WINDOW_SECONDS));
    }

    /**
     * Atomically check AND reserve an OTP attempt slot for this cashier/supervisor pair
     * and cashier aggregate. A parallel burst cannot exceed the limit because admission
     * and increment happen together under a per-cashier atomic lock.
     *
     * Call `releaseAttemptSlot()` if the OTP succeeds or the request was already decided.
     *
     * @return array{blocked:bool, retry_after:int, scope:string|null}
     */
    public function reserveAttemptSlot(int $cashierId, int $supervisorId): array
    {
        $lockKey = "pos:otp:rl:lock:{$cashierId}";
        $window = $this->windowSeconds();
        $pairMax = $this->pairMaxAttempts();
        $cashierMax = $this->cashierMaxAttempts();

        $callback = function () use ($cashierId, $supervisorId, $window, $pairMax, $cashierMax): array {
            $now = now()->timestamp;

            $pairKey = $this->pairKey($cashierId, $supervisorId);
            $pairCount = (int) Cache::get($pairKey, 0);
            if ($pairCount >= $pairMax) {
                $retryAfter = $this->remainingSeconds($pairKey, $now);
                if ($retryAfter > 0) {
                    return [
                        'blocked' => true,
                        'retry_after' => $retryAfter,
                        'scope' => 'pair',
                    ];
                }
                Cache::forget($pairKey);
                Cache::forget($pairKey . ':expires_at');
            }

            $cashierKey = $this->cashierKey($cashierId);
            $cashierCount = (int) Cache::get($cashierKey, 0);
            if ($cashierCount >= $cashierMax) {
                $retryAfter = $this->remainingSeconds($cashierKey, $now);
                if ($retryAfter > 0) {
                    return [
                        'blocked' => true,
                        'retry_after' => $retryAfter,
                        'scope' => 'cashier',
                    ];
                }
                Cache::forget($cashierKey);
                Cache::forget($cashierKey . ':expires_at');
            }

            $this->incrementWindowCounter($pairKey, $window, $now);
            $this->incrementWindowCounter($cashierKey, $window, $now);

            return [
                'blocked' => false,
                'retry_after' => 0,
                'scope' => null,
            ];
        };

        $lock = Cache::lock($lockKey, 5);
        if (method_exists($lock, 'block')) {
            return $lock->block(3, $callback);
        }

        return $callback();
    }

    /**
     * Release a previously reserved attempt slot (e.g. on OTP success or already-decided race).
     */
    public function releaseAttemptSlot(int $cashierId, int $supervisorId): void
    {
        $lockKey = "pos:otp:rl:lock:{$cashierId}";

        $callback = function () use ($cashierId, $supervisorId): void {
            foreach ([$this->pairKey($cashierId, $supervisorId), $this->cashierKey($cashierId)] as $key) {
                $current = (int) Cache::get($key, 0);
                if ($current > 0) {
                    $ttl = max(1, $this->remainingSeconds($key, now()->timestamp));
                    Cache::put($key, $current - 1, $ttl);
                }
            }
        };

        $lock = Cache::lock($lockKey, 5);
        if (method_exists($lock, 'block')) {
            $lock->block(3, $callback);
            return;
        }

        $callback();
    }

    /**
     * Check whether the cashier/supervisor pair or cashier aggregate is currently rate-limited.
     *
     * @return array{blocked:bool, retry_after:int, scope:string|null}
     */
    public function checkRateLimit(int $cashierId, int $supervisorId): array
    {
        $now = now()->timestamp;

        $pairKey = $this->pairKey($cashierId, $supervisorId);
        $pairCount = (int) Cache::get($pairKey, 0);
        if ($pairCount >= $this->pairMaxAttempts()) {
            $retryAfter = $this->remainingSeconds($pairKey, $now);
            if ($retryAfter > 0) {
                return [
                    'blocked' => true,
                    'retry_after' => $retryAfter,
                    'scope' => 'pair',
                ];
            }
        }

        $cashierKey = $this->cashierKey($cashierId);
        $cashierCount = (int) Cache::get($cashierKey, 0);
        if ($cashierCount >= $this->cashierMaxAttempts()) {
            $retryAfter = $this->remainingSeconds($cashierKey, $now);
            if ($retryAfter > 0) {
                return [
                    'blocked' => true,
                    'retry_after' => $retryAfter,
                    'scope' => 'cashier',
                ];
            }
        }

        return [
            'blocked' => false,
            'retry_after' => 0,
            'scope' => null,
        ];
    }

    /**
     * Record a failed OTP credential attempt. Must be called outside any rolled-back DB transaction
     * so counters survive failed approval persistence.
     *
     * @return array{pair_count:int, cashier_count:int, retry_after:int}
     */
    public function recordFailure(int $cashierId, int $supervisorId): array
    {
        $window = $this->windowSeconds();
        $now = now()->timestamp;

        $pairKey = $this->pairKey($cashierId, $supervisorId);
        $pairCount = $this->incrementWindowCounter($pairKey, $window, $now);

        $cashierKey = $this->cashierKey($cashierId);
        $cashierCount = $this->incrementWindowCounter($cashierKey, $window, $now);

        return [
            'pair_count' => $pairCount,
            'cashier_count' => $cashierCount,
            'retry_after' => max(
                $this->remainingSeconds($pairKey, $now),
                $this->remainingSeconds($cashierKey, $now)
            ),
        ];
    }

    /**
     * Compute a nonreversible enrollment fingerprint for a supervisor's active TOTP enrollment.
     * Changing the authenticator secret or re-confirming creates an independent replay state.
     */
    public function enrollmentFingerprint(User $supervisor): string
    {
        $confirmedAt = $supervisor->two_factor_confirmed_at?->toIso8601String() ?? '';
        $material = $supervisor->id . '|' . (string) $supervisor->two_factor_secret . '|' . $confirmedAt;

        return hash_hmac('sha256', $material, (string) config('app.key', 'pos-otp-key'));
    }

    /**
     * Verify a 6-digit TOTP code and atomically reserve its accepted time step for this supervisor enrollment.
     *
     * IMPORTANT: Call inside a DB transaction BEFORE acquiring request/token locks to preserve global lock order.
     *
     * @return array{valid:bool, reason:string|null, accepted_step:int|null}
     */
    public function verifyAndReserveStep(User $supervisor, string $otpCode, ?int $timestamp = null): array
    {
        $trimmedCode = trim($otpCode);

        if (! preg_match('/^\d{6}$/', $trimmedCode)) {
            return [
                'valid' => false,
                'reason' => 'INVALID_OTP',
                'accepted_step' => null,
            ];
        }

        if (empty($supervisor->two_factor_secret) || $supervisor->two_factor_confirmed_at === null) {
            return [
                'valid' => false,
                'reason' => 'TOTP_NOT_CONFIGURED',
                'accepted_step' => null,
            ];
        }

        $fingerprint = $this->enrollmentFingerprint($supervisor);
        $now = now();

        // Ensure state row exists without racing on unique constraint
        DB::table('pos_supervisor_otp_states')->insertOrIgnore([
            'supervisor_id' => $supervisor->id,
            'enrollment_fingerprint' => $fingerprint,
            'last_accepted_step' => 0,
            'last_accepted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Acquire supervisor replay lock BEFORE any decision/request/token lock
        $state = PosSupervisorOtpState::query()
            ->where('supervisor_id', $supervisor->id)
            ->where('enrollment_fingerprint', $fingerprint)
            ->lockForUpdate()
            ->first();

        if (! $state) {
            return [
                'valid' => false,
                'reason' => 'INVALID_OTP',
                'accepted_step' => null,
            ];
        }

        $currentStep = (int) floor(($timestamp ?? $now->timestamp) / 30);
        $lastStep = (int) $state->last_accepted_step;

        $acceptedStep = $this->google2fa->verifyKeyNewer(
            (string) $supervisor->two_factor_secret,
            $trimmedCode,
            $lastStep,
            self::TOTP_DRIFT_WINDOW,
            $currentStep
        );

        if ($acceptedStep === false) {
            // Distinguish already-used time step from invalid/expired code
            $anyValidStep = $this->google2fa->verifyKeyNewer(
                (string) $supervisor->two_factor_secret,
                $trimmedCode,
                0,
                self::TOTP_DRIFT_WINDOW,
                $currentStep
            );

            return [
                'valid' => false,
                'reason' => ($anyValidStep !== false && (int) $anyValidStep <= $lastStep)
                    ? 'OTP_REUSED'
                    : 'INVALID_OTP',
                'accepted_step' => null,
            ];
        }

        $acceptedStepInt = (int) $acceptedStep;

        $affected = PosSupervisorOtpState::query()
            ->whereKey($state->id)
            ->where('last_accepted_step', '<', $acceptedStepInt)
            ->update([
                'last_accepted_step' => $acceptedStepInt,
                'last_accepted_at' => $now,
                'updated_at' => $now,
            ]);

        if ($affected !== 1) {
            return [
                'valid' => false,
                'reason' => 'OTP_REUSED',
                'accepted_step' => null,
            ];
        }

        return [
            'valid' => true,
            'reason' => null,
            'accepted_step' => $acceptedStepInt,
        ];
    }

    private function pairKey(int $cashierId, int $supervisorId): string
    {
        return "pos:otp:fail:pair:{$cashierId}:{$supervisorId}";
    }

    private function cashierKey(int $cashierId): string
    {
        return "pos:otp:fail:cashier:{$cashierId}";
    }

    private function incrementWindowCounter(string $key, int $windowSeconds, int $nowTimestamp): int
    {
        $expiresKey = $key . ':expires_at';

        if (Cache::add($key, 0, $windowSeconds)) {
            Cache::put($expiresKey, $nowTimestamp + $windowSeconds, $windowSeconds);
        }

        $count = (int) Cache::increment($key);

        if (! Cache::has($expiresKey)) {
            Cache::put($expiresKey, $nowTimestamp + $windowSeconds, $windowSeconds);
        }

        return $count;
    }

    private function remainingSeconds(string $key, int $nowTimestamp): int
    {
        $expiresAt = (int) Cache::get($key . ':expires_at', 0);

        if ($expiresAt <= $nowTimestamp) {
            return 0;
        }

        return $expiresAt - $nowTimestamp;
    }
}
