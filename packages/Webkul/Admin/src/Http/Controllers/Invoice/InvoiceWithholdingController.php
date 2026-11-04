<?php

namespace Webkul\Admin\Http\Controllers\Invoice;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Services\InvoiceWithholdingService;
use Webkul\Invoice\Models\Invoice;

class InvoiceWithholdingController extends Controller
{
    public function verify(Request $request, int $invoiceId, InvoiceWithholdingService $service): RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('invoices.withholding') && bouncer()->hasPermission('invoices.view'), 403);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'reference_number' => ['required', 'string', 'max:100'],
            'receipt' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
            'confirmed' => ['accepted'],
        ]);
        $service->verify($invoiceId, (float) $data['amount'], $data['reference_number'], $request->file('receipt'), (int) auth()->guard('user')->id());

        return redirect()->to(route('admin.invoices.show', $invoiceId).'#invoice-withholding')
            ->with('success', 'Bukti potong terverifikasi dan sisa tagihan sudah diperbarui.');
    }

    public function proof(int $invoiceId): StreamedResponse
    {
        abort_unless(bouncer()->hasPermission('invoices.withholding') && bouncer()->hasPermission('invoices.view'), 403);
        $proof = Invoice::findOrFail($invoiceId)->withholding_verification;
        $disk = Storage::disk('local');
        abort_unless(isset($proof['receipt_path']) && $disk->exists($proof['receipt_path']), 404);

        return $disk->download($proof['receipt_path'], $proof['receipt_name'] ?: 'bukti-potong', [
            'Content-Type' => $proof['receipt_mime'] ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
