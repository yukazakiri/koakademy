<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Registrar Document Verification</title>
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; padding: 32px 16px; }
        .card { max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 28px; box-shadow: 0 2px 12px rgba(15, 23, 42, 0.06); }
        .badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; }
        .valid { background: #dcfce7; color: #166534; }
        .invalid, .integrity_failed { background: #fee2e2; color: #991b1b; }
        .revoked { background: #fef3c7; color: #92400e; }
        h1 { font-size: 20px; margin: 14px 0 6px; }
        p.sub { color: #64748b; font-size: 14px; margin: 0 0 20px; }
        dl { display: grid; grid-template-columns: 150px 1fr; gap: 10px 14px; margin: 0; border-top: 1px solid #e2e8f0; padding-top: 16px; font-size: 14px; }
        dt { color: #64748b; font-weight: 500; }
        dd { margin: 0; font-weight: 600; color: #0f172a; }
    </style>
</head>
<body>
<div class="card">
    <span class="badge {{ $status }}">
        @if ($status === 'valid') Verified Official Document
        @elseif ($status === 'revoked') Document Revoked
        @elseif ($status === 'integrity_failed') Integrity Check Failed
        @else Invalid Verification Code @endif
    </span>
    <h1>Registrar Document Verification</h1>
    <p class="sub">
        @if ($status === 'valid')
            This document matches a cryptographically signed institutional issuance record.
        @elseif ($status === 'revoked')
            This document was issued previously but has since been revoked by the Registrar.
        @else
            We could not verify this document token. Please contact the Office of the Registrar.
        @endif
    </p>
    @if (! empty($document))
        <dl>
            <dt>Document No.</dt><dd>{{ $document['document_number'] }}</dd>
            <dt>Institution</dt><dd>{{ $document['school'] ?: '—' }}</dd>
            <dt>Student</dt><dd>{{ $document['student'] }} ({{ $document['student_number'] }})</dd>
            <dt>Program</dt><dd>{{ $document['course_code'] ?: '—' }}</dd>
            <dt>Term</dt><dd>{{ trim(($document['semester_label'] ?? '').' '.($document['school_year'] ?? '')) ?: '—' }}</dd>
            <dt>Status / Units</dt><dd>{{ $document['enrollment_status'] ?: '—' }} · {{ $document['total_units'] }} units</dd>
            <dt>Issued At</dt><dd>{{ $document['issued_at'] ?: '—' }}</dd>
        </dl>
    @endif
</div>
</body>
</html>
