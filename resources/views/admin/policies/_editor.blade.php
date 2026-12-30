{{-- The text as people will read it. Without JavaScript the plain text box stays. --}}
<div class="mb-4" data-policy-editor>
    <label class="field-label" id="{{ $name }}_label" for="{{ $name }}">Text</label>
    <div class="policy-editor-bar" data-policy-bar role="toolbar" aria-label="Text style" hidden>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-command="formatBlock" data-value="h3">Heading</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-command="formatBlock" data-value="p">Normal text</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-command="bold"><strong>Bold</strong></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-command="insertUnorderedList">List</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-command="undo">Undo</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-policy-code>Show code</button>
    </div>
    <div class="policy-editor-textarea" data-policy-page contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="{{ $name }}_label" hidden></div>
    <textarea name="{{ $name }}" id="{{ $name }}" class="policy-editor-textarea" required>{{ $text }}</textarea>
</div>
