<?php

declare(strict_types=1);

use App\Entity\Issue;
use App\Kernel;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', false);
$kernel->boot();
$doctrine = $kernel->getContainer()->get('doctrine');
$now = new DateTimeImmutable();
echo $doctrine->getRepository(Issue::class)->dropWaitingAlerts($now, 0, $now, $now);
