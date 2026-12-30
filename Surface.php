<?php

namespace Surface\Drawing;

use Surface\Muxing\Muxing;
use Surface\Muxing\SurfaceMuxer;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\SurfaceHost;
use Surface\Contracts\Painting\PaintsMemory;
use Surface\Contracts\Drawing\DrawingSurface;
use Surface\Contracts\Drawing\SurfaceBacking;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\StateMachines\SurfaceState;
use Surface\Contracts\Drawing\StateMachines\SurfaceAttached;
use Surface\Contracts\Drawing\StateMachines\SurfaceDetached;
use Surface\Contracts\Drawing\StateMachines\AttachmentStatus;
use Closure;
use Voyager\Contracts\IOPools\Promise;
use Surface\Contracts\Drawing\AnnouncesLeaving;

/**
 * A drawing surface's state: the host that claimed it, whether that host has it attached, and with
 * what. Its kind says what it asks of a host; the host reads that when it comes up.
 */
abstract class Surface implements DrawingSurface, AnnouncesLeaving
{
    protected SurfaceState $state;

    protected ?SurfaceHost $host = null;

    protected int $generation = 0;

    /** Converts what painters paint to what the host shows; made when the two first differ. */
    private ?SurfaceMuxer $muxer = null;

    /** @var array<int, Closure(): ?Promise> what each painter on the surface does when it is about to lose its backing */
    private array $leavers = [];

    private int $leaver = 0;

    /** Whether the surface has told its painters it is going, and has not changed state since. */
    private bool $leaving = false;

    public function __construct()
    {
        $this->state = new SurfaceDetached();
    }

    public function status(): AttachmentStatus
    {
        return $this->state->status;
    }

    public function host(): ?SurfaceHost
    {
        return $this->host;
    }

    public function geometry(): ?SurfaceGeometry
    {
        return $this->state instanceof SurfaceAttached ? $this->state->geometry : null;
    }

    public function backing(): ?SurfaceBacking
    {
        return $this->state instanceof SurfaceAttached ? $this->state->backing : null;
    }

    public function drawable(): bool
    {
        $geometry = $this->geometry();

        return !$this->leaving && !is_null($geometry) && ($geometry->width > 0) && ($geometry->height > 0);
    }

    public function onLeaving(Closure $leave): Closure
    {
        $at = ++$this->leaver;
        $this->leavers[$at] = $leave;

        return function () use ($at): void {
            unset($this->leavers[$at]);
        };
    }

    public function leaving(): array
    {
        $leavers = $this->leavers;
        $this->leavers = [];
        $this->leaving = true;
        $pending = [];

        foreach ($leavers as $leave) {
            $promise = $leave();

            if (($promise instanceof Promise) && !$promise->settled()) {
                $pending[] = $promise;
            }
        }

        return $pending;
    }

    public function generation(): int
    {
        return $this->generation;
    }

    public function present(PaintsMemory $painter): bool
    {
        $geometry = $this->geometry();
        $painted = $painter->geometry();
        $memory = $painter->memory();

        $refusal = match(true) {
            is_null($geometry) => 'it is not attached',
            !$this->showsPixels() => 'its host shows it through a graphics API, not as pixels',
            is_null($geometry->format) => 'its host states no pixel format',
            is_null($memory) || is_null($painted) => 'the painter holds no pixels',
            ($painted->width != $geometry->width) || ($painted->height != $geometry->height)
                => "the painter was prepared for {$painted->width} x {$painted->height} pixels and the surface is {$geometry->width} x {$geometry->height}",
            default => null,
        };

        $pixels = $memory;
        $changed = $painter->repainted();
        $format = $painted?->format ?? PixelFormat::ARGB8888;
        $muxed = is_null($refusal) && !$geometry->format->accepts($format);

        if($muxed)
        {
            $this->muxer ??= Muxing::muxer();
            $frame = $this->muxer?->mux($this, $painter);
            $refusal = is_null($frame) ? "the painter paints {$format->name} and its host shows {$geometry->format->name}, and no muxer converted it" : null;
            $pixels = $frame?->memory;
            $changed = $frame?->changed ?? [];
        }

        if($refusal)
        {
            $this->host?->logFailure("A surface was not presented: {$refusal}.", ['surface' => static::class]);
        }

        $results = is_null($refusal) && $this->host->showPixels($this, $pixels, ...$changed);

        if($muxed && !$results)
        {
            $this->muxer?->notShown();
        }

        return $results;
    }

    /**
     * Whether whoever draws hands this surface's host pixels to show. A surface drawn through a graphics
     * API is shown by that API.
     */
    abstract protected function showsPixels(): bool;

    /**
     * Queues the surface on a host. A host claiming the surface it already has is answered true.
     */
    public function claim(SurfaceHost $host): bool
    {
        $results = is_null($this->host) || $this->claimedBy($host);

        if($results)
        {
            $this->host = $host;
        }

        return $results;
    }

    public function release(SurfaceHost $host): bool
    {
        $results = $this->claimedBy($host) && ($this->status() == AttachmentStatus::DETACHED);

        if($results)
        {
            $this->host = null;
        }

        return $results;
    }

    /**
     * @return bool false to a host that has not claimed the surface, and while it is attached already
     */
    public function attach(SurfaceHost $host, SurfaceGeometry $geometry, SurfaceBacking $backing): bool
    {
        $results = $this->claimedBy($host) && ($this->status() == AttachmentStatus::DETACHED);

        if($results)
        {
            $this->become(new SurfaceAttached($geometry, $backing));
        }

        return $results;
    }

    /**
     * @return bool false to a host that has not claimed the surface, and while it is detached; true when
     *              nothing differed and nothing was replaced
     */
    public function reshape(SurfaceHost $host, SurfaceGeometry $geometry, SurfaceBacking $backing): bool
    {
        $results = $this->claimedBy($host) && ($this->status() == AttachmentStatus::ATTACHED);

        if($results && (($geometry != $this->geometry()) || ($backing != $this->backing())))
        {
            $this->become(new SurfaceAttached($geometry, $backing));
        }

        return $results;
    }

    /**
     * @return bool false to a host that has not claimed the surface, and while it is detached already
     */
    public function detach(SurfaceHost $host): bool
    {
        $results = $this->claimedBy($host) && ($this->status() == AttachmentStatus::ATTACHED);

        if($results)
        {
            $this->become(new SurfaceDetached());
        }

        return $results;
    }

    protected function claimedBy(SurfaceHost $host): bool
    {
        return $this->host === $host;
    }

    /**
     * Takes a new state and counts the change, so a drawer comparing generations learns of it. What was
     * converted for the old state is let go with it.
     */
    protected function become(SurfaceState $state): void
    {
        $this->muxer?->release();
        $this->muxer = null;
        $this->state = $state;
        $this->leaving = false;
        $this->generation++;
    }
}
