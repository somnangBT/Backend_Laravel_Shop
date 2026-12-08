<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PendingKhqrPayment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        // If API / JSON request from React
        if ($request->wantsJson() || $request->is('api/*')) {
            return $this->apiIndex($request);
        }

        // Web Admin Orders Management Listing (lean columns for fast remote Postgres query)
        $query = Order::with([
            'user:id,name,email',
            'orderItems:id,order_id,product_id,quantity,price,discount',
            'orderItems.product:pro_id,pro_name',
        ])->orderBy('created_at', 'desc');

        // Search by order id, customer name, email, phone, or Bakong ref
        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                if (is_numeric($search)) {
                    $q->where('id', (int)$search)
                      ->orWhere('customer_name', 'like', "%{$search}%");
                } else {
                    $q->where('customer_name', 'like', "%{$search}%");
                }
                $q->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('bakong_ref', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        // Filter by order status
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        // Filter by payment status (including quick queue: paid/awaiting orders still pending delivery approval)
        if ($request->filled('payment_status') && $request->input('payment_status') !== 'all') {
            if ($request->input('payment_status') === 'paid_pending_approval') {
                $query->where('status', 'pending')
                      ->whereIn('payment_status', ['paid', 'awaiting_approval']);
            } else {
                $query->where('payment_status', $request->input('payment_status'));
            }
        }

        $orders = $query->paginate(15)->withQueryString();

        // Skip tab-count aggregation during typing search; fetch counts on full load or live-refresh
        if ($request->ajax() && !$request->boolean('with_counts')) {
            $counts = [
                'all' => 0,
                'paid_pending_approval' => 0,
                'pending' => 0,
                'preparing' => 0,
                'delivering' => 0,
                'completed' => 0,
                'cancelled' => 0,
            ];
        } else {
            $agg = DB::table('orders')->selectRaw("
                COUNT(*) as all_count,
                SUM(CASE WHEN status = 'pending' AND payment_status IN ('paid', 'awaiting_approval') THEN 1 ELSE 0 END) as paid_pending_approval,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'preparing' THEN 1 ELSE 0 END) as preparing_count,
                SUM(CASE WHEN status = 'delivering' THEN 1 ELSE 0 END) as delivering_count,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_count,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count
            ")->first();

            $counts = [
                'all' => (int) ($agg->all_count ?? 0),
                'paid_pending_approval' => (int) ($agg->paid_pending_approval ?? 0),
                'pending' => (int) ($agg->pending_count ?? 0),
                'preparing' => (int) ($agg->preparing_count ?? 0),
                'delivering' => (int) ($agg->delivering_count ?? 0),
                'completed' => (int) ($agg->completed_count ?? 0),
                'cancelled' => (int) ($agg->cancelled_count ?? 0),
            ];
        }

        return view('orders.index', compact('orders', 'counts'));
    }

    /**
     * Ultra-lightweight JSON endpoint for real-time Admin order notifications & auto-refresh
     */
    public function livePulse()
    {
        $latest = Order::select('id', 'customer_name', 'total', 'payment_method', 'payment_status', 'status', 'created_at')
            ->orderBy('id', 'desc')
            ->first();

        $summary = DB::table('orders')->selectRaw("
            COUNT(*) as total_count,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN status = 'pending' AND payment_status IN ('paid', 'awaiting_approval') THEN 1 ELSE 0 END) as paid_waiting_count,
            MAX(updated_at) as last_updated_at
        ")->first();

        return response()->json([
            'latest_id' => $latest ? (int) $latest->id : 0,
            'total_count' => (int) ($summary->total_count ?? 0),
            'pending_count' => (int) ($summary->pending_count ?? 0),
            'paid_waiting_count' => (int) ($summary->paid_waiting_count ?? 0),
            'last_updated_at' => (string) ($summary->last_updated_at ?? ''),
            'latest_order' => $latest ? [
                'id' => $latest->id,
                'customer_name' => $latest->customer_name ?: 'Guest Customer',
                'total' => number_format((float) $latest->total, 2),
                'payment_method' => $latest->payment_method ?: 'cash',
                'payment_status' => $latest->payment_status ?: 'pending',
                'status' => $latest->status ?: 'pending',
                'time' => $latest->created_at ? $latest->created_at->timezone('Asia/Phnom_Penh')->format('h:i A') : '',
            ] : null,
        ]);
    }

    /**
     * Kitchen Display System (KDS) View
     */
    public function kitchen(Request $request)
    {
        // Kitchen only displays active cooking orders: pending and preparing
        $orders = Order::with(['orderItems.product', 'user'])
                       ->whereIn('status', ['pending', 'preparing'])
                       ->orderBy('created_at', 'asc') // First-in First-out
                       ->get();

        $stats = [
            'pending' => Order::where('status', 'pending')->count(),
            'preparing' => Order::where('status', 'preparing')->count(),
            'today_completed' => Order::where('status', 'completed')->whereDate('created_at', now()->today())->count(),
        ];

        return view('orders.kitchen', compact('orders', 'stats'));
    }

    /**
     * Update order and payment status quickly
     */
    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'nullable|string|in:pending,preparing,delivering,completed,cancelled',
            'payment_status' => 'nullable|string|in:pending,awaiting_approval,paid,refunded',
        ]);

        $previousStatus = $order->status;
        $previousPaymentStatus = $order->payment_status;

        DB::transaction(function () use ($request, $order, $validated, $previousStatus) {
            if ($request->filled('status')) {
                $order->status = $validated['status'];
            }

            if ($request->filled('payment_status')) {
                $order->payment_status = $validated['payment_status'];
            }

            $order->save();

            // Restore or re-deduct stock atomically when Admin cancels/uncancels an order
            if ($request->filled('status') && $order->status !== $previousStatus) {
                if ($order->status === 'cancelled') {
                    $order->loadMissing('orderItems');
                    foreach ($order->orderItems as $item) {
                        if ($item->product_id && $item->quantity > 0) {
                            Product::where('pro_id', $item->product_id)->increment('qty', (int) $item->quantity);
                        }
                    }
                } elseif ($previousStatus === 'cancelled') {
                    $order->loadMissing('orderItems');
                    foreach ($order->orderItems as $item) {
                        if ($item->product_id && $item->quantity > 0) {
                            Product::where('pro_id', $item->product_id)->decrement('qty', (int) $item->quantity);
                        }
                    }
                }
            }
        });

        $statusChanged = $request->filled('status') && $order->status !== $previousStatus;
        $paymentChanged = $request->filled('payment_status') && $order->payment_status !== $previousPaymentStatus;

        if (($statusChanged && in_array($order->status, ['preparing', 'delivering', 'completed', 'cancelled'])) || $paymentChanged) {
            $this->syncTelegramOrderMessage($order, null, null, 'Admin Panel', false);
        }

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => "Order #{$order->id} status updated to {$order->status}.",
                'order' => [
                    'id' => $order->id,
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                ]
            ]);
        }

        return back()->with('success', "Order #{$order->id} updated successfully!");
    }

    /**
     * One-click Admin Approve Payment & Start Delivery
     */
    public function approveForDelivery(Request $request, Order $order)
    {
        $order->payment_status = 'paid';
        $order->status = 'delivering';
        $order->save();

        $this->syncTelegramOrderMessage($order, null, null, 'Admin Approval', false);

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => "Order #{$order->id} approved for delivery!",
                'order' => $order,
            ]);
        }

        return back()->with('success', "✅ Order #{$order->id} ត្រូវបាន Admin អនុម័តការបង់ប្រាក់ និងបញ្ជូនទៅដឹកជញ្ជូនហើយ!");
    }

    /**
     * API: Real-time Bakong KHQR MD5 Verification for React Checkout
     */
    public function checkBakongPayment(Request $request)
    {
        $request->validate([
            'md5' => ['required', 'string', 'regex:/^[a-fA-F0-9]{32}$/'],
        ]);

        $md5 = strtolower(trim($request->input('md5')));

        // Replay protection: block reusing an MD5 hash already recorded on a paid order
        $alreadyUsed = Order::where('khqr_md5', $md5)
            ->where('payment_status', 'paid')
            ->where('status', '!=', 'cancelled')
            ->exists();
        if ($alreadyUsed) {
            return response()->json([
                'status' => 'error',
                'paid' => false,
                'already_used' => true,
                'message' => '⚠️ ប្រតិបត្តិការ Bakong KHQR នេះត្រូវបានប្រើរួចរាល់ហើយ សូមបង្កើត QR ថ្មី!',
            ]);
        }

        $result = $this->checkBakongMd5($md5);

        return response()->json([
            'status' => 'success',
            'paid' => $result['paid'],
            'bakong_ref' => $result['ref'],
            'sender' => $result['sender'],
            'amount' => $result['amount'],
            'currency' => $result['currency'],
            'message' => $result['paid']
                ? '✅ បានផ្ទៀងផ្ទាត់ការបង់ប្រាក់តាម Bakong ជោគជ័យ!'
                : ($result['message'] ?? 'កំពុងរង់ចាំការបង់ប្រាក់...'),
        ]);
    }

    /**
     * API: Register a Bakong KHQR the moment it is shown at checkout.
     *
     * The checkout page calls this as soon as a dynamic KHQR is generated so
     * the server knows the MD5 + order payload even if the customer closes
     * the browser tab right after paying. The cron checker below then
     * confirms the payment server-side (PayWay-callback style) and creates
     * the real order through the normal store() path.
     */
    public function registerPendingKhqr(Request $request)
    {
        $request->validate([
            'khqr_md5' => ['required', 'string', 'regex:/^[a-fA-F0-9]{32}$/'],
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,pro_id',
            'items.*.quantity' => 'required|integer|min:1|max:500',
            'phone' => 'required|string|min:7|max:30',
            'shipping_address' => 'required|string|min:3|max:500',
            'customer_name' => 'nullable|string|max:255',
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:1000',
            'promo_code' => 'nullable|string|max:50',
            'tax' => 'nullable|numeric|min:0|max:500',
            'shipping' => 'nullable|numeric|min:0|max:500',
        ]);

        $this->ensurePendingKhqrTable();

        $md5 = strtolower(trim((string) $request->input('khqr_md5')));

        // An order already exists for this QR (normal browser flow won the race)
        if (Order::where('khqr_md5', $md5)->where('status', '!=', 'cancelled')->exists()) {
            return response()->json(['success' => true, 'already_ordered' => true]);
        }

        // Server-side verified totals, exactly like a real order placement
        $pricing = $this->computeVerifiedOrderTotals(
            $request->items,
            (float) $request->input('tax', 0),
            (float) $request->input('shipping', 0),
            $request->input('promo_code')
        );
        if (isset($pricing['error'])) {
            return response()->json(['success' => false, 'message' => $pricing['error']], 422);
        }

        $user = Auth::guard('sanctum')->user() ?? Auth::user();

        $payload = $request->only([
            'items', 'customer_name', 'name', 'email', 'phone',
            'shipping_address', 'address', 'notes', 'promo_code', 'tax', 'shipping',
        ]);

        $record = PendingKhqrPayment::firstOrCreate(
            ['md5' => $md5],
            [
                'user_id' => $user ? $user->id : null,
                'payload' => $payload,
                'expected_total' => $pricing['total'],
                'status' => 'pending',
            ]
        );

        return response()->json([
            'success' => true,
            'registered' => $record->wasRecentlyCreated,
        ]);
    }

    /**
     * Cron endpoint (called every minute by an external scheduler):
     * confirms pending Bakong KHQR payments server-side and creates the
     * orders for customers who already closed their browser.
     *
     * Protected by the BAKONG_CRON_KEY secret (X-Cron-Key header or ?key=).
     */
    public function cronCheckPendingKhqr(Request $request)
    {
        $expectedKey = (string) (config('services.bakong.cron_key') ?: env('BAKONG_CRON_KEY', ''));
        $givenKey = (string) ($request->header('X-Cron-Key') ?? $request->query('key', ''));
        if ($expectedKey === '' || !hash_equals($expectedKey, $givenKey)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $this->ensurePendingKhqrTable();

        $summary = [
            'checked' => 0,
            'orders_created' => 0,
            'already_ordered' => 0,
            'still_pending' => 0,
            'failed' => 0,
            'expired' => 0,
        ];

        // QR codes live 14 minutes on the checkout page; after 24h a pending
        // record is treated as abandoned and no longer polled.
        $summary['expired'] = PendingKhqrPayment::where('status', 'pending')
            ->where('created_at', '<', now()->subHours(24))
            ->update(['status' => 'expired']);

        // Newest first, bounded per run so one cron hit stays fast even if
        // many QRs were abandoned.
        $records = PendingKhqrPayment::where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('last_checked_at')
                    ->orWhere('last_checked_at', '<=', now()->subSeconds(50));
            })
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        foreach ($records as $record) {
            $summary['checked']++;
            $record->forceFill([
                'last_checked_at' => now(),
                'attempts' => (int) $record->attempts + 1,
            ])->save();

            // The customer stayed on the page and the normal flow already
            // created the order — just close this record out.
            $existing = Order::where('khqr_md5', $record->md5)
                ->where('status', '!=', 'cancelled')
                ->first();
            if ($existing) {
                $record->update([
                    'status' => 'completed',
                    'order_id' => $existing->id,
                    'bakong_ref' => $existing->bakong_ref,
                ]);
                $summary['already_ordered']++;
                continue;
            }

            $check = $this->checkBakongMd5($record->md5);
            if (!$check['paid']) {
                $summary['still_pending']++;
                continue;
            }

            if (!$this->bakongPaymentMatchesOrder($check, (float) $record->expected_total)) {
                $record->update([
                    'status' => 'failed',
                    'bakong_ref' => $check['ref'],
                    'fail_reason' => 'Paid amount does not match expected total $' . $record->expected_total,
                ]);
                Log::warning('Bakong cron: paid amount mismatch', [
                    'md5' => $record->md5,
                    'expected_total' => $record->expected_total,
                    'paid_amount' => $check['amount'],
                    'paid_currency' => $check['currency'],
                ]);
                $summary['failed']++;
                continue;
            }

            // Paid in full: create the order through the exact same code path
            // as a browser checkout (stock, replay guards, Telegram message).
            $payload = is_array($record->payload) ? $record->payload : [];
            $internal = Request::create('/api/orders', 'POST', array_merge($payload, [
                'payment_method' => 'khqr',
                'khqr_md5' => $record->md5,
            ]));
            $internal->headers->set('Accept', 'application/json');

            $guard = Auth::guard('sanctum');
            try {
                if ($record->user_id && ($pendingUser = User::find($record->user_id))) {
                    $guard->setUser($pendingUser);
                    Auth::setUser($pendingUser);
                }

                $response = $this->store($internal);
                $data = method_exists($response, 'getData') ? $response->getData(true) : null;

                if (is_array($data) && !empty($data['success']) && !empty($data['order_id'])) {
                    $record->update([
                        'status' => 'completed',
                        'order_id' => $data['order_id'],
                        'bakong_ref' => $data['bakong_ref'] ?? $check['ref'],
                    ]);
                    $summary['orders_created']++;
                } else {
                    // Maybe a race: the browser flow created it just now.
                    $raced = Order::where('khqr_md5', $record->md5)
                        ->where('status', '!=', 'cancelled')
                        ->first();
                    if ($raced) {
                        $record->update([
                            'status' => 'completed',
                            'order_id' => $raced->id,
                            'bakong_ref' => $raced->bakong_ref,
                        ]);
                        $summary['already_ordered']++;
                    } else {
                        $record->update([
                            'status' => 'failed',
                            'bakong_ref' => $check['ref'],
                            'fail_reason' => is_array($data) ? ($data['message'] ?? 'Order creation failed') : 'Order creation failed',
                        ]);
                        $summary['failed']++;
                    }
                }
            } catch (\Exception $e) {
                $record->update([
                    'status' => 'failed',
                    'bakong_ref' => $check['ref'],
                    'fail_reason' => $e->getMessage(),
                ]);
                Log::error('Bakong cron order creation failed: ' . $e->getMessage(), ['md5' => $record->md5]);
                $summary['failed']++;
            } finally {
                try { $guard->forgetUser(); } catch (\Throwable $ignored) {}
                try { Auth::forgetUser(); } catch (\Throwable $ignored) {}
            }
        }

        return response()->json(['success' => true] + $summary);
    }

    /**
     * The production database is managed through Vercel env vars, so running
     * migrations against it is not always possible. Create the pending
     * payments table lazily (mirrors the migration) when it is missing.
     */
    private function ensurePendingKhqrTable(): void
    {
        if (Schema::hasTable('pending_khqr_payments')) {
            return;
        }

        Schema::create('pending_khqr_payments', function (Blueprint $table) {
            $table->id();
            $table->string('md5', 32)->unique();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->longText('payload');
            $table->decimal('expected_total', 12, 2);
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('bakong_ref')->nullable();
            $table->text('fail_reason')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * API: Optional Telegram Bot Inline Button Webhook (Approve directly in Telegram)
     */
    public function telegramWebhook(Request $request)
    {
        $secret = config('services.telegram.webhook_secret');
        if (!empty($secret)) {
            $headerSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');
            if (!hash_equals($secret, $headerSecret)) {
                return response()->json(['ok' => false, 'message' => 'Unauthorized webhook'], 403);
            }
        }

        $callback = $request->input('callback_query');
        if (!$callback) {
            return response()->json(['ok' => true]);
        }

        $data = $callback['data'] ?? '';
        $callbackId = $callback['id'] ?? null;
        $chatId = $callback['message']['chat']['id'] ?? null;
        $messageId = $callback['message']['message_id'] ?? null;
        $token = config('services.telegram.bot_token') ?: env('TELEGRAM_BOT_TOKEN');
        $configuredChatId = (string) (config('services.telegram.chat_id') ?: env('TELEGRAM_CHAT_ID'));

        // Verify callback originates from our shop's Telegram admin chat
        if (empty($configuredChatId) || (string) $chatId !== $configuredChatId) {
            return response()->json(['ok' => false, 'message' => 'Forbidden chat'], 403);
        }

        $targetStatus = null;
        $markPaid = false;
        $orderId = null;

        if (str_starts_with($data, 'approve_delivery_')) {
            $orderId = (int) str_replace('approve_delivery_', '', $data);
            $targetStatus = 'delivering';
            $markPaid = true;
        } elseif (preg_match('/^order_status_(\d+)_(preparing|delivering|completed)$/', $data, $matches)) {
            $orderId = (int) $matches[1];
            $targetStatus = $matches[2];
        }

        if ($orderId && $targetStatus) {
            $order = Order::find($orderId);

            if ($order) {
                $adminName = $callback['from']['first_name'] ?? 'Admin';

                if ($order->status === 'cancelled') {
                    if ($token && $callbackId) {
                        Http::timeout(3)->post("https://api.telegram.org/bot{$token}/answerCallbackQuery", [
                            'callback_query_id' => $callbackId,
                            'text' => "❌ Order #{$order->id} ត្រូវបានបោះបង់រួចហើយ!",
                            'show_alert' => false,
                        ]);
                    }
                    $this->syncTelegramOrderMessage(
                        $order,
                        null,
                        null,
                        'Already Cancelled',
                        false,
                        $messageId ? (int) $messageId : null
                    );
                    return response()->json(['ok' => true]);
                }

                if ($markPaid) {
                    $order->payment_status = 'paid';
                }
                $order->status = $targetStatus;
                if ($messageId && Schema::hasColumn('orders', 'telegram_message_id') && empty($order->telegram_message_id)) {
                    $order->telegram_message_id = (int) $messageId;
                }
                $order->save();

                $toastLabel = match ($targetStatus) {
                    'preparing' => '📦 កំពុងវេចខ្ចប់ (Packing)',
                    'delivering' => $markPaid ? '✅ បានអនុម័ត & កំពុងដឹកជញ្ជូន!' : '🛵 កំពុងដឹកជញ្ជូន (Delivering)',
                    'completed' => '✅ ដឹកជញ្ជូនជោគជ័យ (Completed)!',
                    default => strtoupper($targetStatus),
                };

                if ($token && $callbackId) {
                    Http::timeout(3)->post("https://api.telegram.org/bot{$token}/answerCallbackQuery", [
                        'callback_query_id' => $callbackId,
                        'text' => "Order #{$order->id}: {$toastLabel}",
                        'show_alert' => false,
                    ]);
                }

                // Edit the original Telegram order message in-place instead of sending a new reply alert
                $this->syncTelegramOrderMessage(
                    $order,
                    null,
                    null,
                    $adminName,
                    false,
                    $messageId ? (int) $messageId : null
                );
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * API: Get Order History for authenticated React customer (or admin filter)
     */
    public function apiIndex(Request $request)
    {
        $user = Auth::guard('sanctum')->user() ?? Auth::user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required. Please log in again.',
            ], 401);
        }

        $query = Order::with(['items.product', 'orderItems.product'])
                      ->orderBy('created_at', 'desc');

        if ($user->isAdmin()) {
            if ($request->filled('user_id') || $request->filled('email')) {
                $query->where(function ($q) use ($request) {
                    if ($request->filled('user_id')) {
                        $q->where('user_id', $request->input('user_id'));
                    }
                    if ($request->filled('email')) {
                        $request->filled('user_id')
                            ? $q->orWhere('email', $request->input('email'))
                            : $q->where('email', $request->input('email'));
                    }
                });
            }
        } else {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (!empty($user->email)) {
                    $q->orWhere('email', $user->email);
                }
            });
        }

        $orders = $query->limit(50)->get();

        $formattedOrders = $orders->map(function ($order) {
            $itemList = $order->items->isNotEmpty() ? $order->items : $order->orderItems;

            return [
                'id' => $order->id,
                'created_at' => $order->created_at ? $order->created_at->toIso8601String() : now()->toIso8601String(),
                'status' => $order->status ?? 'pending',
                'payment_status' => $order->payment_status ?? 'pending',
                'payment_method' => $order->payment_method ?? 'cash',
                'payment_proof' => $order->payment_proof ?? null,
                'khqr_md5' => $order->khqr_md5 ?? null,
                'bakong_ref' => $order->bakong_ref ?? null,
                'shipping_address' => $order->shipping_address ?? 'Phnom Penh',
                'phone' => $order->phone ?? '',
                'customer_name' => $order->customer_name ?: (optional($order->user)->name ?? 'Customer'),
                'total' => (float)($order->total ?? 0),
                'subtotal' => (float)($order->subtotal ?? 0),
                'shipping' => (float)($order->shipping ?? 0),
                'tax' => (float)($order->tax ?? 0),
                'discount' => (float)($order->discount ?? 0),
                'promo_code' => $order->promo_code ?? null,
                'items' => $itemList->map(function ($item) {
                    $prod = $item->product;
                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'quantity' => (int)($item->quantity ?? 1),
                        'price' => (float)($item->price ?? 0),
                        'product_name' => $prod ? ($prod->pro_name ?? $prod->name) : ('Product #' . $item->product_id),
                        'image' => $prod ? $prod->image : null,
                    ];
                })->values(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $formattedOrders
        ]);
    }

    /**
     * API: Upload payment receipt slip via backend ImgBB proxy (keeps API key off frontend bundle)
     */
    public function uploadSlipApi(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
        ]);

        $apiKey = config('services.imgbb.key') ?: env('IMGBB_API_KEY');
        if (empty($apiKey)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Image upload service is not configured.',
            ], 500);
        }

        try {
            $imageFile = $request->file('image');
            $response = Http::timeout(30)->asForm()->post('https://api.imgbb.com/1/upload', [
                'key' => $apiKey,
                'image' => base64_encode(file_get_contents($imageFile->getRealPath())),
            ]);

            $data = $response->json();
            if ($response->successful() && !empty($data['data']['url'])) {
                return response()->json([
                    'status' => 'success',
                    'url' => $data['data']['url'],
                ]);
            }

            Log::warning('ImgBB slip upload failed: ' . json_encode($data));
        } catch (\Exception $e) {
            Log::error('ImgBB slip upload exception: ' . $e->getMessage());
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Failed to upload payment slip image.',
        ], 502);
    }

    /**
     * API: Cancel an order from React Frontend (requires authenticated owner & restores stock)
     */
    public function cancelApi(Request $request, $id)
    {
        $authUser = Auth::guard('sanctum')->user() ?? Auth::user();
        if (!$authUser) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required. Please log in again.',
            ], 401);
        }

        $txResult = DB::transaction(function () use ($id, $authUser) {
            $order = Order::with('orderItems')->lockForUpdate()->find($id);
            if (!$order) {
                return ['error' => 'Order not found', 'code' => 404];
            }

            $isOwner = $authUser->isAdmin()
                || (int) $authUser->id === (int) $order->user_id
                || (!empty($authUser->email) && strcasecmp((string) $authUser->email, (string) $order->email) === 0);

            if (!$isOwner) {
                return ['error' => 'Unauthorized to cancel this order', 'code' => 403];
            }

            if (in_array($order->status, ['completed', 'delivering'])) {
                return ['error' => 'Cannot cancel an order that is already completed or in delivery', 'code' => 400];
            }

            $wasCancelled = false;
            if ($order->status !== 'cancelled') {
                foreach ($order->orderItems as $item) {
                    if ($item->product_id && $item->quantity > 0) {
                        Product::where('pro_id', $item->product_id)->increment('qty', (int) $item->quantity);
                    }
                }
                $order->status = 'cancelled';
                $order->save();
                $wasCancelled = true;
            }

            return ['order' => $order, 'was_cancelled' => $wasCancelled];
        });

        if (isset($txResult['error'])) {
            return response()->json([
                'status' => 'error',
                'message' => $txResult['error'],
            ], $txResult['code']);
        }

        if (!empty($txResult['was_cancelled'])) {
            $this->syncTelegramOrderMessage($txResult['order'], null, null, 'Customer Cancelled', false);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Order cancelled successfully',
            'data' => $txResult['order'],
        ]);
    }

    public function store(Request $request)
    {
        // Normalize fields sent from React frontend
        if ($request->has('items') && is_array($request->items)) {
            $items = $request->items;
            foreach ($items as &$it) {
                if (!isset($it['product_id']) && isset($it['pro_id'])) {
                    $it['product_id'] = $it['pro_id'];
                }
                if (!isset($it['product_id']) && isset($it['id'])) {
                    $it['product_id'] = $it['id'];
                }
            }
            $request->merge(['items' => $items]);
        }

        if (!$request->filled('shipping_address') && $request->filled('address')) {
            $request->merge(['shipping_address' => $request->address]);
        }
        if (!$request->filled('customer_name') && $request->filled('name')) {
            $request->merge(['customer_name' => $request->name]);
        }

        // ១. ធ្វើ Validation ទិន្នន័យ (តម្លៃពិតនឹងត្រូវគណនាពី Database នៅ Backend)
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,pro_id',
            'items.*.quantity' => 'required|integer|min:1|max:500',
            'items.*.price' => 'nullable|numeric|min:0',
            'subtotal' => 'nullable|numeric|min:0',
            'total' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0|max:500',
            'shipping' => 'nullable|numeric|min:0|max:500',
            'discount' => 'nullable|numeric|min:0',
            'promo_code' => 'nullable|string|max:50',
            'payment_method' => 'nullable|in:cash,khqr,aba_khqr,bakong_aba',
            'khqr_md5' => ['nullable', 'string', 'regex:/^[a-fA-F0-9]{32}$/'],
            'payment_proof' => 'nullable|string|max:1000',
            'bakong_ref' => 'nullable|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'phone' => ($request->is('api/*') || $request->expectsJson())
                ? 'required|string|min:7|max:30'
                : 'nullable|string|max:30',
            'shipping_address' => ($request->is('api/*') || $request->expectsJson())
                ? 'required|string|min:3|max:500'
                : 'nullable|string|max:500',
            'notes' => 'nullable|string|max:1000',
        ]);

        $user = Auth::guard('sanctum')->user() ?? Auth::user();

        // គណនាតម្លៃទំនិញ និង Total ពិតប្រាកដពី Database (ការពារករណីក្លែងបន្លំតម្លៃពី Client)
        $pricing = $this->computeVerifiedOrderTotals(
            $request->items,
            (float) ($request->input('tax', 0)),
            (float) ($request->input('shipping', 0)),
            $request->input('promo_code')
        );

        if (isset($pricing['error'])) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => $pricing['error'],
            ], 422);
        }

        $verifiedItems = $pricing['items'];
        $computedSubtotal = $pricing['subtotal'];
        $computedTax = $pricing['tax'];
        $computedShipping = $pricing['shipping'];
        $computedDiscount = $pricing['discount'];
        $computedTotal = $pricing['total'];
        $normalizedPromo = $pricing['promo_code'];

        // ពិនិត្យការទូទាត់ Bakong KHQR (Auto MD5 Verification + Replay/Amount/Account Guard) ឬ ABA Direct KHQR
        $paymentMethod = $request->input('payment_method', 'cash');
        $khqrMd5 = $request->filled('khqr_md5') ? strtolower(trim((string) $request->input('khqr_md5'))) : null;
        $paymentProof = $request->input('payment_proof');
        if ($paymentProof && !preg_match('#^(https?://|/)#i', trim((string) $paymentProof))) {
            $paymentProof = null;
        }
        $paymentStatus = 'pending';
        $bakongRef = $request->input('bakong_ref');
        $bakongSender = null;

        if (in_array($paymentMethod, ['khqr', 'aba_khqr', 'bakong_aba'])) {
            if ($khqrMd5) {
                // Fast-path replay guard before calling Bakong Open API
                $existingMd5Order = Order::where('khqr_md5', $khqrMd5)
                    ->where('status', '!=', 'cancelled')
                    ->first();
                if ($existingMd5Order) {
                    return response()->json([
                        'success' => false,
                        'status' => 'error',
                        'message' => "កូដ Bakong KHQR នេះត្រូវបានប្រើសម្រាប់ Order #{$existingMd5Order->id} រួចហើយ! សូមបង្កើត QR ថ្មី។",
                    ], 409);
                }

                $bakongCheck = $this->checkBakongMd5($khqrMd5);
                if ($bakongCheck['paid']) {
                    if (!$this->bakongPaymentMatchesOrder($bakongCheck, $computedTotal)) {
                        $paidDisp = ($bakongCheck['currency'] === 'KHR')
                            ? number_format((float) ($bakongCheck['amount'] ?? 0)) . ' KHR'
                            : '$' . number_format((float) ($bakongCheck['amount'] ?? 0), 2);
                        Log::warning('Bakong underpayment or currency mismatch rejected', [
                            'md5' => $khqrMd5,
                            'paid_amount' => $bakongCheck['amount'],
                            'paid_currency' => $bakongCheck['currency'],
                            'expected_usd' => $computedTotal,
                        ]);

                        return response()->json([
                            'success' => false,
                            'status' => 'error',
                            'message' => "ចំនួនទឹកប្រាក់ដែលបានបង់ ({$paidDisp}) មិនគ្រប់តម្លៃសរុប (\${$computedTotal}) នៃការបញ្ជាទិញនេះទេ! សូមផ្ទៀងផ្ទាត់ និងស្កេន QR ថ្មី។",
                        ], 422);
                    }

                    $paymentStatus = 'paid';
                    $bakongRef = $bakongCheck['ref'];
                    $bakongSender = $bakongCheck['sender'];
                }
            }

            if ($paymentStatus !== 'paid' && ($paymentProof || $request->boolean('paid_claimed') || $bakongRef)) {
                $paymentStatus = 'awaiting_approval';
            }
        }

        // Strict guard: never allow placing unpaid Bakong KHQR or proofless ABA KHQR orders
        if (in_array($paymentMethod, ['khqr', 'bakong_aba']) && $paymentStatus !== 'paid') {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'ការទូទាត់តាម Bakong KHQR មិនទាន់បានបង់ប្រាក់ទេ! សូមស្កេនបង់ប្រាក់ជាមុនសិន។',
            ], 422);
        }

        if ($paymentMethod === 'aba_khqr' && $paymentStatus !== 'paid' && empty($paymentProof)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'សម្រាប់ ABA KHQR សូមភ្ជាប់រូបវិក្កយបត្របង់ប្រាក់ (Slip) ជាមុនសិន!',
            ], 422);
        }

        try {
            $txResult = DB::transaction(function () use (
                $request, $user, $paymentMethod, $paymentStatus, $paymentProof,
                $khqrMd5, $bakongRef, $verifiedItems, $computedSubtotal,
                $computedTax, $computedShipping, $computedDiscount, $computedTotal, $normalizedPromo
            ) {
                // Atomic lock-based replay check against concurrent duplicate submissions
                if ($khqrMd5) {
                    $dupMd5 = Order::where('khqr_md5', $khqrMd5)
                        ->where('status', '!=', 'cancelled')
                        ->lockForUpdate()
                        ->first();
                    if ($dupMd5) {
                        return [
                            'error' => "ប្រតិបត្តិការ Bakong KHQR នេះត្រូវបានកត់ត្រាសម្រាប់ Order #{$dupMd5->id} រួចហើយ។",
                            'code' => 409,
                        ];
                    }
                }

                if ($paymentStatus === 'paid' && $bakongRef) {
                    $dupRef = Order::where('bakong_ref', $bakongRef)
                        ->where('payment_status', 'paid')
                        ->where('status', '!=', 'cancelled')
                        ->lockForUpdate()
                        ->first();
                    if ($dupRef) {
                        return [
                            'error' => "លេខយោង Bakong Ref ({$bakongRef}) នេះត្រូវបានប្រើរួចហើយ! សូមបង្កើត QR ថ្មី។",
                            'code' => 409,
                        ];
                    }
                }

                // Lock products & verify available stock atomically
                $neededByProduct = [];
                foreach ($verifiedItems as $vItem) {
                    $pid = $vItem['product_id'];
                    $neededByProduct[$pid] = ($neededByProduct[$pid] ?? 0) + (int) $vItem['quantity'];
                }

                $lockedProducts = Product::whereIn('pro_id', array_keys($neededByProduct))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('pro_id');

                foreach ($neededByProduct as $pid => $neededQty) {
                    $prod = $lockedProducts->get($pid);
                    if (!$prod || (int) $prod->qty < $neededQty) {
                        $avail = $prod ? (int) $prod->qty : 0;
                        $pName = $prod ? $prod->pro_name : ('Product #' . $pid);
                        return [
                            'error' => "សូមអភ័យទោស! ទំនិញ «{$pName}» នៅសល់ស្តុកតែ {$avail} ប៉ុណ្ណោះ (មិនគ្រប់ {$neededQty} ទេ)។",
                            'code' => 422,
                        ];
                    }
                }

                $resolvedUserId = $user ? $user->id : null;

                $customerName = $request->input('customer_name')
                    ?? $request->input('name')
                    ?? ($user ? $user->name : null);

                // ២. បង្កើត Order ដោយប្រើតម្លៃដែលបានគណនាផ្ទៀងផ្ទាត់ពី Server
                $order = Order::create([
                    'user_id' => $resolvedUserId,
                    'customer_name' => $customerName,
                    'subtotal' => $computedSubtotal,
                    'tax' => $computedTax,
                    'shipping' => $computedShipping,
                    'discount' => $computedDiscount,
                    'promo_code' => $normalizedPromo ?: null,
                    'total' => $computedTotal,
                    'status' => 'pending',
                    'email' => $request->email ?? ($user ? $user->email : null),
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus,
                    'payment_proof' => $paymentProof,
                    'khqr_md5' => $khqrMd5,
                    'bakong_ref' => $bakongRef,
                    'shipping_address' => $request->shipping_address ?? 'Phnom Penh',
                    'phone' => $request->phone ?? null,
                ]);

                // ៣. បញ្ចូលផលិតផលទៅក្នុងតារាង Order Items និងកាត់ស្តុក
                foreach ($verifiedItems as $item) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        'price' => $item['price'],
                        'discount' => $item['discount'],
                    ]);
                }

                foreach ($neededByProduct as $pid => $neededQty) {
                    Product::where('pro_id', $pid)->decrement('qty', $neededQty);
                }

                // លុប Cart ចោលក្រោយទិញរួច
                if ($user) {
                    Cart::where('user_id', $user->id)->delete();
                }

                return ['order' => $order];
            });

            if (isset($txResult['error'])) {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => $txResult['error'],
                ], $txResult['code'] ?? 409);
            }

            $order = $txResult['order'];

            // ៤. ផ្ញើសារទៅកាន់ Telegram Bot (១ Order = ១ សារ រក្សាទុក message_id សម្រាប់កែដដែល)
            $this->syncTelegramOrderMessage($order, $verifiedItems, $bakongSender, null, true);

            // ៥. បញ្ជូនលទ្ធផលជោគជ័យត្រឡប់ទៅ React វិញ
            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Order placed successfully',
                'order_id' => $order->id,
                'payment_status' => $order->payment_status,
                'bakong_ref' => $order->bakong_ref,
                'order' => $order
            ], 201);

        } catch (\Exception $e) {
            Log::error('Order creation failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to place order: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show(Order $order)
    {
        $this->authorize('view', $order);
        $order->load(['orderItems.product']);
        return view('cart.show', compact('order'));
    }

    public function create()
    {
        $this->authorize('create', Order::class);
        $products = Product::whereHas('category', function ($q) {
            $q->whereNull('deleted_at');
        })->get();
        
        $cartItems = Cart::where('user_id', Auth::id())->with(['product' => function ($query) {
            $query->whereHas('category', function ($q) {
                $q->whereNull('deleted_at');
            });
        }])->get()->filter(function ($item) {
            return $item->product !== null;
        });
        
        return view('cart.create', compact('products', 'cartItems'));
    }

    public function edit(Order $order)
    {
        $this->authorize('update', $order);
        $products = Product::whereHas('category', function ($q) {
            $q->whereNull('deleted_at');
        })->get();
        $order->load('orderItems');
        return view('cart.edit', compact('order', 'products'));
    }

    public function update(Request $request, Order $order)
    {
        $this->authorize('update', $order);
        
        // ត្រង់នេះ បើ React ហៅមក Cancel អ្នកគ្រូឱ្យវា Return ជា JSON វិញ ដើម្បីកុំឱ្យ Error ពេល Cancel Order
        if ($request->wantsJson() || $request->is('api/*')) {
            $order->update(['status' => 'cancelled']);
            return response()->json(['status' => 'success', 'message' => 'Order cancelled']);
        }

        $request->validate([
            'status' => 'required|in:pending,completed,cancelled',
            'items' => 'required|array',
            'items.*.product_id' => 'required|exists:products,pro_id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        try {
            DB::transaction(function () use ($request, $order) {
                $total = 0;
                $itemsToKeep = [];

                foreach ($request->items as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    if ($product->qty < $item['quantity']) {
                        throw new \Exception("Insufficient stock for {$product->pro_name}");
                    }
                    $total += $product->discounted_price * $item['quantity'];
                    $itemsToKeep[] = $item['product_id'];
                }

                $order->update([
                    'total' => $total,
                    'status' => $request->status,
                ]);

                $order->orderItems()->whereNotIn('product_id', $itemsToKeep)->delete();

                foreach ($request->items as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    $order->orderItems()->updateOrCreate(
                        ['product_id' => $item['product_id']],
                        [
                            'quantity' => $item['quantity'],
                            'price' => $product->discounted_price,
                        ]
                    );
                }
            });

            return redirect()->route('cart.index')->with('success', 'Order updated successfully');
        } catch (\Exception $e) {
            Log::error('Order update failed: ' . $e->getMessage());
            return redirect()->route('cart.index')->with('error', $e->getMessage());
        }
    }

    public function destroy(Order $order)
    {
        $this->authorize('delete', $order);
        $order->delete();
        return redirect()->route('cart.index')->with('success', 'Order deleted successfully');
    }

    /**
     * Compute authoritative order subtotal, discount, total, and items directly from DB product prices.
     */
    private function computeVerifiedOrderTotals(array $items, float $tax, float $shipping, ?string $promoCode = null): array
    {
        $productIds = collect($items)->pluck('product_id')->unique()->values();
        $products = Product::whereIn('pro_id', $productIds)->get()->keyBy('pro_id');

        $computedSubtotal = 0.0;
        $verifiedItems = [];

        foreach ($items as $item) {
            $product = $products->get($item['product_id']);
            if (!$product) {
                return ['error' => 'រកមិនឃើញទំនិញ #' . ($item['product_id'] ?? '?') . ' នៅក្នុងប្រព័ន្ធទេ។'];
            }

            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $dbPrice = max(0.0, (float) $product->price);
            $dbDiscountPct = max(0.0, min(100.0, (float) ($product->discount ?? 0)));
            $rawDiscounted = $product->getRawOriginal('discounted_price');
            $effectiveUnit = ($rawDiscounted !== null && is_numeric($rawDiscounted) && (float) $rawDiscounted > 0)
                ? (float) $rawDiscounted
                : ($dbPrice * (1 - $dbDiscountPct / 100));

            $computedSubtotal += ($effectiveUnit * $qty);
            $verifiedItems[] = [
                'product_id' => $product->pro_id,
                'name' => $product->pro_name,
                'quantity' => $qty,
                'price' => round($dbPrice, 2),
                'discount' => round($dbDiscountPct, 2),
            ];
        }

        $computedSubtotal = round($computedSubtotal, 2);
        $tax = round(max(0.0, $tax), 2);
        $shipping = round(max(0.0, $shipping), 2);

        $normalizedPromo = strtoupper(trim((string) ($promoCode ?? '')));
        $allowedPromos = [
            'KHMER10' => 10,
            'WELCOME15' => 15,
            'DELICIOUS20' => 20,
        ];
        $promoRate = $allowedPromos[$normalizedPromo] ?? 0;
        $computedDiscount = $promoRate > 0 ? round($computedSubtotal * ($promoRate / 100), 2) : 0.0;
        $computedTotal = round(max(0.01, $computedSubtotal + $tax + $shipping - $computedDiscount), 2);

        return [
            'items' => $verifiedItems,
            'subtotal' => $computedSubtotal,
            'tax' => $tax,
            'shipping' => $shipping,
            'discount' => $computedDiscount,
            'promo_code' => $promoRate > 0 ? $normalizedPromo : null,
            'total' => $computedTotal,
        ];
    }

    /**
     * Verify paid amount and currency from NBC Bakong API cover the server-computed USD total.
     */
    private function bakongPaymentMatchesOrder(array $bakongCheck, float $orderTotalUsd): bool
    {
        $paidAmount = (float) ($bakongCheck['amount'] ?? 0);
        $paidCurrency = strtoupper((string) ($bakongCheck['currency'] ?? 'USD'));

        if ($paidCurrency === 'USD') {
            return ($paidAmount + 0.01) >= $orderTotalUsd;
        }

        if ($paidCurrency === 'KHR') {
            $expectedKhr = $orderTotalUsd * 4000;
            return $paidAmount >= ($expectedKhr * 0.98);
        }

        return false;
    }

    /**
     * Query NBC Bakong Open API to check whether a dynamic KHQR MD5 has been paid to this shop.
     */
    private function checkBakongMd5(string $md5): array
    {
        $md5 = strtolower(trim($md5));
        if (!preg_match('/^[a-f0-9]{32}$/', $md5)) {
            return ['paid' => false, 'ref' => null, 'sender' => null, 'amount' => null, 'currency' => null, 'message' => 'Invalid MD5'];
        }

        $token = config('services.bakong.token') ?: env('BAKONG_TOKEN');
        if (empty($token)) {
            return ['paid' => false, 'ref' => null, 'sender' => null, 'amount' => null, 'currency' => null, 'message' => 'BAKONG_TOKEN not configured'];
        }

        try {
            $res = Http::withToken($token)
                ->timeout(8)
                ->post('https://api-bakong.nbc.gov.kh/v1/check_transaction_by_md5', ['md5' => $md5]);

            if ($res->successful()) {
                $body = $res->json();
                if (isset($body['responseCode']) && (int)$body['responseCode'] === 0 && !empty($body['data'])) {
                    $tx = $body['data'];
                    $expectedAccount = strtolower(trim((string) (config('services.bakong.account_id') ?: 'somnang_yorn@bkrt')));
                    $toAccount = strtolower(trim((string) ($tx['toAccountId'] ?? '')));

                    if ($expectedAccount !== '' && $toAccount !== $expectedAccount) {
                        Log::warning('Bakong receiver account mismatch rejected', [
                            'md5' => $md5,
                            'expected' => $expectedAccount,
                            'actual' => $toAccount,
                        ]);
                        return [
                            'paid' => false,
                            'ref' => null,
                            'sender' => null,
                            'amount' => null,
                            'currency' => null,
                            'message' => 'គណនីទទួលប្រាក់ KHQR មិនត្រូវគ្នាជាមួយគណនីហាងឡើយ',
                        ];
                    }

                    return [
                        'paid' => true,
                        'ref' => $tx['externalRef'] ?? $tx['hash'] ?? $md5,
                        'sender' => $tx['fromAccountId'] ?? null,
                        'to_account' => $toAccount,
                        'amount' => isset($tx['amount']) ? (float)$tx['amount'] : null,
                        'currency' => strtoupper((string) ($tx['currency'] ?? 'USD')),
                        'message' => 'Success',
                    ];
                }
                return [
                    'paid' => false,
                    'ref' => null,
                    'sender' => null,
                    'amount' => null,
                    'currency' => null,
                    'message' => $body['responseMessage'] ?? 'Transaction pending',
                ];
            }
        } catch (\Exception $e) {
            Log::warning('Bakong check_transaction_by_md5 error: ' . $e->getMessage());
        }

        return ['paid' => false, 'ref' => null, 'sender' => null, 'amount' => null, 'currency' => null, 'message' => 'Unable to reach Bakong API'];
    }

    /**
     * Send or update the single unified Telegram message for an order (1 order = 1 message).
     * Edits the existing message in-place via editMessageText whenever telegram_message_id is known.
     */
    private function syncTelegramOrderMessage(
        Order $order,
        ?array $items = null,
        ?string $bakongSender = null,
        ?string $updatedBy = null,
        bool $allowFallbackSend = true,
        ?int $knownMessageId = null
    ): void {
        try {
            $token = config('services.telegram.bot_token') ?: env('TELEGRAM_BOT_TOKEN');
            $chatId = config('services.telegram.chat_id') ?: env('TELEGRAM_CHAT_ID');

            if (empty($token) || empty($chatId)) {
                Log::error("Telegram Skipped: Token or Chat ID missing.");
                return;
            }

            $payload = $this->buildTelegramOrderPayload($order, $items, $bakongSender, $updatedBy);
            $payload['chat_id'] = $chatId;

            $hasMsgIdCol = Schema::hasColumn('orders', 'telegram_message_id');
            $existingMessageId = $knownMessageId ?: ($hasMsgIdCol ? (int) ($order->telegram_message_id ?? 0) : 0);

            if ($existingMessageId > 0) {
                $editPayload = $payload;
                $editPayload['message_id'] = $existingMessageId;

                $response = Http::timeout(4)->post("https://api.telegram.org/bot{$token}/editMessageText", $editPayload);
                if ($response->successful()) {
                    return;
                }

                $body = $response->body();
                // Telegram returns 400 if text & markup are identical — already synced, nothing to do
                if (str_contains($body, 'message is not modified')) {
                    return;
                }

                Log::warning('Telegram editMessageText failed: ' . $body);

                // Only resend if explicitly allowed (e.g. deleted message recovery), never spam on routine updates
                if (!$allowFallbackSend) {
                    return;
                }
            } elseif (!$allowFallbackSend) {
                return;
            }

            $response = Http::timeout(4)->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);
            if (!$response->successful()) {
                Log::error('Telegram API sendMessage Failed: ' . $response->body());
                return;
            }

            $sentMessageId = (int) ($response->json('result.message_id') ?? 0);
            if ($sentMessageId > 0 && $hasMsgIdCol) {
                Order::where('id', $order->id)->update(['telegram_message_id' => $sentMessageId]);
                $order->telegram_message_id = $sentMessageId;
            }
        } catch (\Exception $e) {
            Log::error('Telegram notification error: ' . $e->getMessage());
        }
    }

    /**
     * Build the single live Telegram order card payload (message text, slip link preview, and status buttons).
     */
    private function buildTelegramOrderPayload(
        Order $order,
        ?array $items = null,
        ?string $bakongSender = null,
        ?string $updatedBy = null
    ): array {
        if (empty($items)) {
            $order->loadMissing(['orderItems.product', 'user']);
            $items = $order->orderItems->map(function ($orderItem) {
                return [
                    'product_id' => $orderItem->product_id,
                    'name' => optional($orderItem->product)->pro_name ?? ('Product #' . $orderItem->product_id),
                    'quantity' => (int) ($orderItem->quantity ?? 1),
                    'price' => (float) ($orderItem->price ?? 0),
                ];
            })->all();
        } else {
            $order->loadMissing('user');
        }

        $productList = "";
        foreach ($items as $index => $item) {
            $name = $item['name'] ?? ('Product #' . ($item['product_id'] ?? ''));
            $qty = (int) ($item['quantity'] ?? 1);
            $itemTotal = ((float) ($item['price'] ?? 0)) * $qty;
            $productList .= ($index + 1) . ". {$name} (x{$qty}) - $" . number_format($itemTotal, 2) . "\n";
        }

        $customerName = $order->customer_name ?: (optional($order->user)->name ?? 'អតិថិជនទូទៅ (Guest)');
        $isAbaDirect = $order->payment_method === 'aba_khqr';
        $isKhqr = in_array($order->payment_method, ['khqr', 'aba_khqr', 'bakong_aba']);
        $abaAccount = config('services.bakong.aba_account', '007842694');
        $bakongId = config('services.bakong.account_id', 'somnang_yorn@bkrt');

        if ($isAbaDirect) {
            $paymentMethodLabel = "🏦 ABA Direct KHQR (YORN SOMNANG • {$abaAccount})";
        } elseif ($isKhqr) {
            $paymentMethodLabel = "⚡ Bakong KHQR ({$bakongId})";
        } else {
            $paymentMethodLabel = '💵 សាច់ប្រាក់សុទ្ធ (Cash on Delivery)';
        }

        if ($order->payment_status === 'paid' && $order->bakong_ref) {
            $paymentStatusText = "✅ បង់លុយពិតរួចរាល់ (Bakong Verified)\n🧾 Ref: {$order->bakong_ref}" . ($bakongSender ? "\n🏦 ផ្ញើពី: {$bakongSender}" : "");
        } elseif ($order->payment_status === 'awaiting_approval') {
            $dest = $isAbaDirect ? "ABA {$abaAccount}" : "Bakong {$bakongId}";
            $paymentStatusText = "🧾 អតិថិជនបានបង់លុយចូល {$dest} (រង់ចាំ Admin ពិនិត្យ Approve)"
                . ($order->bakong_ref ? "\n🔖 យោង/អ្នកផ្ញើ: {$order->bakong_ref}" : "");
        } elseif ($order->payment_status === 'paid') {
            $paymentStatusText = "✅ Already Paid (បានបង់ប្រាក់រួចរាល់)"
                . ($order->bakong_ref ? "\n🔖 យោង: {$order->bakong_ref}" : "");
        } elseif ($order->payment_status === 'refunded') {
            $paymentStatusText = "↩️ Refunded (បានសងប្រាក់វិញ)";
        } else {
            $paymentStatusText = $isKhqr
                ? "⏳ Not Paid Yet (មិនទាន់បង់ប្រាក់ — រង់ចាំផ្ទៀងផ្ទាត់ KHQR)"
                : "⏳ Not Paid Yet (💵 ទូទាត់ពេលដឹក)";
        }

        $status = $order->status ?: 'pending';
        $headerLine = match ($status) {
            'preparing' => "📦 កំពុងវេចខ្ចប់ទំនិញ (Request #{$order->id})\n📌 ស្ថានភាព: PACKING — កំពុងរៀបចំទំនិញ",
            'delivering' => "🛵 កំពុងដឹកជញ្ជូន (Request #{$order->id})\n📌 ស្ថានភាព: DELIVERING — អ្នកដឹកកំពុងចេញដំណើរ",
            'completed' => "✅ ដឹកជញ្ជូនជោគជ័យ (Request #{$order->id})\n📌 ស្ថានភាព: COMPLETED (Done)",
            'cancelled' => "❌ ការបញ្ជាទិញត្រូវបានបោះបង់ (Request #{$order->id})\n📌 ស្ថានភាព: CANCELLED",
            default => ($order->payment_status === 'paid')
                ? "🎉 ភ្ញៀវបានបង់លុយរួចរាល់ (Request #{$order->id})!\n📌 ស្ថានភាព: ✅ Already Paid — រង់ចាំ Admin Approve"
                : "🛒 មានសំណើបញ្ជាទិញថ្មី (Request #{$order->id})!\n📌 ស្ថានភាព: ⏳ PENDING — រង់ចាំការពិនិត្យ",
        };

        $progressLine = match ($status) {
            'preparing' => '🔄 ដំណើរការ: Pending ✓ → [📦 Packing] → Delivering → Done',
            'delivering' => '🔄 ដំណើរការ: Pending ✓ → Packing ✓ → [🛵 Delivering] → Done',
            'completed' => '🔄 ដំណើរការ: Pending ✓ → Packing ✓ → Delivering ✓ → [✅ Done]',
            'cancelled' => '🔄 ដំណើរការ: ❌ Cancelled',
            default => '🔄 ដំណើរការ: [⏳ Pending] → Packing → Delivering → Done',
        };

        $requestedAt = ($order->created_at ?? now())->timezone('Asia/Phnom_Penh')->format('d M Y, h:i A');
        $updatedAt = ($order->updated_at ?? $order->created_at ?? now())->timezone('Asia/Phnom_Penh')->format('d M Y, h:i A');
        $phone = $order->phone ?: 'មិនទាន់បញ្ជាក់';
        $address = $order->shipping_address ?: 'ភ្នំពេញ';
        $totalUSD = number_format((float) $order->total, 2);
        $totalKHR = number_format((float) $order->total * 4100);
        $adminBase = rtrim(config('app.url') ?: env('APP_URL', 'https://backend-laravel-shop.vercel.app'), '/');
        $adminUrl = "{$adminBase}/orders" . ($status === 'pending' ? '?payment_status=paid_pending_approval' : '');

        $proofDisplayUrl = null;
        if (!empty($order->payment_proof)) {
            $proofDisplayUrl = preg_match('#^https?://#i', $order->payment_proof)
                ? $order->payment_proof
                : "{$adminBase}/" . ltrim($order->payment_proof, '/');
        }

        $message = "{$headerLine}\n{$progressLine}\n\n"
                 . "👤 អតិថិជន: {$customerName}\n"
                 . "📞 ទូរស័ព្ទ: {$phone}\n"
                 . "📍 ទីតាំងដឹក: {$address}\n"
                 . "🕒 ពេលវេលាស្នើទិញ: {$requestedAt}\n";

        if ($status !== 'pending' || $updatedBy) {
            $message .= "⏱ បច្ចុប្បន្នភាពចុងក្រោយ: {$updatedAt}" . ($updatedBy ? " ({$updatedBy})" : "") . "\n";
        }

        $message .= "💳 តាមរយៈ (Via): {$paymentMethodLabel}\n"
                  . "💰 ការបង់ប្រាក់: {$paymentStatusText}\n\n"
                  . "📦 ទំនិញដែលបានទិញ:\n"
                  . ($productList ?: "- មិនមានទិន្នន័យទំនិញ\n")
                  . "\n💵 សរុបទឹកប្រាក់: \${$totalUSD} = ({$totalKHR} ៛)\n";

        if ($proofDisplayUrl) {
            $message .= "🖼 រូបវិក្កយបត្រ: {$proofDisplayUrl}\n";
        }

        $message .= "\n👉 Admin Panel: {$adminUrl}";

        // Guard Telegram's 4096-character sendMessage/editMessageText limit
        if (mb_strlen($message, 'UTF-8') > 4000) {
            $message = mb_substr($message, 0, 3980, 'UTF-8') . "\n…";
        }

        $needsPaymentApproval = $isKhqr && $order->payment_status !== 'paid';
        $buttons = [];
        if ($status === 'pending') {
            $buttons[] = [
                ['text' => '📦 Packing', 'callback_data' => "order_status_{$order->id}_preparing"],
                [
                    'text' => $needsPaymentApproval ? '✅ Approve & ដឹក' : '🛵 ដឹកជញ្ជូន',
                    'callback_data' => $needsPaymentApproval
                        ? "approve_delivery_{$order->id}"
                        : "order_status_{$order->id}_delivering",
                ],
            ];
        } elseif ($status === 'preparing') {
            $buttons[] = [
                [
                    'text' => $needsPaymentApproval ? '✅ Approve & ដឹកជញ្ជូន' : '🛵 ចេញដឹកជញ្ជូន (Delivering)',
                    'callback_data' => $needsPaymentApproval
                        ? "approve_delivery_{$order->id}"
                        : "order_status_{$order->id}_delivering",
                ],
            ];
        } elseif ($status === 'delivering') {
            $buttons[] = [
                ['text' => '✅ រួចរាល់ (Completed)', 'callback_data' => "order_status_{$order->id}_completed"],
            ];
        }

        if (str_starts_with($adminUrl, 'https://')) {
            $buttons[] = [
                ['text' => '🔗 បើក Admin Panel', 'url' => $adminUrl],
            ];
        }

        $payload = [
            'text' => $message,
            'reply_markup' => json_encode(['inline_keyboard' => $buttons]),
        ];

        // Embed receipt photo preview right inside the single order message instead of sending a 2nd photo ping
        if ($proofDisplayUrl && str_starts_with($proofDisplayUrl, 'https://')) {
            $payload['link_preview_options'] = json_encode([
                'is_disabled' => false,
                'url' => $proofDisplayUrl,
                'prefer_large_media' => true,
                'show_above_text' => true,
            ]);
        }

        return $payload;
    }
}