<?php

declare(strict_types=1);

//--------------------------------------------------
// Split a SQL script into individual statements.
//
// Supports:
// - Single and double quoted strings
// - Backtick quoted identifiers
// - Escaped characters
// - Doubled quote characters
// - Single-line comments
// - Block comments
//
// Does not support:
// - DELIMITER directives
// - Stored procedures and compound statements
// - Executable SQL comments
//--------------------------------------------------

function split_sql_statements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $quote = null;

    // Remove UTF-8 byte order mark.

    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        $sql = substr($sql, 3);
    }

    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {

        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';
        $third = $sql[$i + 2] ?? '';

        //--------------------------------------------------
        // Handle quoted strings and identifiers
        //--------------------------------------------------

        if ($quote !== null) {

            $buffer .= $char;

            // Handle backslash escapes in strings.

            if (
                $quote !== '`' &&
                $char === '\\' &&
                $next !== ''
            ) {
                $buffer .= $next;
                $i++;
                continue;
            }

            // Handle doubled quote characters.

            if ($char === $quote) {

                if ($next === $quote) {
                    $buffer .= $next;
                    $i++;
                    continue;
                }

                $quote = null;
            }

            continue;
        }

        //--------------------------------------------------
        // Start quoted string or identifier
        //--------------------------------------------------

        if (
            $char === "'" ||
            $char === '"' ||
            $char === '`'
        ) {
            $quote = $char;
            $buffer .= $char;
            continue;
        }

        //--------------------------------------------------
        // Handle single-line comments
        //--------------------------------------------------

        if (
            $char === '#' ||
            (
                $char === '-' &&
                $next === '-' &&
                ($third === '' || ord($third) <= 32)
            )
        ) {

            while (
                $i < $length &&
                $sql[$i] !== "\n" &&
                $sql[$i] !== "\r"
            ) {
                $i++;
            }

            $buffer .= "\n";
            continue;
        }

        //--------------------------------------------------
        // Handle block comments
        //--------------------------------------------------

        if ($char === '/' && $next === '*') {

            // Reject executable comments and optimizer hints.

            if (
                $third === '!' ||
                $third === '+' ||
                strtoupper($third) === 'M'
                && ($sql[$i + 3] ?? '') === '!'
            ) {
                throw new RuntimeException(
                    'Executable SQL comments are not supported.'
                );
            }

            $end = strpos($sql, '*/', $i + 2);

            if ($end === false) {
                throw new RuntimeException(
                    'Unterminated SQL block comment.'
                );
            }

            $i = $end + 1;
            $buffer .= ' ';

            continue;
        }

        //--------------------------------------------------
        // Handle statement separator
        //--------------------------------------------------

        if ($char === ';') {

            $statement = trim($buffer);

            if ($statement !== '') {
                $statements[] = $statement;
            }

            $buffer = '';

            continue;
        }

        $buffer .= $char;
    }

    //--------------------------------------------------
    // Validate remaining SQL
    //--------------------------------------------------

    if ($quote !== null) {
        throw new RuntimeException(
            'Unterminated SQL string or identifier.'
        );
    }

    $statement = trim($buffer);

    if ($statement !== '') {
        $statements[] = $statement;
    }

    //--------------------------------------------------
    // Reject unsupported SQL directives
    //--------------------------------------------------

    foreach ($statements as $statement) {

        if (preg_match('/^DELIMITER\b/i', $statement)) {
            throw new RuntimeException(
                'DELIMITER directives are not supported.'
            );
        }
    }

    return $statements;
}