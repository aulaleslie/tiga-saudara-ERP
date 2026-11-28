# Spec Delta

## ADDED Requirements

### Requirement: Return attribution respects the current acquisition
Sales Return and POS Return SHALL prevent an earlier sale from claiming a serial legitimately acquired again after that sale's customer-held occurrence. This boundary SHALL apply to ordinary, return-registered, and replacement serials, including historical attribution fallbacks. Historical visibility and valid replacement-chain returns within the same acquisition SHALL remain intact.

#### Scenario: Old sale claims a repurchased ordinary serial
- **WHEN** staff select or submit the serial against a sale preceding its later legitimate acquisition
- **THEN** the system rejects inventory eligibility for that source without changing historical sale visibility or financial records

#### Scenario: Registered or replacement history points to an older sale
- **WHEN** historical registration or replacement evidence points to an occurrence before the serial's later acquisition
- **THEN** fallback attribution cannot make that old source eligible, including after the serial is resold

#### Scenario: Replacement chain remains within one acquisition
- **WHEN** a registered original or its replacement returns from a valid customer-held occurrence without an intervening acquisition
- **THEN** existing source resolution and single-unit entitlement accounting remain supported

### Requirement: Return receiving revalidates acquisition boundaries
Return execution SHALL revalidate acquisition and claim eligibility under locks before taking custody or applying stock or financial effects. A previously saved or approved request SHALL NOT bypass a later acquisition boundary.

#### Scenario: Stale return request reaches receiving
- **WHEN** a return saved against an old occurrence reaches execution after a later acquisition has committed
- **THEN** execution rejects the serial atomically and identifies the source mismatch
- **AND** no custody, stock, payment, or history changes are committed

#### Scenario: Return claim competes with reacquisition
- **WHEN** a return claim and reacquisition target the same serial concurrently
- **THEN** committed results cannot both grant incompatible custody of that serial
