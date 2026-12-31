<?php

use Tests\Support\Concurrency\WorkerEntryPoint;

require dirname(__DIR__, 3).'/vendor/autoload.php';

exit(WorkerEntryPoint::run($argv));
