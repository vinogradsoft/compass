<?php
declare(strict_types=1);

namespace Test;

use Compass\DefaultUrlStrategy;
use Compass\Exception\InvalidPathException;
use Compass\Exception\InvalidUrlException;
use Compass\Path;
use Compass\Query;
use Compass\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class UrlRoundTripTest extends TestCase
{
    public function testUpdatingOnlyRelativeUrlDoesNotLosePendingAbsoluteUpdate(): void
    {
        $url = new Url('https://example.test/old');
        $url->setPath('/new')->updateSource(false);
        self::assertSame('/new', $url->getRelativeUrl());
        self::assertSame('https://example.test/old', $url->getSource());

        $url->updateSource();
        self::assertSame('https://example.test/new', $url->getSource());
    }

    public function testSourcePartsCanBeEditedBeforeTheStrategyRuns(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public int $queries = 0;

            public function updateQuery(array $items): string
            {
                ++$this->queries;
                return parent::updateQuery($items);
            }
        };
        $url = Url::createBlank(updateStrategy: $strategy);
        $url->setSourceParts('https://shop.test/a%2Fb?page=1#top');
        self::assertSame('shop.test', $url->getHost());
        self::assertSame('1', $url->getParameter('page'));
        self::assertSame(0, $strategy->queries);
        $url->setParameter('page', 2)->updateSource();
        self::assertSame('https://shop.test/a%2Fb?page=2#top', $url->getSource());
        self::assertSame(1, $strategy->queries);

        $this->expectException(InvalidUrlException::class);
        $url->setSourceParts('https://bad host/file');
    }

    public function testSourcePartsReplaceRenderedStateAndValidateSubsequentEdits(): void
    {
        $url = new Url('http://old.test:8080/old?q=old#old');
        $url->setSuffix('.json')->updateSource();
        $url->setSourceParts('https://shop.test:00080/a%2Fb?name.x=1#top');

        self::assertSame('', $url->getSource());
        self::assertNull($url->getBaseUrl());
        self::assertNull($url->getAuthority());
        self::assertNull($url->getRelativeUrl());
        self::assertNull($url->getSuffix());
        self::assertSame('00080', $url->getPort());
        self::assertSame('1', $url->getParameter('name.x'));
        self::assertSame('top', $url->getFragment());

        try {
            $url->setPort('65536')->updateSource();
            self::fail('Expected an invalid replacement port to be rejected.');
        } catch (InvalidUrlException) {
            self::assertNull($url->getAuthority());
        }
        $url->setPort('8443')->updateSource();
        self::assertSame('https://shop.test:8443/a%2Fb?name.x=1#top', $url->getSource());
    }

    public function testAbsoluteStrategyCanRefreshItsOwnDataWithoutComponentChanges(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public string $revision = 'one';

            public function updateAbsoluteUrl(
                array $items, string $relativeUrl, string $baseUrl, Path $path, Query $query,
                bool $idn, ?string $suffix = null
            ): string {
                return $baseUrl . $relativeUrl . '?rev=' . $this->revision;
            }
        };
        $url = new Url('https://example.test/items', updateStrategy: $strategy);
        self::assertSame('https://example.test/items?rev=one', $url->getSource());
        $strategy->revision = 'two';
        $url->updateSource(false);
        self::assertSame('https://example.test/items?rev=one', $url->getSource());
        $url->updateSource();
        self::assertSame('https://example.test/items?rev=two', $url->getSource());
    }

    public function testRelativeStrategySeesIdnAndAbsoluteModeChanges(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public function updateRelativeUrl(
                array $items, Path $path, Query $query, bool $updateAbsoluteUrl, bool $idn, ?string $suffix = null
            ): string {
                return ($updateAbsoluteUrl ? '/full' : '/part') . ($idn ? '/ascii' : '/local') . $path;
            }
        };
        $url = new Url('https://пример.рф/items', updateStrategy: $strategy);
        self::assertSame('https://пример.рф/full/local/items', $url->getSource());
        $url->setConversionIdnToAscii(true)->updateSource();
        self::assertSame('https://xn--e1afmkfd.xn--p1ai/full/ascii/items', $url->getSource());
        $url->setPath('/other')->updateSource(false);
        self::assertSame('/part/ascii/other', $url->getRelativeUrl());
        self::assertSame('https://xn--e1afmkfd.xn--p1ai/full/ascii/items', $url->getSource());
        $url->updateSource();
        self::assertSame('https://xn--e1afmkfd.xn--p1ai/full/ascii/other', $url->getSource());
        $url->updateSource(false);
        self::assertSame('/part/ascii/other', $url->getRelativeUrl());
        $url->setConversionIdnToAscii(false)->updateSource(false);
        self::assertSame('/part/local/other', $url->getRelativeUrl());
        $url->updateSource();
        self::assertSame('https://пример.рф/full/local/other', $url->getSource());
    }

    public function testClearingThePathDiscardsThePreviousSuffix(): void
    {
        $url = new Url('https://example.test/items?p=1');
        $url->setSuffix('.json')->setPath('/list')->updateSource();
        self::assertSame('https://example.test/list.json?p=1', $url->getSource());
        $url->setPath('')->updateSource();
        self::assertNull($url->getSuffix());
        $url->setPath('/news')->updateSource();
        self::assertSame('https://example.test/news?p=1', $url->getSource());
        $url->setSuffix('.xml')->setArrayPath([])->updateSource();
        self::assertNull($url->getSuffix());
        $url->setArrayPath(['feed'])->updateSource();
        self::assertSame('https://example.test/feed?p=1', $url->getSource());
    }

    public function testZeroIsAValue(): void
    {
        $url = new Url('https://0:0@example.test');
        $url->setPath('0')->setFragment('0')->updateSource();
        self::assertSame('0', $url->getUser());
        self::assertSame('0', $url->getPassword());
        self::assertSame('0', $url->getPath());
        self::assertSame('0', $url->getFragment());
        self::assertSame('https://0:0@example.test/0#0', $url->getSource());
        $url->setFragment('')->updateSource();
        self::assertSame('https://0:0@example.test/0', $url->getSource());
        $url->updateSource(true, '0');
        self::assertSame('https://0:0@example.test/00', $url->getSource());
    }

    public function testTrailingSeparatorsBelongToTheirOwnComponent(): void
    {
        $url = new Url('https://example.test/items/?next=/docs/');
        self::assertSame('/docs/', $url->getParameter('next'));
        self::assertSame('https://example.test/items/?next=%2Fdocs%2F', $url->getSource());
        $url->setSource('https://example.test/items#/app/');
        self::assertSame('/app/', $url->getFragment());
        self::assertSame('https://example.test/items#%2Fapp%2F', $url->getSource());
        $url->setSource('https://example.test/items/');
        self::assertSame('/items/', $url->getPath());
        $url->setPath('/new/')->updateSource();
        self::assertSame('https://example.test/new/', $url->getSource());
    }

    public function testArrayAndStringQueryUseTheSameNames(): void
    {
        $url = new Url('https://example.test');
        $items = ['a.b' => 'one', 'a_b' => 'two', 'a b' => 'three', 'filter.x' => ['q' => 'a=b']];
        $url->setArrayQuery($items)->updateSource();
        $parsed = new Url($url->getSource());
        self::assertSame($url->getSource(), $parsed->getSource());
        foreach ($items as $name => $value) {
            self::assertSame($value, $parsed->getParameter($name));
        }
        $query = new Query('first%2Elast[]=one&first.last[]=two&name=John+Doe&flag&0=zero');
        self::assertSame(['one', 'two'], $query->getValueByName('first.last'));
        self::assertSame('John Doe', $query->getValueByName('name'));
        self::assertSame('', $query->getValueByName('flag'));
        self::assertSame('zero', $query->getValueByName('0'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedQueryCanBeRetriedWithoutLosingTheFragment(bool $fullUrl): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public int $calls = 0;
            public bool $fail = false;

            public function updateQuery(array $items): string
            {
                ++$this->calls;
                if ($this->fail) {
                    throw new \RuntimeException('Query failed.');
                }
                return parent::updateQuery($items);
            }
        };
        $url = new Url('https://example.test/old?before=1#old', updateStrategy: $strategy);
        $strategy->fail = true;
        try {
            if ($fullUrl) {
                $url->setSource('https://other.test/next?q.x=2#new');
            } else {
                $url->setQuery('q.x=2');
            }
            self::fail('Expected a query failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('Query failed.', $e->getMessage());
        }

        $strategy->fail = false;
        $url->updateSource();
        $expected = $fullUrl ? 'https://other.test/next?q.x=2#new' : 'https://example.test/old?q.x=2#old';
        self::assertSame($expected, $url->getSource());
        self::assertSame('2', $url->getParameter('q.x'));
        self::assertSame(3, $strategy->calls);
    }

    public function testQueryKeysFollowTheConfiguredInputSeparators(): void
    {
        // Also run with php -d 'arg_separator.input="&;"' vendor/bin/phpunit.
        $source = 'page=3;0=zero&filter.a[]=one;filter.a[]=two&label=a%3Bb%26c';
        $query = new Query($source);
        self::assertSame('a;b&c', $query->getValueByName('label'));
        if (str_contains((string)ini_get('arg_separator.input'), ';')) {
            self::assertSame('3', $query->getValueByName('page'));
            self::assertSame('zero', $query->getValueByName('0'));
            self::assertSame(['one', 'two'], $query->getValueByName('filter.a'));
        } else {
            self::assertSame('3;0=zero', $query->getValueByName('page'));
            self::assertSame(['one;filter.a[]=two'], $query->getValueByName('filter.a'));
        }
    }

    public function testGetAllAndSetAllPreserveComponentsAndReplaceOldSuffix(): void
    {
        $url = new Url('https://example.test/a%2Fb?x=1#frag');
        $url->setSuffix('.json')->updateSource();
        $copy = Url::createBlank();
        $copy->setAll($url->getAll());
        $copy->updateSource();
        self::assertSame('https://example.test/a%2Fb.json?x=1#frag', $copy->getSource());

        $url->setAll([Url::SCHEME => 'https', Url::HOST => 'other.test', Url::PATH => ['news']]);
        $url->updateSource();
        self::assertSame('https://other.test/news', $url->getSource());
        self::assertNull($url->getSuffix());
    }

    #[TestWith(['setAll'])]
    #[TestWith(['setSource'])]
    #[TestWith(['reset'])]
    #[TestWith(['setUpdateStrategy'])]
    public function testStrategySeesTheCurrentSchemeAndPortAfterReplacement(string $operation): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            private string $scheme = '';
            private string $port = '';

            public function forceUnlockMethod(
                bool &$schemeState, int &$authoritySate, int &$relativeUrlState, array $items,
                array $pathItems, array $queryItems, bool $updateAbsoluteUrl, ?string $suffix = null
            ): void {
                if (!$schemeState) {
                    $this->scheme = $items[Url::SCHEME] ?? '';
                }
                if (!($authoritySate & Url::PORT_STATE)) {
                    $this->port = $items[Url::PORT] ?? '';
                }
            }

            public function updateQuery(array $items): string
            {
                return parent::updateQuery($items + ['via' => $this->scheme . $this->port]);
            }
        };
        $url = new Url('http://old.test:8080/?p=1', updateStrategy: $strategy);
        self::assertSame('p=1&via=http8080', $url->getQuery());
        if ($operation === 'setAll') {
            $items = [Url::SCHEME => 'https', Url::HOST => 'new.test', Url::QUERY => ['p' => 2]];
            $url->setAll($items + [Url::PORT => '8443']);
            $url->updateSource();
            self::assertSame('https://new.test:8443/?p=2&via=https8443', $url->getSource());
            $url->setAll($items);
        } elseif ($operation === 'setSource') {
            $url->setSource('https://new.test/?p=2');
        } elseif ($operation === 'reset') {
            $url->reset()->setScheme('https')->setHost('new.test')->setParameter('p', 2);
        } else {
            $url->setUpdateStrategy(new DefaultUrlStrategy());
            $url->setSource('https://new.test/?p=2');
            $url->setUpdateStrategy($strategy);
        }
        $url->updateSource();
        self::assertSame('https://new.test/?p=2&via=https', $url->getSource());
    }

    public function testClonedUrlOwnsItsPathAndQuery(): void
    {
        $url = new Url('https://example.test/old?q=old');
        $copy = clone $url;
        $copy->setPath('new')->setParameter('q', 'new')->updateSource();
        self::assertSame('/old', $url->getPath());
        self::assertSame('old', $url->getParameter('q'));
        self::assertSame('https://example.test/new?q=new', $copy->getSource());
    }

    public function testUpdatingACloneInsideTheStrategyPreservesPendingChanges(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public Url $url;
            public ?Url $copy = null;

            public function forceUnlockMethod(
                bool &$schemeState, int &$authoritySate, int &$relativeUrlState, array $items,
                array $pathItems, array $queryItems, bool $updateAbsoluteUrl, ?string $suffix = null
            ): void {
                if (isset($this->url) && $this->copy === null) {
                    $this->copy = clone $this->url;
                    $this->copy->setHost('copy.test')->setPath('/copy')->updateSource();
                    $this->url->setPort('8443')->setSuffix('.json')->setFragment('updated');
                }
            }
        };
        $url = $strategy->url = new Url('http://example.test/old', updateStrategy: $strategy);
        $url->setScheme('https')->setHost('shop.test')->setParameter('page', 2)->updateSource();

        self::assertSame('https://copy.test/copy?page=2', $strategy->copy?->getSource());
        self::assertSame('https://shop.test:8443/old.json?page=2#updated', $url->getSource());
        $url->updateSource();
        self::assertSame('https://shop.test:8443/old.json?page=2#updated', $url->getSource());
    }

    public function testFactoriesKeepBaseAndDerivedTypesSeparate(): void
    {
        $children = [
            Url::class => (new class('https://example.test') extends Url {})::class,
            Query::class => (new class('a=b') extends Query {})::class,
            Path::class => (new class('file') extends Path {})::class,
        ];
        foreach ($children as $base => $child) {
            self::assertSame($child, $child::createBlank()::class);
            self::assertSame($base, $base::createBlank()::class);
        }
    }

    #[DataProvider('invalidPortSources')]
    public function testInvalidPortIsRejectedBeforeNormalization(string $source): void
    {
        $this->expectException(InvalidUrlException::class);
        new Url($source);
    }

    /** @return list<array{string}> */
    public static function invalidPortSources(): array
    {
        return [
            ['https://example.test:0/'],
            ['https://example.test:80abc/'],
            ['https://example.test:80]/'],
            ['https://user:pass@example.test:1.5/'],
            ['https://[::1]:80abc/'],
            ['https://example.test:/'],
            ['https://example.test:000000/'],
            ['https://example.test:00065536/'],
            ['https://[::1]:00000080xyz/'],
        ];
    }

    public function testDecimalPortsRoundTripWithTheirLeadingZeros(): void
    {
        $url = new Url('https://user:000123@[::1]/page:20?x=30');
        self::assertSame('000123', $url->getPassword());
        self::assertNull($url->getPort());
        foreach (['00443', '0000080', '00065535'] as $port) {
            $url->setPort($port)->updateSource();
            $source = "https://user:000123@[::1]:$port/page%3A20?x=30";
            self::assertSame($source, $url->getSource());
            $url->setSource($source);
            self::assertSame($port, $url->getPort());
            self::assertSame($source, $url->getSource());
        }
    }

    public function testValidPortWithUserInfoAndIpv6(): void
    {
        $url = new Url('https://user:p%40ss@[::1]:8443/path:2?x=:1');
        self::assertSame('8443', $url->getPort());
        self::assertSame('https://user:p%40ss@[::1]:8443/path%3A2?x=%3A1', $url->getSource());
        $url->setPort('0');
        $this->expectException(InvalidUrlException::class);
        $url->updateSource();
    }

    public function testValidationFailureKeepsTheLastRenderedAuthorityAndBaseTogether(): void
    {
        $url = new Url('https://example.test:443/old');
        try {
            $url->setPort('99999')->updateSource();
            self::fail('Expected an invalid port.');
        } catch (InvalidUrlException) {
            self::assertSame('example.test:443', $url->getAuthority());
            self::assertSame('https://example.test:443', $url->getBaseUrl());
            self::assertSame('https://example.test:443/old', $url->getSource());
        }

        $url->setPort('8443')->updateSource();
        self::assertSame('example.test:8443', $url->getAuthority());
        self::assertSame('https://example.test:8443/old', $url->getSource());
    }

    public function testFailedBaseStrategyDoesNotPublishAPartialAuthority(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public bool $fail = false;
            public function updateBaseUrl(array $items, string $authority, bool $idn): string
            {
                if ($this->fail) {
                    throw new \RuntimeException('Failed to render base.');
                }
                return parent::updateBaseUrl($items, $authority, $idn);
            }
        };
        $url = new Url('https://example.test/items', updateStrategy: $strategy);
        $strategy->fail = true;
        try {
            $url->setHost('shop.test')->updateSource();
            self::fail('Expected a base URL failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to render base.', $e->getMessage());
            self::assertSame('example.test', $url->getAuthority());
            self::assertSame('https://example.test', $url->getBaseUrl());
        }

        $strategy->fail = false;
        $url->updateSource();
        self::assertSame('shop.test', $url->getAuthority());
        self::assertSame('https://shop.test/items', $url->getSource());
    }

    public function testFilePathPreservesRootAndZeroAndTrimsWholeSeparators(): void
    {
        $path = new Path('/', '/');
        self::assertSame('/', $path->getSource());
        self::assertNull($path->getLast());
        $path = new Path('0', '/');
        $path->setSuffix('0');
        $path->updateSource();
        self::assertSame('00', $path->getSource());
        self::assertSame('00', $path->getLast());
        $path->replaceAll(['0' => 'x']);
        $path->updateSource();
        self::assertSame('x0', $path->getSource());
        self::assertSame('foo::bar:', (new Path('foo::bar:', '::'))->getSource());
        self::assertSame('foo::bar', (new Path('foo::bar::::', '::'))->getSource());
    }

    public function testEmptySeparatorCannotBeUsed(): void
    {
        $this->expectException(InvalidPathException::class);
        Path::createBlank('');
    }
}
