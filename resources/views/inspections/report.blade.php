@php
    use App\Models\Inspection;
    use Illuminate\Support\Facades\Storage;
    use Illuminate\Support\Str;

    $reportNo  = $inspection->reference;
    $reportDt  = optional($inspection->completed_at ?: $inspection->updated_at)->format('d-M-Y');
    $reportTm  = optional($inspection->scheduled_at ?: $inspection->started_at ?: $inspection->created_at)->format('h:i A');
    $inspDt    = optional($inspection->date_of_inspection ?: $inspection->scheduled_at ?: $inspection->started_at ?: $inspection->created_at)->format('d-M-Y');
    $recommend = Inspection::RECOMMENDATIONS[$inspection->recommendation] ?? '—';
    $compliant = $inspection->recommendation !== 'avoid';
    $typeName  = optional($inspection->type)->name ?: 'Inspection';
    $val = fn ($v) => ($v === null || $v === '') ? 'N/A' : e($v);

    // Technician's overall rating (0–5, decimal) converted to % for the cover.
    $overallRatingVal = (float) ($inspection->overall_rating ?? 0);
    $overallRatingPct = $overallRatingVal > 0 ? round(($overallRatingVal / 5) * 100) : 0;
    $overallRatingBadge = match (true) {
        $overallRatingVal >= 4.5 => 'Excellent',
        $overallRatingVal >= 3.5 => 'Very Good',
        $overallRatingVal >= 2.5 => 'Good',
        $overallRatingVal >= 1.5 => 'Fair',
        $overallRatingVal > 0    => 'Poor',
        default                  => null,
    };
    $ratingColors = ['Excellent' => '#2fa84f', 'Very Good' => '#5ab84d', 'Good' => '#f2903f', 'Fair' => '#efb008', 'Poor' => '#e0483d'];
    $ratingColor  = $ratingColors[$overallRatingBadge] ?? '#8ea3b5';
    $condition    = $overallRatingBadge;
    $overallCond  = Inspection::CONDITIONS[$inspection->overall_condition] ?? null;

    // Weighted templates (Comprehensive, Premium) score the verdict from the
    // section weights instead — the same Calculated Overall Verdict as the edit
    // screen: score /100, rating /5, condition and Recommendations from
    // Inspection::VERDICT_BANDS.
    $usesCalculated = $inspection->usesCalculatedVerdict();
    $weightedVerdict = $inspection->weightedVerdict($sectionSummaries ?? collect());
    // Nothing rated scores 0, which is the Critical band (client request).
    $useWeighted = (bool) $weightedVerdict;
    if ($useWeighted) {
        $recommend          = $weightedVerdict['band']['guide'];
        $overallRatingVal   = $weightedVerdict['rating'];
        $overallRatingPct   = $weightedVerdict['score'];
        $overallRatingBadge = $weightedVerdict['band']['condition'];
        $ratingColors['Critical'] = '#e0483d';
        $ratingColor  = $ratingColors[$overallRatingBadge] ?? '#8ea3b5';
        $condition    = $overallRatingBadge;
    }

    // question -> answer (detail) lookup, for the EV & Technical special blocks
    $qa = [];
    foreach ($inspection->type->sections as $s) {
        foreach ($s->steps as $stp) { $qa[$stp->question] = $answers->get($stp->id); }
    }
    $ev = fn ($q) => optional($qa[$q] ?? null)->descriptive_answer ?: 'N/A';
    // technical result state: pass | fail | na
    $techState = fn ($q) => (optional($qa[$q] ?? null)->choice === 'Pass') ? 'pass'
        : ((optional($qa[$q] ?? null)->choice === 'Fail') ? 'fail' : 'na');
    $reading = fn ($q) => optional($qa[$q] ?? null)->descriptive_answer ?: 'N/A';

    $evSections   = ['EV and PHEV', 'EV & PHEV Details'];
    $techSections = ['Technical Inspection Measurements', 'Technical & Emissions Tests'];
    $skip = array_merge($evSections, $techSections);

    $sectionNames = $inspection->type->sections->pluck('section_name');
    $hasEv   = $sectionNames->intersect($evSections)->isNotEmpty();
    $hasTech = $sectionNames->intersect($techSections)->isNotEmpty();

    $splitNum = fn ($s) => preg_match('/^(\d+(?:\.\d+)*)[\).]?\s+(.+)$/u', (string) $s, $m) ? [$m[1], $m[2]] : ['', (string) $s];

    // Per-section banner images (from public/img/pdf_design). Keyed by section_name.
    // Add an entry as artwork is supplied; sections without a mapping simply show no banner.
    // Keyed by section_name OR group_name (the two never collide in practice).
    $sectionBanners = [
        'EV and PHEV'                          => 'EV&PHEV.png',
        'EV & PHEV Details'                    => 'EV&PHEV.png',
        'Technical Inspection Measurements'    => 'Technical-Inspection-Measurements.png',
        'Technical & Emissions Tests'          => 'Technical-Inspection-Measurements.png',
        '1. Inspection Exterior'               => 'Inspection-Exterior.png',
        '1.7 Brake System'                     => 'Brake-System.png',
        '1.7.7 Automated brake efficiency check (using static or dynamic inspection device)' => 'Automated-brake-efficiency-check.png',
        '1.8 Lights'                           => 'Lights.png',
        '1.10 Steering System'                 => 'Steering-System.png',
        '1.11 Suspension System'               => 'Suspension-System.png',
        '1.12 Exhaust System'                  => 'Exhaust-System.png',
        '1.22 Gaseous Pollutants'              => 'Gaseous-Pollutants.png',
        '2. Interior Inspection'               => 'Interior-Inspection.png',
        '6. Buses (model year 2023 and above)' => 'Buses.png',
    ];
    $bannerUrl = function ($name) use ($sectionBanners) {
        $file = $sectionBanners[$name] ?? null;
        return $file ? asset('img/pdf_design/' . rawurlencode($file)) : null;
    };

    // Per-step pass/fail/na state (mirrors the checklist / summary rule).
    $rowState = fn ($step) => Inspection::choiceState($answers->get($step->id));
    $badge = fn ($state) => $state === 'pass'
        ? '<span class="badge b-pass">&#10003;</span>'
        : ($state === 'fail' ? '<span class="badge b-fail">&#10007;</span>' : '<span class="badge b-na">&#8764;</span>');

    // Photos attached to a given step, filtered to files that actually exist.
    $stepPhotos = function ($step) use ($answers) {
        $d = $answers->get($step->id);
        if (! $d) return collect();
        return $d->media->where('type', 'photo')->filter(function ($m) {
            try { return $m->path && Storage::disk($m->disk ?: 'public')->exists($m->path); }
            catch (\Throwable $e) { return false; }
        })->values();
    };

    // Overall pass/fail/na tally for the Report Overview donut. N/A and
    // unanswered steps are excluded so the percentages match the printed items.
    $tally = ['pass' => 0, 'fail' => 0, 'na' => 0];
    foreach ($inspection->type->sections as $sec) {
        if (in_array($sec->section_name, $skip, true)) continue;
        foreach ($sec->steps as $stp) {
            if (! Inspection::isReportable($answers->get($stp->id))) continue;
            $tally[$rowState($stp)]++;
        }
    }
    $tTot  = max(1, array_sum($tally));
    $pPass = round($tally['pass'] / $tTot * 100);
    $pFail = round($tally['fail'] / $tTot * 100);

    // step_id -> section (for photo captions), and the flat photo list used by galleries + hero.
    $stepSection = [];
    foreach ($inspection->type->sections as $sec) {
        foreach ($sec->steps as $stp) { $stepSection[$stp->id] = $sec; }
    }
    // Category media has no step, so it must be resolved by its own section id.
    $sectionById = $inspection->type->sections->keyBy('id');

    // The template can switch the Diagnostic Media bucket off; when it is off the
    // bucket contributes nothing to the report, not even to General Photos.
    $wantsDiagnostic = (bool) $inspection->type?->has_diagnostic_media;

    // Checklist photos go to General Photos; photos from the Diagnostic Media
    // bucket (no step, no section) get their own Diagnostic Media section.
    $reportPhotos = [];
    $diagnosticPhotos = [];
    foreach ($inspection->details as $d) {
        $isGlobal = is_null($d->inspection_step_id) && is_null($d->inspection_section_id);
        if ($isGlobal && ! $wantsDiagnostic) { continue; }

        $isCategory = is_null($d->inspection_step_id) && ! is_null($d->inspection_section_id);
        $sec = $isCategory
            ? ($sectionById[$d->inspection_section_id] ?? null)
            : ($stepSection[$d->inspection_step_id] ?? null);

        // Additional Damage Photos print in their own section.
        foreach ($d->media->where('type', 'photo')->where('is_damage', false) as $m) {
            try {
                if (! $m->path || ! Storage::disk($m->disk ?: 'public')->exists($m->path)) continue;
            } catch (\Throwable $e) { continue; }
            // Photos uploaded against a category are captioned with the section
            // name; per-question photos keep their own label when one was typed.
            if ($isGlobal) {
                $diagnosticPhotos[] = ['caption' => $m->label ?: '', 'media' => $m];
                continue;
            }
            $caption = $isCategory
                ? ($sec?->section_name ?? 'Photo')
                : ($m->label ?: ($sec?->section_name ?? 'Photo'));
            $reportPhotos[] = ['caption' => $caption, 'media' => $m];
        }
    }
    // Summary-only templates have no checklist photos — fall back to a
    // diagnostic photo for the cover.
    $heroPhoto = ($reportPhotos[0] ?? $diagnosticPhotos[0] ?? null)['media']->url ?? null;

    // Diagnostic media documents — the step-less, section-less bucket from the
    // edit screen. A PDF can't be drawn into a printed report, so these are
    // listed as links for the reader to open.
    // Suppressed when the inspection's template has Diagnostic Media switched off.
    $diagnosticDocs = ! $wantsDiagnostic ? collect() : (optional($inspection->details
        ->first(fn ($d) => is_null($d->inspection_step_id) && is_null($d->inspection_section_id)))
        ?->media?->filter(fn ($m) => $m->isDocument()) ?? collect());

    // Vehicle specification list for the summary card.
    $specs = [
        ['Make', $val($inspection->car_make)],
        ['Model', $val($inspection->car_model)],
        ['Year', $val($inspection->car_year)],
        ['VIN / Chassis No', $val($inspection->vin)],
        ['Plate No', $val($inspection->plate_no)],
        ['Odometer', $val($inspection->odometer)],
        ['Region', $val($inspection->region)],
        ['Exterior Colour', $val($inspection->exterior_color)],
        ['Gearbox', $val($inspection->gearbox)],
        ['Last Service Date', $val(optional($inspection->last_service_date)->format('d-m-Y'))],
        ['Fuel Type', $val($inspection->fuel_type)],
        ['Body Type', $val($inspection->body_type)],
        ['No. of Keys', $val($inspection->number_of_keys)],
        ['With Service History', $inspection->with_service_history === null ? $val(null) : ($inspection->with_service_history ? 'Yes' : 'No')],
        ['Vehicle Condition', $val($inspection->vehicle_condition)],
    ];

    // Arabic edition (…/report/inspection-ar/{token}) — the second link the legacy
    // view-report screen prints beside the English one. Same record, same layout,
    // read right-to-left with the _ar text a template carries; anything not
    // translated falls back to English rather than printing a blank.
    $lang = ($lang ?? 'en') === 'ar' ? 'ar' : 'en';
    $isAr = $lang === 'ar';
    $pick = fn ($en, $ar) => $isAr && filled($ar) ? $ar : $en;

    // Fixed headings. Arabic taken from the bilingual preview this report grew
    // out of and from tbl_summary_type, so the wording matches what Auto Assure
    // already publishes.
    $L = function (string $key) use ($isAr) {
        $ar = [
            'Inspection Report' => 'تقرير الفحص',
            'Inspection Checklist for Used Imported Vehicle' => 'قائمة فحص المركبات المستعملة المستوردة',
            'Inspector Comment' => 'ملاحظات الفاحص',
            'Inspection Summary' => 'ملخص الفحص',
            'Reference' => 'المرجع',
            'Inspection Date' => 'تاريخ الفحص',
            'Plate No' => 'رقم اللوحة',
            'Not rated' => 'غير مُقيَّم',
            'Diagnostic Media' => 'تقارير الفحص بالكمبيوتر',
            'General Photos' => 'صور عامة',
            'Vehicle Photos' => 'صور المركبة',
            'Vehicle Summary' => 'بيانات المركبة',
            'Category Scores' => 'تقييم الفئات',
            'Make' => 'الشركة المصنعة',
            'Model' => 'الطراز',
            'Year' => 'السنة',
            'Vehicle Condition' => 'حالة المركبة',
            'Fuel Type' => 'نوع الوقود',
            'Odometer' => 'عداد المسافة',
            'Region' => 'المنطقة',
            'Exterior Colour' => 'اللون الخارجي',
            'Customer Name' => 'اسم العميل',
            'Damage Points' => 'مواضع الأضرار',
            'Damage Photos' => 'صور الأضرار',
            'Paint Inspection Images' => 'صور فحص الطلاء',
            'Signatures' => 'التواقيع',
            'Terms & Conditions' => 'الشروط والأحكام',
            'Overall Verdict' => 'الحكم العام',
            'Overall Rating' => 'التقييم العام',
            'Recommendation' => 'التوصية',
            // Condition bands — the rating badge, the gauge fallback and the legend.
            'Excellent' => 'ممتاز',
            'Very Good' => 'جيد جداً',
            'Good' => 'جيد',
            'Fair' => 'مقبول',
            'Poor' => 'ضعيف',
            'Critical' => 'حرج',
        ][$key] ?? null;

        return $isAr && $ar ? $ar : $key;
    };

    // Verdict values follow the stored codes, so the Arabic report prints the
    // technician's actual choice rather than a fixed phrase.
    if ($isAr) {
        $recommend   = $useWeighted
            ? $weightedVerdict['band']['guide_ar']
            : (Inspection::RECOMMENDATIONS_AR[$inspection->recommendation] ?? $recommend);
        $overallCond = Inspection::CONDITIONS_AR[$inspection->overall_condition] ?? $overallCond;
    }

    // Quick / Fleet templates print the basic report the client specified:
    // cover + Vehicle Summary, Inspection Summary, Vehicle Photos and Paint
    // Inspection Images, plus the answered checklist sections. Diagnostic media,
    // EV & PHEV and technical measurements are left out (signatures are kept).
    // Every other template is unaffected.
    $basicReport = (bool) $inspection->type?->isBasicReport();
    // Quick / Fleet reports print the Inspection Summary on the cover, straight
    // under Inspector Comment. Matched on the name's first word so a renamed
    // template ("Fleet") still qualifies.
    $summaryOnCover = $basicReport || (bool) preg_match('/^\s*(quick|fleet)\b/i', (string) $inspection->type?->name);
    // On the Arabic edition the cover carries the template's own Arabic name
    // (الفحص المتميز), falling back to the English kind when none is set.
    $reportKind  = $isAr
        ? ($inspection->type?->name_ar ?: ($inspection->type?->reportKind() ?: 'Comprehensive'))
        : ($inspection->type?->reportKind() ?: 'Comprehensive');
    // Templates with "Show the template name in the report title" off print
    // plain "Inspection Report".
    if ($inspection->type && ! ($inspection->type->show_name_in_report ?? true)) {
        $reportKind = '';
    }

    $makeHeading = $val($inspection->car_make);
    $ck = fn ($on) => $on ? '<span class="on">&#9746;</span>' : '<span class="off">&#9744;</span>';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inspection Report — {{ $reportNo }}</title>
    <link rel="shortcut icon" href="{{ asset('assets/images/favicon.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&family=Quicksand:wght@500;600;700&display=swap" rel="stylesheet">
    {{-- Fancybox — lightbox gallery for the General Photos section (on-screen only). --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5/dist/fancybox/fancybox.css">
    <style>
        :root{
            --bg:#eef1f5; --card:#ffffff; --ink:#1c2430; --muted:#8b93a1;
            --bar:#00263d; --navy-2:#013a5c; --brand:#0c7a50; --brand-2:#12a150;
            --pass:#35a44d; --fail:#ef8a3c; --na:#aeb6c2; --line:#e7eaef;
        }
        *{ box-sizing:border-box; }
        body{ font-family:'Poppins','Segoe UI',Tahoma,sans-serif; color:var(--ink); margin:0; padding:20px; font-size:12px; background:#d9dde3; }
        .sheet{ max-width:900px; margin:0 auto; }
        .ar{ font-family:'Tahoma','Geeza Pro','Arial',sans-serif; direction:rtl; unicode-bidi:embed; }
        .ar-blk{ display:block; }
        .muted{ color:var(--muted); }
        h1,h2,h3{ margin:0; }

        /* ---- page shell ---- */
        .page{ background:var(--bg); border-radius:6px; padding:22px 24px 30px; margin-bottom:22px; }
        .page-header{ display:flex; align-items:center; justify-content:space-between; margin-bottom:16px; }

        /* ---- body sheet: carries the running brand header (see markup) ---- */
        .body-sheet{ width:100%; border-collapse:collapse; }
        .body-sheet > thead > tr > td,
        .body-sheet > tbody > tr > td{ padding:0; }
        .body-sheet > thead .page-header{ background:var(--bg); padding:16px 24px 18px; margin-bottom:0; }
        .body-sheet > thead .brand-logo{ height:32px; }
        .body-sheet > tfoot > tr > td{ padding:0; }
        .foot-space{ height:0; }
        .rc-foot.print-footer{ display:none; }
        .brand-pill{ display:inline-flex; align-items:center; gap:7px; background:var(--brand); color:#fff;
            font-weight:700; font-size:13px; padding:7px 15px 7px 10px; border-radius:20px; letter-spacing:.2px; }
        .brand-mark{ display:inline-flex; align-items:center; justify-content:center; width:18px; height:18px;
            background:#fff; color:var(--brand); border-radius:50%; font-size:12px; font-weight:800; }
        .brand-logo{ height:38px; width:auto; display:block; }
        .doc-tag{ color:#aab0bb; font-family:'Quicksand',sans-serif; font-weight:500; font-size:12px; }

        /* ---- dark section bar (navy w/ emerald accent edge) ---- */
        .sec-bar{ background:var(--brand); color:#fff; border-radius:10px; padding:7px 10px; margin:0 0 18px;
            box-shadow:inset 5px 0 0 var(--brand-2); display:flex; align-items:center; justify-content:space-between; }
        .sec-bar .en{ font-family:'Quicksand',sans-serif; font-weight:600; font-size:15px; }
        .sec-bar .ar{ font-size:14px; color:#cfd4dc; font-weight:400; }

        /* ---- per-section banner image ---- */
        .sec-banner{ display:block; width:100%; border-radius:10px;
            margin:16px 0 16px; border:1px solid var(--line); break-inside:avoid; }
        /* group title + its banner as one unbreakable unit (never split across a page) */
        .group-lead{ break-inside:avoid; margin-top:12px; }
        .group-lead .make-h{ margin-bottom:2px; }

        /* ---- cards ---- */
        .card{ background:var(--card); border-radius:8px; padding:10px; box-shadow:0 6px 18px rgba(24,33,54,.06); margin-bottom:16px; }
        .card.tight{ padding:16px 18px; }
        .grid2{ display:flex; flex-wrap:wrap; gap:10px; }
        .grid2 > .item-card{ flex:1 1 calc(50% - 8px); min-width:calc(50% - 8px); margin-bottom:0; }
        /* Inspection Summary: three cards per row (stacks on phones, below). */
        .grid3 > .item-card{ flex:0 0 calc((100% - 20px) / 3); min-width:calc((100% - 20px) / 3); }

        /* ---- item (check) card ---- */
        .item-card{ background:var(--card); border-radius:10px; padding:10px; box-shadow:0 6px 18px rgba(24,33,54,.06);
             margin-bottom:16px; }
        .item-head{ display:flex; align-items:center; flex-wrap:wrap; gap:10px; }
        .item-title{ font-weight:700; font-size:13px; color:#1c2431; }
        .item-title .ar{ display:block; font-weight:600; font-size:12px; color:#6b7280; margin-top:20px; }
        .item-note{ margin-top:8px; font-weight:600; font-size:12px; color:#3b4453; }
        .item-note.ar{ text-align:right; }
        /* ---- diagnostic media (PDF links) ---- */
        /* Three buttons per row. */
        .doc-grid{ display:grid; grid-template-columns:repeat(3, 1fr); gap:10px; }
        .doc-row{ display:flex; min-width:0; }
        .doc-row__ico{ flex:0 0 auto; }
        .doc-row__name{ font-weight:700; font-size:13px; color:var(--brand); overflow:hidden;
             text-overflow:ellipsis; white-space:nowrap; }
        /* The URL is long and must stay inside the page in print, hence the break. */
        .doc-row__link{ display:block; margin-top:3px; font-size:11px; color:#0b8a68; text-decoration:none;
             word-break:break-all; }
        /* Button wrapping the file icon + name for each diagnostic media link. */
        .doc-row__btn{ display:flex; align-items:center; gap:10px; width:100%; min-width:0; padding:8px 16px;
             background:#fff; border:1.5px solid var(--brand); color:var(--brand); border-radius:8px; text-decoration:none; }

        .thumbs{ display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; }
        .thumb{ width:96px; height:72px; object-fit:cover; border-radius:10px; border:1px solid var(--line); }

        /* ---- badges ---- */
        .badge{ display:inline-flex; align-items:center; justify-content:center; color:#fff; font-weight:700;
            min-width:20px; height:20px; padding:0 6px; border-radius:4px; line-height:1; font-size:12px; }
        .b-pass{ background:var(--pass); } .b-fail{ background:#e02424; } .b-na{ background:#f5a623; font-size:11px; letter-spacing:.4px; }

        /* ---- key / value spec ---- */
        .kv{ width:100%; border-collapse:collapse; }
        .kv td{ padding:9px 4px; border-bottom:1px solid var(--line); font-size:12.5px; vertical-align:middle; }
        .kv tr:last-child td{ border-bottom:none; }
        .kv .k{ color:#6b7280; font-weight:600; }
        .kv .k .ar{ display:block; font-size:11px; color:#9aa1ad; font-weight:400; }
        .kv .v{ text-align:right; font-weight:700; color:#1c2431; }

        /* ---- inspection-details strip ---- */
        .facts{ display:flex; flex-wrap:wrap; gap:14px; }
        .fact{ flex:1 1 22%; min-width:120px; }
        .fact .fl{ color:var(--muted); font-size:11px; font-weight:600; }
        .fact .fv{ font-weight:700; font-size:13.5px; margin-top:3px; }

        /* ---- make heading ---- */
        .make-h{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:26px; color:#1c2431; margin:6px 2px 4px; }
        .make-h .u{ display:block; width:64px; height:4px; background:var(--brand-2); border-radius:3px; margin-top:6px; }

        /* ---- report overview donut ---- */
        .overview{ display:flex; align-items:center; gap:30px; flex-wrap:wrap; justify-content:center; }
        .gauge-wrap{ text-align:center; flex:0 0 auto; }
        .gauge{ display:block; margin:0 auto; }
        .cond-legend{ display:flex; gap:14px; justify-content:center; flex-wrap:wrap; margin-top:2px; font-size:11.5px; font-weight:600; color:#4a5563; }
        .cond-legend i{ display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:5px; vertical-align:middle; }
        .gauge-title{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:18px; color:var(--bar); margin-top:8px; }
        .legend{ font-size:13px; }
        .legend .row{ display:flex; align-items:center; gap:9px; margin-bottom:9px; }
        .legend .dot{ width:12px; height:12px; border-radius:3px; }
        .legend b{ margin-left:4px; }

        /* ---- pill legend (diagram style) ---- */
        .pill-legend{ display:flex; flex-wrap:wrap; gap:8px; margin-bottom:14px; }
        .plg{ color:#fff; font-weight:700; font-size:11px; padding:5px 14px; border-radius:10px; }

        /* ---- compliance result ---- */
        .result{ display:flex; gap:14px; flex-wrap:wrap; }
        .res-box{ flex:1 1 30%; min-width:150px; text-align:center; border:1px solid var(--line); border-radius:10px; padding:14px; }
        .res-box .en{ font-weight:700; font-size:13px; }
        .res-box .ar{ display:block; font-size:12px; margin-bottom:6px; }
        .green{ color:var(--brand-2); } .red{ color:#c0392b; }
        .on{ color:var(--brand-2); font-weight:bold; } .off{ color:#c3c9d2; }

        /* ---- bilingual data tables (EV / technical) ---- */
        .dt{ width:100%; border-collapse:separate; border-spacing:0; overflow:hidden; border-radius:10px; border:1px solid var(--line); }
        .dt td,.dt th{ padding:9px 11px; border-bottom:1px solid var(--line); font-size:11.5px; }
        .dt tr:last-child td{ border-bottom:none; }
        .dt th{ background:#f3f5f8; font-weight:700; text-align:center; }
        .dt th .ar{ display:block; font-weight:400; color:#8b93a1; }
        .dt .lbl{ background:#f7f9fb; font-weight:600; }
        .dt .lbl .ar{ display:block; font-size:10.5px; color:#8b93a1; font-weight:400; }
        .dt .c{ text-align:center; }

        /* ---- gallery ---- */
        .gal{ display:flex; flex-wrap:wrap; gap:12px; }
        .gal figure{ margin:0; width:calc(33.333% - 8px); }
        /* General Photos gallery: 4 across on desktop (see media queries for mobile) */
        .gal--4 figure{ width:calc(25% - 9px); }
        /* General Photos gallery: 5 across on desktop */
        .gal--5 figure{ width:calc(20% - 10px); }
        .gal a{ display:block; cursor:zoom-in; }
        .gal img{ width:100%; height:120px; object-fit:cover; border-radius:10px; border:1px solid var(--line); display:block; }
        .gal figcaption{ text-align:center; font-size:10.5px; color:var(--muted); margin-top:5px; }

        /* ---- signatures ---- */
        /* Technical Manager sign-off: approval details beside the stamped signature. */
        .sign{ display:flex; align-items:stretch; gap:24px; flex-wrap:wrap; }
        .sign .info{ flex:1 1 300px; min-width:0; align-self:center; }
        .sign .eyebrow{ font-size:10.5px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
        .sign .org{ font-family:'Quicksand',sans-serif; font-size:17px; font-weight:700; color:var(--ink); margin:4px 0 6px; }
        .sign .note{ font-size:11.5px; color:#5b6472; line-height:1.55; margin:0; }
        .sign .stamp{ flex:0 0 240px; text-align:center;
            display:flex; flex-direction:column; justify-content:center; }
        .sign .seal{ height:104px; width:auto; display:block; margin:0 auto; transform:rotate(-8deg); }

        /* ---- terms ---- */
        .terms .col{ flex:1 1 45%; min-width:240px; }
        .terms h4{ font-size:13px; margin:0 0 8px; }
        .terms ul{ margin:0; padding-left:16px; font-size:11px; line-height:1.55; color:#3b4453; }
        .terms .ar ul{ padding-left:0; padding-right:16px; }
        .terms li{ margin-bottom:5px; }

        /* ---- cover ---- */
        .cover{ position:relative; border-radius:8px; overflow:hidden; min-height:1080px;
            background:#fff; display:flex; flex-direction:column; }
        .cover .top{ flex:1; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:50px 30px; }
        .cover .logo-chip{ display:inline-flex; align-items:center; justify-content:center; background:#fff;
            padding:16px; border-radius:20px; margin-bottom:26px; box-shadow:0 14px 40px rgba(0,0,0,.28); }
        .cover .logo-chip img{ height:54px; width:auto; display:block; }
        .cover h1{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:36px; color:#ffffff; line-height:1.1; }
        .cover h1 .g{ color:#4fd18b; }
        .cover .site{ margin-top:14px; color:#b9c6d3; font-size:14px; font-weight:600; }
        .cover .site .ar{ color:#cdd8e2; }
        .cover .cover-art{ width:100%; max-width:470px; margin-top:38px; filter:drop-shadow(0 20px 34px rgba(0,0,0,.4)); }
        .cover .hero{ width:100%; max-height:300px; object-fit:cover; }
        /* cover: two-column layout — verdict/gauge on the left, vehicle image on the right */
        .cover .cover_cntr{ display:flex; flex-direction:row; align-items:center; justify-content:center;
            gap:32px; width:100%; margin-top:24px; }
        .cover .cover_left{ flex:1 1 0; min-width:0; display:flex; flex-direction:column; align-items:center; text-align:center; }
        .cover .cover_right{ flex:1 1 0; min-width:0; display:flex; align-items:center; justify-content:center; }
        .cover .cover_right .card{ width:100%; }
        .cover .cover_right img{ max-width:100%; }
        /* cover: full-width vehicle card (templates without the calculated gauge) */
        .cover .vcard{ display:flex; width:100%; margin-bottom:18px; background:#fff; border-radius:16px; overflow:hidden; text-align:left;
            box-shadow:0 18px 44px rgba(0,0,0,.28); }
        .cover .vcard__media{ flex:0 0 52%; min-height:320px; background:#eef1f5; }
        .cover .vcard__media img{ width:100%; height:100%; object-fit:contain; display:block; }
        .cover .vcard__body{ flex:1 1 auto; min-width:0; padding:24px 26px; display:flex; flex-direction:column; }
        .cover .vcard__eyebrow{ font-size:10.5px; font-weight:700; letter-spacing:.8px; text-transform:uppercase; color:var(--brand-2); }
        .cover .vcard__title{ font-family:'Quicksand',sans-serif; font-size:24px; font-weight:700; color:#00263d; line-height:1.2; margin-top:4px; }
        .cover .vcard__plate{ align-self:flex-start; margin-top:8px; padding:3px 12px; border:1.5px solid #00263d; border-radius:6px;
            font-size:12px; font-weight:700; letter-spacing:1px; color:#00263d; background:#f7f9fb; }
        .cover .vcard__tiles{ display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:8px; margin-top:16px; }
        .cover .vcard__tile{ background:#f4f7fa; border-radius:10px; padding:8px 12px; border-left:3px solid var(--brand-2); }
        .cover .vcard__tile .k{ font-size:9.5px; font-weight:700; letter-spacing:.4px; text-transform:uppercase; color:#8b93a1; }
        .cover .vcard__tile .v{ font-size:13px; font-weight:700; color:#1c2430; margin-top:2px; word-break:break-word; }
        .cover .vcard__owner{ margin-top:auto; padding-top:14px; border-top:1px solid var(--line); }
        .cover .vcard__tiles + .vcard__owner{ margin-top:16px; }
        .cover .vcard__owner-name{ font-size:15px; font-weight:700; color:#1c2430; margin-top:3px; }
        .cover .vcard__owner-meta{ display:flex; flex-wrap:wrap; gap:4px 18px; font-size:11.5px; color:#3b4655; margin-top:4px; }
        .cover .vcard__owner-meta b{ color:#8b93a1; font-weight:600; margin-right:4px; }
        .cover .vcard--noimg .vcard__tiles{ grid-template-columns:repeat(3, minmax(0,1fr)); }
        [dir="rtl"] .cover .vcard{ text-align:right; }
        [dir="rtl"] .cover .vcard__tile{ border-left:0; border-right:3px solid var(--brand-2); }
        [dir="rtl"] .cover .vcard__owner-meta b{ margin-right:0; margin-left:4px; }
        /* cover rating gauge (dark theme) */
        .cover .cover-gauge{ display:block; margin:0 auto 0; max-width:350px; }
        .cover .cover-cond-legend{ display:flex; gap:16px; justify-content:center; margin-top:2px;
            font-size:12px; font-weight:600; color:#c2cede; }
        .cover .cover-cond-legend i{ display:inline-block; width:9px; height:9px; border-radius:50%;
            margin-right:6px; vertical-align:middle; }
        .cover .cover-rating-title{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:20px;
            color:#fff; margin:10px 0; letter-spacing:.3px; }
        .cover .stat-chips{ display:flex; gap:12px; justify-content:center; margin-top:22px; }
        .cover .stat-chips .chip{ background:rgba(255,255,255,.07); border:1px solid rgba(255,255,255,.15);
            border-radius:14px; padding:11px 22px; text-align:center; min-width:82px; }
        .cover .stat-chips .chip .n{ font-size:22px; font-weight:800; color:#fff; line-height:1; }
        .cover .stat-chips .chip .l{ font-size:10px; color:#9fb0c0; margin-top:5px; letter-spacing:.6px; text-transform:uppercase; }
        .cover .bar{ background:rgba(0,0,0,.28); border-top:1px solid rgba(255,255,255,.12); color:#fff;
            display:flex; justify-content:space-between; padding:22px 40px; }
        .cover .bar .lab{ color:#8ea3b5; font-size:12px; }
        .cover .bar .v{ font-weight:700; font-size:14px; margin-top:2px; }

        /* ---- thank you ---- */
        .thanks{ position:relative; border-radius:8px; overflow:hidden; min-height:1080px; text-align:center;
            background:linear-gradient(160deg,#eef2f4 0%,#dfe6e5 60%,#cfe0d3 100%);
            display:flex; flex-direction:column; align-items:center; justify-content:space-between; padding:150px 40px 90px; }
        .thanks h1{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:44px; color:#2b3340; line-height:1.25; }
        .thanks h1 .g{ color:var(--brand-2); }
        .thanks .site{ margin-top:16px; color:#5b6472; font-weight:600; }
        .thanks .thanks-logo{ height:66px; width:auto; display:block; }
        .thanks .thanks-art{ width:100%; max-width:440px; filter:drop-shadow(0 16px 26px rgba(20,40,30,.16)); }

        /* keep cards / rows intact across page breaks, never orphan a section bar */
        .item-card,.card,.gal figure,.res-box,.fact{ break-inside:avoid; }
        /* The photo gallery is the one card that can be taller than a sheet, and
           an unbreakable box that doesn't fit is pushed whole to the next page —
           which left an empty page behind it. It breaks between rows instead. */
        .card.photos{ break-inside:auto; }
        .sec-bar,.make-h{ break-after:avoid; }

        /* ---- toolbar / print ---- */
        .toolbar{ max-width:900px; margin:0 auto 14px; text-align:right; }
        .btn{ background:var(--brand); color:#fff; border:none; padding:9px 18px; border-radius:10px; cursor:pointer;
            font-size:13px; font-weight:600; text-decoration:none; }

        /* ---- mobile / small screens (on-screen only) ----
           The printed PDF is governed by @media print below and is unaffected by
           these rules — this block only reflows the layout for phones/tablets so
           the report is readable when the shared link is opened on a device. */
        @media screen and (max-width:768px){
            body{ padding:10px; }

            /* cover: drop its fixed print height and stack the two columns */
            .cover{ min-height:auto; }
            .cover .top{ padding:34px 18px; }
            .cover h1{ font-size:26px; }
            .cover .site{ font-size:13px; }
            .cover .cover_cntr{ flex-direction:column; gap:22px; margin-top:18px; }
            .cover .cover_left,.cover .cover_right{ flex:1 1 auto; width:100%; }
            .cover .cover-gauge{ width:100%; max-width:320px; height:auto; }
            .cover .card.tight{ width:auto !important; max-width:350px; margin:0 auto; }
            .cover .stat-chips{ flex-wrap:wrap; }
            .cover .bar{ flex-direction:column; gap:10px; padding:18px 22px; }
            .cover .bar > div{ text-align:left !important; }

            /* cover vehicle card: photo above the details instead of beside them */
            .cover .vcard{ flex-direction:column; }
            .cover .vcard__media{ flex:0 0 auto; min-height:200px; }
            .cover .vcard__body{ padding:18px 20px; }
            .cover .vcard__tiles,
            .cover .vcard--noimg .vcard__tiles{ grid-template-columns:repeat(2,minmax(0,1fr)); }

            /* content pages: tighter gutters */
            .page{ padding:16px 14px 20px; }
            .card{ padding:16px 16px; }
            .make-h{ font-size:20px; }
            .sec-bar .en{ font-size:15px; }

            /* two-column card grids collapse to a single column */
            .grid2 > .item-card{ flex:1 1 100%; min-width:100%; }

            /* galleries: two across instead of three */
            .gal figure{ width:calc(50% - 6px); }
            .gal--4 figure{ width:calc(50% - 6px); }
            .gal--5 figure{ width:calc(50% - 6px); }
            .gal img{ height:140px; }

            /* diagnostic doc buttons stack one per row */
            .doc-grid{ grid-template-columns:1fr; }

            /* wide bilingual tables (EV / technical) scroll sideways rather than
               overflow the page */
            .dt{ display:block; overflow-x:auto; -webkit-overflow-scrolling:touch; }

            /* damage diagrams use the full width on a phone */
            .card img[style*="width:80%"]{ width:100% !important; }

            /* footer: the left/right split is too cramped on a phone, so stack the
               company/address over the website/email and centre both. !important
               because the base .tag--left/right rules appear later in the source. */
            .rc-foot{ flex-direction:column; gap:6px; text-align:center; padding:14px 18px; }
            .rc-foot .tag--left,
            .rc-foot .tag--right{ text-align:center !important; }
        }

        @media screen and (max-width:420px){
            .gal figure{ width:100%; }
            /* General Photos stays 2-up on phones (client request) */
            .gal--4 figure{ width:calc(50% - 6px); }
            .gal--5 figure{ width:calc(50% - 6px); }
            .cover .vcard__tiles,
            .cover .vcard--noimg .vcard__tiles{ grid-template-columns:1fr; }
            .sign .stamp{ flex:1 1 100%; }
        }

        /* ================= redesigned cover (report card) ================= */
        /* The cover keeps its navy canvas (see .cover above) and lays a light,
           structured "report card" on top: white header, navy hero band, white
           info cards, a rating strip, inspector comment, feature strip and a
           green footer pinned to the bottom of the sheet. */
        .cover .top{ display:none; }               /* old centred cover body — replaced */
        .rc{ display:flex; flex-direction:column; flex:1; }
        .rc-pad{ padding-left:34px; padding-right:34px; }

        /* ---- header (white, minimal) ---- */
        .rc-head{ display:flex; align-items:center; justify-content:space-between; gap:22px;
            background:#fff; padding:18px 34px; border-bottom:2px solid #2fa84f; }
        .rc-head__logo{ flex:0 0 auto; }
        .rc-head__logo img{ height:46px; width:auto; display:block; }
        .rc-head__tag{ margin-top:5px; font-family:'Quicksand',sans-serif; font-weight:700;
            font-size:8px; letter-spacing:1.3px; color:#8b93a1; white-space:nowrap; }
        .rc-head__title{ flex:1 1 auto; min-width:0; text-align:right; }
        .rc-head__title h1{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:26px;
            line-height:1.1; color:#0f2d43; }
        .rc-head__title h1 .g{ color:#2fa84f; }
        .rc-head__title .sub{ margin-top:5px; font-size:11.5px; color:#8b93a1; font-weight:500; }

        /* ---- vehicle meta strip (above the hero vehicle image) ---- */
        .rc-photo-meta-wrap{padding:16px 34px 0;}
        .rc-photo-meta{ display:flex; flex-wrap:wrap;  background:var(--brand);
            border:1px solid rgba(255,255,255,.18); border-radius:12px; overflow:hidden; }
        .rc-photo-meta .cell{ flex:1 1 0; min-width:140px; padding:7px 16px; }
        .rc-photo-meta .cell + .cell{ border-left:1px solid rgba(255,255,255,.22); }
        .rc-photo-meta .k{ font-size:9.5px; font-weight:700; letter-spacing:.6px; text-transform:uppercase; color:#cdeedb; }
        .rc-photo-meta .v{ font-size:13.5px; line-height:14px; font-weight:700; color:#fff; margin-top:3px; word-break:break-word; }
        [dir="rtl"] .rc-photo-meta .cell + .cell{ border-left:0; border-right:1px solid rgba(255,255,255,.22); }

        /* ---- hero band (navy — sits directly on the cover canvas) ---- */
        .rc-hero-wrap{padding:24px 34px 22px;}
        .rc-hero{ display:flex; align-items:center; gap:24px; padding:20px;
            background:linear-gradient(160deg,var(--navy-2) 0%,var(--bar) 58%,#001a2b 100%); border-radius:14px; }
        .rc-hero__gauge{ flex:0 0 34%; max-width:34%; text-align:center; }
        .rc-hero__gauge .cover-gauge{ max-width:260px; }
        /* middle column: vehicle name/year/region + rating + recommendation (on navy) */
        .rc-hero__meta{ flex:1 1 0; min-width:0; color:#fff; }
        .rc-hero__meta .vm-name{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:20px; line-height:1.15; margin-bottom:10px; }
        .rc-hero__meta .vm-kv{ display:flex; justify-content:space-between; gap:12px; font-size:13px; padding:3px 0; }
        .rc-hero__meta .vm-kv .k{ color:#c2cede; }
        .rc-hero__meta .vm-kv .v{ font-weight:700; text-align:right; }
        .rc-hero__meta .vm-sep{ border-top:1px solid rgba(255,255,255,.18); margin-top:10px; padding-top:10px; }
        .rc-hero__meta .vm-lbl{ color:#c2cede; font-size:12px; }
        .rc-hero__meta .vm-rating{ margin:4px 0 10px; }
        .rc-hero__meta .vm-num{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:18px; margin-left:6px; }
        .rc-hero__meta .vm-rec{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:16px; margin-top:2px; }
        @media screen and (max-width:768px){ .rc-hero__meta{ flex:1 1 auto; width:100%; } }
        .rc-hero__car{ flex:1 1 auto; position:relative; border-radius:14px; overflow:hidden;
            background:#0c2136; min-height:180px; max-width:280px; margin:0 auto; }
        .rc-hero__car > img{ width:100%; height:100%; max-height:220px; object-fit:contain; display:block; }
        /* Gauge off (template without the Calculated Overall Verdict): the image is
           the whole band, so it gets a fixed banner height instead of the 40/60 split. */
        .rc-hero--nogauge .rc-hero__car{ min-height:0; }
        .rc-hero--nogauge .rc-hero__car > img{ height:240px; max-height:240px; object-position:center; }
        /* No gauge: Vehicle Summary card on the left, vehicle image on the right.
           row-reverse keeps the markup order (hero, cards). */
        .rc-top--split{ display:flex; flex-direction:row-reverse; align-items:stretch; gap:20px; padding:24px 34px 16px; }
        .rc-top--split .rc-hero{ flex:0 0 50%; max-width:50%; padding:0; }
        /* Same image size as the gauge layout (Comprehensive): at most 350 x 220, centred in its half. */
        .rc-top--split .rc-hero__car{ width:100%; max-width:350px; margin:0 auto; }
        .rc-top--split .rc-hero__car > img{ height:auto; max-height:220px; }
        .rc-top--split .rc-cards{ flex:1 1 auto; min-width:0; padding:0; }
        .rc-inspected{ position:absolute; top:14px; right:14px; display:inline-flex; align-items:center; gap:6px;
            background:#2fa84f; color:#fff; font-weight:700; font-size:11px; letter-spacing:.4px; padding:6px 13px; border-radius:20px; }
        .rc-hero__tagline{ position:absolute; right:18px; bottom:14px; text-align:right; color:#fff;
            font-family:'Quicksand',sans-serif; font-style:italic; font-weight:700; font-size:21px; line-height:1.1;
            text-shadow:0 2px 10px rgba(0,0,0,.55); }
        .rc-gauge-score{ font-size:30px; font-weight:800; color:#fff; line-height:1; font-family:'Poppins',sans-serif; }
        .rc-gauge-score span{ font-size:16px; font-weight:700; color:#8ea3b5; }
        .rc-gauge-pill{ display:inline-block; margin-top:10px; padding:5px 22px; border-radius:999px;
            font-size:14px; font-weight:700; letter-spacing:.3px; border:1.5px solid; }

        /* ---- Vehicle Summary: tile grid (label on top, bold value below) ---- */
        .vs-card{ flex:1 1 auto; background:#fff; border:1px solid #e7eaef; border-radius:14px; padding:16px 18px;
             }
        .vs-head{ font-weight:700; font-size:15px; color:var(--brand); margin-bottom:12px; }
        .vs-grid{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
        .vs-tile{ background:#f3f4f6; border-radius:10px; padding:10px 14px; min-width:0; }
        .vs-tile .k{ font-size:11px; color:#8b93a1; margin-bottom:4px; }
        .vs-tile .v{ font-size:13px; font-weight:700; color:#1c2431; overflow-wrap:anywhere; }

        /* ---- info cards (Vehicle Summary + <Make> Details) ---- */
        .rc-cards{ display:flex; gap:16px; padding:2px 34px 16px; align-items:stretch; }
        .rc-card{ flex:1 1 0; min-width:0; background:#fff; border-radius:12px; overflow:hidden;
            border:2px solid var(--brand-2); box-shadow:0 8px 22px rgba(0,0,0,.22); }
        .rc-card__head{ display:flex; align-items:center; gap:10px; background:var(--brand); color:#fff; padding:7px 18px; }
        .rc-card__head .ic{ flex:0 0 auto; display:flex; }
        .rc-card__head .t{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:15px; }
        .rc-card__body{ padding:10px; }
        .rc-kvgrid{ display:grid; grid-auto-flow:column; grid-auto-columns:minmax(0,1fr); column-gap:18px; }
        /* Label on the left, value on the right; the value keeps at least 55% of
           the row, so a long label wraps before the value is squeezed. */
        .rc-kvi{ display:grid; grid-template-columns:minmax(0, max-content) minmax(55%, 1fr); align-items:center; gap:8px; padding:6.5px 2px;
            border-bottom:1px solid #eef0f4; font-size:11px; }
        /* Second column of the Vehicle Summary shaded light green. */
        .rc-kvi.is-alt{ background:#e6f6ea; padding-left:10px; padding-right:10px; border-bottom-color:#c9e6d2; }
        .rc-kvi.is-alt.is-first{ border-radius:8px 8px 0 0; }
        .rc-kvi.is-alt.is-last{ border-radius:0 0 8px 8px; }
        .rc-kvi.is-last{ border-bottom:none; }
        .rc-kvi .k{ color:#5b6472; font-weight:500; }
        .rc-kvi .v{ text-align:right; font-weight:700; color:#0f2d43; overflow-wrap:anywhere; }
        .rc-card__cols{ display:flex; gap:18px; }
        .rc-card__cols > .rc-kv{ flex:1 1 0; min-width:0; }
        .rc-kv{ width:100%; border-collapse:collapse; }
        .rc-kv td{ padding:6.5px 2px; border-bottom:1px solid #eef0f4; font-size:11px; vertical-align:middle; }
        .rc-kv tr:last-child td{ border-bottom:none; }
        .rc-kv .k{ color:#5b6472; font-weight:500; }
        .rc-kv .v{ text-align:right; font-weight:700; color:#0f2d43; padding-left:8px; overflow-wrap:anywhere; }

        /* ---- Category Scores: two columns of (section name, progress bar, score) ---- */
        .cat-scores{ display:grid; grid-template-columns:1fr 1fr; gap:12px 32px; }
        .cat-row{ display:grid; grid-template-columns:minmax(0,1fr) 1.2fr 34px; align-items:center; gap:12px; }
        .cat-name{ font-size:13px; color:#1c2431; font-weight:500; overflow-wrap:anywhere; }
        .cat-bar{ height:14px; background:#eef0f2; border-radius:999px; overflow:hidden; }
        .cat-fill{ display:block; height:100%; border-radius:999px; }
        .cat-val{ text-align:right; font-weight:700; font-size:14px; color:#1c2431; }
        @media screen and (max-width:768px){ .cat-scores{ grid-template-columns:1fr; gap:10px; } .cat-row{ grid-template-columns:110px 1fr 34px; gap:10px; } }

        /* ---- rating + recommendation strip ---- */
        .rc-verdict{ display:flex; margin:0 34px 16px; background:#fff; border-radius:12px; overflow:hidden;
            box-shadow:0 8px 22px rgba(0,0,0,.22); }
        .rc-verdict > div{ flex:1 1 0; padding:10px; }
        .rc-verdict > div + div{ border-left:1px solid #eef0f4; }
        .rc-verdict .lbl{ font-size:13px; color:#5b6472; font-weight:600; }
        .rc-verdict .stars{ display:flex; align-items:center; gap:8px; margin-top:6px; }
        .rc-verdict .stars .num{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:22px; color:#0f2d43; }
        .rc-verdict .rec{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:18px; color:#0f2d43; margin-top:4px; }

        /* ---- inspector comment ---- */
        .rc-comment{ margin:0 34px 18px; background:#fff; border-radius:12px; overflow:hidden;
            border:2px solid var(--brand-2); box-shadow:0 8px 22px rgba(0,0,0,.22); }
        .rc-comment__head{ display:flex; align-items:center; gap:10px; background:var(--brand); color:#fff; padding:7px 18px; }
        .rc-comment__head .t{ font-family:'Quicksand',sans-serif; font-weight:700; font-size:15px; }
        .rc-comment__body{ padding:10px; font-size:12px; line-height:1.7; color:#2b3340; white-space:pre-line; }

        /* ---- feature strip + footer (pinned to sheet bottom) ---- */
        .rc-features{ margin-top:auto; display:flex; justify-content:space-between; gap:6px;
            background:rgba(0,0,0,.28); border-top:1px solid rgba(255,255,255,.10); padding:16px 30px; }
        .rc-feature{ flex:1 1 0; display:flex; align-items:center; justify-content:center; gap:9px;
            color:#fff; font-size:10.5px; font-weight:600; line-height:1.25; text-align:left; }
        .rc-feature + .rc-feature{ border-left:1px solid rgba(255,255,255,.12); }
        .rc-feature .ic{ flex:0 0 auto; color:#5ab84d; display:flex; }
        .rc-foot{ display:flex; align-items:center; justify-content:space-between; gap:20px; padding:13px 34px; color:#fff;
            background:linear-gradient(90deg,#0a1f33 0%,#0a1f33 46%,#1f8f4a 74%,#2fa84f 100%); }
        .rc-foot .tag{ font-family:'Quicksand',sans-serif; font-style:italic; font-weight:700; letter-spacing:1px; font-size:10px;
            text-align:center; line-height:1.5; }
        .rc-foot .tag--left{ text-align:left; }
        .rc-foot .tag--right{ text-align:right; }
        /* .cover is a flex column and .rc fills it, so auto margin drops the green bar
           to the very bottom of the cover sheet whatever the content above it is. */
        .cover .rc-foot{ margin-top:auto; }

        @media screen and (max-width:768px){
            .rc-head{ flex-direction:column; align-items:flex-start; gap:12px; }
            .rc-head__title{ text-align:left; }
            .rc-head__title h1{ font-size:22px; }
            .rc-hero-wrap{ padding:16px; }
            .rc-hero{ flex-direction:column; }
            .rc-hero__gauge{ flex:1 1 auto; max-width:100%; width:100%; }
            .rc-hero__car{ flex:1 1 auto; width:100%; }
            .rc-hero--nogauge .rc-hero__car > img{ height:200px; max-height:200px; }
            .rc-cards{ flex-direction:column; padding: 2px 15px 16px; }
            .rc-top--split{ flex-direction:column; padding:20px 16px 14px; }
            .rc-top--split .rc-hero{ flex:1 1 auto; max-width:100%; width:100%; }
            .rc-top--split .rc-hero__car > img{ height:200px; min-height:0; }
            .rc-comment {
    margin: 0 15px 18px; 
}
.rc-photo-meta-wrap {
    padding: 16px 15px 0;
}
            {{-- The three data columns get too narrow on tablets — wrap them so each
                 key/value table keeps at least ~45% of the card width (2-up). --}}
            .rc-card__cols{ flex-wrap:wrap; }
            .rc-card__cols > .rc-kv{ flex:1 1 45%; }
            .rc-verdict{ flex-direction:column; }
            .rc-verdict > div + div{ border-left:0; border-top:1px solid #eef0f4; }
            .rc-features{ flex-wrap:wrap; }
            .rc-feature{ flex:1 1 40%; }
            .rc-feature + .rc-feature{ border-left:0; }
            .rc-foot{ flex-direction:column; gap:8px; text-align:center; }
                  .rc-card {
    flex: 1 1 100%; 
}    .rc-card__cols { 
        flex-direction: column;
    }
        }

  

        {{-- Tablets and phones: the Vehicle Summary grid becomes one list, in the
             same order as the columns read on a wide screen. --}}
        @media screen and (max-width:768px){
            .vs-grid{ grid-template-columns:repeat(2,minmax(0,1fr)); }
            .rc-kvgrid{ grid-auto-flow:row; grid-template-rows:none !important; grid-template-columns:1fr; }
            .rc-kvi.is-last{ border-bottom:1px solid #eef0f4; }
            .rc-kvi:last-child{ border-bottom:none; }
            /* One list on mobile: no green shading on the second column. */
            .rc-kvi.is-alt,
            .rc-kvi.is-alt.is-first,
            .rc-kvi.is-alt.is-last{ background:none; padding-left:2px; padding-right:2px; border-bottom-color:#eef0f4; border-radius:0; }
            .rc-kvi.is-alt:last-child{ border-bottom:none; }

            /* Meta strip: a 2 x 2 grid, cells split by thin dotted lines. */
            .rc-photo-meta{ display:grid; grid-template-columns:1fr 1fr; border-color:rgba(255,255,255,.35); }
            .rc-photo-meta .cell{ min-width:0; }
            .rc-photo-meta .cell + .cell,
            [dir="rtl"] .rc-photo-meta .cell + .cell{ border-left:0; border-right:0; }
            .rc-photo-meta .cell:nth-child(odd),
            [dir="rtl"] .rc-photo-meta .cell:nth-child(odd){ border-inline-end:1px dotted rgba(255,255,255,.45); }
            .rc-photo-meta .cell:nth-child(n+3){ border-top:1px dotted rgba(255,255,255,.45); }
        }

        {{-- On phones the data columns stack into a single readable list. --}}
        @media screen and (max-width:480px){
            .vs-grid{ grid-template-columns:repeat(2,minmax(0,1fr)); }
            .rc-card__cols{ flex-direction:column; gap:0; }
            .rc-card__cols > .rc-kv{ flex:1 1 auto; }
        }

        @page{ size:A4; margin:0; }
        @media print{
            {{-- Print every colour, gradient and background exactly as it shows on
                 screen. Without this Chrome drops them unless the person printing
                 ticks "Background graphics" in the dialog. --}}
            *{ -webkit-print-color-adjust:exact !important; print-color-adjust:exact !important; }

            {{-- The page colour is carried by the canvas so that a section which
                 ends mid-sheet doesn't leave bare white below it. --}}
            body{ background:var(--bg); padding:0; }
            .toolbar{ display:none; }
            .sheet{ max-width:none; }
            .page,.cover,.thanks{ margin-bottom:0; border-radius:0; }
            {{-- Cover and thank-you are single full-bleed sheets. Content pages
                 are NOT stretched — the canvas colour above already fills the
                 sheet, and a min-height here would force every section that
                 flows mid-page down onto a page of its own. --}}
            .cover,.thanks{ min-height:296mm; }
            {{-- Sections that flow one after another shouldn't stack both panels'
                 padding at the seam — that dead band is enough to tip a short
                 closing section onto a page of its own. --}}
            .page{ padding-bottom:14px; }
            .page + .page{ padding-top:0; }
            .pb{ page-break-before:always; }

            {{-- Chrome's PDF export cannot blur a shadow: it paints the blur
                 radius as a solid rectangle, which comes out as black/grey blocks
                 behind the logo chip and every card. Drop the outer shadows (and
                 image filters, same rasteriser) and keep a hairline instead. The
                 accent edge on .sec-bar is an inset shadow with no blur, so it
                 renders correctly and is deliberately left alone. --}}
            .card,.item-card,.logo-chip,[style*="box-shadow"]{ box-shadow:none !important; }
            .rc-card,.rc-verdict,.rc-comment{ box-shadow:none !important; }
            .page .card,.page .item-card{ border:1px solid var(--line); }
            .cover-art,.thanks-art,.hero,.thanks-logo{ filter:none !important; }

            {{-- Brand footer pinned to the bottom of every printed page. The tfoot
                 spacer reserves the same height so page content never runs under it.
                 The cover's own inline footer is hidden here — the fixed bar already
                 sits at the same spot on page 1, so keeping both would double it up. --}}
            .rc-foot.print-footer{ display:flex; position:fixed; left:0; right:0; bottom:0; z-index:10; }
            .foot-space{ height:82px; }
            .cover .rc-foot{ display:none; }
        }
    </style>
</head>
<body @if($isAr) dir="rtl" lang="ar" @endif>
    {{-- Download, not print: the PDF is built on the server by dompdf from its own
         template (inspections/report_pdf) and arrives as a normal file download. --}}
    <div class="toolbar">
        <a class="btn" id="download-pdf"
           href="{{ route($isAr ? 'inspections.report.ar.pdf' : 'inspections.report.pdf', $inspection->report_unique_id_random) }}">⬇ Download PDF</a>
    </div>
    <div class="sheet">

        {{-- Per-area Inspection Summary notes — computed ahead of the cover because
             Quick / Fleet reports print them there, under Inspector Comment. --}}
        @php
            // Inline SVG (Lucide-style) per area — icon fonts don't embed in PDF,
            // but inline SVG renders everywhere. Returns a 20px stroke icon.
            $areaSvg = function ($name) {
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
                return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#0b8a68" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'.$inner.'</svg>';
            };

            $areaNotes = [];
            foreach (($summaryTypes ?? []) as $tid => $tname) {
                $note = $summaries[$tid] ?? null;
                if (filled($note)) {
                    $areaNotes[] = ['name' => $tname, 'note' => $note, 'svg' => $areaSvg($tname)];
                }
            }
        @endphp

        {{-- ============================== COVER ============================== --}}
        <div class="cover">
            @php
                // ---- Overall score for the hero gauge (same logic as before) ----
                $scoreF = $overallRatingVal > 0 ? $overallRatingPct : round($tally['pass'] / $tTot * 100, 1);
                $scoreLbl = $overallRatingVal > 0 ? (string) $overallRatingPct : rtrim(rtrim(number_format($scoreF, 1), '0'), '.');
                $bands = [
                    ['Poor', 0, 20, '#e0483d'], ['Fair', 20, 40, '#efb008'],
                    ['Good', 40, 60, '#f2903f'], ['Very Good', 60, 80, '#5ab84d'],
                    ['Excellent', 80, 100.01, '#2fa84f'],
                ];
                $cond = 'Poor'; $cColor = '#e0483d';
                foreach ($bands as $b) { if ($scoreF >= $b[1] && $scoreF < $b[2]) { $cond = $b[0]; $cColor = $b[3]; break; } }
                // Printed condition is the technician's verdict; the band is a fallback.
                $condColor  = $ratingColors[$overallRatingBadge] ?? $cColor;
                $condition  = $condition ?: $cond;
                // Weighted templates score from section weights (Inspection::VERDICT_BANDS),
                // whose bands aren't an even split — a 52 is "Poor" (40-64), not "Good". Use
                // the actual band colour so the gauge arc/needle and the condition pill agree
                // with the score.
                if ($useWeighted) { $cColor = $weightedVerdict['band']['color']; $condColor = $cColor; }

                // Gauge geometry (225°..-45° sweep).
                $cx = 200; $cy = 170;
                $rBand = 150; $rMinO = 133; $rMinI = 126; $rMajI = 116; $rLabel = 102; $rNeedle = 112;
                $ang = fn ($v) => deg2rad(225 - 2.7 * max(0, min(100, $v)));
                $pt  = function ($v, $rr) use ($cx, $cy, $ang) {
                    $a = $ang($v);
                    return [round($cx + $rr * cos($a), 1), round($cy - $rr * sin($a), 1)];
                };
                [$ax, $ay] = $pt(0, $rBand); [$bx, $by] = $pt(100, $rBand);
                $arc = "M {$ax} {$ay} A {$rBand} {$rBand} 0 1 1 {$bx} {$by}";
                $na = $ang($scoreF); $nperp = $na + M_PI / 2; $nw = 6.5;
                [$ntx, $nty] = $pt($scoreF, $rNeedle);
                $nblx = round($cx + $nw * cos($nperp), 1); $nbly = round($cy - $nw * sin($nperp), 1);
                $nbrx = round($cx - $nw * cos($nperp), 1); $nbry = round($cy + $nw * sin($nperp), 1);

                // Weighted gauge: arc painted as the real VERDICT_BANDS zones (each
                // contiguous from its own min to the next band's min), low→high, so the
                // needle sits in its band and the legend matches. Empty for overall-rating
                // templates, which keep the even-split arc + legend.
                $gaugeZones = [];
                $gaugeLegend = [];
                if ($useWeighted) {
                    $ascBands = array_reverse(Inspection::VERDICT_BANDS);
                    foreach ($ascBands as $bi => $b) {
                        $zEnd = isset($ascBands[$bi + 1]) ? (float) $ascBands[$bi + 1]['min'] : 100.0;
                        [$zx1, $zy1] = $pt((float) $b['min'], $rBand);
                        [$zx2, $zy2] = $pt($zEnd, $rBand);
                        $gaugeZones[]  = ['color' => $b['color'], 'd' => "M {$zx1} {$zy1} A {$rBand} {$rBand} 0 0 1 {$zx2} {$zy2}"];
                        $gaugeLegend[] = ['color' => $b['color'], 'label' => $isAr ? $b['condition_ar'] : $b['condition']];
                    }
                }
                // Needle takes the score's band colour (it sits in the inner navy area,
                // clear of the colour ring, so it stays visible).
                $needleColor = $cColor;

                // Hero vehicle image (falls back to a report photo, then the stock art).
                $coverVehImg = $inspection->vehicleImageUrl()
                    ? \App\Support\Thumbnailer::url($inspection->vehicle_image, 900)
                    : ($heroPhoto ?: asset('img/pdf_design/cover-photo.webp'));

                // Card data.
                $specMap = collect($specs)->mapWithKeys(fn ($sp) => [$sp[0] => $sp[1]]);
                // Reference No, Customer Name, Date of Inspection and Plate No are
                // shown in the meta strip above the hero vehicle image, so they are
                // left out of the Vehicle Summary card here.
                $summaryRows = [
                    ['Make',  $specMap['Make']],
                    ['Model', $specMap['Model']],
                    ['Year',  $specMap['Year']],
                    ['Region', $specMap['Region']],
                ];
                // Make, Model, Year, Region and Plate No are already shown in the Vehicle Summary card.
                $detailSpecs = array_values(array_filter($specs, fn ($sp) => ! in_array($sp[0], ['Make', 'Model', 'Year', 'Region', 'Plate No'], true)));
                // All the card data (summary rows + detail specs) laid out in even,
                // side-by-side columns: three across the full width, or two when the
                // card shares the hero band with the vehicle image (no gauge).
                // ceil(count/n) as the chunk size fills the columns left-to-right.
                $dataRows = array_merge($summaryRows, $detailSpecs);
                $dataColCount = $usesCalculated ? 3 : 2;
                $dataPer  = max(1, (int) ceil(count($dataRows) / $dataColCount));
                $dataCols = array_values(array_filter(
                    array_map(fn ($i) => array_slice($dataRows, $dataPer * $i, $dataPer), range(0, $dataColCount - 1))
                ));
                $detailTitle = ($makeHeading === 'N/A' ? 'Vehicle' : $makeHeading) . ' Details';

                $coverSummary = $val($inspection->summary) === 'N/A' ? null : $pick($inspection->summary, $inspection->summary_ar);
            @endphp

            <div class="rc">

                {{-- ---------- header ---------- --}}
                <div class="rc-head">
                    <div class="rc-head__logo">
                        <img src="{{ asset('img/pdf_design/auto-logo.svg') }}" alt="Auto Assure">
                    </div>
                    <div class="rc-head__title">
                        <h1>@if ($reportKind !== '')<span class="g">{{ $reportKind }}</span> @endif{{ $L('Inspection Report') }}</h1>
                    </div>
                </div>

                {{-- ---------- hero band: gauge + vehicle, then the info cards ---------- --}}
                {{-- The gauge is the Calculated Overall Verdict; templates with that
                     switch off score nothing, so the Vehicle Summary card moves up beside
                     the vehicle image instead (card left, image right — row-reverse). --}}
                <div class="rc-photo-meta-wrap">
                     <div class="rc-photo-meta">
                    <div class="cell"><div class="k">Reference No</div><div class="v"><bdi>{{ $val($reportNo) }}</bdi></div></div>
                    <div class="cell"><div class="k">Customer Name</div><div class="v"><bdi>{{ $val($inspection->customer_name) }}</bdi></div></div>
                    <div class="cell"><div class="k">Date of Inspection</div><div class="v"><bdi>{{ $val($inspDt) }}</bdi></div></div>
                    <div class="cell"><div class="k">Plate Number</div><div class="v"><bdi>{{ $val($inspection->plate_no) }}</bdi></div></div>
                </div>
                 </div>
                <div class="rc-top{{ $usesCalculated ? '' : ' rc-top--split' }}">
                @if ($usesCalculated)<div class="rc-hero-wrap">@endif
                <div class="rc-hero{{ $usesCalculated ? '' : ' rc-hero--nogauge' }}">
                    @if ($usesCalculated)
                    <div class="rc-hero__gauge">
                        <svg class="cover-gauge" viewBox="0 0 400 300" width="100%" role="img" aria-label="Overall rating {{ $scoreLbl }} of 100">
                            @if (! empty($gaugeZones))
                                @foreach ($gaugeZones as $z)
                                    <path d="{{ $z['d'] }}" fill="none" stroke="{{ $z['color'] }}" stroke-width="22" stroke-linecap="butt"/>
                                @endforeach
                            @else
                                <path d="{{ $arc }}" fill="none" stroke="rgba(255,255,255,.15)" stroke-width="22" stroke-linecap="round"/>
                                <path pathLength="100" d="{{ $arc }}" fill="none" stroke="{{ $cColor }}" stroke-width="22"
                                      stroke-linecap="round" stroke-dasharray="{{ $scoreF }} 100" stroke-dashoffset="0"/>
                            @endif
                            @for ($v = 0; $v <= 100; $v += 2.5)
                                @php [$mox,$moy] = $pt($v,$rMinO); [$mix,$miy] = $pt($v,$rMinI); @endphp
                                <line x1="{{ $mox }}" y1="{{ $moy }}" x2="{{ $mix }}" y2="{{ $miy }}" stroke="rgba(255,255,255,.28)" stroke-width="1.4"/>
                            @endfor
                            @for ($v = 0; $v <= 100; $v += 10)
                                @php [$Mox,$Moy] = $pt($v,$rMinO); [$Mix,$Miy] = $pt($v,$rMajI); [$lx2,$ly2] = $pt($v,$rLabel); @endphp
                                <line x1="{{ $Mox }}" y1="{{ $Moy }}" x2="{{ $Mix }}" y2="{{ $Miy }}" stroke="rgba(255,255,255,.5)" stroke-width="2.2"/>
                                <text x="{{ $lx2 }}" y="{{ $ly2 }}" font-size="12" font-weight="600" fill="#c2cede" text-anchor="middle" dominant-baseline="central" font-family="Poppins,sans-serif">{{ $v }}</text>
                            @endfor
                            <polygon points="{{ $ntx }},{{ $nty }} {{ $nblx }},{{ $nbly }} {{ $nbrx }},{{ $nbry }}" fill="{{ $needleColor }}"/>
                            <circle cx="{{ $cx }}" cy="{{ $cy }}" r="10" fill="#fff" stroke="{{ $needleColor }}" stroke-width="3"/>
                        </svg>
                        <div style="margin-top:-34px;">
                            <div class="rc-gauge-score">{{ $scoreLbl }}<span> / 100</span></div>
                            <div class="rc-gauge-pill" style="color:{{ $condColor }}; border-color:{{ $condColor }}; background:{{ $condColor }}1f;">{{ $L($condition) }}</div>
                        </div>
                    </div>
                    {{-- middle column: vehicle name/year/region + rating + recommendation --}}
                    <div class="rc-hero__meta">
                        <div class="vm-name">
                            <bdi>{{ $val($inspection->car_make) }} {{ $val($inspection->car_model) }}</bdi> 
                            <bdi>{{ $val($inspection->car_year) }}</bdi> 
                            <bdi>{{ $val($inspection->region) }}</bdi>

                        </div>
                     
                      
                        <div class="vm-sep">
                            <div class="vm-lbl">{{ $L('Overall Rating') }}</div>
                            <div class="vm-rating">
                                @if ($overallRatingVal > 0)
                                    <span style="white-space:nowrap;">@for($i = 1; $i <= 5; $i++)@php $fill = max(0, min(1, $overallRatingVal - ($i - 1))); $pct = round($fill * 100, 1); @endphp<span class="star" style="font-size:20px;line-height:1;{{ $fill >= 1 ? 'color:#f1b44c;' : ($fill <= 0 ? 'color:rgba(255,255,255,.25);' : 'background:linear-gradient(90deg,#f1b44c '.$pct.'%,rgba(255,255,255,.25) '.$pct.'%);-webkit-background-clip:text;background-clip:text;color:transparent;') }}">★</span>@endfor</span>
                                    <span class="vm-num">{{ number_format($overallRatingVal, 1) }}/5</span>
                                @else
                                    <span class="vm-num">{{ $overallCond ?? $L($condition) }}</span>
                                @endif
                            </div>
                            <div class="vm-lbl">{{ $L('Recommendation') }}</div>
                            <div class="vm-rec">{{ $recommend }}</div>
                        </div>
                    </div>
                    @endif
                    <div class="rc-hero__car">
                        <img src="{{ $coverVehImg }}" alt="Vehicle image" loading="lazy" decoding="async">
                        <span class="rc-inspected">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                            INSPECTED
                        </span>
                    </div>
                </div>
                @if ($usesCalculated)</div>@endif

                {{-- ---------- Vehicle Summary (3-column key/value card) ---------- --}}
                <div class="rc-cards">
                    <div class="rc-card">
                        <div class="rc-card__head">
                            <span class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 1 12v4c0 .6.4 1 1 1h2"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/></svg></span>
                            <span class="t">{{ $L('Vehicle Summary') }}</span>
                        </div>
                        <div class="rc-card__body">
                            {{-- One grid, filled column by column: rows are shared across the
                                 columns, so a value that wraps on one side keeps the rows level
                                 on the other. The middle column is shaded green (is-alt).
                                 Stacks into a single list on small screens. --}}
                            <div class="rc-kvgrid" style="grid-template-rows:repeat({{ $dataPer }}, auto);">
                                @foreach ($dataRows as $sp)
                                    <div class="rc-kvi{{ ($loop->iteration % $dataPer === 0 || $loop->last) ? ' is-last' : '' }}{{ $loop->index % $dataPer === 0 ? ' is-first' : '' }}{{ intdiv($loop->index, $dataPer) === 1 ? ' is-alt' : '' }}">
                                        <span class="k">{{ $L($sp[0]) }}</span><span class="v"><bdi>{{ $sp[1] }}</bdi></span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ---------- Category Scores (per-section rating, bottom of Vehicle Summary) ---------- --}}
                @php
                    // One bar per rated category (template section with a weight and a
                    // rating the technician recorded) — the same ratings printed beside
                    // each section heading in the detailed checklist.
                    $categoryScores = [];
                    foreach ($inspection->type->sections as $cSection) {
                        if (in_array($cSection->section_name, $skip, true)) continue;
                        if ($cSection->weight === null) continue;
                        $cMeta = ($sectionSummaries ?? collect())->get($cSection->id);
                        $cRating = (float) (optional($cMeta)->rating ?: 0);
                        if ($cRating <= 0) continue;
                        [, $cName] = $splitNum($pick($cSection->section_name, $cSection->section_name_ar));
                        $categoryScores[] = [
                            'name'  => $cName,
                            'pct'   => round($cRating / 5 * 100, 1),
                            'label' => rtrim(rtrim(number_format($cRating, 1), '0'), '.'),
                            // Full score green, partial amber, low red (matches the design).
                            'color' => $cRating >= 4.95 ? '#1e9e57' : ($cRating >= 2.5 ? '#e59500' : '#e0483d'),
                        ];
                    }
                @endphp
                @if (! empty($categoryScores) && ($inspection->type->show_category_scores ?? true))
                <div class="rc-cards">
                    <div class="rc-card">
                        <div class="rc-card__head">
                            <span class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="8" rx="1"/><rect x="12" y="6" width="3" height="12" rx="1"/><rect x="17" y="13" width="3" height="5" rx="1"/></svg></span>
                            <span class="t">{{ $L('Category Scores') }}</span>
                        </div>
                        <div class="rc-card__body">
                            <div class="cat-scores">
                                @foreach ($categoryScores as $cs)
                                    <div class="cat-row">
                                        <span class="cat-name">{{ $cs['name'] }}</span>
                                        <span class="cat-bar"><span class="cat-fill" style="width:{{ $cs['pct'] }}%; background:{{ $cs['color'] }};"></span></span>
                                        <span class="cat-val">{{ $cs['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
                @endif
                </div>

                {{-- Overall Rating + Recommendation now sit in the hero's middle column. --}}

                {{-- ---------- inspector comment ---------- --}}
                <div class="rc-comment">
                    <div class="rc-comment__head">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/></svg>
                        <span class="t">{{ $L('Inspector Comment') }}</span>
                    </div>
                    <div class="rc-comment__body">{{ $coverSummary ?: 'No additional inspector comments were recorded.' }}</div>
                </div>

                {{-- ---------- inspection summary (Quick / Fleet only) ---------- --}}
                {{-- Basic reports keep the per-area notes on the cover, right under the
                     comment, instead of opening a mostly empty page 2 for them. --}}
                @if ($summaryOnCover && ! empty($areaNotes))
                <div class="rc-comment">
                    <div class="rc-comment__head">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                        <span class="t">{{ $L('Inspection Summary') }}</span>
                    </div>
                    <div class="rc-comment__body" style="white-space:normal;">
                        <div class="grid2 grid3">
                            @foreach ($areaNotes as $an)
                                <div class="item-card" style="margin-bottom:0;display:flex;flex-direction:column;gap:8px;border:1px solid var(--line);box-shadow:none;">
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <span style="flex:0 0 auto; width:32px; height:32px; border-radius:9px; display:flex; align-items:center; justify-content:center; background:#e8f7f1; border:1px solid #cdeee1;">{!! $an['svg'] !!}</span>
                                        <span style="font-family:'Quicksand',sans-serif; font-weight:700; color:#1c2431; font-size:13px;">{{ $an['name'] }}</span>
                                    </div>
                                    <div style="white-space:pre-line; color:#475467; line-height:1.6; font-size:11.5px; padding-left:2px;">{{ $an['note'] }}</div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
                @endif

       

                {{-- ---------- footer bar ---------- --}}
                <div class="rc-foot">
                    <div class="tag tag--left">
                        <div>Auto Assure – Technical Inspection Services</div>
                        <div>Shop 4, Zone 91, Street 7009, Ezdan Oasis, Al Wukhair, State of Qatar</div>
                    </div>
                    <div class="tag tag--right">
                        <div>Website: www.auto-assure.com</div>
                        <div>Email: info@auto-assure.com</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Fixed footer bar — Chrome paints a position:fixed element at the same
             spot on every printed page, so this pins the brand footer to the bottom
             of all sheets. The <tfoot> spacer reserves its height so content never
             overlaps. Print-only; hidden on screen where the page isn't paginated. --}}
        <div class="rc-foot print-footer">
            <div class="tag tag--left">
                        <div>Auto Assure – Technical Inspection Services</div>
                        <div>Shop 4, Zone 91, Street 7009, Ezdan Oasis, Al Wukhair, State of Qatar</div>
                    </div>
            <div class="tag tag--right">
                        <div>Website: www.auto-assure.com</div>
                        <div>Email: info@auto-assure.com</div>
                    </div>
        </div>

        {{-- ==============================================================
             Everything between the cover and the thank-you page lives in one
             table. A <thead> is the only construct Chrome repeats on every
             printed page, so this is what puts the brand header on all sheets;
             the cover and thank-you sit outside it and stay header-free.
             ============================================================== --}}
        <table class="body-sheet">
            <thead>
                <tr><td>
                    <div class="page-header">
                        <img class="brand-logo" src="{{ asset('img/pdf_design/auto-logo.svg') }}" alt="Auto Assure">
                        <span class="doc-tag">{{ trim($reportKind.' '.$L('Inspection Report')) }}</span>
                    </div>
                </td></tr>
            </thead>
            {{-- The <tfoot> repeats on every printed page and reserves the strip of
                 space the fixed footer bar (.print-footer, below) overlays, so page
                 content never slides underneath it. --}}
            <tfoot>
                <tr><td><div class="foot-space"></div></td></tr>
            </tfoot>
            <tbody>
                <tr><td>

        {{-- ============================== SUMMARY NOTES BY AREA ============================== --}}
        {{-- Moved to the front (page 2, straight after the cover) at the client's
             request — the per-area notes now lead the report rather than trailing it.
             $areaNotes is computed above the cover. Quick / Fleet reports print it on
             the cover instead, straight under Inspector Comment. --}}
        @if (! $summaryOnCover && ! empty($areaNotes))
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L('Inspection Summary') }}</span></div>

            <div class="grid2 grid3">
                @foreach ($areaNotes as $an)
                    <div class="item-card" style="margin-bottom:0;display:flex;flex-direction:column;gap:8px;">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <span style="flex:0 0 auto; width:32px; height:32px; border-radius:9px; display:flex; align-items:center; justify-content:center; background:#e8f7f1; border:1px solid #cdeee1;">{!! $an['svg'] !!}</span>
                            <span style="font-family:'Quicksand',sans-serif; font-weight:700; color:#1c2431; font-size:13px;">{{ $an['name'] }}</span>
                        </div>
                        <div style="white-space:pre-line; color:#475467; line-height:1.6; font-size:11.5px; padding-left:2px;">{{ $an['note'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
        @endif

{{-- ============================== DAMAGE POINTS ============================== --}}
        {{-- Prints directly under the Inspection Summary (client request). The colour
             key travels with the diagrams — the dots mean nothing to a reader without
             it. Nothing renders unless a diagram has actually been saved. --}}
        @php
            // Diagram names and the palette come from Damage Setup. A diagram deleted
            // there is still printed if this inspection was marked on it — the saved
            // PNG lives under the inspection, so the record stays intact.
            $damageNames = [];
            $damageKeys = [];
            $damageSection = [];
            $inspectionTypeId = $inspection->inspection_type_id;
            $allDiagrams = \App\Models\DamageDiagram::with('sections')->ordered()->get()->keyBy('key');
            foreach (array_keys($inspection->damageImages()) as $dv) {
                $dgm = $inspection->diagramForView($dv, $allDiagrams);
                if (! $dgm) { continue; }
                // A view saved on the retired Under Body keeps its own name.
                $damageNames[$dv] = $dgm->key === $dv ? $dgm->name : Str::headline($dv);
                $damageKeys[$dv] = $inspection->damageKey($dgm, $dv);
                $damageSection[$dv] = optional($dgm->sections->firstWhere('inspection_type_id', $inspectionTypeId))->section_name;
            }

            $damageDiagrams = [];
            foreach ($inspection->damageImages() as $dv => $dPath) {
                try {
                    if ($dPath && Storage::disk('public')->exists($dPath)) {
                        $damageDiagrams[] = [
                            'label' => $damageNames[$dv] ?? Str::headline($dv),
                            'section' => $damageSection[$dv] ?? null,
                            'url' => $inspection->damageDiagramUrl($dv),
                            'key' => $damageKeys[$dv] ?? collect(),
                        ];
                    }
                } catch (\Throwable $e) { /* unreadable disk — leave it out */ }
            }
        @endphp
        @if (! empty($damageDiagrams))
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L($basicReport ? 'Paint Inspection Images' : 'Damage Points') }}</span></div>
            {{-- Diagrams are capped in height so the body and the under-body views
                 share one printed page instead of taking a page each. --}}
            <div class="card" style="break-inside:avoid;">
                @foreach ($damageDiagrams as $d)
                    <div style="margin-bottom:{{ $loop->last ? '0' : '14px' }};break-inside:avoid;">
                        <div style="font-size:12px;letter-spacing:.05em;text-transform:uppercase;color:#3b4655;font-weight:700;margin-bottom:6px;">
                            {{ $d['label'] }}@if($d['section'])<span > — {{ $d['section'] }}</span>@endif
                        </div>
                        @if ($d['key']->isNotEmpty())
                            <div style="display:flex;flex-wrap:wrap;gap:5px 14px;margin-bottom:8px;">
                                @foreach ($d['key'] as $kc)
                                    <span style="display:inline-flex;align-items:center;gap:6px;font-size:11px;color:#3b4655;">
                                        <span style="width:11px;height:11px;border-radius:50%;background:{{ $kc->colour }};border:1px solid #8a94a3;display:inline-block;"></span>
                                        <strong style="font-weight:600;">{{ $kc->label }}</strong>@if($kc->description)<span style="color:#6b7280;"> — {{ $kc->description }}</span>@endif
                                    </span>
                                @endforeach
                            </div>
                        @endif
                        <img src="{{ $d['url'] }}" alt="{{ $d['label'] }} damage diagram " style="display:block;max-width:80%;max-height:300px;width:auto;height:auto;margin:0 auto;">
                    </div>
                @endforeach
            </div>
        </div>
        @endif

{{-- ============================== DIAGNOSTIC MEDIA ============================== --}}
        {{-- Everything uploaded to Diagnostic Media on the edit screen, printed on
             every report (basic included) whenever the template has "Do you want
             to add Diagnostic Media?" switched on. Photos are drawn as a gallery;
             PDFs are shown as links — a PDF cannot be drawn into the printed page,
             so the reader opens it from the URL. Sits ahead of General Photos. --}}
        @if ($wantsDiagnostic && (! empty($diagnosticPhotos) || $diagnosticDocs->isNotEmpty()))
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L('Diagnostic Media') }}</span></div>
            @if (! empty($diagnosticPhotos))
            <div class="  photos">
                <div class="gal">
                    @foreach ($diagnosticPhotos as $p)
                        <figure>
                            <a href="{{ $p['media']->url }}" data-fancybox="diagnostic-photos" data-caption="{{ $p['caption'] }}">
                                <img src="{{ $p['media']->thumbUrl(480) }}" alt="" loading="lazy" decoding="async">
                            </a>
                            @if ($p['caption'] !== '')<figcaption>{{ $p['caption'] }}</figcaption>@endif
                        </figure>
                    @endforeach
                </div>
            </div>
            @endif
            @if ($diagnosticDocs->isNotEmpty())
            <div class="card doc-grid">
                @foreach ($diagnosticDocs as $doc)
                    <div class="doc-row">
                        <a class="doc-row__btn" @if ($doc->url) href="{{ $doc->url }}" target="_blank" rel="noopener" @endif>
                            <svg class="doc-row__ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 15h1.5a1.5 1.5 0 0 0 0-3H9v6M14 18v-6h1.5a1.5 1.5 0 0 1 1.5 1.5v3a1.5 1.5 0 0 1-1.5 1.5H14"/>
                            </svg>
                            <span class="doc-row__name">{{ $doc->label ?: ($doc->original_name ?: 'Document') }}</span>
                        </a>
                    </div>
                @endforeach
            </div>
            @endif
        </div>
        @endif

{{-- ============================== GENERAL PHOTOS ============================== --}}
        {{-- Moved to the front (right after Summary Notes by Area) at the client's
             request, so the photo gallery leads the report rather than trailing it. --}}
        @if (! empty($reportPhotos))
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L($basicReport ? 'Vehicle Photos' : 'General Photos') }}</span></div>
            <div class="  photos">
                <div class="gal gal--5">
                    @foreach ($reportPhotos as $p)
                        <figure>
                            <a href="{{ $p['media']->url }}" data-fancybox="general-photos" data-caption="{{ $p['caption'] }}">
                                <img src="{{ $p['media']->thumbUrl(480) }}" alt="" loading="lazy" decoding="async">
                            </a>
                            <figcaption>{{ $p['caption'] }}</figcaption>
                        </figure>
                    @endforeach
                </div>
            </div>
        </div>
        @endif

{{-- ============================== DAMAGE PHOTOS ============================== --}}
        {{-- Photos from the Additional Damage Photos step, right under General Photos. --}}
        @php
            $damagePhotos = $inspection->damagePhotos()->filter(function ($m) {
                try { return $m->path && Storage::disk($m->disk ?: 'public')->exists($m->path); }
                catch (\Throwable $e) { return false; }
            });
        @endphp
        @if ($damagePhotos->isNotEmpty())
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L('Damage Photos') }}</span></div>
            <div class="  photos">
                <div class="gal gal--5">
                    @foreach ($damagePhotos as $m)
                        <figure>
                            <a href="{{ $m->url }}" data-fancybox="damage-photos" data-caption="{{ $m->label }}">
                                <img src="{{ $m->thumbUrl(480) }}" alt="" loading="lazy" decoding="async">
                            </a>
                            @if (filled($m->label))<figcaption>{{ $m->label }}</figcaption>@endif
                        </figure>
                    @endforeach
                </div>
            </div>
        </div>
        @endif

        {{-- ============================== VEHICLE SUMMARY ============================== --}}
        {{-- Hidden at the client's request — the cover's Vehicle Summary card and the
             <Make> Details card beside it already carry these rows. Flip the flag to
             bring the page back. --}}
        @php $showVehicleSummaryPage = false; @endphp
        @if ($showVehicleSummaryPage)
        <div class="page">
            {{-- Vehicle summary --}}
            <div class="sec-bar"><span class="en">{{ $L('Vehicle Summary') }}</span></div>
            <div class="make-h">{{ $makeHeading }}<span class="u"></span></div>
            {{-- Client request: this page carries only the rows the cover doesn't —
                 Make, Model, Year, Plate No, Odometer, Region, Exterior Colour,
                 Gearbox, Last Service Date and Vehicle Condition are left out. --}}
            @php
                $summarySpecs = array_values(array_filter($specs, fn ($sp) => ! in_array($sp[0], ['Make', 'Model', 'Year', 'Plate No', 'Odometer', 'Region', 'Exterior Colour', 'Gearbox', 'Last Service Date', 'Vehicle Condition'], true)));
                $specCols = array_chunk($summarySpecs, (int) ceil(count($summarySpecs) / 2));
            @endphp
            <div class="grid2">
                @foreach ($specCols as $col)
                    <div class="item-card" style="min-height:auto">
                        <table class="kv">
                            @foreach ($col as $sp)
                                <tr>
                                    <td class="k">{{ $sp[0] }}</td>
                                    <td class="v">{{ $sp[1] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @endforeach
            </div>

        </div>
        @endif

        @unless ($basicReport)   {{-- EV & PHEV, technical measurements — left out of the basic report --}}
{{-- ============================== EV & PHEV (bilingual, if present) ============================== --}}
        @if ($hasEv)
        <div class="page">
            <div class="sec-bar"><span class="en">EV &amp; PHEV</span></div>
            @php $evBanner = $bannerUrl('EV and PHEV') ?: $bannerUrl('EV & PHEV Details'); @endphp
            @if ($evBanner)<img class="sec-banner" src="{{ $evBanner }}" alt="">@endif
            <div class="card">
                <table class="dt">
                    <tr>
                        <td class="lbl">Type Approval Certificate</td>
                        <td class="c">N/A {!! $ck(true) !!}</td>
                        <td class="lbl">Footprint (M2)</td>
                        <td class="c">{{ $ev('Footprint (M2)') }}</td>
                    </tr>
                    <tr>
                        <td class="lbl">Full Battery Charge Time</td>
                        <td class="c">{{ $ev('Full Battery Charge Time (Min or H)') }}</td>
                        <td class="lbl">Battery Capacity (KW/h)</td>
                        <td class="c">{{ $ev('Battery Capacity (KW/h)') }}</td>
                    </tr>
                    <tr>
                        <td class="lbl">Battery Type</td>
                        <td class="c">{{ $ev('Battery Type') }}</td>
                        <td class="lbl">Electric Consumption</td>
                        <td class="c">{{ $ev('Electric Consumption (KWh/100KM)') }}</td>
                    </tr>
                    <tr>
                        <td class="lbl">Battery Voltage (V)</td>
                        <td class="c">{{ $ev('Battery Voltage (V)') }}</td>
                        <td class="lbl">Equivalent fuel economy</td>
                        <td class="c">{{ $ev('Equivalent fuel economy (KM/L)') }}</td>
                    </tr>
                </table>
            </div>
        </div>
        @endif

        {{-- ============================== TECHNICAL MEASUREMENTS (bilingual, if present) ============================== --}}
        @if ($hasTech)
        <div class="page">
            <div class="sec-bar"><span class="en">Technical Inspection Measurements</span></div>
            @php $techBanner = $bannerUrl('Technical Inspection Measurements') ?: $bannerUrl('Technical & Emissions Tests'); @endphp
            @if ($techBanner)<img class="sec-banner" src="{{ $techBanner }}" alt="">@endif
            <div class="card">
                <table class="dt">
                    <thead>
                        <tr>
                            <th>Inspection Item</th>
                            <th>Criteria Limit</th>
                            <th>Measurement</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $techRows = [
                                ['Main Brake (Static Device)', 'Brake efficiency ≥ 45%', 'Main Brake (Static Device) — Automated brake efficiency check'],
                                ['Gaseous Pollutants (CO)', '(CO) ≤ 3.5%', 'Pollution - Gasoline Engines (CO)'],
                                ['Gaseous Pollutants (HC)', '(HC) ≤ 1200 ppm', 'Pollution - Gasoline Engines (HC)'],
                                ['Smoke Density (Diesel)', 'Reading ≤ 40%', 'Smoke Density - Diesel Engines'],
                                ['Glass Transparency', 'Transparency ≥ 70%', 'Glass Transparency'],
                                ['Noise Emissions', 'Per clause 1.19', 'Noise Emissions'],
                            ];
                        @endphp
                        @foreach ($techRows as $tr)
                            <tr>
                                <td class="lbl">{{ $tr[0] }}</td>
                                <td class="c">{{ $tr[1] }}</td>
                                <td class="c">{{ $reading($tr[2]) }}</td>
                                <td class="c">{!! $badge($techState($tr[2])) !!}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif
@endunless

{{-- ============================== DETAILED CHECKLIST — card grid per section ============================== --}}
@php
    // Only the template sections with a question the technician actually
    // answered are printed — no empty headings — and when there are none the
    // checklist page is left out altogether.
    $hasReportableStep = fn ($section) => $section->steps->contains(fn ($s) => Inspection::isReportable($answers->get($s->id)));
    $showChecklist = $inspection->type->sections->contains(
        fn ($section) => ! in_array($section->section_name, $skip, true) && $hasReportableStep($section)
    );
@endphp
@if ($showChecklist)
        <div class="page">
            @php $lastGroup = null; $shownGroupBanners = []; @endphp
            @foreach ($inspection->type->sections as $section)
                @continue(in_array($section->section_name, $skip, true))
                @continue(! $hasReportableStep($section))
                @php
                    [$sNum, $sTitle] = $splitNum($pick($section->section_name, $section->section_name_ar));
                    $steps = $section->steps;
                @endphp

                @if ($section->group_name && $section->group_name !== $lastGroup)
                    @php
                        [$gNum, $gTitle] = $splitNum($pick($section->group_name, $section->group_name_ar)); $lastGroup = $section->group_name;
                        $gBanner = in_array($section->group_name, $shownGroupBanners, true) ? null : $bannerUrl($section->group_name);
                    @endphp
                    @if ($gBanner)
                        @php $shownGroupBanners[] = $section->group_name; @endphp
                        {{-- keep group title + banner together so they never split across a page --}}
                        <div class="group-lead">
                            <div class="make-h" style="font-size:20px">{{ $gTitle }}<span class="u"></span></div>
                            <img class="sec-banner" style="margin-bottom:0" src="{{ $gBanner }}" alt="">
                        </div>
                    @else
                        <div class="make-h" style="font-size:20px;margin-top:12px">{{ $gTitle }}<span class="u"></span></div>
                    @endif
                @endif

                @php
                    // Read only for the rating — the section's summary text is not printed.
                    $secMeta = ($sectionSummaries ?? collect())->get($section->id);
                    // Only the rating the technician actually recorded on the edit
                    // screen. Deliberately NOT Inspection::sectionRating(), which
                    // falls back to a score derived from the answers — that printed
                    // stars nobody had assessed. No rating given = no stars shown.
                    // Stars also need a weight on the template's section — an
                    // unweighted section plays no part in the verdict, so no stars.
                    $secRating = $section->weight !== null ? (float) (optional($secMeta)->rating ?: 0) : 0;
                    // 4.0 prints as "4", 4.6 stays "4.6".
                    $secRatingLbl = rtrim(rtrim(number_format($secRating, 1), '0'), '.');
                @endphp
                <div class="sec-bar" style="margin-top:14px; display:flex; align-items:center; justify-content:space-between; gap:16px;">
                    <span class="en">{{ $sTitle }}</span>
                    @if ($secRating)
                        <span style="white-space:nowrap;">@for($i = 1; $i <= 5; $i++)@php $fill = max(0, min(1, $secRating - ($i - 1))); $pct = round($fill * 100, 1); @endphp<span class="star" style="{{ $fill >= 1 ? 'color:#f1b44c;' : ($fill <= 0 ? 'color:rgba(255,255,255,.3);' : 'background:linear-gradient(90deg,#f1b44c '.$pct.'%,rgba(255,255,255,.3) '.$pct.'%);-webkit-background-clip:text;background-clip:text;color:transparent;') }}">★</span>@endfor <span style="color:#cfd4dc;">{{ $secRatingLbl }}/5</span></span>
                    @endif
                </div>
                {{-- The per-section summary note is deliberately not printed: the
                     report already carries the per-area notes, and repeating a
                     line under every section heading added nothing. The recorded
                     rating above still comes from the same row. --}}
                @php $secBanner = $bannerUrl($section->section_name); @endphp
                @if ($secBanner)<img class="sec-banner" src="{{ $secBanner }}" alt="">@endif

                @php
                    // N/A (and unanswered) items are left out of the report entirely.
                    $steps = $steps->filter(fn ($s) => Inspection::isReportable($answers->get($s->id)));
                    // Show passed items first, then failed items last.
                    $stateRank = ['pass' => 0, 'na' => 1, 'fail' => 2];
                    $steps = $steps->sortBy(fn ($s) => $stateRank[$rowState($s)] ?? 1)->values();
                @endphp
                {{-- Checklist sections are laid out three cards per row. --}}
                <div class="grid2 grid3">
                    @foreach ($steps as $step)
                        @php
                            $state = $rowState($step);
                            $d = $answers->get($step->id);
                            $note = optional($d)->descriptive_answer ?: (optional($d)->remedial_suggestion ?? null);
                        @endphp
                        <div class="item-card">
                            <div class="item-head">
                                {!! $badge($state) !!}
                                <span class="item-title">{{ $pick($step->question, $step->question_ar) }}</span>
                            </div>
                            @if ($note)
                                <div class="item-note">{{ $note }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
@endif

{{-- Damage Points now print directly under the Inspection Summary (relocated above). --}}

        {{-- General Photos was relocated to the front of the report, immediately
             after Summary Notes by Area (near the top of the body table). --}}

        {{-- Summary Notes by Area was relocated to the front of the report (page 2,
             right after the cover). Its markup + $areaNotes/$areaSvg computation now
             live at the top of the body table. --}}

{{-- ============================== SIGNATURES ============================== --}}
        {{-- Printed on every report, basic (Quick / Fleet) included. --}}
        {{-- Inspector Comment now lives on the cover only (client request); the
             signatures and terms are short and share the same closing sheet. --}}
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L('Signatures') }}</span></div>
            <div class="card">
                <div class="sign">
                    {{-- Technical Manager only — the inspector no longer signs (client request). --}}
                    <div class="info">
                        <div class="eyebrow">{{ $isAr ? 'معتمد من' : 'Certified by' }}</div>
                        <div class="org">{{ $isAr ? 'أوتو اشور لخدمات الفحص الفني' : 'Auto Assure Technical Inspection Services' }}</div>
                        <p class="note">{{ $isAr ? 'تمت مراجعة هذا التقرير واعتماده من قبل المدير الفني.' : 'This report has been reviewed and approved by the Technical Manager.' }}</p>
                    </div>
                    <div class="stamp">
                        <img class="seal" src="{{ asset('img/pdf_design/company-seal.png') }}" alt="Auto Assure seal">
                    </div>
                </div>
            </div>
        </div>

{{-- ============================== TERMS & CONDITIONS ============================== --}}
        <div class="page">
            <div class="sec-bar"><span class="en">{{ $L('Terms & Conditions') }}</span></div>
            <div class="card terms">
                <div class="col">
                    
                    @if($isAr)
                    {{-- Wording from the bilingual preview (report_preview.blade.php). --}}
               <p>يعتمد هذا التقرير حصراً على المركبة التي تم تقديمها وفحصها من قبل شركة أوتو أشور (Auto Assure) وقت إجراء الفحص، ويكون سارياً فقط في تاريخ الفحص.

ويُعتبر هذا التقرير لاغياً وباطلاً في حال إجراء أي تغيير أو تعديل أو حذف أو إضافة على محتوياته.

يُعد هذا التقرير سرياً للغاية، ولا يجوز لشركة أوتو أشور أو أي من موظفيها نشره أو الإفصاح عن محتوياته أو مشاركته مع أي طرف آخر دون الحصول على موافقة مسبقة من العميل، باستثناء الحالات التي تتطلب ذلك بموجب أمر قضائي أو بناءً على طلب الجهات المختصة.

ويلتزم مالك المركبة / العميل بإتاحة المركبة لإعادة الفحص كلما طلبت شركة أوتو أشور ذلك.</p>
                    @else
                    <p>This report is based solely on the vehicle presented and inspected by Auto Assure at the time of inspection and is valid only for the date of inspection. Any alteration, modification, deletion, or addition to this report shall render it null and void. 
                        The report is strictly confidential and shall not be published, disclosed, or shared by Auto Assure or its personnel without the customer's prior approval, except as required by a court order or competent authorities. The vehicle owner/customer shall make the vehicle available for re-inspection whenever requested by Auto Assure.</p>
                    @endif
                </div>
            </div>
        </div>

                </td></tr>
            </tbody>
        </table>

    </div>
    {{-- The print/save dialog opens only when the user clicks the "Print / Save PDF"
         button in the toolbar, not automatically on load. --}}
    {{-- Fancybox init for the General Photos gallery (on-screen viewing only). --}}
    <script src="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5/dist/fancybox/fancybox.umd.js"></script>
    <script>
        // Building the PDF takes a few seconds — show that the click registered.
        (function () {
            var btn = document.getElementById('download-pdf');
            if (!btn) return;
            btn.addEventListener('click', function () {
                var label = btn.textContent;
                btn.textContent = 'Preparing PDF…';
                btn.style.pointerEvents = 'none';
                btn.style.opacity = '.7';
                setTimeout(function () { btn.textContent = label; btn.style.pointerEvents = ''; btn.style.opacity = ''; }, 8000);
            });
        })();
        window.addEventListener('load', function () {
            if (window.Fancybox) {
                Fancybox.bind('[data-fancybox="general-photos"]', {});
                Fancybox.bind('[data-fancybox="diagnostic-photos"]', {});
            }
        });
    </script>
</body>
</html>
