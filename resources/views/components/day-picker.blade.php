@props(['id', 'value' => '', 'labelClass' => '', 'disabled' => false])
{{-- Class days as buttons. The form still sends the same "days" text, and sends it unchanged until a day is pressed. --}}
@php
    $selectedDays = \App\Support\ScheduleDays::parse((string) $value);
    $dayCodes = ['Monday' => 'M', 'Tuesday' => 'T', 'Wednesday' => 'W', 'Thursday' => 'TH', 'Friday' => 'F', 'Saturday' => 'S'];
    if (in_array('Sunday', $selectedDays, true)) {
        $dayCodes['Sunday'] = 'U';
    }
@endphp
<fieldset class="day-picker" data-day-picker @disabled($disabled)>
    <legend class="{{ $labelClass }}">Class days</legend>
    <input type="hidden" name="days" id="{{ $id }}" value="{{ $value }}">
    <div class="day-picker-row">
        @foreach($dayCodes as $day => $code)
            <label>
                <input type="checkbox" value="{{ $code }}" aria-label="{{ $day }}" @checked(in_array($day, $selectedDays, true))>
                <span aria-hidden="true">{{ substr($day, 0, 3) }}</span>
            </label>
        @endforeach
    </div>
</fieldset>
