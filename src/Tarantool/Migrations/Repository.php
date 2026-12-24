<?php

namespace Tarantool\Nosql\Migrations;

use Illuminate\Database\Migrations\DatabaseMigrationRepository;

/**
 * Migration repository that does not rely on multi-column ordering.
 *
 * Laravel's repository orders by batch and migration in one query, which
 * assumes SQL. This reads the migrations space by its primary index and
 * sorts in PHP instead. The table holds one row per migration, so the
 * scan is bounded and small. This is not a general query path and does
 * not relax the query builder's single-index rule for application code.
 */
class Repository extends DatabaseMigrationRepository
{
    protected function table()
    {
        return $this->getConnection()->table(
            $this->table,
            null,
            'id',
            ['id', 'migration', 'batch']
        );
    }

    public function getRan()
    {
        return array_map(
            fn ($row) => (string) $this->value($row, 'migration'),
            $this->sorted('asc')
        );
    }

    public function getMigrationBatches()
    {
        $batches = [];

        foreach ($this->sorted('asc') as $row) {
            $batches[(string) $this->value($row, 'migration')] = (int) $this->value($row, 'batch');
        }

        return $batches;
    }

    public function getMigrations($steps)
    {
        return array_slice($this->sorted('desc'), 0, (int) $steps);
    }

    public function getMigrationsByBatch($batch)
    {
        return array_values(array_filter(
            $this->sorted('desc'),
            fn ($row) => (int) $this->value($row, 'batch') === (int) $batch
        ));
    }

    public function getLast()
    {
        return $this->getMigrationsByBatch($this->getLastBatchNumber());
    }

    public function getLastBatchNumber()
    {
        $batches = array_map(
            fn ($row) => (int) $this->value($row, 'batch'),
            $this->rows()
        );

        return $batches === [] ? 0 : max($batches);
    }

    public function delete($migration)
    {
        foreach ($this->rows() as $row) {
            if ((string) $this->value($row, 'migration') !== (string) $migration->migration) {
                continue;
            }

            $this->table()->where(['id' => $this->value($row, 'id')])->delete();
        }
    }

    private function sorted($direction)
    {
        $rows = $this->rows();
        $factor = $direction === 'desc' ? -1 : 1;

        usort($rows, function ($a, $b) use ($factor) {
            $batch = (int) $this->value($a, 'batch') <=> (int) $this->value($b, 'batch');

            if ($batch !== 0) {
                return $batch * $factor;
            }

            return strcmp(
                (string) $this->value($a, 'migration'),
                (string) $this->value($b, 'migration')
            ) * $factor;
        });

        return $rows;
    }

    private function rows()
    {
        $rows = $this->table()
            ->where(['id' => ['>=' => 0]])
            ->orderBy('id', 'asc')
            ->get();

        return is_array($rows) ? $rows : $rows->all();
    }

    private function value($row, $key)
    {
        return is_array($row) ? ($row[$key] ?? null) : ($row->{$key} ?? null);
    }
}