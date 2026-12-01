<?php
namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Book;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $userId = Auth::id();
        $query = Order::with('details.book')->where('user_id', $userId);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->orderBy('created_at', 'desc')->get();

        $counts = [
            'all' => Order::where('user_id', $userId)->count(),
            'Waiting Confirmation' => Order::where('user_id', $userId)->where('status', 'Waiting Confirmation')->count(),
            'Processing' => Order::where('user_id', $userId)->where('status', 'Processing')->count(),
            'Shipped' => Order::where('user_id', $userId)->where('status', 'Shipped')->count(),
            'Completed' => Order::where('user_id', $userId)->where('status', 'Completed')->count(),
            'Cancelled' => Order::where('user_id', $userId)->where('status', 'Cancelled')->count(),
            'Rejected' => Order::where('user_id', $userId)->where('status', 'Rejected')->count(),
        ];

        return view('user.transactions', compact('orders', 'counts'));
    }

    public function show($id)
    {
        $order = Order::with(['details.book'])->where('user_id', Auth::id())->findOrFail($id);
        return view('user.transaction_detail', compact('order'));
    }

    public function cancel(Request $request)
    {
        $request->validate([
            'order_id' => 'required|integer',
            'cancel_reason' => 'required|string|max:500',
        ], [
            'cancel_reason.required' => 'Silakan tuliskan alasan pembatalan pesanan.',
        ]);

        $order = Order::with('details')->where('user_id', Auth::id())->findOrFail($request->order_id);

        // Hanya bisa dibatalkan jika masih Waiting Confirmation (belum dikonfirmasi/dikemas)
        if ($order->status !== 'Waiting Confirmation') {
            return back()->with('error', 'Pesanan tidak dapat dibatalkan karena sudah dikonfirmasi atau sedang dikemas.');
        }

        DB::beginTransaction();
        try {
            $order->update([
                'status' => 'Cancelled',
                'cancel_reason' => trim($request->cancel_reason),
            ]);

            foreach ($order->details as $detail) {
                Book::where('id', $detail->book_id)->lockForUpdate()->increment('stock_sale', $detail->qty);
            }

            DB::commit();
            return redirect('/user/transactions')->with('success', 'Pesanan berhasil dibatalkan.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }

    public function uploadReceipt(Request $request, $id)
    {
        $order = Order::where('user_id', Auth::id())->findOrFail($id);

        if ($order->status !== 'Waiting Confirmation') {
            return back()->with('error', 'Bukti pembayaran hanya dapat diunggah saat status pesanan masih Menunggu Konfirmasi.');
        }

        $request->validate([
            'payment_receipt' => 'required|file|mimes:jpeg,png,jpg,webp,pdf|max:10240'
        ], [
            'payment_receipt.required' => 'Pilih file bukti pembayaran terlebih dahulu.',
            'payment_receipt.file' => 'Bukti pembayaran harus berupa file gambar atau PDF.',
            'payment_receipt.mimes' => 'Format file harus JPG, PNG, WEBP, atau PDF.',
            'payment_receipt.max' => 'Ukuran file maksimal adalah 10 MB.'
        ]);

        $file = $request->file('payment_receipt');
        $uploadDir = public_path('uploads/receipts');
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        $ext = $file->getClientOriginalExtension() ?: 'jpg';
        $filename = 'receipt_' . time() . '_' . strtoupper(bin2hex(random_bytes(3))) . '.' . strtolower($ext);
        $file->move($uploadDir, $filename);

        $order->update(['payment_receipt' => $filename]);

        return back()->with('success', 'Bukti pembayaran berhasil diunggah! Admin akan segera memeriksa dan mengonfirmasi pesanan Anda.');
    }

    public function complete($id)
    {
        $order = Order::where('user_id', Auth::id())->findOrFail($id);

        if ($order->status !== 'Shipped') {
            return back()->with('error', 'Hanya pesanan yang sedang dikirim yang dapat dikonfirmasi selesai.');
        }

        $order->update(['status' => 'Completed']);

        return back()->with('success', 'Terima kasih! Pesanan telah dikonfirmasi selesai diterima. Invoice resmi sekarang dapat dicetak.');
    }

    public function printInvoice($id)
    {
        $order = Order::with(['details.book', 'user'])->where('user_id', Auth::id())->findOrFail($id);

        if ($order->status !== 'Completed') {
            return redirect('/user/transactions/' . $order->id)->with('error', 'Invoice hanya dapat dicetak setelah pesanan selesai dan diterima.');
        }

        return view('common.invoice_print', compact('order'));
    }
}