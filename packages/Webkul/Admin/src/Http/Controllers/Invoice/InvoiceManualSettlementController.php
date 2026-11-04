<?php

namespace Webkul\Admin\Http\Controllers\Invoice;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Services\InvoiceManualSettlementService;

class InvoiceManualSettlementController extends Controller
{
    public function store(Request $request, int $invoiceId, InvoiceManualSettlementService $service): RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('invoices.manual-settlement') && bouncer()->hasPermission('invoices.view'), 403);
        $data = $request->validate([
            'balance_due' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $service->close($invoiceId, (float) $data['balance_due'], $data['reason'], (int) auth()->guard('user')->id());

        return redirect()->to(route('admin.invoices.show', $invoiceId).'#invoice-manual-settlement')
            ->with('success', 'Invoice ditandai lunas dan sisa tagihan menjadi Rp0.');
    }
}
