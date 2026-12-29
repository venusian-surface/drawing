<?php

namespace Surface\Drawing;

use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Drawing\Commands\Command;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\GlyphRun;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\DrawerCall;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Drawing\Commands\BufferStatus;
use Surface\Contracts\Drawing\Commands\DrawerCommands;
use Surface\Contracts\Drawing\Commands\DrawingCommands;
use Surface\Contracts\Drawing\Commands\RecordedCommands;
use Surface\Contracts\Drawing\Exceptions\CommandBufferException;

/**
 * Records drawing commands into one flat list of numbers and replays them onto any receiver.
 */
class CommandBuffer implements DrawingCommands, DrawerCommands, RecordedCommands
{
    /** @var list<int|float> */
    protected array $list = [];

    /** @var list<object> */
    protected array $table = [];

    /** @var array<int, int> */
    protected array $table_index = [];

    /** @var list<Command> */
    protected array $open = [];

    protected BufferStatus $status = BufferStatus::RECORDING;

    protected int $commands = 0;

    protected bool $paints_whole_clip = false;

    public function paint(int|Source $source, BlendMode $blend = BlendMode::NORMAL): void
    {
        $this->requireRecording();
        $this->validateSource($source);

        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::PAINT->value;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
        $this->paints_whole_clip = true;
    }

