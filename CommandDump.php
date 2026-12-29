<?php

namespace Surface\Drawing;

use Stringable;
use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\GlyphRun;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Drawing\Commands\ImagePattern;
use Surface\Contracts\Drawing\Commands\LinearGradient;
use Surface\Contracts\Drawing\Commands\RadialGradient;
use Surface\Contracts\Drawing\Commands\DrawerCommands;
use Surface\Contracts\Drawing\Commands\DrawingCommands;
use Surface\Contracts\Drawing\Commands\RecordedCommands;

/**
 * Formats received drawing commands as indented text, naming objects by kind and first-seen order
 * so equal buffers produce equal text.
 */
class CommandDump implements DrawingCommands, DrawerCommands, Stringable
{
    /** @var list<string> */
    protected array $lines = [];

    protected int $depth = 0;

    /** @var array<string, list<object>> */
    protected array $seen = [];

    public function paint(int|Source $source, BlendMode $blend = BlendMode::NORMAL): void
    {
        $this->write('paint '.$this->formatSource($source).$this->formatBlend($blend));
    }

    public function fillRect(
        float $x,
        float $y,
        float $width,
        float $height,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'fill-rect %s %s %s %s %s%s',
            $this->formatNumber($x),
            $this->formatNumber($y),
            $this->formatNumber($width),
            $this->formatNumber($height),
            $this->formatSource($source),
            $this->formatBlend($blend),
        ));
    }

    public function fill(
        Path $path,
        int|Source $source,
        FillRule $rule = FillRule::NON_ZERO,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'fill %s %s %s%s',
            $this->nameObject('path', $path),
            $this->formatEnum($rule->name),
            $this->formatSource($source),
            $this->formatBlend($blend),
        ));
    }

    public function stroke(
        Path $path,
        Stroke $stroke,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'stroke %s %s %s%s',
            $this->nameObject('path', $path),
            $this->nameObject('stroke', $stroke),
            $this->formatSource($source),
            $this->formatBlend($blend),
        ));
    }

    public function glyphs(
        GlyphRun $run,
        float $x,
        float $y,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'glyphs %s %s %s %s%s',
            $this->nameObject('run', $run),
            $this->formatNumber($x),
            $this->formatNumber($y),
            $this->formatSource($source),
            $this->formatBlend($blend),
        ));
    }

    public function drawImage(
        Image $image,
        Rect $from,
        Rect $onto,
        float $opacity = 1.0,
        ImageFilter $filter = ImageFilter::BILINEAR,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'draw-image %s %s %s %s %s -> %s %s %s %s %s %s%s',
            $this->nameObject('image', $image),
            $this->formatNumber($from->x),
            $this->formatNumber($from->y),
            $this->formatNumber($from->width),
            $this->formatNumber($from->height),
            $this->formatNumber($onto->x),
            $this->formatNumber($onto->y),
            $this->formatNumber($onto->width),
            $this->formatNumber($onto->height),
            $this->formatNumber($opacity),
            $this->formatEnum($filter->name),
            $this->formatBlend($blend),
        ));
    }

    public function mask(
        Image $mask,
        float $x,
        float $y,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->write(sprintf(
            'mask %s %s %s %s%s',
            $this->nameObject('image', $mask),
            $this->formatNumber($x),
            $this->formatNumber($y),
            $this->formatSource($source),
            $this->formatBlend($blend),
        ));
    }

    public function drawBuffer(RecordedCommands $buffer): void
    {
        $this->write('draw-buffer '.$this->nameObject('buffer', $buffer));
    }

    public function drawWith(string $drawer, string $values = ''): void
    {
        $this->write("draw-with {$drawer} values=".strlen($values));
    }

    public function save(): void
    {
        $this->write('save');
        $this->depth++;
    }

    public function restore(): void
    {
        if ($this->depth > 0) {
            $this->depth--;
        }

        $this->write('restore');
    }

    public function transform(Matrix $matrix): void
    {
        $this->write(sprintf(
            'transform %s %s %s %s %s %s',
            $this->formatNumber($matrix->xx),
            $this->formatNumber($matrix->yx),
            $this->formatNumber($matrix->xy),
            $this->formatNumber($matrix->yy),
            $this->formatNumber($matrix->x0),
            $this->formatNumber($matrix->y0),
        ));
    }

    public function clipRect(float $x, float $y, float $width, float $height): void
    {
        $this->write(sprintf(
            'clip-rect %s %s %s %s',
            $this->formatNumber($x),
            $this->formatNumber($y),
            $this->formatNumber($width),
            $this->formatNumber($height),
        ));
    }

    public function clipPath(Path $path, FillRule $rule = FillRule::NON_ZERO): void
    {
        $this->write(sprintf(
            'clip-path %s %s',
            $this->nameObject('path', $path),
            $this->formatEnum($rule->name),
        ));
    }

    public function beginLayer(float $opacity = 1.0, BlendMode $blend = BlendMode::NORMAL): void
    {
        $this->write('begin-layer '.$this->formatNumber($opacity).$this->formatBlend($blend));
        $this->depth++;
    }

    public function endLayer(): void
    {
        if ($this->depth > 0) {
            $this->depth--;
        }

        $this->write('end-layer');
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function text(): string
    {
        return implode("\n", $this->lines);
    }

    public function __toString(): string
    {
        return $this->text();
    }

    protected function write(string $line): void
    {
        $this->lines[] = str_repeat('  ', $this->depth).$line;
    }

    protected function formatSource(int|Source $source): string
    {
        if (is_int($source)) {
            return sprintf('#%08X', $source);
        }

        $kind = match (true) {
            $source instanceof LinearGradient => 'linear-gradient',
            $source instanceof RadialGradient => 'radial-gradient',
            $source instanceof ImagePattern => 'image-pattern',
            default => 'source',
        };

        return $this->nameObject($kind, $source);
    }

    protected function formatBlend(BlendMode $blend): string
    {
        return $blend === BlendMode::NORMAL ? '' : ' '.$this->formatEnum($blend->name);
    }

    protected function formatEnum(string $name): string
    {
        return strtolower(str_replace('_', '-', $name));
    }

    protected function formatNumber(float $value): string
    {
        if ($value == 0.0) {
            return '0';
        }

        return (string) $value;
    }

    protected function nameObject(string $kind, object $object): string
    {
        $bucket = $this->seen[$kind] ?? [];

        foreach ($bucket as $index => $existing) {
            if ($this->objectsEqual($existing, $object)) {
                return "{$kind}:{$index}";
            }
        }

        $index = count($bucket);
        $this->seen[$kind][] = $object;

        return "{$kind}:{$index}";
    }

    protected function objectsEqual(object $left, object $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ($left instanceof RecordedCommands && $right instanceof RecordedCommands) {
            return $left->equals($right);
        }

        return get_class($left) === get_class($right) && $left == $right;
    }
}
