<?php

namespace App\Services\Stacks;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

/**
 * The errors of a stack file, by path, for example "websites.shop.environment.DB_HOST". The panel
 * collects all errors of the file before it answers, not only the first one.
 */
final class Errors
{
    /** @var array<string, list<string>> */
    private array $messages = [];

    public function add(string $path, string $message): void
    {
        if (! in_array($message, $this->messages[$path] ?? [], true)) {
            $this->messages[$path][] = $message;
        }
    }

    /**
     * Runs an existing helper of the panel. The helpers throw a ValidationException with their
     * own keys, for example "name" or "serverId": each message goes to $path. Null when the
     * helper threw.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T|null
     */
    public function at(string $path, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->add($path, $message);
                }
            }

            return null;
        }
    }

    /**
     * As at(), but each message goes to the key of the helper below $path, for example
     * "websites.shop.git.branch" for the key "branch".
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T|null
     */
    public function below(string $path, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->add("{$path}.{$key}", $message);
                }
            }

            return null;
        }
    }

    /** True when the path, or a path below it, has an error. */
    public function has(string $path): bool
    {
        foreach (array_keys($this->messages) as $key) {
            if ($key === $path || str_starts_with($key, $path.'.')) {
                return true;
            }
        }

        return false;
    }

    public function any(): bool
    {
        return $this->messages !== [];
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->messages;
    }

    public function count(): int
    {
        return array_sum(array_map('count', $this->messages));
    }

    /**
     * Stops the request with all errors (422), in the format of a Laravel validation error. In a
     * transaction, the exception rolls back each change.
     *
     * @throws HttpResponseException
     */
    public function throwIfAny(): void
    {
        if (! $this->any()) {
            return;
        }
        $count = $this->count();

        throw new HttpResponseException(response()->json([
            'message' => "The stack file has {$count} ".($count === 1 ? 'error' : 'errors').'.',
            'errors' => $this->messages,
        ], 422));
    }
}
