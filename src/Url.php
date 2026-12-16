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
    private ?bool $relativeForAbsolute = null;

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
        return static::newBlank()->initUrl($isIdnToAscii, $updateStrategy);
    }

    public function __clone(): void
    {
        // forceUnlockMethod() can clone a URL while these flags are passed by
        // reference. Rebind the clone's flags before either URL updates them.
        $schemeState = $this->schemeState;
        $authorityState = $this->authoritySate;
        $relativeUrlState = $this->relativeUrlState;
        $this->schemeState =& $schemeState;
        $this->authoritySate =& $authorityState;
        $this->relativeUrlState =& $relativeUrlState;

        $this->path = clone $this->path;
        $this->urlQuery = clone $this->urlQuery;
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
        // Custom strategies also receive this flag in updateRelativeUrl().
        $this->relativeForAbsolute = null;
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
        $this->invalidateState();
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

    private function invalidateState(): void
    {
        $this->schemeState = false;
        $this->authoritySate = 0;
        $this->relativeUrlState = 0;
    }

    /**
     * @param string $source
     */
    public function setSource(string $source): void
    {
        $this->parse($source);
        $this->updateSource();
    }

    /** Parse and validate an encoded URL. Call updateSource() after editing its parts. */
    public function setSourceParts(string $source): static
    {
        $this->parse($source);
        $this->validateBaseUrlData();
        return $this;
    }

    /**
     * @return $this
     */
    public function reset(): static
    {
        $this->resetState();
        $this->relativeForAbsolute = null;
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

        // parse_url() coerces the port to an integer and rejects more than
        // five digits. Shorten only a padded decimal port in its input.
        $input = $source;
        if (preg_match('~\A[^:/?#]+://([^/?#]*)~', $source, $match)) {
            $colon = strrpos($match[1], ':');
            if ($colon !== false) {
                $port = substr($match[1], $colon + 1);
                if (strlen($port) > 5 && preg_match('/\A0[0-9]+\z/', $port)) {
                    $this->assertValidPort($port);
                    $input = substr_replace($source, ltrim($port, '0'), strlen($match[0]) - strlen($port), strlen($port));
                }
            }
        }

        if (!$data = parse_url($input)) {
            throw new InvalidUrlException(sprintf('Valid url or part of it is expected. $source - %s', $source));
        }

        // Ignore colons inside user info and IPv6 addresses. Reject a trailing
        // colon or a token like "80abc" even if parse_url() accepts it.
        if (isset($port) && (isset($data['port']) || $port === '')) {
            $this->assertValidPort($port);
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
            $this->items[self::PORT] = $port ?? (string)$data['port'];
            $this->authoritySate &= ~self::PORT_STATE;
        }

        if (isset($data['path']) && ($data['path'] !== '/' || isset($data['query']) || isset($data['fragment']))) {
            $this->path->setAll($this->decodePathItems($data['path']));
            $this->relativeUrlState &= ~self::PATH_STATE;
        }

        if (isset($data['query'])) {
            // Finish parsing the URL before invoking the query strategy in updateSource().
            $this->urlQuery->parse($data['query']);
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
        return $this->component(self::HOST);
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
        return $this->component(self::PORT);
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
        return $path !== '' ? $path : null;
    }

    /**
     * @param string $pathString
     * @return $this
     */
    public function setPath(string $pathString): static
    {
        $this->setArrayPath($pathString === '' ? [] : explode($this->getSeparator(), $pathString));
        $this->path->updateSource();
        return $this;
    }

    /**
     * @param array<int, string> $data
     * @return $this
     */
    public function setArrayPath(array $data): static
    {
        if ($data === []) {
            $this->path->reset();
        } else {
            $this->path->setAll($data);
        }
        $this->relativeUrlState &= ~self::PATH_STATE;
        return $this;
    }

    /** @return array<string, mixed> */
    public function getAll(): array
    {
        /** @var array<string, mixed> $items */
        $items = parent::getAll();
        $path = $this->path->getAll();
        if ($path !== []) {
            $items[self::PATH] = $path;
        }
        $suffix = $this->path->getSuffix();
        if ($suffix !== null) {
            $items[self::SUFFIX] = $suffix;
        }
        $query = $this->urlQuery->getAll();
        if ($query !== []) {
            $items[self::QUERY] = $query;
        }
        return $items;
    }

    /** @param array<string, mixed> $items */
    public function setAll(array $items): void
    {
        if ($items === []) {
            $this->reset();
            return;
        }

        // A full replacement also clears components omitted by the caller.
        $this->invalidateState();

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

        $this->path->setSuffix(isset($items[self::SUFFIX]) ? (string)$items[self::SUFFIX] : null);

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
        return $query !== '' ? $query : null;
    }

    /**
     * @param string $queryString
     * @return $this
     */
    public function setQuery(string $queryString): static
    {
        $this->relativeUrlState &= ~self::QUERY_STATE;
        $this->urlQuery->setSource($queryString);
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
        return $this->component(self::FRAGMENT);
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
        return $this->component(self::PASSWORD);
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
        return $this->component(self::USER);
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
        return $this->component(self::SCHEME);
    }

    private function component(string $key): ?string
    {
        $value = $this->items[$key] ?? '';
        return $value === '' ? null : $value;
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
        $host = $this->getHost();
        $scheme = $this->getScheme();
        $port = $this->getPort();
        if ($host === null && ($port !== null || $this->getUser() !== null || $this->getPassword() !== null)) {
            throw new InvalidUrlException('Invalid parameters for the formation of the authority.');
        }
        if (($host === null) !== ($scheme === null)) {
            throw new InvalidUrlException('Incorrect parameters for forming url');
        }

        if ($scheme !== null) {
            $this->assertValidScheme($scheme);
        }

        if ($host !== null) {
            $this->assertValidHost($host);
        }

        if ($port !== null) {
            $this->assertValidPort($port);
        }
    }

    private function assertValidScheme(string $scheme): void
    {
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9+\-.]*\z/', $scheme)) {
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
        if (!preg_match('/\A[0-9]+\z/', $port)) {
            throw new InvalidUrlException('Invalid port value.');
        }

        $portNumber = (int)$port;

        if ($portNumber < 1 || $portNumber > 65535) {
            throw new InvalidUrlException('Invalid port value.');
        }
    }

    private function unlockComponents(bool $updateAbsoluteUrl, ?string $suffix): void
    {
        /** @var array<string, string> $items */
        $items = $this->items;
        /** @var array<int, string> $pathItems */
        $pathItems = $this->path->getAll();
        /** @var array<string, mixed> $queryItems */
        $queryItems = $this->urlQuery->getAll();

        // A fresh authority also replaces any port and credentials that a
        // reused strategy saw on the previous URL.
        if ($this->authorityUrl === null && isset($items[self::HOST])) {
            $this->authoritySate = 0;
        }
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
    }

    /**
     * @inheritDoc
     */
    public function updateSource(bool $updateAbsoluteUrl = true, ?string $suffix = null): void
    {
        if ($this->updateStrategy::class !== DefaultUrlStrategy::class) {
            $this->unlockComponents($updateAbsoluteUrl, $suffix);
        }

        // The hook may call setters on this URL as well as change the state flags.
        /** @var array<string, string> $items */
        $items = $this->items;
        if ($suffix !== null) {
            $this->setSuffix($suffix);
        }
        if ($this->authoritySate !== self::AUTHORITY_WHOLE || $this->schemeState === false) {
            $this->validateBaseUrlData();
            // Publish both cached parts only after validation and rendering succeed.
            $authority = $this->authoritySate === self::AUTHORITY_WHOLE
                ? $this->authorityUrl
                : $this->updateStrategy->updateAuthority($items, $this->isIdnToAscii);
            $this->baseUrl = $this->updateStrategy->updateBaseUrl($items, (string)$authority, $this->isIdnToAscii);
            $this->authorityUrl = $authority;
        }

        if (!($this->relativeUrlState & self::QUERY_STATE)) {
            $this->urlQuery->updateSource();
        }

        if (!($this->relativeUrlState & self::PATH_STATE)) {
            $this->path->updateSource();
        }

        if (
            $this->relativeUrlState !== self::RELATIVE_URL_WHOLE
            || ($this->relativeUrl !== null && $this->relativeForAbsolute !== $updateAbsoluteUrl
                && $this->updateStrategy::class !== DefaultUrlStrategy::class)
        ) {
            $this->relativeUrl = $this->updateStrategy->updateRelativeUrl(
                $items,
                $this->path,
                $this->urlQuery,
                $updateAbsoluteUrl,
                $this->isIdnToAscii,
                $suffix
            );
            $this->relativeForAbsolute = $updateAbsoluteUrl;
        }
        // A previous relative-only update may have already reset the part flags.
        if ($updateAbsoluteUrl) {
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
