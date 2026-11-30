<?php

declare(strict_types=1);

/**
 * The time of an event in the list of the search: short (the day, the short month, the time on 24 hours), declared on its column
 * so that every site draws it the same.
 */

use W4OS\Engine\Models\Event;

describe('The time of an event in its list', function () {
    test('is a date and time column of the short format, the detail keeping its full date', function () {
        $columns = array_column(Event::listing()->document()['columns'] ?? [], null, 'name');

        expect($columns['date'])->toMatchArray(['type' => 'datetime', 'format' => 'short']);
    });
});
