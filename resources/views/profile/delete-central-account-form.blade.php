<x-action-section>
    <x-slot name="title">
        {{ __('Delete Account') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Permanently delete your Dot.Analytics account. Your InfoDot account is not affected.') }}
    </x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
            {{ __('Deleting your account removes your sign-in, your personal workspace and your library here. A company you own is handed to one of its administrators, or kept suspended until InfoDot names a new owner: its data is never deleted with your account. Download your data first if you want a copy.') }}
        </div>

        <div class="mt-5">
            <x-danger-button wire:click="$set('confirming', true)" wire:loading.attr="disabled">
                {{ __('Delete Account') }}
            </x-danger-button>
        </div>

        <x-dialog-modal wire:model.live="confirming">
            <x-slot name="title">
                {{ __('Delete Account') }}
            </x-slot>

            <x-slot name="content">
                @if ($this->freshlySignedIn())
                    <p>{{ __('This cannot be undone. Type DELETE to confirm.') }}</p>
                    <div class="mt-4">
                        <x-label for="delete-confirmation" value="{{ __('Type DELETE') }}" />
                        <x-input id="delete-confirmation" type="text" class="mt-1 block w-3/4" autocomplete="off" wire:model="confirmation" wire:keydown.enter="deleteAccount" />
                        <x-input-error for="confirmation" class="mt-2" />
                    </div>
                @else
                    <p>{{ __('To confirm it is you, sign in with InfoDot again. You will come back to this page and have ten minutes to delete the account.') }}</p>
                @endif
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$set('confirming', false)" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>

                @if ($this->freshlySignedIn())
                    <x-danger-button class="ms-3" wire:click="deleteAccount" wire:loading.attr="disabled">
                        {{ __('Delete Account') }}
                    </x-danger-button>
                @else
                    <x-button class="ms-3" wire:click="reauthenticate" wire:loading.attr="disabled">
                        {{ __('Sign in with InfoDot again') }}
                    </x-button>
                @endif
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
