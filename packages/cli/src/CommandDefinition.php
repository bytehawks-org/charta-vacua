<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * Declares the arguments, options and help text of a command.
 */
final readonly class CommandDefinition
{
    /**
     * @param string $summaryKey message key of the one-line help text
     * @param string $owner module ID whose catalog holds the message keys
     * @param list<ArgumentDefinition> $arguments required arguments first
     * @param list<OptionDefinition> $options
     */
    public function __construct(
        public string $summaryKey,
        public string $owner = 'charta/core',
        public array $arguments = [],
        public array $options = [],
    ) {
        $optionalSeen = false;
        $names = [];
        foreach ($arguments as $argument) {
            if ($argument->required && $optionalSeen) {
                throw new \InvalidArgumentException('A required argument cannot follow an optional one.');
            }
            $optionalSeen = $optionalSeen || !$argument->required;
            $names[] = $argument->name;
        }
        $optionNames = array_map(static fn(OptionDefinition $o): string => $o->name, $options);
        if (count(array_unique($names)) !== count($names) || count(array_unique($optionNames)) !== count($optionNames)) {
            throw new \InvalidArgumentException('Duplicate argument or option name.');
        }
    }

    public function option(string $name): ?OptionDefinition
    {
        foreach ($this->options as $option) {
            if ($option->name === $name) {
                return $option;
            }
        }

        return null;
    }
}
