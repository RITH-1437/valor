<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function __construct(
        private NotificationService $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orders = Order::with('items.product.images')
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => OrderResource::collection($orders),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shipping_address' => 'required|string',
            'payment_method' => 'required|string|in:credit_card,debit_card,cash_on_delivery',
        ]);

        $user = $request->user();
        $cartItems = CartItem::with('product')->where('user_id', $user->id)->get();

        if ($cartItems->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Cart is empty.',
            ], 422);
        }

        try {
            $order = DB::transaction(function () use ($user, $cartItems, $validated) {
                $products = Product::whereIn('id', $cartItems->pluck('product_id'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $subtotal = 0;

                foreach ($cartItems as $item) {
                    $product = $products->get($item->product_id);
                    if (! $product) {
                        throw ValidationException::withMessages([
                            'cart' => ['A product in your cart is no longer available.'],
                        ]);
                    }
                    if ($product->stock < $item->quantity) {
                        throw ValidationException::withMessages([
                            'stock' => ["Insufficient stock for {$product->name}."],
                        ]);
                    }
                    $price = $product->discount_price ?? $product->price;
                    $subtotal += $price * $item->quantity;
                }

                $shipping = $subtotal > 200 ? 0 : 15;
                $total = $subtotal + $shipping;

                $order = Order::create([
                    'user_id' => $user->id,
                    'order_number' => 'VAL-' . strtoupper(uniqid()),
                    'subtotal' => $subtotal,
                    'shipping_fee' => $shipping,
                    'total' => $total,
                    'status' => 'pending',
                    'payment_method' => $validated['payment_method'],
                    'shipping_address' => $validated['shipping_address'],
                ]);

                foreach ($cartItems as $item) {
                    $product = $products->get($item->product_id);
                    $price = $product->discount_price ?? $product->price;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item->product_id,
                        'quantity' => $item->quantity,
                        'price' => $price,
                    ]);

                    $product->decrement('stock', $item->quantity);
                }

                CartItem::where('user_id', $user->id)->delete();

                return $order;
            });
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? 'Order could not be placed.';
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        $order->load('items.product.images');

        $this->notificationService->orderCreated(
            $order->user_id,
            $order->order_number,
            (float) $order->total
        );

        $this->notificationService->sendOrderEmail(
            $order->user->email,
            $order->user->name,
            $order->order_number,
            'pending'
        );

        return response()->json([
            'success' => true,
            'message' => 'Order placed successfully.',
            'data' => new OrderResource($order),
        ], 201);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $order->load('items.product.images');

        return response()->json([
            'success' => true,
            'data' => new OrderResource($order),
        ]);
    }

    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:pending,confirmed,processing,shipped,delivered,cancelled',
        ]);

        $previousStatus = $order->status;
        $newStatus = $validated['status'];

        DB::transaction(function () use ($order, $previousStatus, $newStatus) {
            $order->update(['status' => $newStatus]);

            if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled') {
                $order->restoreStock();
            }
        });

        $order->load('items.product.images');

        return response()->json([
            'success' => true,
            'message' => 'Order status updated.',
            'data' => new OrderResource($order),
        ]);
    }
}
