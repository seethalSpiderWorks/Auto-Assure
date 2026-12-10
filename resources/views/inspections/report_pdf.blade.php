{{--
    Downloadable PDF edition of the inspection report, rendered by dompdf
    (barryvdh/laravel-dompdf). It mirrors the on-screen report
    (inspections/report.blade.php) — same data, sections, colours and fonts —
    within what dompdf can draw:

      - no flexbox/grid, so every row and column is a table;
      - no CSS gradients, so the cover canvas and the footer bar are pre-drawn
        PNGs (public/img/pdf_design/cover-bg.png, footer-gradient.png);
      - no web fonts over HTTP, so Poppins and Quicksand ship in resources/fonts;
      - the gauge and area icons are SVGs handed over as images.

    Images are read from disk (public/), never over HTTP. The cover fills page 1;
    the running header is drawn on every page but the cover paints over it there.
--}}
@php
    use App\Models\Inspection;
    use Illuminate\Support\Facades\Storage;
    use Illuminate\Support\Str;

    $isAr = ($lang ?? 'en') === 'ar';
    $pick = fn ($en, $ar) => $isAr && filled($ar) ? $ar : $en;
    $val  = fn ($v) => ($v === null || $v === '') ? 'N/A' : $v;
    $start = $isAr ? 'right' : 'left';
    $end   = $isAr ? 'left' : 'right';

    // Roboto carries no Arabic glyphs — the Arabic edition uses DejaVu.
    $fBody = $isAr ? "'DejaVu Sans'" : "'Roboto'";
    $fSemi = $isAr ? "'DejaVu Sans'" : "'Roboto Medium'";
    $fHead = $isAr ? "'DejaVu Sans'" : "'Roboto'";
    $fHeadSemi = $isAr ? "'DejaVu Sans'" : "'Roboto Medium'";
    $font = fn ($f) => resource_path('fonts/'.$f);

    // A URL on this site -> the file under public/ (dompdf reads local files).
    $local = function (?string $url) {
        if (! $url) return null;
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        $file = public_path(ltrim(rawurldecode($path), '/'));
        return is_file($file) ? $file : null;
    };
    $svgImg = fn (string $svg) => 'data:image/svg+xml;base64,'.base64_encode($svg);

    // Fixed headings, Arabic as on the screen report.
    $L = function (string $key) use ($isAr) {
        $ar = [
            'Inspection Report' => 'تقرير الفحص', 'Inspector Comment' => 'ملاحظات الفاحص',
            'Inspection Summary' => 'ملخص الفحص', 'Reference' => 'المرجع', 'Inspection Date' => 'تاريخ الفحص',
            'Plate No' => 'رقم اللوحة', 'Diagnostic Media' => 'تقارير الفحص بالكمبيوتر', 'General Photos' => 'صور عامة',
            'Vehicle Photos' => 'صور المركبة', 'Vehicle Summary' => 'بيانات المركبة', 'Category Scores' => 'تقييم الفئات', 'Make' => 'الشركة المصنعة',
            'Model' => 'الطراز', 'Year' => 'السنة', 'Vehicle Condition' => 'حالة المركبة', 'Fuel Type' => 'نوع الوقود',
            'Odometer' => 'عداد المسافة', 'Exterior Colour' => 'اللون الخارجي', 'Customer Name' => 'اسم العميل', 'Region' => 'المنطقة',
            'Damage Points' => 'مواضع الأضرار', 'Damage Photos' => 'صور الأضرار', 'Paint Inspection Images' => 'صور فحص الطلاء', 'Signatures' => 'التواقيع',
            'Terms & Conditions' => 'الشروط والأحكام', 'Overall Rating' => 'التقييم العام', 'Recommendation' => 'التوصية',
            'Excellent' => 'ممتاز', 'Very Good' => 'جيد جداً', 'Good' => 'جيد', 'Fair' => 'مقبول', 'Poor' => 'ضعيف', 'Critical' => 'حرج',
        ][$key] ?? null;
        return $isAr && $ar ? $ar : $key;
    };

    $reportNo = $inspection->reference;
    $inspDt   = optional($inspection->date_of_inspection ?: $inspection->scheduled_at ?: $inspection->started_at ?: $inspection->created_at)->format('d-M-Y');

    // ---- verdict (same rules as the screen report) ----
    $usesCalculated = $inspection->usesCalculatedVerdict();
    $recommend = Inspection::RECOMMENDATIONS[$inspection->recommendation] ?? '—';
    $overallRatingVal = (float) ($inspection->overall_rating ?? 0);
    $scorePct = $overallRatingVal > 0 ? round(($overallRatingVal / 5) * 100) : 0;
    $condition = match (true) {
        $overallRatingVal >= 4.5 => 'Excellent',
        $overallRatingVal >= 3.5 => 'Very Good',
        $overallRatingVal >= 2.5 => 'Good',
        $overallRatingVal >= 1.5 => 'Fair',
        $overallRatingVal > 0    => 'Poor',
        default                  => null,
    };
    $overallCond = Inspection::CONDITIONS[$inspection->overall_condition] ?? null;
    $weightedVerdict = $inspection->weightedVerdict($sectionSummaries ?? collect());
    if ($weightedVerdict) {
        $recommend        = $isAr ? $weightedVerdict['band']['guide_ar'] : $weightedVerdict['band']['guide'];
        $overallRatingVal = $weightedVerdict['rating'];
        $scorePct         = $weightedVerdict['score'];
        $condition        = $weightedVerdict['band']['condition'];
    } elseif ($isAr) {
        $recommend   = Inspection::RECOMMENDATIONS_AR[$inspection->recommendation] ?? $recommend;
        $overallCond = Inspection::CONDITIONS_AR[$inspection->overall_condition] ?? $overallCond;
    }
    $condColors = ['Excellent' => '#2fa84f', 'Very Good' => '#5ab84d', 'Good' => '#f2903f', 'Fair' => '#efb008', 'Poor' => '#e0483d', 'Critical' => '#e0483d'];

    // ---- gauge (same geometry and bands as the screen report) ----
    $scoreF = (float) $scorePct;
    $bands = [['Poor', 0, 20, '#e0483d'], ['Fair', 20, 40, '#efb008'], ['Good', 40, 60, '#f2903f'], ['Very Good', 60, 80, '#5ab84d'], ['Excellent', 80, 100.01, '#2fa84f']];
    $cColor = '#e0483d'; $band = 'Poor';
    foreach ($bands as $b) { if ($scoreF >= $b[1] && $scoreF < $b[2]) { $band = $b[0]; $cColor = $b[3]; break; } }
    $condition = $condition ?: $band;
    $condColor = $condColors[$condition] ?? $cColor;
    // Weighted templates score the verdict from section weights (Inspection::VERDICT_BANDS),
    // whose bands are NOT an even 20-point split — e.g. a 52 is "Poor" (40-64), not "Good".
    // Colour the gauge from the actual band so the arc, needle and the condition pill all
    // agree with the score instead of the local fallback bands above.
    if ($weightedVerdict) {
        $cColor = $weightedVerdict['band']['color'];
        $condColor = $cColor;
    }
    // Weighted gauge: paint the arc as the real VERDICT_BANDS zones (each contiguous
    // from its own min to the next band's min), low→high, so the needle at a 52 sits
    // in the Poor zone and the legend matches. Empty for overall-rating templates,
    // which keep the even-split arc + legend below.
    $gaugeZones = [];
    $gaugeLegend = [];
    if ($weightedVerdict) {
        $asc = array_reverse(Inspection::VERDICT_BANDS);
        foreach ($asc as $idx => $b) {
            $zEnd = isset($asc[$idx + 1]) ? (float) $asc[$idx + 1]['min'] : 100.0;
            $gaugeZones[]  = ['color' => $b['color'], 'from' => (float) $b['min'], 'to' => $zEnd];
            $gaugeLegend[] = ['color' => $b['color'], 'label' => $isAr ? $b['condition_ar'] : $b['condition']];
        }
    }
    $gauge = '';
    if ($usesCalculated) {
        $cx = 200; $cy = 170; $rBand = 150; $rMinO = 133; $rMinI = 126; $rMajI = 116; $rLabel = 102; $rNeedle = 112;
        $ang = fn ($v) => deg2rad(225 - 2.7 * max(0, min(100, $v)));
        $pt  = function ($v, $rr) use ($cx, $cy, $ang) { $a = $ang($v); return [round($cx + $rr * cos($a), 1), round($cy - $rr * sin($a), 1)]; };
        [$ax, $ay] = $pt(0, $rBand); [$bx, $by] = $pt(100, $rBand);
        $arc = "M {$ax} {$ay} A {$rBand} {$rBand} 0 1 1 {$bx} {$by}";
        // The coloured part of the arc, drawn as its own path (dompdf has no dash offsets).
        [$sx, $sy] = $pt($scoreF, $rBand);
        $large = $scoreF * 2.7 > 180 ? 1 : 0;
        $valArc = $scoreF > 0 ? "M {$ax} {$ay} A {$rBand} {$rBand} 0 {$large} 1 {$sx} {$sy}" : null;
        $na = $ang($scoreF); $nperp = $na + M_PI / 2; $nw = 6.5;
        [$ntx, $nty] = $pt($scoreF, $rNeedle);
        $nblx = round($cx + $nw * cos($nperp), 1); $nbly = round($cy - $nw * sin($nperp), 1);
        $nbrx = round($cx - $nw * cos($nperp), 1); $nbry = round($cy + $nw * sin($nperp), 1);

        // Needle takes the score's band colour (it sits in the inner navy area, clear
        // of the colour ring, so it stays visible).
        $needleColor = $cColor;
        $g = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300" viewBox="0 0 400 300">';
        if (! empty($gaugeZones)) {
            foreach ($gaugeZones as $z) {
                [$zx1, $zy1] = $pt($z['from'], $rBand); [$zx2, $zy2] = $pt($z['to'], $rBand);
                $g .= '<path d="M '.$zx1.' '.$zy1.' A '.$rBand.' '.$rBand.' 0 0 1 '.$zx2.' '.$zy2.'" fill="none" stroke="'.$z['color'].'" stroke-width="22" stroke-linecap="butt"/>';
            }
        } else {
            $g .= '<path d="'.$arc.'" fill="none" stroke="#2b4760" stroke-width="22" stroke-linecap="round"/>';
            if ($valArc) $g .= '<path d="'.$valArc.'" fill="none" stroke="'.$cColor.'" stroke-width="22" stroke-linecap="round"/>';
        }
        for ($v = 0; $v <= 100; $v += 2.5) {
            [$x1, $y1] = $pt($v, $rMinO); [$x2, $y2] = $pt($v, $rMinI);
            $g .= '<line x1="'.$x1.'" y1="'.$y1.'" x2="'.$x2.'" y2="'.$y2.'" stroke="#4d6479" stroke-width="1.4"/>';
        }
        for ($v = 0; $v <= 100; $v += 10) {
            [$x1, $y1] = $pt($v, $rMinO); [$x2, $y2] = $pt($v, $rMajI); [$lx, $ly] = $pt($v, $rLabel);
            $g .= '<line x1="'.$x1.'" y1="'.$y1.'" x2="'.$x2.'" y2="'.$y2.'" stroke="#8193a4" stroke-width="2.2"/>';
            $g .= '<text x="'.$lx.'" y="'.($ly + 4).'" font-size="12" font-family="Helvetica" fill="#c2cede" text-anchor="middle">'.$v.'</text>';
        }
        $g .= '<polygon points="'.$ntx.','.$nty.' '.$nblx.','.$nbly.' '.$nbrx.','.$nbry.'" fill="'.$needleColor.'"/>';
        $g .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="10" fill="#ffffff" stroke="'.$needleColor.'" stroke-width="3"/>';
        $g .= '</svg>';
        $gauge = $svgImg($g);
    }

    // ---- title ----
    $reportKind = $inspection->type?->reportKind() ?: 'Comprehensive';
    if ($isAr) {
        $reportKind = $inspection->type?->name_ar ?: $reportKind;
    }
    if ($inspection->type && ! ($inspection->type->show_name_in_report ?? true)) {
        $reportKind = '';
    }
    $docTag = trim($reportKind.' '.$L('Inspection Report'));
    $basicReport = (bool) $inspection->type?->isBasicReport();
    // Quick / Fleet print Damage Points straight after the photos. Matched on the
    // name's first word so a renamed template ("Fleet") still qualifies.
    $quickOrFleet = $basicReport || (bool) preg_match('/^\s*(quick|fleet)\b/i', (string) $inspection->type?->name);

    // ---- vehicle summary rows (same order as the cover card) ----
    // Reference No, Customer Name, Date of Inspection and Plate No are shown in
    // the meta strip above the hero vehicle image, so they are left out here.
    $rows = [
        ['Make', $val($inspection->car_make)],
        ['Model', $val($inspection->car_model)],
        ['Year', $val($inspection->car_year)],
        ['Region', $val($inspection->region)],
        ['VIN / Chassis No', $val($inspection->vin)],
        ['Odometer', $val($inspection->odometer)],
        ['Exterior Colour', $val($inspection->exterior_color)],
        ['Gearbox', $val($inspection->gearbox)],
        ['Last Service Date', $val(optional($inspection->last_service_date)->format('d-m-Y'))],
        ['Fuel Type', $val($inspection->fuel_type)],
        ['Body Type', $val($inspection->body_type)],
        ['No. of Keys', $val($inspection->number_of_keys)],
        ['With Service History', $inspection->with_service_history === null ? 'N/A' : ($inspection->with_service_history ? 'Yes' : 'No')],
        ['Vehicle Condition', $val($inspection->vehicle_condition)],
    ];
    // Three columns under the gauge; two when the card sits beside the image.
    $colCount = $usesCalculated ? 3 : 2;
    $rowCols = array_chunk($rows, (int) ceil(count($rows) / $colCount));

    // ---- photos: checklist + section media (general), diagnostic bucket ----
    $sectionById = $inspection->type->sections->keyBy('id');
    $stepSection = [];
    foreach ($inspection->type->sections as $sec) {
        foreach ($sec->steps as $stp) { $stepSection[$stp->id] = $sec; }
    }
    $wantsDiagnostic = (bool) $inspection->type?->has_diagnostic_media;
    $photos = [];
    $diagnosticPhotos = [];
    foreach ($inspection->details as $d) {
        $isGlobal = is_null($d->inspection_step_id) && is_null($d->inspection_section_id);
        if ($isGlobal && ! $wantsDiagnostic) continue;
        $isCategory = is_null($d->inspection_step_id) && ! is_null($d->inspection_section_id);
        $sec = $isCategory ? ($sectionById[$d->inspection_section_id] ?? null) : ($stepSection[$d->inspection_step_id] ?? null);
        // Additional Damage Photos print in their own section.
        foreach ($d->media->where('type', 'photo')->where('is_damage', false) as $m) {
            $file = $local($m->thumbUrl(480)) ?: $local($m->url);
            if (! $file) continue;
            if ($isGlobal) { $diagnosticPhotos[] = ['file' => $file, 'caption' => $m->label ?: '']; continue; }
            $caption = $isCategory ? ($sec?->section_name ?? '') : ($m->label ?: ($sec?->section_name ?? ''));
            $photos[] = ['file' => $file, 'caption' => $caption];
        }
    }
    // Photos from the Additional Damage Photos step.
    $damagePhotos = [];
    foreach ($inspection->damagePhotos() as $m) {
        $file = $local($m->thumbUrl(480)) ?: $local($m->url);
        if ($file) { $damagePhotos[] = ['file' => $file, 'caption' => $m->label ?: '']; }
    }
    $diagnosticDocs = ! $wantsDiagnostic ? collect() : (optional($inspection->details
        ->first(fn ($d) => is_null($d->inspection_step_id) && is_null($d->inspection_section_id)))
        ?->media?->filter(fn ($m) => $m->isDocument()) ?? collect());

    // Cover image: the vehicle image, else the first photo, else the stock art.
    $coverImg = $inspection->vehicle_image
        ? ($local(\App\Support\Thumbnailer::url($inspection->vehicle_image, 900)) ?: $local($inspection->vehicleImageUrl()))
        : ($photos[0]['file'] ?? null);
    $coverImg = $coverImg ?: (is_file(public_path('img/pdf_design/cover-photo.webp')) ? public_path('img/pdf_design/cover-photo.webp') : null);
    // dompdf has no object-fit: "contain" by hand — size the image to fit the
    // cover box (200 x 220, the .car max-width) keeping its aspect ratio, so it
    // is shown whole instead of cropped or stretched.
    $coverBoxW = 200; $coverBoxH = 220;
    $coverW = $coverBoxW; $coverH = $coverBoxH;
    if ($coverImg && ($sz = @getimagesize($coverImg)) && $sz[0] > 0 && $sz[1] > 0) {
        $k = min($coverBoxW / $sz[0], $coverBoxH / $sz[1]);
        $coverW = (int) round($sz[0] * $k);
        $coverH = (int) round($sz[1] * $k);
    }
    $coverCar = '<div class="car" style="width:'.$coverW.'px;"><img class="photo" src="'.e($coverImg).'" alt="" style="width:'.$coverW.'px;height:'.$coverH.'px;">'
        .'<span class="inspected"><span style="font-family:\'DejaVu Sans\';">&#10003;</span> INSPECTED</span></div>';

    // ---- per-area summary notes, with the screen report's icons ----
    $areaIcon = function ($name) use ($svgImg) {
        $n = strtolower((string) $name);
        $inner = match (true) {
            str_contains($n, 'exterior') => '<path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 1 12v4c0 .6.4 1 1 1h2"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/>',
            str_contains($n, 'interior') => '<path d="M19 9V6a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v3"/><path d="M3 11v5a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-5a2 2 0 0 0-4 0v2H7v-2a2 2 0 0 0-4 0Z"/><path d="M5 18v2M19 18v2"/>',
            str_contains($n, 'engine') => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
            str_contains($n, 'brake') => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/>',
            str_contains($n, 'transmission') || str_contains($n, 'gearbox') => '<line x1="6" x2="6" y1="3" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/>',
            str_contains($n, 'suspension') || str_contains($n, 'steering') => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="2"/><path d="M12 3v7M4.5 8.5 10 12M19.5 8.5 14 12M12 14v7"/>',
            str_contains($n, 'tire') || str_contains($n, 'tyre') || str_contains($n, 'wheel') => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="M12 8v8M8 12h8"/>',
            str_contains($n, 'undercarriage') => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
            str_contains($n, 'safety') => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
            str_contains($n, 'road') || str_contains($n, 'drive') => '<circle cx="6" cy="19" r="3"/><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15"/><circle cx="18" cy="5" r="3"/>',
            str_contains($n, 'electr') => '<polyline points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
            default => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>',
        };
        return $svgImg('<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#0b8a68" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'.$inner.'</svg>');
    };
    $areaNotes = [];
    foreach (($summaryTypes ?? []) as $tid => $tname) {
        if (filled($summaries[$tid] ?? null)) $areaNotes[] = ['name' => $tname, 'note' => $summaries[$tid], 'icon' => $areaIcon($tname)];
    }

    // ---- per-section / group banner images (same mapping as the screen report) ----
    $sectionBanners = [
        'EV and PHEV' => 'EV&PHEV.png', 'EV & PHEV Details' => 'EV&PHEV.png',
        'Technical Inspection Measurements' => 'Technical-Inspection-Measurements.png',
        'Technical & Emissions Tests' => 'Technical-Inspection-Measurements.png',
        '1. Inspection Exterior' => 'Inspection-Exterior.png', '1.7 Brake System' => 'Brake-System.png',
        '1.7.7 Automated brake efficiency check (using static or dynamic inspection device)' => 'Automated-brake-efficiency-check.png',
        '1.8 Lights' => 'Lights.png', '1.10 Steering System' => 'Steering-System.png',
        '1.11 Suspension System' => 'Suspension-System.png', '1.12 Exhaust System' => 'Exhaust-System.png',
        '1.22 Gaseous Pollutants' => 'Gaseous-Pollutants.png', '2. Interior Inspection' => 'Interior-Inspection.png',
        '6. Buses (model year 2023 and above)' => 'Buses.png',
    ];
    $banner = function ($name) use ($sectionBanners) {
        $file = isset($sectionBanners[$name]) ? public_path('img/pdf_design/'.$sectionBanners[$name]) : null;
        return $file && is_file($file) ? $file : null;
    };
    $splitNum = fn ($s) => preg_match('/^(\d+(?:\.\d+)*)[\).]?\s+(.+)$/u', (string) $s, $m) ? $m[2] : (string) $s;

    // ---- checklist: answered steps only, EV / technical sections apart ----
    $evSections   = ['EV and PHEV', 'EV & PHEV Details'];
    $techSections = ['Technical Inspection Measurements', 'Technical & Emissions Tests'];
    $skip = array_merge($evSections, $techSections);
    $rank = ['pass' => 0, 'na' => 1, 'fail' => 2];
    $checklist = [];
    foreach ($inspection->type->sections as $section) {
        if (in_array($section->section_name, $skip, true)) continue;
        $steps = $section->steps
            ->filter(fn ($s) => Inspection::isReportable($answers->get($s->id)))
            ->sortBy(fn ($s) => $rank[Inspection::choiceState($answers->get($s->id))] ?? 1)
            ->values();
        if ($steps->isEmpty()) continue;
        $meta = ($sectionSummaries ?? collect())->get($section->id);
        $checklist[] = [
            'groupKey' => $section->group_name,
            'group'    => $section->group_name ? $splitNum($pick($section->group_name, $section->group_name_ar)) : null,
            'name'     => $splitNum($pick($section->section_name, $section->section_name_ar)),
            'banner'   => $banner($section->section_name),
            'rating'   => $section->weight !== null ? (float) (optional($meta)->rating ?: 0) : 0,
            'steps'    => $steps,
            // Checklist sections are laid out three cards per row.
            'cols'     => 3,
        ];
    }

    // EV & technical blocks read answers by question text.
    $qa = [];
    foreach ($inspection->type->sections as $s) {
        foreach ($s->steps as $stp) { $qa[$stp->question] = $answers->get($stp->id); }
    }
    $ev = fn ($q) => optional($qa[$q] ?? null)->descriptive_answer ?: 'N/A';
    $techState = fn ($q) => (optional($qa[$q] ?? null)->choice === 'Pass') ? 'pass' : ((optional($qa[$q] ?? null)->choice === 'Fail') ? 'fail' : 'na');
    $reading = fn ($q) => optional($qa[$q] ?? null)->descriptive_answer ?: 'N/A';
    $sectionNames = $inspection->type->sections->pluck('section_name');
    $hasEv   = $sectionNames->intersect($evSections)->isNotEmpty();
    $hasTech = $sectionNames->intersect($techSections)->isNotEmpty();

    // ---- damage diagrams ----
    $damageDiagrams = [];
    $typeId = $inspection->inspection_type_id;
    $diagrams = \App\Models\DamageDiagram::with('sections')->ordered()->get()->keyBy('key');
    foreach ($inspection->damageImages() as $key => $path) {
        try {
            if (! $path || ! Storage::disk('public')->exists($path)) continue;
        } catch (\Throwable $e) { continue; }
        // A view saved on the retired Under Body borrows its chassis diagram.
        $dg = $inspection->diagramForView($key, $diagrams);
        $damageDiagrams[] = [
            'label'   => $dg && $dg->key === $key ? $dg->name : Str::headline($key),
            'section' => optional($dg?->sections->firstWhere('inspection_type_id', $typeId))->section_name,
            'file'    => Storage::disk('public')->path($path),
            'key'     => $dg ? $inspection->damageKey($dg, $key) : collect(),
        ];
    }

    // Pass / fail / n-a badge, same colours as the screen report.
    $badge = fn ($state) => $state === 'pass'
        ? '<span class="badge b-pass">&#10003;</span>'
        : ($state === 'fail' ? '<span class="badge b-fail">&#10007;</span>' : '<span class="badge b-na">~</span>');
    // Whole stars (dompdf cannot clip a half-filled glyph).
    $stars = function (float $rating, string $off = '#dfe3ea', int $size = 14) {
        $full = (int) round($rating);
        $out = '';
        for ($i = 1; $i <= 5; $i++) {
            $out .= '<span style="font-family:\'DejaVu Sans\';font-size:'.$size.'px;color:'.($i <= $full ? '#f1b44c' : $off).';">&#9733;</span>';
        }
        return $out;
    };
    $fmtRating = fn ($r) => rtrim(rtrim(number_format($r, 1), '0'), '.');

    // ---- Category Scores: one bar per rated section (same ratings shown beside
    // each section heading in the checklist). Weighted, technician-rated sections only. ----
    $categoryScores = [];
    foreach ($inspection->type->sections as $cSection) {
        if (in_array($cSection->section_name, $skip, true)) continue;
        if ($cSection->weight === null) continue;
        $cMeta = ($sectionSummaries ?? collect())->get($cSection->id);
        $cRating = (float) (optional($cMeta)->rating ?: 0);
        if ($cRating <= 0) continue;
        $categoryScores[] = [
            'name'  => $splitNum($pick($cSection->section_name, $cSection->section_name_ar)),
            'pct'   => round($cRating / 5 * 100, 1),
            'label' => $fmtRating($cRating),
            // Full score green, partial amber, low red (matches the design).
            'color' => $cRating >= 4.95 ? '#1e9e57' : ($cRating >= 2.5 ? '#e59500' : '#e0483d'),
        ];
    }

    // Inspector Comment sits on the cover, but the cover is one fixed page: a
    // comment too long for the room left under the cards moves to the top of
    // page 2 instead of spilling the navy cover onto it. Room is smaller under
    // the gauge layout (summary card + verdict strip) than beside the image.
    $comment = filled($inspection->summary) ? $pick($inspection->summary, $inspection->summary_ar) : null;
    $commentRoom = $usesCalculated ? 700 : 1400;
    // The Category Scores card (added below the Vehicle Summary) takes a little room
    // on the fixed cover, so reserve a small amount per row. The comment card is kept
    // unsplittable (page-break-inside:avoid) so if it still doesn't fit it moves whole
    // to page 2 rather than splitting across the page break.
    $catRows = (empty($categoryScores) || ! ($inspection->type->show_category_scores ?? true)) ? 0 : (int) ceil(count($categoryScores) / 2);
    if ($catRows) $commentRoom -= 10 * $catRows;
    $commentOnCover = $comment !== null && mb_strlen($comment) + 90 * substr_count($comment, "\n") <= $commentRoom;
    // Document icon for the Inspector Comment header (matches the screen report).
    $commentIcon = $svgImg('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/></svg>');

    $logo = public_path('img/pdf_design/auto-logo.png');
    $seal = public_path('img/pdf_design/company-seal.png');
    $coverBg = public_path('img/pdf_design/cover-bg.png');
    $footBg = public_path('img/pdf_design/footer-gradient.png');
    // Blue gradient panel behind the hero (dompdf can't draw CSS gradients, so it's
    // a pre-drawn PNG matching the cover gradient, stretched to the hero).
    $heroBg = public_path('img/pdf_design/hero-gradient.png');
