<?php
declare(strict_types=1);

namespace Compass;

use Compass\Exception\InvalidUrlException;

class Url extends AbstractPath
{
    /**
     * reserved array indices
     */
    public const string SCHEME = ':scheme';
    public const string USER = ':user';
    public const string PASSWORD = ':password';
    public const string HOST = ':host';
    public const string PORT = ':port';
    public const string FRAGMENT = '#';
    public const string PATH = ':path';
    public const string QUERY = '?';
    public const string SUFFIX = ':suffix';

    /**
     * state keys
     */
    public const int USER_STATE = 1 << 0;
    public const int PASSWORD_STATE = 1 << 1;
    public const int HOST_STATE = 1 << 2;
    public const int PORT_STATE = 1 << 3;

    public const int PATH_STATE = 1 << 0;
    public const int QUERY_STATE = 1 << 1;
    public const int FRAGMENT_STATE = 1 << 2;

    public const int AUTHORITY_WHOLE = self::USER_STATE | self::PASSWORD_STATE | self::HOST_STATE | self::PORT_STATE;
    public const int RELATIVE_URL_WHOLE = self::PATH_STATE | self::QUERY_STATE | self::FRAGMENT_STATE;

    /**
     * current states
     */
    protected int $authoritySate = self::AUTHORITY_WHOLE;
    protected int $relativeUrlState = self::RELATIVE_URL_WHOLE;
    protected bool $schemeState = true;

    protected ?string $baseUrl = null;
    protected ?string $relativeUrl = null;
    protected ?string $authorityUrl = null;

    protected UrlStrategy $updateStrategy;

    protected Path $path;
    protected Query $urlQuery;
    protected bool $isIdnToAscii = false;

    /**
     * @param string $source
     * @param bool $isIdnToAscii
     * @param UrlStrategy|null $updateStrategy
     */
    public function __construct(
        string       $source,
        bool         $isIdnToAscii = false,
        ?UrlStrategy $updateStrategy = null
    )
    {
        $this->initUrl($isIdnToAscii, $updateStrategy);
        parent::__construct($source);
    }

    /**
     * @param bool $isIdnToAscii
     * @param UrlStrategy|null $updateStrategy
     * @return $this
     */
    protected function initUrl(
        bool         $isIdnToAscii = false,
        ?UrlStrategy $updateStrategy = null
    ): static
    {
        $this->isIdnToAscii = $isIdnToAscii;
        $this->updateStrategy = $updateStrategy ?? new DefaultUrlStrategy();
        $this->path = Path::createBlank('/', $this->updateStrategy);
        $this->urlQuery = Query::createBlank($this->updateStrategy);
        return $this;
    }

    /**
     * @param bool $isIdnToAscii
     * @param UrlStrategy|null $updateStrategy
     * @return static
     */
    public static function createBlank(bool $isIdnToAscii = false, ?UrlStrategy $updateStrategy = null): static
    {
        /** @var static|null $prototype */
        static $prototype = null;

        if (!$prototype instanceof static) {
            $class = static::class;
            /** @var static $prototype */
            $prototype = unserialize(sprintf('O:%d:"%s":0:{}', \strlen($class), $class));
            $prototype->source = '';
            $prototype->baseUrl = '';
            $prototype->relativeUrl = '';
            $prototype->authorityUrl = '';
            $prototype->items = [];
        }

        /** @var static $url */
        $url = clone $prototype;

        return $url->initUrl($isIdnToAscii, $updateStrategy);
    }

    /**
     * @return bool
     */
    public function isConversionIdnToAscii(): bool
    {
        return $this->isIdnToAscii;
    }

    /**
     * @param bool $conversion
     * @return $this
     */
    public function setConversionIdnToAscii(bool $conversion): static
    {
        if ($this->isIdnToAscii === $conversion) {
            return $this;
        }
        $this->isIdnToAscii = $conversion;
        $this->authoritySate &= ~self::HOST_STATE;
        return $this;
    }

