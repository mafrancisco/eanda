<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Code 39 barcode as inline SVG. Supports 0-9, A-Z, space, dash and dot,
 * which covers every job number. Scanners read it without configuration.
 *
 * Each character is nine elements (bar, space, bar, ...), three of them wide.
 * The table is generated from the standard's structure: two wide bars out of
 * five (ten combinations) plus one wide space out of four, in four groups.
 */
final class Code39
{
    /** Which two of the five bars are wide, for the ten characters of a group. */
    private const WIDE_BARS = [[0, 4], [1, 4], [0, 1], [2, 4], [0, 2], [1, 2], [3, 4], [0, 3], [1, 3], [2, 3]];

    /** Wide space number (1 to 4) => the group's characters, in WIDE_BARS order. */
    private const GROUPS = [2 => '1234567890', 3 => 'ABCDEFGHIJ', 4 => 'KLMNOPQRST', 1 => 'UVWXYZ-. *'];

    private const NARROW = 1;

    private const WIDE = 3;

    private const QUIET_ZONE = 10;

    public static function supports(string $text): bool
    {
        return $text !== '' && preg_match('/^[0-9A-Z\-. ]+$/', $text) === 1;
    }

    /**
     * Nine element widths (1 = narrow, 3 = wide) for one character, bar first.
     *
     * @return list<int>
     */
    public static function elements(string $char): array
    {
        foreach (self::GROUPS as $wideSpace => $chars) {
            $index = strpos($chars, $char);
            if ($index === false) {
                continue;
            }

            $elements = array_fill(0, 9, self::NARROW);
            foreach (self::WIDE_BARS[$index] as $bar) {
                $elements[$bar * 2] = self::WIDE;
            }
            $elements[$wideSpace * 2 - 1] = self::WIDE;

            return $elements;
        }

        throw new InvalidArgumentException("Code 39 cannot encode \"{$char}\".");
    }

    /**
     * Bars and total width in modules, including start and stop characters.
     *
     * @return array{bars: list<array{x: int, w: int}>, width: int}
     */
    public static function layout(string $text): array
    {
        if (! self::supports($text)) {
            throw new InvalidArgumentException('Code 39 supports digits, capital letters, space, dash and dot only.');
        }

        $x = 0;
        $bars = [];
        $chars = str_split('*'.$text.'*');

        foreach ($chars as $position => $char) {
            foreach (self::elements($char) as $i => $width) {
                if ($i % 2 === 0) {
                    $bars[] = ['x' => $x, 'w' => $width];
                }
                $x += $width;
            }
            if ($position < count($chars) - 1) {
                $x += self::NARROW; // gap between characters
            }
        }

        return ['bars' => $bars, 'width' => $x];
    }

    /** Scalable SVG. The caller sets the printed width with CSS. */
    public static function svg(string $text, int $height = 40): string
    {
        $layout = self::layout($text);
        $total = $layout['width'] + 2 * self::QUIET_ZONE;
        $rects = '';

        foreach ($layout['bars'] as $bar) {
            $rects .= sprintf('<rect x="%d" y="0" width="%d" height="%d"/>', $bar['x'] + self::QUIET_ZONE, $bar['w'], $height);
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="Barcode %s" fill="#000">%s</svg>',
            $total, $height, e($text), $rects,
        );
    }
}
