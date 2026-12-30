{{-- Closing hides these warnings only. A new or changed warning shows the box again. --}}
    data-alert-banner data-alert-key="student-attendance-warnings"
    data-alert-version="{{ $activeWarnings->sortBy('id')->map(fn ($warning) => $warning->id . ':' . $warning->updated_at?->format('U.u'))->implode(',') }}"
    data-alert-label="Dismiss attendance warnings"
