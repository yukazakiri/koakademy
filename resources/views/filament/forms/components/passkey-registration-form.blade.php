<form
    method="post"
    action="{{ route('admin.passkeys.confirm-password', [], false) }}"
    x-id="['passkey-name', 'passkey-password']"
    x-data="{
        name: $wire.entangle('name'),
        error: '',
        pending: false,
        async register() {
            const name = this.name?.trim()

            if (this.pending || ! name || ! this.$refs.password.value) {
                return
            }

            this.pending = true
            this.error = ''

            try {
                const password = this.$refs.password.value
                this.$refs.password.value = ''

                const response = await fetch(this.$el.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.$el.elements._token.value,
                    },
                    body: JSON.stringify({ password }),
                })

                if (response.status !== 204) {
                    this.error = response.status === 422
                        ? this.$el.dataset.invalidPassword
                        : response.status === 429
                            ? this.$el.dataset.rateLimit
                            : this.$el.dataset.confirmFailed
                    await this.$nextTick()
                    this.$refs.password.focus()
                    return
                }

                await window.FilamentPasskeys.register(name)
                await $wire.passkeyCreated()
            } catch (error) {
                if (error?.name === 'PasskeyExistsError') {
                    await $wire.passkeyAlreadyExists()
                    return
                }

                this.error = this.$el.dataset.registrationFailed
            } finally {
                this.pending = false
            }
        },
    }"
    x-on:submit.prevent="register"
    data-invalid-password="{{ __('That password did not match. Try again.') }}"
    data-rate-limit="{{ __('Too many attempts. Wait a minute and try again.') }}"
    data-confirm-failed="{{ __('Could not confirm your password. Refresh the page and try again.') }}"
    data-registration-failed="{{ __('Could not add the passkey. Try again and complete your device prompt.') }}"
    class="space-y-3"
>
    @csrf

    <div class="space-y-1">
        <label x-bind:for="$id('passkey-name')" class="text-sm font-medium">
            {{ __('filament-passkeys::passkeys.name') }}
        </label>
        <x-filament::input.wrapper :valid="! $errors->has('name')">
            <x-filament::input
                type="text"
                x-bind:id="$id('passkey-name')"
                x-model="name"
                autocomplete="off"
                required
            />
        </x-filament::input.wrapper>
        @error('name')
            <p class="fi-fo-field-wrp-error-message">{{ $message }}</p>
        @enderror
    </div>

    <div class="space-y-1">
        <label x-bind:for="$id('passkey-password')" class="text-sm font-medium">
            {{ __('Current password') }}
        </label>
        <x-filament::input.wrapper>
            <x-filament::input
                type="password"
                x-bind:id="$id('passkey-password')"
                x-ref="password"
                autocomplete="current-password"
                required
            />
        </x-filament::input.wrapper>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('Confirm your password to add a passkey to this account.') }}
        </p>
    </div>

    <p class="fi-fo-field-wrp-error-message" role="alert" x-show="error" x-text="error"></p>

    <x-filament::button type="submit" size="sm" x-bind:disabled="pending">
        {{ __('filament-passkeys::passkeys.create') }}
    </x-filament::button>
</form>
