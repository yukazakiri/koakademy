@php
    $templateSpec = is_array($financialDocument['template'] ?? null) ? $financialDocument['template'] : [];
    $templateKey = (string) data_get($templateSpec, 'template_key', 'koakademy_assessment');
    $theme = is_array(data_get($templateSpec, 'theme')) ? data_get($templateSpec, 'theme') : [];

    $docAccent = (string) ($theme['accent_color'] ?? '#1e40af');
    $docAccentDark = (string) ($theme['accent_dark'] ?? '#1e3a8a');
    $docSurface = (string) ($theme['surface'] ?? '#f3f4f6');
    $docSummaryBg = (string) ($theme['summary_bg'] ?? '#eff6ff');
    $docSummaryBorder = (string) ($theme['summary_border'] ?? '#93c5fd');
    $docPaperSize = (string) ($theme['paper_size'] ?? 'A4');
    $showLogo = (bool) ($theme['show_logo'] ?? true);
    $showQr = (bool) ($theme['show_qr_verification'] ?? true);
    $showControlNumber = (bool) ($theme['show_document_control_number'] ?? true);
    $footerNote = (string) ($theme['footer_note'] ?? '');

    $formatter = new NumberFormatter($financialDocument['currency'] === 'USD' ? 'en_US' : 'en_PH', NumberFormatter::CURRENCY);
    $currency = fn (float $amount): string => $formatter->formatCurrency($amount, $financialDocument['currency']);
    $logoSrc = $financialDocument['institution']['logo'] ?? '';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $financialDocument['document']['label'] }} {{ $financialDocument['document']['number'] }}</title>
    <style>
        @page { size: {{ $docPaperSize }} portrait; margin: 14mm; }
        :root {
            --doc-accent: {{ $docAccent }};
            --doc-accent-dark: {{ $docAccentDark }};
            --doc-surface: {{ $docSurface }};
            --doc-summary-bg: {{ $docSummaryBg }};
            --doc-summary-border: {{ $docSummaryBorder }};
        }
        * { box-sizing: border-box; }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; color: #111827; font-family: DejaVu Sans, Arial, sans-serif; font-size: 10.5px; line-height: 1.45; }
        .document { border: 1px solid #d1d5db; border-radius: 4px; overflow: hidden; }
        .header, .section, .footer { padding: 16px 22px; }
        .header { border-bottom: 2px solid #111827; background: #ffffff; }
        .section { border-bottom: 1px solid #e5e7eb; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .brand-wrap { display: flex; align-items: center; gap: 10px; }
        .logo { width: 42px; max-height: 42px; object-fit: contain; }
        .brand { font-size: 16px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; color: #111827; }
        .muted { color: #4b5563; font-size: 9.5px; }
        .title-cell { text-align: right; }
        .title { text-align: right; font-size: 17px; font-weight: 700; letter-spacing: .05em; color: var(--doc-accent, #1e40af); }
        .number { margin-top: 2px; text-align: right; font-family: monospace; font-size: 10px; color: #374151; }
        .meta-panel { background: var(--doc-surface, #f3f4f6); border: 1px solid #d1d5db; border-radius: 3px; padding: 10px 12px; }
        .label { margin-bottom: 3px; color: #4b5563; font-size: 8.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
        .value { font-size: 11.5px; font-weight: 600; color: #111827; }
        .meta td { width: 33.333%; padding-right: 14px; }
        .items th { padding: 7px 10px; background: var(--doc-accent, #1e40af); color: #ffffff; border: 1px solid var(--doc-accent-dark, #1e3a8a); font-size: 9px; text-align: left; text-transform: uppercase; }
        .items td { padding: 8px 10px; border: 1px solid #d1d5db; }
        .amount { text-align: right !important; font-variant-numeric: tabular-nums; }
        .summary { margin-left: auto; margin-top: 12px; width: 52%; }
        .summary td { padding: 6px 8px; }
        .summary tr:last-child td { padding: 8px; background: var(--doc-summary-bg, #eff6ff); border: 1.5px solid var(--doc-summary-border, #93c5fd); font-size: 13px; font-weight: 700; color: var(--doc-accent, #1e40af); }
        .verification td:first-child { width: 78px; }
        .qr { width: 66px; height: 66px; }
        .footer { color: #6b7280; font-size: 9px; background: #f9fafb; }

        /* Classic Academic Registrar */
        body.tpl-classic_registrar .document { border-radius: 0; border-color: #94a3b8; }
        body.tpl-classic_registrar .header { border-bottom: 3px double #17202a; }
        body.tpl-classic_registrar .brand, body.tpl-classic_registrar .title { font-family: Georgia, "Times New Roman", serif; color: #17202a; }
        body.tpl-classic_registrar .items th { background: #edf0f2; color: #17202a; border-color: #94a3b8; }
        body.tpl-classic_registrar .summary tr:last-child td { background: #f8fafc; color: #17202a; border-color: #17202a; }

        /* Modern Enterprise Minimal */
        body.tpl-modern_minimal .document { border-color: #e2e8f0; border-top: 4px solid var(--doc-accent, #0f766e); }
        body.tpl-modern_minimal .header { border-bottom: 1px solid #e2e8f0; }

        /* Compact Official Print */
        body.tpl-compact_official .header, body.tpl-compact_official .section, body.tpl-compact_official .footer { padding: 10px 14px; }
        body.tpl-compact_official .document { border-radius: 0; border-color: #64748b; }
        body.tpl-compact_official .items th { background: #334155; border-color: #1e293b; padding: 5px 8px; }
        body.tpl-compact_official .items td { padding: 5px 8px; }
    </style>
</head>
<body class="tpl-{{ $templateKey }}">
<main class="document">
    <header class="header">
        <table><tr>
            <td>
                <div class="brand-wrap">
                    @if ($showLogo && ! empty($logoSrc))
                        <img src="{{ $logoSrc }}" alt="Institution logo" class="logo">
                    @endif
                    <div>
                        <div class="brand">{{ $financialDocument['institution']['name'] }}</div>
                        @if(! empty($financialDocument['institution']['description']))
                            <div class="muted">{{ $financialDocument['institution']['description'] }}</div>
                        @endif
                    </div>
                </div>
            </td>
            <td class="title-cell">
                <div class="title">OFFICIAL eINVOICE</div>
                @if ($showControlNumber)
                    <div class="number">{{ $financialDocument['document']['number'] }}</div>
                @endif
            </td>
        </tr></table>
    </header>
    <section class="section">
        <div class="meta-panel">
            <table class="meta"><tr>
                <td><div class="label">Billed to</div><div class="value">{{ $financialDocument['student']['name'] }}</div><div class="muted">Student ID {{ $financialDocument['student']['student_id'] }}</div></td>
                <td><div class="label">Academic period</div><div class="value">Semester {{ $financialDocument['billing_period']['semester'] }}</div><div class="muted">A.Y. {{ $financialDocument['billing_period']['school_year'] }}</div></td>
                <td><div class="label">Issued</div><div class="value">{{ $financialDocument['document']['issued_at'] }}</div><div class="muted">No due date specified</div></td>
            </tr></table>
        </div>
    </section>
    <section class="section">
        <table class="items">
            <thead><tr><th>Assessment item</th><th class="amount">Amount</th></tr></thead>
            <tbody>
            @foreach($financialDocument['charges'] as $charge)
                @if(abs((float) $charge['amount']) > 0.00001)
                    <tr><td>{{ $charge['label'] }}</td><td class="amount">{{ $currency((float) $charge['amount']) }}</td></tr>
                @endif
            @endforeach
            @if((int) $financialDocument['discount']['percentage'] > 0)
                <tr><td>Discount ({{ $financialDocument['discount']['name'] ?: $financialDocument['discount']['percentage'].'%' }})</td><td class="amount">Applied</td></tr>
            @endif
            </tbody>
        </table>
        <table class="summary">
            <tr><td>Assessed</td><td class="amount">{{ $currency((float) $financialDocument['totals']['assessed']) }}</td></tr>
            <tr><td>Payments received</td><td class="amount">− {{ $currency((float) $financialDocument['totals']['paid']) }}</td></tr>
            <tr><td>Outstanding balance</td><td class="amount">{{ $currency((float) $financialDocument['totals']['balance']) }}</td></tr>
        </table>
    </section>
    @if ($showQr)
        <section class="section">
            <table class="verification"><tr>
                <td><img class="qr" src="{{ $financialDocument['document']['qr_code'] }}" alt="Verification QR code"></td>
                <td><div class="label">Verify this document</div><div class="value">{{ $financialDocument['document']['verification_code'] }}</div><div class="muted">{{ $financialDocument['document']['verification_url'] }}</div></td>
            </tr></table>
        </section>
    @endif
    <footer class="footer">
        {{ $footerNote !== '' ? $footerNote : 'Institution-issued electronic invoice for the stated enrollment balance. This is not a government-accredited tax invoice.' }}
    </footer>
</main>
</body>
</html>
