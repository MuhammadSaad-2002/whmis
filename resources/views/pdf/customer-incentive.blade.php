<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Customer Incentive</title>
    @include('pdf.partials.style', ['pageMargins' => '25pt 25pt 30pt'])
    <style>
        body { padding: 0; font-size: 10pt; }
        .period { color: #496175; margin: 4pt 0 10pt; }
        .items { table-layout: fixed; }
        .items thead { display: table-header-group; }
        table.items th { font-size: 10pt; white-space: nowrap; }
        table.items th.num { text-align: right; }
        .items td { vertical-align: top; overflow-wrap: break-word; }
        .items tr { page-break-inside: avoid; }
        .rollup { page-break-inside: avoid; }
        .acknowledgement { width: 100%; margin-top: 24pt; border-collapse: collapse; }
        .acknowledgement td { vertical-align: bottom; }
        .stamp { width: 150pt; height: 64pt; border: 1pt dashed #8095a5; }
        .stamp-label { padding-top: 4pt; }
        .signature { width: 175pt; margin-left: auto; border-top: 1pt solid #496175; padding-top: 4pt; }
    </style>
</head>
<body>
    @php
        $money = fn ($paisa) => number_format($paisa / 100, 2);
        $qty = fn ($units) => rtrim(rtrim(number_format($units / 100, 2), '0'), '.');
    @endphp
    <h1>{{ $customer }}</h1>
    <p class="period">{{ \Illuminate\Support\Carbon::parse($period['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($period['to'])->format('d M Y') }}</p>
    <table class="items">
        <thead><tr>
            <th style="width: 28%;">Product</th><th class="num" style="width: 17%;">Qty&nbsp;Ordered</th>
            <th class="num" style="width: 15%;">Rate</th><th style="width: 23%;">Invoice #</th>
            <th class="num" style="width: 17%;">Amount&nbsp;(Rs)</th>
        </tr></thead>
        <tbody>
            @foreach($period['rows'] as $row)
                @continue($row['qty'] <= 0)
                <tr>
                    <td>{{ $row['product'] }}</td>
                    <td class="num">{{ $qty($row['qty']) }}</td>
                    <td class="num">
                        {{ $row['mode'] === 'fixed' ? 'Rs '.$money($row['rate']) : $qty($row['rate']).'%' }}
                        @if($row['mode'] === 'percent')<br><span class="meta">Avg. charged: Rs {{ number_format($row['value'] / $row['qty'], 2) }}</span>@endif
                    </td>
                    <td>{{ $row['mp_refs'] ? implode(', ', $row['mp_refs']) : '—' }}</td>
                    <td class="num">{{ $money($row['earned']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="rollup">
        <table class="totals">
            @if($period['earned'] !== $period['payable'])
                <tr><td>Rounding</td><td class="num">{{ $money($period['payable'] - $period['earned']) }}</td></tr>
            @endif
            @if($period['paid'] > 0)
                <tr><td>Incentive</td><td class="num">{{ $money($period['payable']) }}</td></tr>
                <tr><td>Already paid</td><td class="num">{{ $money($period['paid']) }}</td></tr>
            @endif
            <tr class="grand"><td>Total</td><td class="num">Rs {{ number_format($period['due'] / 100, $period['due'] % 100 === 0 ? 0 : 2) }}</td></tr>
        </table>
        <table class="acknowledgement">
            <tr>
                <td><div class="stamp"></div><div class="stamp-label">Stamp</div></td>
                <td><div class="signature">Receiver Signature</div></td>
            </tr>
        </table>
    </div>
</body>
</html>
