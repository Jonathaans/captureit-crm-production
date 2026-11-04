<?php

namespace Webkul\Admin\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Invoice\Models\Invoice;

class InvoiceManualSettlementService
{
    public function __construct(private FinancialPeriodLockService $periods) {}

    public function close(int $invoiceId, float $expectedBalance, string $reason, int $actorId): void
    {
        DB::transaction(function () use ($invoiceId, $expectedBalance, $reason, $actorId) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
            if (! $invoice->canSettleManually()) {
                throw ValidationException::withMessages(['balance_due' => 'Tindakan tersedia untuk invoice PARTIAL aktif yang belum pernah ditutup manual.']);
            }
            $settledAt = now();
            if ($this->periods->isLocked($settledAt)) {
                throw ValidationException::withMessages(['balance_due' => 'Periode keuangan untuk tanggal penutupan sudah ditutup.']);
            }

            $received = (float) $invoice->activePayments()->sum('amount');
            $outstanding = $invoice->paymentPosition($received)['balance_due'];
            if (round($received, 4) !== round((float) $invoice->paid_amount, 4)
                || $outstanding !== round((float) $invoice->balance_due, 4)
                || $outstanding !== $expectedBalance) {
                throw ValidationException::withMessages(['balance_due' => 'Sisa tagihan berubah atau berbeda dari riwayat pembayaran. Muat ulang dan periksa invoice.']);
            }

            $invoice->forceFill([
                'manual_settlement_amount' => $outstanding,
                'manual_settlement' => [
                    'reason' => trim($reason),
                    'settled_by' => $actorId,
                    'settled_at' => $settledAt->toDateTimeString(),
                ],
            ]);
            $invoice->fill($invoice->paymentPosition($received))->save();
        });
    }
}
