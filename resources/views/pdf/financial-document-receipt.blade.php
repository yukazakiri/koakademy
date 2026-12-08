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
    $label = fn (string $key): string => Illuminate\Support\Str::headline($key === 'tuition_fee' ? 'tuition fee payment' : $key);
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
        .status-pill { display: inline-block; padding: 2px 7px; border-radius: 3px; font-size: 8.5px; font-weight: 700; text-transform: uppercase; background: #dcfce7; color: #166534; border: 1px solid #16a34a; margin-bottom: 4px; }
        .title { text-align: right; font-size: 17px; font-weight: 700; letter-spacing: .05em; color: var(--doc-accent, #1e40af); }
        .number { margin-top: 2px; text-align: right; font-family: monospace; font-size: 10px; color: #374151; }
        .meta-panel { background: var(--doc-surface, #f3f4f6); border: 1px solid #d1d5db; border-radius: 3px; padding: 10px 12px; }
        .label { margin-bottom: 3px; color: #4b5563; font-size: 8.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
        .value { font-size: 11.5px; font-weight: 600; color: #111827; }
        .meta td { width: 33.333%; padding-right: 14px; }
        .items th { padding: 7px 10px; background: var(--doc-accent, #1e40af); color: #ffffff; border: 1px solid var(--doc-accent-dark, #1e3a8a); font-size: 9px; text-align: left; text-transform: uppercase; }
        .items td { padding: 8px 10px; border: 1px solid #d1d5db; }
        .amount { text-align: right !important; font-variant-numeric: tabular-nums; }
        .total td { background: var(--doc-summary-bg, #eff6ff); border: 1.5px solid var(--doc-summary-border, #93c5fd); font-size: 13px; font-weight: 700; color: var(--doc-accent, #1e40af); }
        .official-reference { padding: 9px 12px; border: 1px solid #d1d5db; border-left: 3px solid var(--doc-accent, #1e40af); border-radius: 3px; background: #f9fafb; }
        .verification td:first-child { width: 78px; }
        .qr { width: 66px; height: 66px; }
        .footer { color: #6b7280; font-size: 9px; background: #f9fafb; }

        /* Classic Academic Registrar */
        body.tpl-classic_registrar .document { border-radius: 0; border-color: #94a3b8; }
        body.tpl-classic_registrar .header { border-bottom: 3px double #17202a; }
        body.tpl-classic_registrar .brand, body.tpl-classic_registrar .title { font-family: Georgia, "Times New Roman", serif; color: #17202a; }
        body.tpl-classic_registrar .items th { background: #edf0f2; color: #17202a; border-color: #94a3b8; }
        body.tpl-classic_registrar .total td { background: #f8fafc; color: #17202a; border-color: #17202a; }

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
                <div class="status-pill">{{ Illuminate\Support\Str::headline($financialDocument['status']) }}</div>
                <div class="title">OFFICIAL eRECEIPT</div>
                @if ($showControlNumber)
                    <div class="number">{{ $financialDocument['document']['number'] }}</div>
                @endif
            </td>
        </tr></table>
    </header>
    <section class="section">
        <div class="meta-panel">
            <table class="meta"><tr>
                <td><div class="label">Received from</div><div class="value">{{ $financialDocument['student_name'] }}</div><div class="muted">Student ID {{ $financialDocument['student_id'] }}</div></td>
                <td><div class="label">Payment date</div><div class="value">{{ $financialDocument['date'] }}</div><div class="muted">{{ $financialDocument['time'] }}</div></td>
                <td><div class="label">Transaction number</div><div class="value">{{ $financialDocument['transaction_number'] }}</div><div class="muted">{{ $financialDocument['method'] }}</div></td>
            </tr></table>
        </div>
    </section>
    <section class="section">
        <div class="official-reference">
            <div class="label">Paper Official Receipt reference</div>
            <div class="value">{{ $financialDocument['document']['paper_reference'] ?: 'Not applicable' }}</div>
        </div>
    </section>
    <section class="section">
        <table class="items">
            <thead><tr><th>Payment description</th><th class="amount">Amount</th></tr></thead>
            <tbody>
            @foreach($financialDocument['items'] as $key => $amount)
                <tr><td>{{ $label($key) }}</td><td class="amount">{{ $currency((float) $amount) }}</td></tr>
            @endforeach
            <tr class="total"><td>Total paid</td><td class="amount">{{ $currency((float) $financialDocument['amount']) }}</td></tr>
            </tbody>
        </table>
    </section>
    <section class="section">
        <table class="meta"><tr>
            <td><div class="label">Status</div><div class="value">{{ Illuminate\Support\Str::headline($financialDocument['status']) }}</div></td>
            <td><div class="label">Payment method</div><div class="value">{{ $financialDocument['method'] }}</div></td>
            <td><div class="label">Processed by</div><div class="value">{{ $financialDocument['cashier'] }}</div></td>
        </tr></table>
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
        {{ $footerNote !== '' ? $footerNote : 'Institution-issued electronic receipt. Verify the QR code before relying on a printed or forwarded copy.' }}
    </footer>
</main>
</body>
</html>
