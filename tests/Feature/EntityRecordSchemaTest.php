<?php

use Illuminate\Support\Facades\Schema;

test('a fresh schema cascades submission deletes to entity records', function () {
    $foreignKey = collect(Schema::getForeignKeys('entity_records'))->firstWhere('columns', ['submission_id']);

    expect($foreignKey)->not->toBeNull()
        ->and($foreignKey['foreign_table'])->toBe('submissions')
        ->and($foreignKey['foreign_columns'])->toBe(['id'])
        ->and($foreignKey['on_delete'])->toBe('cascade');
});
