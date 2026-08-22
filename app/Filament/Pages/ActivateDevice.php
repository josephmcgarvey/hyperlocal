<?php

namespace App\Filament\Pages;

use App\Actions\Enrollment\ApproveActivation;
use App\Enums\ActivationStatus;
use App\Models\DeviceActivation;
use App\Models\Network;
use App\Models\Tag;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Approve a machine that is waiting on a device code.
 *
 * The operator types the code the machine displayed, sees what that machine
 * claims to be, and chooses the network and tags it joins with. Those are
 * decided here rather than baked into a token, so a machine still cannot place
 * itself into a policy group.
 */
class ActivateDevice extends Page
{
    protected string $view = 'filament.pages.activate-device';

    // Short on purpose: it is read off one screen and typed into another.
    protected static ?string $slug = 'activate';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static UnitEnum|string|null $navigationGroup = 'Network';

    protected static ?string $title = 'Activate a device';

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    /** The activation matched by the code that was typed, once found. */
    public ?string $activationId = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->canWrite() ?? false;
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = DeviceActivation::query()->pending()->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Code')
                    ->description('Type the code the machine is showing.')
                    ->schema([
                        TextInput::make('user_code')
                            ->label('Device code')
                            ->placeholder('ABCD-EFGH')
                            ->autofocus()
                            ->live(debounce: 400)
                            ->afterStateUpdated(fn () => $this->lookup())
                            ->helperText('Case and the hyphen do not matter.'),
                    ]),

                Section::make('Join as')
                    ->visible(fn () => $this->activation() !== null)
                    ->schema([
                        Select::make('network_id')
                            ->label('Network')
                            ->options(fn () => Network::query()->pluck('name', 'id'))
                            ->required()
                            ->live(),

                        Select::make('tags')
                            ->label('Tags')
                            ->multiple()
                            ->options(fn (callable $get) => Tag::query()
                                ->when($get('network_id'), fn ($q, $id) => $q->where('network_id', $id))
                                ->pluck('name', 'slug'))
                            ->helperText('Your ACL rules match on these. A machine cannot choose its own.'),
                    ])->columns(1),
                // One column at the root. Filament otherwise applies columns(2)
                // to a form schema that has not set its own, which lays the
                // sections out two abreast instead of each spanning the page.
            ])
            ->columns(1)
            ->statePath('data');
    }

    public function activation(): ?DeviceActivation
    {
        return $this->activationId === null
            ? null
            : DeviceActivation::with('network')->find($this->activationId);
    }

    /**
     * Look up whatever has been typed so far, without saying whether a near
     * miss was close: a wrong code and an expired one look the same.
     */
    public function lookup(): void
    {
        $typed = DeviceActivation::normaliseUserCode((string) ($this->data['user_code'] ?? ''));

        $this->activationId = strlen($typed) === 9
            ? DeviceActivation::query()->pending()->where('user_code', $typed)->value('id')
            : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('approve')
                ->label('Approve')
                ->icon(Heroicon::OutlinedCheck)
                ->visible(fn () => $this->activation() !== null)
                ->requiresConfirmation()
                ->modalDescription(fn () => 'This machine joins the network immediately and can reach whatever your policy permits.')
                ->action('approve'),

            Action::make('deny')
                ->label('Deny')
                ->color('danger')
                ->visible(fn () => $this->activation() !== null)
                ->action('deny'),
        ];
    }

    public function approve(ApproveActivation $approve): void
    {
        $activation = $this->activation();

        if ($activation === null) {
            return;
        }

        $state = $this->form->getState();

        $network = Network::findOrFail($state['network_id']);

        $device = $approve->handle(
            $activation,
            $network,
            $state['tags'] ?? [],
            auth()->user(),
            $activation->public_key,
        );

        Notification::make()
            ->success()
            ->title('Device activated')
            ->body("{$device->hostname} joined as {$device->ipv4_address}.")
            ->send();

        $this->reset(['activationId', 'data']);
        $this->form->fill();
    }

    public function deny(): void
    {
        $this->activation()?->update(['status' => ActivationStatus::Denied]);

        Notification::make()->warning()->title('Activation denied')->send();

        $this->reset(['activationId', 'data']);
        $this->form->fill();
    }

    public function getHeading(): string|Htmlable
    {
        return 'Activate a device';
    }
}
