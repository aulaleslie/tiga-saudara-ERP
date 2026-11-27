# Tasks

- [x] 1.1 Make `ReceivedNoteDetail::getDisplayProductNameAttribute()` and `getDisplayProductCodeAttribute()` lazy-load safe by only reading loaded relations and returning `null` otherwise.
- [x] 1.2 Eager-load `receivedNoteDetails.product` and `receivedNoteDetails.purchaseDetail.product` in `PurchaseController` (`receivingsList`, `show`, `showReceivings`) and `GlobalPurchasePaymentController::show`, and snapshot `product_id` and `product_name` in `PurchaseController::storeReceive`.
- [x] 1.3 Add lazy-load and orphan-line tests to `Modules/Purchase/Tests/Feature/PurchaseLazyLoadingPreventionTest.php` and submit-time snapshot assertion to `tests/Feature/PurchaseStoreReceiveValidationTest.php`. Run `php artisan test --filter='PurchaseLazyLoadingPreventionTest|PurchaseStoreReceiveValidationTest|PurchaseConversionReceivingTest|PurchaseReceivalCancellationExecutionTest'`.
