<?php

namespace App\Filament\Shared\Resources;

use App\Filament\Shared\Resources\HistoryResource\Pages;
use App\Models\History;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class HistoryResource extends Resource
{
    protected static ?string $model = History::class;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Products History';

    protected static ?string $pluralModelLabel = 'History';

    protected static ?string $modelLabel = 'Register';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Número de serie del producto
                TextColumn::make('product.serial')
                    ->label('Product (Serial)')
                    ->searchable()
                    ->sortable(),

                // Tipo de proceso
                TextColumn::make('process')
                    ->label('Process')
                    ->searchable()
                    ->sortable(),

                // Ubicación
                TextColumn::make('location')
                    ->label('Location')
                    ->searchable(),

                // Fecha del evento
                TextColumn::make('date')
                    ->dateTime('d/m/Y')
                    ->label('Date')
                    ->sortable(),

                // Usuario que realizó el cambio
                TextColumn::make('user.name')
                    ->label('User')
                    ->placeholder(fn ($record) => ($record?->metadata['automatic'] ?? false) ? 'Sistema' : '—')
                    ->sortable(),

                // Descripción del proceso
                TextColumn::make('description')
                    ->label('Description')
                    ->limit(50),
            ])->defaultSort('date', 'desc')
            ->filters([
                SelectFilter::make('product_id')
                    ->relationship('product', 'serial')
                    ->searchable()
                    ->label('Product'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->form([])
                    ->modalHeading(fn (History $record): string => 'Product History — Serial: '.($record->product?->serial ?? 'Unavailable'))
                    ->modalContent(fn (History $record) => view('filament.shared.product-history', [
                        'events' => History::query()
                            ->where('products_id', $record->products_id)
                            ->orderBy('date')
                            ->orderBy('id')
                            ->get(['id', 'date', 'process', 'description']),
                    ])),
                Tables\Actions\EditAction::make()
                    ->form([
                        Forms\Components\Textarea::make('description')->required()->rows(5),
                    ])
                    ->before(fn (History $record) => Gate::authorize('update', $record)),
                Tables\Actions\DeleteAction::make()
                    ->before(fn (History $record) => Gate::authorize('delete', $record)),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->before(fn () => Gate::authorize('deleteAny', History::class)),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHistories::route('/'),
        ];
    }
}
