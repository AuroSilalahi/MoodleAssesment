<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRepository;
use PDO;

final class ImportPlanner
{
    public function __construct(
        private readonly InFileAnalyser $analyser,
        private readonly DiffClassifier $classifier,
    ) {
    }

    public static function forConnection(PDO $pdo, int $batchSize = 500): self
    {
        return new self(new InFileAnalyser(), new DiffClassifier(new EnrolmentRepository($pdo), $batchSize));
    }

    /**
     * Reads only. Throws CsvException at once when the file cannot be read.
     *
     * @return \Generator<int, PlannedRow>
     */
    public function plan(string $path): \Generator
    {
        return $this->classifier->classify($this->analyser->analyse($path));
    }
}