    /**
     * @param UrlStrategy $updateStrategy
     */
    public function setUpdateStrategy(UrlStrategy $updateStrategy): void
    {
        if ($this->updateStrategy === $updateStrategy) {
            return;
        }

        $this->updateStrategy = $updateStrategy;
        $this->path->setStrategy($this->updateStrategy);
        $this->urlQuery->setStrategy($this->updateStrategy);
        $this->authoritySate &= ~self::HOST_STATE;
        $this->authoritySate &= ~self::USER_STATE;
        $this->authoritySate &= ~self::PASSWORD_STATE;
        $this->relativeUrlState &= ~self::QUERY_STATE;
        $this->relativeUrlState &= ~self::PATH_STATE;
        $this->relativeUrlState &= ~self::FRAGMENT_STATE;
    }

    /**
     * @return UrlStrategy
     */
    public function getUpdateStrategy(): UrlStrategy
    {
        return $this->updateStrategy;
    }

    /**
     *
     */
    protected function resetState(): void
    {
        $this->authoritySate = self::AUTHORITY_WHOLE;
        $this->schemeState = true;
        $this->relativeUrlState = self::RELATIVE_URL_WHOLE;
    }

    /**
     * @param string $source
     */
    public function setSource(string $source): void
    {
        $this->resetState();
        $this->parse(rtrim($source, $this->getSeparator()));
        $this->updateSource();
    }

    /**
     * @return $this
     */
    public function reset(): static
    {
        $this->resetState();
        $this->path->reset();
        $this->urlQuery->reset();
        $this->items = [];
        $this->source = '';
        $this->baseUrl = null;
        $this->relativeUrl = null;
        $this->authorityUrl = null;
        return $this;
    }

    /**
     * @return void
     */
    public function clearRelativeUrl(): void
    {
        $this->relativeUrlState &= ~self::QUERY_STATE;
        $this->relativeUrlState &= ~self::PATH_STATE;
        $this->relativeUrlState &= ~self::FRAGMENT_STATE;
        $this->relativeUrl = null;
        $this->path->reset();
        $this->urlQuery->reset();
        $this->items[self::FRAGMENT] = '';
    }

    /**
     * @inheritDoc
     */
    protected function parse(string $source): void
    {
        $this->reset();

        if (!$data = parse_url($source)) {
            throw new InvalidUrlException(sprintf('Valid url or part of it is expected. $source - %s', $source));
        }

        if (isset($data['scheme'])) {
            $this->items[self::SCHEME] = $data['scheme'];
            $this->schemeState = false;
        }
        if (isset($data['user'])) {
            $this->items[self::USER] = rawurldecode($data['user']);
            $this->authoritySate &= ~self::USER_STATE;
        }
        if (isset($data['pass'])) {
            $this->items[self::PASSWORD] = rawurldecode($data['pass']);
            $this->authoritySate &= ~self::PASSWORD_STATE;
        }

        if (isset($data['host'])) {
            $this->items[self::HOST] = rawurldecode($data['host']);
            $this->authoritySate &= ~self::HOST_STATE;
        }

        if (isset($data['port'])) {
            $this->items[self::PORT] = (string)$data['port'];
            $this->authoritySate &= ~self::PORT_STATE;
        }

        if (isset($data['path'])) {
            $this->path->setAll($this->decodePathItems($data['path']));
            $this->relativeUrlState &= ~self::PATH_STATE;
        }

        if (isset($data['query'])) {
            $this->urlQuery->setSource($data['query']);
            $this->relativeUrlState &= ~self::QUERY_STATE;
        }

        if (isset($data['fragment'])) {
            $this->items[self::FRAGMENT] = rawurldecode($data['fragment']);
            $this->relativeUrlState &= ~self::FRAGMENT_STATE;
        }

        if (!isset($data['host']) && !isset($data['scheme'])) {
            throw new InvalidUrlException(sprintf('Valid url or part of it is expected. $source - %s', $source));
        }
    }

