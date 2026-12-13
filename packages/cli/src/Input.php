<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * Parsed arguments and options of one command invocation.
 *
 * Accepted forms: `--opt`, `--opt=value`, `--opt value` (only for options
 * declared with a value) and `--` (everything after it is positional). A lone
 * `-` is positional. Any other token that starts with `-` is an unknown
 * option: M0 has no short options.
 */
final readonly class Input
{
    /**
     * @param array<string, string> $arguments name => value
     * @param array<string, string|true> $options name => value, or true for a flag
     */
    private function __construct(
        private array $arguments,
        private array $options,
    ) {}

    /**
     * @param list<string> $tokens the tokens after the command name
     *
     * @throws UsageException
     */
    public static function parse(CommandDefinition $definition, array $tokens): self
    {
        $positional = [];
        $options = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '--') {
                array_push($positional, ...array_slice($tokens, $i + 1));
                break;
            }
            if (!str_starts_with($token, '-') || $token === '-') {
                $positional[] = $token;
                continue;
            }
            if (!str_starts_with($token, '--')) {
                throw new UsageException(CliErrorCode::UnknownOption, ['name' => $token]);
            }
            $body = substr($token, 2);
            $eq = strpos($body, '=');
            $name = $eq === false ? $body : substr($body, 0, $eq);
            $inline = $eq === false ? null : substr($body, $eq + 1);
            $option = $definition->option($name);
            if ($option === null) {
                throw new UsageException(CliErrorCode::UnknownOption, ['name' => '--' . $name]);
            }
            if (!$option->takesValue) {
                if ($inline !== null) {
                    throw new UsageException(CliErrorCode::OptionTakesNoValue, ['name' => '--' . $name]);
                }
                $options[$name] = true;
                continue;
            }
            if ($inline === null) {
                $next = $tokens[$i + 1] ?? null;
                if ($next === null) {
                    throw new UsageException(CliErrorCode::OptionRequiresValue, ['name' => '--' . $name]);
                }
                $inline = $next;
                $i++;
            }
            $options[$name] = $inline;
        }

        $arguments = [];
        foreach ($definition->arguments as $index => $argument) {
            if (isset($positional[$index])) {
                $arguments[$argument->name] = $positional[$index];
            } elseif ($argument->required) {
                throw new UsageException(CliErrorCode::MissingArgument, ['name' => $argument->name]);
            }
        }
        if (count($positional) > count($definition->arguments)) {
            throw new UsageException(CliErrorCode::UnexpectedArgument, ['name' => $positional[count($definition->arguments)]]);
        }

        return new self($arguments, $options);
    }

    /**
     * Value of a declared argument, or null for an optional one that was not given.
     */
    public function argument(string $name): ?string
    {
        return $this->arguments[$name] ?? null;
    }

    /**
     * True when the flag or the option was given.
     */
    public function has(string $name): bool
    {
        return isset($this->options[$name]);
    }

    /**
     * Value of an option declared with a value; null when not given.
     */
    public function option(string $name): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
