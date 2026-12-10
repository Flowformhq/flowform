<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLogs\Tables;

use App\Models\AuditLog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AuditLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('action')
                    ->badge()
                    ->searchable(),
                TextColumn::make('user.email')
                    ->label('By')
                    ->placeholder('System')
                    ->searchable(),
                TextColumn::make('auditable_type')
                    ->label('Record')
                    ->formatStateUsing(fn (AuditLog $record): string => class_basename((string) $record->auditable_type).' #'.$record->auditable_id)
                    ->placeholder('-'),
                TextColumn::make('details')
                    ->state(fn (AuditLog $record): string => json_encode($record->details, JSON_UNESCAPED_SLASHES) ?: '')
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('ip_address')
                    ->label('IP')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->options(fn (): array => AuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
            ]);
    }
}
