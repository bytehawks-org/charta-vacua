<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Value type of a configuration option. Parsing is strict: no type coercion.
 */
enum ConfigType
{
    case String;
    case Int;
    case Bool;
    case StringList;
    /**
     * An object of non-empty, non-numeric string keys to non-empty lists of non-empty
     * strings, for example `{"it-CH": ["it", "en"]}`. At most
     * {@see ConfigOption::MAP_MAX_ENTRIES} entries and
     * {@see ConfigOption::MAP_MAX_ITEMS} items per list. In the environment
     * the value is a JSON object (strict decoder), for example
     * `CHARTA_CONTENT__FALLBACK='{"it-CH":["it","en"]}'`.
     */
    case StringListMap;
    /** A string restricted to {@see ConfigOption::$allowedValues}. */
    case Enum;
}
