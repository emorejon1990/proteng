<?php

namespace App\Filament\Shared\Resources;

use App\Filament\Manager\Resources\InvoiceResource;
use App\Filament\Shared\Resources\InstallationResource\Pages;
use App\Models\Customer;
use App\Models\Equipment;
use App\Services\InstallationService;
use App\Models\Installation;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class InstallationResource extends Resource
{
    protected static ?string $model = Installation::class;

    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRol(['Admin', 'Manager', 'Inst_Manager']) ?? false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Installation')
                ->columns(2)
                ->schema([
                    Select::make('equipment_id')
                        ->label('Equipment')
                        ->relationship('equipment', 'model', fn (Builder $query) => $query->with('catalogModel.brand', 'owner'))
                        ->getOptionLabelFromRecordUsing(fn (Equipment $record): string => $record->selectionLabel())
                        ->searchable(['brand', 'model', 'identifier'])
                        ->preload()
                        ->live()
                        ->required()
                        ->afterStateUpdated(function (?int $state, Set $set, string $operation): void {
                            if ($operation !== 'create' || ! $state) {
                                return;
                            }

                            $equipment = Equipment::find($state);
                            if ($equipment?->customer_id) {
                                $set('customer_id', $equipment->customer_id);
                                $set('customer_quickbooks_id', $equipment->owner?->quickbooks_id);
                            }
                            $set('steps', $equipment ? app(InstallationService::class)->templateStepData($equipment) : []);
                        }),

                    Select::make('customer_id')
                        ->label('Customer')
                        ->relationship('customer', 'display_name')
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required()
                        ->afterStateUpdated(function (?int $state, Set $set): void {
                            $quickbooksId = Customer::query()->find($state)?->quickbooks_id;
                            $set('customer_quickbooks_id', $quickbooksId);
                        }),

                    TextInput::make('customer_quickbooks_id')
                        ->label('Customer QuickBooks ID')
                        ->disabled()
                        ->dehydrated()
                        ->maxLength(255),

                    Select::make('inst_manager_user_id')
                        ->label('Installation Manager')
                        ->options(fn () => User::query()
                            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['Inst_Manager', 'Manager', 'Admin']))
                            ->orderBy('name')
                            ->pluck('name', 'id'))
                        ->searchable()
                        ->preload()
                        ->required(),

                    Select::make('worker_ids')
                        ->label('Workers')
                        ->multiple()
                        ->minItems(1)
                        ->afterStateHydrated(function (Select $component, ?Installation $record) {
                            if ($record) {
                                $component->state($record->workers->modelKeys());
                            }
                        })
                        ->getOptionLabelsUsing(fn (array $values, ?Installation $record) => User::whereKey($values)
                            ->where(fn ($query) => $query->installationWorkers()
                                ->orWhereIn('id', $record?->workers->modelKeys() ?? []))
                            ->pluck('name', 'id')->all())
                        ->options(fn () => User::installationWorkers()
                            ->orderBy('name')
                            ->pluck('name', 'id'))
                        ->searchable()
                        ->preload()
                        ->required(),

                    DateTimePicker::make('performed_at')
                        ->seconds(false),

                    Select::make('status')
                        ->options([
                            'draft' => 'Draft',
                            'scheduled' => 'Scheduled',
                            'in_progress' => 'In Progress',
                            'completed' => 'Done (completed)',
                            'canceled' => 'Canceled',
                        ])
                        ->default('draft')
                        ->required(),
                ]),

            Section::make('Installed products')
                ->visibleOn('view')
                ->schema([
                    Placeholder::make('installed_products')->hiddenLabel()
                        ->content(fn (?Installation $record) => view('filament.installations.installed-products', [
                            'installedProducts' => $record?->installedProductHistory()->withTraceabilityDetails()->get() ?? collect(),
                        ])),
                ]),

            Section::make('Steps')
                ->schema([
                    Repeater::make('steps')
                        ->relationship()
                        ->mutateRelationshipDataBeforeSaveUsing(fn (array $data) => array_intersect_key($data, array_flip(['is_done', 'notes'])))
                        ->columns(2)
                        ->collapsible()
                        ->reorderable(false)
                        ->addable(false)
                        ->deletable(false)
                        ->defaultItems(0)
                        ->schema([
                            TextInput::make('title')
                                ->required()
                                ->disabled()
                                ->dehydrated(true),

                            TextInput::make('sort_order')
                                ->numeric()
                                ->disabled()
                                ->dehydrated(true),

                            Textarea::make('description')
                                ->rows(2)
                                ->columnSpanFull()
                                ->disabled()
                                ->dehydrated(true),

                            Toggle::make('is_required')
                                ->disabled()
                                ->dehydrated(true),

                            Toggle::make('is_done')
                                ->label('Done'),

                            DateTimePicker::make('done_at')
                                ->seconds(false)
                                ->disabled()
                                ->dehydrated(true),

                            // FileUpload::make('img')
                            //     ->image()
                            //     ->disk('public')
                            //     ->visibility('public')
                            //     ->required()
                            //     ->disabled()
                            //     ->dehydrated(true),

                            TextInput::make('img')
                                ->disabled()
                                ->dehydrated(true),

                            Textarea::make('notes')
                                ->rows(3)
                                ->columnSpanFull(),
                        ]),
                ])
                ->collapsed()
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('workers'))
            ->columns([
                // Tables\Columns\TextColumn::make('id')->sortable(),
                Tables\Columns\TextColumn::make('customer.display_name')->label('Customer')->searchable(),
                Tables\Columns\TextColumn::make('equipment.model')->label('Equipment')->searchable(),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('instManager.name')->label('Inst. Manager'),
                Tables\Columns\TextColumn::make('workers.name')->label('Workers')->listWithLineBreaks(),
                // Tables\Columns\TextColumn::make('created_at')->dateTime('m/d/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('performed_at')->dateTime('m/d/Y H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'scheduled' => 'Scheduled',
                        'in_progress' => 'In Progress',
                        'completed' => 'Done (completed)',
                        'canceled' => 'Canceled',
                    ]),
                // Filter::make('created_at')
                //     ->form([
                //         DatePicker::make('from'),
                //         DatePicker::make('until'),
                //     ])
                //     ->query(function (Builder $query, array $data): Builder {
                //         return $query
                //             ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                //             ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));
                //     }),
                Filter::make('performed_at')
                    ->form([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('performed_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('performed_at', '<=', $date));
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('viewInvoice')->label('View Invoice')
                    ->visible(fn (Installation $record) => in_array(InvoiceResource::class, Filament::getCurrentPanel()->getResources(), true) && InvoiceResource::canAccess() && $record->workOrder?->invoice && InvoiceResource::canView($record->workOrder->invoice))
                    ->url(fn (Installation $record) => in_array(InvoiceResource::class, Filament::getCurrentPanel()->getResources(), true) && InvoiceResource::canAccess() && $record->workOrder?->invoice && InvoiceResource::canView($record->workOrder->invoice)
                        ? InvoiceResource::getUrl('index', ['tableSearch' => $record->workOrder->invoice->quickbooks_id]) : null),
                Tables\Actions\ViewAction::make()->modalWidth(MaxWidth::SevenExtraLarge),
                Tables\Actions\EditAction::make()->modalWidth(MaxWidth::SevenExtraLarge),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInstallations::route('/'),
            'create' => Pages\CreateInstallation::route('/create'),
            'view' => Pages\ViewInstallation::route('/{record}'),
            'edit' => Pages\EditInstallation::route('/{record}/edit'),
        ];
    }
}
