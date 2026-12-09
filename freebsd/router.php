<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use OpenEMR\StaticBinaryForge\DevRouter;

return DevRouter::dispatch(DevRouter::resolveWebRoot(), $_SERVER);
