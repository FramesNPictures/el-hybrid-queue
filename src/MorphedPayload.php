<?php

namespace FNP\ElHybridQueue;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Relations\Relation;
use RuntimeException;
use stdClass;

/**
 * Swaps job classes for their morph map aliases while a payload is stored, so that
 * a job class can be renamed or moved while its jobs are waiting.
 */
class MorphedPayload
{
    /** Marks the payloads that contain aliases. */
    protected const MARKER = 'morphed';

    /** Cannot occur in a class name, so it tells aliases and classes apart. */
    protected const PREFIX = '@';

    public function __construct(protected Container $container) {}

    /**
     * Replace classes by their alias. Payloads without any mapped class are returned as they are.
     */
    public function toAliases(string $payload): string
    {
        if (empty(Relation::morphMap())) {
            return $payload;
        }

        $decoded = json_decode($payload);

        // String based jobs ("Handler@method") have no serialized command.
        if (($decoded->job ?? null) !== 'Illuminate\Queue\CallQueuedHandler@call'
            || ! is_string($decoded->data->command ?? null)) {
            return $payload;
        }

        $found = false;

        $command = $this->renameClasses($decoded->data->command, function (string $class) use (&$found): string {
            $alias = (string) Relation::getMorphAlias($class);

            if ($alias === $class) {
                return $class;
            }

            $found = true;

            return self::PREFIX . $alias;
        });

        if ( ! $found) {
            return $payload;
        }

        $decoded->data->command = $command;
        $decoded->{self::MARKER} = true;

        return $this->encode($this->renameJob(
            $decoded,
            fn (string $class): string => (string) Relation::getMorphAlias($class)
        ));
    }

    /**
     * Replace aliases by the classes they currently stand for.
     *
     * @throws RuntimeException If an alias is no longer in the morph map
     */
    public function toClasses(string $payload): string
    {
        if ( ! str_contains($payload, '"' . self::MARKER . '":true')) {
            return $payload;
        }

        $decoded = json_decode($payload);

        if (($decoded->{self::MARKER} ?? false) !== true) {
            return $payload;
        }

        unset($decoded->{self::MARKER});

        $decoded->data->command = $this->renameClasses(
            $decoded->data->command,
            fn (string $name): string => str_starts_with($name, self::PREFIX)
                ? $this->classFor(substr($name, strlen(self::PREFIX)))
                : $name
        );

        return $this->encode($this->renameJob(
            $decoded,
            fn (string $name): string => Relation::getMorphedModel($name) ?? $name
        ));
    }

    /**
     * Rename the job outside of the serialized command. A custom display name is kept.
     */
    protected function renameJob(stdClass $payload, Closure $rename): stdClass
    {
        $current = $payload->data->commandName ?? null;

        if (is_string($current)) {
            $payload->data->commandName = $rename($current);

            if (($payload->displayName ?? null) === $current) {
                $payload->displayName = $payload->data->commandName;
            }
        }

        return $payload;
    }

    protected function renameClasses(string $command, Closure $rename): string
    {
        if (str_starts_with($command, 'O:')) {
            return SerializedClassNames::rename($command, $rename);
        }

        // ShouldBeEncrypted jobs
        $encrypter = $this->container->make(Encrypter::class);

        return $encrypter->encrypt(SerializedClassNames::rename($encrypter->decrypt($command), $rename));
    }

    protected function classFor(string $alias): string
    {
        return Relation::getMorphedModel($alias)
            ?? throw new RuntimeException("The job alias [{$alias}] is not defined in the morph map.");
    }

    protected function encode(stdClass $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
