@php
    $assessment = $assessment ?? [];
    $templateSpec = data_get($assessment, 'template', $template ?? []);
    $templateKey = (string) data_get($templateSpec, 'template_key', 'koakademy_assessment');
    $theme = is_array(data_get($templateSpec, 'theme')) ? data_get($templateSpec, 'theme') : [];
    $docAccent = (string) ($theme['accent_color'] ?? '#1e40af');
    $docAccentDark = (string) ($theme['accent_dark'] ?? '#1e3a8a');
    $docSurface = (string) ($theme['surface'] ?? '#f3f4f6');
    $docSummaryBg = (string) ($theme['summary_bg'] ?? '#eff6ff');
    $docSummaryBorder = (string) ($theme['summary_border'] ?? '#93c5fd');
    $docPaperSize = (string) ($theme['paper_size'] ?? 'A4');
    $showLogo = (bool) ($theme['show_logo'] ?? true);
    $showSignatories = (bool) ($theme['show_signatories'] ?? true);
    $showControlNumber = (bool) ($theme['show_document_control_number'] ?? true);
    $footerNote = (string) ($theme['footer_note'] ?? '');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Assessment Form</title>
    <style>
        @page {
            size: {{ $docPaperSize }} landscape;
            margin: 8mm;
        }

        :root {
            --doc-accent: {{ $docAccent }};
            --doc-accent-dark: {{ $docAccentDark }};
            --doc-surface: {{ $docSurface }};
            --doc-summary-bg: {{ $docSummaryBg }};
            --doc-summary-border: {{ $docSummaryBorder }};
        }

        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        body {
            margin: 0;
            color: #111827;
            background: #ffffff;
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 6.8pt;
            line-height: 1.2;
        }

        .header {
            display: table;
            width: 100%;
            table-layout: fixed;
            margin-bottom: 6px;
            padding-bottom: 5px;
            border-bottom: 1.5px solid #111827;
        }

        .logo-cell,
        .header-text,
        .header-status-cell {
            display: table-cell;
            vertical-align: middle;
        }

        .logo-cell {
            width: 150px;
        }

        .header-status-cell {
            width: 150px;
            text-align: right;
        }

        .logo {
            width: 42px;
            max-height: 42px;
            object-fit: contain;
        }

        .header-text {
            text-align: center;
        }

        .school-name {
            margin: 0 0 1px;
            font-size: 11pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .school-details {
            margin: 0 0 2px;
            color: #374151;
            font-size: 6.2pt;
        }

        .document-title {
            margin: 0;
            font-size: 9pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }

        .status-badge {
            display: inline-block;
            white-space: nowrap;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 5.8pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border: 1px solid #1e40af;
        }

        .status-badge-official {
            background: #dcfce7;
            color: #166534;
            border-color: #16a34a;
        }

        .status-badge-preliminary {
            background: #fef3c7;
            color: #92400e;
            border-color: #d97706;
        }

        .ref-meta {
            margin-top: 3px;
            color: #4b5563;
            font-size: 5.6pt;
            line-height: 1.25;
        }

        .layout {
            display: table;
            width: 100%;
            table-layout: fixed;
        }

        .left-column,
        .right-column {
            display: table-cell;
            vertical-align: top;
        }

        .left-column {
            width: 69%;
            padding-right: 7px;
        }

        .right-column {
            width: 31%;
            padding-left: 7px;
            border-left: 1.5px solid #d1d5db;
        }

        .student-info,
        .fees-panel {
            border: 1px solid #d1d5db;
            border-radius: 3px;
            background: #f9fafb;
        }

        .student-info {
            margin-bottom: 6px;
            padding: 5px 7px;
            background: #f3f4f6;
            font-size: 6.5pt;
        }

        .student-info p {
            margin: 0 0 1.5px;
        }

        .student-info p:last-child {
            margin-bottom: 0;
        }

        table {
            width: 100%;
            margin-bottom: 6px;
            border-collapse: collapse;
            table-layout: fixed;
        }

        th {
            padding: 3px 4px;
            border: 1px solid var(--doc-accent-dark, #1e3a8a);
            color: #ffffff;
            background: var(--doc-accent, #1e40af);
            font-size: 6.1pt;
            font-weight: 700;
            text-align: left;
        }

        td {
            padding: 2.5px 4px;
            border: 1px solid #d1d5db;
            background: #ffffff;
            vertical-align: top;
            overflow-wrap: anywhere;
            word-break: normal;
            white-space: normal;
            font-size: 6.3pt;
        }

        .text-center {
            text-align: center;
        }

        .text-right {
            text-align: right;
        }

        .tabular {
            font-variant-numeric: tabular-nums;
        }

        .subjects-table .code-column {
            width: 14%;
        }

        .subjects-table .title-column {
            width: 38%;
        }

        .subjects-table .type-column {
            width: 11%;
        }

        .subjects-table .units-column {
            width: 9%;
        }

        .subjects-table .fee-column {
            width: 14%;
        }

        .subject-submeta {
            display: block;
            margin-top: 1px;
            color: #4b5563;
            font-size: 5.4pt;
        }

        .schedule-table {
            font-size: 5.7pt;
        }

        .schedule-table th {
            font-size: 5.8pt;
        }

        .schedule-table td {
            font-size: 5.6pt;
            padding: 2.5px 3.5px;
        }

        .schedule-table .subject-column {
            width: 20%;
        }

        .subject-code {
            display: block;
            font-weight: 700;
            color: #111827;
        }

        .subject-title {
            display: block;
            margin-top: 1px;
            color: #374151;
            line-height: 1.15;
        }

        .schedule-cell-filled {
            background: #dbeafe;
        }

        .schedule-entry {
            padding: 1.5px 0;
            border-bottom: 1px solid #bfdbfe;
        }

        .schedule-entry:last-child {
            border-bottom: 0;
        }

        .schedule-time,
        .schedule-section,
        .schedule-room {
            display: block;
            line-height: 1.15;
        }

        .schedule-time {
            font-weight: 700;
            color: #111827;
        }

        .schedule-room {
            margin-top: 1px;
            color: #1e3a8a;
            font-weight: 600;
        }

        .muted {
            color: #6b7280;
        }

        .total-row td {
            background: #e5e7eb;
            font-weight: 700;
        }

        .badge {
            display: inline-block;
            padding: 1px 4px;
            border-radius: 3px;
            font-size: 5.6pt;
            font-weight: 700;
        }

        .badge-regular {
            color: #6b7280;
        }

        .badge-modular {
            color: #6b21a8;
            background: #e9d5ff;
        }

        .badge-excluded {
            color: #9a3412;
            background: #ffedd5;
        }

        .modular-note td {
            color: #6b21a8;
            background: #faf5ff;
            font-size: 5.8pt;
            font-style: italic;
        }

        .fees-panel {
            padding: 6px;
        }

        .fees-title {
            margin: 0 0 6px;
            padding-bottom: 3px;
            border-bottom: 2px solid var(--doc-accent, #1e40af);
            font-size: 8pt;
            font-weight: 700;
            color: #111827;
        }

        .fee-box,
        .summary-box {
            margin-bottom: 5px;
            padding: 5px 6px;
            border: 1px solid #d1d5db;
            border-radius: 3px;
            background: #ffffff;
            font-size: 6.2pt;
        }

        .summary-box {
            border: 1.5px solid var(--doc-summary-border, #93c5fd);
            background: var(--doc-summary-bg, #eff6ff);
        }

        .box-title {
            margin: 0 0 3px;
            padding-bottom: 2px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 6.6pt;
            font-weight: 700;
            color: #111827;
        }

        .summary-box .box-title {
            border-bottom-color: #bfdbfe;
        }

        .kv-table {
            width: 100%;
            margin: 0;
            border-collapse: collapse;
        }

        .kv-table td {
            padding: 1px 0;
            border: 0;
            background: transparent;
            font-size: 6.1pt;
            vertical-align: top;
        }

        .kv-table td.val {
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
            width: 42%;
        }

        .kv-table tr.divider-row td {
            padding-top: 3px;
            border-top: 1px solid #d1d5db;
            font-weight: 700;
        }

        .summary-box .kv-table tr.grand-total-row td {
            padding-top: 3px;
            border-top: 1.5px solid #3b82f6;
            font-weight: 700;
            font-size: 6.5pt;
        }

        .kv-table tr.balance-row td {
            padding-top: 2px;
            color: var(--doc-accent, #1e40af);
            font-size: 7.5pt;
            font-weight: 700;
        }

        .kv-table tr.credit-row td {
            padding-top: 2px;
            color: #166534;
            font-size: 7pt;
            font-weight: 700;
        }

        .discount-text {
            color: #166534;
        }

        .modular-text {
            color: #6b21a8;
        }

        .sub-note {
            display: block;
            color: #4b5563;
            font-size: 5.3pt;
            font-weight: 400;
        }

        .required-tag {
            color: #dc2626;
            font-size: 5.4pt;
            font-weight: 600;
        }

        .payment-status-pill {
            margin-top: 4px;
            padding: 2px 5px;
            border-radius: 3px;
            text-align: center;
            font-size: 5.8pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .payment-status-paid {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
        }

        .payment-status-partial {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
        }

        .payment-status-pending {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
        }

        .signatures {
            margin-top: 7px;
            width: 100%;
            border-collapse: collapse;
        }

        .signatures td {
            border: 0;
            background: transparent;
            padding: 0 6px 8px 0;
            width: 50%;
            vertical-align: top;
        }

        .signatures td:nth-child(2n) {
            padding-right: 0;
            padding-left: 6px;
        }

        .signature-line-bar {
            height: 14px;
            border-bottom: 1px solid #111827;
            margin-bottom: 2px;
        }

        .signature-label {
            margin: 0;
            color: #374151;
            font-size: 5.6pt;
            font-weight: 600;
        }

        .signature-person {
            margin: 0;
            color: #111827;
            font-size: 5.5pt;
            font-weight: 700;
        }

        .custom-footer-note {
            margin-top: 6px;
            padding-top: 4px;
            border-top: 1px solid #d1d5db;
            color: #4b5563;
            font-size: 5.6pt;
            text-align: center;
        }

        /* Classic Academic Registrar Variant */
        body.tpl-classic_registrar .header {
            border-bottom: 3px double #17202a;
        }
        body.tpl-classic_registrar .school-name,
        body.tpl-classic_registrar .document-title {
            font-family: Georgia, "Times New Roman", serif;
            letter-spacing: 0.8px;
        }
        body.tpl-classic_registrar .student-info,
        body.tpl-classic_registrar .fees-panel,
        body.tpl-classic_registrar .fee-box,
        body.tpl-classic_registrar .summary-box {
            border-radius: 0;
            background: #ffffff;
            border-color: #94a3b8;
        }
        body.tpl-classic_registrar th {
            background: #edf0f2;
            color: #17202a;
            border-color: #94a3b8;
        }
        body.tpl-classic_registrar .schedule-cell-filled {
            background: #f1f5f9;
        }

        /* Modern Enterprise Minimal Variant */
        body.tpl-modern_minimal {
            border-top: 4px solid var(--doc-accent, #0f766e);
            padding-top: 5px;
        }
        body.tpl-modern_minimal .header {
            border-bottom: 1px solid #e2e8f0;
        }
        body.tpl-modern_minimal .student-info,
        body.tpl-modern_minimal .fees-panel,
        body.tpl-modern_minimal .fee-box {
            border-color: #e2e8f0;
            border-radius: 5px;
            background: #f8fafc;
        }
        body.tpl-modern_minimal .right-column {
            border-left: 1px solid #e2e8f0;
        }
        body.tpl-modern_minimal .schedule-cell-filled {
            background: #ecfeff;
        }

        /* Compact Official Print Variant */
        body.tpl-compact_official {
            font-size: 6.2pt;
            line-height: 1.12;
        }
        body.tpl-compact_official .header {
            margin-bottom: 4px;
            padding-bottom: 3px;
            border-bottom: 1px solid #1e293b;
        }
        body.tpl-compact_official th {
            padding: 2px 3px;
            background: #334155;
            border-color: #1e293b;
        }
        body.tpl-compact_official td {
            padding: 1.8px 3px;
        }
        body.tpl-compact_official .student-info,
        body.tpl-compact_official .fees-panel,
        body.tpl-compact_official .fee-box,
        body.tpl-compact_official .summary-box {
            border-radius: 0;
            background: #ffffff;
            border-color: #64748b;
            padding: 3.5px 5px;
        }
        body.tpl-compact_official .schedule-cell-filled {
            background: #f1f5f9;
        }
    </style>
</head>
<body class="tpl-{{ $templateKey }}">
    @php
        $subjects = collect(data_get($assessment, 'subjects', []));
        $additionalFees = collect(data_get($assessment, 'additional_fees', []));
        $tuitionData = data_get($assessment, 'tuition');
        $school = data_get($assessment, 'school', []);
        $totals = data_get($assessment, 'totals', []);
        $signatories = data_get($assessment, 'signatories', []);

        $hasSunday = (bool) data_get($assessment, 'has_sunday_schedule', false);
        $daysOfWeek = $hasSunday
            ? ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']
            : ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $dayLabels = $hasSunday
            ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
            : ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $dayColWidth = number_format(80 / count($daysOfWeek), 3);

        $currencyCode = \App\Support\Currency::normalize(
            data_get($assessment, 'currency_code')
                ?: ($currency_code ?? app(\App\Settings\SiteSettings::class)->getCurrency())
        );
        $currencySymbol = (string) (data_get($assessment, 'currency_symbol') ?: ($currency_symbol ?? \App\Support\Currency::symbol($currencyCode)));
        $currencyDecimals = \App\Support\Currency::decimals($currencyCode);
        $money = static fn ($amount): string => $currencySymbol.number_format((float) ($amount ?? 0), $currencyDecimals);
        $signedMoney = static function ($amount) use ($currencySymbol, $currencyDecimals): string {
            $val = (float) ($amount ?? 0);
            $prefix = $val < 0 ? '-'.$currencySymbol : ($val > 0 ? '+'.$currencySymbol : $currencySymbol);

            return $prefix.number_format(abs($val), $currencyDecimals);
        };

        $studentName = (string) data_get($assessment, 'student.full_name', 'N/A');
        $studentId = (string) data_get($assessment, 'student.student_id', 'N/A');
        $courseCode = (string) data_get($assessment, 'student.course_code', 'N/A');
        $courseTitle = (string) data_get($assessment, 'student.course_title', '');
        $yearLevelLabel = (string) data_get($assessment, 'student.year_level_label', '');
        $scholarship = data_get($assessment, 'student.scholarship');
        $semesterLabel = (string) data_get($assessment, 'enrollment.semester_label', $semester ?? '');
        $schoolYear = (string) data_get($assessment, 'enrollment.school_year', $school_year ?? '');
        $documentNumber = (string) data_get($assessment, 'enrollment.document_number', '');
        $isOfficial = (bool) data_get($assessment, 'enrollment.is_official', false);
        $generatedAt = (string) data_get($assessment, 'generated_at', now()->format('M d, Y h:i A'));

        $logoSrc = data_get($school, 'logo_embedded') ?: data_get($school, 'logo', asset('logo.png'));

        $modularSubjects = (int) data_get($totals, 'modular_subjects', 0);
        $modularFee = (float) data_get($totals, 'modular_fee', 0);
        $modularRate = (float) data_get($totals, 'modular_fee_per_subject', 0);
        $hasUniformModularRate = $modularSubjects > 0 && abs(round($modularSubjects * $modularRate, 2) - round($modularFee, 2)) < 0.01;

        $grossLecture = (float) data_get($totals, 'lecture', 0);
        $netLecture = (float) data_get($tuitionData, 'total_lectures', $grossLecture);
        $netLab = (float) data_get($tuitionData, 'total_laboratory', data_get($totals, 'laboratory', 0));
        $miscFee = (float) data_get($tuitionData, 'total_miscelaneous_fees', 0);
        $additionalFeesTotal = (float) data_get($assessment, 'additional_fees_total', 0);
        $adjustment = (float) data_get($tuitionData, 'assessment_adjustment', 0);
        $adjustmentNote = data_get($tuitionData, 'adjustment_note');
        $overallTuition = (float) data_get($tuitionData, 'overall_tuition', data_get($assessment, 'total_amount', 0));
        $downpayment = (float) data_get($tuitionData, 'downpayment', 0);
        $totalPaid = (float) data_get($tuitionData, 'total_paid', 0);
        $balanceDue = (float) data_get($tuitionData, 'total_balance', max(0, $overallTuition - $totalPaid));
        $credit = (float) data_get($tuitionData, 'credit', 0);
        $paymentStatus = (string) data_get($tuitionData, 'payment_status', $balanceDue <= 0 ? 'Paid' : ($totalPaid > 0 ? 'Partially Paid' : 'Pending'));

        $discountPercent = (float) data_get($tuitionData, 'discount', 0);
        $discountName = data_get($tuitionData, 'discount_name');
        $discountAmount = (float) data_get($tuitionData, 'discount_amount', 0);
        $discountScope = (string) data_get($tuitionData, 'discount_scope', 'lecture_only');
        $discountScopeLabel = $discountScope === 'lecture_and_laboratory' ? 'lecture & lab' : 'lecture only';

        $installments = collect(data_get($tuitionData, 'installments', []));
        $sigRows = array_chunk(
            $signatories !== [] ? $signatories : [
                ['role' => 'Assessed By', 'name' => ''],
                ['role' => 'Student Signature', 'name' => $studentName],
                ['role' => 'Registrar', 'name' => ''],
                ['role' => 'Cashier', 'name' => ''],
            ],
            2
        );
    @endphp

    <div class="header">
        <div class="logo-cell">
            @if ($showLogo && ! empty($logoSrc))
                <img src="{{ $logoSrc }}" alt="School Logo" class="logo">
            @endif
        </div>
        <div class="header-text">
            <h1 class="school-name">{{ data_get($school, 'name', config('app.name')) }}</h1>
            <p class="school-details">
                {{ data_get($school, 'address', '') }}
                @if(data_get($school, 'contact'))
                    @if(data_get($school, 'address')) | @endif Tel: {{ data_get($school, 'contact') }}
                @endif
                @if(data_get($school, 'email'))
                    @if(data_get($school, 'address') || data_get($school, 'contact')) | @endif Email: {{ data_get($school, 'email') }}
                @endif
            </p>
            <p class="document-title">Assessment Form</p>
        </div>
        <div class="header-status-cell">
            <span class="status-badge {{ $isOfficial ? 'status-badge-official' : 'status-badge-preliminary' }}">
                {{ $isOfficial ? 'Official Assessment' : 'Preliminary Assessment' }}
            </span>
            @if($showControlNumber && $documentNumber !== '')
                <div class="ref-meta">{{ $documentNumber }}</div>
            @endif
        </div>
    </div>

    <div class="layout">
        <div class="left-column">
            <div class="student-info">
                <p>
                    <strong>Course:</strong> {{ $courseCode }}@if($courseTitle !== '') — {{ $courseTitle }}@endif
                    @if($yearLevelLabel !== '') | <strong>Year Level:</strong> {{ $yearLevelLabel }}@endif
                </p>
                <p>
                    <strong>Full Name:</strong> {{ $studentName }} | <strong>ID:</strong> {{ $studentId }}
                    @if(! empty($scholarship)) | <strong>Scholarship:</strong> {{ $scholarship }}@endif
                </p>
                <p>
                    <strong>Semester/School Year:</strong> {{ $semesterLabel }} {{ $schoolYear }}
                    | <strong>Date Generated:</strong> {{ $generatedAt }}
                </p>
            </div>

            <table class="subjects-table">
                <thead>
                    <tr>
                        <th class="code-column">Code</th>
                        <th class="title-column">Subject Title</th>
                        <th class="type-column text-center">Type</th>
                        <th class="units-column text-center">Units</th>
                        <th class="fee-column text-right">Lec Fee</th>
                        <th class="fee-column text-right">Lab Fee</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($subjects as $subject)
                        @php
                            $lecUnits = (int) data_get($subject, 'lec_units', 0);
                            $labUnits = (int) data_get($subject, 'lab_units', 0);
                            $section = (string) data_get($subject, 'section', '');
                            $instructor = (string) data_get($subject, 'instructor', '');
                        @endphp
                        <tr>
                            <td><strong>{{ data_get($subject, 'code', 'N/A') }}</strong></td>
                            <td>
                                {{ data_get($subject, 'title', 'Unknown Subject') }}
                                @if($section !== '' || $instructor !== '')
                                    <span class="subject-submeta">
                                        @if($section !== '')Sec: {{ $section }}@endif
                                        @if($section !== '' && $instructor !== '') · @endif
                                        @if($instructor !== ''){{ $instructor }}@endif
                                    </span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if(data_get($subject, 'exclude_from_tuition'))
                                    <span class="badge badge-excluded">Excluded</span>
                                @elseif(data_get($subject, 'is_modular'))
                                    <span class="badge badge-modular">Modular</span>
                                @else
                                    <span class="badge-regular">Regular</span>
                                @endif
                            </td>
                            <td class="text-center tabular">
                                {{ data_get($subject, 'units', 0) }}
                                @if($lecUnits > 0 || $labUnits > 0)
                                    <span class="subject-submeta">({{ $lecUnits }}/{{ $labUnits }})</span>
                                @endif
                            </td>
                            <td class="text-right tabular">{{ $money(data_get($subject, 'lecture_fee', 0)) }}</td>
                            <td class="text-right tabular">{{ $money(data_get($subject, 'laboratory_fee', 0)) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total-row">
                        <td colspan="3">TOTAL ({{ $subjects->count() }} {{ $subjects->count() === 1 ? 'Subject' : 'Subjects' }})</td>
                        <td class="text-center tabular">{{ data_get($totals, 'units', 0) }}</td>
                        <td class="text-right tabular">{{ $money($grossLecture) }}</td>
                        <td class="text-right tabular">{{ $money(data_get($totals, 'laboratory', 0)) }}</td>
                    </tr>
                    @if($modularSubjects > 0)
                        <tr class="modular-note">
                            <td colspan="6">
                                @if($hasUniformModularRate)
                                    * {{ $modularSubjects }} Modular Subject(s) @ {{ $money($modularRate) }} each = {{ $money($modularFee) }}
                                @else
                                    * {{ $modularSubjects }} Modular Subject(s) = {{ $money($modularFee) }}
                                @endif
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>

            <table class="schedule-table">
                <thead>
                    <tr>
                        <th class="subject-column">Subject</th>
                        @foreach ($dayLabels as $dayLabel)
                            <th class="text-center" style="width: {{ $dayColWidth }}%;">{{ $dayLabel }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($subjects as $subject)
                        <tr>
                            <td>
                                <span class="subject-code">{{ data_get($subject, 'code', 'N/A') }}</span>
                                <span class="subject-title">{{ data_get($subject, 'title', 'Unknown Subject') }}</span>
                            </td>
                            @foreach ($daysOfWeek as $day)
                                @php
                                    $entries = collect(data_get($subject, "schedule.{$day}", []));
                                @endphp
                                <td class="{{ $entries->isNotEmpty() ? 'schedule-cell-filled' : 'text-center muted' }}">
                                    @forelse ($entries as $entry)
                                        @php
                                            $location = data_get($entry, 'location')
                                                ?: (data_get($entry, 'is_online')
                                                    ? data_get($entry, 'room', 'Online')
                                                    : 'Room: '.data_get($entry, 'room', 'TBA'));
                                        @endphp
                                        <div class="schedule-entry">
                                            <span class="schedule-time">{{ data_get($entry, 'time', 'TBA') }}</span>
                                            @if(data_get($entry, 'section'))
                                                <span class="schedule-section">Sec: {{ data_get($entry, 'section') }}</span>
                                            @endif
                                            <span class="schedule-room">{{ $location }}</span>
                                        </div>
                                    @empty
                                        -
                                    @endforelse
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="right-column">
            <div class="fees-panel">
                <h2 class="fees-title">Breakdown of Fees</h2>

                <div class="fee-box">
                    <p class="box-title">Tuition Fee Details</p>
                    <table class="kv-table">
                        <tr>
                            <td>Sub-Total (Tuition)</td>
                            <td class="val">{{ $money($grossLecture) }}</td>
                        </tr>
                        <tr class="{{ $discountPercent > 0 ? 'discount-text' : '' }}">
                            <td>
                                Discount ({{ rtrim(rtrim(number_format($discountPercent, 2), '0'), '.') }}%)
                                <span class="sub-note">
                                    @if(! empty($discountName)){{ $discountName }} · @endif{{ $discountScopeLabel }}
                                </span>
                            </td>
                            <td class="val">{{ $discountAmount > 0 ? '-'.$money($discountAmount) : $money(0) }}</td>
                        </tr>
                        <tr class="divider-row">
                            <td>Total Tuition</td>
                            <td class="val">{{ $money($netLecture) }}</td>
                        </tr>
                    </table>
                </div>

                <div class="fee-box">
                    <p class="box-title">Additional Fees</p>
                    <table class="kv-table">
                        <tr>
                            <td>Laboratory Fee</td>
                            <td class="val">{{ $money($netLab) }}</td>
                        </tr>
                        <tr>
                            <td>Miscellaneous Fee</td>
                            <td class="val">{{ $money($miscFee) }}</td>
                        </tr>
                        @if($modularSubjects > 0)
                            <tr class="modular-text">
                                <td>
                                    @if($hasUniformModularRate)
                                        Modular Fee ({{ $modularSubjects }} × {{ $money($modularRate) }})
                                    @else
                                        Modular Fee ({{ $modularSubjects }} {{ $modularSubjects === 1 ? 'subject' : 'subjects' }})
                                    @endif
                                </td>
                                <td class="val">{{ $money($modularFee) }}</td>
                            </tr>
                        @endif
                        @foreach($additionalFees as $fee)
                            <tr>
                                <td>
                                    {{ data_get($fee, 'name', 'Additional Fee') }}
                                    @if(data_get($fee, 'is_required'))
                                        <span class="required-tag">(Required)</span>
                                    @endif
                                </td>
                                <td class="val">{{ $money(data_get($fee, 'amount', 0)) }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>

                <div class="summary-box">
                    <p class="box-title">Payment Summary</p>
                    <table class="kv-table">
                        <tr>
                            <td>Tuition Fee</td>
                            <td class="val">{{ $money($netLecture) }}</td>
                        </tr>
                        <tr>
                            <td>Laboratory Fee</td>
                            <td class="val">{{ $money($netLab) }}</td>
                        </tr>
                        <tr>
                            <td>Miscellaneous Fee</td>
                            <td class="val">{{ $money($miscFee) }}</td>
                        </tr>
                        @if($modularFee > 0)
                            <tr class="modular-text">
                                <td>Modular Fee ({{ $modularSubjects }})</td>
                                <td class="val">{{ $money($modularFee) }}</td>
                            </tr>
                        @endif
                        @if($additionalFeesTotal > 0)
                            <tr>
                                <td>Additional Fees</td>
                                <td class="val">{{ $money($additionalFeesTotal) }}</td>
                            </tr>
                        @endif
                        @if(abs($adjustment) > 0.00001)
                            <tr>
                                <td>
                                    Finance Adjustment
                                    @if(! empty($adjustmentNote))
                                        <span class="sub-note">{{ $adjustmentNote }}</span>
                                    @endif
                                </td>
                                <td class="val">{{ $signedMoney($adjustment) }}</td>
                            </tr>
                        @endif
                        <tr class="grand-total-row">
                            <td>Total Amount</td>
                            <td class="val">{{ $money($overallTuition) }}</td>
                        </tr>
                        <tr>
                            <td>Downpayment</td>
                            <td class="val">{{ $money($downpayment) }}</td>
                        </tr>
                        @if($totalPaid > 0 && abs($totalPaid - $downpayment) > 0.009)
                            <tr>
                                <td>Total Payments Posted</td>
                                <td class="val">{{ $money($totalPaid) }}</td>
                            </tr>
                        @endif
                        <tr class="balance-row">
                            <td>Balance</td>
                            <td class="val">{{ $money($balanceDue) }}</td>
                        </tr>
                        @if($credit > 0.009)
                            <tr class="credit-row">
                                <td>Credit Balance</td>
                                <td class="val">{{ $money($credit) }}</td>
                            </tr>
                        @endif
                    </table>

                    @php
                        $pillClass = $balanceDue <= 0.009
                            ? 'payment-status-paid'
                            : ($totalPaid > 0 ? 'payment-status-partial' : 'payment-status-pending');
                    @endphp
                    <div class="payment-status-pill {{ $pillClass }}">
                        {{ $paymentStatus }}
                    </div>
                </div>

                @if($installments->isNotEmpty())
                    <div class="fee-box">
                        <p class="box-title">Payment Schedule</p>
                        <table class="kv-table">
                            @foreach($installments as $installment)
                                <tr>
                                    <td>
                                        {{ data_get($installment, 'term', 'Installment') }}
                                        ({{ rtrim(rtrim(number_format((float) data_get($installment, 'percentage', 0), 2), '0'), '.') }}%)
                                    </td>
                                    <td class="val">{{ $money(data_get($installment, 'amount', 0)) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @endif

                @if($showSignatories)
                    <table class="signatures">
                        @foreach($sigRows as $pair)
                            <tr>
                                @foreach($pair as $sig)
                                    <td>
                                        <div class="signature-line-bar"></div>
                                        @if(! empty(data_get($sig, 'name')))
                                            <p class="signature-person">{{ data_get($sig, 'name') }}</p>
                                        @endif
                                        <p class="signature-label">{{ data_get($sig, 'role', '') }}</p>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                @endif
            </div>
        </div>
    </div>
    @if($footerNote !== '')
        <div class="custom-footer-note">{{ $footerNote }}</div>
    @endif
</body>
</html>