@endphp
<!doctype html>
<html lang="{{ $isAr ? 'ar' : 'en' }}" @if($isAr) dir="rtl" @endif>
<head>
<meta charset="utf-8">
<title>{{ $docTag }} — {{ $reportNo }}</title>
<style>
    @font-face { font-family: 'Roboto'; font-weight: normal; src: url('{{ $font('Roboto-Regular.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Roboto'; font-weight: bold; src: url('{{ $font('Roboto-Bold.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Roboto Medium'; font-weight: normal; src: url('{{ $font('Roboto-Medium.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Roboto Black'; font-weight: normal; src: url('{{ $font('Roboto-Black.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Roboto Italic'; font-weight: normal; src: url('{{ $font('Roboto-Italic.ttf') }}') format('truetype'); }

    /* Page 1 is the full-bleed cover; the other pages keep a band for the running
       header at the top and the footer bar at the bottom. */
    /* Top band = 66px header + 12px gap, so content that dompdf starts a little
       high on a new page still clears the header. */
    @page { margin: 78px 0 60px 0; }
    * { box-sizing: border-box; }
    /* body only — a margin on html overrides the @page margins in dompdf. */
    body { margin: 0; padding: 0; }
    body { font-family: {!! $fBody !!}; font-size: 11px; color: #1c2430; }
    /* Page colour as a fixed layer drawn first on every page — a body background
       would be painted over the header and footer bands. */
    .page-bg { position: fixed; top: -78px; bottom: -60px; left: 0; right: 0; background: #eef1f5; z-index: -10; }
    @if($isAr) body { direction: rtl; text-align: right; } @endif
    table { border-collapse: collapse; width: 100%; }
    td { vertical-align: top; }

    /* ---- running header (pages 2+) and footer (all pages) ---- */
    .run-head { position: fixed; z-index: 5; top: -78px; left: 0; right: 0; height: 66px; background: #eef1f5; padding: 17px 24px 0; }
    .run-head img { height: 32px; }
    .run-head .doc-tag { font-family: {!! $fHeadSemi !!}; font-size: 12px; color: #aab0bb; }
    .run-foot { position: fixed; z-index: 5; bottom: -60px; left: 0; right: 0; height: 60px; background: #0a1f33 url('{{ $footBg }}') repeat-y; }
    .run-foot table { margin-top: 10px; }
    .run-foot td { font-family: {!! $isAr ? "'DejaVu Sans'" : "'Roboto Italic'" !!}; font-size: 9px; color: #fff; line-height: 1.1; letter-spacing: .6px; padding: 0 34px; }

    /* ---- cover ---- */
    /* position + z-index lift the cover over the running header on page 1. */
    .cover { position: relative; z-index: 10; margin-top: -78px; height: 1062px; background: #fff; page-break-after: always; overflow: hidden; }
    /* Without the gauge (Quick / Fleet) the cover is short: it ends after the
       Inspector Comment and the report carries on below on the same page,
       instead of leaving the rest of a full navy page empty. */
    .cover--short { height: auto; padding-bottom: 8px; page-break-after: auto; margin-bottom: 18px; }
    .rc-head { background: #fff; padding: 18px 34px; border-bottom: 2px solid #2fa84f; }
    .rc-head img { height: 46px; }
    .rc-head h1 { margin: 0; font-family: {!! $fHead !!}; font-weight: bold; font-size: 26px; color: #0f2d43; text-align: {{ $end }}; }
    .rc-head h1 .g { color: #2fa84f; }
    /* blue gradient panel behind the hero — a pre-drawn PNG (dompdf has no CSS
       gradients), stretched to the hero, with a solid fallback colour beneath.
       The wrap provides the side inset so the panel floats like the screen report. */
    .rc-hero-wrap { padding: 10px 34px 16px; }
    .rc-hero { padding: 14px 18px; background: #013a5c url('{{ $heroBg }}') no-repeat; background-size: 100% 100%; border-radius: 14px; }
    /* vehicle meta strip (Reference / Customer / Date / Plate) above the image */
    .rc-photo-meta-wrap{padding: 16px 20px 14px;}
    /* Box (green + rounded border) on a div: dompdf cannot round a table's border. */
    .rc-photo-meta {  background: #0c7a50; border: 1px solid #3d9573; border-radius: 12px; }
    .rc-photo-meta table { width: 100%; table-layout: fixed; }
    .rc-photo-meta td { padding: 7px 16px; vertical-align: top; }
    .rc-photo-meta td + td { border-{{ $start }}: 1px solid #449a79; }
    .rc-photo-meta .k { font-family: {!! $fSemi !!}; font-size: 8.5px; letter-spacing: .6px; color: #cdeedb; text-transform: uppercase; }
    .rc-photo-meta .v { font-family: {!! $fBody !!}; font-weight: bold; font-size: 12px; line-height:14px; color: #fff; margin-top: 1px; }
    .car { position: relative;border-radius: 14px;overflow: hidden;max-width: 200px;margin: 0 auto;}
    .car img.photo { display: block; border-radius: 14px; object-fit: contain; object-position: center; }
    .inspected { position: absolute; top: 12px; {{ $end }}: 12px; background: #2fa84f; color: #fff; font-family: {!! $fSemi !!};
        font-size: 10px; letter-spacing: .4px; padding: 4px 12px; border-radius: 12px; }
    .gauge-score { font-family: 'Roboto Black', {!! $fBody !!}; font-size: 30px; color: #fff; text-align: center; margin-top: -40px; }
    .gauge-score span { font-size: 16px; color: #8ea3b5; }
    .gauge-pill { text-align: center; margin-top: 8px; }
    .gauge-pill span { font-family: {!! $fSemi !!}; font-size: 14px; padding: 4px 20px; border-radius: 14px; border: 1.5px solid; }

    .rc-card { background: #fff; border-radius: 12px; border: 2px solid #12a150; }
    .rc-card__head { background: #0c7a50; color: #fff; padding: 7px 18px; border-radius: 12px 12px 0 0;
        font-family: {!! $fHead !!}; font-weight: bold; font-size: 15px; }
    .rc-card__body { padding: 6px 18px 10px; }
    .rc-kv td { padding: 6px 2px; border-bottom: 1px solid #eef0f4; font-size: 10.5px; vertical-align: middle; }
    .rc-kv tr.last td { border-bottom: none; }
    /* Half-width card beside the photo: tighter text so the two columns fit. */
    .rc-card--narrow .rc-card__body { padding: 4px 12px 8px; }
    .rc-card--narrow .rc-kv td { font-size: 9.5px; padding: 5px 2px; }
    /* Labels stay on one line; long values wrap instead. */
    .rc-kv .k { color: #5b6472; white-space: nowrap; }
    .rc-kv .v { text-align: {{ $end }}; font-family: {!! $fBody !!}; font-weight: bold; color: #0f2d43; padding-{{ $start }}: 6px; }
    /* Second column shaded light green, as on the screen report. */
    .rc-kv td.alt { background: #e6f6ea; border-bottom-color: #c9e6d2; }
    .rc-kv td.k.alt { padding-{{ $start }}: 8px; }
    .rc-kv td.v.alt { padding-{{ $end }}: 8px; }
    /* Category Scores: two columns of (section name, a filled bar, the score).
       Each bar is a two-cell table (filled + empty) — dompdf has no flexbox and
       renders cell backgrounds reliably. */
    .cat-scores { width: 100%; table-layout: fixed; }
    .cat-scores td { padding: 3px 0; vertical-align: middle; }
    .cat-name { width: 16%; font-family: {!! $fBody !!}; font-size: 11px; color: #1c2431; padding-{{ $end }}: 10px; }
    .cat-bar-cell { width: 22%; }
    .cat-val { width: 7%; text-align: {{ $end }}; padding-{{ $start }}: 8px; font-family: {!! $fHead !!}; font-weight: bold; font-size: 12px; color: #1c2431; }
    .cat-gap { width: 10%; }
    .cat-bar { width: 100%; height: 12px; background: #eef0f2; border-radius: 7px; border-collapse: collapse; table-layout: fixed; }
    .cat-bar td { height: 12px; line-height: 12px; font-size: 1px; padding: 0; border-radius: 7px; }
    .rc-verdict td { background: #fff; padding: 14px 22px; }
    .rc-verdict .lbl { font-family: {!! $fSemi !!}; font-size: 12px; color: #5b6472; }
    .rc-verdict .num { font-family: {!! $fHead !!}; font-weight: bold; font-size: 20px; color: #0f2d43; }
    .rc-verdict .rec { font-family: {!! $fHead !!}; font-weight: bold; font-size: 17px; color: #0f2d43; margin-top: 4px; }
    /* Inspector Comment — same design as the screen report: white card with a
       green border, a green header bar (icon + title) and the comment body.
       dompdf spaces lines from its tall font box, so a small unitless line-height
       here reads like the browser's ~1.6. */
    .rc-comment { background: #fff; border: 2px solid #12a150; border-radius: 12px; }
    .rc-comment__head { background: #0c7a50; color: #fff; padding: 7px 16px; border-radius: 10px 10px 0 0; }
    .rc-comment__head .t { font-weight: bold; font-size: 15px; }
    .rc-comment__body { padding: 12px 16px; font-size: 12px; line-height: 1.2; color: #2b3340; }

    /* ---- content pages ---- */
    .content { padding: 0 24px 10px; }
    .sec-bar { background: #0c7a50; color: #fff; border-radius: 10px; border-{{ $start }}: 5px solid #12a150;
        padding: 7px 12px; margin: 14px 0 14px; font-family: {!! $fHeadSemi !!}; font-size: 16px; page-break-after: avoid; page-break-inside: avoid; }
    .sec-bar .rate { float: {{ $end }}; font-size: 12px; color: #cfd4dc; }
    .make-h { font-family: {!! $fHead !!}; font-weight: bold; font-size: 20px; color: #1c2431; margin: 18px 2px 2px; page-break-after: avoid; }
    .make-h .u { width: 64px; height: 4px; background: #12a150; border-radius: 3px; margin-top: 6px; }
    .sec-banner { width: 100%; border-radius: 10px; border: 1px solid #e7eaef; margin: 4px 0 14px; }
    .card { background: #fff; border: 1px solid #e7eaef; border-radius: 8px; padding: 10px; margin-bottom: 14px; }

    /* two-up card grid */
    .grid2 { border-collapse: separate; border-spacing: 0 10px; width: 100%; margin-top: -10px; }
    .grid2 td.cell { width: 49%; background: #fff; border: 1px solid #e7eaef; border-radius: 10px; padding: 10px; }
    .grid2 td.gap { width: 2%; }
    .grid2 td.blank { width: 49%; }
    /* Inspection Summary: three cards per row. */
    .grid2.grid3 td.cell, .grid2.grid3 td.blank { width: 32%; }
    .badge { font-family: 'DejaVu Sans'; font-weight: bold; color: #fff; font-size: 11px; padding: 1px 5px; border-radius: 4px; }
    .b-pass { background: #35a44d; } .b-fail { background: #e02424; } .b-na { background: #f5a623; }
    .item-title { font-family: {!! $fBody !!}; font-weight: bold; font-size: 12px; color: #1c2431; }
    .item-note { margin-top: 6px; line-height: 1.05; font-family: {!! $fSemi !!}; font-size: 11px; color: #3b4453; }
    .area-ico { width: 32px; height: 32px; background: #e8f7f1; border: 1px solid #cdeee1; border-radius: 9px; text-align: center; }
    .area-ico img { width: 20px; height: 20px; margin-top: 5px; }
    .area-name { font-family: {!! $fHead !!}; font-weight: bold; font-size: 13px; color: #1c2431; padding-{{ $start }}: 10px; vertical-align: middle; }
    .area-note { color: #475467; line-height: 1.05; font-size: 11px; margin-top: 8px; }

    /* gallery */
    .gal { border-collapse: separate; border-spacing: 6px 6px; width: 100%; }
    .gal td { width: 33.33%; text-align: center; }
    /* General Photos: four across, with a wider gap between tiles */
    .gal-4 { border-spacing: 12px 12px; }
    .gal-4 td { width: 25%; }
    .gal-4 img { height: 95px; }
    /* General Photos: five across */
    .gal-5 { border-spacing: 10px 10px; }
    .gal-5 td { width: 20%; }
    .gal-5 img { height: 78px; }
    .gal img { width: 100%; height: 120px; border-radius: 10px; border: 1px solid #e7eaef; object-fit:cover; }
    .gal .cap { font-size: 10px; color: #8b93a1; margin-top: 4px; }
    .doc-btn { background: #fff; border: 1.5px solid #0c7a50; border-radius: 8px; padding: 8px 14px; color: #0c7a50; font-family: {!! $fBody !!}; font-weight: bold; font-size: 12px; }

    /* EV / technical tables */
    .dt { border: 1px solid #e7eaef; border-radius: 10px; background: #fff; }
    .dt td, .dt th { padding: 8px 10px; border-bottom: 1px solid #e7eaef; font-size: 11px; }
    .dt th { background: #f3f5f8; font-weight: bold; text-align: center; }
    .dt .lbl { background: #f7f9fb; font-family: {!! $fSemi !!}; }
    .dt .c { text-align: center; }

    .sign { width: 100%; border-collapse: collapse; }
    .sign td { vertical-align: middle; padding: 6px 10px; }
    .sign .eyebrow { font-family: {!! $fSemi !!}; font-size: 9px; letter-spacing: 1px; text-transform: uppercase; color: #0c7a50; }
    .sign .org { font-family: {!! $fHeadSemi !!}; font-size: 14px; color: #1c2430; margin: 3px 0 5px; }
    .sign .note { font-size: 10px; color: #5b6472; margin: 0; }
    .sign .stamp { width: 200px; text-align: center; }
    .sign .seal { height: 92px; width: auto; }
    .terms p { margin: 0; font-size: 11px; line-height: 1.05; color: #3b4453; }
    .dot { display: inline-block; width: 10px; height: 10px; border-radius: 5px; border: 1px solid #8a94a3; position: relative; bottom: -2px; }
    .avoid { page-break-inside: avoid; }
</style>
</head>
<body>
<div class="page-bg"></div>

{{-- Running header: drawn on every page, hidden under the cover on page 1. --}}
<div class="run-head">
    <table><tr>
        <td style="vertical-align:middle;"><img src="{{ $logo }}" alt="Auto Assure"></td>
        <td style="vertical-align:middle;text-align:{{ $end }};"><span class="doc-tag">{{ $docTag }}</span></td>
    </tr></table>
</div>

<div class="run-foot">
    <table><tr>
        <td style="text-align:left;">Auto Assure – Technical Inspection Services<br>Shop 4, Zone 91, Street 7009, Ezdan Oasis, Al Wukhair, State of Qatar</td>
        <td style="text-align:right;">Website: www.auto-assure.com<br>Email: info@auto-assure.com</td>
    </tr></table>
</div>

{{-- ============================== COVER ============================== --}}
<div class="cover{{ $usesCalculated ? '' : ' cover--short' }}">
    <div class="rc-head">
        <table><tr>
            <td style="vertical-align:middle;width:40%;"><img src="{{ $logo }}" alt="Auto Assure"></td>
            <td style="vertical-align:middle;">
                <h1>@if ($reportKind !== '')<span class="g">{{ $reportKind }}</span> @endif{{ $L('Inspection Report') }}</h1>
            </td>
        </tr></table>
    </div>
<div class="rc-photo-meta-wrap">
    <div class="rc-photo-meta"><table><tr>
        <td><div class="k">Reference No</div><div class="v">{{ $val($reportNo) }}</div></td>
        <td><div class="k">{{ $L('Customer Name') }}</div><div class="v">{{ $val($inspection->customer_name) }}</div></td>
        <td><div class="k">{{ $L('Inspection Date') }}</div><div class="v">{{ $val($inspDt) }}</div></td>
        <td><div class="k">{{ $L('Plate No') }}</div><div class="v">{{ $val($inspection->plate_no) }}</div></td>
    </tr></table></div>
    </div>

    <div class="rc-hero-wrap">
    <div class="rc-hero">
        <table @unless ($usesCalculated) style="table-layout:fixed;" @endunless><tr>
            @if ($usesCalculated)
                {{-- Three columns: gauge | vehicle details + verdict | vehicle image.
                     Columns 1 and 3 keep the original design (gauge + legend, and the
                     full-size vehicle image); only the middle column is new. --}}
                <td style="width:35%;vertical-align:middle;padding-{{ $end }}:12px;">
                    <img src="{{ $gauge }}" alt="" style="width:100%;">
                    <div class="gauge-score">{{ $fmtRating($scoreF) }}<span> / 100</span></div>
                    <div class="gauge-pill"><span style="color:{{ $condColor }};border-color:{{ $condColor }};">{{ $L($condition) }}</span></div>
                </td>
                <td style="vertical-align:middle;padding:0 0;  ">
                    {{-- Typography / colours matched to the on-screen report's rc-hero__meta. --}}
                    <div style="font-family:{!! $fHead !!};font-weight:700;font-size:20px;color:#ffff;line-height:16px;margin-bottom:10px;">
                        {{ $val($inspection->car_make) }} {{ $val($inspection->car_model) }} {{ $val($inspection->car_year) }} {{ $val($inspection->region) }}
                    </div>
                   
                    <div style="border-top:1px solid #2d4a5e;margin-top:10px;padding-top:10px;">
                        <div style="color:#c2cede;font-size:12px;">{{ $L('Overall Rating') }}</div>
                        <div style="margin:2px 0 10px;">
                            @if ($overallRatingVal > 0)
                                {!! $stars($overallRatingVal, '#51657a', 18) !!} <span style="font-family:{!! $fHead !!};font-weight:bold;font-size:18px;color:#fff;">{{ number_format($overallRatingVal, 1) }}/5</span>
                            @else
                                <span style="font-family:{!! $fHead !!};font-weight:bold;font-size:16px;color:#fff;">{{ $overallCond ?? $L($condition) }}</span>
                            @endif
                        </div>
                        <div style="color:#c2cede;font-size:12px;">{{ $L('Recommendation') }}</div>
                        <div style="font-family:{!! $fHead !!};font-weight:bold;font-size:16px;color:#fff;margin-top:2px;">{{ $recommend }}</div>
                    </div>
                </td>
                <td style="vertical-align:middle; width:33%;  ">
                    @if ($coverImg)
                        {!! $coverCar !!}
                    @endif
                </td>
            @else
                {{-- No gauge: Vehicle Summary on the left, vehicle image on the right --}}
                {{-- 50 / 50, as on the screen report; fixed so the card's content
                     can't claim the photo's half. --}}
                <td style="width:33%;vertical-align:top;padding-{{ $end }}:20px;">
                    @include('inspections._report_pdf_summary')
                </td>
                @if ($coverImg)
                    {{-- Same image box as the gauge layout (Comprehensive): at most
                         350 x 220, centred in its half. --}}
                    <td style="width:33%;vertical-align:middle;">
                        {!! $coverCar !!}
                    </td>
                @endif
            @endif
        </tr></table>
    </div>
    </div>

    @if ($usesCalculated)
        {{-- Overall Rating + Recommendation now sit in the hero's middle column. --}}
        <div style="padding:0 34px 10px;">@include('inspections._report_pdf_summary')</div>
    @endif

    {{-- ---------- Category Scores: one bar per rated category, directly below the Vehicle Summary ---------- --}}
    @if (! empty($categoryScores) && ($inspection->type->show_category_scores ?? true))
        <div style="padding:0 34px 10px;">
            <div class="rc-card">
                <div class="rc-card__head">{{ $L('Category Scores') }}</div>
                <div class="rc-card__body">
                    <table class="cat-scores">
                        @foreach (array_chunk($categoryScores, 2) as $pair)
                            <tr>
                                @foreach ($pair as $cs)
                                    @if (! $loop->first)<td class="cat-gap"></td>@endif
                                    <td class="cat-name">{{ $cs['name'] }}</td>
                                    <td class="cat-bar-cell">
                                        <table class="cat-bar"><tr>
                                            <td style="width:{{ $cs['pct'] }}%; background:{{ $cs['color'] }};">&nbsp;</td>
                                            <td style="width:{{ max(0, 100 - $cs['pct']) }}%;">&nbsp;</td>
                                        </tr></table>
                                    </td>
                                    <td class="cat-val">{{ $cs['label'] }}</td>
                                @endforeach
                                @if (count($pair) === 1)<td class="cat-gap"></td><td class="cat-name"></td><td class="cat-bar-cell"></td><td class="cat-val"></td>@endif
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div>
        </div>
    @endif

    @if ($commentOnCover)
        <div style="padding:0 34px 12px;">
            <div class="rc-comment" style="page-break-inside:avoid;">
                <div class="rc-comment__head"><img src="{{ $commentIcon }}" width="16" height="16" style="vertical-align:middle;"> <span class="t" style="vertical-align:middle;">{{ $L('Inspector Comment') }}</span></div>
                <div class="rc-comment__body">{!! nl2br(e($comment)) !!}</div>
            </div>
        </div>
    @endif
</div>

<div class="content">

{{-- Long Inspector Comment: too big for the cover, so it leads page 2. Same
     card design as the screen report. --}}
@if ($comment !== null && ! $commentOnCover)
    <div class="rc-comment" style="margin-bottom:14px;">
        <div class="rc-comment__head"><img src="{{ $commentIcon }}" width="16" height="16" style="vertical-align:middle;"> <span class="t" style="vertical-align:middle;">{{ $L('Inspector Comment') }}</span></div>
        <div class="rc-comment__body">{!! nl2br(e($comment)) !!}</div>
    </div>
@endif

{{-- ============================== INSPECTION SUMMARY ============================== --}}
@if (! empty($areaNotes))
    <div class="sec-bar">{{ $L('Inspection Summary') }}</div>
    <table class="grid2 grid3" style="table-layout:fixed;">
        @foreach (array_chunk($areaNotes, 3) as $pair)
            <tr class="avoid">
                @foreach ($pair as $an)
                    <td class="cell">
                        <table><tr>
                            <td style="width:34px;"><div class="area-ico"><img src="{{ $an['icon'] }}" alt=""></div></td>
                            <td class="area-name">{{ $an['name'] }}</td>
                        </tr></table>
                        <div class="area-note">{!! nl2br(e($an['note'])) !!}</div>
                    </td>
                    @if (! $loop->last)<td class="gap"></td>@endif
                @endforeach
                @for ($i = count($pair); $i < 3; $i++)<td class="gap"></td><td class="blank"></td>@endfor
            </tr>
        @endforeach
    </table>
@endif

{{-- ============================== DAMAGE POINTS ============================== --}}
{{-- Sits directly under the Inspection Summary (client request). --}}
@if (! empty($damageDiagrams))
    @include('inspections._report_pdf_damage')
@endif

{{-- ============================== DIAGNOSTIC MEDIA ============================== --}}
@if ($wantsDiagnostic && (! empty($diagnosticPhotos) || $diagnosticDocs->isNotEmpty()))
    <div class="sec-bar">{{ $L('Diagnostic Media') }}</div>
    @if (! empty($diagnosticPhotos))
        <div class="card">
            <table class="gal">
                @foreach (array_chunk($diagnosticPhotos, 3) as $three)
                    <tr class="avoid">
                        @foreach ($three as $p)
                            <td><img src="{{ $p['file'] }}" alt="">@if($p['caption'] !== '')<div class="cap">{{ $p['caption'] }}</div>@endif</td>
                        @endforeach
                        @for ($i = count($three); $i < 3; $i++)<td></td>@endfor
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
    @if ($diagnosticDocs->isNotEmpty())
        <div class="card">
            {{-- Fixed layout: a long name can't widen its column. --}}
            <table class="gal" style="table-layout:fixed;">
                @foreach ($diagnosticDocs->chunk(3) as $three)
                    <tr class="avoid">
                        @foreach ($three as $doc)
                            @php $docName = $doc->label ?: ($doc->original_name ?: 'Document'); @endphp
                            {{-- File name only; the button links to the document. --}}
                            <td style="width:33.33%;text-align:{{ $start }};">
                                @if ($doc->url)
                                    <a href="{{ $doc->url }}" style="text-decoration:none;"><div class="doc-btn">{{ Str::limit($docName, 28) }}</div></a>
                                @else
                                    <div class="doc-btn">{{ Str::limit($docName, 28) }}</div>
                                @endif
                            </td>
                        @endforeach
                        @for ($i = $three->count(); $i < 3; $i++)<td style="width:33.33%;"></td>@endfor
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
@endif

{{-- ============================== PHOTOS ============================== --}}
@if (! empty($photos))
    <div class="sec-bar">{{ $L($basicReport ? 'Vehicle Photos' : 'General Photos') }}</div>
    <div>
        <table class="gal gal-5">
            @foreach (array_chunk($photos, 5) as $five)
                <tr class="avoid">
                    @foreach ($five as $p)
                        <td><img src="{{ $p['file'] }}" alt=""><div class="cap">{{ $p['caption'] }}</div></td>
                    @endforeach
                    @for ($i = count($five); $i < 5; $i++)<td></td>@endfor
                </tr>
            @endforeach
        </table>
    </div>
@endif

{{-- Damage Photos sit right under General Photos. --}}
@include('inspections._report_pdf_damage_photos')

{{-- ============================== EV & TECHNICAL (full report only) ============================== --}}
@unless ($basicReport)
    @if ($hasEv)
        <div class="sec-bar">EV &amp; PHEV</div>
        @php $evBanner = $banner('EV and PHEV') ?: $banner('EV & PHEV Details'); @endphp
        @if ($evBanner)<img class="sec-banner" src="{{ $evBanner }}" alt="">@endif
        <table class="dt" style="border-collapse:separate;border-spacing:0;">
            <tr><td class="lbl">Type Approval Certificate</td><td class="c">N/A</td><td class="lbl">Footprint (M2)</td><td class="c">{{ $ev('Footprint (M2)') }}</td></tr>
            <tr><td class="lbl">Full Battery Charge Time</td><td class="c">{{ $ev('Full Battery Charge Time (Min or H)') }}</td><td class="lbl">Battery Capacity (KW/h)</td><td class="c">{{ $ev('Battery Capacity (KW/h)') }}</td></tr>
            <tr><td class="lbl">Battery Type</td><td class="c">{{ $ev('Battery Type') }}</td><td class="lbl">Electric Consumption</td><td class="c">{{ $ev('Electric Consumption (KWh/100KM)') }}</td></tr>
            <tr><td class="lbl" style="border-bottom:none;">Battery Voltage (V)</td><td class="c" style="border-bottom:none;">{{ $ev('Battery Voltage (V)') }}</td><td class="lbl" style="border-bottom:none;">Equivalent fuel economy</td><td class="c" style="border-bottom:none;">{{ $ev('Equivalent fuel economy (KM/L)') }}</td></tr>
        </table>
    @endif

    @if ($hasTech)
        <div class="sec-bar">Technical Inspection Measurements</div>
        @php $techBanner = $banner('Technical Inspection Measurements') ?: $banner('Technical & Emissions Tests'); @endphp
        @if ($techBanner)<img class="sec-banner" src="{{ $techBanner }}" alt="">@endif
        <table class="dt" style="border-collapse:separate;border-spacing:0;">
            <tr><th>Inspection Item</th><th>Criteria Limit</th><th>Measurement</th><th>Result</th></tr>
            @foreach ([
                ['Main Brake (Static Device)', 'Brake efficiency ≥ 45%', 'Main Brake (Static Device) — Automated brake efficiency check'],
                ['Gaseous Pollutants (CO)', '(CO) ≤ 3.5%', 'Pollution - Gasoline Engines (CO)'],
                ['Gaseous Pollutants (HC)', '(HC) ≤ 1200 ppm', 'Pollution - Gasoline Engines (HC)'],
                ['Smoke Density (Diesel)', 'Reading ≤ 40%', 'Smoke Density - Diesel Engines'],
                ['Glass Transparency', 'Transparency ≥ 70%', 'Glass Transparency'],
                ['Noise Emissions', 'Per clause 1.19', 'Noise Emissions'],
            ] as $tr)
                <tr><td class="lbl">{{ $tr[0] }}</td><td class="c">{{ $tr[1] }}</td><td class="c">{{ $reading($tr[2]) }}</td><td class="c">{!! $badge($techState($tr[2])) !!}</td></tr>
            @endforeach
        </table>
    @endif
@endunless

{{-- ============================== CHECKLIST ============================== --}}
{{-- One row of item cards (two, or three for Performance). --}}
@php
    $itemRow = function ($pair, int $cols = 2) use ($answers, $badge, $pick) {
        $html = '<tr class="avoid">';
        foreach ($pair->values() as $i => $step) {
            $d = $answers->get($step->id);
            $note = optional($d)->descriptive_answer ?: optional($d)->remedial_suggestion;
            if ($i > 0) $html .= '<td class="gap"></td>';
            $html .= '<td class="cell">'.$badge(Inspection::choiceState($d)).'&nbsp;&nbsp;<span class="item-title">'.e($pick($step->question, $step->question_ar)).'</span>'
                .($note ? '<div class="item-note">'.e($note).'</div>' : '').'</td>';
        }
        for ($i = $pair->count(); $i < $cols; $i++) $html .= '<td class="gap"></td><td class="blank"></td>';
        return $html.'</tr>';
    };
    $lastGroup = null; $shownGroupBanners = [];
@endphp
@foreach ($checklist as $sec)
    @php
        $cols = $sec['cols'];
        $rows = $sec['steps']->chunk($cols)->values();
        $gridAttr = $cols === 3 ? 'class="grid2 grid3" style="table-layout:fixed;"' : 'class="grid2"';
        $newGroup = $sec['groupKey'] && $sec['groupKey'] !== $lastGroup;
        $gBanner = null;
        if ($newGroup) {
            $lastGroup = $sec['groupKey'];
            $gBanner = in_array($sec['groupKey'], $shownGroupBanners, true) ? null : $banner($sec['groupKey']);
            if ($gBanner) $shownGroupBanners[] = $sec['groupKey'];
        }
    @endphp
    {{-- dompdf ignores "keep with next", so the group heading, the section bar
         and the first row of items are one unbreakable block: a heading is never
         left alone at the bottom of a page. --}}
    <div class="avoid">
        @if ($newGroup)
            <div class="make-h">{{ $sec['group'] }}<div class="u"></div></div>
            @if ($gBanner)<img class="sec-banner" src="{{ $gBanner }}" alt="">@endif
        @endif
        <div class="sec-bar">
            {{ $sec['name'] }}
            @if ($sec['rating'] > 0)<span class="rate">{!! $stars($sec['rating'], '#4a6278', 13) !!} {{ $fmtRating($sec['rating']) }}/5</span>@endif
        </div>
        @if ($sec['banner'])<img class="sec-banner" src="{{ $sec['banner'] }}" alt="">@endif
        <table {!! $gridAttr !!}>{!! $itemRow($rows[0], $cols) !!}</table>
    </div>
    @if ($rows->count() > 1)
        <table {!! $gridAttr !!}>
            @foreach ($rows->slice(1) as $pair){!! $itemRow($pair, $cols) !!}@endforeach
        </table>
    @endif
@endforeach

{{-- Damage Points now print directly under the Inspection Summary (see above). --}}

{{-- ============================== SIGNATURES ============================== --}}
{{-- Signatures and Terms & Conditions are one unbreakable block, so they always
     share a page. --}}
<div class="avoid">
    {{-- On every report, basic (Quick / Fleet) included. --}}
    <div>
        <div class="sec-bar">{{ $L('Signatures') }}</div>
        <div class="card">
            {{-- Technical Manager only — the inspector no longer signs (client request). --}}
            <table class="sign"><tr>
                <td>
                    <div class="eyebrow">{{ $isAr ? 'معتمد من' : 'Certified by' }}</div>
                    <div class="org">{{ $isAr ? 'أوتو اشور لخدمات الفحص الفني' : 'Auto Assure Technical Inspection Services' }}</div>
                    <p class="note">{{ $isAr ? 'تمت مراجعة هذا التقرير واعتماده من قبل المدير الفني.' : 'This report has been reviewed and approved by the Technical Manager.' }}</p>
                </td>
                <td class="stamp">
                    <img class="seal" src="{{ $seal }}" alt="Auto Assure seal">
                </td>
            </tr></table>
        </div>
    </div>

{{-- ============================== TERMS & CONDITIONS ============================== --}}
<div>
    <div class="sec-bar">{{ $L('Terms & Conditions') }}</div>
    <div class="card terms">
        @if ($isAr)
        <p>يعتمد هذا التقرير حصراً على المركبة التي تم تقديمها وفحصها من قبل شركة أوتو أشور (Auto Assure) وقت إجراء الفحص، ويكون سارياً فقط في تاريخ الفحص.

ويُعتبر هذا التقرير لاغياً وباطلاً في حال إجراء أي تغيير أو تعديل أو حذف أو إضافة على محتوياته.

يُعد هذا التقرير سرياً للغاية، ولا يجوز لشركة أوتو أشور أو أي من موظفيها نشره أو الإفصاح عن محتوياته أو مشاركته مع أي طرف آخر دون الحصول على موافقة مسبقة من العميل، باستثناء الحالات التي تتطلب ذلك بموجب أمر قضائي أو بناءً على طلب الجهات المختصة.

ويلتزم مالك المركبة / العميل بإتاحة المركبة لإعادة الفحص كلما طلبت شركة أوتو أشور ذلك.</p>
            @else
            <p> This report is based solely on the vehicle presented and inspected by Auto Assure at the time of inspection and is valid only for the date of inspection. Any alteration, modification, deletion, or addition to this report shall render it null and void. The report is strictly confidential and shall not be published, disclosed, or shared by Auto Assure or its personnel without the customer's prior approval, except as required by a court order or competent authorities. The vehicle owner/customer shall make the vehicle available for re-inspection whenever requested by Auto Assure.</p>
        @endif
    </div>
</div>
</div>

</div>
</body>
</html>
