<?php

namespace App\Shared\Audit\Backup;

final class BackupArrayComparator
{
    public static function equals(mixed $left, mixed $right): bool
    {
        if (is_array($left) && is_array($right)) {
            if (count($left) !== count($right)) {
                return false;
            }

            if (array_is_list($left) || array_is_list($right)) {
                if (! array_is_list($left) || ! array_is_list($right)) {
                    return false;
                }

                foreach ($left as $index => $value) {
                    if (! self::equals($value, $right[$index] ?? null)) {
                        return false;
                    }
                }

                return true;
            }

            $leftKeys = array_keys($left);
            $rightKeys = array_keys($right);
            sort($leftKeys, SORT_STRING);
            sort($rightKeys, SORT_STRING);

            if ($leftKeys !== $rightKeys) {
                return false;
            }

            foreach ($leftKeys as $key) {
                if (! self::equals($left[$key], $right[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $left === $right;
    }
}