    /**
     * Decode each path segment independently so encoded delimiters remain data,
     * not new URL structure, when the path is re-serialized later.
     *
     * @return array<int, string>
     */
    private function decodePathItems(string $path): array
    {
        return array_map(
            static fn(string $segment): string => rawurldecode($segment),
            explode($this->getSeparator(), $path)
        );
    }

    /**
     * @return non-empty-string
     * @inheritDoc
     */
    public function getSeparator(): string
    {
        return '/';
    }

    /**
     * @return string|null
     */
    public function getAuthority(): ?string
    {
        return $this->authorityUrl;
    }

    /**
     * @return string|null
     */
    public function getHost(): ?string
    {
        return !empty($this->items[self::HOST]) ? $this->items[self::HOST] : null;
    }

    /**
     * @param string $host
     * @return $this
     */
    public function setHost(string $host): static
    {
        $this->items[self::HOST] = $host;
        $this->authoritySate &= ~self::HOST_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getPort(): ?string
    {
        return !empty($this->items[self::PORT]) ? (string)$this->items[self::PORT] : null;
    }

    /**
     * @param string $port
     * @return $this
     */
    public function setPort(string $port): static
    {
        $this->items[self::PORT] = $port;
        $this->authoritySate &= ~self::PORT_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getPath(): ?string
    {
        $path = $this->path->getSource();
        return !empty($path) ? $path : null;
    }

    /**
     * @param string $pathString
     * @return $this
     */
    public function setPath(string $pathString): static
    {
        $this->path->setSource($pathString);
        $this->relativeUrlState &= ~self::PATH_STATE;
        return $this;
    }

    /**
     * @param array<int, string> $data
     * @return $this
     */
    public function setArrayPath(array $data): static
    {
        $this->path->setAll($data);
        $this->relativeUrlState &= ~self::PATH_STATE;
        return $this;
    }

    /** @param array<string, mixed> $items */
    public function setAll(array $items): void
    {
        $this->authoritySate &= ~self::HOST_STATE;
        $this->authoritySate &= ~self::USER_STATE;
        $this->authoritySate &= ~self::PASSWORD_STATE;
        $this->relativeUrlState &= ~self::QUERY_STATE;
        $this->relativeUrlState &= ~self::PATH_STATE;
        $this->relativeUrlState &= ~self::FRAGMENT_STATE;

        if (empty($items)) {
            $this->reset();
            return;
        }

        $this->items[self::SCHEME] = isset($items[self::SCHEME]) ? (string)$items[self::SCHEME] : '';
        $this->items[self::USER] = isset($items[self::USER]) ? (string)$items[self::USER] : '';
        $this->items[self::PASSWORD] = isset($items[self::PASSWORD]) ? (string)$items[self::PASSWORD] : '';
        $this->items[self::HOST] = isset($items[self::HOST]) ? (string)$items[self::HOST] : '';
        $this->items[self::PORT] = isset($items[self::PORT]) ? (string)$items[self::PORT] : '';

        if (isset($items[self::PATH]) && is_array($items[self::PATH])) {
            $pathItems = array_values(array_map(static fn(mixed $item): string => (string)$item, $items[self::PATH]));
            $this->path->setAll($pathItems);
        } else {
            $this->path->reset();
        }

        if (array_key_exists(self::SUFFIX, $items)) {
            $suffix = $items[self::SUFFIX];
            $this->path->setSuffix($suffix !== null ? (string)$suffix : null);
        }

        if (isset($items[self::QUERY]) && is_array($items[self::QUERY])) {
            /** @var array<string, mixed> $queryItems */
            $queryItems = $items[self::QUERY];
            $this->urlQuery->setAll($queryItems);
        } else {
            $this->urlQuery->reset();
        }

        $this->items[self::FRAGMENT] = isset($items[self::FRAGMENT]) ? (string)$items[self::FRAGMENT] : '';
    }

    /**
     * @return string|null
     */
    public function getQuery(): ?string
    {
        $query = $this->urlQuery->getSource();
        return !empty($query) ? $query : null;
    }

    /**
     * @param string $queryString
     * @return $this
     */
    public function setQuery(string $queryString): static
    {
        $this->urlQuery->setSource($queryString);
        $this->relativeUrlState &= ~self::QUERY_STATE;
        return $this;
    }

    /** @param array<string, mixed> $query */
    public function setArrayQuery(array $query): static
    {
        $this->urlQuery->setAll($query);
        $this->relativeUrlState &= ~self::QUERY_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getFragment(): ?string
    {
        return !empty($this->items[self::FRAGMENT]) ? $this->items[self::FRAGMENT] : null;
    }

    /**
     * @param string $fragment
     * @return $this
     */
    public function setFragment(string $fragment): static
    {
        $this->items[self::FRAGMENT] = $fragment;
        $this->relativeUrlState &= ~self::FRAGMENT_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getPassword(): ?string
    {
        return !empty($this->items[self::PASSWORD]) ? $this->items[self::PASSWORD] : null;
    }

    /**
     * @param string $password
     * @return $this
     */
    public function setPassword(string $password): static
    {
        $this->items[self::PASSWORD] = $password;
        $this->authoritySate &= ~self::PASSWORD_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getUser(): ?string
    {
        return !empty($this->items[self::USER]) ? $this->items[self::USER] : null;
    }

    /**
     * @param string $user
     * @return $this
     */
    public function setUser(string $user): static
    {
        $this->items[self::USER] = $user;
        $this->authoritySate &= ~self::USER_STATE;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getScheme(): ?string
    {
        return !empty($this->items[self::SCHEME]) ? $this->items[self::SCHEME] : null;
    }

    /**
     * @param string $scheme
     * @return $this
     */
    public function setScheme(string $scheme): static
    {
        $this->items[self::SCHEME] = $scheme;
        $this->schemeState = false;
        return $this;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return $this
     */
    public function setParameter(string $name, mixed $value): static
    {
        $this->urlQuery->setParam($name, $value);
        $this->relativeUrlState &= ~self::QUERY_STATE;
        return $this;
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function getParameter(string $name): mixed
    {
        return $this->urlQuery->getValueByName($name);
    }

    /**
     * @return string|null
     */
    public function getRelativeUrl(): ?string
    {
        return $this->relativeUrl;
    }

    /**
     * @return string|null
     */
    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }

    /**
     * @return string|null
     */
    public function getSuffix(): ?string
    {
        return $this->path->getSuffix();
    }

    /**
     * @param string|null $suffix
     * @return $this
     */
    public function setSuffix(?string $suffix): static
    {
        if ($this->path->equalsSuffix($suffix)) {
            return $this;
        }
        $this->path->setSuffix($suffix);
        $this->relativeUrlState &= ~self::PATH_STATE;
        return $this;
    }

    /**
     * @return void
     */
    private function validateBaseUrlData(): void
    {
        if (empty($this->items[self::HOST])
            && (!empty($this->items[self::PORT]) || !empty($this->items[self::USER]) || !empty($this->items[self::PASSWORD]))) {
            throw new InvalidUrlException('Invalid parameters for the formation of the authority.');
        }
        if (empty($this->items[self::HOST]) && !empty($this->items[self::SCHEME])
            || !empty($this->items[self::HOST]) && empty($this->items[self::SCHEME])) {
            throw new InvalidUrlException('Incorrect parameters for forming url');
        }

        if (!empty($this->items[self::SCHEME])) {
            $this->assertValidScheme($this->items[self::SCHEME]);
        }

        if (!empty($this->items[self::HOST])) {
            $this->assertValidHost($this->items[self::HOST]);
        }

        if (!empty($this->items[self::PORT])) {
            $this->assertValidPort((string)$this->items[self::PORT]);
        }
    }

    private function assertValidScheme(string $scheme): void
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9+\-.]*$/', $scheme)) {
            throw new InvalidUrlException('Invalid scheme value.');
        }
    }

    private function assertValidHost(string $host): void
    {
        if (preg_match('/[\x00-\x1F\x7F\s\/\?#@]/u', $host)) {
            throw new InvalidUrlException('Invalid host value.');
        }

        if (str_starts_with($host, '[') || str_ends_with($host, ']')) {
            if (
                !str_starts_with($host, '[')
                || !str_ends_with($host, ']')
                || filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            ) {
                throw new InvalidUrlException('Invalid host value.');
            }
            return;
        }

        if (str_contains($host, ':')) {
            throw new InvalidUrlException('Invalid host value.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return;
        }

        $asciiHost = preg_match('/[^\x00-\x7F]/u', $host) ? \idn_to_ascii($host) : $host;

        if (!is_string($asciiHost) || $asciiHost === '') {
            throw new InvalidUrlException('Invalid host value.');
        }

        if (!preg_match(
            '/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/',
            $asciiHost
        )) {
            throw new InvalidUrlException('Invalid host value.');
        }
    }

    private function assertValidPort(string $port): void
    {
        if (!ctype_digit($port)) {
            throw new InvalidUrlException('Invalid port value.');
        }

        $portNumber = (int)$port;

        if ($portNumber < 1 || $portNumber > 65535) {
            throw new InvalidUrlException('Invalid port value.');
        }
    }

    /**
     * @inheritDoc
     */
    public function updateSource(bool $updateAbsoluteUrl = true, ?string $suffix = null): void
    {
        /** @var array<string, string> $items */
        $items = $this->items;
        /** @var array<int, string> $pathItems */
        $pathItems = $this->path->getAll();
        /** @var array<string, mixed> $queryItems */
        $queryItems = $this->urlQuery->getAll();

        $this->updateStrategy->forceUnlockMethod(
            $this->schemeState,
            $this->authoritySate,
            $this->relativeUrlState,
            $items,
            $pathItems,
            $queryItems,
            $updateAbsoluteUrl,
            $suffix
        );

        if ($suffix) {
            $this->setSuffix($suffix);
        }
        if ($this->authoritySate !== self::AUTHORITY_WHOLE) {
            $this->authorityUrl = $this->updateStrategy->updateAuthority($items, $this->isIdnToAscii);
        }

        if ($this->authoritySate !== self::AUTHORITY_WHOLE || $this->schemeState === false) {
            $this->validateBaseUrlData();
            $this->baseUrl = $this->updateStrategy->updateBaseUrl($items, (string)$this->authorityUrl, $this->isIdnToAscii);
        }

        if (!($this->relativeUrlState & self::QUERY_STATE)) {
            $this->urlQuery->updateSource();
        }

        if (!($this->relativeUrlState & self::PATH_STATE)) {
            $this->path->updateSource();
        }

        if ($this->relativeUrlState !== self::RELATIVE_URL_WHOLE) {
            $this->relativeUrl = $this->updateStrategy->updateRelativeUrl(
                $items,
                $this->path,
                $this->urlQuery,
                $updateAbsoluteUrl,
                $this->isIdnToAscii,
                $suffix
            );
        }
        if (!$updateAbsoluteUrl) {
            $this->resetState();
            return;
        }
        if ($this->authoritySate !== self::AUTHORITY_WHOLE
            || $this->schemeState === false
            || $this->relativeUrlState !== self::RELATIVE_URL_WHOLE) {

            $this->source = $this->updateStrategy->updateAbsoluteUrl(
                $items,
                (string)$this->relativeUrl,
                (string)$this->baseUrl,
                $this->path,
                $this->urlQuery,
                $this->isIdnToAscii,
                $suffix
            );
        }

        $this->resetState();
    }

}
