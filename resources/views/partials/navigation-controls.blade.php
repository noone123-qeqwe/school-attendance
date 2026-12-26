{{-- Shared by every role: back links that keep the list's filters, and one question before typed changes are lost.
     Add data-guard-unsaved to a form to protect it. --}}
<link rel="stylesheet" href="{{ asset('css/navigation-controls.css') }}?v={{ filemtime(public_path('css/navigation-controls.css')) }}">
<dialog class="nav-ask" id="unsavedChangesDialog" aria-labelledby="unsavedChangesTitle" aria-describedby="unsavedChangesText" @if(session()->hasOldInput() && $errors->any()) data-rejected @endif>
    <h2 id="unsavedChangesTitle">Discard your changes?</h2>
    <p id="unsavedChangesText">What you typed is not saved yet.</p>
    <div>
        <button type="button" value="keep" autofocus>Keep editing</button>
        <button type="button" value="discard" class="is-danger">Discard</button>
    </div>
</dialog>
<script @cspNonce src="{{ asset('js/navigation-controls.js') }}?v={{ filemtime(public_path('js/navigation-controls.js')) }}"></script>
@include('partials.field-errors')
