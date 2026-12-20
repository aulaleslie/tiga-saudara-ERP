# Proposal

## Why

Restricted POS cart actions currently ask for an optional reason, create a request, offer OTP, and require another continuation after verification. Cashiers already obtain the code from a selected supervisor; choosing OTP should let them confirm the displayed action without these extra prompts.

## What Changes

- Offer `Dengan OTP` and `Tanpa OTP` before any approval reason prompt for quantity reduction, item removal, empty cart, unit-price override, and line-total override.
- For OTP, display the exact requested change, supervisor selection, and code input without a reason field. `Verifikasi & Jalankan` verifies approval and immediately submits the approved mutation without another `Lanjutkan`.
- Preserve the existing reason, queue, status-check, and final-confirmation behavior for `Tanpa OTP`.
- Preserve retry and queue fallback after failed verification, and existing direct-permission and Super Admin behavior.
- Exclude checkout, transaction cancellation, cash pickup, return payout, and retired cart-wide overrides.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `pos-supervised-cart-actions`: choose route before reasons; OTP submission confirms the displayed cart mutation, while queue approval retains later confirmation.
- `pos-supervisor-otp-approval`: scoped cart UI executes after successful approval, omits the reason, and keeps other consumers of the shared OTP modal unchanged.

## Impact

Primarily `Modules/Pos/Resources/views/sell.blade.php`, its quantity and row-override modals, and `sell/modals/action_otp_approval.blade.php`. Reuse the request creation, OTP approval, and existing cart mutation endpoints and services. No schema migration, new dependency, permission change, or OTP verification algorithm change is planned. Extend focused POS feature tests and add browser-level flow coverage for prompt ordering and automatic execution. Existing specs that require a separate post-approval confirmation are explicitly amended only for the scoped OTP UI.
