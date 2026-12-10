<?php
declare(strict_types=1);

namespace Qeeid\ArabicSearch;

/**
 * Arabic search in MySQL / MariaDB.
 *
 * No collation treats أ/ا, ة/ه or ى/ي as equal (utf8mb4_unicode_ci only ignores harakat),
 * so we keep a normalized copy of the text in a STORED generated column (see sql/) and run
 * the visitor's query through exactly the same normalization.
 */
final class ArabicSearch
{
    /** Same rules as the generated column: alef forms -> ا, ة -> ه, ى -> ي, no harakat/tatweel. */
    public static function norm(string $s): string
    {
        $s = (string) preg_replace('/[\x{064B}-\x{065F}\x{0640}]/u', '', $s);
        return strtr($s, ['آ' => 'ا', 'أ' => 'ا', 'إ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    }

    /** LIKE pattern for a normalized column (works everywhere, full scan). */
    public static function like(string $q): string
    {
        return '%' . addcslashes(self::norm(trim($q)), '%_\\') . '%';
    }

    /**
     * BOOLEAN MODE query for MATCH(col_norm) AGAINST(? IN BOOLEAN MODE):
     * every word required, operators stripped, and each word matched with or without «ال».
     * Words shorter than $minToken (innodb_ft_min_token_size, default 3) are dropped.
     */
    public static function fulltext(string $q, int $minToken = 3): string
    {
        $al = 'ال';
        $parts = [];
        foreach (preg_split('/\s+/u', self::norm(trim($q)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            $w = (string) preg_replace('/[+\-<>()~*"@]/u', '', $w);
            if (mb_strlen($w) < $minToken) {
                continue;
            }
            $alt = str_starts_with($w, $al) ? mb_substr($w, 2) : $al . $w;
            $parts[] = mb_strlen($alt) >= $minToken ? "+($w $alt)" : "+$w";
        }
        return implode(' ', $parts);
    }

    /**
     * SQL to add the normalized column and its FULLTEXT index (MariaDB 10.5+; test on MySQL 8
     * before production — its regex engine differs). Identifiers are validated.
     */
    public static function migration(string $table, string $column, int $length = 255): string
    {
        foreach ([$table, $column] as $id) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $id)) {
                throw new \InvalidArgumentException("Bad identifier: $id");
            }
        }
        $norm = $column . '_norm';
        // Letters by code point (CHAR(0xD8A7 USING utf8mb4)), not literals or X'..': MariaDB 10.11
        // stored _utf8mb4 X'D8A7' inside the column definition as the text 'xD8xA7'.
        return <<<SQL
ALTER TABLE `$table`
  ADD COLUMN `$norm` VARCHAR($length) AS (
    REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(`$column`,
      '[\\\\x{0622}\\\\x{0623}\\\\x{0625}\\\\x{0671}]', CHAR(0xD8A7 USING utf8mb4)),
      '\\\\x{0629}', CHAR(0xD987 USING utf8mb4)),
      '\\\\x{0649}', CHAR(0xD98A USING utf8mb4)),
      '[\\\\x{064B}-\\\\x{065F}\\\\x{0640}]', '')
  ) STORED,
  ADD FULLTEXT KEY `ft_$norm` (`$norm`);
SQL;
    }

    /**
     * Search helper. Uses FULLTEXT when the query has usable words, LIKE otherwise.
     * @return list<array<string,mixed>>
     */
    public static function search(\PDO $db, string $table, string $column, string $q, array $select = ['id'], int $limit = 20): array
    {
        foreach ([$table, $column, ...$select] as $id) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $id)) {
                throw new \InvalidArgumentException("Bad identifier: $id");
            }
        }
        $cols = implode(', ', array_map(fn ($c) => "`$c`", $select));
        $norm = "`{$column}_norm`";
        $ft = self::fulltext($q);
        if ($ft !== '') {
            $st = $db->prepare("SELECT $cols FROM `$table` WHERE MATCH($norm) AGAINST (? IN BOOLEAN MODE) LIMIT " . (int) $limit);
            $st->execute([$ft]);
        } else {
            $st = $db->prepare("SELECT $cols FROM `$table` WHERE $norm LIKE ? LIMIT " . (int) $limit);
            $st->execute([self::like($q)]);
        }
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
}
