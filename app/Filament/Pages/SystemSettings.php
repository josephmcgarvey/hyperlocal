<?php

namespace App\Filament\Pages;

use App\Enums\AuditAction;
use App\Models\SystemSetting;
use App\Rules\HostPort;
use App\Services\Audit\AuditRecorder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use UnitEnum;

/**
 * Application settings that are not per-network.
 *
 * Values marked secret are stored encrypted, and their current value is never
 * rendered back into the form — an empty secret field means "leave unchanged".
 */
class SystemSettings extends Page
{
    protected string $view = 'filament.pages.system-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $title = 'System settings';

    /**
     * Keys handled by this page, and whether each is stored encrypted.
     *
     * @var array<string, bool>
     */
    private const KEYS = [
        'relay.endpoint' => false,
        'relay.health_url' => false,
        'relay.shared_secret' => true,
        'agent.github_repo' => false,
        'agent.release_tag' => false,
        'agent.github_token' => true,
        'agent.minimum_version' => false,
    ];

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', SystemSetting::class) ?? false;
    }

    public function mount(): void
    {
        // Access is enforced by CanAuthorizeAccess, which calls canAccess() on
        // mount and again on every Livewire hydration.
        //
        // Driven from KEYS rather than a hand-written list. The two had drifted:
        // three settings were saved but never read back, so they showed blank
        // and the next save overwrote them with nothing. A key added to one
        // list and forgotten in the other is now impossible.
        $values = collect(self::KEYS)
            // A stored secret is never read back into the form. Blank means
            // "keep what is stored", which save() honours.
            ->map(fn (bool $encrypted, string $key) => $encrypted ? null : SystemSetting::read($key))
            ->all();

        // Undotted, because a field named relay.endpoint binds to nested state.
        // Passing the dotted keys straight to fill() set literal array keys
        // that no field ever read, so the page rendered empty however much was
        // stored — and saving then wrote null over everything left untouched.
        $this->getSchema('form')?->fill(Arr::undot($values));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Relay')
                    ->description('Used when two devices cannot reach each other directly. Configured here and monitored by Laravel; packet relaying itself happens in the relay service, never in PHP.')
                    ->schema([
                        TextInput::make('relay.endpoint')
                            ->label('Relay endpoint')
                            ->placeholder('relay.example.com:3478')
                            ->maxLength(255)
                            ->rule(new HostPort)
                            ->helperText('UDP address agents send relayed traffic and STUN requests to. A host and port, not a URL.'),

                        TextInput::make('relay.health_url')
                            ->label('Relay health URL')
                            ->url()
                            ->placeholder('http://relay.example.com:3479')
                            ->maxLength(255)
                            ->helperText('HTTP address this panel polls for relay status.'),

                        TextInput::make('relay.shared_secret')
                            ->label('Relay shared secret')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->helperText(
                                SystemSetting::query()->whereKey('relay.shared_secret')->exists()
                                    ? 'A secret is stored. Leave blank to keep it. Devices never receive this — each gets a token derived from it.'
                                    : 'No secret stored yet. Devices never receive it directly.'
                            ),
                    ])->columns(1),

                Section::make('Agents')->schema([
                    TextInput::make('agent.minimum_version')
                        ->label('Minimum agent version')
                        ->placeholder('0.1.0')
                        ->maxLength(32)
                        ->helperText('Devices running an agent older than this are badged on the device list, with a filter to show only those. Leave blank to flag nothing.'),

                    TextInput::make('agent.github_repo')
                        ->label('Release repository')
                        ->placeholder('owner/repository')
                        ->maxLength(255)
                        ->helperText('Where the installer fetches agent builds from. Required for one-line install.'),

                    TextInput::make('agent.release_tag')
                        ->label('Release tag')
                        ->placeholder('latest')
                        ->maxLength(64)
                        ->helperText('Pin devices to a version, or leave blank to track the newest release.'),

                    TextInput::make('agent.github_token')
                        ->label('Release access token')
                        ->password()
                        ->revealable()
                        ->maxLength(255)
                        ->helperText(
                            SystemSetting::query()->whereKey('agent.github_token')->exists()
                                ? 'A token is stored. Leave blank to keep it. Devices never receive it — the panel resolves downloads for them.'
                                : 'A read-only token for the repository above. Needed only because it is private.'
                        ),
                ])->columns(1),
                // One column at the root. Filament otherwise applies columns(2)
                // to a form schema that has not set its own, which lays the
                // sections out two abreast instead of each spanning the page.
            ])
            ->columns(1)
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->getSchema('form')?->getState() ?? [];
        $changed = [];

        foreach (self::KEYS as $key => $encrypted) {
            $value = data_get($data, $key);

            // An empty secret means "keep what is stored", so it is skipped
            // rather than overwriting a real secret with nothing.
            if ($encrypted && blank($value)) {
                continue;
            }

            SystemSetting::write($key, $value, $encrypted);

            // Only the key name is recorded; the recorder redacts values, and
            // secrets are never described here in the first place.
            $changed[] = $key;
        }

        app(AuditRecorder::class)->record(
            AuditAction::SettingChanged,
            changes: ['after' => ['keys' => $changed]],
        );

        Notification::make()->title('Settings saved')->success()->send();
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Save settings')
                ->submit('save'),
        ];
    }
}
