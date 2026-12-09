@php
    $sizedColumns = $columns !== [] && count(array_column($columns, 'pdf_width')) === count($columns);
@endphp
<table class="items @if(count($columns) > 8) compact @endif @if($sizedColumns) sized-report-columns @endif">
    <thead>
        <tr>
            @foreach($columns as $column)
                <th @if(($column['align'] ?? '') === 'right') class="num" @endif
                    @if(isset($column['pdf_width'])) style="width: {{ $column['pdf_width'] }}%;" @elseif($column['wrap'] ?? false) style="width: 24%;" @endif>{{ $column['pdf_label'] ?? $column['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach($rows as $index => $row)
            @if(!empty($groupBy) && ($index === 0 || ($rows[$index - 1][$groupBy] ?? null) !== ($row[$groupBy] ?? null)))
                <tr>
                    <td colspan="{{ count($columns) }}" style="font-weight: bold; background: #dff4ee; text-transform: uppercase;">
                        {{ $row[$groupBy] ?? 'Other' }}
                    </td>
                </tr>
            @endif
            <tr>
                @foreach($columns as $column)
                    @php $value = $row[$column['key']] ?? ''; @endphp
                    <td class="{{ ($column['align'] ?? '') === 'right' ? 'num' : '' }} {{ !($column['wrap'] ?? false) && is_numeric($value) && (float) $value < 0 ? 'negative-value' : '' }}" @if($column['nowrap'] ?? false) style="white-space: nowrap;" @endif>
                        @if($column['wrap'] ?? false)
                            <span style="white-space: pre-wrap; overflow-wrap: break-word;">{{ $value }}</span>
                        @elseif(in_array($column['format'] ?? '', ['money']))
                            {{ is_numeric($value) ? (($column['final'] ?? false) ? \App\Support\MoneyDisplay::total($value) : number_format((float) $value, 2)) : $value }}
                        @elseif(($column['format'] ?? '') === 'pct')
                            {{ $value }}%
                        @elseif(($column['format'] ?? '') === 'date')
                            {{ $value ? \Illuminate\Support\Carbon::parse($value)->format('d M Y') : '' }}
                        @elseif(($column['format'] ?? '') === 'month')
                            {{ $value ? \Illuminate\Support\Carbon::parse($value.'-01')->format('F Y') : '' }}
                        @else
                            {{ $value }}
                        @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
        @if($totals !== [])
            <tr>
                @foreach($columns as $index => $column)
                    @php $value = $totals[$column['key']] ?? ($index === 0 ? 'TOTAL' : ''); @endphp
                    <td class="{{ ($column['align'] ?? '') === 'right' ? 'num' : '' }} {{ is_numeric($value) && (float) $value < 0 ? 'negative-value' : '' }}" style="font-weight: bold; border-top: 1.5px solid #10243a;">
                        {{ is_numeric($value) && ($column['format'] ?? '') === 'money' ? \App\Support\MoneyDisplay::total($value) : $value }}
                    </td>
                @endforeach
            </tr>
        @endif
    </tbody>
</table>
