<x-dynamic-component
    :component="$getFieldWrapperView()"
    :field="$field"
>
    <div>
        <div>
            @include('filament.forms.components.passkey-registration-form')
        </div>

        @if($passkeys->isNotEmpty())
            <div class="mt-6">
                <span class="font-bold text-sm">{{ __('filament-passkeys::passkeys.passkeys') }}</span>
                <ul class="space-y-4">
                    @foreach($passkeys as $passkey)
                        <li wire:key="passkey-field-{{ $passkey->id }}">
                            <x-filament::fieldset class="mt-2">
                                <div class="flex items-center">
                                    <div class="mr-2 flex flex-col">
                                        <span>{{ $passkey->name }}</span>
                                        <span class="text-xs fi-sc-text">{{ __('filament-passkeys::passkeys.last_used') }}: {{ $passkey->last_used_at?->diffForHumans() ?? __('filament-passkeys::passkeys.not_used_yet') }}</span>
                                    </div>

                                    <div class="ml-auto">
                                        {{ ($this->deleteAction)(['passkey' => $passkey->id]) }}
                                    </div>
                                </div>
                            </x-filament::fieldset>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <x-filament-actions::modals />
    </div>
</x-dynamic-component>
