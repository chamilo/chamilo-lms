<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

/**
 * Quotes the table "user" in a raw SQL statement. "user" is a reserved word in PostgreSQL ("FROM user" is a
 * syntax error, "user.id" too), while MySQL/MariaDB and SQLite accept it bare, and a hundred places of the
 * legacy code write it that way. The ORM and the DBAL schema tool already quote it.
 *
 * Only the places where a table can appear are touched: after FROM, JOIN, INTO, UPDATE, TABLE, TRUNCATE,
 * REFERENCES, in a FROM list after a comma, and as a "user." qualifier. Anything inside a string literal,
 * a quoted identifier or a comment is left alone, and so is a "user" column (u.user, SELECT user).
 *
 * PostgreSQL also folds an unquoted alias to lower case, while MySQL and SQLite keep it and the legacy code reads
 * the rows by that exact key ("AS totalScore" then $row['totalScore']). A camelCase word (not a function call, not a
 * named parameter) is therefore quoted wherever it appears: no column of the schema has an upper case letter, so
 * only aliases are concerned.
 *
 * LIKE is case-insensitive on MySQL/MariaDB (utf8mb4_unicode_ci) and case-sensitive on PostgreSQL: the operator is
 * written ILIKE (NOT LIKE becomes NOT ILIKE) so that a search finds "Smith" with "smith" on both. The ESCAPE clause
 * and the pattern are untouched.
 */
final class ReservedTableSqlRewriter
{
    private const TABLE_KEYWORDS = ['FROM', 'JOIN', 'INTO', 'UPDATE', 'TABLE', 'TRUNCATE', 'REFERENCES', 'ONLY'];

    // A word that starts in lower case and has an upper case letter later: userId, totalScore (never a keyword).
    private const CAMEL_CASE_WORD = '/\A[a-z_][a-z0-9_]*[A-Z][A-Za-z0-9_]*\z/';

    private const CAMEL_CASE = '/(?<![A-Za-z0-9_$:])[a-z_][a-z0-9_]*[A-Z]/';

    private const CLAUSE_KEYWORDS = ['SELECT', 'FROM', 'WHERE', 'GROUP', 'ORDER', 'HAVING', 'SET', 'ON', 'VALUES', 'LIMIT', 'USING', 'RETURNING', 'UNION'];

    public static function rewrite(string $sql): string
    {
        // Cheap exit: nothing named user, no LIKE and no camelCase alias in the statement.
        $hasUser = false !== stripos($sql, 'user') && 1 === preg_match('/(?<![A-Za-z0-9_$])user(?![A-Za-z0-9_$])/i', $sql);
        $hasLike = false !== stripos($sql, 'like') && 1 === preg_match('/(?<![A-Za-z0-9_$])like(?![A-Za-z0-9_$])/i', $sql);
        if (!$hasUser && !$hasLike && 0 === preg_match(self::CAMEL_CASE, $sql)) {
            return $sql;
        }

        $length = \strlen($sql);
        $out = '';
        $i = 0;
        $previous = '';   // previous significant token (upper case word or punctuation)
        $clause = '';     // last clause keyword seen at the current nesting level
        $clauses = [];    // stack of clauses for parentheses

        while ($i < $length) {
            $c = $sql[$i];

            if ("'" === $c || '"' === $c || '`' === $c) {
                $end = self::skipQuoted($sql, $i, $c);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                $previous = 'QUOTED';

                continue;
            }
            if ('-' === $c && '-' === ($sql[$i + 1] ?? '')) {
                $end = strpos($sql, "\n", $i);
                $end = false === $end ? $length : $end;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;

                continue;
            }
            if ('/' === $c && '*' === ($sql[$i + 1] ?? '')) {
                $end = strpos($sql, '*/', $i + 2);
                $end = false === $end ? $length : $end + 2;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;

                continue;
            }
            if (ctype_space($c)) {
                $out .= $c;
                ++$i;

                continue;
            }
            if (ctype_alpha($c) || '_' === $c) {
                $start = $i;
                while ($i < $length && (ctype_alnum($sql[$i]) || '_' === $sql[$i] || '$' === $sql[$i])) {
                    ++$i;
                }
                $word = substr($sql, $start, $i - $start);
                $upper = strtoupper($word);

                if (1 === preg_match(self::CAMEL_CASE_WORD, $word) && ':' !== ($sql[$start - 1] ?? '') && '(' !== self::nextSignificant($sql, $i)) {
                    // PostgreSQL folds an unquoted alias to lower case ("AS totalScore" is read back as "totalscore"),
                    // so the camelCase aliases of the legacy queries are quoted to keep the key they ask for.
                    $out .= '"'.$word.'"';
                    $previous = 'QUOTED';

                    continue;
                }

                if ('LIKE' === $upper && '(' !== $previous && '.' !== ($sql[$start - 1] ?? '')) {
                    // CREATE TABLE t (LIKE other) is a table clause, not the operator.
                    $out .= ctype_upper($word) ? 'ILIKE' : 'ilike';
                    $previous = 'ILIKE';

                    continue;
                }

                if ('USER' === $upper) {
                    $isTable = \in_array($previous, self::TABLE_KEYWORDS, true)
                        || (',' === $previous && 'FROM' === $clause)
                        || '.' === ($sql[$i] ?? '');
                    // "FROM user user" (an alias named like the table) needs the alias quoted too.
                    $isTable = $isTable || 'USER_TABLE' === $previous;
                    if ($isTable) {
                        $out .= '"user"';
                        $previous = 'USER_TABLE' === $previous ? 'USER_ALIAS' : 'USER_TABLE';

                        continue;
                    }
                }

                if (\in_array($upper, self::CLAUSE_KEYWORDS, true)) {
                    $clause = 'JOIN' === $upper ? 'FROM' : $upper;
                } elseif ('JOIN' === $upper) {
                    $clause = 'FROM';
                }
                $out .= $word;
                $previous = $upper;

                continue;
            }
            if ('(' === $c) {
                $clauses[] = $clause;
                $clause = '';
            } elseif (')' === $c) {
                $clause = array_pop($clauses) ?? '';
            }
            $out .= $c;
            ++$i;
            $previous = $c;
        }

        return $out;
    }

    /**
     * The first character after $position that is not white space ('' at the end).
     */
    private static function nextSignificant(string $sql, int $position): string
    {
        $length = \strlen($sql);
        while ($position < $length && ctype_space($sql[$position])) {
            ++$position;
        }

        return $sql[$position] ?? '';
    }

    /**
     * Index just after the quoted run starting at $start; a doubled quote character is an escape.
     */
    private static function skipQuoted(string $sql, int $start, string $quote): int
    {
        $length = \strlen($sql);
        $i = $start + 1;
        while ($i < $length) {
            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }
            ++$i;
        }

        return $length;
    }
}
