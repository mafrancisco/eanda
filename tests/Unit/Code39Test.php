<?php

use App\Support\Code39;

const CODE39_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. *';

/** n = narrow, w = wide, written bar first as in the Code 39 standard. */
function pattern(string $char): string
{
    return implode('', array_map(fn ($w) => $w === 3 ? 'w' : 'n', Code39::elements($char)));
}

it('encodes characters with the standard patterns', function (string $char, string $expected) {
    expect(pattern($char))->toBe($expected);
})->with([
    ['0', 'nnnwwnwnn'], ['1', 'wnnwnnnnw'], ['5', 'wnnwwnnnn'], ['9', 'nnwwnnwnn'],
    ['A', 'wnnnnwnnw'], ['J', 'nnnnwwwnn'], ['K', 'wnnnnnnww'], ['T', 'nnnnwnwwn'],
    ['U', 'wwnnnnnnw'], ['Z', 'nwwnwnnnn'], ['-', 'nwnnnnwnw'], ['.', 'wwnnnnwnn'],
    [' ', 'nwwnnnwnn'], ['*', 'nwnnwnwnn'],
]);

it('gives every character nine elements with exactly three wide and no duplicates', function () {
    $seen = [];

    foreach (str_split(CODE39_CHARS) as $char) {
        $elements = Code39::elements($char);
        expect($elements)->toHaveCount(9)->and(count(array_filter($elements, fn ($w) => $w === 3)))->toBe(3);
        $seen[] = pattern($char);
    }

    expect(array_unique($seen))->toHaveCount(strlen(CODE39_CHARS));
});

it('lays out start and stop characters, gaps and bars', function () {
    $layout = Code39::layout('AB');
    $characters = 4; // *, A, B, *

    // Each character is 6 narrow + 3 wide elements (15 modules), with a 1 module gap between characters.
    expect($layout['width'])->toBe($characters * 15 + ($characters - 1))
        ->and($layout['bars'])->toHaveCount($characters * 5)
        ->and($layout['bars'][0])->toBe(['x' => 0, 'w' => 1]);
});

it('renders an SVG with one rect per bar and escapes the label', function () {
    $svg = Code39::svg('AAA-RJ-261201-0007');

    expect($svg)->toStartWith('<svg')->and(substr_count($svg, '<rect'))->toBe((strlen('AAA-RJ-261201-0007') + 2) * 5)
        ->and($svg)->toContain('aria-label="Barcode AAA-RJ-261201-0007"');
});

it('rejects text it cannot encode', function (string $text) {
    expect(Code39::supports($text))->toBeFalse();
    Code39::layout($text);
})->with(['lowercase', 'a-b', 'has*star-no?', '', 'é'])->throws(InvalidArgumentException::class);
