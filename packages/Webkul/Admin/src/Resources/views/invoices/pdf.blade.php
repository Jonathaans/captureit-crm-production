<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">

    <title>{{ $invoice->invoice_number }}</title>

    @php
        /*
         * Logo:
         * Prefer logo-varbel.png, but keep support for the current
         * "logo varbel.png" filename.
         */
        $logoPath = public_path('images/logo-varbel.png');

        if (! file_exists($logoPath)) {
            $logoPath = public_path('images/logo varbel.png');
        }

        $logoData = null;

        if (file_exists($logoPath)) {
            $extension = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));

            $mime = in_array($extension, ['jpg', 'jpeg'])
                ? 'image/jpeg'
                : 'image/png';

            $logoData = 'data:'.$mime.';base64,'.base64_encode(file_get_contents($logoPath));
        }

        /*
         * Company identity for invoice header.
         *
         * Each value can still be overridden from config/company.php later,
         * but these fallbacks keep the PDF immediately usable.
         */
        $companyName = config('app.name', 'Varbel Corps');

        $companyLegalName = config(
            'company.legal_name',
            'PT. VARBEL ANVAYA BERSAUDARA'
        );

        $companyAddressLine1 = config(
            'company.address_line_1',
            'Jl. Tomang Asli No. 22 RT. 005 RW. 002, Jatipulo, Palmerah'
        );

        $companyAddressLine2 = config(
            'company.address_line_2',
            'Kota Administrasi Jakarta Barat, DKI Jakarta'
        );

        $companyPhone = config(
            'company.phone',
            '081585573616'
        );

        $companyEmail = config(
            'company.email',
            'financephoto.360@gmail.com'
        );

        $companyNpwp = config(
            'company.npwp',
            '1000.0000.1027.6657'
        );

        $paymentInfo = config('company.payment_info');

        /*
         * Billing address only.
         * Shipping Address intentionally does not appear in the document.
         */
        $billingAddress = is_array($invoice->billing_address)
            ? $invoice->billing_address
            : [];

        $addressLine = $billingAddress['address'] ?? '';

        $cityLine = trim(
            implode(' ', array_filter([
                $billingAddress['postcode'] ?? null,
                $billingAddress['city'] ?? null,
            ]))
        );

        $stateLine = $billingAddress['state'] ?? '';

        $countryLine = ! empty($billingAddress['country'])
            ? core()->country_name($billingAddress['country'])
            : '';

        /*
         * New invoices use their immutable snapshot. Existing invoices made
         * before this feature fall back to the linked Quote snapshot.
         */
        $billToIdentity = $invoice->billToIdentity();

        /*
         * Dates.
         */
        $issuedDate = $invoice->issued_at
            ? core()->formatDate($invoice->issued_at, 'd M Y')
            : '-';

        $eventDate = $invoice->event_date
            ? core()->formatDate($invoice->event_date, 'd M Y')
            : '-';

        $dueDate = $invoice->due_at
            ? core()->formatDate($invoice->due_at, 'd M Y')
            : '-';

        /* CRM_INVOICE_FLEXIBLE_BILLING_V1 */
        $billingType = $invoice->billing_type ?: 'full_payment';
        $downPaymentAmounts = \Webkul\Invoice\Support\BillingDescription::downPaymentAmounts($invoice->getAttributes());
        $summaryDecimals = $invoice->pph_gross_up ? 2 : 0;
        $paymentPosition = $billingType === 'down_payment' && in_array($invoice->status, ['unpaid', 'partial', 'paid'], true)
            ? $invoice->paymentPosition((float) $invoice->paid_amount)
            : null;
        $paymentStatus = $paymentPosition['status'] ?? $invoice->status;
        $paymentMoney = static function (float $amount) use ($summaryDecimals): string {
            $decimals = $summaryDecimals;
            if ($amount !== floor($amount)) {
                $decimals = $amount === round($amount, 2) ? 2 : 4;
            }

            return 'Rp '.number_format($amount, $decimals, ',', '.');
        };

        $billingLabel = match ($billingType) {
            'down_payment' => 'DOWN PAYMENT',
            'settlement' => 'PELUNASAN',
            default => 'FULL PAYMENT',
        };

        $dpInvoiceNumber = $invoice->dp_invoice_id
            ? \Illuminate\Support\Facades\DB::table('invoices')
                ->where('id', $invoice->dp_invoice_id)
                ->value('invoice_number')
            : null;
    @endphp

    <style>
        @page {
            /*
             * Keep a permanent safe zone above the fixed footer.
             * DOMPDF will flow the next row/block to the next page
             * before it reaches this bottom margin.
             */
            /* CRM_DOCUMENT_PDF_SAFE_TOP_BOUNDARY_V1: 20 mm text-safe top boundary on every A4 page. */
            margin: 76px 28px 72px 28px;
        }

        * {
            box-sizing: border-box;
            font-family: "DejaVu Sans", Arial, sans-serif;
        }

        body {
            margin: 0;
            color: #1f2937;
            font-size: 10px;
            line-height: 1.45;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        .top-table td {
            vertical-align: middle;
        }

        .logo-cell {
            width: 52%;
            text-align: left;
        }

        .company-cell {
            width: 48%;
            padding-left: 24px;
            text-align: left;
            color: #111827;
        }

        .logo {
            max-width: 170px;
            max-height: 82px;
        }

        .company-name {
            margin: 0 0 3px 0;
            color: #111827;
            font-size: 12px;
            line-height: 1.25;
            font-weight: bold;
        }

        .company-line {
            margin: 1px 0;
            color: #111827;
            font-size: 8px;
            line-height: 1.45;
        }

        .company-label {
            font-weight: bold;
        }

        .header-rule {
            margin-top: 12px;
            border-top: 2px solid #d5aa2a;
        }

        .document-title {
            position: relative;
            padding: 18px 0 14px 0;
            text-align: center;
        }

        .document-title.is-paid {
            padding-bottom: 24px;
        }

        .paid-stamp {
            position: absolute;
            top: 18px;
            right: 12px;
            width: 142px;
            padding: 6px 0;
            border: 3px solid #15803d;
            border-radius: 6px;
            color: #15803d;
            font-size: 34px;
            font-weight: bold;
            line-height: 1;
            letter-spacing: 3px;
            text-align: center;
            transform: rotate(-15deg);
            transform-origin: center;
        }

        .paid-stamp-dp {
            font-size: 21px;
            letter-spacing: 1px;
            white-space: nowrap;
        }

        .document-title h1 {
            margin: 0;
            color: #111827;
            font-size: 24px;
            letter-spacing: 2px;
        }

        .document-number {
            margin-top: 4px;
            color: #6b7280;
            font-size: 10px;
        }

        .info-table {
            margin-top: 4px;
            margin-bottom: 18px;
        }

        .info-table td {
            width: 50%;
            vertical-align: top;
        }

        .left-info {
            padding-right: 22px;
        }

        .right-info {
            padding-left: 22px;
        }

        .section-label {
            margin-bottom: 7px;
            color: #111827;
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .8px;
        }

        .customer-name {
            margin-bottom: 4px;
            color: #111827;
            font-size: 12px;
            font-weight: bold;
        }

        .customer-contact-name {
            margin: -1px 0 4px;
            color: #111827;
            font-size: 10px;
        }

        .address-line {
            margin: 1px 0;
            color: #4b5563;
        }

        .project-row {
            margin-bottom: 4px;
        }

        .project-label {
            display: inline-block;
            width: 92px;
            color: #6b7280;
            font-size: 9px;
        }

        .project-value {
            color: #111827;
            font-weight: bold;
        }

        .items-table {
            margin-top: 6px;
        }

        .items-table thead th {
            padding: 8px 7px;
            background: #111827;
            color: #ffffff;
            border: 1px solid #111827;
            font-size: 8px;
            text-align: center;
            text-transform: uppercase;
        }

        .items-table tbody td {
            padding: 9px 7px;
            border-bottom: 1px solid #e5e7eb;
            vertical-align: top;
        }

        .items-table .no {
            width: 7%;
            text-align: center;
        }

        .items-table .package {
            width: 18%;
        }

        .items-table .description {
            width: 25%;
        }

        .items-table .unit,
        .items-table .qty {
            width: 7%;
            text-align: center;
        }

        .items-table .price,
        .items-table .total {
            width: 15%;
            text-align: right;
        }

        .page-break {
            page-break-before: always;
        }

        .items-table {
            page-break-inside: auto;
        }

        .items-table tr {
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .items-table thead {
            /* Repeat the item header automatically on page 2+. */
            display: table-header-group;
        }

        .items-table tbody {
            display: table-row-group;
        }

        .item-name {
            color: #111827;
            font-weight: bold;
        }

        .item-sku {
            margin-top: 2px;
            color: #9ca3af;
            font-size: 7px;
        }

        .summary-wrap {
            margin-top: 12px;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .summary-table,
        .payment-summary-table {
            width: 42%;
            margin-left: auto;
        }

        .summary-table td {
            padding: 4px 6px;
        }

        .summary-table-with-deal td {
            padding: 2px 6px;
        }

        .summary-label {
            color: #6b7280;
        }

        .summary-value {
            text-align: right;
            color: #111827;
        }

        .grand-total td {
            padding-top: 8px;
            padding-bottom: 8px;
            border-top: 2px solid #111827;
            color: #111827;
            font-size: 11px;
            font-weight: bold;
        }

        .payment-summary-table {
            margin-top: 7px;
            background: #f6f7f8;
        }

        .payment-summary-table td {
            padding: 3px 6px;
        }

        .payment-status-paid {
            color: #15803d;
        }

        .payment-status-partial {
            color: #92400e;
        }

        .description-box {
            margin-top: 16px;
            page-break-inside: avoid;
            break-inside: avoid;
            padding: 10px 12px;
            background: #f9fafb;
            border-left: 3px solid #d5aa2a;
        }

        .description-box strong {
            display: block;
            margin-bottom: 4px;
            color: #111827;
        }

        .bottom-table {
            /* Extra breathing room before the signature section. */
            margin-top: 42px;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .bottom-table-with-deal {
            margin-top: 18px;
        }

        .bottom-table td {
            width: 50%;
            vertical-align: top;
        }

        .payment-box {
            padding-right: 25px;
        }

        .payment-text {
            color: #4b5563;
            white-space: pre-line;
        }

        .signature-box {
            padding-left: 25px;
            text-align: center;
        }

        .signature-space {
            /*
             * Reserved signing area.
             * 125px gives enough vertical space for a physical materai
             * plus handwritten signature without crowding the name line.
             */
            height: 125px;
        }

        .signature-line {
            width: 180px;
            margin: 0 auto 5px auto;
            border-top: 1px solid #111827;
        }

        .signature-name {
            font-weight: bold;
            color: #111827;
            line-height: 1.45;
        }

        .footer {
            position: fixed;
            left: 0;
            right: 0;
            /*
             * IMPORTANT FOR DOMPDF:
             * The footer must live INSIDE the reserved @page bottom margin.
             * A positive/zero bottom value places the fixed footer back inside
             * the normal content area and can touch the Director/signature.
             */
            bottom: -42px;
            padding-top: 8px;
            border-top: 1px solid #e5e7eb;
            text-align: center;
            color: #9ca3af;
            font-size: 7px;
        }
    </style>
</head>

<body>
@if ($invoice->status === 'void')
    <div style="border: 3px solid #991b1b; padding: 12px; margin-bottom: 14px; color: #991b1b;">
        <strong>VOID / DIBATALKAN — BUKAN TAGIHAN AKTIF</strong><br>
        @if ($invoice->replaced_by_invoice_id)
            Dibatalkan—Diganti Invoice Baru: {{ $invoice->replacementInvoice->invoice_number }}.<br>
            {{ $invoice->replacementRecord->reason }}
        @elseif ($invoice->voidCorrection?->kind === 'invoice_cancel')
            Tagihan dibatalkan. Nominal asli disimpan sebagai riwayat.<br>
            {{ $invoice->voidCorrection->reason }}
        @else
            Riwayat salah input pembayaran dibatalkan tanpa uang diterima.<br>
            {{ $invoice->voidCorrection?->reason ?? 'Koreksi invoice' }}
        @endif
    </div>
@endif

@php
    /*
     * Keep items as one continuous table.
     * Pagination is handled by DOMPDF using the reserved @page bottom margin
     * and page-break-inside rules, so long descriptions are handled safely.
     */
    $items = $invoice->items->values();
@endphp

    <!-- KOP -->
    <table class="top-table">
        <tr>
            <td class="logo-cell">
                @if ($logoData)
                    <img
                        class="logo"
                        src="{{ $logoData }}"
                        alt="Logo"
                    >
                @endif
            </td>

            <td class="company-cell">
                <div class="company-name">
                    {{ $companyLegalName }}
                </div>

                <div class="company-line">
                    {{ $companyAddressLine1 }}
                </div>

                <div class="company-line">
                    {{ $companyAddressLine2 }}
                </div>

                <div class="company-line">
                    <span class="company-label">Telp:</span>
                    {{ $companyPhone }}
                </div>

                <div class="company-line">
                    <span class="company-label">Email:</span>
                    {{ $companyEmail }}
                </div>

                <div class="company-line">
                    <span class="company-label">NPWP:</span>
                    {{ $companyNpwp }}
                </div>
            </td>
        </tr>
    </table>

    <div class="header-rule"></div>

    <!-- Document Title -->
    <div class="document-title{{ $paymentStatus === 'paid' ? ' is-paid' : '' }}">
        @if ($paymentStatus === 'paid')
            <div class="paid-stamp{{ $billingType === 'down_payment' ? ' paid-stamp-dp' : '' }}">{{ $billingType === 'down_payment' ? 'DP Lunas' : 'Paid' }}</div>
        @endif

        <h1>INVOICE</h1>

        <div class="document-number">
            {{ $invoice->invoice_number }}
        </div>
    </div>

    <!-- Customer + Project Details -->
    <table class="info-table">
        <tr>
            <td class="left-info">
                <div class="section-label">
                    Bill To
                </div>

                @if ($billToIdentity['mode'] === 'company')
                    <div class="customer-name">
                        {{ $billToIdentity['company_name'] }}
                    </div>
                @elseif ($billToIdentity['mode'] === 'both')
                    <div class="customer-name">
                        {{ $billToIdentity['company_name'] }}
                    </div>

                    <div class="customer-contact-name">
                        {{ $billToIdentity['person_name'] }}
                    </div>
                @else
                    <div class="customer-name">
                        {{ $billToIdentity['person_name'] }}
                    </div>
                @endif

                @if ($addressLine)
                    <div class="address-line">{{ $addressLine }}</div>
                @endif

                @if ($cityLine)
                    <div class="address-line">{{ $cityLine }}</div>
                @endif

                @if ($stateLine)
                    <div class="address-line">{{ $stateLine }}</div>
                @endif

                @if ($countryLine)
                    <div class="address-line">{{ $countryLine }}</div>
                @endif
            </td>

            <td class="right-info">
                <div class="project-row">
                    <span class="project-label">Date</span>
                    <span class="project-value">: {{ $issuedDate }}</span>
                </div>

                <div class="project-row">
                    <span class="project-label">Project Name</span>
                    <span class="project-value">: {{ $invoice->subject ?? '-' }}</span>
                </div>

                <div class="project-row">
                    <span class="project-label">Project Code</span>
                    <span class="project-value">: {{ $invoice->project_code ?? '-' }}</span>
                </div>

                <div class="project-row">
                    <span class="project-label">Event Date</span>
                    <span class="project-value">: {{ $eventDate }}</span>
                </div>

                <div class="project-row">
                    <span class="project-label">Location</span>
                    <span class="project-value">: {{ $invoice->location ?? '-' }}</span>
                </div>

                @if ($invoice->billing_locked_at)
                    <div class="project-row">
                        <span class="project-label">Billing Type</span>
                        <span class="project-value">: {{ $billingLabel }}</span>
                    </div>

                    @if ($dpInvoiceNumber)
                        <div class="project-row">
                            <span class="project-label">DP Reference</span>
                            <span class="project-value">: {{ $dpInvoiceNumber }}</span>
                        </div>
                    @endif
                @endif
                <div class="project-row">
                    <span class="project-label">Payment Term</span>
                    <span class="project-value">: {{ $invoice->payment_term ?? '-' }}</span>
                </div>

                <div class="project-row">
                    <span class="project-label">Due Date</span>
                    <span class="project-value">: {{ $dueDate }}</span>
                </div>
            </td>
        </tr>
    </table>

    <!-- Invoice Items -->
    <table class="items-table">
        <thead>
            <tr>
                <th class="no">No.</th>
                <th class="package">Package</th>
                <th class="description">Description</th>
                <th class="qty">Qty</th>
                <th class="unit">Unit</th>
                <th class="price">Unit Price</th>
                <th class="total">Total</th>
            </tr>
        </thead>

        <tbody>
            @forelse ($items as $index => $item)
                @php
                    $billingLine = \Webkul\Core\Support\SalesLineItem::invoiceDisplay($item->getAttributes());
                @endphp
                <tr>
                    <td class="no">
                        {{ $index + 1 }}
                    </td>

                    <td class="package">
                        <div class="item-name">
                            {{ $item->name }}
                        </div>

                        @if (! empty($item->sku))
                            <div class="item-sku">
                                SKU: {{ $item->sku }}
                            </div>
                        @endif
                    </td>

                    <td class="description">
                        {{ \Webkul\Invoice\Support\BillingDescription::display($invoice->getAttributes(), $item->description) ?? '-' }}
                    </td>

                    <td class="qty">
                        {{ rtrim(rtrim(number_format((float) $billingLine['quantity'], 2, '.', ''), '0'), '.') }}
                    </td>

                    <td class="unit">
                        {{ $billingLine['unit'] === 'day' ? 'Day' : 'Pcs' }}
                    </td>

                    <td class="price">
                        Rp {{ number_format((float) $billingLine['price'], 0, ',', '.') }}
                    </td>

                    <td class="total">
                        Rp {{ number_format(
                            \Webkul\Core\Support\SalesLineItem::invoiceBase($item->getAttributes())
                            + (float) $item->tax_amount
                            - (float) $item->discount_amount,
                            0,
                            ',',
                            '.'
                        ) }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" style="padding:18px; text-align:center; color:#9ca3af;">
                        No items.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <!-- Invoice Summary -->
    <div class="summary-wrap">
        <table class="summary-table{{ $downPaymentAmounts !== null ? ' summary-table-with-deal' : '' }}">
            @if ($downPaymentAmounts !== null)
                <tr>
                    <td class="summary-label">Total Deal</td>
                    <td class="summary-value">Rp {{ number_format($downPaymentAmounts['project_total'], $summaryDecimals, ',', '.') }}</td>
                </tr>
                <tr>
                    <td class="summary-label">Remaining After Invoice</td>
                    <td class="summary-value">Rp {{ number_format($downPaymentAmounts['remaining_after_invoice'], $summaryDecimals, ',', '.') }}</td>
                </tr>
            @endif
            <tr>
                <td class="summary-label">
                    Sub Total
                </td>

                <td class="summary-value">
                    Rp {{ number_format((float) $invoice->sub_total, 0, ',', '.') }}
                </td>
            </tr>

            <tr>
                <td class="summary-label">
                    Discount
                </td>

                <td class="summary-value">
                    Rp {{ number_format((float) $invoice->discount_amount, 0, ',', '.') }}
                </td>
            </tr>

            <tr class="grand-total">
                <td>
                    GRAND TOTAL
                </td>

                <td class="summary-value">
                    Rp {{ number_format((float) $invoice->grand_total, $summaryDecimals, ',', '.') }}
                </td>
            </tr>
        </table>
        @if ($paymentPosition !== null)
            <table class="payment-summary-table" aria-label="Payment Summary">
                <tr>
                    <td class="summary-label">Paid</td>
                    <td class="summary-value">{{ $paymentMoney($paymentPosition['paid_amount']) }}</td>
                </tr>
                <tr>
                    <td class="summary-label">Balance Due</td>
                    <td class="summary-value">{{ $paymentMoney($paymentPosition['balance_due']) }}</td>
                </tr>
                <tr>
                    <td class="summary-label">Payment Status</td>
                    <td class="summary-value"><strong class="payment-status-{{ $paymentStatus }}">{{ strtoupper($paymentStatus) }}</strong></td>
                </tr>
            </table>
        @endif
    </div>

    <!-- Optional Description / Notes -->
    @if ($invoice->description)
        <div class="description-box">
            <strong>Notes</strong>
            {{ $invoice->description }}
        </div>
    @endif

    <!-- Payment Information + Signature -->
    <table class="bottom-table{{ $downPaymentAmounts !== null ? ' bottom-table-with-deal' : '' }}">
        <tr>
            <td class="payment-box">
                <div class="section-label">
                    Payment Information
                </div>

                <div class="payment-text">
                    {{ $paymentInfo ?: '-' }}
                </div>
            </td>

            <td class="signature-box">
                <div class="section-label">
                    PT. VARBEL ANVAYA BERSAUDARA
                </div>

                <div class="signature-space"></div>

                <div class="signature-line"></div>

                <div class="signature-name">
                    Rudy Alexsander Tinambunan
                    <br>Director</br>
                </div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Member of Rental Indonesia.
    </div>
</body>
</html>
