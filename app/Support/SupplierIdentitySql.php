<?php

namespace App\Support;

use Illuminate\Database\Connection;
use PDO;

/** Fixed-column expressions; never interpolate user input into SQL. */
class SupplierIdentitySql
{
    // Unicode White_Space, including every separator accepted by SupplierRules.
    private const SPACES = '\0009\000A\000B\000C\000D\0020\0085\00A0\1680\2000\2001\2002\2003\2004\2005\2006\2007\2008\2009\200A\2028\2029\202F\205F\3000';

    public static function expression(Connection $connection, bool $tax = false): string
    {
        $column = $tax ? 'inn' : 'name';
        if ($connection->getDriverName() === 'sqlite') {
            $function = $tax ? 'teg_supplier_inn_key' : 'teg_supplier_name_key';
            $connection->getPdo()->sqliteCreateFunction($function,
                $tax ? SupplierRules::innKey(...) : SupplierRules::nameKey(...), 1, PDO::SQLITE_DETERMINISTIC);

            return "$function($column)";
        }

        $replacement = $tax ? '' : str_repeat(' ', 25);
        $translated = "translate(coalesce($column, ''), U&'".self::SPACES."', '$replacement')";

        return $tax ? "lower($translated)" : "lower(btrim(regexp_replace($translated, ' +', ' ', 'g')))";
    }
}
