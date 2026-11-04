<?php

namespace Webkul\Admin\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Core\Support\DocumentNumbers;
use Webkul\Invoice\Models\Invoice;
use Webkul\Quote\Models\Quote;
use Webkul\User\Models\User;

class DocumentDateCorrectionService
{
    public function __construct(private DocumentNumbers $numbers, private FinancialPeriodLockService $periods) {}

    public function state(Quote|Invoice $document): array
    {
        $invoice = $document instanceof Invoice;
        $date = $invoice ? $document->issued_at : ($document->document_date ?? $document->created_at);

        return [
            'number' => $invoice ? $document->invoice_number : $document->quote_number,
            'date' => $date?->toDateString(),
            'deadline' => ($invoice ? $document->due_at : $document->expired_at)?->toDateString(),
        ];
    }

    public function fingerprint(Quote|Invoice $document): string
    {
        return hash('sha256', json_encode([$document->getKey(), $this->state($document)], JSON_THROW_ON_ERROR));
    }

    public function history(Quote|Invoice $document)
    {
        return DB::table('crm_audit_logs')->where('table_name', $document->getTable())
            ->where('record_id', (string) $document->getKey())->where('action', 'document_date_corrected')
            ->orderByDesc('id')->limit(20)->get();
    }

    public function apply(Quote|Invoice $document, array $input, User $actor): array
    {
        return DB::transaction(function () use ($document, $input, $actor) {
            $invoice = $document instanceof Invoice;
            if ($invoice && $document->quote_id) {
                // Billing revisions and conversions also lock the quote before its invoices.
                Quote::query()->lockForUpdate()->findOrFail($document->quote_id);
            }
            $current = $document->newQuery()->lockForUpdate()->findOrFail($document->getKey());
            $this->ensure(hash_equals($this->fingerprint($current), $input['fingerprint']), 'fingerprint', 'Data sudah berubah. Muat ulang formulir sebelum menyimpan.');
            $before = $this->state($current);
            $date = $input['date'];
            $deadline = $input['deadline'] ?? $before['deadline'];
            $this->ensure($date !== $before['date'], 'date', 'Pilih tanggal dokumen yang berbeda.');
            $this->ensure($deadline === null || $deadline >= $date, 'deadline', 'Tanggal jatuh tempo atau berlaku sampai harus sama dengan atau setelah tanggal dokumen.');
            if ($invoice) {
                $this->ensure(! $this->isInactive($current), 'date', 'Tanggal invoice VOID atau event yang dibatalkan tidak dapat diubah.');
                $this->ensure(($before['date'] === null || ! $this->periods->isLocked($before['date'])) && ! $this->periods->isLocked($date), 'date', 'Periode asal atau tujuan sudah ditutup di Periode Keuangan.');
                $this->assertBillingOrder($current, $date);
            }

            $type = $invoice ? 'invoice' : 'quote';
            $number = $before['number'];
            if (! $number || substr($date, 0, 7) !== substr($before['date'] ?? '', 0, 7)) {
                $this->numbers->lock($type);
                if ($number) {
                    $this->numbers->remember($type, $number);
                }
                $number = $this->numbers->nextForDate($type, CarbonImmutable::parse($date));
            }

            // This audited correction is limited to the date, number and explicit deadline change.
            // Keep the document ID, line snapshots, transactions and original creation timestamp.
            $changes = [$type.'_number' => $number, 'updated_at' => now()];
            if ($invoice) {
                $changes['issued_at'] = $date.' '.($current->issued_at?->format('H:i:s') ?? '00:00:00');
            } else {
                $changes['document_date'] = $date;
            }
            if ($deadline !== $before['deadline']) {
                $changes[$invoice ? 'due_at' : 'expired_at'] = $deadline;
            }
            DB::table($current->getTable())->where('id', $current->getKey())->update($changes);

            $after = compact('number', 'date', 'deadline');
            DB::table('crm_audit_logs')->insert([
                'user_id' => $actor->id, 'user_name' => $actor->name, 'action' => 'document_date_corrected',
                'model_type' => $current::class, 'table_name' => $current->getTable(), 'record_id' => (string) $current->getKey(),
                'old_values' => json_encode($before, JSON_THROW_ON_ERROR),
                'new_values' => json_encode($after + ['reason' => $input['reason']], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $after;
        }, 3);
    }

    private function assertBillingOrder(Invoice $invoice, string $date): void
    {
        if ($invoice->dp_invoice_id) {
            $dp = Invoice::query()->lockForUpdate()->find($invoice->dp_invoice_id);
            $this->ensure(! $dp?->issued_at || $date >= $dp->issued_at->toDateString(), 'date', 'Tanggal pelunasan tidak boleh mendahului invoice DP.');
        }

        if ($invoice->billing_type === 'down_payment') {
            $settlements = Invoice::query()->where('dp_invoice_id', $invoice->id)->whereNotNull('issued_at')->lockForUpdate()->get();
            foreach ($settlements as $settlement) {
                $this->ensure($this->isInactive($settlement) || $date <= $settlement->issued_at->toDateString(), 'date', 'Tanggal invoice DP tidak boleh melewati tanggal pelunasan aktif.');
            }
        }
    }

    private function isInactive(Invoice $invoice): bool
    {
        return in_array(strtolower($invoice->status ?? ''), ['void', 'cancelled', 'canceled', 'archived'], true)
            || in_array(strtolower($invoice->event_status ?? ''), ['cancel', 'cancelled', 'canceled'], true);
    }

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
