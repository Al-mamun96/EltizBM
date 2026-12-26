<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Customer;
use App\Models\Transaction;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;

class OrderController extends Controller
{
    public function __construct(private OrderService $orderService) {}

    // =============================================
    // INDEX
    // =============================================
    public function index(Request $request)
    {
        $bizId = auth()->user()->business_id;

        // Wholesale channel reuses this list, filtered to source=wholesale.
        $wholesale = $request->routeIs('wholesale.*');

        // Source filter tabs: All (default) / POS / Manual-Custom / Web.
        // POS = in-store sale (source pos or POS- number, same rule as Order::isPos()).
        // Manual = manual entry + messenger/telegram custom orders.
        // Web = WooCommerce/web orders. Wholesale list ignores this filter.
        $sourceFilter = $wholesale ? '' : (in_array($request->source, ['pos', 'manual', 'web'], true) ? $request->source : '');
        $applySource = function ($q) use ($sourceFilter) {
            match ($sourceFilter) {
                'pos' => $q->where(fn ($w) => $w->where('source', 'pos')->orWhere('order_number', 'like', 'POS-%')),
                'manual' => $q->whereIn('source', ['manual', 'messenger', 'telegram'])
                              ->where('order_number', 'not like', 'POS-%'),
                'web' => $q->whereIn('source', ['woocommerce', 'web']),
                default => null,
            };
            return $q;
        };

        $query = Order::where('business_id', $bizId)
            ->when($wholesale, fn ($q) => $q->where('source', 'wholesale'))
            ->tap($applySource)
            ->with(['shipments' => fn ($q) => $q->where('courier_name', 'Steadfast')])
            ->orderByDesc('created_at');

        // Status filter
        if ($status = $request->status) {
            $query->where('status', $status);
        }

        // Search
        if ($search = $request->search) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        // Date filter
        if ($from = $request->date_from) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->date_to) {
            $query->whereDate('created_at', '<=', $to);
        }

        $orders = $query->paginate(20);

        // Status counts for tabs — one grouped query instead of seven COUNTs.
        // Scoped to the active source tab so counts match the visible list.
        $counts = Order::where('business_id', $bizId)
            ->when($wholesale, fn ($q) => $q->where('source', 'wholesale'))
            ->tap($applySource)
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        // Source tab counts (whole business, independent of status/search).
        $sourceCounts = ['all' => 0, 'pos' => 0, 'manual' => 0, 'web' => 0];
        if (! $wholesale) {
            $base = fn () => Order::where('business_id', $bizId);
            $sourceCounts = [
                'all'    => $base()->count(),
                'pos'    => $base()->where(fn ($w) => $w->where('source', 'pos')->orWhere('order_number', 'like', 'POS-%'))->count(),
                'manual' => $base()->whereIn('source', ['manual', 'messenger', 'telegram'])->where('order_number', 'not like', 'POS-%')->count(),
                'web'    => $base()->whereIn('source', ['woocommerce', 'web'])->count(),
            ];
        }

        $statusCounts = [
            'all'        => (int) $counts->sum(),
            'pending'    => (int) ($counts['pending']    ?? 0),
            'confirmed'  => (int) ($counts['confirmed']  ?? 0),
            'processing' => (int) ($counts['processing'] ?? 0),
            'shipped'    => (int) ($counts['shipped']    ?? 0),
            'delivered'  => (int) ($counts['delivered']  ?? 0),
            'cancelled'  => (int) ($counts['cancelled']  ?? 0),
        ];

        // Steadfast connection — enables the inline "Send to Steadfast" button.
        $isConnected = \App\Models\CourierSetting::where('business_id', $bizId)
            ->where('provider', 'steadfast')->where('is_active', true)
            ->whereNotNull('api_key')->whereNotNull('api_secret')->exists();

