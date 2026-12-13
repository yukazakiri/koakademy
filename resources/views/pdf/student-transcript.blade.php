<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Transcript of Records</title>
    <style>
        body { color: #172337; font: 10pt Arial, sans-serif; line-height: 1.35; }
        header { border-bottom: 2px solid #243850; padding-bottom: 12px; margin-bottom: 18px; }
        h1 { font-size: 19pt; margin: 4px 0 9px; }
        h2 { font-size: 13pt; margin: 19px 0 7px; }
        h3 { font-size: 10pt; margin: 11px 0 4px; }
        h2, h3, caption { break-after: avoid; }
        p { margin: 2px 0; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; margin-bottom: 9px; }
        caption { text-align: left; font-weight: bold; padding: 4px 0; }
        thead { display: table-header-group; background-color: #e9eef4; }
        th, td { border: 1px solid #c3ccd8; padding: 4px 6px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        tr { break-inside: avoid; }
        .number { text-align: right; }
        .date { color: #45566c; margin-top: 14px; }
        .signature { margin-top: 32px; border-top: 1px solid #63738a; width: 180px; padding-top: 4px; break-inside: avoid; }
    </style>
</head>
<body>
    <header>
        <p>{{ $schoolName }}</p>
        <h1>Transcript of Records</h1>
        <p><strong>{{ $student->full_name }}</strong> &middot; Student ID {{ $student->student_id ?: $student->id }}</p>
        @if ($student->Course)
            <p>{{ $student->Course->code }} &middot; {{ $student->Course->title }}</p>
        @endif
    </header>

    @if ($institutionalTerms->isEmpty() && $externalTerms->isEmpty())
        <p>No academic records are on file.</p>
    @endif

    @foreach (['Institutional Enrollment History' => $institutionalTerms, 'External School Academic Records' => $externalTerms] as $section => $groups)
        @continue($groups->isEmpty())
        <h2>{{ $section }}</h2>
        @foreach ($groups as $group => $years)
            <h3>{{ $section === 'Institutional Enrollment History' ? ((int) $group > 0 ? 'Year '.$group : 'Year level unspecified') : $group }}</h3>
            @foreach ($years as $schoolYear => $semesters)
                @foreach ($semesters as $semester => $records)
                    <table>
                        <caption>{{ $schoolYear }} &middot; {{ $semester > 0 ? 'Semester '.$semester : 'Semester unspecified' }}</caption>
                        <colgroup>
                            <col style="width: 14%">
                            <col style="width: 38%">
                            <col style="width: 8%">
                            <col style="width: 10%">
                            <col style="width: 30%">
                        </colgroup>
                        <thead>
                            <tr><th>Code</th><th>Subject</th><th class="number">Units</th><th>Grade</th><th>Remarks</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($records as $record)
                                <tr>
                                    <td>{{ $record['code'] }}</td>
                                    <td>{{ $record['title'] }}</td>
                                    <td class="number">{{ $record['units'] ?? '—' }}</td>
                                    <td>{{ $record['grade'] ?? '—' }}</td>
                                    <td>
                                        @if ($record['credited_as'])
                                            <p>Credited as {{ $record['credited_as'] }}</p>
                                        @endif
                                        {{ $record['remarks'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach
            @endforeach
        @endforeach
    @endforeach

    <p class="date">Generated {{ now()->format('F j, Y') }}</p>
    <p class="signature">Registrar</p>
</body>
</html>
