<?php

namespace App\Http\Controllers;

use App\Models\Depot;
use App\Models\Order;
use App\Models\WaterProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    /**
     * Show pickup order form for a specific depot.
     */
    public function create(int $depotId)
    {
        $depot = Depot::with('products')->findOrFail($depotId);

        return view('orders.create', [
            'depot' => $depot,
        ]);
    }

    /**
     * Simpan pesanan baru dengan kalkulasi biaya otomatis (SCRUM-63)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'depot_id' => 'required|exists:depots,id',
            'customer_name' => 'required|string|max:100',
            'customer_phone' => 'required|string|max:20',
            'pickup_time' => 'nullable|string|max:50',
            'gallon_action' => 'required|in:bawa_sendiri,beli_baru,tukar_galon',
            'notes' => 'nullable|string|max:500',
            'products' => 'required|array|min:1',
            'products.*.id' => 'required|exists:water_products,id',
            'products.*.qty' => 'required|integer|min:0',
        ]);

        $depot = Depot::findOrFail($validated['depot_id']);

        $orderItems = [];
        $totalQuantity = 0;
        $waterSubtotal = 0;

        foreach ($validated['products'] as $item) {
            $qty = (int)$item['qty'];
            if ($qty > 0) {
                $product = WaterProduct::where('depot_id', $depot->id)->findOrFail($item['id']);
                $subtotal = $product->price * $qty;
                $waterSubtotal += $subtotal;
                $totalQuantity += $qty;

                $orderItems[] = [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'type' => $product->type,
                    'volume' => $product->volume,
                    'price' => $product->price,
                    'qty' => $qty,
                    'subtotal' => $subtotal,
                ];
            }
        }

        if ($totalQuantity <= 0) {
            return back()->withErrors(['products' => 'Pilih minimal 1 galon atau produk air yang ingin diisi.'])->withInput();
        }

        // Biaya Beli Galon Baru
        $newGallonFee = 0;
        if ($validated['gallon_action'] === 'beli_baru') {
            $newGallonFee = ($depot->new_gallon_fee ?? 35000) * $totalQuantity;
        }

        // Sistem murni Self-Pickup (Ambil Sendiri di Depot) - Tanpa Biaya Antar
        $deliveryFee = 0;
        $totalPrice = $waterSubtotal + $newGallonFee;

        // Generate Nomor Antrean e.g. #A-18
        $todayOrderCount = Order::whereDate('created_at', today())->count();
        $queueLetter = chr(65 + (int)floor($todayOrderCount / 50));
        $queueSeq = str_pad(($todayOrderCount % 50) + 1, 2, '0', STR_PAD_LEFT);
        $queueNumber = "#{$queueLetter}-{$queueSeq}";

        // Generate Nomor Pesanan & PIN 4 digit
        $orderNumber = 'GLK-' . date('Ymd') . '-' . strtoupper(Str::random(5));
        $pickupPin = str_pad(mt_rand(1000, 9999), 4, '0', STR_PAD_LEFT);

        $firstItem = $orderItems[0] ?? null;

        $order = Order::create([
            'order_number' => $orderNumber,
            'queue_number' => $queueNumber,
            'depot_id' => $depot->id,
            'user_id' => Auth::id(),
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'],
            'water_product_id' => $firstItem['product_id'] ?? null,
            'water_product_name' => $firstItem ? ($totalQuantity > $firstItem['qty'] ? $firstItem['name'] . ' (+varian lain)' : $firstItem['name']) : 'Isi Ulang Air Galon',
            'water_type' => $firstItem['type'] ?? 'ro',
            'unit_price' => $firstItem['price'] ?? 8000,
            'quantity' => $totalQuantity,
            'gallon_option' => $validated['gallon_action'] === 'beli_baru' ? 'new_gallon' : 'bring_own',
            'gallon_fee' => $newGallonFee,
            'delivery_type' => 'pickup',
            'delivery_fee' => 0,
            'delivery_address' => null,
            'total_amount' => $totalPrice,
            'pickup_time_estimated' => $validated['pickup_time'] ?? '15-30 Menit Lagi',
            'pickup_pin' => $pickupPin,
            'status' => 'DITERIMA',
            'notes' => $validated['notes'] ?? null,
        ]);
        
        $myOrders = session()->get('my_order_numbers', []);
        $myOrders[] = $order->order_number;
        session()->put('my_order_numbers', array_values(array_unique($myOrders)));

        return redirect()->route('orders.track', $order->order_number)
            ->with('success', 'Pesanan berhasil dibuat! Silakan pantau status antrean Anda.');
    }

    /**
     * Advance status simulation (for demo / testing workflow).
     */
    public function advanceStatus(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        // Alur antrean status berurutan 1 -> 2 -> 3 -> 4 (lalu reset ke 1 untuk demo)
        if ($order->status === 'DITERIMA') {
            $order->status = 'SEDANG_DIISI';
            $message = 'Status antrean diperbarui: 2. Sedang Diproses (Sterilisasi UV & Isi Air).';
        } elseif ($order->status === 'SEDANG_DIISI') {
            $order->status = 'SIAP_DIAMBIL';
            $message = 'Status antrean diperbarui: 3. Siap Diambil! Silakan tunjukkan PIN ke kasir depot.';
        } elseif ($order->status === 'SIAP_DIAMBIL') {
            $order->status = 'SELESAI';
            $message = 'Status antrean diperbarui: 4. Pesanan Selesai diambil.';
        } else {
            $order->status = 'DITERIMA';
            $message = 'Simulasi direset ke: 1. Menunggu Antrean (Diterima).';
        }

        $order->save();

        return redirect()->route('orders.track', $order->order_number)
            ->with('status_updated', $message);
    }

    /**
     * Pelacakan status antrean pesanan (Customer) - Tiket Antrean
     */
    public function track(string $orderNumber)
    {
        $order = Order::with(['depot', 'review'])->where('order_number', $orderNumber)->firstOrFail();

        if (Auth::check() && Auth::user()->role === 'user' && $order->user_id !== Auth::id()) {
            abort(403, 'Anda tidak memiliki akses ke tiket antrean ini.');
        }

        return view('orders.track', compact('order'));
    }

    /**
     * Endpoint API Live Polling Status Pesanan (SCRUM-62)
     * Mengembalikan status antrean real-time dalam JSON
     */
    public function checkStatus(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->first();

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Pesanan tidak ditemukan'], 404);
        }

        return response()->json([
            'success' => true,
            'status' => $order->status,
            'status_label' => $order->status_label,
            'updated_at' => $order->updated_at->diffForHumans(),
        ]);
    }

    /**
     * Halaman daftar antrean & form pencarian tiket (Customer)
     */
    public function index(Request $request)
    {
        $query = Order::with(['depot', 'review'])
            ->where('user_id', Auth::id())
            ->orderBy('created_at', 'desc');

        // Pencarian berdasarkan nomor antrean atau nomor pesanan
        if ($search = $request->input('search')) {
            $cleanSearch = strtoupper(trim($search));
            $query->where(function ($q) use ($cleanSearch) {
                $q->where('order_number', 'like', "%{$cleanSearch}%")
                  ->orWhere('queue_number', 'like', "%{$cleanSearch}%")
                  ->orWhere('customer_phone', 'like', "%{$cleanSearch}%");
            });
        }

        $orders = $query->take(20)->get();

        return view('orders.index', compact('orders'));
    }
}
