<?php

declare(strict_types=1);

namespace App\Filament\Resources\Steps\RelationManagers;

use App\Models\Step;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class BranchingRulesRelationManager extends RelationManager
{
    protected static string $relationship = 'branchingRules';

    protected static ?string $title = 'Branching Rules';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user instanceof User && $ownerRecord instanceof Step
            && ($user->is_admin || $ownerRecord->form()->where('user_id', $user->id)->exists());
    }

    public function form(Schema $schema): Schema
    {
        /** @var Step $step */
        $step = $this->getOwnerRecord();

        return $schema
            ->components([
                Select::make('depends_on_field_id')
                    ->label('When field')
                    ->helperText('Skip rules can use fields from earlier steps; jump rules can also use this step\'s fields.')
                    ->options(fn (Get $get): array => $step->branchFields($get('action'))->pluck('label', 'id')->all())
                    ->in(fn (Get $get): array => $step->branchFields($get('action'))->pluck('id')->all())
                    ->required()
                    ->searchable(),
                Select::make('operator')
                    ->options([
                        'equals' => 'Equals',
                        'not_equals' => 'Not Equals',
                        'contains' => 'Contains',
                        'greater_than' => 'Greater Than',
                        'less_than' => 'Less Than',
                        'in' => 'In (comma-separated)',
                        'not_in' => 'Not In (comma-separated)',
                        'empty' => 'Is Empty',
                        'not_empty' => 'Is Not Empty',
                    ])
                    ->required()
                    ->live(),
                TextInput::make('value')
                    ->maxLength(255)
                    ->required(fn (Get $get): bool => ! in_array($get('operator'), ['empty', 'not_empty'], true))
                    ->hidden(fn (Get $get): bool => in_array($get('operator'), ['empty', 'not_empty'], true)),
                Select::make('action')
                    ->options([
                        'jump_to' => 'Jump to step (on advance)',
                        'skip' => 'Skip this step',
                    ])
                    ->required()
                    ->default('jump_to')
                    ->live(),
                Select::make('target_step_id')
                    ->label('Target step')
                    ->options(fn (): array => $step->forwardSteps()->get()
                        ->mapWithKeys(fn (Step $target): array => [$target->id => "{$target->step_number}. {$target->title}"])
                        ->all())
                    ->in(fn (): array => $step->forwardSteps()->pluck('id')->all())
                    ->required(fn (Get $get): bool => $get('action') === 'jump_to')
                    ->hidden(fn (Get $get): bool => $get('action') !== 'jump_to'),
                TextInput::make('order')
                    ->helperText('Lower numbers are checked first; the first matching jump wins.')
                    ->integer()
                    ->minValue(0)
                    ->default(0)
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        $withHiddenFieldsCleared = fn (array $data): array => $data + ['value' => null, 'target_step_id' => null];

        return $table
            ->columns([
                TextColumn::make('order')->sortable(),
                TextColumn::make('dependsOnField.label')->label('When field'),
                TextColumn::make('operator'),
                TextColumn::make('value')->placeholder('—'),
                TextColumn::make('action')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'skip' ? 'warning' : 'info'),
                TextColumn::make('targetStep.title')->label('Target step')->placeholder('—'),
            ])
            ->defaultSort('order')
            ->headerActions([
                CreateAction::make()->mutateDataUsing($withHiddenFieldsCleared),
            ])
            ->recordActions([
                EditAction::make()->mutateDataUsing($withHiddenFieldsCleared),
                DeleteAction::make(),
            ]);
    }
}
