<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

// The sidebar counts use whereDoesntHave('children') on every page; without
// this index each counted issue scanned the whole issues table.
it('indexes issues by parent', function () {
    $columns = collect(Schema::getIndexes('issues'))->pluck('columns');

    expect($columns)->toContain(['parent_id']);
});
