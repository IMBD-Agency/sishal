@php
    // Include helper functions
    require_once app_path('Helpers/NumberHelper.php');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice Print</title>
    <style>
        /* === PRINT SAFE AREA === */
        @page {
            size: A4;
            margin: 15mm 20mm 15mm 20mm; /* ✅ fixed: keeps right padding safe */
        }

        html, body {
            margin: 0 !important;
            padding: 0 !important;
            height: 100%;
            background: #fff;
            overflow: visible !important;
            -webkit-print-color-adjust: exact;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Arial', sans-serif;
            color: #222;
        }

        .invoice-box {
            max-width: 800px;
            margin: 20px auto;
            border: 1px solid #222;
            padding: 24px 32px; /* ✅ restored padding */
            background: #fff;
            page-break-after: avoid;
            page-break-before: avoid;
        }

        .header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
        }

        .header .logo {
            width: 120px;
        }

        .header .invoice-title {
            text-align: right;
            color: #007bff;
            font-size: 2rem;
            font-weight: 400;
        }

        .barcode {
            text-align: right;
            margin-top: 8px;
        }

        .barcode img {
            height: 40px;
        }

        .info-table, .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 16px;
        }

        .info-table td {
            padding: 2px 0;
            font-size: 14px;
        }

        .items-table th, .items-table td {
            border: 1px solid #222;
            padding: 6px 8px;
            text-align: center;
            font-size: 10px;
        }

        .items-table th {
            background: #f5f5f5;
        }

        .summary-table {
            width: 40%;
            float: right;
            margin-top: 16px;
            border-collapse: collapse;
        }

        .summary-table td {
            padding: 4px 8px;
            font-size: 10px;
        }

        .summary-table tr td:first-child {
            text-align: right;
        }

        .summary-table tr td:last-child {
            text-align: right;
            font-weight: bold;
        }

        .inword, .bill-note, .footer, .sign-row {
            margin-top: 16px;
            font-size: 12px;
        }

        .footer {
            color: #444;
            margin-top: 24px;
        }

        .sign-row {
            margin-top: 48px;
            display: flex;
            justify-content: space-between;
            font-size: 12px;
        }

        /* === PRINT MODE === */
        @media print {
            html, body {
                margin: 0 !important;
                padding: 0 !important;
                overflow: visible !important;
            }

            .invoice-box {
                border: none;
                box-shadow: none;
                margin: 0 auto;
                padding: 24px 32px; /* ✅ keep inner padding on print */
                page-break-inside: avoid;
            }

            .header,
            .barcode,
            .info-table,
            .items-table,
            .summary-table,
            .inword,
            .bill-note,
            .footer,
            .sign-row {
                page-break-inside: avoid;
            }
        }
    </style>
</head>

