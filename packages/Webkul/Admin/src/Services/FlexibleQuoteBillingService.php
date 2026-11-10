<?php

namespace Webkul\Admin\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Core\Support\DocumentNumbers;
use Webkul\Core\Support\SalesLineItem;
use Webkul\Invoice\Models\Invoice;
use Webkul\Invoice\Models\ProformaInvoice;
use Webkul\Invoice\Services\PaymentService;
use Webkul\Invoice\Support\BillingDescription;
use Webkul\Quote\Models\Quote;

class FlexibleQuoteBillingService
{
    public const TYPE_DOWN_PAYMENT = 'down_payment';

    public const TYPE_FULL_PAYMENT = 'full_payment';

    public const TYPE_SETTLEMENT = 'settlement';

    private const SCALE = 2;

    /**
     * Pure calculation used by the form contract and unit tests. Nominal is
     * authoritative; percentage and remaining are derived from it.
     */
    public function calculateDownPaymentPosition(
        float $quoteTotal,
        float $billingAmount
    ): array {
        $total = round($quoteTotal, self::SCALE);
        $amount = round($billingAmount, self::SCALE);

        return [
            'amount' => $amount,
            'percentage' => $total > 0
                ? round(($amount / $total) * 100, 4)
                : 0.0,
            'remaining' => round(max(0, $total - $amount), self::SCALE),
        ];
    }

    public function summarize(Quote $quote, ?int $convertingProformaId = null): array
    {
        $quoteTotal = round((float) $quote->grand_total, self::SCALE);

        $activeInvoices = Invoice::query()->notVoided()
            ->where('quote_id', $quote->id)
            ->where(function ($query) {
                $query
                    ->whereNull('event_status')
                    ->orWhereNotIn('event_status', ['cancel', 'cancelled', 'canceled']);
            })
            ->orderBy('id')
            ->get();

        $downPayment = $activeInvoices
            ->firstWhere('billing_type', self::TYPE_DOWN_PAYMENT);

        $settlement = $activeInvoices
            ->firstWhere('billing_type', self::TYPE_SETTLEMENT);

        /*
         * Existing invoices are migrated as full_payment. A null value is
         * treated as full too, so legacy data can never be billed twice.
         */
        $fullPayment = $activeInvoices->first(function (Invoice $invoice) {
            return in_array(
                $invoice->billing_type ?: self::TYPE_FULL_PAYMENT,
                [self::TYPE_FULL_PAYMENT, 'full'],
                true
            );
        });

        $activeInvoiced = round(
            (float) $activeInvoices->sum('grand_total'),
            self::SCALE
        );

        // Later edits to the quote cannot change the agreed DP + settlement total.
        if ($downPayment && (float) $downPayment->quote_total_snapshot > 0) {
            $quoteTotal = round((float) $downPayment->quote_total_snapshot, self::SCALE);
        }

        $proforma = ProformaInvoice::where('quote_id', $quote->id)->where('status', 'issued')
            ->when($convertingProformaId, fn ($query) => $query->where('id', '<>', $convertingProformaId))->first();

        $agreement = $proforma?->quote_snapshot['attributes'] ?? $downPayment?->getAttributes() ?? $quote->getAttributes();
        $taxAgreement = $proforma?->quote_snapshot['attributes']
            ?? ($downPayment ? ProformaInvoice::where('invoice_id', $downPayment->id)->first()?->quote_snapshot['attributes'] : null)
            ?? $quote->getAttributes();

        $remaining = round(
            max(0, $quoteTotal - $activeInvoiced),
            self::SCALE
        );

        return [
            'quote_id' => (int) $quote->id,
            'quote_number' => $quote->quote_number ?: '#'.$quote->id,
            'project_code' => $quote->project_code ?: '-',
            'subject' => $quote->subject ?: '-',
            'payment_term' => $agreement['payment_term'] ?? null,
            'event_date' => $agreement['event_date'] ?? null,
            'proforma' => $proforma ? [
                'id' => $proforma->id,
                'invoice_number' => $proforma->proforma_number,
                'amount' => (float) $proforma->amount,
                'status' => $proforma->status,
                'billing_type' => $proforma->billing_type,
            ] : null,
            'quote_total' => $quoteTotal,
            'pph_total' => (float) ($taxAgreement['pph_amount'] ?? 0),
            'pph_gross_up' => (bool) ($taxAgreement['pph_gross_up'] ?? false),
            'dp_pph' => (float) ($downPayment?->pph_amount ?? 0),
            'active_invoiced' => $activeInvoiced,
            'remaining' => $remaining,
            'down_payment' => $downPayment
                ? $this->invoiceSummary($downPayment)
                : null,
            'settlement' => $settlement
                ? $this->invoiceSummary($settlement)
                : null,
            'full_payment' => $fullPayment
                ? $this->invoiceSummary($fullPayment)
                : null,
            'eligibility' => [
                'down_payment' => $quoteTotal > 0
                    && ! $proforma
                    && ! $downPayment
                    && ! $settlement
                    && ! $fullPayment,
                'full_payment' => $quoteTotal > 0
                    && $activeInvoices->isEmpty()
                    && ! $proforma,
                'settlement' => ! $proforma && $downPayment !== null
                    && in_array($downPayment->status, ['unpaid', 'partial', 'paid'], true)
                    && ! $settlement
                    && ! $fullPayment
                    && $remaining > 0,
            ],
            'messages' => [
                'down_payment' => $proforma
                    ? 'Proforma '.$proforma->proforma_number.' menunggu keputusan Admin Sales. Buka detail untuk pindahkan ke Invoice.'
                    : $this->downPaymentMessage(
                        $quoteTotal,
                        $downPayment,
                        $settlement,
                        $fullPayment
                    ),
                'full_payment' => $proforma
                    ? 'Proforma aktif sudah ada. Buka proforma untuk dipindahkan ke Invoice atau batalkan jika perjanjian berubah.'
                    : ($activeInvoices->isEmpty()
                        ? 'Full Payment tersedia untuk seluruh nilai Quote.'
                        : 'Full Payment tidak tersedia karena Quote sudah memiliki Invoice aktif.'),
                'settlement' => $proforma ? 'Proforma aktif sudah ada: '.$proforma->proforma_number.'.' : $this->settlementMessage(
                    $downPayment,
                    $settlement,
                    $fullPayment,
                    $remaining
                ),
            ],
        ];
    }

