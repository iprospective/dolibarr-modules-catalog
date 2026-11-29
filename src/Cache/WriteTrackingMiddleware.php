<?php

namespace App\Cache;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** Every statement of the application goes through here: the tables written are noted (WriteTracker). */
#[AsMiddleware]
final class WriteTrackingMiddleware implements Middleware
{
    public function __construct(private readonly WriteTracker $tracker)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        $tracker = $this->tracker;

        return new class($driver, $tracker) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly WriteTracker $tracker)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): Connection
            {
                $tracker = $this->tracker;

                return new class(parent::connect($params), $tracker) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly WriteTracker $tracker)
                    {
                        parent::__construct($connection);
                    }

                    public function exec(string $sql): int|string
                    {
                        $rows = parent::exec($sql);
                        $this->tracker->record($sql, $rows);

                        return $rows;
                    }

                    public function query(string $sql): Result
                    {
                        $result = parent::query($sql);
                        $this->tracker->record($sql, $result->rowCount());

                        return $result;
                    }

                    public function prepare(string $sql): Statement
                    {
                        $tracker = $this->tracker;

                        return new class(parent::prepare($sql), $tracker, $sql) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly WriteTracker $tracker, private readonly string $sql)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                $result = parent::execute();
                                $this->tracker->record($this->sql, $result->rowCount());

                                return $result;
                            }
                        };
                    }
                };
            }
        };
    }
}
