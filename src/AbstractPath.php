<?php
declare(strict_types=1);

namespace Compass;

abstract class AbstractPath implements \Stringable
{
    /** @var string */
    protected string $source = '';

    /** @var array<int|string, mixed> */
    protected array $items = [];

    /** Create the requested class without parsing a placeholder source. */
    protected static function newBlank(): static
    {
        return (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
    }

    /**
     * Path constructor.
     * @param string $source
     */
    public function __construct(string $source)
    {
        $this->setSource($source);
    }

    /**
     * @param string $source
     */
    abstract protected function parse(string $source): void;

    /**
     * @return string
     */
    abstract public function getSeparator(): string;

    /**
     *
     */
    abstract public function updateSource(): void;

    /**
     * @return $this
     */
    abstract public function reset(): static;

    /**
     * @return string
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * @param string $source
     */
    abstract public function setSource(string $source): void;

    /** @return array<int|string, mixed> */
    public function getAll(): array
    {
        return $this->items;
    }

    /** @param array<int|string, mixed> $items */
    abstract public function setAll(array $items): void;

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->source;
    }
}
