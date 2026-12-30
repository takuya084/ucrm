<?php

namespace Tests\Support;

use Illuminate\Database\Connection;

final class MySqlForeignKeys
{
    public static function violations(Connection $db): array
    {
        if ($db->getDriverName() !== 'mysql' || (int) $db->scalar('SELECT @@foreign_key_checks') !== 1) {
            throw new \RuntimeException('Expected MySQL with foreign keys enabled');
        }

        $keys = $db->select('SELECT TABLE_NAME AS tbl, CONSTRAINT_NAME AS fk, COLUMN_NAME AS col,
            REFERENCED_TABLE_NAME AS parent_tbl, REFERENCED_COLUMN_NAME AS parent_col
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
            AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY ORDINAL_POSITION');
        if (!$keys) {
            throw new \RuntimeException('Expected foreign keys in the fixture database');
        }
        $violations = [];
        foreach (collect($keys)->groupBy(fn ($k) => $k->tbl.'.'.$k->fk) as $name => $parts) {
            $key = $parts->first();
            $rows = $db->table($key->tbl.' as child')->leftJoin($key->parent_tbl.' as parent', function ($join) use ($parts) {
                foreach ($parts as $part) {
                    $join->on('child.'.$part->col, '=', 'parent.'.$part->parent_col);
                }
            });
            foreach ($parts as $part) {
                $rows->whereNotNull('child.'.$part->col);
            }
            if ($rows->whereNull('parent.'.$key->parent_col)->exists()) {
                $violations[] = $name;
            }
        }

        return $violations;
    }
}
