<?php
declare(strict_types=1);

namespace Compass;

class DefaultUrlStrategy implements UrlStrategy
{
    /**
     * @param array<string, string> $items
     * @inheritDoc
     */
    public function updateAuthority(array $items, bool $idn): string
    {
        if (empty($items[Url::HOST])) {
            return '';
        }
        $usrPass = '';
        if (!empty($items[Url::USER]) && !empty($items[Url::PASSWORD])) {
            $usrPass = rawurlencode($items[Url::USER]) . ':' . rawurlencode($items[Url::PASSWORD]) . '@';
        } elseif (!empty($items[Url::USER]) && empty($items[Url::PASSWORD])) {
            $usrPass = rawurlencode($items[Url::USER]) . '@';
        }

        $result = $usrPass;
        $result .= $idn ? $this->idnToAscii($items[Url::HOST]) : $items[Url::HOST];
        $result .= !empty($items[Url::PORT]) ? ':' . $items[Url::PORT] : '';
        return $result;
    }

    /**
     * @param string $host
     * @return string
     */
    protected function idnToAscii(string $host): string
    {
        if (!preg_match('/[^\x00-\x7F]/', $host)) {
            return $host;
        }
        return \idn_to_ascii($host) ?: $host;
    }

    /**
     * @param array<string, string> $items
     * @inheritDoc
     */
    public function updateBaseUrl(array $items, string $authority, bool $idn): string
    {
        if (empty($authority)) {
            return '';
        }
        if (empty($items[Url::SCHEME])) {
            return '';
        }
        return $items[Url::SCHEME] . '://' . $authority;
    }

    /**
     * @param array<string, mixed> $items
     * @inheritDoc
     */
    public function updateQuery(array $items): string
    {
        return http_build_query($items, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<int, string> $items
     * @inheritDoc
     */
    public function updatePath(array $items, string $separator, ?string $suffix = null): string
    {
        if (empty($items)) {
            return '';
        }

        $encodedItems = array_map(
            static fn(mixed $item): string => rawurlencode((string)$item),
            $items
        );

        $path = implode($separator, $encodedItems);

        if ($suffix === null) {
            return $path;
        }

        return $path . rawurlencode($suffix);
    }

    /**
     * @param array<string, string> $items
     * @inheritDoc
     */
    public function updateRelativeUrl(
        array   $items,
        Path    $path,
        Query   $query,
        bool    $updateAbsoluteUrl,
        bool    $idn,
        ?string $suffix = null
    ): string
    {
        $pathString = (string)$path;
        $queryString = (string)$query;
        $result = !empty($pathString) ? $pathString : '';
        $result .= !empty($queryString) ? '?' . $queryString : '';
        $result .= !empty($items[Url::FRAGMENT]) ? '#' . rawurlencode((string)$items[Url::FRAGMENT]) : '';
        return $result;
    }

    /**
     * @param array<string, string> $items
     * @inheritDoc
     */
    public function updateAbsoluteUrl(
        array   $items,
        string  $relativeUrl,
        string  $baseUrl,
        Path    $path,
        Query   $query,
        bool    $idn,
        ?string $suffix = null
    ): string
    {
        if (empty($baseUrl)) {
            return '';
        }
        return !empty($relativeUrl) ? $baseUrl . '/' . ltrim($relativeUrl, '/') : $baseUrl;
    }

    /**
     * @param array<string, string> $items
     * @param array<int, string> $pathItems
     * @param array<string, mixed> $queryItems
     * @inheritDoc
     */
    public function forceUnlockMethod(
        bool    &$schemeState,
        int     &$authoritySate,
        int     &$relativeUrlState,
        array   $items,
        array   $pathItems,
        array   $queryItems,
        bool    $updateAbsoluteUrl,
        ?string $suffix = null
    ): void
    {
        //By default, you don't need to reset anything.
    }

}
