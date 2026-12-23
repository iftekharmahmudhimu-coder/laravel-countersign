<?php

declare(strict_types=1);

namespace Countersign\Ledger;

use Countersign\Exceptions\CountersignException;
use Countersign\ProposedAction;
use Countersign\Support\Canonical;

/**
 * Keyed hashes for ledger entries and action arguments. The first key signs; every key verifies.
 */
final readonly class Signer
{
    /** @var non-empty-list<string> */
    private array $keys;

    /**
     * @param  array<array-key, mixed>  $keys
     */
    public function __construct(array $keys)
    {
        $keys = array_values(array_filter($keys, fn (mixed $key): bool => is_string($key) && trim($key) !== ''));

        if ($keys === []) {
            throw new CountersignException('Countersign needs a signing key. Set APP_KEY or COUNTERSIGN_KEY.');
        }

        // Derive a separate key so that ledger signatures are never interchangeable with other uses of APP_KEY...
        $this->keys = array_map(fn (string $key): string => hash_hmac('sha256', 'countersign', $this->parse($key), true), $keys);
    }

    public function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->keys[0]);
    }

    public function verify(string $payload, string $signature): bool
    {
        foreach ($this->keys as $key) {
            if (hash_equals(hash_hmac('sha256', $payload, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The signature under every known key, for looking up values signed before a key was rotated.
     *
     * @return non-empty-list<string>
     */
    public function candidates(string $payload): array
    {
        return array_map(fn (string $key): string => hash_hmac('sha256', $payload, $key), $this->keys);
    }

    /**
     * The payload identifying exactly one tool with exactly these arguments.
     */
    public static function actionPayload(ProposedAction $action): string
    {
        return 'action:'.Canonical::json([$action->toolClass, $action->tool, $action->arguments]);
    }

    private function parse(string $key): string
    {
        $key = trim($key);

        if (! str_starts_with($key, 'base64:')) {
            return $key;
        }

        $decoded = base64_decode(substr($key, 7), true);

        return is_string($decoded) && $decoded !== '' ? $decoded : throw new CountersignException('A Countersign key is not valid base64.');
    }
}
