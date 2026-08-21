<x-filament-panels::page>
    {{ $this->form }}

    @php($activation = $this->activation())

    @if ($activation)
        {{-- Everything here is what the machine said about itself when it asked
             to join. An activation request is unauthenticated, so none of it is
             verified — it is shown so the operator can recognise the machine
             they are expecting, not as proof of anything. --}}
        <x-filament::section :heading="'This machine says it is'">
            <dl class="grid gap-4 sm:grid-cols-2">
                @foreach ([
                    'Hostname' => $activation->hostname,
                    'Operating system' => $activation->os,
                    'Architecture' => $activation->arch,
                    'Agent version' => $activation->agent_version,
                    'SSH user' => $activation->ssh_user,
                    'Requested from' => $activation->requested_from,
                ] as $label => $value)
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                        <dd class="font-mono text-sm text-gray-950 dark:text-white">{{ $value ?: '—' }}</dd>
                    </div>
                @endforeach
            </dl>

            <x-slot name="footer">
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    Expires {{ $activation->expires_at->diffForHumans() }}. Approve only a
                    machine you are expecting — none of the above is verified.
                </p>
            </x-slot>
        </x-filament::section>
    @endif
</x-filament-panels::page>
