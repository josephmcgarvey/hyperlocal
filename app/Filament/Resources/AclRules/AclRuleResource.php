<?php

namespace App\Filament\Resources\AclRules;

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Filament\Resources\AclRules\Pages\CreateAclRule;
use App\Filament\Resources\AclRules\Pages\EditAclRule;
use App\Filament\Resources\AclRules\Pages\ListAclRules;
use App\Models\AclRule;
use App\Rules\AclSelector;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class AclRuleResource extends Resource
{
    protected static ?string $model = AclRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Policy';

    protected static ?string $navigationLabel = 'ACL rules';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Rule')
                ->description('Rules are evaluated in ascending position order. Traffic matching no enabled rule is denied.')
                ->schema([
                    Select::make('network_id')
                        ->label('Network')
                        ->relationship('network', 'name')
                        ->required()
                        ->preload()
                        ->searchable(),

                    TextInput::make('position')
                        ->numeric()
                        ->required()
                        ->default(10)
                        ->minValue(0)
                        ->helperText('Lower numbers are evaluated first.'),

                    Select::make('action')
                        ->options(AclAction::class)
                        ->required()
                        ->default(AclAction::Allow),

                    Toggle::make('enabled')->default(true),
                ])->columns(1),

            Section::make('Selectors')
                ->description('Use tag:<slug>, group:<slug>, device:<id>, or * for anything.')
                ->schema([
                    TagsInput::make('sources')
                        ->required()
                        ->placeholder('tag:laptops')
                        ->nestedRecursiveRules([
                            fn (Get $get) => new AclSelector($get('network_id')),
                        ]),

                    TagsInput::make('destinations')
                        ->required()
                        ->placeholder('tag:servers')
                        ->nestedRecursiveRules([
                            fn (Get $get) => new AclSelector($get('network_id')),
                        ]),
                ])->columns(1),

            Section::make('Ports')->schema([
                Select::make('protocol')
                    ->options(AclProtocol::class)
                    ->required()
                    ->default(AclProtocol::Any)
                    ->live(),

                TagsInput::make('ports')
                    ->helperText('Leave empty for all ports.')
                    ->placeholder('22')
                    ->visible(fn (Get $get) => self::protocolFrom($get('protocol'))?->supportsPorts() ?? false),

                TextInput::make('comment')
                    ->maxLength(255)
                    ->helperText('Why this rule exists.'),
            ])->columns(1),
            // One column at the root. Filament otherwise applies columns(2)
            // to a form schema that has not set its own, which lays the
            // sections out two abreast instead of each spanning the page.
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('position')->sortable()->alignRight(),
                TextColumn::make('action')->badge(),
                TextColumn::make('sources')->badge()->color('gray'),
                TextColumn::make('destinations')->badge()->color('gray'),
                TextColumn::make('protocol')->badge()->color('gray'),
                TextColumn::make('ports')->badge()->color('gray')->placeholder('any'),
                IconColumn::make('enabled')->boolean(),
                TextColumn::make('network.name')->sortable()->toggleable(),
                TextColumn::make('comment')->wrap()->toggleable()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('network')->relationship('network', 'name')->preload(),
                SelectFilter::make('action')->options(AclAction::class),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ])
            ->defaultSort('position')
            ->emptyStateHeading('No ACL rules')
            ->emptyStateDescription('With no rules, all traffic between devices is denied.');
    }

    /**
     * Resolve the protocol from live form state.
     *
     * The field holds an enum instance when it is showing its default or an
     * existing record, and a plain string once the user has picked something.
     * Casting an enum to string throws, so both shapes have to be handled.
     */
    private static function protocolFrom(mixed $state): ?AclProtocol
    {
        if ($state instanceof AclProtocol) {
            return $state;
        }

        return is_scalar($state) ? AclProtocol::tryFrom((string) $state) : null;
    }

    /**
     * @return array<string, string>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListAclRules::route('/'),
            'create' => CreateAclRule::route('/create'),
            'edit' => EditAclRule::route('/{record}/edit'),
        ];
    }
}
