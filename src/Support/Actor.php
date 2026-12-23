<?php

declare(strict_types=1);

namespace Countersign\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A stable reference to a person, stored as a type and an ID rather than as personal data.
 */
final readonly class Actor
{
    public function __construct(public string $type, public string $id) {}

    public static function from(?object $person): ?self
    {
        $id = match (true) {
            $person instanceof Model => $person->getKey(),
            $person instanceof Authenticatable => $person->getAuthIdentifier(),
            default => $person->id ?? null,
        };

        if ($person === null || ! is_scalar($id) || (string) $id === '') {
            return null;
        }

        return new self($person instanceof Model ? $person->getMorphClass() : $person::class, (string) $id);
    }

    public function is(?self $other): bool
    {
        return $other !== null && $this->type === $other->type && $this->id === $other->id;
    }

    /**
     * Load the person again, or null when they are not an Eloquent model or no longer exist.
     */
    public function resolve(): ?Model
    {
        $class = Relation::getMorphedModel($this->type) ?? $this->type;

        return is_subclass_of($class, Model::class) ? $class::query()->find($this->id) : null;
    }
}
