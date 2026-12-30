{{-- A list as a report: a title line, the filters, the totals, then the table. The preview shows the
     first 10 rows as they look in the PDF. Each cell is plain text or [text, small text, colour]. --}}
@php
    $forPdf = $forPdf ?? false;
    $total = count($rows);
    $shown = $forPdf ? $rows : array_slice($rows, 0, 10);
    $facts = array_filter([$about ?? null, \App\Support\ReportFilterText::line($filters), $total > 0 ? $totals : null]);
@endphp
@if($forPdf)
    @foreach($facts as $fact)
    <div class="report-line">{{ $fact }}</div>
    @endforeach
    @if($total === 0)
    <div class="no-data"><p>{{ $empty }}</p></div>
    @else
    <table class="pdf-table">
        <thead><tr><th style="width: 5%;">#</th>@foreach($headings as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach($shown as $i => $cells)
            <tr>
                <td class="text-center text-muted">{{ $i + 1 }}</td>
                @foreach($cells as $at => $cell)
                @php [$text, $small, $colour] = array_pad((array) $cell, 3, null); @endphp
                <td @if($colour) style="color: {{ $colour }}; font-weight: bold;" @endif><span @class(['font-semibold text-maroon' => $at === 0])>{{ $text }}</span>@if($small)<div class="text-muted" style="font-size: 9px;">{{ $small }}</div>@endif</td>
                @endforeach
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif
@else
<div style="background:white;padding:18px 20px 20px;color:#374151;">
    <div style="border-bottom:2px solid #800000;padding-bottom:10px;margin-bottom:12px;">
        <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:2px 16px;">
            <h2 style="font-size:1.05rem;font-weight:700;margin:0;color:#111827;">{{ $title }}</h2>
            <span style="font-size:0.8rem;color:#374151;">Generated on {{ now()->format('F d, Y \a\t g:i A') }}</span>
        </div>
        @foreach($facts as $fact)
        <p style="font-size:0.8rem;margin:4px 0 0;color:#374151;">{{ $fact }}</p>
        @endforeach
    </div>

    @if($total === 0)
    <p style="margin:0;padding:12px 0;text-align:center;">{{ $empty }}</p>
    @else
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:.8rem;">
            <thead>
                <tr style="background:#f1f5f9;border-bottom:2px solid #e2e8f0;">
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">#</th>
                    @foreach($headings as $heading)
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($shown as $i => $cells)
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:8px;color:#374151;">{{ $i + 1 }}</td>
                    @foreach($cells as $at => $cell)
                    @php [$text, $small, $colour] = array_pad((array) $cell, 3, null); @endphp
                    <td style="padding:8px;color:{{ $colour ?? ($at === 0 ? '#1f2937' : '#374151') }};{{ $colour || $at === 0 ? 'font-weight:600;' : '' }}">{{ $text }}@if($small)<br><span style="font-size:0.75rem;font-weight:400;color:#374151;">{{ $small }}</span>@endif</td>
                    @endforeach
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($total > 10)
    <p style="font-size:0.8rem;margin:12px 0 0;color:#374151;">Showing the first 10. The PDF has all {{ number_format($total) }}.</p>
    @endif
    @endif
</div>
@endif
