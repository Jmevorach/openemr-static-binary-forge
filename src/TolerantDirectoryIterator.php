<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use RecursiveDirectoryIterator;

final class TolerantDirectoryIterator extends RecursiveDirectoryIterator
{
    public function hasChildren(bool $allowLinks = false): bool
    {
        if (!parent::hasChildren($allowLinks)) {
            return false;
        }

        $path = $this->getPathname();
        if (is_link($path)) {
            return false;
        }

        $handle = @opendir($path);
        if ($handle === false) {
            return false;
        }

        closedir($handle);
        return true;
    }
}
