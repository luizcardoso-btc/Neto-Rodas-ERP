<?php
declare(strict_types=1);

namespace App;

/** Donos do estoque: a loja (NETO) e o credor (HEBERT), que tem pneus proprios guardados junto. */
final class StockOwner
{
    public const DEFAULT = 'NETO';

    /** @return string[] */
    public static function all(): array
    {
        $list = [self::DEFAULT, 'HEBERT'];
        foreach (Database::all('SELECT DISTINCT owner FROM products WHERE owner <> \'\' ORDER BY owner') as $r) {
            $list[] = upper((string) $r['owner']);
        }
        return array_values(array_unique($list));
    }

    public static function clean(mixed $v): string
    {
        $o = upper(trim(preg_replace('/[^\p{L}\p{N} ]/u', '', (string) $v) ?? ''));
        return $o === '' ? self::DEFAULT : mb_substr($o, 0, 30);
    }
}
