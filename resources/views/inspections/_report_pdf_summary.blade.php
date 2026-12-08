{{-- Vehicle Summary on the PDF cover (inspections/report_pdf). A tile grid:
     each field is a light-grey rounded tile with the label on top and the bold
     value below. Uses the parent view's variables ($rows, $usesCalculated, $L).

     Four tiles per row under the gauge (full width); two when the card sits
     beside the vehicle image (no gauge, half width). --}}
@php
    $cols = ($usesCalculated ?? false) ? 4 : 2;
    $chunks = array_chunk($rows, $cols);
    // dompdf breaks lines only at spaces: give long unspaced values (a VIN) a
    // 1px break point every 12 characters so they wrap inside the tile.
    $wbr = '<span style="font-size:1px;"> </span>';
    $fmtVal = function ($v) use ($wbr) {
        $v = (string) $v;
        return implode(' ', array_map(
            fn ($w) => mb_strlen($w) > 15 ? implode($wbr, array_map('e', mb_str_split($w, 12))) : e($w),
            explode(' ', $v)
        ));
    };
@endphp
<div class="vs-card">
    <div class="vs-head">{{ $L('Vehicle Summary') }}</div>
    <table class="vs-grid" style="table-layout:fixed;">
        @foreach ($chunks as $chunk)
            <tr>
                @foreach ($chunk as $item)
                    <td><div class="vs-tile"><div class="k">{{ $L($item[0]) }}</div><div class="v">{!! $fmtVal($item[1]) !!}</div></div></td>
                @endforeach
                @for ($i = count($chunk); $i < $cols; $i++)<td></td>@endfor
            </tr>
        @endforeach
    </table>
</div>
