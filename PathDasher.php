<?php

namespace Surface\Drawing;

use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\PathVerb;

/**
 * Cuts a path into its dashes: each sub-path is flattened to lines within 0.1 of a unit and walked
 * along the dash pattern, and every "on" length becomes an open sub-path. The pattern starts over
 * at each sub-path, as Cairo, Skia and SVG do, and a closed sub-path whose first and last dashes
 * are both "on" joins them into one piece.
 */
class PathDasher
{
    /**
     * @param list<float> $dashes
     */
    public static function dash(Path $path, array $dashes, float $offset = 0.0): Path
    {
        $pattern = static::pattern($dashes);

        if (empty($pattern)) {
            return $path;
        }

        $builder = new PathBuilder();

        foreach (static::subPaths($path) as [$points, $closed]) {
            static::dashSubPath($builder, $points, $closed, $pattern, $offset);
        }

        return $builder->path();
    }

    /**
     * The dash pattern as used: an odd count is repeated once, and a pattern with a negative entry
     * or no length draws the path undashed, which is an empty list here.
     *
     * @param list<float> $dashes
     * @return list<float>
     */
    public static function pattern(array $dashes): array
    {
        if (empty($dashes)) {
            return [];
        }

        $total = 0.0;

        foreach ($dashes as $dash) {
            if ($dash < 0.0) {
                return [];
            }

            $total += $dash;
        }

        if ($total <= 0.0) {
            return [];
        }

        $pattern = array_map(fn($dash) => (float) $dash, array_values($dashes));

        return count($pattern) % 2 === 1 ? array_merge($pattern, $pattern) : $pattern;
    }

    /**
     * Each sub-path as a flat list of points, with whether it was closed. A closed sub-path ends
     * on its own first point.
     *
     * @return list<array{0: list<array{0: float, 1: float}>, 1: bool}>
     */
    protected static function subPaths(Path $path): array
    {
        $sub_paths = [];
        $points = [];
        $index = 0;
        $coordinates = $path->points;

        foreach ($path->verbs as $verb) {
            if ($verb === PathVerb::MOVE->value) {
                if (count($points) > 1) {
                    $sub_paths[] = [$points, false];
                }

                $points = [[$coordinates[$index], $coordinates[$index + 1]]];
                $index += 2;
            } elseif ($verb === PathVerb::LINE->value) {
                $points[] = [$coordinates[$index], $coordinates[$index + 1]];
                $index += 2;
            } elseif ($verb === PathVerb::CUBIC->value) {
                $start = end($points);
                $start = $start === false ? [$coordinates[$index], $coordinates[$index + 1]] : $start;

                foreach (static::flattenCubic(
                    $start,
                    [$coordinates[$index], $coordinates[$index + 1]],
                    [$coordinates[$index + 2], $coordinates[$index + 3]],
                    [$coordinates[$index + 4], $coordinates[$index + 5]],
                ) as $point) {
                    $points[] = $point;
                }

                $index += 6;
            } elseif ($verb === PathVerb::CLOSE->value) {
                if (!empty($points)) {
                    $first = $points[0];
                    $points[] = $first;
                    $sub_paths[] = [$points, true];
                    $points = [$first];
                }
            }
        }

        if (count($points) > 1) {
            $sub_paths[] = [$points, false];
        }

        return $sub_paths;
    }

