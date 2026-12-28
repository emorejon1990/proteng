<?php

namespace App\Filament\Shared\Resources;

use App\Filament\Shared\Resources\EquipmentReviewResource\Pages;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentReview;
use App\Models\Invoice;
use App\Services\EquipmentReviewService;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EquipmentReviewResource extends Resource
{
    protected static ?string $model = EquipmentReview::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(! Gate::allows('supervise', EquipmentReview::class),
            fn (Builder $query) => $query->where('technician_id', auth()->id()));
    }

    public static function form(Form $form): Form
    {
        $record = $form->getRecord();
        if (! $record) {
            return $form->schema([
                Select::make('customer_id')->label('Customer')->relationship('customer', 'display_name')
                    ->searchable()->required()->live()->afterStateUpdated(fn (Set $set) => [$set('equipment_id', null), $set('invoice_id', null)]),
                Select::make('equipment_id')->label('Equipment')->required()->searchable()
                    ->options(fn (Get $get) => Equipment::where('customer_id', $get('customer_id'))->whereNotNull('customer_id')
                        ->with('catalogModel.brand', 'owner')->orderBy('id')->get()
                        ->mapWithKeys(fn (Equipment $equipment) => [$equipment->id => $equipment->selectionLabel()])),
                DatePicker::make('visited_on')->label('Visit date')->default(today())->required(),
                static::invoiceField(),
            ]);
        }

        $sections = [
            Section::make('Visit')->schema([
                Placeholder::make('equipment')->content(fn () => $record->equipment_label),
                Placeholder::make('customer')->content(fn () => $record->customer->display_name),
                Placeholder::make('visit_date')->content(fn () => $record->visited_on->toDateString()),
                Placeholder::make('technician')->content(fn () => $record->technician->name),
                Placeholder::make('closed')->label('Closure')->content(fn () => $record->closed_at
                    ? $record->closed_at->toDateTimeString().' / '.$record->closer->name : 'In progress'),
                Placeholder::make('progress')->content(function () use ($record) {
                    $items = $record->items()->get();
                    return $items->filter(fn ($item) => EquipmentReviewService::complete($item->findings ?? [], EquipmentReviewService::PRODUCT))->count()
                        .' / '.$items->count().' products reviewed';
                }),
                Textarea::make('notes')->columnSpanFull(),
            ])->columns(2),
        ];

        foreach ($record->items()->orderBy('id')->get() as $item) {
            $section = [
                Placeholder::make('installed_'.$item->id)->label('Installed on')->content($item->installed_on?->toDateString() ?? 'Unavailable'),
                ...static::checkFields($record, 'items.'.$item->id, EquipmentReviewService::PRODUCT),
            ];
            if ($item->replacement_serial) {
                $section[] = Placeholder::make('replacement_'.$item->id)->label('Replacement')
                    ->content(function () use ($item) {
                        $receivedAt = $item->fresh()->received_at;

                        return $item->replacement_serial.' / '.$item->replacement_reason.' / '.$item->replaced_at->toDateTimeString()
                            .' / '.($receivedAt ? 'Received for evaluation '.$receivedAt->toDateTimeString() : 'Removed in field; pending office receipt');
                    });
            } else {
                $section[] = Actions::make([
                    Actions\Action::make('replace_'.$item->id)->label('Record replacement')
                        ->visible(fn (string $operation) => $operation === 'edit')
                        ->modalDescription('Save a defect in THIA content or physical condition before recording a replacement.')
                        ->form([Checkbox::make('confirmed')->label('I confirm that the THIA product must be removed')->accepted(),
                            TextInput::make('serial')->label('New serial')->required()->maxLength(255),
                            Textarea::make('reason')->label('Reason for removal')->required()->maxLength(2000)])
                        ->action(function (array $data, Actions\Action $action) use ($record, $item) {
                            try {
                                app(EquipmentReviewService::class)->replace(auth()->user(), $record, $item->id, $data['serial'], $data['reason'], (bool) $data['confirmed']);
                            } catch (ValidationException $exception) {
                                Notification::make()->title($exception->getMessage())->danger()->send();
                                $action->halt();
                            }
                            $action->getLivewire()->redirect(static::getUrl('edit', ['record' => $record]));
                        }),
                ]);
            }
            $sections[] = Section::make($item->product_model.' / '.$item->serial)->schema($section)->collapsible();
        }

        $sections[] = Section::make('THIA electrical installation')->description('Record results from physical checks performed on site.')
            ->schema([
                Select::make('electrical_present')->label('Electrical installation')->options([1 => 'Present', 0 => 'Not applicable'])->live(),
                Select::make('sound_present')->label('Sound installed')->options([1 => 'Yes', 0 => 'No'])->live()
                    ->visible(fn (Get $get) => (bool) $get('electrical_present')),
                ...static::checkFields($record, 'electrical_findings', EquipmentReviewService::ELECTRICAL, true),
            ])->collapsible();

        return $form->schema($sections);
    }

    public static function fillReview(EquipmentReview $record, array $data): array
    {
        $data['items'] = $record->items()->get()->mapWithKeys(fn ($item) => [$item->id => $item->findings ?? []])->all();
        foreach (['electrical_present', 'sound_present'] as $key) {
            $data[$key] = $record->$key === null ? null : (int) $record->$key;
        }

        return $data;
    }

    public static function invoiceField(?int $customerId = null): Select
    {
        return Select::make('invoice_id')->label('Local invoice')->searchable()
            ->visible(fn () => Gate::allows('viewAny', Invoice::class))
            ->getSearchResultsUsing(fn (string $search, Get $get) => Invoice::where('customer_id', $customerId ?? $get('customer_id'))
                ->whereNotNull('realm_id')->where('invoice_number', 'like', '%'.$search.'%')->with('customer')
                ->orderBy('invoice_number')->orderBy('id')->limit(25)->get()
                ->filter(fn (Invoice $invoice) => Gate::allows('view', $invoice))
                ->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => static::invoiceLabel($invoice)])->all())
            ->getOptionLabelUsing(function ($value) {
                $invoice = Invoice::find($value);
                return $invoice && Gate::allows('view', $invoice) ? static::invoiceLabel($invoice) : null;
            });
    }

    private static function invoiceLabel(Invoice $invoice): string
    {
        return $invoice->invoice_number.' / '.$invoice->customer?->display_name.' / #'.$invoice->id;
    }

    private static function checkFields(EquipmentReview $review, string $prefix, array $checks, bool $electrical = false): array
    {
        $fields = [];
        foreach ($checks as $key => $label) {
            $path = $prefix.'.'.$key;
            $states = ['pass' => 'Pass', 'defect' => 'Defect'];
            if (in_array($key, ['zip_ties', 'p_clamps'], true)) {
                $states['na'] = 'Not applicable';
            }
            $fields[] = Section::make($label)
                ->visible(fn (Get $get) => ! $electrical || ($get('electrical_present') && ($key !== 'sound' || $get('sound_present'))))
                ->schema([
                    Grid::make(2)->schema([
                        Select::make($path.'.found')->label('Found')->options($states),
                        Select::make($path.'.final')->label('Final')->options($states),
                    ]),
                    Textarea::make($path.'.action')->label('Action performed')->maxLength(2000),
                    Textarea::make($path.'.notes')->label('Defect / observations')->maxLength(4000),
                    FileUpload::make($path.'.photos')->label('Photos')->disk('local')->visibility('private')
                        ->directory('equipment-reviews/'.$review->id)->multiple()->maxFiles(5)->maxSize(5120)
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp']),
                ])->collapsible();
        }

        return $fields;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('id')->sortable(),
            Tables\Columns\TextColumn::make('visited_on')->date()->sortable(),
            Tables\Columns\TextColumn::make('customer.display_name')->label('Customer')->searchable(),
            Tables\Columns\TextColumn::make('equipment_label')->label('Equipment')->searchable(),
            Tables\Columns\TextColumn::make('technician.name'),
            Tables\Columns\TextColumn::make('invoice.invoice_number')->label('Invoice')
                ->visible(fn () => Gate::allows('viewAny', Invoice::class)),
            Tables\Columns\TextColumn::make('state')->getStateUsing(fn (EquipmentReview $record) => $record->closed_at ? 'Completed' : 'In progress')->badge(),
        ])->filters([
            Tables\Filters\SelectFilter::make('equipment_id')->label('Equipment history')->options(fn () => static::getEloquentQuery()
                ->orderBy('equipment_label')->pluck('equipment_label', 'equipment_id'))->searchable(),
            Tables\Filters\TernaryFilter::make('completed')->queries(
                true: fn (Builder $query) => $query->whereNotNull('closed_at'),
                false: fn (Builder $query) => $query->whereNull('closed_at'),
            ),
            Tables\Filters\Filter::make('field_returns')->label('Has field returns')
                ->query(fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->whereNotNull('replaced_at'))),
        ])->actions([Tables\Actions\ViewAction::make(), Tables\Actions\EditAction::make()])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEquipmentReviews::route('/'),
            'create' => Pages\CreateEquipmentReview::route('/create'),
            'view' => Pages\ViewEquipmentReview::route('/{record}'),
            'edit' => Pages\EditEquipmentReview::route('/{record}/edit'),
        ];
    }
}
