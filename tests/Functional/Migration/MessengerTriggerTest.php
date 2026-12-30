<?php

declare(strict_types=1);

namespace App\Tests\Functional\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;

final class MessengerTriggerTest extends KernelTestCase
{
    public function testMigrationsCreateTheSameTriggerAsTheTransport(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $migrated = $this->triggers($connection);
        self::assertCount(1, $migrated);

        (new PostgreSqlConnection(PostgreSqlConnection::buildConfiguration('doctrine://default'), $connection))->setup();

        self::assertSame($this->triggers($connection), $migrated);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function triggers(Connection $connection): array
    {
        return $connection->fetchAllAssociative(<<<'SQL'
            SELECT pg_get_triggerdef(oid) AS definition, regexp_replace(pg_get_functiondef(tgfoid), '\s+', ' ', 'g') AS function
            FROM pg_trigger
            WHERE tgrelid = 'messenger_messages'::regclass AND NOT tgisinternal
        SQL);
    }
}
