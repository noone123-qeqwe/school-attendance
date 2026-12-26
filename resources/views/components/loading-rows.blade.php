@props(['label', 'kind', 'rows' => 3])
{{-- Same markup as public/js/loading-rows.js, for lists that are empty when the page opens. --}}
<div class="loading-rows is-{{ $kind }}" role="status">
    <span class="loading-rows-label">{{ $label }}</span>
    @for($i = 0; $i < $rows; $i++)
        <div class="loading-row" aria-hidden="true"><i class="loading-row-mark"></i><span class="loading-row-text"><i></i><i></i></span></div>
    @endfor
</div>