    public function fillRect(
        float $x,
        float $y,
        float $width,
        float $height,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();
        $this->validateSource($source);

        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::FILL_RECT->value;
        $this->list[] = $x;
        $this->list[] = $y;
        $this->list[] = $width;
        $this->list[] = $height;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function fill(
        Path $path,
        int|Source $source,
        FillRule $rule = FillRule::NON_ZERO,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();
        $this->validateSource($source);

        $path_index = $this->intern($path);
        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::FILL->value;
        $this->list[] = $path_index;
        $this->list[] = $rule->value;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function stroke(
        Path $path,
        Stroke $stroke,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();
        $this->validateSource($source);

        $path_index = $this->intern($path);
        $stroke_index = $this->intern($stroke);
        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::STROKE->value;
        $this->list[] = $path_index;
        $this->list[] = $stroke_index;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function glyphs(
        GlyphRun $run,
        float $x,
        float $y,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();
        $this->validateSource($source);

        $run_index = $this->intern($run);
        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::GLYPHS->value;
        $this->list[] = $run_index;
        $this->list[] = $x;
        $this->list[] = $y;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function drawImage(
        Image $image,
        Rect $from,
        Rect $onto,
        float $opacity = 1.0,
        ImageFilter $filter = ImageFilter::BILINEAR,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();

        $image_index = $this->intern($image);

        $this->list[] = Command::DRAW_IMAGE->value;
        $this->list[] = $image_index;
        $this->list[] = $from->x;
        $this->list[] = $from->y;
        $this->list[] = $from->width;
        $this->list[] = $from->height;
        $this->list[] = $onto->x;
        $this->list[] = $onto->y;
        $this->list[] = $onto->width;
        $this->list[] = $onto->height;
        $this->list[] = $opacity;
        $this->list[] = $filter->value;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function mask(
        Image $mask,
        float $x,
        float $y,
        int|Source $source,
        BlendMode $blend = BlendMode::NORMAL,
    ): void {
        $this->requireRecording();
        $this->validateSource($source);

        $mask_index = $this->intern($mask);
        $encoded_source = $this->encodeSource($source);

        $this->list[] = Command::MASK->value;
        $this->list[] = $mask_index;
        $this->list[] = $x;
        $this->list[] = $y;
        $this->list[] = $encoded_source;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function drawBuffer(RecordedCommands $buffer): void
    {
        $this->requireRecording();

        if ($buffer->status() !== BufferStatus::FINISHED) {
            throw new CommandBufferException('Cannot draw a command buffer that is still recording.');
        }

        $buffer_index = $this->intern($buffer);

        $this->list[] = Command::DRAW_BUFFER->value;
        $this->list[] = $buffer_index;
        $this->commands++;

        if ($buffer->paintsWholeClip()) {
            $this->paints_whole_clip = true;
        }
    }

    /**
     * Records that the painter is handed to the drawer of that name here, where the painter runs.
     * What a drawer draws is not known to a recording, so one that holds this command is taken to
     * paint its whole clip.
     */
    public function drawWith(string $drawer, string $values = ''): void
    {
        $this->requireRecording();

        if ($drawer === '') {
            throw new CommandBufferException('Cannot draw with a drawer that has no name.');
        }

        $call_index = $this->intern(new DrawerCall($drawer, $values));

        $this->list[] = Command::DRAW_WITH->value;
        $this->list[] = $call_index;
        $this->commands++;
        $this->paints_whole_clip = true;
    }

    public function save(): void
    {
        $this->requireRecording();

        $this->open[] = Command::SAVE;
        $this->list[] = Command::SAVE->value;
        $this->commands++;
    }

    public function restore(): void
    {
        $this->requireRecording();

        if (empty($this->open)) {
            throw new CommandBufferException('Cannot restore without a matching save.');
        }

        if (end($this->open) !== Command::SAVE) {
            throw new CommandBufferException('Cannot restore while a layer is the innermost open scope.');
        }

        array_pop($this->open);
        $this->list[] = Command::RESTORE->value;
        $this->commands++;
    }

    public function transform(Matrix $matrix): void
    {
        $this->requireRecording();

        $this->list[] = Command::TRANSFORM->value;
        $this->list[] = $matrix->xx;
        $this->list[] = $matrix->yx;
        $this->list[] = $matrix->xy;
        $this->list[] = $matrix->yy;
        $this->list[] = $matrix->x0;
        $this->list[] = $matrix->y0;
        $this->commands++;
    }

    public function clipRect(float $x, float $y, float $width, float $height): void
    {
        $this->requireRecording();

        $this->list[] = Command::CLIP_RECT->value;
        $this->list[] = $x;
        $this->list[] = $y;
        $this->list[] = $width;
        $this->list[] = $height;
        $this->commands++;
    }

    public function clipPath(Path $path, FillRule $rule = FillRule::NON_ZERO): void
    {
        $this->requireRecording();

        $path_index = $this->intern($path);

        $this->list[] = Command::CLIP_PATH->value;
        $this->list[] = $path_index;
        $this->list[] = $rule->value;
        $this->commands++;
    }

    public function beginLayer(float $opacity = 1.0, BlendMode $blend = BlendMode::NORMAL): void
    {
        $this->requireRecording();

        $this->open[] = Command::BEGIN_LAYER;
        $this->list[] = Command::BEGIN_LAYER->value;
        $this->list[] = $opacity;
        $this->list[] = $blend->value;
        $this->commands++;
    }

    public function endLayer(): void
    {
        $this->requireRecording();

        if (empty($this->open) || end($this->open) !== Command::BEGIN_LAYER) {
            throw new CommandBufferException('Cannot end a layer when no layer is the innermost open scope.');
        }

        array_pop($this->open);
        $this->list[] = Command::END_LAYER->value;
        $this->commands++;
    }

    public function finish(): static
    {
        if ($this->status === BufferStatus::FINISHED) {
            return $this;
        }

        while (!empty($this->open)) {
            $scope = array_pop($this->open);

            if ($scope === Command::BEGIN_LAYER) {
                $this->list[] = Command::END_LAYER->value;
            } else {
                $this->list[] = Command::RESTORE->value;
            }

            $this->commands++;
        }

        $this->status = BufferStatus::FINISHED;

        return $this;
    }

    public function status(): BufferStatus
    {
        return $this->status;
    }

    public function count(): int
    {
        return $this->commands;
    }

    public function paintsWholeClip(): bool
    {
        return $this->paints_whole_clip;
    }

    /**
     * Exports the flat numeric command list and object table for cross-worker transport.
     *
     * @return array{list: list<int|float>, table: list<object>}
     */
    public function export(): array
    {
        if ($this->status !== BufferStatus::FINISHED) {
            throw new CommandBufferException('Cannot export a command buffer that is still recording.');
        }

        return [
            'list' => $this->list,
            'table' => $this->table,
        ];
    }

    /**
     * Reconstructs a finished CommandBuffer from an exported command list and object table.
     *
     * @param list<int|float> $list
     * @param list<object> $table
     */
    public static function fromExport(
        array $list,
        array $table,
        int $commands = 0,
        bool $paints_whole_clip = false,
    ): self {
        $buffer = new self();
        $buffer->list = $list;
        $buffer->table = $table;
        $buffer->commands = $commands;
        $buffer->paints_whole_clip = $paints_whole_clip;
        $buffer->status = BufferStatus::FINISHED;

        return $buffer;
    }

    public function play(DrawingCommands $onto): void
    {
        if ($this->status !== BufferStatus::FINISHED) {
            throw new CommandBufferException('Cannot play a command buffer that is still recording.');
        }

        $list = $this->list;
        $table = $this->table;
        $floor = \PHP_INT_SIZE > 4 ? 0 : \PHP_INT_MIN;
        $below = $floor - 1;
        $length = count($list);
        $i = 0;

        while ($i < $length) {
            $op = $list[$i];

            if ($op === Command::FILL_RECT->value) {
                $source = $list[$i + 5];
                $onto->fillRect(
                    $list[$i + 1],
                    $list[$i + 2],
                    $list[$i + 3],
                    $list[$i + 4],
                    $source >= $floor ? $source : $table[$below - $source],
                    BlendMode::from($list[$i + 6]),
                );
                $i += 7;
            } elseif ($op === Command::GLYPHS->value) {
                $source = $list[$i + 4];
                $onto->glyphs(
                    $table[$list[$i + 1]],
                    $list[$i + 2],
                    $list[$i + 3],
                    $source >= $floor ? $source : $table[$below - $source],
                    BlendMode::from($list[$i + 5]),
                );
                $i += 6;
            } elseif ($op === Command::FILL->value) {
                $source = $list[$i + 3];
                $onto->fill(
                    $table[$list[$i + 1]],
                    $source >= $floor ? $source : $table[$below - $source],
                    FillRule::from($list[$i + 2]),
                    BlendMode::from($list[$i + 4]),
                );
                $i += 5;
            } elseif ($op === Command::STROKE->value) {
                $source = $list[$i + 3];
                $onto->stroke(
                    $table[$list[$i + 1]],
                    $table[$list[$i + 2]],
                    $source >= $floor ? $source : $table[$below - $source],
                    BlendMode::from($list[$i + 4]),
                );
                $i += 5;
            } elseif ($op === Command::DRAW_IMAGE->value) {
                $onto->drawImage(
                    $table[$list[$i + 1]],
                    new Rect($list[$i + 2], $list[$i + 3], $list[$i + 4], $list[$i + 5]),
                    new Rect($list[$i + 6], $list[$i + 7], $list[$i + 8], $list[$i + 9]),
                    $list[$i + 10],
                    ImageFilter::from($list[$i + 11]),
                    BlendMode::from($list[$i + 12]),
                );
                $i += 13;
            } elseif ($op === Command::SAVE->value) {
                $onto->save();
                $i += 1;
            } elseif ($op === Command::RESTORE->value) {
                $onto->restore();
                $i += 1;
            } elseif ($op === Command::TRANSFORM->value) {
                $onto->transform(new Matrix(
                    $list[$i + 1],
                    $list[$i + 2],
                    $list[$i + 3],
                    $list[$i + 4],
                    $list[$i + 5],
                    $list[$i + 6],
                ));
                $i += 7;
            } elseif ($op === Command::CLIP_RECT->value) {
                $onto->clipRect(
                    $list[$i + 1],
                    $list[$i + 2],
                    $list[$i + 3],
                    $list[$i + 4],
                );
                $i += 5;
            } elseif ($op === Command::CLIP_PATH->value) {
                $onto->clipPath(
                    $table[$list[$i + 1]],
                    FillRule::from($list[$i + 2]),
                );
                $i += 3;
            } elseif ($op === Command::BEGIN_LAYER->value) {
                $onto->beginLayer(
                    $list[$i + 1],
                    BlendMode::from($list[$i + 2]),
                );
                $i += 3;
            } elseif ($op === Command::END_LAYER->value) {
                $onto->endLayer();
                $i += 1;
            } elseif ($op === Command::PAINT->value) {
                $source = $list[$i + 1];
                $onto->paint(
                    $source >= $floor ? $source : $table[$below - $source],
                    BlendMode::from($list[$i + 2]),
                );
                $i += 3;
            } elseif ($op === Command::MASK->value) {
                $source = $list[$i + 4];
                $onto->mask(
                    $table[$list[$i + 1]],
                    $list[$i + 2],
                    $list[$i + 3],
                    $source >= $floor ? $source : $table[$below - $source],
                    BlendMode::from($list[$i + 5]),
                );
                $i += 6;
            } elseif ($op === Command::DRAW_BUFFER->value) {
                $onto->drawBuffer($table[$list[$i + 1]]);
                $i += 2;
            } elseif ($op === Command::DRAW_WITH->value) {
                if ($onto instanceof DrawerCommands) {
                    $call = $table[$list[$i + 1]];
                    $onto->drawWith($call->drawer, $call->values);
                }

                $i += 2;
            }
        }
    }

    public function equals(RecordedCommands $other): bool
    {
        if (!($other instanceof self)) {
            return false;
        }

        if ($this === $other) {
            return true;
        }

        if (
            $this->status !== $other->status
            || $this->commands !== $other->commands
            || $this->list !== $other->list
            || count($this->table) !== count($other->table)
        ) {
            return false;
        }

        foreach ($this->table as $index => $left) {
            $right = $other->table[$index];

            if ($left === $right) {
                continue;
            }

            if ($left instanceof RecordedCommands && $right instanceof RecordedCommands) {
                if (!$left->equals($right)) {
                    return false;
                }

                continue;
            }

            // A drawer's values are bytes: compared as they are, never as the numbers they may look like.
            if ($left instanceof DrawerCall && $right instanceof DrawerCall) {
                if ($left->drawer !== $right->drawer || $left->values !== $right->values) {
                    return false;
                }

                continue;
            }

            if (get_class($left) !== get_class($right) || $left != $right) {
                return false;
            }
        }

        return true;
    }

    protected function requireRecording(): void
    {
        if ($this->status === BufferStatus::FINISHED) {
            throw new CommandBufferException('Cannot record commands into a finished buffer.');
        }
    }

    protected function validateSource(int|Source $source): void
    {
        if (\PHP_INT_SIZE > 4 && is_int($source) && ($source < 0 || $source > 0xFFFFFFFF)) {
            throw new CommandBufferException('Color must be between 0 and 0xFFFFFFFF.');
        }
    }

    /**
     * A color is kept as it is. A source is marked below every color: -1 - its index in the table where an
     * int is 64 bits, and, where it is 32 bits and a color may be any int, a float below PHP_INT_MIN.
     */
    protected function encodeSource(int|Source $source): int|float
    {
        if (is_int($source)) {
            return $source;
        }

        return (\PHP_INT_SIZE > 4 ? -1 : \PHP_INT_MIN - 1) - $this->intern($source);
    }

    protected function intern(object $object): int
    {
        $id = spl_object_id($object);

        if (isset($this->table_index[$id])) {
            return $this->table_index[$id];
        }

        $index = count($this->table);
        $this->table[] = $object;
        $this->table_index[$id] = $index;

        return $index;
    }
}
