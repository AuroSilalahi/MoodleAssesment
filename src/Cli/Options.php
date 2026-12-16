<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use InvalidArgumentException;

final class Options
{
    public const FORMATS = ['text', 'json'];

    private function __construct(
        public readonly string $command,
        public readonly ?string $file = null,
        public readonly bool $dryRun = false,
        public readonly string $format = 'text',
    ) {
    }

    /**
     * @param list<string> $args the arguments after the script name
     * @throws InvalidArgumentException
     */
    public static function parse(array $args): self
    {
        if ($args === []) {
            throw new InvalidArgumentException('No command given.');
        }

        $command = array_shift($args);

        if (in_array($command, ['help', '--help', '-h'], true)) {
            return new self('help');
        }

        return match ($command) {
            'create-schema' => self::parseCreateSchema($args),
            'import' => self::parseImport($args),
            default => throw new InvalidArgumentException("Unknown command: $command"),
        };
    }

    /** @param list<string> $args */
    private static function parseCreateSchema(array $args): self
    {
        if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
            return new self('help');
        }
        if ($args !== []) {
            throw new InvalidArgumentException('create-schema takes no arguments, got: ' . $args[0]);
        }

        return new self('create-schema');
    }

    /** @param list<string> $args */
    private static function parseImport(array $args): self
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];

            if ($arg === '--help' || $arg === '-h') {
                return new self('help');
            }
            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            [$name, $value] = array_pad(explode('=', $arg, 2), 2, null);

            if ($name !== '--file' && $name !== '--format') {
                throw new InvalidArgumentException(
                    str_starts_with($arg, '-') ? "Unknown option: $arg" : "Unexpected argument: $arg"
                );
            }

            if ($value === null) {
                $i++;
                if (!isset($args[$i])) {
                    throw new InvalidArgumentException("Option $name needs a value.");
                }
                $value = $args[$i];
            }

            if ($name === '--file') {
                if ($file !== null) {
                    throw new InvalidArgumentException('Option --file was given more than once.');
                }
                $file = $value;
            } else {
                $format = $value;
            }
        }

        if ($file === null || $file === '') {
            throw new InvalidArgumentException('Option --file is required.');
        }
        if (!in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Invalid format \"$format\". Use json or text.");
        }

        return new self('import', $file, $dryRun, $format);
    }
}
