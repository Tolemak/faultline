<?php

declare(strict_types=1);

namespace App\Tests\Unit\Query;

use App\Query\DigestQuery;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DigestQueryTest extends TestCase
{
    public function testAppliesBothWindowBoundsToPeriodQueries(): void
    {
        $clock = new MockClock('2026-09-27 10:00:00 UTC');
        $from = new \DateTimeImmutable('2026-09-26 10:00:00 UTC');
        $manager = $this->createStub(EntityManagerInterface::class);
        $query = $this->createStub(Query::class);
        $query->method('setParameters')->willReturnSelf();
        $query->method('setFirstResult')->willReturnSelf();
        $query->method('setMaxResults')->willReturnSelf();
        $query->method('getResult')->willReturn([]);
        $manager->method('createQuery')->willReturn($query);
        $newIssues = new QueryBuilder($manager);
        $regressions = new QueryBuilder($manager);
        $manager->method('createQueryBuilder')->willReturn($newIssues, $regressions);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->expects(self::once())->method('fetchAllAssociative')->with(
            self::logicalAnd(self::stringContains('received_at >= :from'), self::stringContains('received_at <= :to')),
            ['from' => '2026-09-26 10:00:00', 'to' => '2026-09-27 10:00:00'],
        )->willReturn([]);

        $digest = new DigestQuery($manager, $connection, $clock, $this->createStub(UrlGeneratorInterface::class));
        $digest->build();

        foreach (['firstReceivedAt' => $newIssues, 'regressedAt' => $regressions] as $field => $builder) {
            self::assertStringContainsString('i.'.$field.' >= :from', $builder->getDQL());
            self::assertStringContainsString('i.'.$field.' <= :to', $builder->getDQL());
            self::assertEquals($from, $builder->getParameter('from')?->getValue());
            self::assertEquals($clock->now(), $builder->getParameter('to')?->getValue());
        }
    }
}
