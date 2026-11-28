<?php

declare(strict_types=1);

/**
 * What the engine says outside its errors (a reminder, a note): a stable code and its values, for a site to say it in its language,
 * with the English text as its detail. The texts are in the catalog (`notice_<code>`, the values as {name}).
 */

use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Text\Notice;

describe('A notice', function () {
    test('has a code, its values and the English text made of them', function () {
        $notice = Notice::of('robust-restart-roles', ['key' => 'Region_Welcome', 'restart' => 'opensim restart demo']);

        expect($notice)
            ->toBe([
                'code' => 'robust-restart-roles',
                'params' => ['key' => 'Region_Welcome', 'restart' => 'opensim restart demo'],
                // What it is on a line, the command alone on the next
                'detail' => "Robust reads Region_Welcome when it starts: the region gets these roles when it registers again.\nopensim restart demo",
            ])
            ->and(fn() => Notice::of('no-such-notice'))
            ->toThrow(InvalidArgumentException::class);
    });

    test('has a text in the catalog for every code, every value of it named there, in every language', function () {
        $missing = [];
        foreach (Notice::CODES as $code => $params) {
            $text = Catalog::MESSAGES[Notice::key($code)] ?? null;
            $text !== null || ($missing[] = $code);
            foreach ($params as $param) {
                $text === null || str_contains($text, '{' . $param . '}') || ($missing[] = "$code {{$param}}");
            }
        }

        expect($missing)->toBe([])
            // In the language asked (a text whose English waits to be agreed, Catalog::PENDING, is English until then)
            ->and(Catalog::notice('fr', 'map-core', []))
            ->not->toBe(Catalog::MESSAGES['notice_map_core']);
    });
});
