<?php

namespace Surface\Drawing;

/**
 * A surface drawn into as pixel memory. A host lends its memory where it has memory to lend, and
 * attaches with its handle alone where it has none. Its host shows the pixels it is handed.
 */
class PixelSurface extends Surface
{
    protected function showsPixels(): bool
    {
        return true;
    }
}
