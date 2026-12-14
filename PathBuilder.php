<?php

namespace Surface\Drawing;

use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\PathVerb;

/**
 * Builds frozen Path value objects using the four shared verbs, converting quadratics and circular
 * arcs into cubics with handle length 4/3 * tan(angle / 4).
 */
class PathBuilder
{
    /** @var list<int> */
    protected array $verbs = [];

    /** @var list<float> */
    protected array $points = [];

    protected bool $has_current = false;

    protected float $current_x = 0.0;

    protected float $current_y = 0.0;

    protected float $subpath_start_x = 0.0;

    protected float $subpath_start_y = 0.0;

    public function moveTo(float $x, float $y): static
    {
        $this->verbs[] = PathVerb::MOVE->value;
        $this->points[] = $x;
        $this->points[] = $y;

        $this->has_current = true;
        $this->current_x = $x;
        $this->current_y = $y;
        $this->subpath_start_x = $x;
        $this->subpath_start_y = $y;

        return $this;
    }

    public function lineTo(float $x, float $y): static
    {
        if (!$this->has_current) {
            return $this->moveTo($x, $y);
        }

        $this->verbs[] = PathVerb::LINE->value;
        $this->points[] = $x;
        $this->points[] = $y;

        $this->current_x = $x;
        $this->current_y = $y;

        return $this;
    }

    public function quadTo(float $cx, float $cy, float $x, float $y): static
    {
        if (!$this->has_current) {
            $this->moveTo($cx, $cy);
        }

        $cp1x = $this->current_x + (2.0 / 3.0) * ($cx - $this->current_x);
        $cp1y = $this->current_y + (2.0 / 3.0) * ($cy - $this->current_y);
        $cp2x = $x + (2.0 / 3.0) * ($cx - $x);
        $cp2y = $y + (2.0 / 3.0) * ($cy - $y);

        return $this->cubicTo($cp1x, $cp1y, $cp2x, $cp2y, $x, $y);
    }

    public function cubicTo(
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $x,
        float $y,
    ): static {
        if (!$this->has_current) {
            $this->moveTo($x1, $y1);
        }

        $this->verbs[] = PathVerb::CUBIC->value;
        $this->points[] = $x1;
        $this->points[] = $y1;
        $this->points[] = $x2;
        $this->points[] = $y2;
        $this->points[] = $x;
        $this->points[] = $y;

        $this->current_x = $x;
        $this->current_y = $y;

        return $this;
    }

    public function close(): static
    {
        if ($this->has_current) {
            $this->verbs[] = PathVerb::CLOSE->value;
            $this->current_x = $this->subpath_start_x;
            $this->current_y = $this->subpath_start_y;
        }

        return $this;
    }

    public function rect(float $x, float $y, float $width, float $height): static
    {
        return $this
            ->moveTo($x, $y)
            ->lineTo($x + $width, $y)
            ->lineTo($x + $width, $y + $height)
            ->lineTo($x, $y + $height)
            ->close();
    }

    public function roundRect(
        float $x,
        float $y,
        float $width,
        float $height,
        float $rx,
        ?float $ry = null,
    ): static {
        $ry = is_null($ry) ? $rx : $ry;

        if ($width < 0.0) {
            $x += $width;
            $width = -$width;
        }

        if ($height < 0.0) {
            $y += $height;
            $height = -$height;
        }

        $rx = max(0.0, min($rx, $width / 2.0));
        $ry = max(0.0, min($ry, $height / 2.0));

        if ($rx == 0.0 || $ry == 0.0) {
            return $this->rect($x, $y, $width, $height);
        }

        $handle = (4.0 / 3.0) * tan(M_PI / 8.0);
        $kx = $rx * $handle;
        $ky = $ry * $handle;

        $right = $x + $width;
        $bottom = $y + $height;

        return $this
            ->moveTo($x + $rx, $y)
            ->lineTo($right - $rx, $y)
            ->cubicTo($right - $rx + $kx, $y, $right, $y + $ry - $ky, $right, $y + $ry)
            ->lineTo($right, $bottom - $ry)
            ->cubicTo($right, $bottom - $ry + $ky, $right - $rx + $kx, $bottom, $right - $rx, $bottom)
            ->lineTo($x + $rx, $bottom)
            ->cubicTo($x + $rx - $kx, $bottom, $x, $bottom - $ry + $ky, $x, $bottom - $ry)
            ->lineTo($x, $y + $ry)
            ->cubicTo($x, $y + $ry - $ky, $x + $rx - $kx, $y, $x + $rx, $y)
            ->close();
    }

    public function ellipse(float $cx, float $cy, float $rx, float $ry): static
    {
        $handle = (4.0 / 3.0) * tan(M_PI / 8.0);
        $kx = $rx * $handle;
        $ky = $ry * $handle;

        return $this
            ->moveTo($cx + $rx, $cy)
            ->cubicTo($cx + $rx, $cy + $ky, $cx + $kx, $cy + $ry, $cx, $cy + $ry)
            ->cubicTo($cx - $kx, $cy + $ry, $cx - $rx, $cy + $ky, $cx - $rx, $cy)
            ->cubicTo($cx - $rx, $cy - $ky, $cx - $kx, $cy - $ry, $cx, $cy - $ry)
            ->cubicTo($cx + $kx, $cy - $ry, $cx + $rx, $cy - $ky, $cx + $rx, $cy)
            ->close();
    }

    public function arc(
        float $cx,
        float $cy,
        float $radius,
        float $start_angle,
        float $end_angle,
        bool $counter_clockwise = false,
    ): static {
        if (!$counter_clockwise) {
            while ($end_angle < $start_angle) {
                $end_angle += 2.0 * M_PI;
            }
        } else {
            while ($end_angle > $start_angle) {
                $end_angle -= 2.0 * M_PI;
            }
        }

        $start_x = $cx + $radius * cos($start_angle);
        $start_y = $cy + $radius * sin($start_angle);

        if ($this->has_current) {
            $this->lineTo($start_x, $start_y);
        } else {
            $this->moveTo($start_x, $start_y);
        }

        $sweep = $end_angle - $start_angle;

        if ($sweep == 0.0) {
            return $this;
        }

        $segments = (int) ceil(abs($sweep) / M_PI_2);
        $step = $sweep / $segments;
        $handle = (4.0 / 3.0) * tan($step / 4.0);

        $angle = $start_angle;
        $x1 = $start_x;
        $y1 = $start_y;

        for ($segment = 0; $segment < $segments; $segment++) {
            $next_angle = $angle + $step;
            $x2 = $cx + $radius * cos($next_angle);
            $y2 = $cy + $radius * sin($next_angle);

            $cp1x = $x1 - $radius * $handle * sin($angle);
            $cp1y = $y1 + $radius * $handle * cos($angle);
            $cp2x = $x2 + $radius * $handle * sin($next_angle);
            $cp2y = $y2 - $radius * $handle * cos($next_angle);

            $this->cubicTo($cp1x, $cp1y, $cp2x, $cp2y, $x2, $y2);

            $angle = $next_angle;
            $x1 = $x2;
            $y1 = $y2;
        }

        return $this;
    }

    public function path(): Path
    {
        return new Path($this->verbs, $this->points);
    }
}
