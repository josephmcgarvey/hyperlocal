<?php

namespace App\Filament\Pages;

use App\Actions\Devices\RegisterAgentlessDevice;
use App\Models\Network;
use App\Models\Tag;
use App\Rules\SshUsername;
use App\Services\PeerMap\WireGuardConfig;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Adds a device that cannot run the agent, and hands it a configuration.
 *
 * For a tablet, a phone or a router — anything that speaks WireGuard but has
 * nowhere to put a daemon. The device becomes an ordinary peer: it appears in
 * the other machines' peer maps and is bound by their policy exactly as an
 * agent machine is, which is what makes their firewalls grant it.
 *
 * What it does not get is everything the agent provides: the configuration is a
 * snapshot, so a policy change means exporting again, and nothing on the device
 * enforces the outbound half of a rule. That is the same position Windows is in
 * and for the same reason — what a peer accepts is decided by the peer.
 */
class ExportDeviceConfig extends Page
{
    protected string $view = 'filament.pages.export-device-config';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static UnitEnum|string|null $navigationGroup = 'Network';

    protected static ?string $title = 'Add a device by QR code';

    protected static ?string $slug = 'export';

    protected static ?int $navigationSort = 4;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->canWrite() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Device')
                    ->description('The key pair is generated in this browser. Only the public half is sent, so the control plane never holds anything that could build a tunnel.')
                    ->schema([
                        Select::make('network_id')
                            ->label('Network')
                            ->options(fn () => Network::query()->pluck('name', 'id'))
                            ->required()
                            ->live(),

                        TextInput::make('hostname')
                            ->required()
                            ->live(onBlur: true)
                            ->maxLength(253)
                            ->placeholder('ipad')
                            ->helperText('How this device is listed. It is not resolved as a name.'),

                        Select::make('tags')
                            ->label('Tags')
                            ->multiple()
                            ->live()
                            ->options(fn (callable $get) => Tag::query()
                                ->when($get('network_id'), fn ($q, $id) => $q->where('network_id', $id))
                                ->pluck('name', 'slug'))
                            ->helperText('Your ACL rules match on these. Without a rule permitting it, the tunnel will come up and carry nothing.'),

                        TextInput::make('ssh_user')
                            ->label('SSH user')
                            ->live(onBlur: true)
                            ->rule(new SshUsername)
                            ->maxLength(64)
                            ->helperText('Optional. Used only to build the copyable commands on the device page.'),
                    ])->columns(1),
            ])
            ->columns(1)
            ->statePath('data');
    }

    /**
     * Register the device and return its configuration, with the private key
     * still missing.
     *
     * Called from the browser with the public half of a pair it generated. The
     * placeholder is returned alongside so the caller knows what to replace
     * rather than having to agree on a magic string.
     *
     * @return array<string, string>
     */
    public function register(string $publicKey, RegisterAgentlessDevice $action, WireGuardConfig $config): array
    {
        try {
            $state = $this->form->getState();
        } catch (ValidationException $exception) {
            // Returned rather than thrown. An exception here resolves the
            // browser's call to nothing, which tells it only that something
            // went wrong — not which field, and not whether the value ever
            // arrived. Naming them distinguishes an empty form from one whose
            // state never reached the server.
            return ['errors' => collect($exception->errors())->flatten()->values()->all()];
        }

        $device = $action->handle(
            network: Network::findOrFail($state['network_id']),
            hostname: $state['hostname'],
            publicKey: $publicKey,
            tagSlugs: $state['tags'] ?? [],
            operator: auth()->user(),
            sshUser: $state['ssh_user'] ?? null,
        );

        return [
            'config' => $config->render($device),
            'placeholder' => WireGuardConfig::PLACEHOLDER,
            'hostname' => $device->hostname,
            'address' => (string) $device->ipv4_address,
        ];
    }
}
