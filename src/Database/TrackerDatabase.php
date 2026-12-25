<?php

namespace Ikidnapmyself\AiCostTracker\Database;

final class TrackerDatabase
{
    public static function connectionName(): ?string
    {
        $connection = config('ai-cost-tracker.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    public static function table(): string
    {
        $table = config('ai-cost-tracker.database.table');

        return is_string($table) && $table !== '' ? $table : 'model_calls';
    }
}