    /**
     * The cubic's points after its start, enough that no line strays more than 0.1 of a unit from
     * the curve (Wang's formula).
     *
     * @param array{0: float, 1: float} $p0
     * @param array{0: float, 1: float} $p1
     * @param array{0: float, 1: float} $p2
     * @param array{0: float, 1: float} $p3
     * @return list<array{0: float, 1: float}>
     */
    protected static function flattenCubic(array $p0, array $p1, array $p2, array $p3): array
    {
        $ddx = max(abs($p0[0] - 2.0 * $p1[0] + $p2[0]), abs($p1[0] - 2.0 * $p2[0] + $p3[0]));
        $ddy = max(abs($p0[1] - 2.0 * $p1[1] + $p2[1]), abs($p1[1] - 2.0 * $p2[1] + $p3[1]));
        $deviation = sqrt($ddx * $ddx + $ddy * $ddy);
        $steps = (int) min(1024, max(1, ceil(sqrt(0.75 * $deviation / 0.1))));
        $points = [];

        for ($step = 1; $step <= $steps; $step++) {
            $t = $step / $steps;
            $u = 1.0 - $t;
            $a = $u * $u * $u;
            $b = 3.0 * $u * $u * $t;
            $c = 3.0 * $u * $t * $t;
            $d = $t * $t * $t;

            $points[] = [
                $a * $p0[0] + $b * $p1[0] + $c * $p2[0] + $d * $p3[0],
                $a * $p0[1] + $b * $p1[1] + $c * $p2[1] + $d * $p3[1],
            ];
        }

        return $points;
    }

    /**
     * @param list<array{0: float, 1: float}> $points
     * @param list<float> $pattern
     */
    protected static function dashSubPath(
        PathBuilder $builder,
        array $points,
        bool $closed,
        array $pattern,
        float $offset,
    ): void {
        $length = array_sum($pattern);
        $phase = fmod($offset, $length);
        $phase = $phase < 0.0 ? $phase + $length : $phase;
        $dash = 0;

        // A zero-length entry is passed over only when the offset lies beyond it, so a zero "on"
        // dash at the very start still draws its dot.
        while ($pattern[$dash] > 0.0 ? $phase >= $pattern[$dash] : $phase > 0.0) {
            $phase -= $pattern[$dash];
            $dash = ($dash + 1) % count($pattern);
        }

        $remaining = $pattern[$dash] - $phase;
        $starts_on = $dash % 2 === 0;
        $pieces = [];
        $piece = $starts_on ? [$points[0]] : [];
        $broke = false;

        for ($index = 1; $index < count($points); $index++) {
            $from = $points[$index - 1];
            $to = $points[$index];
            $segment = hypot($to[0] - $from[0], $to[1] - $from[1]);
            $walked = 0.0;

            while ($segment - $walked > $remaining) {
                $walked += $remaining;
                $t = $walked / $segment;
                $at = [$from[0] + ($to[0] - $from[0]) * $t, $from[1] + ($to[1] - $from[1]) * $t];

                if ($dash % 2 === 0) {
                    $piece[] = $at;
                    $pieces[] = $piece;
                    $piece = [];
                    $broke = true;
                }

                $dash = ($dash + 1) % count($pattern);
                $remaining = $pattern[$dash];

                if ($dash % 2 === 0) {
                    $piece = [$at];

                    if ($remaining <= 0.0) {
                        $piece[] = $at;
                        $pieces[] = $piece;
                        $piece = [];
                        $dash = ($dash + 1) % count($pattern);
                        $remaining = $pattern[$dash];
                    }
                }
            }

            $remaining -= $segment - $walked;

            if ($dash % 2 === 0) {
                $piece[] = $to;
            }
        }

        $ends_on = $dash % 2 === 0 && count($piece) > 1;

        if ($closed && !$broke && $starts_on && $ends_on) {
            static::emit($builder, $piece, true);

            return;
        }

        if ($closed && $starts_on && $ends_on && !empty($pieces)) {
            $first = array_shift($pieces);
            $piece = array_merge($piece, array_slice($first, 1));
        }

        if (count($piece) > 1) {
            $pieces[] = $piece;
        }

        foreach ($pieces as $each) {
            static::emit($builder, $each, false);
        }
    }

    /**
     * @param list<array{0: float, 1: float}> $piece
     */
    protected static function emit(PathBuilder $builder, array $piece, bool $closed): void
    {
        $builder->moveTo($piece[0][0], $piece[0][1]);

        foreach (array_slice($piece, 1) as [$x, $y]) {
            $builder->lineTo($x, $y);
        }

        if ($closed) {
            $builder->close();
        }
    }
}
