<?php

declare(strict_types=1);

namespace Verti\Seismo\Collectors;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Queue\QueueableCollection;
use Illuminate\Contracts\Queue\QueueableEntity;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use ReflectionClass;
use ReflectionObject;
use ReflectionProperty;
use UnitEnum;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Support\Scrubber;

/**
 * Reads what a job was created with. Only raw property values are read: calling getters or toArray()
 * could run queries inside the request being measured.
 */
final class JobDataCollector
{
    public const int MAX_BYTES = 2048;

    private const int MAX_DEPTH = 5;

    private const int MAX_VALUES = 200;

    private int $valuesLeft = 0;

    public function __construct(
        private readonly Scrubber $scrubber,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function collect(object $job, SeismoConfig $config): array
    {
        if ($job instanceof ShouldBeEncrypted || $job instanceof Closure) {
            return [];
        }

        $this->valuesLeft = self::MAX_VALUES;
        $class = new ReflectionClass($job);
        $data = [];

        // Constructor arguments only, so the queue settings from Queueable ($queue, $delay, …) stay out.
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $property = $this->findProperty($class, $parameter->getName());

            if ($property !== null && $this->isReadable($property, $job)) {
                $data[$parameter->getName()] = $this->normalize($property->getValue($job), 1);
            }
        }

        return $this->scrubber->scrubArray($data, $config, self::MAX_BYTES);
    }

    private function normalize(mixed $value, int $depth): mixed
    {
        if ($this->valuesLeft-- <= 0) {
            return '[TRUNCATED]';
        }

        if (is_float($value) && ! is_finite($value)) {
            return (string) $value;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            return $depth >= self::MAX_DEPTH ? '[MAX_DEPTH]' : $this->normalizeItems($value, $depth);
        }

        return is_object($value) ? $this->normalizeObject($value, $depth) : '[UNSERIALIZABLE]';
    }

    private function normalizeObject(object $value, int $depth): mixed
    {
        if ($value instanceof QueueableEntity) {
            return ['@class' => $value::class, 'id' => $value->getQueueableId()];
        }

        if ($value instanceof QueueableCollection) {
            return ['@class' => $value->getQueueableClass() ?? $value::class, 'ids' => array_slice($value->getQueueableIds(), 0, $this->valuesLeft)];
        }

        if ($value instanceof UnitEnum) {
            return $value instanceof BackedEnum ? $value->value : $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::RFC3339_EXTENDED);
        }

        if ($value instanceof Closure || $depth >= self::MAX_DEPTH) {
            return '['.$value::class.']';
        }

        $data = ['@class' => $value::class];

        foreach ($this->properties($value) as $name => $property) {
            if ($this->valuesLeft <= 0) {
                break;
            }

            $data[$name] = $this->normalize($property->getValue($value), $depth + 1);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function normalizeItems(array $items, int $depth): array
    {
        $data = [];

        foreach ($items as $key => $item) {
            if ($this->valuesLeft <= 0) {
                break;
            }

            $data[$key] = $this->normalize($item, $depth + 1);
        }

        return $data;
    }

    /**
     * @return array<string, ReflectionProperty>
     */
    private function properties(object $value): array
    {
        $properties = [];

        // getProperties() leaves out the private properties of parent classes.
        for ($class = new ReflectionObject($value); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($this->isReadable($property, $value)) {
                    $properties[$property->getName()] ??= $property;
                }
            }
        }

        return $properties;
    }

    private function findProperty(ReflectionClass $class, string $name): ?ReflectionProperty
    {
        for (; $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name);
            }
        }

        return null;
    }

    private function isReadable(ReflectionProperty $property, object $object): bool
    {
        return ! $property->isStatic() && ! $property->isVirtual() && $property->isInitialized($object);
    }
}
