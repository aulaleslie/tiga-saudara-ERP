<?php

namespace App\Services\Notification;

use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductStock;
use Modules\Setting\Entities\Location;

class StockNotificationService
{
    protected NotificationService $notificationService;
    protected PermissionResolver $permissionResolver;

    public function __construct(NotificationService $notificationService, PermissionResolver $permissionResolver)
    {
        $this->notificationService = $notificationService;
        $this->permissionResolver = $permissionResolver;
    }

    public function checkGlobalStock(Product $product, float $previousQuantity, float $currentQuantity): void
    {
        $alert = (float) $product->product_stock_alert;

        if ($currentQuantity <= $alert && $previousQuantity > $alert) {
            $this->createGlobalStockNotifications($product, $currentQuantity);
        } elseif ($currentQuantity > $alert && $previousQuantity <= $alert) {
            $this->resolveGlobalStockNotifications($product);
        }
    }

    public function thresholdQuantityForProduct(Product $product): float
    {
        return max(0.0, (float) $product->product_quantity - (float) ($product->broken_quantity ?? 0));
    }

    public function thresholdQuantityForLocation(ProductStock $stock): float
    {
        return max(0.0, (float) $stock->quantity - (float) ($stock->broken_quantity ?? 0));
    }

    public function checkLocationStock(ProductStock $stock, float $previousQuantity, float $currentQuantity): void
    {
        $product = $this->productFor($stock);
        if (!$product) {
            return;
        }

        $alert = (float) $product->product_stock_alert;

        if ($currentQuantity <= $alert && $previousQuantity > $alert) {
            $this->createLocationStockNotifications($stock, $currentQuantity);
        } elseif ($currentQuantity > $alert && $previousQuantity <= $alert) {
            $this->resolveLocationStockNotifications($stock);
        }
    }

    public function createGlobalStockNotifications(Product $product, ?float $currentQuantity = null): void
    {
        $recipients = $this->permissionResolver->getLowStockRecipients($product->setting_id);
        $displayQuantity = $currentQuantity ?? $this->thresholdQuantityForProduct($product);

        foreach ($recipients as $user) {
            $this->notificationService->write([
                'user_id' => $user->id,
                'setting_id' => $product->setting_id,
                'location_id' => null,
                'category' => 'stock',
                'type' => 'global_low_stock',
                'title' => 'Stok Global Menipis',
                'message' => "Stok untuk produk {$product->product_name} menipis secara global ({$displayQuantity} / {$product->product_stock_alert}).",
                'source_type' => Product::class,
                'source_id' => $product->id,
                'fingerprint' => "stock:global:{$product->id}:user:{$user->id}",
                'action_url' => route('products.show', $product->id, false),
                'metadata' => [
                    'current_quantity' => $displayQuantity,
                    'threshold' => $product->product_stock_alert,
                ]
            ]);
        }
    }

    public function resolveGlobalStockNotifications(Product $product): void
    {
        $this->notificationService->resolveBySource(
            'stock',
            Product::class,
            $product->id,
            $product->setting_id
        );
    }

    public function createLocationStockNotifications(ProductStock $stock, ?float $currentQuantity = null): void
    {
        $product = $this->productFor($stock);
        if (!$product) {
            return;
        }

        $recipients = $this->permissionResolver->getLowStockRecipients($product->setting_id);
        $displayQuantity = $currentQuantity ?? $this->thresholdQuantityForLocation($stock);

        $locationName = $this->locationNameFor($stock);

        foreach ($recipients as $user) {
            $this->notificationService->write([
                'user_id' => $user->id,
                'setting_id' => $product->setting_id,
                'location_id' => $stock->location_id,
                'category' => 'stock',
                'type' => 'location_low_stock',
                'title' => 'Stok Lokasi Menipis',
                'message' => "Stok untuk produk {$product->product_name} di {$locationName} menipis ({$displayQuantity} / {$product->product_stock_alert}).",
                'source_type' => ProductStock::class,
                'source_id' => $stock->id,
                'fingerprint' => "stock:location:{$stock->id}:user:{$user->id}",
                'action_url' => route('products.show', $product->id, false),
                'metadata' => [
                    'current_quantity' => $displayQuantity,
                    'threshold' => $product->product_stock_alert,
                    'location_name' => $locationName,
                ]
            ]);
        }
    }

    public function resolveLocationStockNotifications(ProductStock $stock): void
    {
        $product = $this->productFor($stock);
        if (!$product) {
            return;
        }

        $this->notificationService->resolveBySource(
            'stock',
            ProductStock::class,
            $stock->id,
            $product->setting_id,
            $stock->location_id
        );
    }

    private function productFor(ProductStock $stock): ?Product
    {
        if ($stock->relationLoaded('product')) {
            return $stock->getRelation('product');
        }

        if (!$stock->product_id) {
            return null;
        }

        $product = Product::find($stock->product_id);
        $stock->setRelation('product', $product);

        return $product;
    }

    private function locationNameFor(ProductStock $stock): string
    {
        if ($stock->relationLoaded('location')) {
            $location = $stock->getRelation('location');
        } elseif ($stock->location_id) {
            $location = Location::find($stock->location_id);
            $stock->setRelation('location', $location);
        } else {
            $location = null;
        }

        return $location?->location_name ?? $location?->name ?? 'Lokasi';
    }
}
