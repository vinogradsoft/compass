<?php
declare(strict_types=1);

namespace Compass;

class Query extends AbstractPath
{
    protected QueryStrategy $strategy;

    /**
     * @param string $source
     * @param QueryStrategy|null $strategy
     */
    public function __construct(string $source, ?QueryStrategy $strategy = null)
    {
        $this->initUrlQuery($strategy);
        parent::__construct($source);
    }

    /**
     * @param QueryStrategy|null $strategy
     * @return $this
     */
    protected function initUrlQuery(?QueryStrategy $strategy = null): static
    {
        $this->strategy = $strategy ?? new DefaultQueryStrategy();
        return $this;
    }

    /**
     * @param QueryStrategy|null $strategy
     * @return static
     */
    public static function createBlank(?QueryStrategy $strategy = null): static
    {
        return static::newBlank()->initUrlQuery($strategy);
    }

    /**
     * @param QueryStrategy $strategy
     */
    public function setStrategy(QueryStrategy $strategy): void
    {
        $this->strategy = $strategy;
    }

    /**
     * @return QueryStrategy
     */
    public function getStrategy(): QueryStrategy
    {
        return $this->strategy;
    }

    /**
     */
    protected function parse(string $source): void
    {
        $separators = (string)ini_get('arg_separator.input');
        // Plain, nonempty names survive parse_str() unchanged. Empty names
        // must be removed before PHP counts fields against max_input_vars.
        if ($separators === '&' && preg_match('/\A[\w-]+(?:=[^&]*)?(?:&[\w-]+(?:=[^&]*)?)*\z/', $source)) {
            parse_str($source, $items);
            $this->items = $items;
        } else {
            $this->items = self::parsePreservingNames($source, $separators);
        }
    }

    /** @return array<int|string, mixed> */
    private static function parsePreservingNames(string $source, string $separators): array
    {
        // Split on every separator parse_str() accepts before assigning temporary
        // keys. Otherwise a field such as ";0=zero" can overwrite the first key.
        if ($separators !== '&') {
            $source = str_replace(str_split($separators), '&', $source);
        }

        // parse_str rewrites dots and spaces in top-level names. Let it parse
        // array indices and values under temporary numeric keys instead.
        $keys = [];
        $fields = [];
        foreach (explode('&', $source) as $field) {
            [$key, $value] = array_pad(explode('=', $field, 2), 2, '');
            $key = urldecode($key);
            if ($key === '') {
                continue;
            }
            $indices = '';
            if (preg_match('/\A([^\[]+)((?:\[[^\[\]]*\])+)\z/', $key, $match)) {
                $key = $match[1];
                $indices = rawurlencode($match[2]);
            }
            $index = $keys[$key] ??= count($keys);
            $fields[] = $index . $indices . '=' . $value;
        }

        parse_str(implode($separators[0] ?? '&', $fields), $values);
        $items = [];
        foreach ($keys as $key => $index) {
            if (array_key_exists($index, $values)) {
                $items[$key] = $values[$index];
            }
        }
        return $items;
    }

    /**
     * @return string
     */
    public function getSeparator(): string
    {
        return '&';
    }

    /**
     * @inheritDoc
     */
    public function updateSource(): void
    {
        /** @var array<string, mixed> $items */
        $items = $this->items;
        $this->source = $this->strategy->updateQuery($items);
    }

    /**
     * @param QueryStrategy $strategy
     * @return bool
     */
    public function equalsStrategy(QueryStrategy $strategy): bool
    {
        return $this->strategy === $strategy;
    }

    /**
     * ["query"]=> "name=param&name2=para2m"
     * @param string $source
     */
    public function setSource(string $source): void
    {
        $this->parse($source);
        $this->updateSource();
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function getValueByName(string $name): mixed
    {
        if (array_key_exists($name, $this->items)) {
            return $this->items[$name];
        }
        return null;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return $this
     */
    public function setParam(string $name, mixed $value): static
    {
        $this->items[$name] = $value;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function reset(): static
    {
        $this->source = '';
        $this->items = [];
        return $this;
    }

    /** @param array<string, mixed> $items */
    public function setAll(array $items): void
    {
        $this->items = $items;
    }

    /** @return array<string, mixed> */
    public function getAll(): array
    {
        /** @var array<string, mixed> $items */
        $items = $this->items;

        return $items;
    }
}
