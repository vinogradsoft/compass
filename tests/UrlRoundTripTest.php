<?php
declare(strict_types=1);

namespace Test;

use Compass\Exception\InvalidPathException;
use Compass\Exception\InvalidUrlException;
use Compass\Path;
use Compass\Query;
use Compass\Url;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testClonedUrlOwnsItsPathAndQuery(): void
    {
        $url = new Url('https://example.test/old?q=old');
        $copy = clone $url;
        $copy->setPath('new')->setParameter('q', 'new')->updateSource();
        self::assertSame('/old', $url->getPath());
        self::assertSame('old', $url->getParameter('q'));
        self::assertSame('https://example.test/new?q=new', $copy->getSource());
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

    public static function invalidPortSources(): array
    {
        return [
            ['https://example.test:0/'],
            ['https://example.test:80abc/'],
            ['https://example.test:80]/'],
            ['https://user:pass@example.test:1.5/'],
            ['https://[::1]:80abc/'],
            ['https://example.test:/'],
        ];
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
