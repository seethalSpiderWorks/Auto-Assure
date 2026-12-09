{{-- Additional Damage Photos — included from report_pdf straight after
     General Photos. Prints nothing when none were taken. --}}
@if (! empty($damagePhotos))
    <div class="sec-bar">{{ $L('Damage Photos') }}</div>
    <div class="card">
        <table class="gal gal-5">
            @foreach (array_chunk($damagePhotos, 5) as $five)
                <tr class="avoid">
                    @foreach ($five as $p)
                        <td><img src="{{ $p['file'] }}" alt="">@if($p['caption'] !== '')<div class="cap">{{ $p['caption'] }}</div>@endif</td>
                    @endforeach
                    @for ($i = count($five); $i < 5; $i++)<td></td>@endfor
                </tr>
            @endforeach
        </table>
    </div>
@endif
