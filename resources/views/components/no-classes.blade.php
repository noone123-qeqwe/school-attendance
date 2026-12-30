@props(['text' => 'Add a class to take attendance and see its students.'])
{{-- Shown on every teacher page while the teacher has no class: one message, one button. --}}
<section {{ $attributes->merge(['class' => 'tf-card']) }}>
    <div class="empty-state">
        <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
        <h2>No classes yet</h2>
        <p class="tf-empty-copy">{{ $text }}</p>
        <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary">Add your first class</a>
    </div>
</section>
