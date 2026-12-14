<?php

namespace Surface\Drawing;

use Surface\Contracts\Drawing\SurfaceHost;
use Surface\Contracts\Drawing\DrawingSurface;
use Surface\Contracts\Drawing\SurfaceBacking;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\StateMachines\SurfaceState;
use Surface\Contracts\Drawing\StateMachines\SurfaceAttached;
use Surface\Contracts\Drawing\StateMachines\SurfaceDetached;
use Surface\Contracts\Drawing\StateMachines\AttachmentStatus;

/**
 * A drawing surface's state: the host that claimed it, whether that host has it attached, and with
 * what. Its kind says what it asks of a host; the host reads that when it comes up.
 */
abstract class Surface implements DrawingSurface
{
    protected SurfaceState $state;

    protected ?SurfaceHost $host = null;

    protected int $generation = 0;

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

        return !is_null($geometry) && ($geometry->width > 0) && ($geometry->height > 0);
    }

    public function generation(): int
    {
        return $this->generation;
    }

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
     * Takes a new state and counts the change, so a drawer comparing generations learns of it.
     */
    protected function become(SurfaceState $state): void
    {
        $this->state = $state;
        $this->generation++;
    }
}
