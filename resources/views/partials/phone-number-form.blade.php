{{-- One phone number form for every role, shown next to email and password. --}}
<form data-guard-unsaved action="{{ route('settings.update') }}" method="POST" id="personalInfoForm" class="phone-number-form">
    @csrf
    <label class="{{ $labelClass ?? '' }}" for="phoneInput">Phone number</label>
    <div class="phone-number-row">
        <input type="tel" id="phoneInput" name="phone" class="{{ $inputClass ?? '' }}" value="{{ old('phone', $user->phone) }}"
               placeholder="+63 900 000 0000" inputmode="tel" autocomplete="tel" maxlength="20" pattern="[0-9+\s\-]{0,20}" aria-describedby="phoneHint">
        <button type="submit" id="savePhoneBtn" class="{{ $buttonClass ?? '' }}">Save phone</button>
    </div>
    <p id="phoneHint" class="phone-number-hint">The school uses this number to contact you. Leave it blank to remove it.</p>
    @error('phone')<p class="phone-number-hint" role="alert">{{ $message }}</p>@enderror
</form>
