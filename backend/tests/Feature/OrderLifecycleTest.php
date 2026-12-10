<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Category;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function makeProduct(int $stock = 10): Product
    {
        $category = Category::create([
            'name' => 'Test Category',
            'slug' => 'test-category-' . uniqid(),
            'image' => 'category.jpg',
            'description' => 'Test category',
            'is_active' => true,
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Test Jacket',
            'slug' => 'test-jacket-' . uniqid(),
            'description' => 'A test jacket',
            'price' => 100,
            'stock' => $stock,
            'sku' => 'SKU-' . uniqid(),
            'image' => 'jacket.jpg',
            'is_active' => true,
        ]);
    }

    public function test_placing_an_order_reserves_stock_and_notifies_the_customer(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        $product = $this->makeProduct(10);

        CartItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'quantity' => 2,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'shipping_address' => 'Street 1, Phnom Penh',
            'payment_method' => 'cash_on_delivery',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $this->assertSame(8, $product->fresh()->stock);
        $this->assertDatabaseCount('cart_items', 0);
        $this->assertSame(
            1,
            Notification::where('user_id', $user->id)->where('type', 'order_created')->count()
        );
    }

    public function test_cancelling_an_order_restores_stock_once_and_notifies_the_customer(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $product = $this->makeProduct(8);

        $order = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'VAL-TEST-' . uniqid(),
            'subtotal' => 200,
            'shipping_fee' => 0,
            'total' => 200,
            'status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'shipping_address' => 'Street 2, Phnom Penh',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 100,
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(
            1,
            Notification::where('user_id', $customer->id)->where('type', 'order_cancelled')->count()
        );

        // Re-cancelling must not restore stock twice.
        $this->putJson("/api/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(10, $product->fresh()->stock);
    }
}
