<?php

declare(strict_types=1);

use App\Message\CheckMonitors;
use App\Message\ProcessCheckIn;
use App\Runtime\EnvFiles;
use App\Tests\Support\MessageWorker;

require dirname(__DIR__, 2).'/vendor/autoload.php';

EnvFiles::load(dirname(__DIR__, 2), 'test');

$message = unserialize((string) stream_get_contents(\STDIN));
assert($message instanceof CheckMonitors || $message instanceof ProcessCheckIn);

echo MessageWorker::handle($message);
