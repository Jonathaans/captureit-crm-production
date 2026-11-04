<?php

namespace Webkul\Admin\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;
use Webkul\Invoice\Models\Invoice;
use Webkul\Invoice\Services\PaymentReceiptService;

class InvoiceWithholdingService
{
    public function __construct(
        private FinancialPeriodLockService $periods,
        private PaymentReceiptService $receipts,
    ) {}

    public function verify(int $invoiceId, float $amount, string $reference, UploadedFile $proof, int $actorId): void
    {
        $receipt = [];

        try {
            DB::transaction(function () use ($invoiceId, $amount, $reference, $proof, $actorId, &$receipt) {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
                if (! $invoice->canVerifyWithholding()) {
                    throw ValidationException::withMessages(['amount' => 'Verifikasi tersedia untuk invoice DP berstatus PARTIAL dengan PPh yang belum diperhitungkan dan belum memiliki bukti potong.']);
                }
                $verifiedAt = now();
                if ($this->periods->isLocked($verifiedAt)) {
                    throw ValidationException::withMessages(['amount' => 'Periode keuangan untuk tanggal verifikasi sudah ditutup.']);
                }

                $received = (float) $invoice->activePayments()->sum('amount');
                $outstanding = $invoice->paymentPosition($received)['balance_due'];
                if (abs($received - (float) $invoice->paid_amount) > 0.0001 || abs($outstanding - (float) $invoice->balance_due) > 0.0001) {
                    throw ValidationException::withMessages(['amount' => 'Sisa tagihan berbeda dari riwayat pembayaran. Periksa transaksi invoice sebelum verifikasi.']);
                }
                if ($amount <= 0 || $amount > $outstanding) {
                    throw ValidationException::withMessages(['amount' => 'Nominal bukti potong harus positif dan tidak boleh melebihi sisa tagihan.']);
                }

                $receipt = $this->receipts->store($invoice, $proof, 'invoice-withholding-proofs');
                $invoice->forceFill([
                    'verified_withholding_amount' => $amount,
                    'withholding_verification' => $receipt + [
                        'reference_number' => $reference,
                        'verified_by' => $actorId,
                        'verified_at' => $verifiedAt->toDateTimeString(),
                    ],
                ]);
                $invoice->fill($invoice->paymentPosition($received))->save();
            });
        } catch (Throwable $exception) {
            if (isset($receipt['receipt_path'])) {
                Storage::disk('local')->delete($receipt['receipt_path']);
            }

            throw $exception;
        }
    }
}
