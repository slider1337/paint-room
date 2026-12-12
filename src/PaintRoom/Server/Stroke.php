<?php

declare(strict_types=1);

namespace PaintRoom\Server;

final readonly class Stroke
{
    /**
     * @param 'pencil'|'brush'|'line'|'shape'|'eraser'|'fill'|'text' $tool
     * @param array{x: float, y: float} $start
     * @param array{x: float, y: float} $end
     */
    private function __construct(public string $tool, public array $start, public array $end)
    {
    }

    public static function parse(mixed $data): ?self
    {
        if (!is_array($data) || !in_array($data['type'] ?? null, ['pencil','brush','line','shape','eraser','fill','text'], true)) {
            return null;
        }
        $start = self::point($data['positionStart'] ?? null);
        $end = self::point($data['positionEnd'] ?? null);
        return $start && $end ? new self($data['type'], $start, $end) : null;
    }

    /** @return array{x: float, y: float}|null */
    public static function point(mixed $point): ?array
    {
        if (!is_array($point)) {
            return null;
        }
        $x = $point['x'] ?? null;
        $y = $point['y'] ?? null;
        if ((!is_int($x) && !is_float($x)) || (!is_int($y) && !is_float($y))
            || !is_finite($x) || !is_finite($y)
        ) {
            return null;
        }
        return ['x' => (float) $x, 'y' => (float) $y];
    }
}
