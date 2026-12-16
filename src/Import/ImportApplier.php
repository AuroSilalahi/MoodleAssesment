<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Database\EnrolmentWriter;
use EnrolmentSync\Database\ImportLock;
use PDO;

final class ImportApplier
{
    private readonly int $writeBatchSize;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?ImportLog $log = null,
        int $writeBatchSize = 500,
    ) {
        $this->writeBatchSize = max(1, min($writeBatchSize, 5000));
    }

    /**
     * @throws CsvException when the file cannot be read
     * @throws ImportBusyException when another import is running
     * @throws ImportException when the table does not exist
     * @throws \PDOException on a database error (nothing is saved)
     */
    public function apply(string $path): ImportResult
    {
        $started = microtime(true);
        $plan = ImportPlanner::forConnection($this->pdo)->plan($path);

        $this->pdo->beginTransaction();
        try {
            if (!(new ImportLock($this->pdo))->tryAcquire()) {
                throw new ImportBusyException('Another import is running. Try again in a moment.');
            }
            if (!(new EnrolmentRepository($this->pdo))->tableExists()) {
                throw new ImportException('The enrolments table does not exist. Run: php bin/sync create-schema');
            }

            $result = $this->write($plan, $started);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->log?->write(
                $e instanceof ImportBusyException ? 'busy' : 'failed',
                $path,
                ['error' => $e->getMessage()],
            );

            throw $e;
        }

        $this->log?->write('applied', $path, $result->toArray());

        return $result;
    }

    /** @param \Generator<int, PlannedRow> $plan */
    private function write(\Generator $plan, float $started): ImportResult
    {
        $writer = new EnrolmentWriter($this->pdo);
        $counts = ['rows' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0, 'create' => 0, 'update' => 0, 'changed' => 0];
        $pending = [];

        foreach ($plan as $planned) {
            $counts['rows']++;

            if ($planned->row === null) {
                $counts[$planned->outcome->action->value]++;
                continue;
            }

            $pending[] = $planned;
            if (count($pending) >= $this->writeBatchSize) {
                $this->flush($writer, $pending, $counts);
                $pending = [];
            }
        }
        $this->flush($writer, $pending, $counts);

        return new ImportResult(
            $counts['rows'],
            $counts['create'],
            $counts['update'],
            $counts['unchanged'],
            $counts['skip'],
            $counts['conflict'],
            $counts['changed'],
            microtime(true) - $started,
        );
    }

    /**
     * @param list<PlannedRow> $pending
     * @param array<string, int> $counts
     */
    private function flush(EnrolmentWriter $writer, array $pending, array &$counts): void
    {
        $written = array_flip($writer->upsert(array_map(static fn (PlannedRow $p): ValidRow => $p->row, $pending)));

        foreach ($pending as $planned) {
            if (isset($written[GroupIndex::keyFor($planned->row)])) {
                $counts[$planned->outcome->action->value]++;
            } else {
                $counts['changed']++;
            }
        }
    }
}