        return view('orders.index', compact('orders', 'statusCounts', 'sourceCounts', 'sourceFilter', 'wholesale', 'isConnected'));
    }

    // =============================================
    // CREATE
    // =============================================
    public function create()
{
    $bizId     = auth()->user()->business_id;
    $products  = \App\Models\Product::where('business_id', $bizId)->where('is_active', true)->get();
    $customers = \App\Models\Customer::where('business_id', $bizId)->orderBy('name')->get();
    $cartItems = [];
    $wholesale = request()->routeIs('wholesale.*');
    return view('orders.form', compact('products', 'customers', 'cartItems', 'wholesale') + $this->stockData($bizId));
}
    // =============================================
    // STORE
    // =============================================
    public function store(StoreOrderRequest $request)
    {
        $bizId = auth()->user()->business_id;
        // Only manual and wholesale channels create orders through this form.
        $source = $request->input('source') === 'wholesale' ? 'wholesale' : 'manual';
        $order = $this->orderService->create($request->validated() + ['created_by' => auth()->id()], $bizId, $source);

        if ($request->status === 'confirmed') {
            $this->orderService->notifyConfirmed($order, auth()->user()->business->name);
        }

        $redirect = $source === 'wholesale' ? 'wholesale.index' : 'orders.index';
        return redirect()->route($redirect)->with('success', ucfirst($source) . ' order placed successfully!');
    }

    // =============================================
    // SHOW
    // =============================================
    public function show(Order $order)
    {
        $this->authorize($order);
        $order->load(['items.product', 'shipments', 'customer']);
        $business = auth()->user()->business;
        $isConnected = \App\Models\CourierSetting::where('business_id', $order->business_id)
            ->where('provider', 'steadfast')->where('is_active', true)
            ->whereNotNull('api_key')->whereNotNull('api_secret')->exists();
        return view('orders.show', compact('order', 'business', 'isConnected'));
    }

    // =============================================
    // EDIT
    // =============================================
   public function edit(Order $order)
{
    abort_if($order->business_id !== auth()->user()->business_id, 403);
    $bizId     = auth()->user()->business_id;
    $products  = \App\Models\Product::where('business_id', $bizId)->where('is_active', true)->get();
    $customers = \App\Models\Customer::where('business_id', $bizId)->orderBy('name')->get();
    $cartItems = $order->items->map(function($i) {
        return [
            'product_id' => $i->product_id,
            'name'       => $i->product_name,
            'price'      => (float) $i->price,
            'cost_price' => (float) $i->cost_price,
            'qty'        => (int) $i->quantity,
            'unit'       => 'pcs',
            'discount'   => (float) $i->discount,
        ];
    })->values()->toArray();
    return view('orders.form', compact('order', 'products', 'customers', 'cartItems') + $this->stockData($bizId, $order));
}

    // =============================================
    // UPDATE
    // =============================================
    /**
     * Partial delivery: the courier tells us how much was collected but not WHICH
     * items came back, so the admin picks them here and we return that stock.
     */
    public function partialReturn(Request $request, Order $order)
    {
        $this->authorize($order);

        $request->validate([
            'returns'   => 'required|array',
            'returns.*' => 'nullable|integer|min:0',
        ]);

        $order->load('items');

        // Never accept more than what was ordered for a line.
        $lines = [];
        foreach ($order->items as $item) {
            if (!$item->product_id) continue;
            $qty = (int) ($request->input("returns.{$item->id}") ?? 0);
            if ($qty <= 0) continue;
            $lines[$item->product_id] = ($lines[$item->product_id] ?? 0) + min($qty, (int) $item->quantity);
        }

        if (empty($lines)) {
            return back()->with('error', 'Enter at least one returned quantity.');
        }

        $restored = app(\App\Services\StockService::class)->restorePartial($order, $lines);

        return back()->with('success', "✅ {$restored} item(s) returned to stock.");
    }

    /**
     * Wholesale exchange: return some items from a past order and buy new ones in one
     * go. Returned stock is restored (at the price it was originally sold), and a NEW
     * net order is created where the return value is applied as a credit (discount),
     * so the customer only pays (new items − returned value). Revenue stays correct
     * because the new order's total is already the net.
     */
    public function exchangeForm(Order $order)
    {
        $this->authorize($order);
        $order->load('items');
        $bizId    = $order->business_id;
        $products = \App\Models\Product::where('business_id', $bizId)->where('is_active', true)->get();
        return view('orders.exchange', compact('order', 'products'));
    }

    public function exchangeStore(Request $request, Order $order)
    {
        $this->authorize($order);

        $request->validate([
            'returns'              => 'array',
            'returns.*.qty'        => 'nullable|integer|min:0',
            'returns.*.price'      => 'nullable|numeric|min:0',
            'items'                => 'required|array|min:1',
            'items.*.product_id'   => 'required|integer',
            'items.*.product_name' => 'required|string',
            'items.*.price'        => 'required|numeric|min:0',
            'items.*.quantity'     => 'required|integer|min:1',
            'items.*.total'        => 'required|numeric|min:0',
            'paid_amount'          => 'nullable|numeric|min:0',
            'payment_method'       => 'required|string|max:50',
        ]);

        $order->load('items');
        $bizId = $order->business_id;

        // 1) Returned lines + credit at the return price the admin entered (defaults
        //    to the original sold price, but is editable on the form).
        $returnLines  = [];   // product_id => qty
        $returnCredit = 0.0;
        $returnedQty  = 0;
        foreach ($order->items as $it) {
            if (!$it->product_id) continue;
            $q = (int) ($request->input("returns.{$it->id}.qty") ?? 0);
            if ($q <= 0) continue;
            $q = min($q, (int) $it->quantity);
            $price = $request->has("returns.{$it->id}.price")
                ? (float) $request->input("returns.{$it->id}.price")
                : (float) $it->price;
            $returnLines[$it->product_id] = ($returnLines[$it->product_id] ?? 0) + $q;
            $returnCredit += $q * $price;
            $returnedQty  += $q;
        }

        $newSubtotal = collect($request->items)->sum('total');

        if ($returnCredit > $newSubtotal) {
            return back()->withInput()->with('error',
                'Return credit (৳' . number_format($returnCredit) . ') is more than the new purchase (৳'
                . number_format($newSubtotal) . '). Add more items or reduce returns.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $request, $bizId, $returnLines, $returnCredit, $returnedQty) {
            // Restock the returned items (audited).
            if (!empty($returnLines)) {
                app(\App\Services\StockService::class)->restorePartial($order, $returnLines);
            }

            // Create the net new order — return credit rides in as the discount.
            $data                 = $request->all();
            $data['discount']     = $returnCredit;
            $data['created_by']   = auth()->id();
            $data['customer_id']  = $order->customer_id;
            $data['customer_name']= $order->customer_name;
            $data['customer_phone']= $order->customer_phone;
            $data['status']       = $request->status ?: 'confirmed';
            $data['notes']        = 'Exchange for Order #' . $order->order_number
                                    . ' — returned ' . $returnedQty . ' item(s), credit ৳' . number_format($returnCredit)
                                    . ($request->notes ? "\n" . $request->notes : '');

            $this->orderService->create($data, $bizId, $order->source === 'wholesale' ? 'wholesale' : 'manual');
        });

        return redirect()->route('orders.index')
            ->with('success', 'Exchange done — returned items restocked, net order created.');
    }

    /**
     * Manual exchange — the customer returns items from a past order that was NEVER
     * entered in the app (manual invoice). Both the returned items and the new items
     * are picked from the catalog; returned stock is restored and the return value is
     * applied as a credit on the net new order.
     */
    public function manualExchangeForm()
    {
        $bizId     = auth()->user()->business_id;
        $products  = \App\Models\Product::where('business_id', $bizId)->where('is_active', true)->get();
        $customers = \App\Models\Customer::where('business_id', $bizId)->orderBy('name')->get();
        return view('orders.manual-exchange', compact('products', 'customers'));
    }

    public function manualExchangeStore(Request $request)
    {
        $bizId = auth()->user()->business_id;

        $request->validate([
            'returns'              => 'array',
            'returns.*.product_id' => 'required|integer',
            'returns.*.quantity'   => 'required|integer|min:1',
            'returns.*.price'      => 'required|numeric|min:0',
            'items'                => 'required|array|min:1',
            'items.*.product_id'   => 'required|integer',
            'items.*.product_name' => 'required|string',
            'items.*.price'        => 'required|numeric|min:0',
            'items.*.quantity'     => 'required|integer|min:1',
            'items.*.total'        => 'required|numeric|min:0',
            'customer_name'        => 'required|string|max:100',
            'paid_amount'          => 'nullable|numeric|min:0',
            'payment_method'       => 'required|string|max:50',
        ]);

        // Return lines + credit (price entered manually since the old invoice isn't here).
        $returnLines  = [];
        $returnCredit = 0.0;
        $returnedQty  = 0;
        foreach ($request->returns ?? [] as $r) {
            $q  = (int) ($r['quantity'] ?? 0);
            $pid = (int) ($r['product_id'] ?? 0);
            if ($q <= 0 || !$pid) continue;
            $returnLines[$pid] = ($returnLines[$pid] ?? 0) + $q;
            $returnCredit     += $q * (float) ($r['price'] ?? 0);
            $returnedQty      += $q;
        }

        $newSubtotal = collect($request->items)->sum('total');
        if ($returnCredit > $newSubtotal) {
            return back()->withInput()->with('error',
                'Return credit (৳' . number_format($returnCredit) . ') is more than the new purchase (৳'
                . number_format($newSubtotal) . '). Add more items or reduce returns.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $bizId, $returnLines, $returnCredit, $returnedQty) {
            if (!empty($returnLines)) {
                app(\App\Services\StockService::class)->restoreLines($bizId, $returnLines, 'Manual exchange return');
            }

            $data                  = $request->all();
            $data['discount']      = $returnCredit;
            $data['created_by']    = auth()->id();
            $data['status']        = $request->status ?: 'confirmed';
            $data['notes']         = 'Manual exchange — returned ' . $returnedQty . ' item(s), credit ৳'
                                     . number_format($returnCredit) . ($request->notes ? "\n" . $request->notes : '');

            $this->orderService->create($data, $bizId, 'wholesale');
        });

        return redirect()->route('orders.index')
            ->with('success', 'Manual exchange done — returned items restocked, net order created.');
    }

    public function update(Request $request, Order $order)
    {
        $this->authorize($order);

        $request->validate([
            'customer_name' => 'required|string|max:100',
            'status' => 'required|in:pending,confirmed,processing,shipped,delivered,completed,cancelled,returned,refunded',
            'items' => 'sometimes|array|min:1',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.price' => 'required_with:items|numeric|min:0',
            'payment_method'=> 'required|string',
            'order_date'    => 'nullable|date|before_or_equal:today',
        ]);

        $bizId = $order->business_id;
        $stock = app(\App\Services\StockService::class);

        DB::transaction(function () use ($request, $order, $bizId, $stock) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // A partial return has already put units back, so rewriting the lines
            // would make the order's history unrestorable.
            if ($request->has('items') && $stock->hasPartialReturns($order)) {
                throw ValidationException::withMessages(['items' => 'Items cannot be edited after a partial return.']);
            }
            // Discount & shipping fall back to the order's existing values.
            $discount = floatval($request->discount ?? $order->discount);
            $shipping = floatval($request->shipping_charge ?? $order->shipping_charge);

            if ($request->has('items')) {
                $subtotal = $this->orderService->replaceItems($order, $request->items);
                $order->update(['subtotal' => $subtotal]);
            }

            // Total is always derived server-side, never trusted from the client.
            // $order->subtotal reflects the new items (if provided) or the existing value.
            $total = max(0, $order->subtotal - $discount + $shipping);
            $paid     = floatval($request->paid_amount ?? $order->paid_amount);
            $due      = max(0, $total - $paid);

            $payStatus = 'unpaid';
            if ($paid >= $total && $total > 0) $payStatus = 'paid';
            elseif ($paid > 0)                 $payStatus = 'partial';

            $order->update([
                'payment_status'   => $payStatus,
                'payment_method'   => $request->payment_method,
                'customer_name'    => $request->customer_name,
                'customer_phone'   => $request->customer_phone,
                'shipping_address' => $request->shipping_address,
                'shipping_area'    => $request->shipping_area,
                'shipping_district'=> $request->shipping_district,
                'discount'         => $discount,
                'shipping_charge'  => $shipping,
                'total'            => $total,
                'paid_amount'      => $paid,
                'due_amount'       => $due,
                'notes'            => $request->notes,
            ]);

            $this->applyStatusTransition($order, $request->status);

            // Allow correcting the order (sale) date, keeping clock time on that day.
            if ($request->filled('order_date')) {
                $newDate = \Illuminate\Support\Carbon::parse($request->order_date);
                $order->created_at = $newDate->copy()->setTimeFrom($order->created_at ?? now());
                $order->save();

                // Keep the linked income transactions on the same day so dashboard,
                // Accounts > Income and P&L all reflect the corrected sale date.
                \App\Models\Transaction::where('order_id', $order->id)
                    ->update(['transaction_date' => $newDate->toDateString()]);
            }
        });

        return redirect()->route('orders.show', $order)
            ->with('success', 'Order updated!');
    }

    // =============================================
    // UPDATE STATUS (quick update)
    // =============================================
    public function updateStatus(Request $request, Order $order)
    {
        $this->authorize($order);

        $bizId    = auth()->user()->business_id;
        $bizName  = auth()->user()->business->name;

        if ($request->action === 'collect_payment') {
            $amount = floatval($request->collect_amount ?? 0);
            if ($amount <= 0) {
                return back()->with('error', 'Enter a valid amount to collect.');
            }
            $amount = min($amount, (float) $order->due_amount);
            if ($amount <= 0) {
                return back()->with('error', 'This order has no outstanding due.');
            }
            $request->validate(['collect_date' => 'nullable|date|before_or_equal:today']);
            $this->orderService->collectPayment($order, $amount, $request->collect_date);
            $this->orderService->notifyPaymentReceived($order, $amount, $bizName);
            return back()->with('success', "৳{$amount} collected!");
        }

        $request->validate([
            'status' => 'required|in:pending,confirmed,processing,shipped,delivered,completed,cancelled,returned,refunded',
        ]);

        DB::transaction(function () use ($order, $request) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->applyStatusTransition($locked, $request->status);
        });

        return back()->with('success', 'Order status updated!');
    }

    // =============================================
    // INVOICE
    // =============================================
    public function invoice(Order $order)
    {
        $this->authorize($order);
        $order->load(['items.product', 'customer', 'shipments']);
        $business = auth()->user()->business;
        return view('orders.invoice', compact('order', 'business'));
    }

    public function downloadPdf(Order $order)
    {
        $this->authorize($order);
        $order->load(['items.product', 'customer', 'shipments']);
        $business = auth()->user()->business;

        $pdf = Pdf::loadView('orders.invoice-pdf', compact('order', 'business'))
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'sans-serif')
            ->setOption('isRemoteEnabled', true);

        return $pdf->download("Invoice-{$order->order_number}.pdf");
    }

    // =============================================
    // PICKING LIST  (bulk PDF for selected orders)
    // =============================================
    public function pickingList(Request $request)
    {
        $bizId = auth()->user()->business_id;

        $ids = collect(explode(',', (string) $request->query('ids')))
            ->map(fn ($i) => (int) trim($i))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return back()->with('error', 'No orders selected for the picking list.');
        }

        $orders = Order::where('business_id', $bizId)
            ->whereIn('id', $ids)
            ->with(['items.product', 'items.variant'])
            ->orderBy('created_at')
            ->get();

        if ($orders->isEmpty()) {
            return back()->with('error', 'No matching orders found.');
        }

        // Consolidated pick summary: product (+variant) → total qty across all
        // selected orders, so stock can be pulled in one pass.
        // Order items don't store their own sku/variant, so fall back to the
        // linked product/variant for the SKU.
        $summary = [];
        foreach ($orders as $o) {
            foreach ($o->items as $it) {
                if (!$it->product_id && !$it->variant_id) continue; // skip free-text lines
                $sku  = $it->sku ?: ($it->variant?->sku ?: $it->product?->sku);
                $name = $it->product_name ?: ($it->product?->name ?: 'Item');
                if ($it->variant?->name) $name .= ' — ' . $it->variant->name;
                $key  = mb_strtolower(trim($name . '|' . $sku));
                if (!isset($summary[$key])) {
                    $summary[$key] = [
                        'name' => $name,
                        'sku'  => $sku,
                        'qty'  => 0,
                    ];
                }
                $summary[$key]['qty'] += (int) $it->quantity;
            }
        }
        uasort($summary, fn ($a, $b) => strcmp($a['name'], $b['name']));

        $totalItems = collect($summary)->sum('qty');
        $business   = auth()->user()->business;

        $pdf = Pdf::loadView('orders.picking-list-pdf', compact('orders', 'summary', 'totalItems', 'business'))
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'sans-serif')
            ->setOption('isRemoteEnabled', true); // allow @font-face to load the local Bengali TTF

        return $pdf->stream('picking-list-' . now()->format('Ymd-His') . '.pdf');
    }

    public function receipt(Order $order)
    {
        $this->authorize($order);
        $order->load(['items.product', 'customer']);
        $business = auth()->user()->business;
        return view('orders.receipt', compact('order', 'business'));
    }

    public function printInvoice(Order $order)
    {
        return $this->invoice($order);
    }

    // =============================================
    // DESTROY
    // =============================================
    public function destroy(Order $order)
    {
        // Deleting financial/operational records is admin-only; the UI hides these
        // buttons for other roles but the endpoint must enforce it too.
        abort_unless(auth()->user()->isAdmin(), 403, 'Only an admin can delete this.');
        $this->authorize($order);

        $this->logActivity('deleted', $order, [
            'order_number' => $order->order_number,
            'total'        => $order->total,
            'status'       => $order->status,
        ]);

        DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            // Restore stock (scoped + logged) only for orders that still hold stock —
            // cancelled/returned orders already had their stock restored.
            if (!in_array($order->status, ['cancelled', 'returned', 'refunded'])) {
                app(\App\Services\StockService::class)->restoreForOrder($order);
            }

            // Remove this order's money from the books: drop its linked income/expense
            // transactions and roll back any due it was holding against the customer.
            if ($order->customer_id && $order->due_amount > 0) {
                Customer::where('id', $order->customer_id)->decrement('due_amount', $order->due_amount);
            }
            Transaction::where('order_id', $order->id)->delete();

            $order->delete();
        });

        return redirect()->route('orders.index')
            ->with('success', 'Order deleted.');
    }

    // =============================================
    // EXPORT CSV
    // =============================================
    public function export(Request $request)
    {
        $bizId = auth()->user()->business_id;

        $query = Order::where('business_id', $bizId)->orderByDesc('created_at');
        if ($status = $request->status) $query->where('status', $status);
        // Keep CSV export scoped to the active source tab (pos/manual/web).
        match ($request->source) {
            'pos' => $query->where(fn ($w) => $w->where('source', 'pos')->orWhere('order_number', 'like', 'POS-%')),
            'manual' => $query->whereIn('source', ['manual', 'messenger', 'telegram'])->where('order_number', 'not like', 'POS-%'),
            'web' => $query->whereIn('source', ['woocommerce', 'web']),
            default => null,
        };
        if ($from = $request->date_from) $query->whereDate('created_at', '>=', $from);
        if ($to   = $request->date_to)   $query->whereDate('created_at', '<=', $to);

        $orders   = $query->get();
        $filename = 'orders-' . date('Y-m-d') . '.csv';
        $headers  = ['Content-Type' => 'text/csv', 'Content-Disposition' => "attachment; filename=\"{$filename}\""];

        $callback = function () use ($orders) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Order #', 'Date', 'Customer', 'Phone', 'Address', 'Status', 'Payment Status', 'Payment Method', 'Total', 'Paid', 'Due']);
            foreach ($orders as $o) {
                fputcsv($handle, [
                    $o->order_number,
                    $o->created_at->format('Y-m-d H:i'),
                    $o->customer_name,
                    $o->customer_phone,
                    trim($o->shipping_address.' '.$o->shipping_area.' '.$o->shipping_district),
                    $o->status,
                    $o->payment_status,
                    $o->payment_method,
                    $o->total,
                    $o->paid_amount,
                    $o->due_amount,
                ]);
            }
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    // =============================================
    private function stockData(int $bizId, ?Order $order = null): array
    {
        $stockProducts = Product::where('business_id', $bizId)->get(['id', 'track_stock', 'stock'])->keyBy('id');
        // Units this order already holds, so the form can offer them back to the user.
        $heldStock = $order && $order->holdsStock()
            ? $order->items->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity'))
            : collect();

        return compact('stockProducts', 'heldStock');
    }

    private function authorize(Order $order): void
    {
        abort_if($order->business_id !== auth()->user()->business_id, 403);
    }
    private function applyStatusTransition(Order $order, string $status): void
    {
        $previous = $order->status;
        if ($status === $previous) return;

        $terminal = ['cancelled', 'returned', 'refunded'];
        if (in_array($previous, $terminal, true) && !in_array($status, $terminal, true)) {
            throw ValidationException::withMessages([
                'status' => 'A cancelled, returned, or refunded order cannot be reopened automatically.',
            ]);
        }

        if (in_array($status, $terminal, true) && !in_array($previous, $terminal, true)) {
            $this->orderService->cancel($order, $status);
            return;
        }
        $order->update(['status' => $status]);

        if ($status === 'confirmed') {
            $this->orderService->notifyConfirmed($order, auth()->user()->business->name);
        }
        if ($status === 'delivered' && $order->payment_method === 'cod' && $order->payment_status !== 'paid') {
            $this->orderService->completeCod($order);
        }
    }
}
