@extends('layouts.app')

@section('page-title', 'Your report')

@section('content')
<section class="saas-card" style="max-width:560px;margin:0 auto;padding:24px" id="reportFile" data-status="{{ $file->status }}" data-url="{{ route('report-files.show', $file->id) }}" data-download="{{ route('report-files.download', $file->id) }}">
    <h1 style="font-size:1.15rem;margin:0 0 6px">{{ $file->name }}</h1>
    <p style="margin:0 0 16px">{{ number_format($file->rows) }} rows, as of {{ $file->created_at->timezone('Asia/Manila')->format('M j, g:i A') }}</p>
    <p role="status" id="reportFileText" style="margin:0 0 16px">
        @if($file->status === \App\Models\ReportFile::READY) Your report is ready.
        @elseif($file->status === \App\Models\ReportFile::FAILED) This report could not be made. Go back and download it again, or choose fewer records.
        @else Long reports take a few minutes. The download starts here when the report is ready.
        @endif
    </p>
    <a class="btn btn-primary" id="reportFileLink" href="{{ route('report-files.download', $file->id) }}" download @if($file->status !== \App\Models\ReportFile::READY) hidden @endif>Download report</a>
    @if($recent->isNotEmpty())
        <h2 style="font-size:.95rem;margin:24px 0 8px">Reports from the last day</h2>
        <ul style="margin:0;padding-left:18px">
            @foreach($recent as $older)
                <li><a href="{{ route('report-files.download', $older->id) }}" download>{{ $older->name }}</a></li>
            @endforeach
        </ul>
    @endif
</section>
<script @cspNonce>
    (() => {
        const box = document.getElementById('reportFile');
        if (!['waiting', 'working'].includes(box.dataset.status)) return;
        const text = document.getElementById('reportFileText');
        const link = document.getElementById('reportFileLink');
        let pause = 4000;
        const check = async () => {
            if (!box.isConnected) return;
            try {
                const answer = await fetch(box.dataset.url, { headers: { Accept: 'application/json' } });
                if (!answer.ok) throw new Error('HTTP ' + answer.status);
                const { status } = await answer.json();
                pause = 4000;
                if (status === 'ready') {
                    text.textContent = 'Your report is ready.';
                    link.hidden = false;
                    link.click();
                    return;
                }
                if (status === 'failed') {
                    text.textContent = 'This report could not be made. Go back and download it again, or choose fewer records.';
                    return;
                }
            } catch (e) {
                pause = Math.min(pause * 2, 30000);
            }
            setTimeout(check, pause);
        };
        setTimeout(check, pause);
    })();
</script>
@endsection