<body>
    <div class="invoice-box">
        <div class="header">
            <div>
                <img src="{{ asset($general_settings->site_logo) }}" alt="{{ $general_settings->site_title }}" class="logo" style="width: 60px;">
            </div>
            <div>
                <div class="invoice-title">INVOICE</div>
            </div>
        </div>

        <div class="header" style="margin-top: 4px;">
            <div style="font-size: 14px; max-width: 300px;">
                {{ $general_settings->contact_address }} <br>
                Phone: <a style="color: black; text-decoration: none;" href="callto:{{ $general_settings->contact_phone }}">{{ $general_settings->contact_phone }}</a><br>
                Email: <a style="color: black; text-decoration: none;" href="mailto:{{ $general_settings->contact_email }}">{{ $general_settings->contact_email }}</a><br>
                Website: <a style="color: black; text-decoration: none;" target="_blank" href="{{ $general_settings->website_url ?? '#' }}">{{ $general_settings->website_url ?? 'N/A' }}</a>
            </div>
            <div class="barcode">{!! $qrCodeSvg !!}</div>
        </div>

        <table class="info-table">
            <tr>
                <td><strong>Customer Info.</strong></td>
                <td style="text-align:right;"><strong>INVOICE #</strong> {{$invoice->invoice_number}}</td>
            </tr>
            <tr>
                <td>{{ $invoice->order->name ?? $invoice->customer->name ?? 'N/A' }}</td>
                <td style="text-align:right;">DATE: {{$invoice->issue_date ? \Carbon\Carbon::parse($invoice->issue_date)->format('d M, Y') : ''}}</td>
            </tr>
            <tr>
                <td>Phone: {{ $invoice->order->phone ?? $invoice->customer->phone ?? 'N/A' }}</td>
                <td style="text-align:right;">
                    @php
                        $orderNumber = $order->order_number ?? $invoice->order->order_number ?? null;
                    @endphp
                    @if($orderNumber)
                        <strong>ORDER #</strong> {{ $orderNumber }}
                    @endif
                </td>
            </tr>
            @php
                $addressParts = [];
                if (!empty($invoice->invoiceAddress->billing_address_1)) $addressParts[] = $invoice->invoiceAddress->billing_address_1;
                if (!empty($invoice->invoiceAddress->billing_address_2)) $addressParts[] = $invoice->invoiceAddress->billing_address_2;
                if (!empty($invoice->invoiceAddress->billing_city)) $addressParts[] = $invoice->invoiceAddress->billing_city;
                if (!empty($invoice->invoiceAddress->billing_state)) $addressParts[] = $invoice->invoiceAddress->billing_state;
                if (!empty($invoice->invoiceAddress->billing_zip_code)) $addressParts[] = $invoice->invoiceAddress->billing_zip_code;
            @endphp
            <tr>
                <td>Address: {{ implode(', ', $addressParts) }}</td>
            </tr>
        </table>

        <table class="items-table" style="margin-top: 18px;">
            <thead>
                <tr>
                    <th>SL</th>
                    <th>DESCRIPTION</th>
                    <th>STYLE NO</th>
                    <th>QUANTITY</th>
                    <th>UNIT</th>
                    <th>PRICE</th>
                    <th>DISCOUNT</th>
                    <th>AMOUNT</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->items as $item)
                @if($item->parent_item_id !== null) @continue @endif
                @php
                    $isCombo = @$item->product && $item->product->isCombo();
                    $comboOriginalVal = $isCombo ? ($item->product->combo_original_price * $item->quantity) : 0;
                    $comboSavings = $isCombo ? max(0, $comboOriginalVal - $item->total_price) : 0;
                @endphp
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td style="text-align:left;">
                        {{ @$item->product->name }}
                        @if($isCombo)
                            <br><small style="color: #28a745; font-weight: bold;">[Combo Offer Package]</small>
                            <br><small style="color: #555;">Regular Value: {{ number_format($comboOriginalVal, 2) }} Tk</small>
                            @if($comboSavings > 0)
                                <br><small style="color: #d32f2f;">(Combo Savings: {{ number_format($comboSavings, 2) }} Tk)</small>
                            @endif
                        @elseif($item->variation)
                            <br><small style="color: #666;">Variation: {{ $item->variation->name ?? '-' }}</small>
                        @endif
                    </td>
                    <td>
                        @if($item->variation)
                            {{ $item->variation->sku ?? '-' }}
                        @else
                            {{ $item->product->style_number ?? ($item->product->sku ?? '-') }}
                        @endif
                    </td>
                    <td>{{ number_format($item->quantity, 0) }}</td>
                    <td>PCS</td>
                    <td>
                        @if($isCombo)
                            {{ number_format($item->unit_price, 2) }} Tk
                            <br><small style="color: #666;">(Combo Price)</small>
                        @else
                            {{ number_format($item->unit_price, 2) }} Tk
                        @endif
                    </td>
                    @php
                        if ($isCombo) {
                            $discountDisplay = 'Combo Offer';
                        } else {
                            $lineGross = (float) ($item->quantity * $item->unit_price);
                            $lineNet = (float) $item->total_price;
                            if ($lineGross > 0 && $lineNet < $lineGross) {
                                $discountDisplay = number_format((($lineGross - $lineNet) / $lineGross) * 100, 2) . '%';
                            } else {
                                $originalPrice = @$item->product->price ?? @$item->unit_price;
                                $unitPrice = @$item->unit_price;
                                $discountDisplay = ($originalPrice && $originalPrice > 0 && $unitPrice < $originalPrice)
                                    ? number_format((($originalPrice - $unitPrice) / $originalPrice) * 100, 2) . '%'
                                    : '0.00%';
                            }
                        }
                    @endphp
                    <td>{{ $discountDisplay }}</td>
                    <td>{{ number_format($item->total_price, 2) }} Tk</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        @php
            $totalInvoiceDiscount = $invoice->discount_apply ?? 0;
            $pos = $invoice->pos;
            $totalInvoiceQty = $invoice->items ? $invoice->items->whereNull('parent_item_id')->sum('quantity') : 0;
        @endphp
        @php
            $posExchanges = $pos ? ($pos->exchanges ?? collect()) : collect();
            $hasInvExchanges = $posExchanges->count() > 0;
            $invOriginalGross = $hasInvExchanges ? (float)$invoice->items->whereNull('parent_item_id')->sum(fn($i) => $i->quantity * $i->unit_price) : (float)($invoice->subtotal ?? 0);
            $invOriginalDiscount = (float)($invoice->discount_apply ?? 0);
            $invTaxRate = (float)($pos->vat_rate ?? 0);
            $invOriginalTaxable = max(0, $invOriginalGross - $invOriginalDiscount);
            $invOriginalVat = $hasInvExchanges ? (($invTaxRate > 0) ? round($invOriginalTaxable * ($invTaxRate / 100), 2) : 0) : (float)($invoice->tax ?? 0);
            
            $invExchReturn = (float)$posExchanges->sum(function($ex) {
                return $ex->total_return_amount > 0 ? (float)$ex->total_return_amount : (float)$ex->returnedItems->sum('total_price');
            });
            $invExchNew = (float)$posExchanges->sum(function($ex) {
                return $ex->total_new_amount > 0 ? (float)$ex->total_new_amount : (float)$ex->newItems->sum('total_price');
            });
            if ($invExchNew == 0 && optional($pos)->exchange_amount > 0) {
                $invExchNew = (float)$pos->exchange_amount;
            }
            $invExchDiscount = (float)$posExchanges->sum('discount_amount');
            $invExchVat = (float)$posExchanges->sum('vat_amount');
        @endphp
        <table class="summary-table">
            <tr><td>TOTAL QUANTITY :</td><td>{{ (fmod($totalInvoiceQty, 1) == 0) ? number_format($totalInvoiceQty, 0) : number_format($totalInvoiceQty, 2) }}</td></tr>
            <tr><td>{{ $hasInvExchanges ? 'SUB TOTAL (ORIGINAL) :' : 'SUB TOTAL :' }}</td><td>{{ number_format($invOriginalGross, 2) }} Tk</td></tr>
            @if($invOriginalDiscount > 0)
                <tr><td>DIS. AMOUNT :</td><td>{{ number_format($invOriginalDiscount, 2) }} Tk</td></tr>
            @endif
            <tr><td>{{ $hasInvExchanges ? 'ORIGINAL VAT :' : 'VAT :' }}</td><td>{{ number_format($invOriginalVat, 2) }} Tk</td></tr>
            @php $onlineDelivery = isset($invoice->order) ? ($invoice->order->delivery ?? 0) : 0; @endphp
            @if(($onlineDelivery ?? 0) > 0)
                <tr><td>DELIVERY :</td><td>{{ number_format($onlineDelivery, 2) }} Tk</td></tr>
            @elseif(optional($pos)->delivery && optional($pos)->delivery > 0)
                <tr><td>DELIVERY :</td><td>{{ number_format($pos->delivery, 2) }} Tk</td></tr>
            @endif
            
            @if($invExchReturn > 0)
                <tr><td>EXCHANGE RETURN :</td><td style="color: #d32f2f;">-{{ number_format($invExchReturn, 2) }} Tk</td></tr>
            @endif
            @if($invExchNew > 0)
                <tr><td>EXCHANGE NEW ITEM :</td><td style="color: #28a745;">+{{ number_format($invExchNew, 2) }} Tk</td></tr>
            @endif
            @if($invExchDiscount > 0)
                <tr><td>EXCHANGE DISCOUNT :</td><td style="color: #d32f2f;">-{{ number_format($invExchDiscount, 2) }} Tk</td></tr>
            @endif
            @if($invExchVat > 0)
                <tr><td>EXCHANGE VAT :</td><td style="color: #28a745;">+{{ number_format($invExchVat, 2) }} Tk</td></tr>
            @endif
            @if(optional($pos)->refund_amount > 0)
                <tr><td>REFUNDED :</td><td style="color: #d32f2f;">-{{ number_format($pos->refund_amount, 2) }} Tk</td></tr>
            @endif
            <tr><td>NET BILL :</td><td>{{ number_format($invoice->total_amount ?? 0, 2) }} Tk</td></tr>
            <tr><td>ADVANCE :</td><td>{{ number_format($invoice->paid_amount ?? 0, 2) }} Tk</td></tr>
            <tr><td>DUE :</td><td>{{ number_format($invoice->due_amount ?? 0, 2) }} Tk</td></tr>
        </table>

        <div style="clear:both;"></div>

        <div class="inword"><strong>IN-WORD :</strong> {{ numberToWords($invoice->total_amount ?? 0) }}</div>
        <div class="bill-note"><strong>BILL NOTE :</strong> {{ $invoice->note }}</div>
        <p style="margin-top: 10px;"><b>- Payment Method :</b> {{ @$invoice->payments->first()->payment_method ?? 'Not specified' }}</p>

        <div class="footer">
            {!! $invoice->footer_text ?? ($template ? $template->footer_note : '') !!}
        </div>

        <div class="sign-row">
            <div style="border-top: 1px dotted black; padding-top: 10px;">Received By</div>
            <div style="border-top: 1px dotted black; padding-top: 10px;">Sales Person : {{ @$invoice->salesman->first_name }} {{ @$invoice->salesman->last_name }}</div>
        </div>
    </div>
</body>
</html>

@if($action == 'print' || (isset($action) && $action == 'print'))
<script>
    window.onload = () => window.print();
    window.onafterprint = () => window.close();
</script>
@endif
