<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

/**
 * PostgreSQL dialect helpers. PostgreSQL-specific syntax stays here and in the
 * migrator (portability note of ADR-023).
 */
final class Dialect
{
    /** Longest identifier PostgreSQL keeps (NAMEDATALEN - 1). */
    private const int MAX_IDENTIFIER_BYTES = 63;

    /**
     * Quotes a table, column or schema name.
     *
     * The caller must take the name from an allowlist: quoting is a second
     * barrier, not a way to accept user input. Only plain names are accepted
     * (letters, digits, underscore, not starting with a digit), so the result
     * needs no escaping and a qualified name must be quoted part by part.
     *
     * @throws DatabaseException with `database.invalid_identifier` for any other text
     */
    public function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) !== 1 || strlen($identifier) > self::MAX_IDENTIFIER_BYTES) {
            throw new DatabaseException(DatabaseErrorCode::InvalidIdentifier, 'The identifier is not a plain name of at most 63 bytes.');
        }

        return '"' . $identifier . '"';
    }
}
