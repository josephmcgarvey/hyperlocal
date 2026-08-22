<x-filament-panels::page>
    <div x-data="wireguardExport" x-on:beforeunload.window="forget()">
        {{ $this->form }}

        <div class="mt-6 flex items-center gap-3">
            <x-filament::button
                x-on:click="generate()"
                x-bind:disabled="state === 'working' || ! supported"
                icon="heroicon-o-qr-code"
            >
                <span x-show="state !== 'working'">Generate configuration</span>
                <span x-show="state === 'working'" x-cloak>Generating…</span>
            </x-filament::button>

            <template x-if="! supported">
                <span class="text-sm text-danger-600 dark:text-danger-400">
                    This browser cannot generate X25519 keys. Use a current version of Safari, Chrome or Firefox.
                </span>
            </template>
        </div>

        <template x-if="state === 'failed'">
            <div class="mt-4">
                <x-filament::section heading="Could not generate a configuration">
                    <p class="text-sm" x-text="error"></p>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        If a device was created before this failed, it is listed under Devices and can be revoked there.
                    </p>
                </x-filament::section>
            </div>
        </template>

        {{-- x-show rather than x-if: the canvas has to exist before the QR is
             drawn into it, and a template would not have rendered it yet. --}}
        <div class="mt-6 space-y-6" x-show="state === 'ready'" x-cloak>
            <x-filament::section heading="Scan this with the WireGuard app">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                    <canvas x-ref="qr" class="rounded-lg bg-white p-2"></canvas>

                    <div class="space-y-3 text-sm">
                        <p>
                            Open <strong>WireGuard</strong> on the device, choose
                            <strong>Add a tunnel</strong> then <strong>Create from QR code</strong>,
                            and scan this.
                        </p>
                        <p class="text-gray-500 dark:text-gray-400">
                            <span x-text="hostname"></span> joins at <span class="font-mono" x-text="address"></span>.
                        </p>
                        <p class="text-gray-500 dark:text-gray-400">
                            This code contains the private key and is shown once. Leaving this page
                            discards it — a device that never scanned it needs a new configuration.
                        </p>
                    </div>
                </div>
            </x-filament::section>

            <x-filament::section heading="Or copy the configuration" collapsible collapsed>
                <div class="flex gap-2">
                    <x-filament::button size="sm" color="gray" x-on:click="copy()">Copy</x-filament::button>
                    <x-filament::button size="sm" color="gray" x-on:click="download()">Download .conf</x-filament::button>
                </div>

                <pre class="mt-3 overflow-x-auto rounded-lg bg-gray-950 p-4 text-xs text-gray-100" x-text="config"></pre>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
