{{-- A correction for one detail of the class. --}}
@php(preg_match('/^(\D+?)(\d*)$/', $field, $part))
<div class="saas-form-group" style="margin:0;">
    <label class="saas-label" for="{{ $id }}fix_{{ $field }}">{{ $fieldNames[$part[1]] ?? $field }}{{ (int) $part[2] > 1 ? ' ' . $part[2] : '' }}</label>
    <input class="saas-input" id="{{ $id }}fix_{{ $field }}" name="{{ $name }}[fields][{{ $field }}]" value="{{ old("classes.{$row->id}.fields.{$field}", $choice['fields'][$field]['text'] ?? '') }}" maxlength="255" @isset($examples[$part[1]]) placeholder="{{ $examples[$part[1]] }}" @endisset>
</div>
