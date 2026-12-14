<?php

namespace Surface\Drawing;

/**
 * A surface drawn on through a graphics API, from the host's native handle.
 *
 * With no API named, the host sets none and whoever draws makes its own graphics surface from the
 * handle. With one named, the host prepares itself for that API as it comes up, and refuses when it
 * has no creation switch for the name. Topside defines no names: the host's package reads them.
 */
class ShaderSurface extends Surface
{
    public function __construct(
        public readonly ?string $api = null,
    ) {
        parent::__construct();
    }

    /**
     * Whoever draws on a shader surface shows its frames through its own graphics API, on the host's
     * handle, so its host is handed no pixels.
     */
    protected function showsPixels(): bool
    {
        return false;
    }
}
