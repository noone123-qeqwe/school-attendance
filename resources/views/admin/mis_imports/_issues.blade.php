<ul style="list-style:none; margin:0; padding:0; display:grid; gap:6px;">
    @foreach($issues as $issue)
    <li style="display:flex; gap:8px; align-items:flex-start;">
        <span class="saas-badge saas-badge-{{ $issue['severity'] === 'error' ? 'danger' : 'warning' }}">{{ ucfirst($issue['type']) }}</span>
        <span style="overflow-wrap:anywhere;">{{ $issue['message'] }}@if($issue['cell']) <span class="saas-text-muted">({{ $issue['cell'] }})</span>@endif</span>
    </li>
    @endforeach
</ul>
