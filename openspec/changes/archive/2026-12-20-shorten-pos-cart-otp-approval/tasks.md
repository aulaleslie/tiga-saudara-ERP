# Tasks

## 1. Route choice and reason visibility

- [x] 1.1 Add the scoped `Dengan OTP` / `Tanpa OTP` chooser to the sell approval coordinator before reason collection; cover route dismissal, prompt order, and unchanged direct-authority behavior with executable JavaScript flow tests.
- [x] 1.2 Adapt quantity reduction and both active row-override dialogs so OTP collects only requested values and queue retains optional reasons; update `PosRowOverrideUiRenderingTest` and verify each scoped OTP entry has no reason prompt or field.

## 2. OTP confirmation and immediate execution

- [x] 2.1 Add opt-in action context and `Verifikasi & Jalankan` behavior to the shared OTP modal, awaiting its execution callback and resetting mode on each opening; verify JavaScript tests cover default callers, repeated submit prevention, and correct displayed action context.
- [x] 2.2 Capture immutable action/target/value context and connect successful OTP to existing mutation endpoints for quantity reduction, line removal, cart clearing, unit-price override, and line-total override; verify each action executes once without `Lanjutkan`, refreshes the cart, and clears only its own pending state in JavaScript flow tests.
- [x] 2.3 Extend focused POS feature coverage to exercise reasonless request creation, existing OTP approval followed by exact mutation, and rejection of stale or mismatched execution; verify `PosActionOtpApprovalTest`, `POSCartReduceQtyWithApprovalTest`, and row-override integration tests pass without changing the OTP approval API into a mutation endpoint.

## 3. Fallback and interrupted flows

- [x] 3.1 Preserve retry, no-supervisor feedback, queue fallback reusing a valid pending request, and recoverable close/cancel behavior; verify executable flow tests show no cart mutation on failed verification or dismissal and no duplicate request on fallback.
- [x] 3.2 Reconcile cart and request state after failed or uncertain execution without automatic replay; verify flow tests distinguish approval success from execution failure and permit deliberate recovery after cart rerendering.
- [x] 3.3 Preserve initial `Tanpa OTP` optional reasons and queue pending, approved, rejected, cancelled, expired, and final-confirmation states; verify `POSCartApprovalAsyncFlowTest` and flow tests exercise these outcomes and excluded shared-modal consumers retain their existing behavior.

## 4. Integration verification

- [x] 4.1 Run the focused PHP suite with `php artisan test` filters for the affected approval, quantity, row override, and shared OTP consumers, plus the JavaScript flow tests; record commands and outcomes. Use `composer test:fresh-sqlite` if required for the test database setup.
- [x] 4.2 Perform a POS browser smoke pass across all five scoped actions using both routes, failed OTP and fallback, direct-authorized users, and excluded checkout/cancellation/cash-pickup/payout flows; record that only successful scoped OTP execution removes the extra continuation.
