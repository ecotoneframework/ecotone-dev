<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\InternalDatabase;
use App\Storage\InternalDatabaseDriver;
use App\Tests\Support\OpenedConnections;
use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/**
 * @internal
 */
final class WritersOfOneSubjectTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public function test_a_writer_of_another_subject_does_not_wait_for_the_one_being_written(): void
    {
        $database = $this->internalDatabase();
        $anotherProcess = $this->anotherProcessWriting('service:orders:');

        $stored = $database->inTransactionHolding('service:billing:', static fn (Connection $connection): string => 'stored');
        $anotherProcess->rollBack();

        self::assertSame('stored', $stored);
    }

    public function test_a_second_writer_of_the_same_subject_waits_for_the_first_and_gives_up_at_the_lock_timeout(): void
    {
        $database = $this->internalDatabase();
        $database->connection()->executeStatement("SET lock_timeout = '200ms'");
        $anotherProcess = $this->anotherProcessWriting('service:orders:');

        $refusal = null;
        try {
            $database->inTransactionHolding('service:orders:', static fn (Connection $connection): string => 'stored');
        } catch (DriverException $exception) {
            $refusal = $exception;
        }
        $anotherProcess->rollBack();

        self::assertInstanceOf(DriverException::class, $refusal);
        self::assertTrue(InternalDatabaseDriver::isLockTimeout($refusal));
        self::assertSame('stored', $database->inTransactionHolding('service:orders:', static fn (Connection $connection): string => 'stored'));
    }

    private function internalDatabase(): InternalDatabase
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());

        return static::getContainer()->get(InternalDatabase::class);
    }

    private function anotherProcessWriting(string $subject): Connection
    {
        $anotherProcess = OpenedConnections::factory($_SERVER['PULSE_INTERNAL_DATABASE_DSN'])->createContext()->getDbalConnection();
        $anotherProcess->beginTransaction();
        $anotherProcess->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?))', [$subject]);

        return $anotherProcess;
    }
}
