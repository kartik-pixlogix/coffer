{{-- Invoice, quote and credit note PDF (D166, Rule 46 CGST). Rendered by App\Services\Invoicing\InvoicePdf with dompdf;
     brand fonts embedded as in exports/layout. Money arrives pre-formatted (Pdf::money) with the ₹ in the latin-ext cut. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $docTitle }}</title>
<style>
@font-face { font-family: 'Coffer Sans'; font-weight: 400; src: url('{{ $fonts['sans'] }}') format('truetype'); }
@font-face { font-family: 'Coffer Sans'; font-weight: 600; src: url('{{ $fonts['sansBold'] }}') format('truetype'); }
@font-face { font-family: 'Coffer Sans Ext'; font-weight: 400; src: url('{{ $fonts['sansExt'] }}') format('truetype'); }
@font-face { font-family: 'Coffer Mono'; font-weight: 400; src: url('{{ $fonts['mono'] }}') format('truetype'); }
@font-face { font-family: 'Coffer Mono'; font-weight: 600; src: url('{{ $fonts['monoBold'] }}') format('truetype'); }
@font-face { font-family: 'Coffer Mono Ext'; font-weight: 400; src: url('{{ $fonts['monoExt'] }}') format('truetype'); }
@page { margin: 32px 36px 48px; }
body { font-family: 'Coffer Sans', 'DejaVu Sans', sans-serif; font-size: 9.5px; line-height: 13px; color: #1c1c1e; }
h1 { font-size: 18px; line-height: 22px; font-weight: 600; margin: 0 0 2px; }
.muted { color: #5f5f66; }
.small { font-size: 8.5px; }
table { width: 100%; border-collapse: collapse; }
.head td { vertical-align: top; padding: 0; }
.parties td { vertical-align: top; width: 50%; padding: 8px 10px; border: 1px solid #e4e5e9; }
.label { color: #5f5f66; font-size: 8px; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 2px; }
.name { font-weight: 600; font-size: 11px; }
.meta td { padding: 2px 0; }
.lines th { text-align: left; font-weight: 600; color: #5f5f66; border-bottom: 1px solid #d4d5da; padding: 5px 4px; font-size: 8px; }
.lines td { padding: 5px 4px; border-bottom: 1px solid #e4e5e9; vertical-align: top; }
.num { text-align: right; white-space: nowrap; }
.m { font-family: 'Coffer Mono', 'DejaVu Sans Mono', monospace; }
.r { font-family: 'Coffer Mono Ext', 'DejaVu Sans Mono', monospace; font-weight: 400 !important; }
.totals td { padding: 3px 4px; }
.totals .grand td { font-weight: 600; font-size: 11px; border-top: 1px solid #d4d5da; padding-top: 6px; }
.box { border: 1px solid #e4e5e9; padding: 8px 10px; margin-top: 10px; }
.draft { color: #b42318; font-weight: 600; }
.foot { position: fixed; bottom: -30px; left: 0; right: 0; color: #85868c; font-size: 7.5px; }
.pre { white-space: pre-line; }
</style>
</head>
<body>
<div class="foot">{{ $supplier['name'] }}@if ($footer) · {{ $footer }}@endif · This is a computer-generated document.</div>

<table class="head">
    <tr>
        <td>
            @if (! empty($logo))<img src="{{ $logo }}" alt="" style="height: 36px; margin-bottom: 6px;"><br>@endif
            <span class="name">{{ $supplier['name'] }}</span><br>
            @if ($supplier['address'])<span class="pre muted">{{ $supplier['address'] }}</span><br>@endif
            @if ($supplier['gstin'])GSTIN <span class="m">{{ $supplier['gstin'] }}</span><br>@endif
            @if ($supplier['state'])State: {{ $supplier['state'] }}@endif
        </td>
        <td style="text-align: right;">
            <h1>{{ $title }}</h1>
            @if ($draft)<div class="draft">Draft — not a valid invoice until issued</div>@endif
            <table class="meta" style="width: auto; margin-left: auto;">
                <tr><td class="muted">Number&nbsp;&nbsp;</td><td class="m">{{ $number }}</td></tr>
                <tr><td class="muted">Date&nbsp;&nbsp;</td><td>{{ $date }}</td></tr>
                @if ($due)<tr><td class="muted">Due&nbsp;&nbsp;</td><td>{{ $due }}</td></tr>@endif
                @if ($validUntil)<tr><td class="muted">Valid until&nbsp;&nbsp;</td><td>{{ $validUntil }}</td></tr>@endif
                @if ($against)<tr><td class="muted">Against invoice&nbsp;&nbsp;</td><td class="m">{{ $against['number'] }} ({{ $against['date'] }})</td></tr>@endif
                <tr><td class="muted">Place of supply&nbsp;&nbsp;</td><td>{{ $placeOfSupply }}</td></tr>
                @if ($charges)<tr><td class="muted">Reverse charge&nbsp;&nbsp;</td><td>No</td></tr>@endif
            </table>
        </td>
    </tr>
</table>

<table class="parties" style="margin-top: 14px;">
    <tr>
        <td>
            <div class="label">Bill to</div>
            <div class="name">{{ $recipient['name'] }}</div>
            @if ($recipient['address'])<div class="pre">{{ $recipient['address'] }}</div>@endif
            @if ($recipient['gstin'])<div>GSTIN <span class="m">{{ $recipient['gstin'] }}</span></div>@endif
            @if ($recipient['state'])<div>State: {{ $recipient['state'] }}</div>@endif
        </td>
        <td>
            @if ($reason)
                <div class="label">Reason</div>
                <div>{{ $reason }}</div>
            @elseif ($bank)
                <div class="label">Pay to</div>
                <div class="pre">{{ $bank }}</div>
            @else
                <div class="label">Supplier</div>
                <div>{{ $supplier['name'] }}</div>
            @endif
        </td>
    </tr>
</table>

<table class="lines" style="margin-top: 14px;">
    <thead>
        <tr>
            <th style="width: 18px;">#</th>
            <th>Description</th>
            <th>HSN/SAC</th>
            <th class="num">Qty</th>
            <th class="num">Rate</th>
            <th class="num">Taxable value</th>
            @if ($charges)
                <th class="num">GST</th>
                @if ($interState)
                    <th class="num">IGST</th>
                @else
                    <th class="num">CGST</th>
                    <th class="num">SGST</th>
                @endif
            @endif
            <th class="num">Amount</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $i => $line)
            <tr>
                <td class="muted">{{ $i + 1 }}</td>
                <td>{{ $line['description'] }}</td>
                <td class="m">{{ $line['hsn'] ?? '—' }}</td>
                <td class="num m">{{ $line['quantity'] }}@if ($line['unit']) {{ $line['unit'] }}@endif</td>
                <td class="num m">{!! $line['price'] !!}</td>
                <td class="num m">{!! $line['taxable'] !!}</td>
                @if ($charges)
                    <td class="num m">{{ $line['rate'] }}</td>
                    @if ($interState)
                        <td class="num m">{!! $line['igst'] !!}</td>
                    @else
                        <td class="num m">{!! $line['cgst'] !!}</td>
                        <td class="num m">{!! $line['sgst'] !!}</td>
                    @endif
                @endif
                <td class="num m">{!! $line['total'] !!}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table style="margin-top: 8px;">
    <tr>
        <td style="vertical-align: top; width: 55%; padding-right: 16px;">
            <div class="small muted">Amount in words</div>
            <div>{{ $totals['words'] }}</div>
            @if ($exportNote)
                <div class="box small">{{ $exportNote }}</div>
            @endif
            @if ($rate)
                <div class="box small">{{ $rate }}</div>
            @endif
            @if ($composition)
                <div class="box small">Composition taxable person, not eligible to collect tax on supplies.</div>
            @endif
            @if ($notes)
                <div class="box"><div class="label">Notes</div><div class="pre">{{ $notes }}</div></div>
            @endif
            @if ($terms)
                <div class="box"><div class="label">Terms</div><div class="pre">{{ $terms }}</div></div>
            @endif
        </td>
        <td style="vertical-align: top;">
            <table class="totals">
                @if ($totals['foreign'])<tr class="grand"><td>Total ({{ $currency }})</td><td class="num m">{!! $totals['foreign'] !!}</td></tr>@endif
                <tr><td class="muted">Taxable value</td><td class="num m">{!! $totals['taxable'] !!}</td></tr>
                @if ($charges)
                    @if ($interState)
                        <tr><td class="muted">IGST @if ($igstRefund)(refund claimed)@endif</td><td class="num m">{!! $totals['igst'] !!}</td></tr>
                    @else
                        <tr><td class="muted">CGST</td><td class="num m">{!! $totals['cgst'] !!}</td></tr>
                        <tr><td class="muted">SGST</td><td class="num m">{!! $totals['sgst'] !!}</td></tr>
                    @endif
                @endif
                <tr class="{{ $totals['foreign'] ? '' : 'grand' }}"><td>{{ $totals['foreign'] ? 'Value in rupees' : 'Total' }}</td><td class="num m">{!! $totals['total'] !!}</td></tr>
                @if ($totals['billed'])<tr class="grand"><td>Payable by the recipient</td><td class="num m">{!! $totals['billed'] !!}</td></tr>@endif
                @if ($paid)<tr><td class="muted">Paid or adjusted</td><td class="num m">{!! $paid !!}</td></tr>@endif
                @if ($balance)<tr class="grand"><td>Balance due</td><td class="num m">{!! $balance !!}</td></tr>@endif
            </table>
            @if ($upi || $link)
                <div class="box" style="text-align: center;">
                    @if ($upi)
                        <img src="{{ $upi['qr'] }}" alt="" style="width: 110px; height: 110px;"><br>
                        <span class="small">Scan to pay by UPI · {{ $upi['vpa'] }}</span><br>
                    @endif
                    @if ($link)<span class="small">Pay online: {{ $link }}</span>@endif
                </div>
            @endif
            <div style="margin-top: 28px; text-align: right;">
                <div>For {{ $supplier['name'] }}</div>
                <div style="height: 28px;"></div>
                <div class="muted">Authorised signatory @if ($signatory)· {{ $signatory }}@endif</div>
            </div>
        </td>
    </tr>
</table>
</body>
</html>