    /** Every quote-generated billing document starts as a proforma. */
    public function createFromQuote(Quote $quote, array $input, ?int $createdBy = null): ProformaInvoice
    {
        return app(ProformaInvoiceService::class)->create($quote, $input, $createdBy);
    }

    public function approveProforma(ProformaInvoice $proforma, ?int $createdBy = null, ?string $note = null, array $issuance = []): Invoice
    {
        Validator::make(['note' => $note], ['note' => ['nullable', 'string', 'max:2000']])->validate();

        return $this->createInvoice($proforma, 'event_confirmed', $createdBy, [], $note, $issuance);
    }

    public function confirmProformaPayment(ProformaInvoice $proforma, array $payment, ?int $createdBy = null, array $issuance = []): Invoice
    {
        $payment = Validator::make($payment, [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'paid_at' => ['required', 'date', 'before_or_equal:now'],
            'payment_method' => ['required', 'string', 'max:255'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        return $this->createInvoice($proforma, 'payment_received', $createdBy, $payment, issuance: $issuance);
    }

    /** Serialize numbering before acquiring quote/invoice locks. */
    public function withInvoiceNumberLock(callable $callback): mixed
    {
        $connection = DB::connection();
        $usesNamedLock = $connection->getDriverName() === 'mysql';

        if ($usesNamedLock) {
            $row = $connection->selectOne(
                "SELECT GET_LOCK('crm_invoice_number_v1', 10) AS acquired"
            );

            if ((int) ($row->acquired ?? 0) !== 1) {
                throw ValidationException::withMessages([
                    'invoice_number' => 'Nomor invoice sedang digunakan proses lain. Silakan ulangi.',
                ]);
            }
        }

        try {
            return $callback();
        } finally {
            if ($usesNamedLock) {
                $connection->selectOne(
                    "SELECT RELEASE_LOCK('crm_invoice_number_v1')"
                );
            }
        }
    }

    private function createInvoice(
        ProformaInvoice $proforma,
        string $reason,
        ?int $createdBy,
        array $payment = [],
        ?string $note = null,
        array $issuance = []
    ): Invoice {
        return $this->withInvoiceNumberLock(function () use ($proforma, $reason, $createdBy, $payment, $note, $issuance) {
            return DB::transaction(function () use ($proforma, $reason, $createdBy, $payment, $note, $issuance) {
                $lockedQuote = Quote::query()
                    ->with(['items', 'person.organization'])
                    ->lockForUpdate()
                    ->findOrFail($proforma->quote_id);

                Invoice::query()
                    ->where('quote_id', $lockedQuote->id)
                    ->lockForUpdate()
                    ->get();

                $proforma = ProformaInvoice::lockForUpdate()->findOrFail($proforma->id);

                // A repeated action returns the original invoice without new money.
                if ($proforma->status === 'converted') {
                    if ($proforma->conversion_reason !== $reason) {
                        throw ValidationException::withMessages(['proforma' => 'Proforma sudah dipindahkan ke Invoice. Catat pembayaran berikutnya dari halaman Invoice.']);
                    }

                    return Invoice::with(['items', 'payments'])->findOrFail($proforma->invoice_id);
                }

                if ($proforma->status !== 'issued') {
                    throw ValidationException::withMessages(['proforma' => 'Proforma sudah dibatalkan.']);
                }

                $issuance = Validator::make(array_replace([
                    'invoice_number_mode' => 'auto',
                    'invoice_issued_at' => now()->toDateString(),
                ], $issuance), [
                    'invoice_number_mode' => ['required', 'in:auto,manual'],
                    'invoice_issued_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                    'invoice_number' => ['exclude_unless:invoice_number_mode,manual', 'required', 'string', 'max:30'],
                ], [], [
                    'invoice_number_mode' => 'pilihan nomor invoice',
                    'invoice_issued_at' => 'tanggal invoice',
                    'invoice_number' => 'nomor invoice manual',
                ])->validate();
                $issuedAt = CarbonImmutable::parse($issuance['invoice_issued_at']);
                if (app(FinancialPeriodLockService::class)->isLocked($issuedAt)) {
                    throw ValidationException::withMessages(['invoice_issued_at' => 'Periode keuangan untuk tanggal invoice sudah ditutup.']);
                }
                if ($proforma->dp_invoice_id) {
                    $dp = Invoice::findOrFail($proforma->dp_invoice_id);
                    if ($dp->issued_at && $issuedAt->lt($dp->issued_at->copy()->startOfDay())) {
                        throw ValidationException::withMessages(['invoice_issued_at' => 'Tanggal pelunasan tidak boleh mendahului invoice DP.']);
                    }
                }

                if ($payment) {
                    if (app(FinancialPeriodLockService::class)->isLocked($payment['paid_at'])) {
                        throw ValidationException::withMessages(['paid_at' => 'Periode keuangan untuk tanggal pembayaran sudah ditutup.']);
                    }
                    if (round((float) $payment['amount'], self::SCALE) !== round($proforma->cashPayable(), self::SCALE)) {
                        throw ValidationException::withMessages(['amount' => 'Nominal uang masuk harus sama dengan nilai transfer netto proforma (setelah potongan PPh jika gross-up). Untuk pembayaran bertahap, pindahkan karena event deal lalu catat penerimaan di Invoice.']);
                    }
                    if (now()->parse($payment['paid_at'])->startOfDay()->lt($proforma->issued_at)) {
                        throw ValidationException::withMessages(['paid_at' => 'Tanggal pembayaran tidak boleh sebelum tanggal proforma.']);
                    }
                }

                $lockedQuote = $proforma->snapshotQuote();
                $type = $proforma->billing_type;
                $summary = $this->summarize($lockedQuote, $proforma->id);
                $input = [
                    'billing_method' => $proforma->billing_method,
                    'billing_amount' => (float) $proforma->amount,
                    'issued_at' => $issuedAt,
                    'due_at' => $proforma->due_at,
                ];

                if (! in_array($type, [
                    self::TYPE_DOWN_PAYMENT,
                    self::TYPE_FULL_PAYMENT,
                    self::TYPE_SETTLEMENT,
                ], true)) {
                    throw ValidationException::withMessages([
                        'billing_type' => 'Jenis invoice tidak valid.',
                    ]);
                }

                if (! ($summary['eligibility'][$type] ?? false)) {
                    throw ValidationException::withMessages([
                        'billing_type' => $summary['messages'][$type]
                            ?? 'Jenis invoice ini tidak tersedia.',
                    ]);
                }

                $quoteTotal = (float) $summary['quote_total'];
                $method = null;
                $percentage = null;
                $dpInvoiceId = null;

                if ($type === self::TYPE_DOWN_PAYMENT) {
                    $method = (string) ($input['billing_method'] ?? '');

                    if (! in_array($method, ['percentage', 'nominal'], true)) {
                        throw ValidationException::withMessages([
                            'billing_method' => 'Pilih metode Persentase atau Nominal.',
                        ]);
                    }

                    /*
                     * Nominal is authoritative. Percentage is derived metadata.
                     */
                    $amount = round(
                        (float) ($input['billing_amount'] ?? 0),
                        self::SCALE
                    );

                    if ($amount <= 0 || $amount >= $quoteTotal) {
                        throw ValidationException::withMessages([
                            'billing_amount' => 'Nominal DP harus lebih dari Rp 0 dan lebih kecil dari Grand Total Quote.',
                        ]);
                    }

                    $position = $this->calculateDownPaymentPosition(
                        $quoteTotal,
                        $amount
                    );

                    $percentage = $position['percentage'];
                } elseif ($type === self::TYPE_SETTLEMENT) {
                    $amount = round(
                        (float) $summary['remaining'],
                        self::SCALE
                    );
                    $dpInvoiceId = (int) $summary['down_payment']['id'];
                } else {
                    $amount = $quoteTotal;
                }

                if (round($amount, self::SCALE) !== (float) $proforma->amount
                    || ($type === self::TYPE_SETTLEMENT && $dpInvoiceId !== (int) $proforma->dp_invoice_id)) {
                    throw ValidationException::withMessages(['proforma' => 'Posisi tagihan berubah sejak proforma dibuat. Batalkan dan buat ulang proforma setelah ditinjau.']);
                }

                if ($amount <= 0) {
                    throw ValidationException::withMessages([
                        'billing_amount' => 'Nilai invoice harus lebih dari Rp 0.',
                    ]);
                }

                $remainingAfterInvoice = round(
                    max(0, (float) $summary['remaining'] - $amount),
                    self::SCALE
                );

                $billToIdentity = $this->resolveQuoteBillToIdentity($lockedQuote);

                $invoice = Invoice::create([
                    'invoice_number' => $this->allocateInvoiceNumber($issuance),
                    'project_code' => $lockedQuote->project_code,
                    'business_unit' => $lockedQuote->business_unit,
                    'event_date' => $lockedQuote->event_date,
                    'location' => $lockedQuote->location,
                    'payment_term' => $input['payment_term'] ?? $lockedQuote->payment_term,
                    'quote_id' => $lockedQuote->id,
                    'person_id' => $lockedQuote->person_id,
                    'bill_to_display_mode' => $billToIdentity['mode'],
                    'bill_to_person_name' => $billToIdentity['person_name'],
                    'bill_to_company_name' => $billToIdentity['company_name'],
                    'user_id' => $lockedQuote->user_id,
                    'subject' => $lockedQuote->subject,
                    'description' => $lockedQuote->description,
                    'billing_address' => $lockedQuote->billing_address,
                    'shipping_address' => $lockedQuote->shipping_address,
                    'discount_percent' => $type === self::TYPE_FULL_PAYMENT
                        ? ($lockedQuote->discount_percent ?? 0)
                        : 0,
                    'discount_amount' => $type === self::TYPE_FULL_PAYMENT
                        ? ($lockedQuote->discount_amount ?? 0)
                        : 0,
                    'tax_amount' => $type === self::TYPE_FULL_PAYMENT
                        ? ($lockedQuote->tax_amount ?? 0)
                        : 0,
                    'adjustment_amount' => $type === self::TYPE_FULL_PAYMENT
                        ? ($lockedQuote->adjustment_amount ?? 0)
                        : 0,
                    'sub_total' => $type === self::TYPE_FULL_PAYMENT
                        ? ($lockedQuote->sub_total ?? $amount)
                        : $proforma->cashPayable(),
                    'grand_total' => $amount,
                    'pph_gross_up' => (bool) $proforma->pph_gross_up,
                    'pph_rate' => $proforma->pph_rate ?? 0,
                    'pph_amount' => $proforma->pph_amount ?? 0,
                    'paid_amount' => 0,
                    'balance_due' => $proforma->cashPayable(),
                    'status' => 'unpaid',
                    'event_status' => 'confirm',
                    'issued_at' => $input['issued_at'] ?? now(),
                    'due_at' => $input['due_at'] ?? now()->addDays(7),
                ]);

                /*
                 * Build immutable item snapshots before billing_locked_at is set.
                 */
                if ($type === self::TYPE_FULL_PAYMENT) {
                    $this->copyFullItems($invoice, $lockedQuote);
                } else {
                    $this->copyAllocatedItems(
                        $invoice,
                        $lockedQuote,
                        $proforma->cashPayable(),
                        $type
                    );
                }

                $invoice->forceFill([
                    'billing_type' => $type,
                    'billing_method' => $method,
                    'billing_percentage' => $percentage,
                    'quote_total_snapshot' => $quoteTotal,
                    'billing_amount' => $amount,
                    'remaining_amount_snapshot' => $remainingAfterInvoice,
                    'dp_invoice_id' => $dpInvoiceId,
                    'billing_created_by' => $createdBy,
                    'billing_locked_at' => now(),
                ])->saveQuietly();

                if ($payment) {
                    app(PaymentService::class)->addPayment($invoice, array_merge($payment, ['created_by' => $createdBy]));
                }
                $proforma->update([
                    'status' => 'converted',
                    'invoice_id' => $invoice->id,
                    'converted_at' => now(),
                    'converted_by' => $createdBy,
                    'conversion_reason' => $reason,
                    'conversion_note' => $note,
                ]);

                return $invoice->fresh([
                    'items',
                    'payments',
                    'quote',
                    'person',
                    'user',
                ]);
            }, 3);
        });
    }

    /**
     * Allow payment/status metadata, and optionally allow commercial edits
     * while an invoice is still unpaid/partial.
     */
    public function assertMutable(Model $model, string $operation): void
    {
        $table = $model->getTable();
        $allowLockedEdits = (bool) config(
            'crm-hardening.allow_edit_locked_invoices'
        );

        if ($table === 'invoices') {
            if (! $model->getRawOriginal('billing_locked_at')) {
                return;
            }

            $status = (string) $model->getRawOriginal('status');
            $eventStatus = (string) $model->getRawOriginal('event_status');

            if (
                $operation !== 'delete'
                && $allowLockedEdits
                && ! $model->getRawOriginal('pph_gross_up')
                && in_array($status, ['unpaid', 'partial'], true)
                && ! in_array(
                    $eventStatus,
                    ['cancel', 'cancelled', 'canceled'],
                    true
                )
            ) {
                return;
            }

            if ($operation === 'delete') {
                $this->throwLocked();
            }

            $protected = [
                'quote_id',
                'person_id',
                'bill_to_display_mode',
                'bill_to_person_name',
                'bill_to_company_name',
                'discount_percent',
                'discount_amount',
                'tax_amount',
                'adjustment_amount',
                'sub_total',
                'grand_total',
                'pph_gross_up',
                'pph_rate',
                'pph_amount',
                'billing_type',
                'billing_method',
                'billing_percentage',
                'quote_total_snapshot',
                'billing_amount',
                'remaining_amount_snapshot',
                'dp_invoice_id',
            ];

            if (array_intersect(array_keys($model->getDirty()), $protected)) {
                $this->throwLocked();
            }

            return;
        }

        if ($table !== 'invoice_items') {
            return;
        }

        $invoiceId = (int) (
            $model->getRawOriginal('invoice_id')
            ?: $model->getAttribute('invoice_id')
        );

        if ($invoiceId <= 0) {
            return;
        }

        $invoice = DB::table('invoices')
            ->select(['status', 'event_status', 'pph_gross_up'])
            ->where('id', $invoiceId)
            ->whereNotNull('billing_locked_at')
            ->first();

        if (! $invoice) {
            return;
        }

        if (
            $allowLockedEdits
            && ! $invoice->pph_gross_up
            && in_array($invoice->status, ['unpaid', 'partial'], true)
            && ! in_array(
                $invoice->event_status,
                ['cancel', 'cancelled', 'canceled'],
                true
            )
        ) {
            return;
        }

        $this->throwLocked();
    }

    /**
     * Keep billing snapshots consistent after a manual invoice edit.
     */
    public function syncAfterManualUpdate(Invoice $invoice): void
    {
        if (! $invoice->billing_locked_at || ! $invoice->quote_id) {
            return;
        }

        $quoteTotal = round(
            (float) ($invoice->quote_total_snapshot ?? 0),
            self::SCALE
        );

        if ($quoteTotal <= 0) {
            $quoteTotal = round(
                (float) Quote::query()
                    ->whereKey($invoice->quote_id)
                    ->value('grand_total'),
                self::SCALE
            );
        }

        if ($quoteTotal <= 0) {
            return;
        }

        $otherInvoicesTotal = Invoice::query()->notVoided()
            ->where('quote_id', $invoice->quote_id)
            ->where('id', '<>', $invoice->id)
            ->where(function ($query) {
                $query
                    ->whereNull('event_status')
                    ->orWhereNotIn('event_status', [
                        'cancel',
                        'cancelled',
                        'canceled',
                    ]);
            })
            ->sum('grand_total');

        $grandTotal = round(
            (float) $invoice->grand_total,
            self::SCALE
        );

        $billingPercentage = $invoice->billing_type
            === self::TYPE_DOWN_PAYMENT
            ? round(($grandTotal / $quoteTotal) * 100, 4)
            : $invoice->billing_percentage;

        $invoice->forceFill([
            'quote_total_snapshot' => $quoteTotal,
            'billing_amount' => $grandTotal,
            'billing_percentage' => $billingPercentage,
            'remaining_amount_snapshot' => round(
                max(
                    0,
                    $quoteTotal
                    - (float) $otherInvoicesTotal
                    - $grandTotal
                ),
                self::SCALE
            ),
        ])->saveQuietly();
    }

    public function sumUnbilledForQuoteIds(iterable $quoteIds): float
    {
        $ids = collect($quoteIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return 0.0;
        }

        $quoteTotals = Quote::query()
            ->whereIn('id', $ids)
            ->pluck('grand_total', 'id');

        $agreedTotals = Invoice::query()->notVoided()
            ->whereIn('quote_id', $ids)
            ->where('billing_type', self::TYPE_DOWN_PAYMENT)
            ->where('quote_total_snapshot', '>', 0)
            ->where(fn ($query) => $query->whereNull('event_status')->orWhereNotIn('event_status', ['cancel', 'cancelled', 'canceled']))
            ->orderByDesc('id')
            ->pluck('quote_total_snapshot', 'quote_id');

        $invoiceTotals = Invoice::query()->notVoided()
            ->whereIn('quote_id', $ids)
            ->where(function ($query) {
                $query
                    ->whereNull('event_status')
                    ->orWhereNotIn('event_status', ['cancel', 'cancelled', 'canceled']);
            })
            ->selectRaw('quote_id, SUM(grand_total) as billed')
            ->groupBy('quote_id')
            ->pluck('billed', 'quote_id');

        /* CRM_FINANCIAL_REPORT_EXPENSE_HOTFIX_V1_3 */
        $unbilled = 0.0;

        foreach ($quoteTotals as $quoteId => $total) {
            $unbilled += max(
                0,
                (float) $agreedTotals->get($quoteId, $total) - (float) $invoiceTotals->get($quoteId, 0)
            );
        }

        return round($unbilled, self::SCALE);
    }

    private function allocateInvoiceNumber(array $issuance): string
    {
        $date = CarbonImmutable::parse($issuance['invoice_issued_at']);
        $numbers = app(DocumentNumbers::class);
        if ($issuance['invoice_number_mode'] === 'auto') {
            return $numbers->nextForDate('invoice', $date);
        }

        $input = trim($issuance['invoice_number']);
        if (! preg_match('/\A(?:INV[\s-]*)?(\d{4})-(\d+)\z/i', $input, $matches)
            || $matches[1] !== $date->format('ym')
            || ! trim($matches[2], '0')) {
            throw ValidationException::withMessages([
                'invoice_number' => 'Gunakan nomor sesuai tanggal invoice, misalnya '.$date->format('ym').'-0128. Angka urut harus lebih dari 0.',
            ]);
        }

        $sequence = ltrim($matches[2], '0');
        $number = 'INV '.$matches[1].'-'.str_pad($sequence, 4, '0', STR_PAD_LEFT);
        if (strlen($number) > 30) {
            throw ValidationException::withMessages(['invoice_number' => 'Nomor invoice maksimal 30 karakter termasuk awalan INV.']);
        }

        // Share the transaction and registry lock with auto numbering and historical imports.
        $numbers->lock('invoice');
        foreach ($numbers->all('invoice', locked: true) as $existing) {
            if (preg_match('/\AINV'.$matches[1].'(\d+)\z/', DocumentNumbers::key($existing), $used)
                && ltrim($used[1], '0') === $sequence) {
                throw ValidationException::withMessages(['invoice_number' => 'Nomor '.$number.' sudah digunakan. Pilih nomor lain atau gunakan Auto.']);
            }
        }
        $numbers->reserve('invoice', $number);

        return $number;
    }

    /**
     * Copy the selected Quote Bill To presentation into the Invoice.
     */
    private function resolveQuoteBillToIdentity(Quote $quote): array
    {
        $personName = trim((string) (
            $quote->bill_to_person_name
            ?: $quote->person?->name
            ?: ''
        ));
        $companyName = trim((string) (
            $quote->bill_to_company_name
            ?: $quote->person?->organization?->name
            ?: ''
        ));
        $mode = (string) ($quote->bill_to_display_mode ?: 'person');

        if (! in_array($mode, ['person', 'company', 'both'], true)) {
            $mode = 'person';
        }

        if ($mode !== 'person' && $companyName === '') {
            $mode = 'person';
        }

        return [
            'mode' => $mode,
            'person_name' => $personName ?: null,
            'company_name' => $companyName ?: null,
        ];
    }

    private function copyFullItems(Invoice $invoice, Quote $quote): void
    {
        foreach ($quote->items as $item) {
            $invoice->items()->create([
                'quote_item_id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'description' => $item->description ?? null,
                'day' => $item->day ?? 1,
                'unit' => $item->unit,
                'equipment_quantity' => $item->equipment_quantity,
                'quantity' => $item->quantity,
                'price' => $item->price,
                'coupon_code' => $item->coupon_code,
                'discount_percent' => $item->discount_percent ?? 0,
                'discount_amount' => $item->discount_amount ?? 0,
                'tax_percent' => $item->tax_percent ?? 0,
                'tax_amount' => $item->tax_amount ?? 0,
                'total' => $item->total,
            ]);
        }
    }

    private function copyAllocatedItems(
        Invoice $invoice,
        Quote $quote,
        float $amount,
        string $type
    ): void {
        if ($quote->items->isEmpty()) {
            $invoice->items()->create([
                'product_id' => null,
                'sku' => $type === self::TYPE_DOWN_PAYMENT ? 'DP' : 'PELUNASAN',
                'name' => $this->typeLabel($type),
                'description' => BillingDescription::make(
                    $type,
                    (float) $quote->grand_total,
                    'Referensi penawaran '.$quote->quote_number.'.'
                ),
                'day' => 1,
                'unit' => 'pcs',
                'equipment_quantity' => 0,
                'quantity' => 1,
                'price' => $amount,
                'discount_percent' => 0,
                'discount_amount' => 0,
                'tax_percent' => 0,
                'tax_amount' => 0,
                'total' => $amount,
            ]);

            return;
        }

        $weights = $quote->items->map(function ($item) {
            return max(
                0,
                (float) $item->total
                    + (float) ($item->tax_amount ?? 0)
                    - (float) ($item->discount_amount ?? 0)
            );
        });

        $weightTotal = (float) $weights->sum();

        if ($weightTotal <= 0) {
            $weights = $quote->items->map(fn () => 1.0);
            $weightTotal = (float) $weights->sum();
        }

        $allocated = 0.0;
        $lastIndex = $quote->items->keys()->last();

        foreach ($quote->items as $index => $item) {
            $lineAmount = $index === $lastIndex
                ? round($amount - $allocated, self::SCALE)
                : round(
                    $amount * ((float) $weights->get($index) / $weightTotal),
                    self::SCALE
                );

            $allocated = round($allocated + $lineAmount, self::SCALE);
            $billing = SalesLineItem::display($item->getAttributes());
            $quantity = max(1, (float) $billing['quantity']);

            $invoice->items()->create([
                'quote_item_id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'description' => BillingDescription::make(
                    $type,
                    (float) $quote->grand_total,
                    $item->description
                ),
                'day' => 1,
                'unit' => $billing['unit'],
                'equipment_quantity' => SalesLineItem::physicalQuantity($item->getAttributes()),
                'quantity' => $quantity,
                'price' => round($lineAmount / $quantity, self::SCALE),
                'coupon_code' => null,
                'discount_percent' => 0,
                'discount_amount' => 0,
                'tax_percent' => 0,
                'tax_amount' => 0,
                'total' => $lineAmount,
            ]);
        }
    }

    private function invoiceSummary(Invoice $invoice): array
    {
        return [
            'id' => (int) $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'amount' => round((float) $invoice->grand_total, self::SCALE),
            'status' => $invoice->status,
            'event_status' => $invoice->event_status,
        ];
    }

    private function downPaymentMessage(
        float $quoteTotal,
        ?Invoice $downPayment,
        ?Invoice $settlement,
        ?Invoice $fullPayment
    ): string {
        if ($quoteTotal <= 0) {
            return 'Grand Total Quote harus lebih dari Rp 0.';
        }

        if ($fullPayment) {
            return 'Quote sudah memiliki Invoice Full Payment aktif.';
        }

        if ($settlement) {
            return 'Quote sudah memiliki Invoice Pelunasan aktif.';
        }

        if ($downPayment) {
            return 'Quote sudah memiliki Invoice DP aktif: '
                .$downPayment->invoice_number.'.';
        }

        return 'Buat proforma DP. Admin Sales memindahkannya ke Invoice setelah event deal/oke atau pembayaran diterima.';
    }

    private function settlementMessage(
        ?Invoice $downPayment,
        ?Invoice $settlement,
        ?Invoice $fullPayment,
        float $remaining
    ): string {
        if ($fullPayment) {
            return 'Quote sudah memakai Full Payment.';
        }

        if (! $downPayment) {
            return 'Buat Invoice DP terlebih dahulu.';
        }

        if (! in_array($downPayment->status, ['unpaid', 'partial', 'paid'], true)) {
            return 'Buat Invoice DP aktif terlebih dahulu.';
        }

        if ($settlement) {
            return 'Invoice Pelunasan sudah ada: '
                .$settlement->invoice_number.'.';
        }

        if ($remaining <= 0) {
            return 'Tidak ada sisa nilai Quote yang perlu ditagihkan.';
        }

        return 'Pelunasan tersedia sebesar sisa nilai Quote.';
    }

    private function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_DOWN_PAYMENT => 'Down Payment',
            self::TYPE_SETTLEMENT => 'Pelunasan',
            default => 'Full Payment',
        };
    }

    private function throwLocked(): never
    {
        throw ValidationException::withMessages([
            'billing' => 'Nilai komersial Invoice DP/Full Payment/Pelunasan sudah dikunci. '
                .'Jika salah, batalkan Invoice lalu generate ulang agar audit trail tetap utuh.',
        ]);
    }
}
