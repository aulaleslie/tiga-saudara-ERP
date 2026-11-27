# Tasks

- [x] 1.1 Add lazy-load-safe `productFor()` and `locationNameFor()` helpers to `app/Services/Notification/StockNotificationService.php` and use them in `checkLocationStock()`, `createLowStockNotification()`, and `resolveLowStockNotification()`.
- [x] 1.2 Attach the already-locked `$product` onto `$productStock` via `setRelation('product', $product)` before calling `checkLocationStock()` in `Modules/Purchase/Http/Controllers/PurchaseController.php`.
- [x] 1.3 Add unit tests for `StockNotificationService::checkLocationStock()` on multi-row collections (create + resolve paths) and a multi-product receiving approval regression in `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php`. Run the verification suite from `handoff.md`.
