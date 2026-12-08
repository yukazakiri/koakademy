@php
    $template = (string) ($data['template'] ?? '');
    $templateConfig = is_array($data['template_config'] ?? null) ? $data['template_config'] : [];
    $templateKey = (string) data_get($templateConfig, 'template_key', 'koakademy_assessment');
    $theme = is_array(data_get($templateConfig, 'theme')) ? data_get($templateConfig, 'theme') : [];

    $docAccent = (string) ($theme['accent_color'] ?? '#1e40af');
    $docAccentDark = (string) ($theme['accent_dark'] ?? '#1e3a8a');
    $docSurface = (string) ($theme['surface'] ?? '#f3f4f6');
    $docSummaryBg = (string) ($theme['summary_bg'] ?? '#eff6ff');
    $docSummaryBorder = (string) ($theme['summary_border'] ?? '#93c5fd');
    $docPaperSize = (string) ($theme['paper_size'] ?? 'A4');
    $showLogo = (bool) ($theme['show_logo'] ?? true);
    $showQr = (bool) ($theme['show_qr_verification'] ?? true);
    $showSignatories = (bool) ($theme['show_signatories'] ?? true);
    $showControlNumber = (bool) ($theme['show_document_control_number'] ?? true);
    $footerNote = (string) ($theme['footer_note'] ?? '');
    $sigConfig = is_array($theme['signatories'] ?? null) ? $theme['signatories'] : [];
    $registrarLabel = (string) ($sigConfig['registrar_label'] ?? 'Registrar');
    $registrarName = (string) ($sigConfig['registrar_name'] ?? '');

    $school = $data['school'] ?? [];
    $student = $data['student'] ?? [];
    $enrollment = $data['enrollment'] ?? [];
    $variant = (string) ($data['variant'] ?? 'full_certificate');
    $grades = data_get($data, 'grades.subjects', []);
    $subjects = is_array($enrollment['subjects'] ?? null) ? $enrollment['subjects'] : [];
    $logoSrc = $school['logo_embedded'] ?? $school['logo'] ?? '';
    $documentNumber = (string) data_get($data, 'verification.document_number', '');

    $formatTitles = [
        'full_certificate' => 'Full Enrollment Certificate',
        'verification_letter' => 'Enrollment Verification Letter',
        'units_certificate' => 'Enrollment & Units Certificate',
        'student_copy' => 'Student Copy',
        'adviser_copy' => 'Adviser Review Copy',
        'receipt_copy' => 'Registration Receipt Copy',
        'official_record' => 'Official Grade Record',
        'transcript_style' => 'Transcript-Style Record',
        'grade_slip' => 'Student Grade Slip',
    ];
    $formatTitle = $formatTitles[$variant] ?? 'Official Registrar Document';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $data['title'] ?? 'Registrar Document' }}</title>
    <style>
        @page { size: {{ $docPaperSize }} portrait; margin: 14mm 12mm; }
        :root {
            --doc-accent: {{ $docAccent }};
            --doc-accent-dark: {{ $docAccentDark }};
            --doc-surface: {{ $docSurface }};
            --doc-summary-bg: {{ $docSummaryBg }};
            --doc-summary-border: {{ $docSummaryBorder }};
        }
        * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body {
            margin: 0;
            color: #111827;
            background: #ffffff;
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 9pt;
            line-height: 1.4;
        }
        .document { max-width: 186mm; margin: 0 auto; }

        /* Default: KoAkademy Assessment Classic 3-column masthead */
        .masthead {
            display: table;
            width: 100%;
            table-layout: fixed;
            padding-bottom: 8px;
            margin-bottom: 12px;
            border-bottom: 1.5px solid #111827;
        }
        .masthead-logo,
        .masthead-center,
        .masthead-status {
            display: table-cell;
            vertical-align: middle;
        }
        .masthead-logo { width: 110px; }
        .masthead-center { text-align: center; }
        .masthead-status { width: 145px; text-align: right; }
        .logo { width: 48px; max-height: 48px; object-fit: contain; }
        .school-name {
            margin: 0 0 2px;
            font-size: 12.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #111827;
        }
        .school-meta { margin: 0 0 3px; color: #374151; font-size: 7.4pt; }
        .doc-title {
            margin: 0;
            font-size: 10.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--doc-accent, #1e40af);
        }
        .doc-subtitle { margin: 2px 0 0; color: #4b5563; font-size: 7.5pt; }
        .status-badge {
            display: inline-block;
            white-space: nowrap;
            padding: 2.5px 7px;
            border-radius: 3px;
            font-size: 6.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            background: #dcfce7;
            color: #166534;
            border: 1px solid #16a34a;
        }
        .ref-meta {
            margin-top: 3px;
            color: #4b5563;
            font-size: 6.8pt;
            font-family: monospace;
        }

        .period {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            background: var(--doc-surface, #f3f4f6);
            border: 1px solid #d1d5db;
            border-radius: 3px;
            margin: 10px 0;
            padding: 6px 10px;
            font-size: 8.2pt;
        }
        .student-card {
            border: 1px solid #d1d5db;
            border-radius: 3px;
            background: #f9fafb;
            padding: 9px 11px;
            margin-bottom: 13px;
        }
        .student-grid {
            display: grid;
            grid-template-columns: 1.5fr 1fr 1fr;
            gap: 7px 14px;
        }
        .field-label {
            display: block;
            color: #4b5563;
            font-size: 6.8pt;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .field-value { display: block; font-size: 8.8pt; font-weight: 600; color: #111827; }

        .statement { margin: 12px 0; text-align: justify; font-size: 8.8pt; color: #1f2937; }
        .verification-statement {
            border: 1.5px solid var(--doc-summary-border, #93c5fd);
            background: var(--doc-summary-bg, #eff6ff);
            border-radius: 4px;
            margin: 18px 0;
            padding: 16px 14px;
            font-size: 9.8pt;
            text-align: justify;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin: 10px 0 12px;
            font-size: 8.2pt;
        }
        th {
            background: var(--doc-accent, #1e40af);
            color: #ffffff;
            border: 1px solid var(--doc-accent-dark, #1e3a8a);
            padding: 5.5px 6px;
            text-align: left;
            font-size: 7.4pt;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        td {
            border: 1px solid #d1d5db;
            padding: 5px 6px;
            vertical-align: top;
            background: #ffffff;
        }
        tr:nth-child(even) td { background: #f9fafb; }
        .number { text-align: right; font-variant-numeric: tabular-nums; }
        .summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: var(--doc-summary-bg, #eff6ff);
            border: 1.5px solid var(--doc-summary-border, #93c5fd);
            border-radius: 3px;
            padding: 6px 10px;
            font-weight: 700;
            font-size: 8.8pt;
            color: var(--doc-accent, #1e40af);
            font-variant-numeric: tabular-nums;
        }
        .purpose {
            margin: 12px 0;
            padding: 7px 10px;
            border: 1px solid #d1d5db;
            border-left: 3px solid var(--doc-accent, #1e40af);
            border-radius: 3px;
            background: #f9fafb;
            font-size: 8.4pt;
        }
        .signature-row {
            display: flex;
            justify-content: space-between;
            gap: 32px;
            margin-top: 34px;
        }
        .signature {
            width: 44%;
            border-top: 1px solid #111827;
            padding-top: 4px;
            text-align: center;
            font-size: 8.4pt;
            font-weight: 700;
            color: #111827;
        }
        .signature small { display: block; color: #4b5563; font-weight: 400; font-size: 7.4pt; }
        .adviser-signatures { margin-top: 24px; }
        .adviser-signatures .signature { width: 30%; }
        .qr-card {
            margin-top: 14px;
            padding: 8px 11px;
            border: 1px solid #d1d5db;
            border-radius: 4px;
            background: #f9fafb;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            font-size: 7.5pt;
            color: #374151;
        }
        .qr-card-title { font-weight: 700; color: #111827; margin-bottom: 2px; }
        .qr-img { width: 58px; height: 58px; flex-shrink: 0; }
        .footer {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            border-top: 1px solid #d1d5db;
            margin-top: 16px;
            padding-top: 6px;
            color: #6b7280;
            font-size: 7pt;
        }
        .footer-note { margin-top: 6px; color: #4b5563; font-size: 7.2pt; text-align: center; }
        .empty { margin: 16px 0; border: 1px dashed #9ca3af; padding: 18px; color: #6b7280; text-align: center; }

        /* Classic Academic Registrar Variant */
        body.tpl-classic_registrar .masthead {
            border-bottom: 3px double #17202a;
        }
        body.tpl-classic_registrar .school-name,
        body.tpl-classic_registrar .doc-title {
            font-family: Georgia, "Times New Roman", serif;
            color: #17202a;
        }
        body.tpl-classic_registrar .period,
        body.tpl-classic_registrar .student-card,
        body.tpl-classic_registrar .summary,
        body.tpl-classic_registrar .purpose,
        body.tpl-classic_registrar .qr-card {
            border-radius: 0;
            background: #ffffff;
            border-color: #94a3b8;
        }
        body.tpl-classic_registrar th {
            background: #edf0f2;
            color: #17202a;
            border-color: #94a3b8;
        }
        body.tpl-classic_registrar .summary { color: #17202a; border-top: 2px solid #17202a; }

        /* Modern Enterprise Minimal Variant */
        body.tpl-modern_minimal {
            border-top: 4px solid var(--doc-accent, #0f766e);
            padding-top: 8px;
        }
        body.tpl-modern_minimal .masthead { border-bottom: 1px solid #e2e8f0; }
        body.tpl-modern_minimal .period,
        body.tpl-modern_minimal .student-card,
        body.tpl-modern_minimal .qr-card {
            border-color: #e2e8f0;
            border-radius: 6px;
            background: #f8fafc;
        }
        body.tpl-modern_minimal td { border-color: #e2e8f0; }

        /* Compact Official Print Variant */
        body.tpl-compact_official { font-size: 8pt; line-height: 1.25; }
        body.tpl-compact_official .masthead { padding-bottom: 5px; margin-bottom: 8px; border-bottom: 1px solid #1e293b; }
        body.tpl-compact_official .student-card,
        body.tpl-compact_official .period,
        body.tpl-compact_official .summary,
        body.tpl-compact_official .qr-card {
            border-radius: 0;
            background: #ffffff;
            border-color: #64748b;
            padding: 5px 8px;
        }
        body.tpl-compact_official th {
            background: #334155;
            border-color: #1e293b;
            padding: 3.5px 5px;
        }
        body.tpl-compact_official td { padding: 3.5px 5px; }
        body.tpl-compact_official .signature-row { margin-top: 20px; }
    </style>
</head>
<body class="tpl-{{ $templateKey }}">
<main class="document format-{{ $variant }}">
    <header class="masthead">
        <div class="masthead-logo">
            @if ($showLogo && ! empty($logoSrc))
                <img src="{{ $logoSrc }}" alt="School logo" class="logo">
            @endif
        </div>
        <div class="masthead-center">
            <h2 class="school-name">{{ $school['name'] ?? config('app.name', 'School Registrar') }}</h2>
            <p class="school-meta">
                {{ $school['address'] ?? '' }}
                @if (! empty($school['contact']))
                    @if (! empty($school['address'])) | @endif Tel: {{ $school['contact'] }}
                @endif
                @if (! empty($school['email']))
                    @if (! empty($school['address']) || ! empty($school['contact'])) | @endif Email: {{ $school['email'] }}
                @endif
            </p>
            <div class="doc-title">{{ $data['title'] ?? 'Registrar Document' }}</div>
            <div class="doc-subtitle">{{ $formatTitle }}</div>
        </div>
        <div class="masthead-status">
            <span class="status-badge">{{ $enrollment['status'] ?? 'Official Copy' }}</span>
            @if ($showControlNumber && $documentNumber !== '')
                <div class="ref-meta">{{ $documentNumber }}</div>
            @endif
        </div>
    </header>

    <div class="period">
        <span><strong>School Year:</strong> {{ $enrollment['school_year'] ?? '—' }}</span>
        <span><strong>Academic Period:</strong> {{ $enrollment['semester_label'] ?? '—' }}</span>
        <span><strong>Date Issued:</strong> {{ $data['generated_at'] ?? '' }}</span>
    </div>

    <section class="student-card">
        <div class="student-grid">
            <div><span class="field-label">Student Name</span><span class="field-value">{{ $student['full_name'] ?? '—' }}</span></div>
            <div><span class="field-label">Student Number</span><span class="field-value">{{ $student['student_number'] ?? '—' }}</span></div>
            <div><span class="field-label">Year Level</span><span class="field-value">{{ ! empty($student['year_level']) ? 'Year '.$student['year_level'] : '—' }}</span></div>
            <div><span class="field-label">Program</span><span class="field-value">{{ $student['course_code'] ?? '—' }}</span></div>
            <div><span class="field-label">Department</span><span class="field-value">{{ $student['department'] ?? '—' }}</span></div>
            <div><span class="field-label">Enrollment Status</span><span class="field-value">{{ $enrollment['status'] ?? '—' }}</span></div>
        </div>
    </section>

    @if ($template === 'certificate_of_enrollment')
        @if ($variant === 'verification_letter')
            <div class="verification-statement">
                This letter certifies that <strong>{{ $student['full_name'] ?? 'the student' }}</strong>, student number <strong>{{ $student['student_number'] ?? '—' }}</strong>,
                is officially enrolled in the <strong>{{ $student['course_code'] ?? '—' }}</strong> program for the {{ strtolower($enrollment['semester_label'] ?? 'current academic period') }} of
                School Year <strong>{{ $enrollment['school_year'] ?? '—' }}</strong>. The student's enrollment status is recorded as <strong>{{ $enrollment['status'] ?? '—' }}</strong>.
            </div>
        @else
            <p class="statement">This is to certify that <strong>{{ $student['full_name'] ?? 'the student' }}</strong>, student number <strong>{{ $student['student_number'] ?? '—' }}</strong>, is officially enrolled in the <strong>{{ $student['course_code'] ?? '—' }}</strong> program for the {{ strtolower($enrollment['semester_label'] ?? 'current academic period') }} of School Year <strong>{{ $enrollment['school_year'] ?? '—' }}</strong>.</p>
        @endif
        @if (! empty($data['purpose']))
            <div class="purpose"><strong>Issued for:</strong> {{ $data['purpose'] }}</div>
        @endif
        @if ($variant !== 'verification_letter')
            @if (count($subjects) > 0)
                <table>
                    <thead>
                    <tr>
                        <th style="width: 7%;">No.</th><th style="width: 16%;">Code</th><th>Descriptive Title</th>
                        @if ($variant === 'full_certificate') <th style="width: 16%;">Section</th> @endif
                        <th class="number" style="width: 10%;">Units</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($subjects as $index => $subject)
                        <tr>
                            <td>{{ $index + 1 }}</td><td><strong>{{ $subject['code'] }}</strong></td><td>{{ $subject['title'] }}</td>
                            @if ($variant === 'full_certificate') <td>{{ $subject['section'] }}</td> @endif
                            <td class="number">{{ $subject['units'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <div class="summary"><span>Total Enrolled Units</span><span>{{ $enrollment['total_units'] ?? 0 }}</span></div>
            @else
                <div class="empty">No registered subjects were found for this academic period.</div>
            @endif
        @endif
        <p class="statement">Issued upon the request of the student for whatever lawful purpose this certification may serve.</p>
    @elseif ($template === 'registration_form')
        <p class="statement">The following subjects constitute the student's registration for the academic period shown above.</p>
        @if (count($subjects) > 0)
            <table>
                <thead>
                <tr>
                    <th style="width: 6%;">No.</th><th style="width: 15%;">Code</th><th>Descriptive Title</th><th style="width: 14%;">Section</th>
                    @if ($variant !== 'receipt_copy') <th style="width: 24%;">Schedule</th> @endif
                    <th class="number" style="width: 9%;">Units</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($subjects as $index => $subject)
                    <tr>
                        <td>{{ $index + 1 }}</td><td><strong>{{ $subject['code'] }}</strong></td><td>{{ $subject['title'] }}</td><td>{{ $subject['section'] }}</td>
                        @if ($variant !== 'receipt_copy') <td>{{ $subject['schedule'] }}</td> @endif
                        <td class="number">{{ $subject['units'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <div class="summary"><span>Total Registered Units</span><span>{{ $enrollment['total_units'] ?? 0 }}</span></div>
        @else
            <div class="empty">No registered subjects were found for this academic period.</div>
        @endif
        @if ($showSignatories && $variant === 'adviser_copy')
            <div class="signature-row adviser-signatures">
                <div class="signature">Adviser<small>Reviewed and approved</small></div>
                <div class="signature">{{ $student['full_name'] ?? 'Student' }}<small>Confirmed registration</small></div>
                <div class="signature">{{ $registrarName !== '' ? $registrarName : $registrarLabel }}<small>{{ $registrarLabel }} · Validated</small></div>
            </div>
        @endif
    @elseif ($template === 'grade_report')
        <p class="statement">This report reflects the grades currently recorded for the student in the selected academic period.</p>
        @if (count($grades) > 0)
            <table>
                <thead>
                @if ($variant === 'transcript_style')
                    <tr><th>Code</th><th>Descriptive Title</th><th class="number">Units</th><th class="number">Average</th><th>Status</th></tr>
                @elseif ($variant === 'grade_slip')
                    <tr><th>Code</th><th>Descriptive Title</th><th class="number">Average</th></tr>
                @else
                    <tr><th>Code</th><th>Descriptive Title</th><th class="number">Units</th><th class="number">Prelim</th><th class="number">Midterm</th><th class="number">Finals</th><th class="number">Average</th><th>Status</th></tr>
                @endif
                </thead>
                <tbody>
                @foreach ($grades as $grade)
                    @if ($variant === 'transcript_style')
                        <tr><td><strong>{{ $grade['code'] }}</strong></td><td>{{ $grade['title'] }}</td><td class="number">{{ $grade['units'] }}</td><td class="number">{{ $grade['average'] ?? '—' }}</td><td>{{ $grade['status'] }}</td></tr>
                    @elseif ($variant === 'grade_slip')
                        <tr><td><strong>{{ $grade['code'] }}</strong></td><td>{{ $grade['title'] }}</td><td class="number">{{ $grade['average'] ?? '—' }}</td></tr>
                    @else
                        <tr><td><strong>{{ $grade['code'] }}</strong></td><td>{{ $grade['title'] }}</td><td class="number">{{ $grade['units'] }}</td><td class="number">{{ $grade['prelim'] ?? '—' }}</td><td class="number">{{ $grade['midterm'] ?? '—' }}</td><td class="number">{{ $grade['finals'] ?? '—' }}</td><td class="number">{{ $grade['average'] ?? '—' }}</td><td>{{ $grade['status'] }}</td></tr>
                    @endif
                @endforeach
                </tbody>
            </table>
            <div class="summary"><span>Term Weighted Average (GWA)</span><span>{{ $data['grades']['term_average'] ?? '—' }}</span></div>
        @else
            <div class="empty">No grade records were found for this academic period.</div>
        @endif
    @endif

    @if ($showSignatories)
        <div class="signature-row">
            <div class="signature">{{ $data['generated_by'] ?? 'Registrar' }}<small>Prepared By</small></div>
            <div class="signature">{{ $registrarName !== '' ? $registrarName : $registrarLabel }}<small>{{ $registrarLabel }} · Authorized Signature</small></div>
        </div>
    @endif

    @if ($showQr && ! empty($data['verification']['document_number']))
        <div class="qr-card">
            <div>
                <div class="qr-card-title">Official Verification · {{ $data['verification']['document_number'] }}</div>
                <div>Verify authenticity online: {{ $data['verification']['verification_url'] ?? '' }}</div>
                @if (! empty($data['verification']['verification_code']))
                    <div style="color: #6b7280;">Verification Code: {{ $data['verification']['verification_code'] }}</div>
                @endif
            </div>
            @if (! empty($data['verification']['qr_code']))
                <img src="{{ $data['verification']['qr_code'] }}" alt="Verification QR" class="qr-img" />
            @endif
        </div>
    @endif

    @if ($footerNote !== '')
        <div class="footer-note">{{ $footerNote }}</div>
    @endif

    <footer class="footer">
        <span>Generated {{ $data['generated_at'] ?? '' }}</span>
        <span>{{ $formatTitle }}</span>
    </footer>
</main>
</body>
</html>
