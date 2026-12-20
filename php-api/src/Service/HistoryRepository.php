<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

use PDO;

/**
 * Prediction history in SQLite. The connection opens on first use, so endpoints that do
 * not need the database keep working when it is unavailable.
 */
final class HistoryRepository
{
    private ?PDO $pdo = null;

    public function __construct(private readonly string $path)
    {
    }

    public function addSingle(
        float $probability,
        int $label,
        string $riskTier,
        ?string $modelVersion,
        string $requestId,
    ): void {
        $this->insert('single', 1, $probability, $label, $riskTier, $modelVersion, $requestId, [$riskTier => 1]);
    }

    /**
     * @param array<string, int> $tierCounts rows per risk tier
     */
    public function addBatch(int $rows, array $tierCounts, ?string $modelVersion, string $requestId): void
    {
        $this->insert('batch', $rows, null, null, null, $modelVersion, $requestId, $tierCounts);
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function latest(int $limit): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT id, created_at, kind, "rows", probability, label, risk_tier, model_version, request_id
             FROM predictions ORDER BY id DESC LIMIT :limit'
        );
        $statement->bindValue('limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * @return array{total: int, by_risk_tier: array<string, int>}
     */
    public function stats(): array
    {
        $row = $this->pdo()->query(
            'SELECT COALESCE(SUM("rows"), 0) AS total, COALESCE(SUM(low_rows), 0) AS low,
                    COALESCE(SUM(elevated_rows), 0) AS elevated, COALESCE(SUM(critical_rows), 0) AS critical
             FROM predictions'
        )->fetch();
        $total = $row['total'];
        unset($row['total']);

        return ['total' => $total, 'by_risk_tier' => $row];
    }

    /**
     * Throws a PDOException when the database cannot be opened or read.
     */
    public function ping(): void
    {
        $this->pdo()->query('SELECT 1 FROM predictions LIMIT 1');
    }

    /**
     * @param array<string, int> $tierCounts
     */
    private function insert(
        string $kind,
        int $rows,
        ?float $probability,
        ?int $label,
        ?string $riskTier,
        ?string $modelVersion,
        string $requestId,
        array $tierCounts,
    ): void {
        $this->pdo()->prepare(
            'INSERT INTO predictions (created_at, kind, "rows", probability, label, risk_tier, model_version,
                                      request_id, low_rows, elevated_rows, critical_rows)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            gmdate('Y-m-d\TH:i:s\Z'),
            $kind,
            $rows,
            $probability,
            $label,
            $riskTier,
            $modelVersion,
            $requestId,
            $tierCounts['low'] ?? 0,
            $tierCounts['elevated'] ?? 0,
            $tierCounts['critical'] ?? 0,
        ]);
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $pdo = new PDO('sqlite:' . $this->path, options: [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5, // wait up to 5 s when another request is writing
            ]);
            $pdo->exec(
                <<<'SQL'
                CREATE TABLE IF NOT EXISTS predictions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    created_at TEXT NOT NULL,
                    kind TEXT NOT NULL CHECK (kind IN ('single', 'batch')),
                    "rows" INTEGER NOT NULL,
                    probability REAL,
                    label INTEGER,
                    risk_tier TEXT,
                    model_version TEXT,
                    request_id TEXT NOT NULL,
                    low_rows INTEGER NOT NULL DEFAULT 0,
                    elevated_rows INTEGER NOT NULL DEFAULT 0,
                    critical_rows INTEGER NOT NULL DEFAULT 0
                )
                SQL
            );
            $this->pdo = $pdo;
        }

        return $this->pdo;
    }
}
