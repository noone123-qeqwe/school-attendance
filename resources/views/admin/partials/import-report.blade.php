{{-- What the last list import could not use. See RosterReport. --}}
@if($report = session('import_report'))
<section class="af-flash-banner is-warning mb-4 af-import-report" role="status" aria-label="Import details" tabindex="0">
    @foreach(['skipped' => 'Not imported', 'notes' => 'Please check'] as $kind => $title)
        @if($report[$kind] !== [])
        <div>
            <strong>{{ $title }}</strong>
            <ul>
                @foreach($report[$kind] as $line)<li>{{ $line }}</li>@endforeach
            </ul>
        </div>
        @endif
    @endforeach
</section>
@endif
