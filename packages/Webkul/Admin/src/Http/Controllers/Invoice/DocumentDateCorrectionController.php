<?php

namespace Webkul\Admin\Http\Controllers\Invoice;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Services\DocumentDateCorrectionService;
use Webkul\Invoice\Models\Invoice;
use Webkul\Quote\Models\Quote;

class DocumentDateCorrectionController extends Controller
{
    public function edit(string $documentType, int $id, DocumentDateCorrectionService $corrections)
    {
        $document = $this->document($documentType, $id);

        return view('admin::invoices.revisions.document-date', [
            'documentType' => $documentType, 'document' => $document, 'state' => $corrections->state($document),
            'fingerprint' => $corrections->fingerprint($document), 'history' => $corrections->history($document),
        ]);
    }

    public function update(Request $request, string $documentType, int $id, DocumentDateCorrectionService $corrections)
    {
        $document = $this->document($documentType, $id);
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'deadline' => ['nullable', 'date_format:Y-m-d'],
            'fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        try {
            $result = $corrections->apply($document, $input, auth()->guard('user')->user());
        } catch (ValidationException $e) {
            if (isset($e->errors()['fingerprint'])) {
                return redirect()->route('admin.document-dates.edit', [$documentType, $id])->withErrors($e->errors());
            }

            throw $e;
        }

        return redirect()->route('admin.document-dates.edit', [$documentType, $id])
            ->with('success', 'Koreksi tersimpan. Nomor dokumen saat ini '.$result['number'].'.');
    }

    private function document(string $type, int $id): Quote|Invoice
    {
        $invoice = $type === 'invoice';
        abort_unless(auth()->guard('user')->check() && bouncer()->hasPermission('invoices.revise')
            && bouncer()->hasPermission($invoice ? 'invoices.view' : 'quotes.edit'), 403);
        $document = ($invoice ? Invoice::query() : Quote::query())->findOrFail($id);
        $this->preventUnauthorizedAccess($document->user_id);

        return $document;
    }
}
